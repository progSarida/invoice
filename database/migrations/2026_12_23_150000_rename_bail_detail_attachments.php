<?php

use App\Models\Bail;
use App\Support\BailAttachmentRenamer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Quietanze e attestazioni di svincolo caricate prima del ticket 105 con i nomi vecchi (es. Quietanza_2023-08-14.pdf)
 * vengono rinominate con lo schema attuale {Cliente}_{Numero}_Quietanza_{inizio}_{scadenza} e
 * {Cliente}_{Numero}_Svincolo_{data}, nella cartella della polizza [Ticket 229].
 *
 * - Più rinnovi che puntano allo stesso file (caricato senza data, il secondo ha sovrascritto il primo): il file
 *   resta al rinnovo più recente, agli altri viene tolto e la quietanza va ricaricata (avviso nel log).
 * - Il file viene spostato solo se esiste e il nome nuovo è libero, su entrambi i dischi usati (caricamento di
 *   Filament e disco predefinito, in produzione coincidono); altrimenti percorso e file restano com'erano.
 * - Si aggiornano anche i percorsi e i nomi nella sezione Allegati. Rilanciabile: i file già rinominati si saltano.
 */
return new class extends Migration
{
    public function up(): void
    {
        $disks = array_values(array_unique(array_filter([config('filament.default_filesystem_disk'), config('filesystems.default')])));

        $details = DB::table('bail_details as d')
            ->join('bails as b', 'b.id', '=', 'd.bail_id')
            ->leftJoin('clients as c', 'c.id', '=', 'b.client_id')
            ->where(fn ($query) => $query->whereNotNull('d.attachment_path')->orWhereNotNull('d.release_path'))
            ->select('d.id', 'd.bail_id', 'd.bill_start', 'd.bill_deadline', 'd.release_date', 'd.attachment_path', 'd.release_path', 'b.bill_number', 'c.denomination')
            ->get();

        // quietanze condivise da più rinnovi: il file resta al più recente
        foreach ($details->whereNotNull('attachment_path')->groupBy('attachment_path') as $path => $group) {
            if ($group->count() < 2) {
                continue;
            }
            $keep = $group->sortBy([['bill_start', 'desc'], ['id', 'desc']])->first();
            foreach ($group as $detail) {
                if ($detail->id === $keep->id) {
                    continue;
                }
                DB::table('bail_details')->where('id', $detail->id)->update(['attachment_path' => null, 'updated_at' => now()]);
                DB::table('attachments')->where('attachment_type', 'bail_detail')->where('element_id', $detail->id)->where('attachment_path', $path)->delete();
                $detail->attachment_path = null;

                Log::warning("[Ticket 229] Quietanza da ricaricare: il rinnovo {$detail->id} ({$detail->denomination}, polizza {$detail->bill_number}, dal {$detail->bill_start}) condivideva il file {$path} con il rinnovo {$keep->id}, a cui il file resta");
            }
        }

        $oldDirectories = [];

        foreach ($details as $detail) {
            $files = [
                'attachment_path' => ['Quietanza', [$detail->bill_start, $detail->bill_deadline], 'bail_detail'],
                'release_path' => ['Svincolo', [$detail->release_date], 'bail_release'],
            ];

            foreach ($files as $column => [$document, $parts, $attachmentType]) {
                $oldPath = $detail->{$column};
                if (blank($oldPath)) {
                    continue;
                }

                $newPath = Bail::attachmentDirectory($detail->denomination, $detail->bill_number) . '/'
                    . Bail::attachmentFileName($detail->denomination, $detail->bill_number, $document, $parts, pathinfo($oldPath, PATHINFO_EXTENSION));
                if ($newPath === $oldPath) {
                    continue;
                }

                $moved = false;
                foreach ($disks as $disk) {
                    $storage = Storage::disk($disk);
                    // if (! $storage->exists($oldPath)) {
                    if (! $storage->fileExists($oldPath)) {
                        continue;
                    }
                    // if ($storage->exists($newPath)) {
                    if ($storage->fileExists($newPath)) {
                        Log::warning("[Ticket 229] {$oldPath} non rinominato sul disco {$disk}: esiste già {$newPath}");
                        continue;
                    }
                    // $storage->move($oldPath, $newPath);
                    // $moved = true;
                    // spostamento senza lettura degli ACL (S3) e con esito controllato (dischi con 'throw' => false)
                    if (BailAttachmentRenamer::moveFile($storage, $oldPath, $newPath)) {
                        $moved = true;
                    }
                }

                if (! $moved) {
                    Log::warning("[Ticket 229] {$oldPath} (rinnovo {$detail->id}) non trovato o non rinominabile: percorso lasciato com'è");
                    continue;
                }

                DB::table('bail_details')->where('id', $detail->id)->update([$column => $newPath, 'updated_at' => now()]);
                DB::table('attachments')
                    ->where('attachment_type', $attachmentType)
                    ->where('element_id', $detail->id)
                    ->where('attachment_path', $oldPath)
                    ->update(['attachment_path' => $newPath, 'attachment_filename' => basename($newPath)]);
                $oldDirectories[] = dirname($oldPath);

                Log::info("[Ticket 229] Rinominato {$oldPath} → {$newPath} (rinnovo {$detail->id})");
            }
        }

        // cartelle vecchie rimaste vuote (es. cliente rinominato); sui dischi cloud le cartelle non esistono
        foreach (array_unique($oldDirectories) as $directory) {
            foreach ($disks as $disk) {
                $storage = Storage::disk($disk);
                if ($storage->directoryExists($directory) && empty($storage->allFiles($directory))) {
                    $storage->deleteDirectory($directory);
                }
            }
        }
    }

    public function down(): void
    {
        // non reversibile: i nomi vecchi di ogni file sono nel log ("Rinominato ... → ...")
    }
};
