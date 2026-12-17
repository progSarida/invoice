<?php

namespace App\Services;

use App\Jobs\PrintInvoiceListJob;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;

// Stampa degli elenchi fatture (attive e passive), dal pulsante "Stampa" e dall'azione massiva "Lista selezionate".
// DomPDF con molte righe richiede molto tempo e memoria (circa 60 secondi e 700 MB ogni 1000 fatture):
// fino a SYNC_LIMIT fatture il PDF si scarica subito, oltre viene generato in background a blocchi e l'utente riceve una notifica con il link
class InvoiceListPdfService
{
    // numero massimo di fatture stampate direttamente nella richiesta (circa 30 secondi)
    public const SYNC_LIMIT = 500;

    // fatture per ogni blocco generato in background
    public const CHUNK_SIZE = 300;

    // Elenchi disponibili: template e relazioni usate dal template (caricate in anticipo per evitare una query per fattura)
    public const LISTS = [
        'active' => [
            'view' => 'pdf.new_invoices',
            'model' => \App\Models\Invoice::class,
            'with' => ['client', 'docType', 'contract', 'activePayments', 'creditNotes'],
        ],
        'passive' => [
            'view' => 'pdf.passive_invoices',
            'model' => \App\Models\PassiveInvoice::class,
            'with' => ['supplier', 'docType', 'piValidation'],
        ],
    ];

    // Scarica subito il PDF o, se le fatture sono troppe, avvia la generazione in background
    public static function download(string $list, Collection $records, array $filters = [], ?string $search = null)
    {
        $fileName = 'Fatture_' . Carbon::today()->format('d-m-Y') . '.pdf';

        if ($records->isEmpty()) {
            Notification::make()
                ->title('Nessuna fattura da stampare')
                ->warning()
                ->send();
            return null;
        }

        if ($records->count() > self::SYNC_LIMIT) {
            PrintInvoiceListJob::dispatch($list, $records->pluck('id')->all(), $filters, $search, Auth::id(), $fileName);

            Notification::make()
                ->title('Stampa avviata in background')
                ->body('Le fatture da stampare sono ' . $records->count() . ' (più di ' . self::SYNC_LIMIT . '): quando il PDF sarà pronto riceverai una notifica con il link per scaricarlo.')
                ->info()
                ->send();
            return null;
        }

        // margine per le stampe fino a SYNC_LIMIT fatture
        set_time_limit(300);
        ini_set('memory_limit', '1024M');

        $records->loadMissing(self::LISTS[$list]['with']);
        $content = self::render($list, $records, $filters, $search);

        Notification::make()
            ->title('Stampa avviata')
            ->success()
            ->send();

        return response()->streamDownload(function () use ($content) {
            echo $content;
        }, $fileName);
    }

    // Genera il PDF dell'elenco. $part > 1: blocco successivo al primo della stampa in background (senza titolo e filtri)
    public static function render(string $list, Collection $records, array $filters = [], ?string $search = null, int $part = 1, bool $showPageNumber = true): string
    {
        return Pdf::loadHTML(
            Blade::render(self::LISTS[$list]['view'], [
                'invoices' => $records,
                'search' => $search,
                'filters' => $filters,
                'showHeader' => $part === 1,
                'showPageNumber' => $showPageNumber,
            ])
        )
        ->setPaper('A4', 'landscape')
        ->setOptions([
            'isHtml5ParserEnabled' => true, // Abilita parser HTML5 per CSS avanzato
            'isPhpEnabled' => true, // Abilita PHP nel template
            'isFontSubsettingEnabled' => true, // Ottimizza i font
        ])
        ->output();
    }
}
