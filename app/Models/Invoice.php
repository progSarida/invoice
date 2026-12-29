<?php

namespace App\Models;

use App\Enums\ClientType;
use App\Enums\InvoiceReference;
use App\Enums\TaxType;
use App\Enums\SdiStatus;
// use App\Enums\AccrualType;
use App\Enums\TimingType;
use App\Enums\InvoiceType;
use App\Enums\PaymentMode;
use App\Enums\PaymentType;
use App\Enums\VatCodeType;
use App\Models\AccrualType;
use App\Enums\PaymentStatus;
use App\Enums\ReversalGroupType;
use App\Enums\VatEnforceType;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class Invoice extends Model
{
    //
    protected $fillable = [
        'company_id',
        'client_id',
        'container_id',
        'contract_id',
        'contract_detail_id',
        'parent_id',
        'reversal_group_type',
        'reversal_motivation_type_id',
        'tax_type',
        'invoice_type',
        'art_73',
        'social_contributions',
        'withholdings',
        'vat_enforce_type',
        'timing_type',
        'delivery_note',
        'delivery_date',
        'doc_type_id',
        'year_limit',
        'limit_motivation_type_id',
        'number',
        'section',
        'sectional_id',
        'year',
        'invoice_date',
        'budget_year',
        'accrual_year',
        'accrual_type_id',
        'manage_type_id',
        'invoice_reference',
        'reference_date_from',
        'reference_date_to',
        'reference_number_from',
        'reference_number_to',
        'total_number',
        'description',
        'free_description',
        'vat',
        'bank_account_id',
        'payment_status',
        'payment_mode',
        'rate_number',
        'payment_type',
        'payment_days',
        'is_total_with_vat',
        'service_code',
        'sdi_status',
        'sdi_code',
        'sdi_date',
        'sdi_info',
        'pdf_path',
        'xml_path',
        'user_id'
    ];

    protected $casts = [
        'reversal_group_type' =>  ReversalGroupType::class,
        'tax_type' =>  TaxType::class,
        'invoice_type' => InvoiceType::class,
        'social_contributions' => 'array',
        'withholdings' => 'array',
        'vat_enforce_type' => VatEnforceType::class,
        // 'accrual_type' => AccrualType::class,
        'invoice_date' => 'date',
        'invoice_reference' =>  InvoiceReference::class,
        'reference_date_from' => 'date',
        'reference_date_to' => 'date',
        'payment_status' => PaymentStatus::class,
        'payment_type' => PaymentType::class,
        'last_payment_date' => 'date',
        'payment_mode' => PaymentMode::class,
        'is_total_with_vat' => 'boolean',
        'sdi_status' => SdiStatus::class,
        'timing_type' => TimingType::class
    ];

    public function company(){
        return $this->belongsTo(Company::class);
    }

    public function user(){
        return $this->belongsTo(User::class);
    }

    public function client(){
        return $this->belongsTo(Client::class);
    }

    public function bankAccount(){
        return $this->belongsTo(BankAccount::class);
    }

    public function invoiceItems(){
        return $this->hasMany(InvoiceItem::class,'invoice_id','id');
    }

    /**
     * [Ticket 327] Motivo per cui il documento non si può salvare né inviare allo SDI: totale a zero.
     * Fatture e note di variazione non possono essere a zero, i preavvisi (TD00) sì.
     * $docTypeName: tipo scelto nel modulo, se diverso da quello salvato
     */
    public function zeroTotalReason(?string $docTypeName = null): ?string
    {
        $docTypeName ??= $this->docType?->name;

        if ($docTypeName === 'TD00' || (float) $this->total != 0.0) {
            return null;
        }

        return 'Totale del documento a zero: inserire le voci (solo i preavvisi possono essere a zero)';
    }

    /**
     * [Ticket 327] Motivo per cui il preavviso non si può convertire in fattura: totale a zero
     */
    public function conversionBlockReason(): ?string
    {
        return (float) $this->total == 0.0
            ? 'Preavviso a zero: inserire le voci prima di convertirlo in fattura'
            : null;
    }

    public function sdiNotifications(){
        return $this->hasMany(SdiNotification::class);
    }

    public function sdiRequests(){
        return $this->hasMany(SdiRequest::class);
    }

    public function lastSdiNotification()
    {
        return $this->hasOne(SdiNotification::class)->latestOfMany('date');
    }

    public function activePayments(){
        return $this->hasMany(ActivePayments::class);
    }

    public function tender(){
        return $this->belongsTo(Tender::class);
    }

    public function invoice(){
        return $this->belongsTo(Invoice::class,'parent_id');
    }

    public function docType(){
        return $this->belongsTo(DocType::class,'doc_type_id');
    }

    // preavviso di fattura (TD00): non è ancora una fattura, lo diventa con la conversione [Ticket 313]
    // (se il tipo già caricato non corrisponde più a doc_type_id, come subito dopo la conversione, lo rileggo)
    public function isNotice(): bool
    {
        if ($this->relationLoaded('docType') && $this->docType?->id !== $this->doc_type_id) {
            $this->unsetRelation('docType');
        }

        return $this->docType?->name === 'TD00';
    }

    public function accrualType(){
        return $this->belongsTo(AccrualType::class,'accrual_type_id');
    }

    public function manageType(){
        return $this->belongsTo(ManageType::class,'manage_type_id');
    }

    public function sectional(){
        return $this->belongsTo(Sectional::class,'sectional_id');
    }

    public function contract(){
        return $this->belongsTo(NewContract::class,'contract_id');
    }

    // Tutti i documenti figli (note di credito, note di debito, ...) senza filtro sul tipo documento
    public function children(){
        return $this->hasMany(Invoice::class, 'parent_id', 'id');
    }

    public function creditNotes(){
        $docId = DocType::where('name', 'TD04')->first()->id;
        return $this->hasMany(Invoice::class, 'parent_id', 'id')->where('doc_type_id', $docId);
    }

    public function debitNotes(){
        $docId = DocType::where('name', 'TD05')->first()->id;
        return $this->hasMany(Invoice::class, 'parent_id', 'id')->where('doc_type_id', $docId);
    }

    public function contractDetail(){
        return $this->belongsTo(ContractDetail::class,'contract_detail_id');
    }

    public function postalExpenses(){
        return $this->hasMany(PostalExpense::class,'reinvoice_id','id');
    }

    // Ritorna i dettagli contratto cui fa riferimenti la fattura (obsoleto perchè ora salviamo id dettagli in fattura)
    public function updatedContract()
    {
        return $this->contract
            ? $this->contract->contractDetails()
                ->where('date', '<=', $this->invoice_date)
                ->orderByDesc('date')
                ->first()
            : null;
    }

    // Crea l'identificativo della fattura (Repertorio)
    public function getInvoiceNumber()
    {
        $number = "";
        for($i=strlen($this->number);$i<3;$i++)
        {
            $number.= "0";
        }
        $number = $number.$this->number;
        return $number."/0".$this->section."/".$this->year;
    }

    // Crea la stringa con l'dentificativo da aggiungere al nome del pdf della fattura
    public function printNumber()
    {
        $number = $this->getNewInvoiceNumber();
        return str_replace('/', '_', $number);
    }

    // Calcola il residuo da mostrare in tabella
    public function getResidue()
    {
        // VECCHIO CALCOLO
        // $total = floatval($this->total ?? 0);
        // $no_vat_total = floatval($this->no_vat_total ?? 0);
        // $totalPayment = floatval($this->total_payment ?? 0);
        // $totalNotes = floatval($this->total_notes ?? 0);
        // $notRound = BankAccount::find($this->bank_account_id)?->name != 'Giroconto';
        // if($this->client?->type?->value == 'public' && $notRound)
        //     return $no_vat_total - ($totalPayment + $totalNotes);
        // else
        //     return $total - ($totalPayment + $totalNotes);
        
        // NUOVO CALCOLO USANDO is_total_with_vat
        $newNoVatTotal = $this->no_vat_total - $this->creditNotes?->sum('no_vat_total');
        $newVat = $this->vat - $this->creditNotes?->sum('vat');
        $temp = $newNoVatTotal- $this->total_payment;
        return $this->is_total_with_vat ? $temp + $newVat : $temp;
    }

    // Controlla se la fattura è pagata: il residuo è coperto da pagamenti e note di credito
    public function isPaid(float $tolerance = 0.0): bool
    {
        return round($this->getResidue(), 2) <= round($tolerance, 2);
    }

    // Calcola il totale a doversi da mostrare in tabella
    public function getOwned()
    {
        // VECCHIO CALCOLO
        // $total = floatval($this->total ?? 0);
        // $no_vat_total = floatval($this->no_vat_total ?? 0);
        // $totalNotes = floatval($this->total_notes ?? 0);
        // $notRound = BankAccount::find($this->bank_account_id)?->name != 'Giroconto';
        // if($this->client?->type?->value == 'public' && $notRound)
        //     return $no_vat_total - $totalNotes;
        // else
        //     return $total - $totalNotes;
        
        // NUOVO CALCOLO USANDO is_total_with_vat
        $newNoVatTotal = $this->no_vat_total - $this->creditNotes?->sum('no_vat_total');
        $newVat = $this->vat - $this->creditNotes?->sum('vat');
        return $this->is_total_with_vat ? $newNoVatTotal + $newVat : $newNoVatTotal;
    }

    // controlla se la fattura ha la voce dell'imposta di bollo
    public function virtualStamp(): bool
    {
        $stamp = false;
        $items = InvoiceItem::where('invoice_id', $this->id)->get();
        foreach($items as $item){
            if($item->vat_code_type == VatCodeType::VC06A)
                $stamp = true;
        }
        return $stamp;
    }

    // Calcola l'importo IVA da mostrare in tabella
    public function getVat()
    {
        $total = $this->invoiceItems()->where('auto', false)->sum('total');
        $no_vat_total = $this->invoiceItems()->where('auto', false)->sum('amount');
        return $total - $no_vat_total;
    }

    // Crea l'identificativo della fattura (Fatturazione attiva)
    public function getNewInvoiceNumber()
    {

        if($this->art_73) {
            $number = "";
            $date = $this->invoice_date->format('Y-m-d');
            for($i=strlen($this->number);$i<3;$i++)
            {
                $number.= "0";
            }
            $number = $number.$this->number;
            return $number."/".$date;
        }
        else{
            $number = "";
            $sectional = Sectional::find($this->sectional_id)->description;
            for($i=strlen($this->number);$i<3;$i++)
            {
                $number.= "0";
            }
            $number = $number.$this->number;
            return $number."/".$sectional."/".$this->year;
        }

    }

    // Query per fatture in 'Repertorio'
    public function scopeOldInvoices($query)
    {
        $tenant = Filament::getTenant();
        return $query->whereNull('flow')
                     ->when($tenant, fn ($query) => $query->where('company_id', $tenant->id));
    }

    // Query per fatture in 'Fatturazione attiva'
    public function scopeNewInvoices($query)
    {
        $tenant = Filament::getTenant();
        // Recuperiamo l'ID del tipo documento TD00
        $td00Id = \Illuminate\Support\Facades\Cache::remember('doc_type_td00_id', 3600, function () {
            return \App\Models\DocType::where('name', 'TD00')->first()?->id;
        });
        return $query->when($tenant, fn ($query) => $query->where('company_id', $tenant->id))
                    ->orderByRaw("FIELD(sdi_status, 'scartata', 'rifiutata') DESC")                                 // mostro per prime le fatture rifiutate, poi quelle scartate
                    ->when($td00Id, function ($query) use ($td00Id) {                                        //
                        return $query->orderByRaw("doc_type_id = ? DESC", [$td00Id]);                               // poi mostro i preavvisi di fattura
                    })                                                                                              //
                    ->orderBy('invoice_date', 'desc')                                                               // poi ordino in base alla data
                    ->orderBy('year', 'desc')                                                                       // all'anno
                    ->orderBy('sectional_id', 'asc')                                                                // al sezionario
                    ->orderBy('number', 'desc');                                                                    // al numero
    }

    // Aggiorna i totali (con e senza IVA della fattura) ad ogni inserimento di una voce
    public function updateTotal(): void
    {
        // Log::info('Aggiornamento totali_________________________________________________________________________________________________');
        $totals = $this->invoiceItems()->where('auto', false)->sum('total');
        // Log::info('Totale con IVA: ' . $totals);
        $amounts = $this->invoiceItems()->sum('amount');
        // Log::info('Totale esente da IVA: ' . $amounts);
        // Log::info('IVA: ' . ($totals - $amounts));
        // dd($totals, $amounts);
        // $total = $this->invoiceItems()->where('auto', false)->sum('total');
        $no_vat_total = $this->invoiceItems()->where('auto', false)->sum('amount');
        $this->vat = $totals - $amounts;
        $this->total = $totals;
        $this->no_vat_total = $amounts;
        $this->save();                                                                                      // il riallineamento delle spese di notifica collegate avviene nell'hook 'saved'
    }

    // Riallinea numero, data e importo di rifatturazione di tutte le spese di notifica collegate alla fattura:
    // l'importo di rifatturazione è il totale finale della fattura, uguale per tutte le spese collegate
    public function syncPostalExpensesReinvoice(): void
    {
        if (!$this->exists) {
            return;
        }

        // PostalExpense::where('reinvoice_id', $this->id)->update([                                           // update di massa: non scatena gli hook della spesa (avanzamento passaggi, creazione voce)
        //     'reinvoice_number' => $this->number,
        //     'reinvoice_date' => $this->invoice_date,
        //     'reinvoice_amount' => $this->total,
        // ]);
        // finché è un preavviso numero e data restano vuoti: la spesa non è ancora rifatturata;
        // li compila la conversione in fattura, che cambia numero e data e quindi ripassa da qui [Ticket 313]
        $isNotice = $this->isNotice();
        PostalExpense::where('reinvoice_id', $this->id)->update([                                           // update di massa: non scatena gli hook della spesa (avanzamento passaggi, creazione voce)
            'reinvoice_number' => $isNotice ? null : $this->number,
            'reinvoice_date' => $isNotice ? null : $this->invoice_date,
            'reinvoice_amount' => $this->total,
        ]);
    }

    // Aggiorna il totale della note di credito riferite alla fattura
    public function updateTotalNotes(): void
    {
        // $notRound = BankAccount::find($this->bank_account_id)?->name != 'Giroconto';
        // if($this->client?->type?->value == 'public' && $notRound)
        //     $total = $this->creditNotes()->sum('no_vat_total');
        // else
        //     $total = $this->creditNotes()->sum('total');
        $total = $this->creditNotes()->sum('total');
        $this->total_notes = $total;
        $this->save();
    }

    /**
     * Relazioni che impediscono l'eliminazione del documento, con le etichette
     * (singolare, plurale) usate nel messaggio mostrato all'utente.
     * Le voci (invoiceItems) non sono incluse: sono parte del documento e vengono
     * eliminate in cascata dal database.
     */
    /** Cache per singola istanza dei collegamenti bloccanti già calcolati */
    protected ?array $deletionBlockers = null;

    protected const DELETION_BLOCKING_RELATIONS = [
        'children' => ['documento collegato', 'documenti collegati'],
        'activePayments' => ['pagamento registrato', 'pagamenti registrati'],
        'sdiNotifications' => ['notifica SdI', 'notifiche SdI'],
        'sdiRequests' => ['richiesta SdI', 'richieste SdI'],
        'postalExpenses' => ['spesa postale rifatturata', 'spese postali rifatturate'],
    ];

    /**
     * Elenco descrittivo dei collegamenti che bloccano l'eliminazione del documento.
     * Usa i conteggi già caricati (loadCount/withCount) se disponibili.
     */
    public function getDeletionBlockers(): array
    {
        // I callback del modale interrogano il record più volte per singolo render
        if (!is_null($this->deletionBlockers)) {
            return $this->deletionBlockers;
        }

        $blockers = [];

        foreach (static::DELETION_BLOCKING_RELATIONS as $relation => [$singular, $plural]) {
            $countAttribute = Str::snake($relation) . '_count';
            $count = (int) ($this->$countAttribute ?? $this->$relation()->count());

            if ($count > 0) {
                $blockers[] = $count . ' ' . ($count === 1 ? $singular : $plural);
            }
        }

        return $this->deletionBlockers = $blockers;
    }

    /**
     * Motivo per cui il documento non è eliminabile, oppure null se lo è.
     */
    public function getDeletionBlockReason(): ?string
    {
        $blockers = $this->getDeletionBlockers();

        if (empty($blockers)) {
            return null;
        }

        $last = array_pop($blockers);
        $list = empty($blockers) ? $last : implode(', ', $blockers) . ' e ' . $last;

        return "Il documento non può essere eliminato perché è collegato a: {$list}."
            . ' Elimina prima gli elementi collegati.';
    }

    public function isDeletable(): bool
    {
        return is_null($this->getDeletionBlockReason());
    }

    protected static function booted()
    {
        static::creating(function ($invoice) {
            // $invoice->contract_detail_id = $invoice->updatedContract()?->id; // Cristallizza nella fattura lo stato dei dettagli del contratto
            $invoice->flow = 'out';                                         // Indica che la fattura è stata creata col nuovo programma
            $invoice->user_id = Auth::id();                                 // Registro l'utente che crea la fattura
            if ($invoice->docType?->name == 'TD00') {
                $invoice->sdi_status = SdiStatus::PREAVVISO;
            }
            
            if ($invoice->docType?->name == 'TD99') {
                $invoice->sdi_status = SdiStatus::QUADRATURA;
            }
        });

        static::created(function ($invoice) {
            if ($invoice->invoice) {

                $items = $invoice->invoice->invoiceItems()->where('auto', false)->get();    // Creo le voci della nota di credito copiando solo le voci manuali
                foreach($items as $item){
                    $newItem = $item->replicate();
                    $newItem->invoice_id = $invoice->id;
                    // if($invoice->reversal_group_type && $invoice->reversal_group_type == ReversalGroupType::PARTIAL){
                    //     $newItem->invoice_element_id = $item->invoice_element_id ?? null;
                    //     $newItem->description = $item->description ?? null;
                    //     $newItem->transaction_type = $item->transaction_type ?? null;
                    //     $newItem->start_date = $item->start_date ?? null;
                    //     $newItem->end_date = $item->end_date ?? null;
                    //     $newItem->code = $item->code ?? null;
                    //     $newItem->quantity = $data['duplicate_amounts'] ? $item->quantity : null;
                    //     $newItem->measure_unit = $data['duplicate_amounts'] ? $item->measure_unit : null;
                    //     $newItem->unit_price = $data['duplicate_amounts'] ? $item->unit_price : null;
                    //     $newItem->amount = $data['duplicate_amounts'] ? $item->amount : 0.00;
                    //     $newItem->taxable = $data['duplicate_amounts'] ? $item->taxable : 0.00;
                    //     $newItem->total = $data['duplicate_amounts'] ? $item->total : 0.00;
                    //     $newItem->vat_code_type = $item->vat_code_type ?? null;
                    //     $newItem->auto = $item->auto ?? null;
                    //     $newItem->is_with_vat = $item->is_with_vat ?? null;
                    // }
                    $newItem->save();
                }

                if (isset($newItem)) {                                      // Rigenero le voci automatiche (bollo, riepiloghi IVA, casse previdenziali, ritenute)
                    $newItem->checkStampDuty();
                    $newItem->autoInsert();
                }

                $invoice->invoice->updateTotalNotes();                      // Tiene aggiornato il totale delle note di credito della fattura parent (nel caso di nota di credito) se creata una nuova

                if($invoice->invoice->sdi_status === SdiStatus::RIFIUTO_EMESSO) {       // Aggiornamento stato SDI fattura stornata a "Emessa nota di credito"
                    $invoice->invoice->update([
                        'sdi_status' => SdiStatus::RIFIUTO_NOTA,
                    ]);
Log::info('Aggiornamento stato SDI fattura stornata a "Emessa nota di credito"');
                }
            }

            // if($invoice->docType?->name == 'TD00'){                                         // Se è preavviso
            //     $invoice->update([
            //         'sdi_status' => SdiStatus::PREAVVISO,
            //     ]);
            // }
            
            // if($invoice->docType?->name == 'TD99'){                                         // Se è quadratura
            //     $invoice->update([
            //         'sdi_status' => SdiStatus::QUADRATURA,
            //     ]);
            // }
        });

        static::updating(function ($invoice) {
            if($invoice->invoice){                                          // Rendo rifatturabili le spese di notifica in una nota di credito (usato in creazione nota di credito normale)
                $postalExpenseItems = $invoice->invoiceItems()->whereNotNull('postal_expense_id')->get() ?? [];
                foreach ($postalExpenseItems as $item) {
                    $postalExpense = PostalExpense::find($item->postal_expense_id);
                    $postalExpense->update([
                        'reinvoice_id' => null,
                        'reinvoice_number' => null,
                        'reinvoice_date' => null,
                        'reinvoice_amount' => null,
                        'reinvoice_insert_user_id' => null,
                        'reinvoice_insert_date' => null
                    ]);
                }
            }
        });

        static::updated(function ($invoice) {
            if ($invoice->invoice) {
                $invoice->invoice->updateTotalNotes();                      // Tiene aggiornato il totale delle note di credito della fattura parent (nel caso di nota di credito) se modificata una esistente
            }
        });

        static::saved(function ($invoice) {
            static::checkContractValidity($invoice);
            static::checkBudgetExceeded($invoice);

            // if ($invoice->wasChanged(['number', 'invoice_date', 'total'])) {                                // totale ricalcolato, fattura numerata o data modificata:
            if ($invoice->wasChanged(['number', 'invoice_date', 'total', 'doc_type_id'])) {                 // anche cambio di tipo: conversione del preavviso in fattura [Ticket 313]
                $invoice->syncPostalExpensesReinvoice();                                                     // riallineo le spese di notifica rifatturate con questa fattura
            }
        });

        static::saving(function ($invoice) {
            if(empty($invoice->tax_type))
                $invoice->tax_type = '';
        });

        static::deleting(function ($invoice) {
            // Rete di sicurezza: nessun documento con elementi collegati può essere eliminato,
            // anche se la cancellazione arriva da un punto diverso dal pannello.
            // Le voci non bloccano: le elimina il database in cascata.
            if (!$invoice->isDeletable()) {
                return false;
            }
        });

        static::deleted(function ($invoice) {
            if ($invoice->invoice) {
                $postalExpenseItems = $invoice->invoice->invoiceItems()->whereNotNull('postal_expense_id')->get() ?? [];
                foreach ($postalExpenseItems as $item) {
                    $postalExpense = PostalExpense::find($item->postal_expense_id);
                    $postalExpense->update([
                        'reinvoice_id' => $invoice->invoice->id,
                        'reinvoice_number' => $invoice->invoice->number,
                        'reinvoice_date' => $invoice->invoice->invoice_date,
                        'reinvoice_amount' => $invoice->invoice->total,
                        'reinvoice_insert_user_id' => Auth::id(),
                        'reinvoice_insert_date' => today()
                    ]);
                }
                $invoice->invoice->updateTotalNotes();                      // Tiene aggiornato il totale delle note di credito della fattura parent (nel caso di nota di credito) se eliminata una esistente
            }
        });
    }

    // Crea l'array di dati per la sezione riepiloghi IVA
    public function vatResume(): array
    {
        $vats = [];
        // $items = $this->invoiceItems instanceof \Illuminate\Support\Collection
        //     ? $this->invoiceItems->where('auto', false)
        //     : $this->invoiceItems()->where('auto', false)->get();
        $items = $this->invoiceItems()
            ->where('auto', false)
            ->get();

        // dd($items);

        foreach ($items as $item) {
            $rate = $item->vat_code_type->value;
            // $notRound = BankAccount::find($this->bank_account_id)?->name != 'Giroconto';
            if (!isset($vats[$rate])) {
                $vats[$rate] = [
                    'norm' => $item->vat_code_type->getRate() == '0'
                                // ? 'ART. 15 DPR 633/72'
                                ? $item->vat_code_type->getNorm()
                                // : (($this->client?->type?->value == 'public' && $notRound)                          // VECCHIO CONTROLLO
                                : ((!$this->is_total_with_vat)                                                      // NUOVO CONTROLLO USANDO is_total_with_vat
                                    ? 'S (scissione dei pagamenti)'
                                    : (($this->company->fiscalProfile->tax_regime->value == 'rf16' || $this->company->fiscalProfile->tax_regime->value == 'rf17')
                                        ? 'D (esigibilità differita)'
                                        : 'I (esigibilità immediata)')),
                    // 'norm' => $item->vat_code_type->getRate() == '0'
                    //             ? 'ART. 15 DPR 633/72'
                    //             :  $this->vat_enforce_type?->getCode()."(".$this->vat_enforce_type?->getLabel().")",
                    '%' => $item->vat_code_type->getRate() == '0' ? $item->vat_code_type->getCode() : $item->vat_code_type->getRate(),
                    'taxable' => 0,
                    'vat' => 0,
                    'total' => 0,
                    'free' => $item->vat_code_type->getRate() == '0'
                ];
            }
            $vats[$rate]['taxable'] += $item->amount;
            // if($item->invoice->client?->type == ClientType::PRIVATE)
                $vats[$rate]['vat'] += $item->amount * ($item->vat_code_type->getRate() / 100);
            // else if($item->invoice->client?->type == ClientType::PUBLIC){
                // $vats[$rate]['vat'] += $item->total - $item->amount;
                // $vats[$rate]['vat'] += 0;
            // }
            $vats[$rate]['total'] += $item->total;
        }
        // dd($vats);
        return $vats;
    }

    // Calcola imponibile per casse previdenziali e ritenute
    public function getTaxable()
    {
        $taxRegime = $this->company->fiscalProfile->tax_regime->value;
        $base = 0;
        $items = $this->invoiceItems instanceof \Illuminate\Support\Collection
            ? $this->invoiceItems->where('auto', false)
            : $this->invoiceItems()->where('auto', false)->get();
        foreach ($items as $item) {
            $vatCodeType = $item->vat_code_type;
            $vatRate = floatval($item->vat_code_type?->getRate() ?? 0);

            // Regime ordinario/semplificato: considera solo righe con IVA > 0
            if ($taxRegime !== 'rf19' && $vatRate > 0) {
                $base += floatval($item->amount);
            }
            // Regime forfettario: considera tutte le righe tranne N1 (VC06, VC06A)
            elseif ($taxRegime === 'rf19' &&
                    !in_array($vatCodeType, [VatCodeType::VC06, VatCodeType::VC06A])) {
                $base += floatval($item->amount);
            }
        }
        return $base;
    }

    // Crea l'array di dati per la sezione delle casse previdenziali
    public function getFundBreakdown(): array
    {
        $results = [];

        // Recupera il regime fiscale dell'azienda
        $taxRegime = $this->company->fiscalProfile->tax_regime->value;

        $selectedIds = is_array($this->social_contributions) ? $this->social_contributions : [];

        // $contributions = $this->company->socialContributions;dd($contributions);
        // Filtra le socialContributions
        $contributions = $this->company->socialContributions->filter(function ($item) use ($selectedIds) {
            return in_array($item->id, $selectedIds);
        });
        // dd($contributions);

        // Itera sulle casse previdenziali selezionate tra quelle associate all'azienda
        foreach ($contributions as $contribution) {
            $taxablePerc = floatval($contribution->taxable_perc); // Percentuale imponibile (es. 100)
            $rate = floatval($contribution->rate); // Aliquota cassa (es. 4% per INPS)
            $fundCode = $contribution->fund->getCode(); // Codice SdI (es. TC22 per INPS)
            $fundDescription = $contribution->fund->getDescription(); // Descrizione (es. INPS)
            $vatCode = $contribution->vat_code; // Codice IVA per il contributo (es. VC01 per 22%)

            // Calcola l'imponibile per la cassa
            // $base = 0;
            // foreach ($this->invoiceItems as $item) {
            //     $vatCodeType = $item->vat_code_type;
            //     $vatRate = floatval($item->vat_code_type->getRate());

            //     // Regime ordinario/semplificato: considera solo righe con IVA > 0
            //     if ($taxRegime !== 'rf19' && $vatRate > 0) {
            //         $base += floatval($item->amount);
            //     }
            //     // Regime forfettario: considera tutte le righe tranne N1 (VC06, VC06A)
            //     elseif ($taxRegime === 'rf19' &&
            //             !in_array($vatCodeType, [VatCodeType::VC06, VatCodeType::VC06A])) {
            //         $base += floatval($item->amount);
            //     }
            // }
            $base = $this->getTaxable();

            // Calcola l'imponibile effettivo e il contributo
            $taxableBase = round($base * ($taxablePerc / 100), 2);                                  // Imponibile effettivo in base a % imponibile indicata
            $amount = round($taxableBase * ($rate / 100), 2);                                       // Importo contributo

            // Calcola l'IVA sul contributo, se applicabile
            $vatRate = $vatCode ? floatval($vatCode->getRate()) : 0;                                // Aliquota IVA cassa previdenziale
            $vatAmount = ($taxRegime !== 'rf19' && $vatRate > 0)                                    // Importo IVA cassa previdenziale
                ? round($amount * ($vatRate / 100), 2)
                : 0;
            $vatCodeValue = $vatCode->getRate() == 0 ? $vatCode->getCode() : $vatCode->getRate();   // %IVA

            // Prepara i dati per la stampa e l'XML SdI
            $results[] = [
                'fund_code' => $fundCode,                                                           // es. TC22
                'fund' => "{$contribution->fund->forPrint()}",                                      // es. TC22 (INPS)
                'vat_code' => $vatCode?->value,                                                     // es. vc01
                '%' => $vatCodeValue,                                                               // Aliquota IVA o codice esenzione
                'rate' => $rate,                                                                    // % contributo
                'taxable_base' => $taxableBase,                                                     // Imponibile cassa
                'amount' => $amount,                                                                // Contributo previdenziale
                'vat' => $vatAmount,                                                                // Importo IVA sul contributo
            ];
        }

        return $results;
    }

    // Aggiorna l'array di dati per la sezione riepiloghi IVA con i dati delle casse previdenziali
    public function updateResume($vats, $funds): array
    {
        foreach ($vats as &$vat) {
            foreach ($funds as $fund) {
                if ($fund['%'] == $vat['%']) {
                    $vat['taxable'] += $fund['amount'];
                }
            }
            if (!$vat['free']) {
                $vat['vat'] = $vat['taxable'] * ((int) $vat['%'] / 100);
            }
            $vat['total'] = $vat['taxable'] + $vat['vat'];
        }
        return $vats;
    }

    // Verifica se ci sono le condizioni per inserire l'imposta di bollo (gli importi esenti IVA sono uguali o superiori al valore indicato) e nel caso lo fa
    public function invoiceCheckStampDuty()
    {
        $stampDuty = $this->company->stampDuty;
        if($stampDuty->active){
            $vats = $this->vatResume();
            // dd($vats);
            $free = 0;
            $insert = true;
            foreach($vats as $key => $vat){
                if($key == 'vc06a') {                                       // bollo già presente: non va reinserito né conteggiato negli importi esenti
                    $insert = false;
                    continue;
                }
                if($vat['free']) $free += $vat['taxable'];
            }
            // Log::info('Controllo imposta di bollo___________________________________________________________________________________________');
            // Log::info('Importo esente da IVA: ' . $free);
            // Log::info('Limite bollo: ' . $stampDuty->value);
            if($free >= $stampDuty->value){
                if($insert){                                                // inserisce il bollo solo se non è già presente
                    $a = [
                        'invoice_id' => $this->id,
                        'invoice_element_id' => null,
                        'description' => $stampDuty->row_description,
                        'amount' => (string) $stampDuty->amount,
                        'vat_code_type' => 'vc06a'
                    ];
                    $item = InvoiceItem::create($a);
                    $item->calculateTotal();
                    $item->save();
                    return $item;
                }
            } else {
                // Le condizioni NON sono soddisfatte: elimina l'eventuale voce di bollo
                InvoiceItem::where('invoice_id', $this->id)
                    ->where('vat_code_type', 'vc06a')
                    ->delete();
            }
        }
    }

    public function calculateNextInvoiceNumber(): ?int
    {
        $year = $this->year;
        $sectionalId = $this->sectional_id;
        $art73 = $this->art_73;
        $invoiceDate = $this->invoice_date;

        if ($art73) {
            $maxNumber = \App\Models\Invoice::where('invoice_date', $invoiceDate)
                ->where('art_73', true)
                ->where('company_id', Filament::getTenant()->id)
                ->max('number');

            if ($maxNumber !== null) {
                return $maxNumber + 1;
            }

            return 1;
        }
        else if ($year && $sectionalId) {
            $maxNumber = \App\Models\Invoice::where('year', $year)
                ->where('sectional_id', $sectionalId)
                ->where('company_id', Filament::getTenant()->id)
                ->max('number');

            if ($maxNumber !== null) {
                return $maxNumber + 1;
            }

            $sectional = \App\Models\Sectional::find($sectionalId);
            return $sectional?->progressive;
        }

        return null;
    }

    public function invoiceNumber()
    {
        if($this->art_73) {
            $number = "";
            $date = $this->invoice_date;
            for($i=strlen($this->number);$i<3;$i++)
            {
                $number.= "0";
            }
            $number = $number.$this->number;
            return $number."/".$date;
        }
        else if($this->number === null || !$this->sectional_id || !$this->year)
            return null;
        else{
            $number = "";
            $sectional = Sectional::find($this->sectional_id)->description;
            for($i=strlen($this->number);$i<3;$i++)
            {
                $number.= "0";
            }
            $number = $number.$this->number;
            return $number."/".$sectional."/".$this->year;
        }
    }

    private static function checkContractValidity($invoice)
    {
        if (!$invoice->contract_id) return;

        $contract = $invoice->contract;

        $cacheKey = "contract_expired_{$contract->id}";                                      // recupero lo stato precedente (uso cache per evitare notifiche duplicate)
        $contractExpiredNotified = cache()->has($cacheKey);

        if (!$contract) return;
        else if($contract->closed && !$contractExpiredNotified) {
            Notification::make()
                ->title('La voce è stata inserita in una fattura che fa riferimento ad un contratto chiuso')
                ->danger()
                ->duration(6000)
                ->send();

            cache()->put($cacheKey, true, now()->addSeconds(5));                            // memorizzo in cache per bloccare duplicazione dovuta a update concatenati
        }
    }

    private static function checkBudgetExceeded($invoice)
    {
        if (!$invoice->contract_id) return;

        $contract = $invoice->contract;
        if (!$contract) return;

        // $notRound = BankAccount::find($invoice->bank_account_id)?->name != 'Giroconto';
        // $query = Invoice::where('contract_id', $contract->id)                               // calcolo il totale fatturato
        //     ->where('flow', 'out');                                                         // non necessario perchè le invoice legate ai NewContract sono tutte con flow = 'out'
        // if($contract->client?->type == ClientType::PUBLIC && $notRound)
        //     $totalInvoiced = $query->sum('no_vat_total') ?? 0;                              // se contratto con PA sommo il totale senza iva
        // else
        //     $totalInvoiced = $query->sum('total') ?? 0;                                     // se contratto con privato sommo il totale con iva

        $imponibile = Invoice::where('contract_id', $invoice->contract_id)                     // calcolo il totale imponibile fatturato
            ->selectRaw('SUM(CASE WHEN parent_id IS NULL THEN no_vat_total ELSE -no_vat_total END) as total')
            ->value('total') ?? 0;

        $iva = Invoice::where('contract_id', $invoice->contract_id)                            // calcolo il totale iva fatturato
            ->selectRaw('SUM(CASE WHEN parent_id IS NULL THEN vat ELSE -vat END) as total')
            ->value('total') ?? 0;

        $totalInvoiced = $imponibile + $iva;  

        $limit = $contract->amount;

        $cacheKey = "budget_exceeded_{$contract->id}";                                      // recupero lo stato precedente (uso cache per evitare notifiche duplicate)
        $budgetExceededNotified = cache()->has($cacheKey);

        if ($totalInvoiced > $limit && !$budgetExceededNotified) {                          // supera il budget e non è stato ancora notificato
            Notification::make('exceed')
                ->title('Budget contratto superato')
                ->body("
                    <strong>Contratto:</strong> {$contract->office_name} ({$contract->office_code})<br>
                    <strong>Budget:</strong> " . number_format($limit, 2, ',', '.') . " €<br>
                    <strong>Totale fatturato:</strong> " . number_format($totalInvoiced, 2, ',', '.') . " €
                ")
                ->danger()
                ->duration(6000)
                // ->persistent()
                ->send();

            // cache()->put($cacheKey, true, now()->addDay());
            cache()->put($cacheKey, true, now()->addSeconds(5));                            // memorizzo in cache per bloccare duplicazione dovuta a update concatenati
        }
        // cache()->forget("budget_exceeded_{$contract->id}");
    }
}
