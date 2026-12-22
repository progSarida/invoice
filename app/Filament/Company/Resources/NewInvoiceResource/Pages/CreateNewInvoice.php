<?php

namespace App\Filament\Company\Resources\NewInvoiceResource\Pages;

use App\Enums\VatCodeType;
use Carbon\Carbon;
use Filament\Actions;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use Illuminate\Database\Eloquent\Model;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use App\Filament\Company\Resources\NewInvoiceResource;
use App\Models\NewContract;
use App\Models\PostalExpense;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateNewInvoice extends CreateRecord
{
    protected static string $resource = NewInvoiceResource::class;
    protected static bool $canCreateAnother = false;                                            // Elimina il pulsante 'Salva & nuovo'
    protected ?bool $hasDatabaseTransactions = true;                                            // Fattura e voci salvate insieme: se una voce fallisce non resta una fattura a metà

    public function getTitle(): string
    {
        return "Nuova fattura";
    }

    /**
     * Dopo la creazione porto l'utente dove può proseguire il lavoro: se può modificare
     * la fattura lo mando in modifica, altrimenti sulla sola consultazione.
     */
    protected function getRedirectUrl(): string
    {
        $resource = static::getResource();
        $record = $this->getRecord();

        if ($resource::canEdit($record)) {
            return $resource::getUrl('edit', ['record' => $record]);
        }

        if ($resource::canView($record)) {
            return $resource::getUrl('view', ['record' => $record]);
        }

        return $resource::getUrl('index');
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // DISABILITATO TEMPORANEAMENTE PER INSERIMENTO VECCHIE FATTURE => POI DA RIPRISTINARE
        // if ( $data['timing_type'] === 'contestuale' && Carbon::parse($data['invoice_date'])->lt(now()->subDays(9) )) {      // controllo 9 giorni indietro data fattura contestuale
        //     Notification::make()
        //         ->body('La data della fattura non può essere più vecchia di 9 giorni.')
        //         ->danger()
        //         ->duration(5000)
        //         ->send();

        //     $this->halt();

        //     return $data;
        // }

        // Recupero l'anno dalla data fattura
        $invoiceDate = $data['invoice_date'] instanceof Carbon
            ? $data['invoice_date']
            : Carbon::parse($data['invoice_date']);

        $yearFromDate = $invoiceDate->format('Y');

        // Confronto con il campo 'year'
        if ($data['year'] != $yearFromDate) {
            Notification::make()
                    ->body("Attenzione: l'anno indicato ({$data['year']}) non coincide con l'anno della data fattura ({$yearFromDate}).")
                    ->danger()
                    ->duration(5000)
                    ->send();

                $this->halt();
        }

        if ( $data['timing_type'] === 'differita' && !empty($data['delivery_date']) ) {                                     // controllo 15 giorni mese successivo data fattura differita
            $deliveryDate = Carbon::parse($data['delivery_date']);
            $cutoff = $deliveryDate->copy()->addMonth()->day(15);

            if (now()->gt($cutoff)) {
                Notification::make()
                    ->body('Non puoi creare una fattura differita oltre il 15 del mese successivo alla data del DDT.')
                    ->danger()
                    ->duration(5000)
                    ->send();

                $this->halt();

                return $data;
            }
        }

        $last = Invoice::where('year',$data['year'])->where('sectional_id',$data['sectional_id'])->orderBy('number', 'desc')->first();
        if ($last && Carbon::parse($data['invoice_date'])->lt($last->invoice_date)) {                                       // controllo consistenza date fatture dello stesso sezionario
            Notification::make()
                // ->title('Data non valida')
                ->body('La data della nuova fattura non può essere anteriore a quella dell’ultima emessa per lo stesso sezionario.')
                ->danger()
                ->send();

            $this->halt();
        }

        if(!empty($data['contract_id']))
            $data['contract_detail_id'] = NewContract::find($data['contract_id'])?->lastDetail?->id;
        $data['flow'] = 'out';

        return $data;
    }

    // protected function handleRecordCreation(array $data): Model
    // {
    //     $data['company_id'] = filament()->getTenant()?->id;
    //     $record = Invoice::create($data);

    //     // GESTIONE VOCI NOTE DI CREDITO IN CASO DI LIMITE TEMPORALE PASSATO (1 anno)
    //     if($record->year_limit == 'si'){                                                                                    // nota soggetta a limite temporale
    //         // copio le voci della fattura da stornare ma applico vat_code_type 'vc00'
    //         $items = InvoiceItem::where('invoice_id', $record->parent_id)->get();
    //         foreach($items as $item){
    //             // creo un InvoiceItem con invoice_id == id nota creata e vat_code_type == 'vc00'
    //             InvoiceItem::create([
    //                 'invoice_id'            => $record->id,
    //                 'invoice_element_id'    => $item->invoice_element_id,
    //                 'description'           => $item->description,
    //                 'amount'                => $item->amount,
    //                 'total'                 => $item->amount,
    //                 'vat_code_type'         => 'vc00',
    //                 'is_with_vat'           => true
    //             ]);
    //         }
    //     }
    //     else if($record->year_limit == 'no'){                                                                               // nota non soggetta a limite temporale
    //         // copio le voci della fattura da stornare
    //         $items = InvoiceItem::where('invoice_id', $record->parent_id)->get();
    //         // controllo item parent?
    //         foreach($items as $item){
    //             // creo un InvoiceItem con invoice_id == id nota creata
    //             InvoiceItem::create([
    //                 'invoice_id'            => $record->id,
    //                 'invoice_element_id'    => $item->invoice_element_id,
    //                 'description'           => $item->description,
    //                 'amount'                => $item->amount,
    //                 'total'                 => $item->total,
    //                 'vat_code_type'         => $item->vat_code_type,
    //                 'is_with_vat'           => $item->is_with_vat
    //             ]);
    //         }
    //     }

    //     return $record;
    // }

    protected function handleRecordCreation(array $data): Model
    {
        $newItems = $data['new_invoice_items'] ?? [];               // voci inserite in creazione (non sono colonne della fattura)
        $newPostalExpenseIds = collect($data['new_postal_expenses'] ?? [])->pluck('id')->filter()->all();  // spese di notifica scelte in creazione
        unset($data['new_invoice_items'], $data['new_postal_expenses']);

        $data['company_id'] = filament()->getTenant()?->id;
        $record = Invoice::create($data);                           // l'hook 'created' copia già le voci della fattura stornata

        if (is_null($record->parent_id)) {                           // le note di credito usano le voci copiate dalla fattura stornata
            $item = null;
            foreach ($newItems as $itemData) {                       // stessa sequenza della CreateAction del RelationManager delle voci
                $itemData['invoice_id'] = $record->id;
                $item = InvoiceItem::create($itemData);
                $item->calculateTotal();
                $item->save();
            }

            $postalExpenses = collect();
            if (!empty($newPostalExpenseIds) && $record->contract_id) {
                $postalExpenses = PostalExpense::whereIn('id', $newPostalExpenseIds)
                    ->where('new_contract_id', $record->contract_id)  // solo spese del contratto della fattura
                    ->whereNull('reinvoice_id')                       // non già rifatturate nel frattempo
                    ->get();
            }
            foreach ($postalExpenses as $expense) {                  // stessa voce creata dall'azione 'Spese di notifica' del RelationManager delle voci
                $amount = ($expense->notify_amount ?? 0) + ($expense->mark_expense_amount ?? 0);
                $item = InvoiceItem::create([
                    'invoice_id' => $record->id,
                    'description' => 'Rimborsi escl.Art. 15 ex D.P.R. 633/72',
                    'amount' => $amount,
                    'total' => $amount,
                    'vat_code_type' => VatCodeType::VC06,
                    'auto' => false,
                    'postal_expense_id' => $expense->id
                ]);
            }

            if ($item) {
                $item->checkStampDuty();                             // bollo, riepiloghi, casse e ritenute calcolati una sola volta su tutte le voci
                $item->autoInsert();
                $record->refresh()->updateTotal();
            }

            foreach ($postalExpenses as $expense) {                  // collego le spese alla fattura (senza observer, come nel RelationManager)
                PostalExpense::withoutEvents(function () use ($expense, $record) {
                    $expense->update([
                        'reinvoice_id' => $record->id,
                        'reinvoice_number' => $record->number,
                        'reinvoice_date' => $record->invoice_date,
                        'reinvoice_amount' => $record->total,
                        'reinvoice_insert_user_id' => Auth::id(),
                        'reinvoice_insert_date' => today()
                    ]);
                });
            }
        }

        if ($record->year_limit == 'si') {                         // nota soggetta a limite temporale: voci senza IVA
            $items = $record->invoiceItems()->where('auto', false)->get()
                ->where('vat_code_type', '!=', VatCodeType::VC06A); // solo le voci manuali, escluso il bollo che viene rigenerato

            foreach ($items as $item) {
                $item->vat_code_type = 'vc00';
                $item->total = $item->amount;
                $item->is_with_vat = true;
                $item->save();
            }

            $record->invoiceItems()->where('auto', true)->delete();  // elimino le voci automatiche calcolate sulle aliquote originali (delete di massa: non scatena gli hook)

            if ($last = $items->last()) {                            // rigenero bollo, riepiloghi, casse e ritenute sulle nuove aliquote
                $last->checkStampDuty();
                $last->autoInsert();
            }
        }

        return $record;
    }
}
