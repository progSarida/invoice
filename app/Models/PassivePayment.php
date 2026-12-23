<?php

namespace App\Models;

use App\Enums\PiValidationStatus;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Auth;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class PassivePayment extends Model
{
    protected $fillable = [
        'company_id',
        'passive_invoice_id',
        'supplier_id',                                                          // sempre presente: preso dalla fattura o indicato a mano nei pagamenti anticipati
        'amount',
        'payment_date',
        'bank',
        'iban',
        'bank_account_id',
        'payment_type',
        'registration_date',
        'registration_user_id',
        'validated',
        'validation_date',
        'validation_user_id',
        // 'note'
        'note',
        'attachment_path',                                                      // allegato del pagamento [Ticket 295]
    ];

    protected $casts = [
        'payment_date' => 'date',
        'validated' => 'boolean',
        'validation_date' => 'date',
    ];

    public function company(){
        return $this->belongsTo(Company::class);
    }

    public function passiveInvoice(){
        return $this->belongsTo(PassiveInvoice::class, 'passive_invoice_id');
    }

    public function supplier(){
        return $this->belongsTo(Supplier::class);
    }

    /**
     * Pagamenti anticipati: registrati prima dell'arrivo della fattura, quindi senza fattura collegata
     */
    public function scopeAdvance($query)
    {
        return $query->whereNull('passive_payments.passive_invoice_id');
    }

    public function isAdvance(): bool
    {
        return is_null($this->passive_invoice_id);
    }

    public function bankAccount(){
        return $this->belongsTo(BankAccount::class);
    }

    public function registrationUser(){
        return $this->belongsTo(User::class, 'registration_user_id');
    }

    public function validationUser(){
        return $this->belongsTo(User::class, 'validation_user_id');
    }

    /**
     * Blocca il salvataggio di un pagamento su una fattura passiva non validata o con una
     * validazione che non ne consente il pagamento (stato diverso da 'ok'). Vale per qualsiasi
     * punto di inserimento, oltre ai controlli già presenti nelle pagine [Ticket 284]
     */
    protected static function ensureInvoiceIsPayable(PassivePayment $payment): void
    {
        if (is_null($payment->passive_invoice_id)) {                            // pagamento anticipato: non c'è ancora una fattura da controllare
            return;
        }

        $invoice = PassiveInvoice::with('piValidation')->find($payment->passive_invoice_id);

        if ($invoice?->piValidation?->pi_validation_status !== PiValidationStatus::OK) {
            throw ValidationException::withMessages([
                'passive_invoice_id' => 'Non è possibile registrare il pagamento: la fattura non è validata per il pagamento.',
            ]);
        }
    }

    /**
     * Data più recente tra i pagamenti della fattura, escluso il pagamento indicato (in modifica o in
     * eliminazione), considerando la sua nuova data se ancora da salvare; null se non ne restano [Ticket 285]
     */
    public static function latestPaymentDate(?int $invoiceId, ?int $excludeId = null, $newDate = null): ?string
    {
        $dates = collect([
            static::where('passive_invoice_id', $invoiceId)
                ->when($excludeId, fn ($query) => $query->whereKeyNot($excludeId))
                ->max('payment_date'),
        ]);

        if ($newDate) { $dates->push(\Carbon\Carbon::parse($newDate)->toDateString()); }

        return $dates->filter()->max();
    }

    /**
     * Il fornitore del pagamento è quello della fattura, se presente; senza fattura (pagamento
     * anticipato) deve essere indicato a mano.
     */
    protected static function syncSupplier(PassivePayment $payment): void
    {
        if ($payment->passive_invoice_id) {
            $payment->supplier_id = PassiveInvoice::whereKey($payment->passive_invoice_id)->value('supplier_id');
        }

        if (is_null($payment->supplier_id)) {
            throw ValidationException::withMessages([
                'supplier_id' => 'Indicare la fattura o, per un pagamento anticipato, il fornitore.',
            ]);
        }
    }

    /**
     * Cartella degli allegati dei pagamenti del fornitore: passive-payments/{Fornitore} [Ticket 295]
     */
    public static function attachmentDirectory(?int $supplierId): string
    {
        $supplier = Bail::sanitizeFileNamePart((string) Supplier::whereKey($supplierId)->value('denomination'));

        // il punto finale non è ammesso nei nomi di cartella
        return 'passive-payments/' . (rtrim($supplier, '.') ?: 'Senza fornitore');
    }

    /**
     * Nome dell'allegato: {Fornitore}_{numero fattura o 'Anticipato'}_Pagamento_{data}.{estensione}, così il file
     * si riconosce anche fuori dall'applicazione; se il nome è già usato nella cartella aggiunge _2, _3, ... [Ticket 295]
     */
    public static function attachmentFileName(?int $supplierId, ?int $invoiceId, $paymentDate, string $extension): string
    {
        $parts = [
            Bail::sanitizeFileNamePart((string) Supplier::whereKey($supplierId)->value('denomination')),
            $invoiceId ? Bail::sanitizeFileNamePart((string) PassiveInvoice::whereKey($invoiceId)->value('number')) : 'Anticipato',
            'Pagamento',
            $paymentDate ? Carbon::parse($paymentDate)->format('Y-m-d') : '',
        ];
        $base = implode('_', array_filter($parts, fn ($part) => $part !== ''));

        $directory = static::attachmentDirectory($supplierId);
        $name = "{$base}.{$extension}";
        for ($i = 2; Storage::exists("{$directory}/{$name}"); $i++) {
            $name = "{$base}_{$i}.{$extension}";
        }

        return $name;
    }

    /**
     * Cancella dal disco un allegato non più collegato al pagamento [Ticket 295]
     */
    protected static function deleteAttachmentFile(?string $path): void
    {
        if (filled($path) && Storage::exists($path)) {
            Storage::delete($path);
        }
    }

    protected static function booted()
    {
        static::saving(function ($payment) {
            static::syncSupplier($payment);                                     // fornitore dalla fattura o obbligatorio se manca la fattura
        });

        // allegato rimosso o sostituito: il file precedente viene cancellato dal disco [Ticket 295]
        static::updated(function ($payment) {
            if ($payment->wasChanged('attachment_path')) {
                static::deleteAttachmentFile($payment->getOriginal('attachment_path'));
            }
        });

        // pagamento eliminato: con lui il suo allegato [Ticket 295]
        static::deleted(function ($payment) {
            static::deleteAttachmentFile($payment->attachment_path);
        });

        static::creating(function ($payment) {
            static::ensureInvoiceIsPayable($payment);                           // fattura validata per il pagamento [Ticket 284]

            $payment->company_id = Filament::getTenant()?->id;
            $payment->registration_date = now()->toDateString();
            $payment->registration_user_id = Auth::id();
        });

        static::created(function ($payment) {
            if ($payment->passiveInvoice) {
                $payment->passiveInvoice->total_payment += $payment->amount;
                // $payment->passiveInvoice->last_payment_date = $payment->payment_date;
                if ( is_null($payment->passiveInvoice->last_payment_date) || $payment->passiveInvoice->last_payment_date < $payment->payment_date ) {
                    $payment->passiveInvoice->last_payment_date = $payment->payment_date;
                }
                $payment->passiveInvoice->save();
            }
        });

        static::updating(function ($payment) {
            if ($payment->isDirty('passive_invoice_id')) {
                static::ensureInvoiceIsPayable($payment);                       // spostato su un'altra fattura: deve essere validata [Ticket 284]
            }

            // $payment->registration_date = now()->toDateString();
            // $payment->registration_user_id = Auth::id();
            $updatedInvoice = false;
            $invoice = $payment->passiveInvoice;

            // cambio di fattura (es. collegamento di un pagamento anticipato): tolgo l'importo originale
            // dalla fattura precedente, se c'era, e lo aggiungo alla nuova
            if ($payment->isDirty('passive_invoice_id')) {
                $oldInvoice = PassiveInvoice::find($payment->getOriginal('passive_invoice_id'));
                if ($oldInvoice) {
                    $oldInvoice->total_payment -= $payment->getOriginal('amount');
                    $oldInvoice->last_payment_date = static::latestPaymentDate($oldInvoice->id, $payment->id);   // ricalcolata senza questo pagamento [Ticket 285]
                    $oldInvoice->save();
                }

                $invoice = PassiveInvoice::find($payment->passive_invoice_id);
                $payment->setRelation('passiveInvoice', $invoice);
                if ($invoice) {
                    $invoice->total_payment += $payment->amount;
                    if (is_null($invoice->last_payment_date) || $invoice->last_payment_date < $payment->payment_date) {
                        $invoice->last_payment_date = $payment->payment_date;
                    }
                    $invoice->save();
                }
                $invoice = null;                                                // totali già aggiornati: salto i controlli successivi su importo e data
            }

            if ($payment->isDirty('amount') && $invoice) {
                $originalAmount = $payment->getOriginal('amount');
                $invoice->total_payment = $invoice->total_payment - $originalAmount + $payment->amount;
                $updatedInvoice = true;
            }

            // if ($payment->isDirty('payment_date') && $invoice && $invoice->last_payment_date < $payment->payment_date) {
            //     $invoice->last_payment_date = $payment->payment_date;
            //     $updatedInvoice = true;
            // }
            if ($payment->isDirty('payment_date') && $invoice) {                // ricalcolata anche se la data viene anticipata [Ticket 285]
                $invoice->last_payment_date = static::latestPaymentDate($invoice->id, $payment->id, $payment->payment_date);
                $updatedInvoice = true;
            }

            if($updatedInvoice) { $invoice->save(); }

            if(!$payment->validated) {
                $payment->validation_date = null;
                $payment->validation_user_id = null;
            }
        });

        static::deleting(function ($payment) {
            if ($payment->passiveInvoice) {
                $payment->passiveInvoice->total_payment -= $payment->amount;
                $payment->passiveInvoice->last_payment_date = static::latestPaymentDate($payment->passive_invoice_id, $payment->id);   // ricalcolata sui pagamenti rimasti, null se non ce ne sono [Ticket 285]
                $payment->passiveInvoice->save();
            }
        });

    }
}
