<?php

namespace App\Filament\Company\Resources;

use App\Services\InvoiceListPdfService;
use App\Filament\Support\SearchLabel;
use App\Filament\Exports\NewInvoiceExporter;
use App\Models\ContractDetail;
use Carbon\Carbon;
use Filament\Support\Colors\Color;
use Filament\Tables;
use App\Models\Client;
use App\Models\DocType;
use App\Models\Invoice;
use Filament\Forms\Get;
use Filament\Forms\Set;
use App\Enums\SdiStatus;
use Filament\Forms\Form;
use App\Models\Sectional;
use Filament\Tables\Table;
use App\Models\NewContract;
use App\Enums\ReversalGroupType;
use Filament\Facades\Filament;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Resources\Resource;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Filament\Forms\Components\Toggle;
use Illuminate\Support\Facades\Blade;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use App\Filament\Company\Resources\NewInvoiceResource\Pages;
use App\Filament\Company\Resources\NewInvoiceResource\RelationManagers\CreditNotesRelationManager;
use App\Filament\Company\Resources\NewInvoiceResource\RelationManagers\InvoiceItemsRelationManager;
use App\Filament\Company\Resources\NewInvoiceResource\RelationManagers\ActivePaymentsRelationManager;
use App\Filament\Company\Resources\NewInvoiceResource\RelationManagers\SdiNotificationsRelationManager;
use App\Filament\Company\Resources\NewInvoiceResource\Forms\Sections\AttachmentsSection;
use App\Filament\Company\Resources\NewInvoiceResource\Forms\Sections\BillingTimingSection;
use App\Filament\Company\Resources\NewInvoiceResource\Forms\Sections\DescriptionsSection;
use App\Filament\Company\Resources\NewInvoiceResource\Forms\Sections\DocumentSection;
use App\Filament\Company\Resources\NewInvoiceResource\Forms\Sections\NewInvoiceItemsSection;
use App\Filament\Company\Resources\NewInvoiceResource\Forms\Sections\OptionsSection;
use App\Filament\Company\Resources\NewInvoiceResource\Forms\Sections\PaymentDataSection;
use App\Filament\Company\Resources\NewInvoiceResource\Forms\Sections\PaymentStatusSection;
use App\Filament\Company\Resources\NewInvoiceResource\Forms\Sections\RecipientSection;
use App\Filament\Company\Resources\NewInvoiceResource\Forms\Sections\SdiStatusSection;
use App\Filament\Company\Resources\NewInvoiceResource\Forms\Sections\TotalsSection;
use App\Filament\Company\Resources\NewInvoiceResource\Tables\Filters\DocumentFilters;
use App\Filament\Company\Resources\NewInvoiceResource\Tables\Filters\NumberAndDateFilters;
use App\Filament\Company\Resources\NewInvoiceResource\Tables\Filters\PaymentDataFilters;
use App\Filament\Company\Resources\NewInvoiceResource\Tables\Filters\PaymentStatusFilters;
use App\Filament\Company\Resources\NewInvoiceResource\Tables\Filters\RecipientFilters;
use App\Filament\Company\Resources\NewInvoiceResource\Tables\Filters\RegistrationFilters;
use App\Filament\Company\Resources\NewInvoiceResource\Tables\Filters\TotalFilters;
use App\Filament\Company\Resources\NewInvoiceResource\Tables\Filters\YearFilters;
use App\Models\ReversalMotivationType;
use Filament\Forms\Components\Livewire;
use Filament\Support\Enums\MaxWidth;
use Filament\Tables\Enums\FiltersLayout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Services\BulkDownloadService;

class NewInvoiceResource extends Resource
{
    protected static ?string $model = Invoice::class;

    public static ?string $pluralModelLabel = 'Fatture attive';

    public static ?string $modelLabel = 'Fattura attiva';

    protected static ?string $navigationIcon = 'phosphor-invoice-duotone';

    protected static ?string $navigationGroup = 'Fatturazione attiva';

    protected static ?int $navigationSort = 1;

    protected static ?int $navigationGroupSort = 2;

    public static function form(Form $form): Form
    {
        // 1. Definiamo la subquery per trovare l'ultima data di dettaglio per ogni contratto
        // Lo facciamo fuori dalle closure principali per riutilizzarlo e per chiarezza
        $latestDetailSubquery = \App\Models\ContractDetail::query()
            ->selectRaw('contract_id, MAX(date) as latest_detail_date')
            ->groupBy('contract_id')
            ->toBase();

        return $form
            ->schema([

                Toggle::make('level')                                       //
                    ->label('Quadratura saldi')                             //
                    ->dehydrated(false)                                     // Flag quadratura saldi (temporaneo)
                    ->hidden(false)                                         //
                    ->live(),                                               //

                OptionsSection::make(),                                     // Opzioni: art. 73, cassa previdenziale, ritenute
                RecipientSection::make($latestDetailSubquery),              // Destinatario/Cliente
                BillingTimingSection::make(),                               // Tempistica
                DocumentSection::make(),                                    // Dati documento
                PaymentDataSection::make(),                                 // Dati pagamento

                Livewire::make(                                           // 
                    InvoiceItemsRelationManager::class,                     // 
                    fn (?Invoice $record, $livewire) => [                   // 
                        'ownerRecord' => $record,                           // 
                        'pageClass'   => $livewire::class,                  // Voci documento
                    ],                                                      // 
                )                                                           // 
                ->visible(fn (?Invoice $record) => $record !== null)        // 
                ->key('rm-invoice-items')                                   // 
                ->columnSpanFull(),                                         //

                NewInvoiceItemsSection::make(),                             // Voci documento in fase di creazione

                DescriptionsSection::make(),                               // Descrizioni
                TotalsSection::make(),                                      // Totali
                SdiStatusSection::make(),                                   // Stato SDI
                PaymentStatusSection::make(),                               // Stato pagamenti
                AttachmentsSection::make(),                                 // Allegati

            ]);

    }

    public static function table(Table $table): Table
    {
        return $table
            ->poll('30s')
            ->query(Invoice::newInvoices())
            ->columns([
                Tables\Columns\TextColumn::make('id')->label(SearchLabel::make('Id'))
                    ->sortable()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('docType.description')->label('Tipo')
                    ->sortable(),
                Tables\Columns\TextColumn::make('number')->label('Numero')
                    ->formatStateUsing(function ( Invoice $invoice) {
                        return $invoice->getNewInvoiceNumber();
                    })
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query
                            ->orderBy('year', $direction)
                            ->orderBy('sectional_id', $direction)
                            ->orderBy('number', $direction);
                    }),
                Tables\Columns\TextColumn::make('invoice_date')->label('Data')
                    ->date('d/m/Y')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                Tables\Columns\TextColumn::make('description')->label(SearchLabel::make('Descrizione'))
                    ->limit(30)
                    ->tooltip(fn ($record) => $record->description)
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: false),
                Tables\Columns\TextColumn::make('client.denomination')->label(SearchLabel::make('Cliente'))
                    // ->numeric()
                    ->searchable()                                          // incluso nella ricerca veloce [Ticket 281]
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                Tables\Columns\TextColumn::make('invoice.id')->label('Fattura stornata')
                    ->formatStateUsing(function ( string $state ) {
                        $invoice = Invoice::find($state);
                        return $invoice->getNewInvoiceNumber();
                    })
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('parent_id')->label('Id fattura stornata')
                    ->sortable()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('contract.cig_code')->label('CIG')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('contract.cup_code')->label('CUP')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('contract.rdo_code')->label('RDO')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('tax_type')->label('Entrata')
                    // ->badge()
                    ->color('black')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
                // Tables\Columns\TextColumn::make('no_vat_total')->label('Imponibile')
                //     ->money('EUR')
                //     ->sortable()
                //     // ->state(fn (Invoice $invoice) => $invoice->getTaxable())
                //     ->alignRight()
                //     ->summarize([
                //         Tables\Columns\Summarizers\Summarizer::make()
                //             ->label('')
                //             ->using(function ($query) {
                //                 // Eseguiamo la query forzando i modelli Invoice ed eager-caricando docType
                //                 $records = Invoice::query()
                //                     ->with('docType')
                //                     ->whereIn('id', $query->pluck('id'))
                //                     ->get();

                //                 $sum = 0;
                //                 foreach ($records as $record) {
                //                     if ($record->docType?->name == 'TD04') {
                //                         $sum -= $record->no_vat_total;
                //                     } else {
                //                         $sum += $record->no_vat_total;
                //                     }
                //                 }

                //                 return $sum;
                //             })
                //             ->money('EUR', true, 'it_IT'),
                //     ])
                //     ->toggleable(isToggledHiddenByDefault: false),
                Tables\Columns\TextColumn::make('no_vat_total')->label('Imponibile')
                    ->money('EUR')
                    ->sortable()
                    ->alignRight()
                    ->summarize([
                        Tables\Columns\Summarizers\Summarizer::make()
                            ->label('')
                            ->using(function (QueryBuilder $query) {
                                return (clone $query)
                                    ->reorder()
                                    ->join('doc_types', 'invoices.doc_type_id', '=', 'doc_types.id')
                                    ->select(DB::raw("SUM(CASE WHEN doc_types.name = 'TD04' THEN -invoices.no_vat_total ELSE invoices.no_vat_total END) as tot"))
                                    ->value('tot');
                            })
                            ->money('EUR', true, 'it_IT'),
                    ])
                    ->toggleable(isToggledHiddenByDefault: false),
                // Tables\Columns\TextColumn::make('vat')->label('IVA')
                //     ->money('EUR')
                //     // ->state(fn (Invoice $invoice) => $invoice->getVat())
                //     ->sortable()
                //     ->alignRight()
                //     ->summarize([
                //         Tables\Columns\Summarizers\Summarizer::make()
                //             ->label('')
                //             ->using(function ($query) {
                //                 // Eseguiamo la query forzando i modelli Invoice ed eager-caricando docType
                //                 $records = Invoice::query()
                //                     ->with('docType')
                //                     ->whereIn('id', $query->pluck('id'))
                //                     ->get();

                //                 $sum = 0;
                //                 foreach ($records as $record) {
                //                     if ($record->docType?->name == 'TD04') {
                //                         $sum -= $record->no_vat_total;
                //                     } else {
                //                         $sum += $record->no_vat_total;
                //                     }
                //                 }

                //                 return $sum;
                //             })
                //             ->money('EUR', true, 'it_IT'),
                //     ])
                //     ->toggleable(isToggledHiddenByDefault: false),
                Tables\Columns\TextColumn::make('vat')->label('IVA')
                    ->money('EUR')
                    ->sortable()
                    ->alignRight()
                    ->summarize([
                        Tables\Columns\Summarizers\Summarizer::make()
                            ->label('')
                            ->using(function (QueryBuilder $query) {
                                return (clone $query)
                                    ->reorder()
                                    ->join('doc_types', 'invoices.doc_type_id', '=', 'doc_types.id')
                                    ->select(DB::raw("SUM(CASE WHEN doc_types.name = 'TD04' THEN -invoices.vat ELSE invoices.vat END) as tot"))
                                    ->value('tot');
                            })
                            ->money('EUR', true, 'it_IT'),
                    ])
                    ->toggleable(isToggledHiddenByDefault: false),
                // Tables\Columns\TextColumn::make('total')->label('Totale')
                //     ->money('EUR')
                //     ->sortable()
                //     ->alignRight()
                //     ->summarize([
                //         Tables\Columns\Summarizers\Summarizer::make()
                //             ->label('')
                //             ->using(function ($query) {
                //                 // Eseguiamo la query forzando i modelli Invoice ed eager-caricando docType
                //                 $records = Invoice::query()
                //                     ->with('docType')
                //                     ->whereIn('id', $query->pluck('id'))
                //                     ->get();

                //                 $sum = 0;
                //                 foreach ($records as $record) {
                //                     if ($record->docType?->name == 'TD04') {
                //                         $sum -= $record->no_vat_total;
                //                     } else {
                //                         $sum += $record->no_vat_total;
                //                     }
                //                 }

                //                 return $sum;
                //             })
                //             ->money('EUR', true, 'it_IT'),
                //     ])
                //     // ->tooltip(fn (Invoice $record) => $record->total . " - " . "(" . $record->total_payment . " + " . $record->total_notes . ")" . " = " . $record->total-($record->total_payment+$record->total_notes))
                //     ->toggleable(isToggledHiddenByDefault: false),
                Tables\Columns\TextColumn::make('total')->label('Totale')
                    ->money('EUR')
                    ->sortable()
                    ->alignRight()
                    ->summarize([
                        Tables\Columns\Summarizers\Summarizer::make()
                            ->label('')
                            ->using(function (QueryBuilder $query) {
                                return (clone $query)
                                    ->reorder()
                                    ->join('doc_types', 'invoices.doc_type_id', '=', 'doc_types.id')
                                    ->select(DB::raw("SUM(CASE WHEN doc_types.name = 'TD04' THEN -invoices.total ELSE invoices.total END) as tot"))
                                    ->value('tot');
                            })
                            ->money('EUR', true, 'it_IT'),
                    ])
                    ->toggleable(isToggledHiddenByDefault: false),
                Tables\Columns\TextColumn::make('total_notes')->label('Note di credito')
                    ->money('EUR')
                    ->sortable()
                    ->alignRight()
                    ->summarize([
                        Tables\Columns\Summarizers\Sum::make()
                            ->label('')
                            ->money('EUR', true, 'it_IT'),
                    ])
                    ->toggleable(isToggledHiddenByDefault: false),
                // Tables\Columns\TextColumn::make('tot_own')->label('Totale a doversi')
                //     ->money('EUR')
                //     ->state(fn (Invoice $invoice) => $invoice->docType?->name == 'TD04' ? 0.00 : $invoice->getOwned())
                //     ->sortable()
                //     ->alignRight()
                //     ->summarize([
                //         Tables\Columns\Summarizers\Summarizer::make()
                //             ->label('')
                //             ->using(function ($query) {
                //                 // Forza il recupero come Collection di modelli Invoice
                //                 return Invoice::query()
                //                     ->whereIn('id', $query->pluck('id'))
                //                     ->get()
                //                     ->sum(fn (Invoice $invoice) => $invoice->docType?->name == 'TD04' ? 0.00 : $invoice->getOwned());
                //             })
                //             ->money('EUR', true, 'it_IT'),
                //     ])
                //     ->toggleable(isToggledHiddenByDefault: false),
                Tables\Columns\TextColumn::make('tot_own')->label('Totale a doversi')
                    ->money('EUR')
                    ->state(fn (Invoice $invoice) => $invoice->docType?->name == 'TD04' ? 0.00 : $invoice->getOwned())
                    ->sortable()
                    ->alignRight()
                    ->summarize([
                        Tables\Columns\Summarizers\Summarizer::make()
                            ->label('')
                            ->using(function (QueryBuilder $query) {
                                return (clone $query)
                                    ->reorder()
                                    ->join('doc_types', 'invoices.doc_type_id', '=', 'doc_types.id')
                                    ->leftJoinSub(
                                        \App\Models\Invoice::query()
                                            ->join('doc_types as cn_doc_types', 'invoices.doc_type_id', '=', 'cn_doc_types.id')
                                            ->where('cn_doc_types.name', 'TD04')
                                            ->whereNotNull('invoices.parent_id')
                                            ->selectRaw('invoices.parent_id, SUM(invoices.no_vat_total) as cn_no_vat, SUM(invoices.vat) as cn_vat')
                                            ->groupBy('invoices.parent_id'),
                                        'credit_notes',
                                        'credit_notes.parent_id', '=', 'invoices.id'
                                    )
                                    ->select(DB::raw("
                                        SUM(
                                            CASE WHEN doc_types.name = 'TD04' THEN 0
                                            ELSE
                                                CASE WHEN invoices.is_total_with_vat
                                                    THEN (invoices.no_vat_total - COALESCE(credit_notes.cn_no_vat, 0))
                                                    + (invoices.vat - COALESCE(credit_notes.cn_vat, 0))
                                                    ELSE (invoices.no_vat_total - COALESCE(credit_notes.cn_no_vat, 0))
                                                END
                                            END
                                        ) as tot
                                    "))
                                    ->value('tot');
                            })
                            ->money('EUR', true, 'it_IT'),
                    ])
                    ->toggleable(isToggledHiddenByDefault: false),
                Tables\Columns\TextColumn::make('total_payment')->label('Pagamenti')
                    ->money('EUR')
                    ->sortable()
                    ->alignRight()
                    ->summarize([
                        Tables\Columns\Summarizers\Sum::make()
                            ->label('')
                            ->money('EUR', true, 'it_IT'),
                    ])
                    ->toggleable(isToggledHiddenByDefault: false),
                // Tables\Columns\TextColumn::make('tot_res')->label('Residuo')
                //     ->money('EUR')
                //     ->state(fn (Invoice $invoice) => $invoice->docType?->name == 'TD04' ? 0.00 : $invoice->getResidue())
                //     ->sortable()
                //     ->alignRight()
                //     ->summarize([
                //         Tables\Columns\Summarizers\Summarizer::make()
                //             ->label('')
                //             ->using(function ($query) {
                //                 // Forza il recupero come Collection di modelli Invoice
                //                 return Invoice::query()
                //                     ->whereIn('id', $query->pluck('id'))
                //                     ->get()
                //                     ->sum(fn (Invoice $invoice) => $invoice->docType?->name == 'TD04' ? 0.00 : $invoice->getResidue());
                //             })
                //             ->money('EUR', true, 'it_IT'),
                //     ])
                //     ->toggleable(isToggledHiddenByDefault: false),
                Tables\Columns\TextColumn::make('tot_res')->label('Residuo')
                    ->money('EUR')
                    ->state(fn (Invoice $invoice) => $invoice->docType?->name == 'TD04' ? 0.00 : $invoice->getResidue())
                    ->sortable()
                    ->alignRight()
                    ->summarize([
                        Tables\Columns\Summarizers\Summarizer::make()
                            ->label('')
                            ->using(function (QueryBuilder $query) {
                                return (clone $query)
                                    ->reorder()
                                    ->join('doc_types', 'invoices.doc_type_id', '=', 'doc_types.id')
                                    ->leftJoinSub(
                                        \App\Models\Invoice::query()
                                            ->join('doc_types as cn_doc_types', 'invoices.doc_type_id', '=', 'cn_doc_types.id')
                                            ->where('cn_doc_types.name', 'TD04')
                                            ->whereNotNull('invoices.parent_id')
                                            ->selectRaw('invoices.parent_id, SUM(invoices.no_vat_total) as cn_no_vat, SUM(invoices.vat) as cn_vat')
                                            ->groupBy('invoices.parent_id'),
                                        'credit_notes',
                                        'credit_notes.parent_id', '=', 'invoices.id'
                                    )
                                    ->select(DB::raw("
                                        SUM(
                                            CASE WHEN doc_types.name = 'TD04' THEN 0
                                            ELSE
                                                CASE WHEN invoices.is_total_with_vat
                                                    THEN (invoices.no_vat_total - COALESCE(credit_notes.cn_no_vat, 0) - invoices.total_payment)
                                                    + (invoices.vat - COALESCE(credit_notes.cn_vat, 0))
                                                    ELSE (invoices.no_vat_total - COALESCE(credit_notes.cn_no_vat, 0) - invoices.total_payment)
                                                END
                                            END
                                        ) as tot
                                    "))
                                    ->value('tot');
                            })
                            ->money('EUR', true, 'it_IT'),
                    ])
                    ->toggleable(isToggledHiddenByDefault: false),
                // Tables\Columns\TextColumn::make('sdi_status')->label('Stato')
                //     ->searchable()
                //     // ->badge()
                //     ->color('black')
                //     ->sortable()
                //     ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\IconColumn::make('sdi_status')->label('Stato')
                    ->tooltip(fn (SdiStatus $state): string => $state->getLabel())
                    ->sortable(),
                Tables\Columns\TextColumn::make('sdi_date')->label('Data status')
                    ->date()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('user.name')->label('Registrata da')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                ...DocumentFilters::make(),
                ...RecipientFilters::make(),
                ...NumberAndDateFilters::make(),
                ...PaymentStatusFilters::make(),
                ...YearFilters::make(),
                ...TotalFilters::make(),
                ...PaymentDataFilters::make(),
                ...RegistrationFilters::make(),
            ],layout: FiltersLayout::Dropdown)->filtersFormColumns(24)->filtersFormWidth(MaxWidth::SevenExtraLarge)
            // ],layout: FiltersLayout::Modal)->filtersFormColumns(12)->filtersFormWidth(MaxWidth::SevenExtraLarge)
            // ])->filtersFormColumns(12)
            ->deferFilters()                                    // i filtri si applicano solo cliccando il pulsante
            ->filtersApplyAction(
                fn (Tables\Actions\Action $action) => $action
                    ->label('Applica filtri')
                    ->icon('heroicon-m-magnifying-glass')
                    // allineo il pulsante a destra del pannello dei filtri
                    ->extraAttributes(['style' => 'display: flex; width: fit-content; margin-inline-start: auto;']),
            )
            ->persistFiltersInSession()
            ->actions([
                Tables\Actions\ViewAction::make(),
                // Tables\Actions\EditAction::make(),
                Tables\Actions\Action::make('download_pdf')
                    ->label('')
                    ->tooltip('Scarica PDF (formato AssoSoftware)')
                    ->icon('phosphor-file-pdf-duotone')
                    ->iconSize('lg')
                    ->url(fn($record): ?string => $record->pdf_path ? Storage::temporaryUrl($record->pdf_path, now()->addMinutes(1)) : null)
                    ->openUrlInNewTab()
                    ->visible(function($record) {
                        // Aggiungi il controllo che pdf_path non sia null/vuoto
                        return $record &&
                            !empty($record->pdf_path) &&
                            Storage::disk(config('filesystems.default'))->exists($record->pdf_path);
                    }),

                Tables\Actions\Action::make('download_xml')
                    ->label('')
                    ->tooltip('Scarica XML')
                    ->icon('tabler-file-type-xml')
                    ->iconSize('lg')
                    ->url(fn($record): ?string => $record->xml_path ? Storage::temporaryUrl($record->xml_path, now()->addMinutes(1)) : null)
                    ->openUrlInNewTab()
                    ->visible(function($record) {
                        // Aggiungi il controllo che xml_path non sia null/vuoto
                        return $record &&
                            !empty($record->xml_path) &&
                            Storage::disk(config('filesystems.default'))->exists($record->xml_path);
                    }),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    // Tables\Actions\DeleteBulkAction::make(),
                    Tables\Actions\BulkAction::make('list')
                        ->label('Lista selezionate')
                        // ->icon('heroicon-m-arrow-down-tray')
                        ->icon('heroicon-o-printer')
                        ->color(Color::rgb('rgb(255, 0, 0)'))
                        ->openUrlInNewTab()
                        // ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records) {
                            // generazione spostata in InvoiceListPdfService (oltre le 500 fatture la stampa viene generata in background)
                            return InvoiceListPdfService::download('active', $records);
                        }),
                    Tables\Actions\BulkAction::make('pdfs')
                        ->label('Scarica PDF')
                        ->icon('phosphor-file-pdf-duotone')
                        ->color(Color::rgb('rgb(255, 0, 0)'))
                        // ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records) {
                            // la generazione dei PDF mancanti può richiedere tempo quando le fatture selezionate sono molte
                            set_time_limit(300);
                            $records->load('docType');

                            $files = [];
                            $generated = 0;
                            $failed = [];

                            // Uso il PDF salvato se disponibile; per le fatture senza PDF (fatture vecchie, bozze, preavvisi) lo genero con il layout "Strutturata"
                            foreach ($records as $record) {
                                $content = BulkDownloadService::readStoredFile($record->pdf_path);
                                if ($content !== null) {
                                    // Mantieni il nome originale del file
                                    BulkDownloadService::addFile($files, basename($record->pdf_path), $content);
                                    continue;
                                }
                                try {
                                    BulkDownloadService::addFile($files, self::invoicePdfFileName($record), self::buildInvoicePdf($record, 'hard')->output());
                                    $generated++;
                                } catch (\Throwable $e) {
                                    Log::error('Generazione PDF fattura ' . $record->id . ' non riuscita: ' . $e->getMessage());
                                    $failed[] = $record->getNewInvoiceNumber();
                                }
                            }

                            if (empty($files)) {
                                Notification::make()
                                    ->title('Nessun PDF disponibile')
                                    ->body('Non è stato possibile generare il PDF delle fatture selezionate.')
                                    ->danger()
                                    ->send();
                                return;
                            }

                            // Se c'è solo un PDF, scaricalo direttamente; se ci sono più PDF, crea un archivio ZIP
                            $response = BulkDownloadService::response($files, 'Fatture_PDF');

                            if (! $response) {
                                Notification::make()
                                    ->title('Errore')
                                    ->body('Impossibile creare l\'archivio ZIP.')
                                    ->danger()
                                    ->send();
                                return;
                            }

                            $body = 'Scaricati ' . count($files) . ' PDF' . ($generated > 0 ? ", di cui {$generated} generati al momento perché la fattura non aveva un PDF salvato." : '.');
                            if (! empty($failed)) {
                                $body .= ' PDF non generato per: ' . BulkDownloadService::numbersList($failed) . '.';
                            }
                            Notification::make()
                                ->title(empty($failed) ? 'Download completato' : 'Download completato con avvisi')
                                ->body($body)
                                ->status(empty($failed) ? 'success' : 'warning')
                                ->send();

                            return $response;
                        }),
                    Tables\Actions\BulkAction::make('xmls')
                        ->label('Scarica XML')
                        ->icon('tabler-file-type-xml')
                        ->color(Color::rgb('rgb(255, 123, 0)'))
                        // ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records) {
                            $files = [];
                            $missing = [];

                            // Filtra solo le fatture che hanno un XML disponibile (l'XML non si può generare: esiste solo per le fatture inviate allo SDI)
                            foreach ($records as $record) {
                                $content = BulkDownloadService::readStoredFile($record->xml_path);
                                if ($content === null) {
                                    $missing[] = $record->getNewInvoiceNumber();
                                    continue;
                                }
                                // Mantieni il nome originale del file
                                BulkDownloadService::addFile($files, basename($record->xml_path), $content);
                            }

                            if (empty($files)) {
                                Notification::make()
                                    ->title('Nessun XML disponibile')
                                    ->body('Nessuna delle fatture selezionate ha un XML disponibile per il download (l\'XML esiste solo per le fatture inviate allo SDI).')
                                    ->warning()
                                    ->send();
                                return;
                            }

                            // Se c'è solo un XML, scaricalo direttamente; se ci sono più XML, crea un archivio ZIP
                            $response = BulkDownloadService::response($files, 'Fatture_XML');

                            if (! $response) {
                                Notification::make()
                                    ->title('Errore')
                                    ->body('Impossibile creare l\'archivio ZIP.')
                                    ->danger()
                                    ->send();
                                return;
                            }

                            if (! empty($missing)) {
                                Notification::make()
                                    ->title('Download completato con avvisi')
                                    ->body('Scaricati ' . count($files) . ' XML. Senza XML (fatture non inviate allo SDI o precedenti alla fattura elettronica): ' . BulkDownloadService::numbersList($missing) . '.')
                                    ->warning()
                                    ->send();
                            } else {
                                Notification::make()
                                    ->title('Download completato')
                                    ->body('Scaricati ' . count($files) . ' XML.')
                                    ->success()
                                    ->send();
                            }

                            return $response;
                        }),
                    Tables\Actions\ExportBulkAction::make('xls')
                        ->label('Esporta in Excel')
                        ->exporter(NewInvoiceExporter::class)
                        ->color(Color::rgb('rgb(0, 153, 0)'))
                        ->icon('phosphor-file-xls-duotone'),
                        // ->deselectRecordsAfterCompletion(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            // InvoiceItemsRelationManager::class,
            SdiNotificationsRelationManager::class,
            CreditNotesRelationManager::class,
            ActivePaymentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListNewInvoices::route('/'),
            'create' => Pages\CreateNewInvoice::route('/create'),
            'edit' => Pages\EditNewInvoice::route('/{record}/edit'),
            'view' => Pages\ViewNewInvoice::route('/{record}'),
        ];
    }

    // public static function mutateFormDataBeforeCreate(array $data): array
    // {
    //     $data['flow'] = 'out';
    //     return $data;
    // }

    public static function saveClient(array $data, Client $client, Get $get, Set $set): void
    {
        // dd($data);
        $client->company_id = Filament::getTenant()->id;
        $client->type = $data['type'] ?? null;
        $client->subtype = $data['subtype'] ?? null;
        $client->denomination = $data['denomination'] ?? null;
        $client->state_id = $data['state_id'] ?? null;
        $client->address = $data['address'] ?? null;
        $client->zip_code = $data['zip_code'] ?? null;
        $client->city_id = $data['city_id'] ?? null;
        $client->place = $data['place'] ?? null;
        $client->tax_code = $data['tax_code'] ?? null;
        $client->vat_code = $data['vat_code'] ?? null;
        $client->ipa_code = $data['ipa_code'] ?? null;
        $client->phone = $data['phone'] ?? null;
        $client->email = $data['email'] ?? null;
        $client->pec = $data['pec'] ?? null;
        $client->save();

        $set('client_id', $client->id);

        if ($client && $client->type) {
            $sectional = Sectional::where('company_id', Filament::getTenant()->id)
                ->where('client_type', $client->type->value)
                ->first();
            if ($sectional) {
                $set('sectional_id', $sectional->id);
                $number = NewInvoiceResource::calculateNextInvoiceNumber($get);
                $set('number', $number);
                NewInvoiceResource::invoiceNumber($get, $set);
            } else {
                $set('sectional_id', null);
                $set('number', null);
                NewInvoiceResource::invoiceNumber($get, $set);
                Notification::make()
                    ->title('Nessun sezionario trovato per il tipo di cliente selezionato.')
                    ->warning()
                    ->send();
            }
        }


        Notification::make()
            ->title('Cliente salvato con successo')
            ->success()
            ->send();
    }

    public static function saveContract(array $data, NewContract $contract, Set $set): void
    {
        $contract->company_id = Filament::getTenant()->id;
        $contract->client_id = $data['client_id'];
        // $contract->tax_types = $data['tax_types'];
        $contract->setTaxTypesAttribute($data['tax_types']);
        $contract->start_validity_date = $data['start_validity_date'];
        $contract->end_validity_date = $data['end_validity_date'];
        // $contract->accrual_types = $data['accrual_types'];
        $contract->setAccrualTypesAttribute($data['accrual_types']);
        $contract->payment_type = $data['payment_type'];
        $contract->cig_code = $data['cig_code'];
        $contract->cup_code = $data['cup_code'];
        $contract->office_code = $data['office_code'];
        $contract->office_name = $data['office_name'];
        $contract->amount = $data['amount'];
        $contract->invoicing_cycle = $data['invoicing_cycle'] ?? null;
        $contract->new_contract_copy_path = $data['new_contract_copy_path'] ?? null;
        $contract->new_contract_copy_date = $data['new_contract_copy_date'] ?? null;
        $contract->reinvoice = $data['reinvoice'] ?? false;
        $contract->reinvoice_type = $data['reinvoice_type'] ?? false;
        $contract->save();
        $set('contract_id', $contract->id);
        Notification::make()
            ->title('Contratto salvato con successo')
            ->success()
            ->send();
    }

    public static function saveDetail(array $data, ContractDetail $detail, $contract_id): void
    {
        $detail->contract_id = $contract_id;
        $detail->number = $data['number'];
        $detail->contract_type = $data['contract_type'];
        $detail->date = $data['date'];
        $detail->description = $data['description'];
        $detail->invoice_description = $data['invoice_description'];
        $detail->contract_attachment_path = $data['contract_attachment_path'] ?? null;     // allegato facoltativo [Ticket 309]
        $detail->contract_attachment_date = $data['contract_attachment_date'] ?? null;     // presente solo se è stato caricato l'atto [Ticket 309]

        $detail->save();

        Notification::make()
            ->title('Dettaglio contratto salvato con successo')
            ->success()
            ->send();
    }

    // Avvisa l'operatore se, creando una fattura, il cliente ha già in archivio dei preavvisi di fattura non ancora convertiti
    // (il controllo vale solo per i documenti del gruppo "Fatture": il preavviso è una bozza non inviabile, le note di variazione si riferiscono al passato)
    public static function notifyPendingNotices(Get $get, ?DocType $docType): void
    {
        $clientId = $get('client_id');
        if (!$clientId || !$docType || $docType->docGroup?->name !== 'Fatture' || $docType->name === 'TD99') {
            return;
        }

        $notices = Invoice::where('company_id', Filament::getTenant()->id)
            ->where('client_id', $clientId)
            ->where('sdi_status', SdiStatus::PREAVVISO)                                     // preavvisi non ancora convertiti (la conversione li porta in "da inviare")
            ->whereHas('docType', fn ($q) => $q->where('name', 'TD00'))
            ->orderBy('invoice_date')
            ->get();

        if ($notices->isEmpty()) {
            return;
        }

        $max = 5;                                                                           // numero massimo di preavvisi elencati nell'avviso
        $list = $notices->take($max)->map(fn (Invoice $notice) =>                           // i preavvisi hanno numero 0: li distinguo per data e importo
            // ogni preavviso su una riga: descrizione a sinistra, freccia in fondo a destra
            '<div style="display:flex; justify-content:space-between; align-items:center">'
            . '<span>- del ' . $notice->invoice_date?->format('d/m/Y')
            . ' (€ ' . number_format((float) $notice->total, 2, ',', '.') . ')</span>'
            // freccia per aprire il preavviso in una nuova scheda (il form in compilazione non si perde), col colore primario per indicare che è cliccabile
            // (carattere ↗ e non icona svg: il corpo della notifica viene ripulito dall'html e gli svg vengono rimossi)
            . '<a href="' . e(self::getUrl('view', ['record' => $notice])) . '" target="_blank" title="Apri il preavviso"'
            . ' style="color:rgb(var(--primary-600)); font-weight:bold; font-size:1.1em; text-decoration:none; margin-left:12px">&#8599;</a>'
            . '</div>'
        )->implode('');
        if ($notices->count() > $max) {
            $list .= '<div>e altri ' . ($notices->count() - $max) . '</div>';
        }

        Notification::make('pending_notices')
            ->title($notices->count() === 1 ? 'Preavviso di fattura presente' : 'Preavvisi di fattura presenti')
            ->body(($notices->count() === 1
                    ? 'Per lo stesso cliente è già presente in archivio un preavviso di fattura'
                    : 'Per lo stesso cliente sono già presenti in archivio ' . $notices->count() . ' preavvisi di fattura')
                . ': prima di creare una nuova fattura è buona norma trasformare in fattura '
                . ($notices->count() === 1 ? 'il preavviso presente' : 'i preavvisi presenti') . ' in archivio.<br>' . $list)
            ->warning()
            ->persistent()                                                                  // resta a video finché l'operatore non la chiude
            ->send();
    }

    public static function invoiceNumber(Get $get, Set $set){

        if($get('art_73')) {
            $number = "";
            $date = $get('invoice_date');
            for($i=strlen($get('number'));$i<3;$i++)
            {
                $number.= "0";
            }
            $number = $number.$get('number');
            $set('invoice_uid', $number."/".$date);
        }
        else if(empty($get('number')) || empty($get('sectional_id')) || empty($get('year')))
            $set('invoice_uid', null);
        else{
            $number = "";
            $sectional = Sectional::find($get('sectional_id'))->description;
            for($i=strlen($get('number'));$i<3;$i++)
            {
                $number.= "0";
            }
            $number = $number.$get('number');
            $set('invoice_uid', $number."/".$sectional."/".$get('year'));
        }

    }

    public static function calculateNextInvoiceNumber(Get $get): ?int
    {
        $year = $get('year');
        $sectionalId = $get('sectional_id');
        $art73 = $get('art_73');
        $invoiceDate = $get('invoice_date');

        if ($art73) {
            $maxNumber = Invoice::where('invoice_date', $invoiceDate)
                ->where('art_73', true)
                ->where('company_id', Filament::getTenant()->id)
                ->max('number');

            if ($maxNumber !== null) {
                return $maxNumber + 1;
            }

            return 1;
        }
        else if ($year && $sectionalId) {
            $maxNumber = Invoice::where('year', $year)
                ->where('sectional_id', $sectionalId)
                ->where('company_id', Filament::getTenant()->id)
                ->max('number');

            if ($maxNumber !== null) {
                return $maxNumber + 1;
            }

            $sectional = Sectional::find($sectionalId);
            return $sectional?->progressive;
        }

        return null;
    }

    public static function updateDescription(Get $get, Set $set, $new): void
    {
        $description = '';
        $docTypeId = $get('doc_type_id');
        $year = substr($get('budget_year'), 2);

        if (filled($docTypeId)) {

            $docType = DocType::with('docGroup')->find($docTypeId);

            if($docType->name == 'TD99'){
                $set('description', '(ab01) Quadratura saldi per €');
                return;
            } else if ($docType?->docGroup?->name === 'Note di variazione') {
                if($new === 'new_doc'){
                    $set('description', '');
                }
                if($new === 'new_ref'){
                    $set('reference_date_from', '');
                    $set('reference_date_to', '');
                    $set('reference_number_from', '');
                    $set('reference_number_to', '');
                    $set('total_number', '');
                }

                $docType = DocType::find($get('doc_type_id'))->description;
                $description = '(ab' . $year .') ' . $docType;

                $reversalGroupType = ReversalGroupType::tryFrom($get('reversal_group_type'))?->getLabel();
                if($reversalGroupType)
                    $description .= ' a storno ' . lcfirst($reversalGroupType);

                $parent = Invoice::find($get('parent_id'));
                if($parent){
                    $description .= ' della ' . lcfirst($parent?->docType->description);
                    $description .= ' n.ro ' . $parent?->getNewInvoiceNumber();
                    $description .= ' del ' . Carbon::parse($parent?->invoice_date)->format('d/m/Y');

                    $motivation = ReversalMotivationType::find($get('reversal_motivation_type_id'))?->name;
                    if($motivation)
                        $description .= ' per ' . lcfirst($motivation) . '.';
                }
            } else {
                if($new === 'new_doc'){
                    $set('description', '');
                    $set('reference_date_from', '');
                    $set('reference_date_to', '');
                    $set('reference_number_from', '');
                    $set('reference_number_to', '');
                    $set('total_number', '');
                }
                if($new === 'new_ref'){
                    $set('reference_date_from', '');
                    $set('reference_date_to', '');
                    $set('reference_number_from', '');
                    $set('reference_number_to', '');
                    $set('total_number', '');
                }

                $contractDescription = NewContract::find($get('contract_id'))?->lastDetail?->invoice_description ?? '';

                $description = '(ab' . $year .') ' . $contractDescription . ' ';

                // $description .= 'Corrispettivo per ' . strtolower($accrualType) . ' ';

                $invoiceReference = $get('invoice_reference');
                if ($invoiceReference) {
                    $dateFrom = $get('reference_date_from');
                    $dateTo = $get('reference_date_to');
                    if ($dateFrom) {
                        $description .= 'per il periodo dal ' . static::formatDate($dateFrom);

                        if ($dateTo) {
                            $description .= ' al ' . static::formatDate($dateTo);
                        }
                    }

                    $numberFrom = $get('reference_number_from');
                    $numberTo = $get('reference_number_to');
                    if ($numberFrom) {
                        $description .= 'dal verbale numero ' . $numberFrom;

                        if ($numberTo) {
                            $description .= ' al verbale numero ' . $numberTo;

                            $total = $get('reference_number_to') - $get('reference_number_from') + 1;
                            $set('total_number', $total);
                            if ($total) {
                                $description .= ' per un totale di ' . $total . ' verbali';
                            }
                        }
                    }


                }
            }

            // $set('description', trim($description));
        }

        $set('description', trim($description));
    }

    // Testi di aiuto delle opzioni della duplicazione fattura (usati sia nella pagina di visualizzazione che in quella di modifica)
    public const DUPLICATE_HELP = [
        'update_years' => "Imposta anno di bilancio e anno di competenza all'anno corrente. Se non spuntata vengono copiati quelli della fattura originale (se più vecchi di 11 anni viene comunque usato l'anno corrente).",
        'duplicate_reference' => "Copia Riferimento, Da/A data, Dal/Al numero e Totali, insieme alla descrizione, alle note interne della fattura originale e alle date di inizio/fine periodo delle voci (nella descrizione viene aggiornato solo l'anno di bilancio (abNN)). Se non spuntata i riferimenti restano vuoti e la descrizione viene ricomposta dal contratto.",
        'duplicate_items' => "Copia le voci inserite manualmente (descrizione, codice, aliquota IVA). Imposta di bollo, riepiloghi, ritenute e casse previdenziali vengono ricalcolati automaticamente. Se non spuntata la fattura viene creata senza voci.",
        'duplicate_amounts' => "Copia quantità, unità di misura, prezzo unitario e importi delle voci, e quindi i totali della fattura. Se non spuntata le voci vengono copiate senza importi, da compilare.",
    ];

    public const DUPLICATE_YEARS_FORCED_MESSAGE = "Attenzione: l'anno di bilancio o di competenza della fattura originale è fuori dall'intervallo ammesso ed è stato impostato all'anno corrente";

    /**
     * Sostituisce nella descrizione solo il codice dell'anno di bilancio (abNN)
     * lasciando invariato il resto del testo (anche se modificato dall'operatore)
     */
    public static function replaceBudgetYearCode(?string $description, $budgetYear): ?string
    {
        if (blank($description) || ! preg_match('/^\d{4}$/', (string) $budgetYear)) {
            return $description;
        }

        return preg_replace('/\(ab\d{2}\)/', '(ab' . substr((string) $budgetYear, 2) . ')', $description);
    }

    /**
     * Imposta anno di bilancio e anno di competenza della fattura duplicata:
     * se richiesto li attualizza all'anno corrente, altrimenti mantiene quelli della fattura originale
     * (copiati da replicate), riportandoli all'anno corrente solo se fuori dall'intervallo ammesso dal form.
     * Restituisce true se almeno uno dei due anni originali è stato forzato all'anno corrente.
     */
    // Genera il PDF della fattura ("soft" = Semplice, "hard" = Strutturata): usato dalla stampa della fattura e dal download massivo dei PDF
    public static function buildInvoicePdf(Invoice $record, string $selection = 'hard')
    {
        $vats = $record->vatResume();                                           // Creazione array con dati riepiloghi IVA
        // dd($vats);
        $funds = $record->getFundBreakdown();                                   // Creazione array con dati casse previdenziali
        // dd($funds);
        if(count($funds) > 0)
            $vats = $record->updateResume($vats, $funds);                       // Aggiorna l'array con dati riepiloghi IVA con i dati delle casse previdenziali
        // dd($vats);
        $grouped = collect($vats)                                               // Raggruppamento dati riepilochi IVA in base a aliquota
            ->groupBy('%')
            ->where('auto', false)
            ->map(function ($items, $percent){
                return [
                    '%' => $percent,
                    'taxable' => $items->sum('taxable'),
                    'vat' => $items->sum('vat'),
                    'total' => $items->sum('total'),
                    'norm' => $items->first()['norm'],
                    'free' => $items->first()['free'],
                ];
            })
            ->values()
            ->toArray();

        if($selection == "hard"){
            $pdf = Pdf::loadView('pdf.invoice', [
                'invoice' => $record,
                'vats' => $grouped,
                'funds' => $funds,
            ]);
        }
        else{
            $pdf = Pdf::loadView('pdf.invoice_alt', [
                'invoice' => $record,
                'vats' => $grouped,
                'funds' => $funds,
            ]);
        }

        $pdf->setPaper('A4', 'portrait');

        $pdf->setOptions(['margin-top' => 0]);

        return $pdf;
    }

    // Nome del file PDF della fattura generato dalla stampa (es. fattura-001_02_2026.pdf)
    public static function invoicePdfFileName(Invoice $record): string
    {
        $tipo = '';
        switch($record->docType->name){
            case 'TD00':
                $tipo = 'preavviso';
                break;
            case 'TD99':
                $tipo = 'quadratura';
                break;
            case 'TD01':
                $tipo = 'fattura';
                break;
            case 'TD04':
                $tipo = 'nota';
                break;
        }

        return $tipo . '-' . $record->printNumber() . '.pdf';
    }

    public static function setDuplicateYears(Invoice $newInvoice, bool $updateYears): bool
    {
        $currentYear = now()->year;

        if ($updateYears) {
            $newInvoice->budget_year = $currentYear;                                            // imposto anno corrente
            $newInvoice->accrual_year = $currentYear;                                           // imposto anno corrente
            return false;
        }

        $minRecentYear = $currentYear - 11;                                                     // stesso intervallo della validazione del form
        $isValid = fn ($year) => (int) $year === 1901 || ((int) $year >= $minRecentYear && (int) $year <= $currentYear);

        $forced = false;
        if (! $isValid($newInvoice->budget_year)) {
            $newInvoice->budget_year = $currentYear;
            $forced = true;
        }
        if (! $isValid($newInvoice->accrual_year)) {
            $newInvoice->accrual_year = $currentYear;
            $forced = true;
        }

        return $forced;
    }

    protected static function formatDate($date): string
    {
        if (is_string($date)) {
            return Carbon::parse($date)->format('d/m/Y');
        }

        if ($date instanceof Carbon || $date instanceof \DateTime) {
            return $date->format('d/m/Y');
        }

        return (string) $date;
    }
}
