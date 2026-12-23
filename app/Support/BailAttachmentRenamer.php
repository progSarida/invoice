<?php

namespace App\Support;

use App\Models\Bail;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Config;

/**
 * Riallinea i nomi dei file di una polizza (polizza, condizioni, quietanze, attestazioni di svincolo) allo schema
 * della cartella della polizza: {Cliente}_{Numero}/{Cliente}_{Numero}_{Documento}[_{parti}].{estensione} [Ticket 229].
 *
 * Usata dalla migrazione dei file vecchi e quando cambiano numero o cliente della polizza.
 * - La fonte è sempre il percorso salvato a database: nessuna ricerca nelle cartelle, così il comportamento è lo
 *   stesso in locale e sul server (dischi cloud senza cartelle vere).
 * - Il file viene spostato solo se esiste e il nome nuovo è libero, su ogni disco usato (caricamento di Filament e
 *   disco predefinito; in produzione coincidono); il database si aggiorna solo dopo uno spostamento riuscito.
 * - Aggiorna anche percorsi e nomi nella sezione Allegati. Lavora con query dirette, senza eventi dei modelli.
 */
class BailAttachmentRenamer
{
    /**
     * Dischi su cui possono trovarsi gli allegati
     */
    public static function disks(): array
    {
        return array_values(array_unique(array_filter([config('filament.default_filesystem_disk'), config('filesystems.default')])));
    }

    public static function renameForBail(int $bailId): void
    {
        $bail = DB::table('bails as b')
            ->leftJoin('clients as c', 'c.id', '=', 'b.client_id')
            ->where('b.id', $bailId)
            ->select('b.id', 'b.bill_number', 'b.bill_attachment_path', 'b.condition_attachment_path', 'c.denomination')
            ->first();

        if (! $bail) {
            return;
        }

        $target = fn (string $document, array $parts, string $oldPath): string => Bail::attachmentDirectory($bail->denomination, $bail->bill_number) . '/'
            . Bail::attachmentFileName($bail->denomination, $bail->bill_number, $document, $parts, pathinfo($oldPath, PATHINFO_EXTENSION));

        $oldDirectories = [];

        // file della polizza
        foreach (['bill_attachment_path' => ['Polizza', 'bail_bill'], 'condition_attachment_path' => ['Condizioni', 'bail_condition']] as $column => [$document, $attachmentType]) {
            $oldPath = $bail->{$column};
            if (blank($oldPath) || ! ($newPath = static::move($oldPath, $target($document, [], $oldPath), "polizza {$bail->id}"))) {
                continue;
            }
            DB::table('bails')->where('id', $bail->id)->update([$column => $newPath]);
            static::updateAttachments($attachmentType, $bail->id, $oldPath, $newPath);
            $oldDirectories[] = dirname($oldPath);
        }

        // file dei rinnovi
        $details = DB::table('bail_details')
            ->where('bail_id', $bail->id)
            ->where(fn ($query) => $query->whereNotNull('attachment_path')->orWhereNotNull('release_path'))
            ->get(['id', 'bill_start', 'bill_deadline', 'release_date', 'attachment_path', 'release_path']);

        foreach ($details as $detail) {
            $files = [
                'attachment_path' => ['Quietanza', [$detail->bill_start, $detail->bill_deadline], 'bail_detail'],
                'release_path' => ['Svincolo', [$detail->release_date], 'bail_release'],
            ];
            foreach ($files as $column => [$document, $parts, $attachmentType]) {
                $oldPath = $detail->{$column};
                if (blank($oldPath) || ! ($newPath = static::move($oldPath, $target($document, $parts, $oldPath), "rinnovo {$detail->id}"))) {
                    continue;
                }
                DB::table('bail_details')->where('id', $detail->id)->update([$column => $newPath]);
                static::updateAttachments($attachmentType, $detail->id, $oldPath, $newPath);
                $oldDirectories[] = dirname($oldPath);
            }
        }

        static::deleteEmptyDirectories($oldDirectories);
    }

    /**
     * Sposta il file da $oldPath a $newPath sui dischi in cui esiste; restituisce il percorso nuovo se almeno uno
     * spostamento è riuscito, altrimenti null (percorso a database da lasciare com'è)
     */
    protected static function move(string $oldPath, string $newPath, string $owner): ?string
    {
        if ($oldPath === $newPath) {
            return null;
        }

        $moved = false;
        foreach (static::disks() as $disk) {
            $storage = Storage::disk($disk);
            if (! $storage->fileExists($oldPath)) {
                continue;
            }
            if ($storage->fileExists($newPath)) {
                Log::warning("[Ticket 229] {$oldPath} ({$owner}) non rinominato sul disco {$disk}: esiste già {$newPath}");
                continue;
            }
            if (static::moveFile($storage, $oldPath, $newPath)) {
                $moved = true;
            }
        }

        if (! $moved) {
            Log::warning("[Ticket 229] {$oldPath} ({$owner}) non trovato o non rinominabile: percorso lasciato com'è");

            return null;
        }

        Log::info("[Ticket 229] Rinominato {$oldPath} → {$newPath} ({$owner})");

        return $newPath;
    }

    /**
     * Sposta un file senza leggerne la visibilità: su S3 lo spostamento è una copia e Flysystem, per conservare la
     * visibilità, leggerebbe gli ACL dell'oggetto (GetObjectAcl), che i bucket con ACL disattivati o gli storage
     * compatibili S3 possono non supportare. Il file copiato prende la visibilità predefinita (privata), la stessa
     * con cui il programma carica gli allegati su S3.
     * Restituisce l'esito controllandolo davvero: i dischi sono configurati con 'throw' => false, per cui un errore
     * non interrompe nulla; qui viene registrato nel log e il chiamante lascia il percorso a database com'è
     */
    public static function moveFile(FilesystemAdapter $storage, string $oldPath, string $newPath): bool
    {
        try {
            $storage->getDriver()->move($oldPath, $newPath, [Config::OPTION_RETAIN_VISIBILITY => false]);
        } catch (\Throwable $exception) {
            Log::error("[Ticket 229] Spostamento di {$oldPath} in {$newPath} non riuscito: {$exception->getMessage()}");

            return false;
        }

        return $storage->fileExists($newPath);
    }

    protected static function updateAttachments(string $attachmentType, int $elementId, string $oldPath, string $newPath): void
    {
        DB::table('attachments')
            ->where('attachment_type', $attachmentType)
            ->where('element_id', $elementId)
            ->where('attachment_path', $oldPath)
            ->update(['attachment_path' => $newPath, 'attachment_filename' => basename($newPath)]);
    }

    /**
     * Cartelle rimaste vuote dopo gli spostamenti (es. cliente o numero cambiati); mai la cartella generale degli
     * allegati. Sui dischi cloud le cartelle non esistono
     */
    protected static function deleteEmptyDirectories(array $directories): void
    {
        foreach (array_unique($directories) as $directory) {
            if (! str_starts_with($directory, 'bail/bill-attachments/')) {
                continue;
            }
            foreach (static::disks() as $disk) {
                $storage = Storage::disk($disk);
                if ($storage->directoryExists($directory) && empty($storage->allFiles($directory))) {
                    $storage->deleteDirectory($directory);
                }
            }
        }
    }
}
