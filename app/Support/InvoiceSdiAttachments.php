<?php

namespace App\Support;

use App\Models\Invoice;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Allegati che possono essere trasmessi allo SDI insieme a una fattura attiva [Ticket 331]:
 * - i file caricati sulla fattura ("Carica allegati"), nella cartella invoices/attachments/{id};
 * - i file delle spese di notifica rifatturate con la fattura (atto, notifica, rifatturazione).
 *
 * Gli allegati viaggiano dentro l'XML della fattura (blocco FatturaElettronicaBody/Allegati),
 * quindi contano nel limite di dimensione del file accettato dallo SDI.
 */
class InvoiceSdiAttachments
{
    /**
     * Dimensione massima del file fattura accettato dallo SDI (5 MB), allegati compresi
     */
    public const MAX_FILE_BYTES = 5 * 1024 * 1024;

    /**
     * Spazio riservato al resto dell'XML della fattura (dati, voci, riepiloghi)
     */
    protected const XML_MARGIN_BYTES = 100 * 1024;

    /**
     * Cartella dei file caricati sulla fattura (la stessa usata da "Carica allegati")
     */
    public static function directory(Invoice $invoice): string
    {
        return 'invoices/attachments/' . $invoice->id;
    }

    protected static function disk(): string
    {
        return config('filesystems.default');
    }

    /**
     * Allegati disponibili per l'invio: [percorso => ['label' => ..., 'description' => ...]].
     * Sono considerati solo i file presenti sul disco.
     */
    public static function candidates(Invoice $invoice): array
    {
        $disk = static::disk();
        $candidates = [];

        // file caricati sulla fattura
        foreach (Storage::disk($disk)->files(static::directory($invoice)) as $path) {
            $candidates[$path] = [
                'label' => basename($path),
                'description' => pathinfo($path, PATHINFO_FILENAME),
            ];
        }

        // file delle spese di notifica (non per le note di credito, come previsto dal codice originario)
        if (!in_array($invoice->docType?->name, ['TD04', 'TD20'])) {
            foreach ($invoice->postalExpenses as $expense) {
                $files = [
                    $expense->act_attachment_path => 'Allegato atto',
                    $expense->notify_attachment_path => 'Allegato notifica',
                    $expense->reinvoice_attachment_path => 'Fattura rifatturazione',
                ];

                foreach ($files as $path => $description) {
                    if (blank($path) || isset($candidates[$path]) || !Storage::disk($disk)->exists($path)) {
                        continue;
                    }
                    $candidates[$path] = [
                        'label' => $description . ': ' . basename($path),
                        'description' => $description,
                    ];
                }
            }
        }

        return $candidates;
    }

    /**
     * Opzioni per la scelta degli allegati da trasmettere: [percorso => etichetta con dimensione]
     */
    public static function options(Invoice $invoice): array
    {
        $disk = static::disk();

        return collect(static::candidates($invoice))
            ->mapWithKeys(fn (array $candidate, string $path) => [
                $path => $candidate['label'] . ' (' . static::formatBytes(Storage::disk($disk)->size($path)) . ')',
            ])
            ->all();
    }

    /**
     * Dimensione che i file occupano nell'XML: il contenuto viaggia in base64 (4 byte ogni 3)
     */
    public static function encodedSize(array $paths): int
    {
        $disk = static::disk();

        return (int) collect($paths)->sum(fn (string $path) => 4 * (int) ceil(Storage::disk($disk)->size($path) / 3));
    }

    /**
     * Messaggio di errore se i file scelti superano il limite dello SDI, altrimenti null
     */
    public static function sizeError(array $paths): ?string
    {
        if (empty($paths)) {
            return null;
        }

        // controllo disattivabile (SDI_ATTACHMENTS_SIZE_CHECK=false) per provare l'invio oltre il limite
        if (!config('services.andxor.attachments_size_check')) {
            return null;
        }

        $available = static::MAX_FILE_BYTES - static::XML_MARGIN_BYTES;
        $size = static::encodedSize($paths);

        if ($size <= $available) {
            return null;
        }

        return 'Gli allegati scelti occupano ' . static::formatBytes($size) . ' nel file della fattura: lo SDI accetta file fino a '
            . static::formatBytes(static::MAX_FILE_BYTES) . ', allegati compresi. Togliere qualche allegato o comprimerlo.';
    }

    /**
     * Blocco Allegati della FatturaPA con i file scelti, o null se non ce ne sono.
     * $paths null = tutti gli allegati disponibili; i percorsi non disponibili per la fattura vengono ignorati.
     * Il contenuto è passato così com'è: il client SOAP lo codifica in base64 da solo, perché nel WSDL
     * Attachment è di tipo base64Binary (codificarlo qui lo renderebbe illeggibile al destinatario).
     */
    public static function build(Invoice $invoice, ?array $paths = null): ?array
    {
        $candidates = static::candidates($invoice);
        $paths = $paths === null ? array_keys($candidates) : array_values(array_intersect($paths, array_keys($candidates)));

        if (empty($paths)) {
            return null;
        }

        if ($error = static::sizeError($paths)) {
            throw new Exception($error);
        }

        $disk = static::disk();
        $allegati = [];
        $usedNames = [];

        foreach ($paths as $path) {
            $content = Storage::disk($disk)->get($path);
            if ($content === null || $content === '') {
                throw new Exception('Impossibile leggere l\'allegato ' . basename($path) . '.');
            }

            $extension = strtoupper(pathinfo($path, PATHINFO_EXTENSION));
            $name = static::uniqueName(basename($path), $usedNames);

            $allegati[] = array_filter([
                'NomeAttachment' => $name,
                'FormatoAttachment' => $extension !== '' ? Str::limit(static::latin($extension), 10, '') : null,
                'DescrizioneAttachment' => Str::limit(static::latin($candidates[$path]['description']), 100, ''),
                'Attachment' => $content,
            ], fn ($value) => !is_null($value) && $value !== '');

            Log::info("[Ticket 331] Allegato aggiunto alla fattura {$invoice->id}", [
                'path' => $path,
                'name' => $name,
                'size' => strlen($content),
            ]);
        }

        return $allegati;
    }

    /**
     * Nome del file nell'XML: solo caratteri latini, al massimo 60 caratteri (String60LatinType),
     * con l'estensione conservata e un numero progressivo se il nome è già usato
     */
    protected static function uniqueName(string $fileName, array &$usedNames): string
    {
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);
        $suffix = $extension !== '' ? '.' . static::latin($extension) : '';
        $base = static::latin(pathinfo($fileName, PATHINFO_FILENAME)) ?: 'allegato';

        for ($i = 1; ; $i++) {
            $counter = $i > 1 ? '_' . $i : '';
            $name = Str::limit($base, 60 - strlen($suffix) - strlen($counter), '') . $counter . $suffix;
            if (!in_array(strtolower($name), $usedNames)) {
                $usedNames[] = strtolower($name);
                return $name;
            }
        }
    }

    /**
     * Testo ridotto a caratteri ASCII stampabili, ammessi dai tipi "Latin" della FatturaPA
     */
    protected static function latin(string $value): string
    {
        return trim(preg_replace('/[^\x20-\x7E]/', '', Str::ascii($value)));
    }

    public static function formatBytes(int $bytes): string
    {
        return $bytes >= 1024 * 1024
            ? number_format($bytes / (1024 * 1024), 1, ',', '.') . ' MB'
            : number_format($bytes / 1024, 0, ',', '.') . ' KB';
    }
}
