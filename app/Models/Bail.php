<?php
namespace App\Models;

use App\Enums\BailStatus;
use App\Enums\BailType;
use App\Enums\TaxType;
use App\Support\BailAttachmentRenamer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Bail extends Model
{
    protected $fillable = [
        'client_id',                                                // id cliente
        'contract_id',                                              // id contratto
        'cig_code',                                                 // codice identificativo gara
        'tax_types',                                                // MODIFICA: Rinominato da 'tax_type' a 'tax_types' per supporto multiplo
        'insurance_id',                                             // assicurazione
        'agency_id',                                                // agenzia
        'bail_type',                                                // tipo polizza
        'bill_number',                                              // numero polizza
        'bill_date',                                                // data polizza
        'bill_attachment_path',                                     // percorso file polizza
        'condition_attachment_path',                                // percorso file condizioni
        // 'bill_start',                                               // inizio polizza
        // 'bill_deadline',                                            // scadenza polizza
        'year_duration',                                            // durata polizza
        'month_duration',                                           // durata polizza
        'day_duration',                                             // durata polizza
        'first_premium',                                            // importo premio iniziale
        'renewal_premium',                                          // importo premio per rinnovo
        // 'original_premium',                                         // importo
        // 'original_pay_date',                                        // data pagamento premio originario
        // 'bail_status',                                              // stato cauzione (Enum)
        'release_date',                                             // data rilascio
        // 'renew_premium',                                            // importo
        // 'renew_date',                                               // scadenza polizza
        // 'receipt_attachment_path',                                  // percorso file condizioni polizza
        // 'receipt_date',                                             // data ricevuta di quietanza
        'note',                                                     // note
    ];

    protected $casts = [
        'tax_types' => 'array',                                     // MODIFICA: Cambiato da 'TaxType::class' a 'array' per supporto multiplo
        // 'bail_status' => BailStatus::class,
        'bail_type' => BailType::class
    ];

    // MODIFICA: Aggiunto getter per tax_types
    public function getTaxTypesAttribute($value)
    {
        $values = is_string($value) ? json_decode($value, true) : $value;
        return array_map(function ($val) {
            return TaxType::from($val)->getLabel(); // Converte il valore enum in etichetta
        }, $values ?? []);
    }

    // MODIFICA: Aggiunto setter per tax_types
    public function setTaxTypesAttribute($values)
    {
        $this->attributes['tax_types'] = json_encode(array_map('strtolower', $values));
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function contract()
    {
        return $this->belongsTo(NewContract::class, 'contract_id');
    }

    public function insurance()
    {
        return $this->belongsTo(Insurance::class);
    }

    public function agency()
    {
        return $this->belongsTo(Agency::class);
    }

    public function bailDetails(){
        return $this->hasMany(BailDetail::class);
    }

    public function lastDetail()
    {
        return $this->hasOne(BailDetail::class, 'bail_id')->latestOfMany('bill_start');
    }

    /**
     * Cartella degli allegati della polizza: bail/bill-attachments/{Cliente}_{Numero} [Ticket 105]
     */
    public static function attachmentDirectory(?string $clientDenomination, ?string $billNumber): string
    {
        return 'bail/bill-attachments/' . static::attachmentBaseName($clientDenomination, $billNumber);
    }

    /**
     * Nome di un allegato della polizza: {Cliente}_{Numero}_{Documento}[_{parte}...].{estensione}, così il file si
     * riconosce anche nella sezione Allegati e negli zip, che mostrano solo il nome [Ticket 105].
     * Le parti vuote vengono saltate.
     */
    public static function attachmentFileName(?string $clientDenomination, ?string $billNumber, string $document, array $parts, string $extension): string
    {
        $parts = array_filter(array_map(fn ($part) => static::sanitizeFileNamePart((string) $part), $parts), fn ($part) => $part !== '');

        return implode('_', [static::attachmentBaseName($clientDenomination, $billNumber), $document, ...$parts]) . '.' . $extension;
    }

    /**
     * {Cliente}_{Numero}, ripuliti dai caratteri non validi nei nomi di file e cartelle
     */
    protected static function attachmentBaseName(?string $clientDenomination, ?string $billNumber): string
    {
        // il punto finale non è ammesso nei nomi di cartella (es. numero polizza che termina con un punto)
        return rtrim(static::sanitizeFileNamePart((string) $clientDenomination) . '_' . static::sanitizeFileNamePart((string) $billNumber), '.');
    }

    /**
     * Rende un testo utilizzabile nei nomi di file: le barre diventano trattini, gli altri caratteri non ammessi
     * (: * ? " < > | e di controllo) spazi; riduce gli spazi multipli e toglie quelli agli estremi
     */
    // protected static function sanitizeFileNamePart(string $value): string
    public static function sanitizeFileNamePart(string $value): string                              // usata anche per gli allegati dei pagamenti passivi [Ticket 295]
    {
        $value = preg_replace('/[\\\\\/]+/u', '-', $value);
        $value = preg_replace('/[:*?"<>|\x00-\x1F]+/u', ' ', $value);
        $value = preg_replace('/\s+/u', ' ', $value);

        return trim($value);
    }

    public function selectedDetail($date)
    {
        return $this->hasOne(BailDetail::class, 'bail_id')
                    ->where('bill_start', '<=', $date)
                    ->where('bill_deadline', '>=', $date)
                    ->first();
    }

    protected static function booted()
    {
        static::creating(function ($bail) {
            //
        });

        static::created(function ($bail) {
            //
        });

        static::updating(function ($bail) {
            //
        });

        static::saved(function ($bail) {

            $existB = Attachment::where('attachment_type', 'bail_bill')->where('element_id', $bail->id)->first();       // controllo se esiste l'allegato della polizza
            $existC = Attachment::where('attachment_type', 'bail_condition')->where('element_id', $bail->id)->first();  // controllo se esiste l'allegato delle condizioni
            // $existR = Attachment::where('attachment_type', 'bail_receipt')->where('element_id', $bail->id)->first();    // controllo se esiste l'allegato della ricevuta

            if($bail->bill_attachment_path){
                $filenameB = basename($bail->bill_attachment_path) ?: 'unknown';

                $dataB = [
                    'company_id' => \Filament\Facades\Filament::getTenant()->id,
                    'client_id' => $bail->client_id,
                    'contract_id' => $bail->contract?->id,
                    // 'element_table' => 'bails',
                    'element_id' => $bail->id,
                    'attachment_type' => 'bail_bill',
                    'attachment_filename' => $filenameB,
                    'attachment_date' => $bail->bill_date,
                    'attachment_upload_date' => today()->toDateString(),
                    'attachment_path' => $bail->bill_attachment_path,
                ];

                if (!$existB) { $billAttachment = Attachment::create($dataB); }
                else { $existB->update($dataB); }
            }
            else if($existB) { $existB->delete(); }

            if($bail->condition_attachment_path){
                $filenameC = basename($bail->condition_attachment_path) ?: 'unknown';

                $dataR = [
                    'company_id' => \Filament\Facades\Filament::getTenant()->id,
                    'client_id' => $bail->client_id,
                    'contract_id' => $bail->contract?->id,
                    // 'element_table' => 'bails',
                    'element_id' => $bail->id,
                    'attachment_type' => 'bail_condition',
                    'attachment_filename' => $filenameC,
                    'attachment_date' => $bail->bill_date,
                    'attachment_upload_date' => today()->toDateString(),
                    'attachment_path' => $bail->condition_attachment_path,
                ];

                if (!$existC) { $billAttachment = Attachment::create($dataR); }
                else { $existC->update($dataR); }
            }
            else if($existC) { $existC->delete(); }

            // if($bail->receipt_attachment_path){
            //     $filenameR = basename($bail->receipt_attachment_path) ?: 'unknown';

            //     $dataR = [
            //         'company_id' => \Filament\Facades\Filament::getTenant()->id,
            //         'client_id' => $bail->contract->client_id,
            //         'contract_id' => $bail->contract->id,
            //         // 'element_table' => 'bails',
            //         'element_id' => $bail->id,
            //         'attachment_type' => 'bail_receipt',
            //         'attachment_filename' => $filenameR,
            //         'attachment_date' => $bail->receipt_date,
            //         'attachment_upload_date' => today()->toDateString(),
            //         'attachment_path' => $bail->receipt_attachment_path,
            //     ];

            //     if (!$existR) { $billAttachment = Attachment::create($dataR); }
            //     else { $existR->update($dataR); }
            // }
            // else if($existR) { $existR->delete(); }

            // cambiati numero o cliente: i file della polizza e dei rinnovi prendono il nome nuovo; dopo
            // l'aggiornamento degli Allegati qui sopra, che usa ancora i percorsi caricati nel modello [Ticket 229]
            // (solo a salvataggio confermato: se una transazione venisse annullata, i file spostati non tornerebbero indietro)
            if (! $bail->wasRecentlyCreated && $bail->wasChanged(['bill_number', 'client_id'])) {
                DB::afterCommit(fn () => BailAttachmentRenamer::renameForBail($bail->id));
            }

        });

        static::deleting(function ($bail) {
            //
        });

        static::deleted(function ($bail) {
            $existB = Attachment::where('attachment_type', 'bail_bill')->where('element_id', $bail->id)->first();       // controllo se esiste l'allegato della polizza
            $existC = Attachment::where('attachment_type', 'bail_condition')->where('element_id', $bail->id)->first();  // controllo se esiste l'allegato delle condizioni
            // $existR = Attachment::where('attachment_type', 'bail_receipt')->where('element_id', $bail->id)->first();    // controllo se esiste l'allegato della ricevuta
            if($existB) { $existB->delete(); }
            // if($existC) { $existB->delete(); }
            if($existC) { $existC->delete(); }                                  // allegato delle condizioni, non della polizza [Ticket 105]
            // if($existR) { $existR->delete(); }
        });

    }
}
