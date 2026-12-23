<?php

use App\Support\BailAttachmentRenamer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * File di polizza e condizioni caricati prima del ticket 105 (fuori dalla cartella della polizza, a volte con la
 * denominazione vecchia del cliente) spostati nella cartella della polizza con il nome attuale; vale anche per
 * quietanze e svincoli eventualmente non ancora allineati. Fonte: i percorsi a database [Ticket 229].
 * I file che nessun record usa non vengono toccati: sono solo elencati nel log.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('bails')->pluck('id') as $bailId) {
            BailAttachmentRenamer::renameForBail($bailId);
        }

        $usedPaths = collect()
            ->merge(DB::table('bails')->pluck('bill_attachment_path'))
            ->merge(DB::table('bails')->pluck('condition_attachment_path'))
            ->merge(DB::table('bail_details')->pluck('attachment_path'))
            ->merge(DB::table('bail_details')->pluck('release_path'))
            ->filter()
            ->all();

        foreach (BailAttachmentRenamer::disks() as $disk) {
            foreach (Storage::disk($disk)->allFiles('bail') as $file) {
                if (! in_array($file, $usedPaths, true)) {
                    Log::warning("[Ticket 229] File non usato da nessuna polizza sul disco {$disk}: {$file}");
                }
            }
        }
    }

    public function down(): void
    {
        // non reversibile: i nomi vecchi di ogni file sono nel log ("Rinominato ... → ...")
    }
};
