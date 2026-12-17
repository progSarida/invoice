<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;

// Download di uno o più file dalle azioni massive delle tabelle.
// I file vengono letti tramite lo Storage, così funziona sia con il disco locale che con lo storage cloud (produzione)
class BulkDownloadService
{
    // Restituisce il contenuto di un file salvato sul disco predefinito, null se il percorso è vuoto o il file non esiste
    public static function readStoredFile(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        $disk = Storage::disk(config('filesystems.default'));

        if (! $disk->exists($path)) {
            return null;
        }

        return $disk->get($path);
    }

    // Aggiunge un file all'elenco evitando nomi duplicati (nello ZIP un nome uguale sovrascriverebbe il file precedente)
    public static function addFile(array &$files, string $fileName, string $content): void
    {
        $name = $fileName;
        $counter = 1;
        while (array_key_exists($name, $files)) {
            $name = pathinfo($fileName, PATHINFO_FILENAME) . '_' . $counter++ . '.' . pathinfo($fileName, PATHINFO_EXTENSION);
        }
        $files[$name] = $content;
    }

    // Elenco dei numeri documento per le notifiche, limitato ai primi 20 per non rendere illeggibile il messaggio
    public static function numbersList(array $numbers, int $max = 20): string
    {
        $list = implode(', ', array_slice($numbers, 0, $max));
        if (count($numbers) > $max) {
            $list .= ' e altri ' . (count($numbers) - $max);
        }
        return $list;
    }

    // Un solo file: download diretto. Più file: archivio ZIP. $files = [nome file => contenuto]
    public static function response(array $files, string $zipPrefix)
    {
        if (count($files) === 1) {
            $name = array_key_first($files);
            $content = $files[$name];

            return response()->streamDownload(function () use ($content) {
                echo $content;
            }, $name);
        }

        $zipFileName = $zipPrefix . '_' . now()->format('d-m-Y_His') . '.zip';
        $zipDir = storage_path('app/temp');

        // Crea la directory temp se non esiste
        if (! file_exists($zipDir)) {
            mkdir($zipDir, 0755, true);
        }

        $zipPath = $zipDir . DIRECTORY_SEPARATOR . $zipFileName;
        $zip = new \ZipArchive();

        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return null;
        }

        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        return response()->download($zipPath, $zipFileName)->deleteFileAfterSend(true);
    }
}
