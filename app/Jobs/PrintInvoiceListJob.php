<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\InvoiceListPdfService;
use Filament\Notifications\Actions\Action as NotificationAction;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use setasign\Fpdi\Fpdi;
use Throwable;

// Stampa in background degli elenchi fatture con molte righe.
// Il PDF viene generato a blocchi (con un'unica generazione DomPDF esaurirebbe la memoria), i blocchi vengono uniti con FPDI
// aggiungendo il numero di pagina, il file viene salvato sul disco predefinito e l'utente riceve una notifica con il link per scaricarlo
class PrintInvoiceListJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 1800;
    public $tries = 1;

    // cartella dei PDF generati e per quante ore restano disponibili
    public const FOLDER = 'temp/prints';
    public const HOURS_AVAILABLE = 24;

    public function __construct(
        public string $list,
        public array $ids,
        public array $filters,
        public ?string $search,
        public ?int $userId,
        public string $fileName
    ) {}

    public function handle(): void
    {
        ini_set('memory_limit', '1024M');

        $config = InvoiceListPdfService::LISTS[$this->list];
        $tempFiles = [];

        try {
            // 1. Genero un PDF per ogni blocco di fatture, mantenendo l'ordine della tabella
            foreach (array_chunk($this->ids, InvoiceListPdfService::CHUNK_SIZE) as $index => $chunkIds) {
                $position = array_flip($chunkIds);
                $records = $config['model']::with($config['with'])
                    ->whereIn('id', $chunkIds)
                    ->get()
                    ->sortBy(fn ($record) => $position[$record->id])
                    ->values();

                $tempFile = tempnam(sys_get_temp_dir(), 'lst');
                file_put_contents($tempFile, InvoiceListPdfService::render($this->list, $records, $this->filters, $this->search, $index + 1, false));
                $tempFiles[] = $tempFile;

                unset($records);
                gc_collect_cycles();
            }

            // 2. Unisco i blocchi aggiungendo il numero di pagina (come nella stampa diretta)
            $merged = new Fpdi();
            $merged->SetAutoPageBreak(false);
            $pageNumber = 0;
            foreach ($tempFiles as $tempFile) {
                $pages = $merged->setSourceFile($tempFile);
                for ($i = 1; $i <= $pages; $i++) {
                    $template = $merged->importPage($i);
                    $size = $merged->getTemplateSize($template);
                    $merged->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $merged->useTemplate($template);

                    $pageNumber++;
                    $merged->SetFont('Helvetica', '', 8);
                    $merged->SetXY($size['width'] - 40, $size['height'] - 8);
                    $merged->Cell(30, 4, 'Pagina ' . $pageNumber, 0, 0, 'R');
                }
            }

            // 3. Salvo il PDF e notifico il link all'utente
            $disk = Storage::disk(config('filesystems.default'));
            $this->deleteOldFiles($disk);
            $path = self::FOLDER . '/' . Str::uuid() . '.pdf';
            $disk->put($path, $merged->Output('S'));

            $url = $disk->temporaryUrl($path, now()->addHours(self::HOURS_AVAILABLE), [
                'ResponseContentDisposition' => 'attachment; filename="' . $this->fileName . '"',
            ]);

            if ($this->userId) {
                Notification::make()
                    ->title('Stampa elenco fatture pronta')
                    ->body('Elenco di ' . count($this->ids) . ' fatture. Il link resta valido per ' . self::HOURS_AVAILABLE . ' ore.')
                    ->success()
                    ->persistent()
                    ->actions([
                        NotificationAction::make('download')
                            ->label('Scarica PDF')
                            ->button()
                            ->url($url, shouldOpenInNewTab: true),
                    ])
                    ->sendToDatabase(User::find($this->userId));
            }
        } catch (Throwable $e) {
            Log::error('Stampa elenco fatture in background non riuscita: ' . $e->getMessage(), ['list' => $this->list, 'count' => count($this->ids)]);

            if ($this->userId) {
                Notification::make()
                    ->title('Stampa elenco fatture non riuscita')
                    ->body('Errore: ' . $e->getMessage())
                    ->danger()
                    ->persistent()
                    ->sendToDatabase(User::find($this->userId));
            }
        } finally {
            foreach ($tempFiles as $tempFile) {
                @unlink($tempFile);
            }
        }
    }

    // Elimina le stampe generate da più di HOURS_AVAILABLE ore (il loro link è già scaduto)
    private function deleteOldFiles($disk): void
    {
        $limit = now()->subHours(self::HOURS_AVAILABLE)->getTimestamp();
        foreach ($disk->files(self::FOLDER) as $file) {
            if ($disk->lastModified($file) < $limit) {
                $disk->delete($file);
            }
        }
    }
}
