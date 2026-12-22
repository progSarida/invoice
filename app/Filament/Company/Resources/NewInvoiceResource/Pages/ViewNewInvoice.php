<?php

namespace App\Filament\Company\Resources\NewInvoiceResource\Pages;

use App\Filament\Support\ScrollsFilteredNavigation;
use App\Enums\PaymentStatus;
use App\Enums\ReversalGroupType;
use App\Enums\SdiStatus;
use App\Filament\Company\Resources\InvoiceResource;
use App\Filament\Company\Resources\NewInvoiceResource;
use App\Models\DocType;
use App\Models\Invoice;
use App\Models\ReversalMotivationType;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Filament\Actions;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Colors\Color;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

class ViewNewInvoice extends ViewRecord
{
    // scorrimento prec./succ. limitato all'elenco filtrato [Ticket 182, 184]
    use ScrollsFilteredNavigation;

    protected static string $resource = NewInvoiceResource::class;

    public function getTitle(): string | Htmlable
    {
        $number = $this->record->getNewInvoiceNumber();
        $doc = DocType::find($this->record->doc_type_id)->description;
        $date = Carbon::parse($this->record->invoice_date)->format('d/m/Y');

        // return $doc . " n. " . $number . " del " . $date;
        return "n.ro " . $number . " del " . $date;
    }

    protected function getHeaderActions(): array
    {
        $currentDoc = $this->record;
        // Precedente per ID: semplicemente ID minore
        $previousIDoc = $this->filteredNavigationQuery()->where('id', '<', $currentDoc->id)->orderBy('id', 'desc')->first();
        // Successivo per ID: semplicemente ID maggiore
        $nextIDoc = $this->filteredNavigationQuery()->where('id', '>', $currentDoc->id)->orderBy('id', 'asc')->first();
        // Precedente per invoice_date: data precedente O stessa data con ID minore
        $previousDDoc = $this->filteredNavigationQuery()->where(function ($query) use ($currentDoc) {
                $query->where('invoice_date', '<', $currentDoc->invoice_date)
                    ->orWhere(function ($q) use ($currentDoc) {
                        $q->where('invoice_date', '=', $currentDoc->invoice_date)
                        ->where('id', '<', $currentDoc->id);
                    });
            })
            ->orderBy('invoice_date', 'desc')->orderBy('id', 'desc')->first();
        // Successivo per invoice_date: data successiva O stessa data con ID maggiore
        $nextDDoc = $this->filteredNavigationQuery()->where(function ($query) use ($currentDoc) {
                $query->where('invoice_date', '>', $currentDoc->invoice_date)
                    ->orWhere(function ($q) use ($currentDoc) {
                        $q->where('invoice_date', '=', $currentDoc->invoice_date)
                        ->where('id', '>', $currentDoc->id);
                    });
            })
            ->orderBy('invoice_date', 'asc')->orderBy('id', 'asc')->first();

        return [
            Actions\Action::make('back')
                ->label('Indietro')
                ->url($this->getResource()::getUrl('index'))
                ->color('gray'),
            // Scorrimento fatture
            Actions\Action::make('previous_d_doc')
                ->label('Data prec.')
                ->color('info')
                ->icon('heroicon-o-arrow-left-circle')
                ->visible(function () use ($previousDDoc) { return $previousDDoc;})
                ->action(function () use ($previousDDoc) {
                    $this->redirect(NewInvoiceResource::getUrl('view', ['record' => $previousDDoc->id]));
                }),
            Actions\Action::make('next_d_doc')
                ->label('Data succ.')
                ->color('info')
                ->icon('heroicon-o-arrow-right-circle')
                ->visible(function () use ($nextDDoc) { return $nextDDoc;})
                ->action(function () use ($nextDDoc) {
                    $this->redirect(NewInvoiceResource::getUrl('view', ['record' => $nextDDoc->id]));
                }),
            Actions\Action::make('previous_i_doc')
                ->label('Id prec.')
                ->color('gray')
                ->icon('heroicon-o-arrow-left-circle')
                ->visible(function () use ($previousIDoc) { return $previousIDoc;})
                ->action(function () use ($previousIDoc) {
                    $this->redirect(NewInvoiceResource::getUrl('view', ['record' => $previousIDoc->id]));
                }),
            Actions\Action::make('next_i_doc')
                ->label('Id succ.')
                ->color('gray')
                ->icon('heroicon-o-arrow-right-circle')
                ->visible(function () use ($nextIDoc) { return $nextIDoc;})
                ->action(function () use ($nextIDoc) {
                    $this->redirect(NewInvoiceResource::getUrl('view', ['record' => $nextIDoc->id]));
                }),
            Actions\ActionGroup::make([
                // Stampa fattura
                Actions\Action::make('stampa_pdf')
                    ->label('Stampa')
                    ->icon('heroicon-o-printer')
                    ->color(Color::rgb('rgb(255, 0, 0)'))
                    ->requiresConfirmation()
                    ->modalHeading('Selezione stampa')
                    ->modalDescription('Seleziona il tipo di stampa per la fattura')
                    ->modalSubmitActionLabel('Selezione')
                    ->form([
                        Select::make('selection')->label('Tipo stampa')
                            ->options([
                                    "soft" => "Semplice",
                                    "hard" => "Strutturata"
                                ]
                            )
                            ->default('soft'),
                    ])
                    ->action(function (Invoice $record, $data) {
                        // generazione PDF spostata in NewInvoiceResource::buildInvoicePdf (usata anche dal download massivo dei PDF)
                        $pdf = NewInvoiceResource::buildInvoicePdf($record, $data['selection']);

                        return response()->streamDownload(function () use ($pdf) {
                            echo $pdf->output();
                        }, NewInvoiceResource::invoicePdfFileName($record));
                    }),
                Actions\Action::make('getStatus')
                    ->label('Aggiorna stato SDI')
                    ->icon('tabler-refresh')
                    ->visible(fn($record) => $record->sdi_status != SdiStatus::DA_INVIARE && !($record->docType->name == 'TD00' || $record->docType->name == 'TD99'))
                    ->action(function (Invoice $record, array $data) {
                        // Dispatch del job in background
                        \App\Jobs\UpdateInvoiceSdiStatusJob::dispatch(
                            $record,
                            $data['password'],
                            \Filament\Facades\Filament::getTenant()->id,
                            auth()->id()
                        );

                        Notification::make()
                            ->title('Aggiornamento in elaborazione')
                            ->body("L'aggiornamento dello stato per la fattura {$record->getNewInvoiceNumber()} è stato messo in coda. Riceverai una notifica al termine.")
                            ->info()
                            ->send();
                    })
                    ->disabled(function (Invoice $record) {
                        // return $record->service_code != null;
                        return $record->sdi_status->lockUpdate();
                    })
                    ->form([
                        TextInput::make('password')
                            ->label('Password SOAP')
                            ->password()
                            ->revealable()
                            ->required(),
                    ])
                    ->requiresConfirmation(),
                Actions\Action::make('manage_reject')
                    ->label('Gestisci rifiuto')
                    ->icon('fluentui-mail-dismiss-20-o')
                    ->color(Color::rgb('rgb(255, 0, 0)'))
                    ->visible(fn ($record) => $record->sdi_status == SdiStatus::RIFIUTATA)
                    ->requiresConfirmation()
                    ->modalHeading('Selezione tipo rifiuto')
                    ->modalDescription('Seleziona il tipo di rifiuto per il documento')
                    ->modalSubmitActionLabel('Conferma')
                    ->form([
                        Select::make('selection')
                            ->label('')
                            ->options(
                                collect(SdiStatus::cases())
                                    ->filter(fn (SdiStatus $status) => $status->showReject())
                                    ->mapWithKeys(fn ($status) => [
                                        $status->value => $status->getLabel() ?? $status->name
                                    ])
                            ),
                    ])
                    ->action(function (Invoice $record, $data) {
                        $record->update([
                            'sdi_status' => $data['selection'],
                        ]);

                        Notification::make()
                            ->title('Stato SDI aggiornato')
                            ->body('Lo stato SDI del documento ' . $record->getNewInvoiceNumber() . ' è stato aggiornato a ' . $record->sdi_status->getLabel())
                            ->icon('heroicon-o-check-circle')
                            ->success()
                            ->send();
                    }),
                Actions\Action::make('manage_discard')
                    ->label('Gestisci scarto')
                    ->icon('fluentui-mail-error-20-o')
                    ->color(Color::rgb('rgb(255, 0, 0)'))
                    ->visible(fn ($record) => $record->sdi_status == SdiStatus::SCARTATA)
                    ->requiresConfirmation()
                    ->modalHeading('Selezione tipo scarto')
                    ->modalDescription('Seleziona il tipo di scarto per il documento')
                    ->modalSubmitActionLabel('Conferma')
                    ->form([
                        Select::make('selection')
                            ->label('')
                            ->options(
                                collect(SdiStatus::cases())
                                    ->filter(fn (SdiStatus $status) => $status->showDiscard())
                                    ->mapWithKeys(fn ($status) => [
                                        $status->value => $status->getLabel() ?? $status->name
                                    ])
                            ),
                    ])
                    ->action(function (Invoice $record, $data) {
                        $record->update([
                            'sdi_status' => $data['selection'],
                        ]);

                        Notification::make()
                            ->title('Stato SDI aggiornato')
                            ->body('Lo stato SDI del documento ' . $record->getNewInvoiceNumber() . ' è stato aggiornato a ' . $record->sdi_status->getLabel())
                            ->icon('heroicon-o-check-circle')
                            ->success()
                            ->send();
                    }),

                Actions\Action::make('duplica_fattura')
                    ->authorize('create')
                    ->hidden(fn(Invoice $record) => $record->parent_id || $record->sdi_status == SdiStatus::DA_INVIARE|| $record->sdi_status == SdiStatus::PREAVVISO || $record->sdi_status == SdiStatus::QUADRATURA)
                    ->label('Duplica')
                    ->icon('heroicon-o-document-duplicate')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Duplica Fattura')
                    ->modalDescription('Vuoi creare una copia di questa fattura? La nuova fattura avrà un nuovo numero e una nuova data.')
                    ->modalSubmitActionLabel('Duplica')
                    ->form([
                        Checkbox::make('update_years')
                            ->label('Attualizza anno di bilancio e di competenza')
                            ->helperText(NewInvoiceResource::DUPLICATE_HELP['update_years'])
                            ->default(true),
                        Checkbox::make('duplicate_reference')
                            ->label('Duplica i riferimenti della fattura')
                            ->helperText(NewInvoiceResource::DUPLICATE_HELP['duplicate_reference'])
                            ->live()
                            ->default(false),
                        Checkbox::make('duplicate_items')
                            ->label('Duplica anche le voci della fattura')
                            ->helperText(NewInvoiceResource::DUPLICATE_HELP['duplicate_items'])
                            ->live()
                            ->default(true),
                        Checkbox::make('duplicate_amounts')
                            ->label('Duplica anche gli importi')
                            ->helperText(NewInvoiceResource::DUPLICATE_HELP['duplicate_amounts'])
                            ->visible(fn (Get $get) => $get('duplicate_items'))
                            ->default(false),
                    ])
                    ->action(function (Get $get, Set $set, Invoice $record, array $data) {
                        try {
                            $duplicateAmounts = $data['duplicate_items'] ? $data['duplicate_amounts'] : false;
                            DB::beginTransaction();

                            $newInvoice = $record->replicate();                                             // creo una nuova istanza della fattura
Log::info('Fattura replicata -------------------------------------------');
                            $newInvoice->contract_detail_id = $newInvoice->contract?->lastDetail?->id;      // metto l'id del dettaglio contratto in vigore
Log::info('ID dettaglio contratto');
                            $newInvoice->parent_id = null;                                                  // resetto la fattura stornata (in caso di nota di credito)
Log::info('Resetto parent_id');
                            $newInvoice->year = now()->year;                                                // imposto anno corrente
                            $newInvoice->number = $newInvoice->calculateNextInvoiceNumber();                // genero il numero fattura

                            $newInvoice->invoice_date = now()->format('Y-m-d');                             // imposto la data di oggi
Log::info('Aggiornati numero, anno e data fattura');
                            $yearsForced = NewInvoiceResource::setDuplicateYears($newInvoice, (bool) $data['update_years']);   // anno corrente o anni della fattura originale
Log::info('Reset anni bilancio e gestione');
                            if(!$data['duplicate_reference']){
                                $newInvoice->invoice_reference = null;                                      // resetto i campi del riferimento (unici per fattura)
                                $newInvoice->reference_date_from = null;
                                $newInvoice->reference_date_to = null;
                                $newInvoice->reference_number_from = null;
                                $newInvoice->reference_number_to = null;
                                $newInvoice->total_number = null;
                            }
Log::info('Reset riferimenti');
                            if ($data['duplicate_reference'] && filled($record->description)) {
                                // con i riferimenti mantengo la descrizione originale (e le note interne), aggiornando solo il codice (abNN)
                                $newInvoice->description = NewInvoiceResource::replaceBudgetYearCode($record->description, $newInvoice->budget_year);
                            } else {
                                $newInvoice->description = static::generateDescriptionFromModel($newInvoice);   // creo la nuova descrizione
                                $newInvoice->free_description = null;
                            }
Log::info('Reset descrizione');
                            $newInvoice->payment_status = PaymentStatus::WAITING;                           // imposto lo stato pagamento a 'In attesa'
                            $newInvoice->last_payment_date = null;                                          // resetto la data dell'ultimo pagamento
Log::info('Reset dati pagamento');
                            $newInvoice->total_payment = 0.0;                                               // imposto a zero il totale dei pagamenti della fattura
                            $newInvoice->total_notes = 0.0;                                                 // imposto a zero il totale delle note di credito della fattura
Log::info('Reset totali associati');
                            $newInvoice->sdi_status = SdiStatus::DA_INVIARE;                                // resetto i campi dello sdi (unici per fattura)
                            $newInvoice->service_code = null;
                            $newInvoice->sdi_code = null;
                            $newInvoice->sdi_date = null;
                            $newInvoice->pdf_path = null;
                            $newInvoice->xml_path = null;
Log::info('Reset dati SDI');
                            if(!$duplicateAmounts){
                                $newInvoice->total = 0.0;                                                   // se non devo copiare gli importi
                                $newInvoice->no_vat_total = 0.0;                                            // azzero i totali
                                $newInvoice->vat = 0.0;                                                     // azzero l'IVA
Log::info('Reset totali');
                            }
                            $newInvoice->save();                                                            // salvo la nuova fattura
                                                                                                            // (il boot method genererà automaticamente invoice_uid)
Log::info('Salvataggio');
                            if ($data['duplicate_items']) {
                                $items = $record->invoiceItems()->whereNotNull('invoice_element_id')->get();
                                foreach ($items as $key => $item) {                                         // duplico gli InvoiceItem collegati
Log::info("Id voce copiata: {$item->id}");
                                    $newItem = $item->replicate();
                                    $newItem->invoice_id = $newInvoice->id;

                                    // le date del periodo della voce seguono l'opzione di duplicazione dei riferimenti
                                    $newItem->start_date = $data['duplicate_reference'] ? $item->start_date : null;
                                    $newItem->end_date = $data['duplicate_reference'] ? $item->end_date : null;
                                    $newItem->code = $item->code ?? null;
                                    $newItem->quantity = $data['duplicate_amounts'] ? $item->quantity : null;
                                    $newItem->measure_unit = $data['duplicate_amounts'] ? $item->measure_unit : null;
                                    $newItem->unit_price = $data['duplicate_amounts'] ? $item->unit_price : null;
                                    $newItem->amount = $data['duplicate_amounts'] ? $item->amount : 0.00;
                                    $newItem->taxable = $data['duplicate_amounts'] ? $item->taxable : 0.00;
                                    $newItem->total = $data['duplicate_amounts'] ? $item->total : 0.00;

                                    $newItem->save();

                                    $newItem->calculateTotal();
                                    $newItem->save();
                                }

                                if (isset($newItem)) {                                                      // operazioni per inserimenti bollo e riepiloghi (una sola volta, sull'insieme delle voci copiate)
                                    $newItem->checkStampDuty();
                                }
Log::info('Copia voci');
                            }

                            // riepiloghi, ritenute, casse e totali vengono completati prima del commit:
                            // in caso di errore la duplicazione viene annullata per intero (niente fatture salvate a metà)
                            $newInvoice->refresh();
                            $anyItem = $newInvoice->invoiceItems()->whereNotNull('invoice_element_id')->first();
                            if ($anyItem) {
                                $anyItem->autoInsert();
                            }
                            $newInvoice->updateTotal();
                            DB::commit();
Log::info('Commit');
                            Notification::make()
                                ->title('Fattura duplicata con successo')
                                ->body('Nuova fattura creata con numero: ' . $newInvoice->getNewInvoiceNumber()
                                    . ($yearsForced ? '. ' . NewInvoiceResource::DUPLICATE_YEARS_FORCED_MESSAGE : ''))
                                ->success()
                                ->send();
Log::info('Notifica');
                            // Reindirizza alla nuova fattura
                            return redirect($this->getResource()::getUrl('view', ['record' => $newInvoice]));

                        } catch (\Exception $e) {
                            if (DB::transactionLevel() > 0) {
                                DB::rollBack();                                                             // annullo la duplicazione: nessuna fattura salvata a metà
                            }
                            Notification::make()
                                ->title('Errore nella duplicazione')
                                ->body('Si è verificato un errore: ' . $e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                Actions\Action::make('nota_credito')
                    ->authorize('create')
                    ->hidden(fn(Invoice $record) => $record->parent_id || $record->sdi_status == SdiStatus::DA_INVIARE || $record->sdi_status == SdiStatus::PREAVVISO || $record->sdi_status == SdiStatus::QUADRATURA)
                    ->label('Crea Nota di credito')
                    ->icon('heroicon-o-document-duplicate')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Crea nota di credito')
                    ->modalDescription('Vuoi creare una nota di credito per questa fattura?')
                    ->modalSubmitActionLabel('Crea')
                    ->form([
                        Select::make('reversal_group_type')
                            ->label('Tipo annullamento')
                            ->helperText("Totale: la nota storna l'intera fattura. Parziale: la nota storna solo una parte della fattura e, dopo la creazione, vanno corretti a mano gli importi delle voci. In entrambi i casi la nota viene creata con tutte le voci e gli importi della fattura; il tipo scelto viene riportato nella descrizione (\"a storno totale/parziale\") e determina le motivazioni disponibili.")
                            ->required()
                            ->live()
                            ->options(
                                collect(ReversalGroupType::cases())
                                    ->filter(fn (ReversalGroupType $enum) => $enum !== ReversalGroupType::BOTH)
                                    ->mapWithKeys(fn (ReversalGroupType $enum) => [$enum->value => $enum->getLabel()])
                            )
                            ->preload(),
                        Select::make('reversal_motivation_type_id')
                            ->label('Motivazione emissione nota di credito')
                            ->helperText("Viene riportata nella descrizione della nota (\"per ...\"). L'elenco mostra le motivazioni previste per il tipo di annullamento scelto e quelle valide per entrambi i tipi: scegliere prima il tipo di annullamento.")
                            ->required()
                            ->live()
                            ->options(function (Get $get) {
                                $state = $get('reversal_group_type');

                                if ($state) {
                                    // Trasforma la stringa nel caso dell'Enum corrispondente
                                    $reversalGroupType = ReversalGroupType::tryFrom($state);

                                    // Verifica che la trasformazione sia riuscita e che non sia 'both'
                                    // (visto che getInverse non gestisce 'both' e andrebbe in errore)
                                    if ($reversalGroupType && $reversalGroupType !== ReversalGroupType::BOTH) {

                                        $options = ReversalMotivationType::where('reversal_group_type', '!=', $reversalGroupType->getInverse())
                                                    ->orderBy('order')
                                                    ->get();

                                        return $options->pluck('name', 'id')->toArray();
                                    }
                                }

                                return [];
                            })
                            ->searchable()
                            ->preload(),
                    ])
                    ->action(function (Get $get, Set $set, Invoice $record, array $data) {
                        try {
Log::info('===== INIZIO AZIONE NOTA CREDITO =====');
                            DB::beginTransaction();

                            $newInvoice = $record->replicate();                                             // creo una nuova istanza della fattura
Log::info('Nota di credito creata ---------------------------------------');
                            // $newInvoice->contract_detail_id = $newInvoice->contract?->lastDetail?->id;      // metto l'id del dettaglio contratto in vigore
                            $newInvoice->contract_detail_id = null;                                         // non metto l'id del dettaglio contratto
Log::info('ID dettaglio contratto');
                            $newInvoice->doc_type_id = DocType::where('name', 'TD04')->first()->id;         // assegno il tipo di documento nota di credito
Log::info('Assegno il tipo di documento \'Nota di credito\'');
                            $newInvoice->reversal_group_type = $data['reversal_group_type'];                // assegno tipo annullamento
Log::info('Assegno tipo annullamento');
                            $newInvoice->reversal_motivation_type_id = $data['reversal_motivation_type_id'];// assegno motivazione emissione nota di credito
Log::info('Assegno motivazione emissione nota di credito');
                            $newInvoice->parent_id = $record->id;                                           // assegno la fattura stornata
Log::info('Assegno parent_id');
                            $newInvoice->year = now()->year;                                                // imposto anno corrente
                            $newInvoice->number = $newInvoice->calculateNextInvoiceNumber();                // genero il numero fattura

                            $newInvoice->invoice_date = now()->format('Y-m-d');                             // imposto la data di oggi
Log::info('Aggiornati numero, anno e data fattura');
                            // imposto anni di gestione e di bilancio corrente
                            // mantengo i riferimenti
                            $newInvoice->description = static::generateDescriptionFromModel($newInvoice);   // creo la nuova descrizione
                            $newInvoice->free_description = null;
Log::info('Reset descrizione');
                            $newInvoice->payment_status = PaymentStatus::WAITING;                           // imposto lo stato pagamento a 'In attesa'
                            $newInvoice->last_payment_date = null;                                          // resetto la data dell'ultimo pagamento
Log::info('Reset dati pagamento');
                            $newInvoice->total = 0.0;                                                       // azzero i totali
                            $newInvoice->no_vat_total = 0.0;                                                //
                            $newInvoice->vat = 0.0;                                                         // azzero l'IVA
Log::info('Reset totali');
                            $newInvoice->total_payment = 0.0;                                               // imposto a zero il totale dei pagamenti della fattura
                            $newInvoice->total_notes = 0.0;                                                 // imposto a zero il totale delle note di credito della fattura
Log::info('Reset totali associati');
                            $newInvoice->sdi_status = SdiStatus::DA_INVIARE;                                // resetto i campi dello sdi (unici per fattura)
                            $newInvoice->service_code = null;
                            $newInvoice->sdi_code = null;
                            $newInvoice->sdi_date = null;
                            $newInvoice->pdf_path = null;
                            $newInvoice->xml_path = null;
Log::info('Reset dati SDI');
                            //mantengo i totali
                            $newInvoice->save();                                                            // salvo la nuova fattura
                                                                                                            // (il boot method genererà automaticamente invoice_uid)
                                                                                                            // (l'hook created genererà le voci)
Log::info('Salvataggio');
                            DB::commit();
Log::info('Commit');
                            Notification::make()
                                ->title('Nota di credito con successo')
                                ->body('Nota di credito creata con numero: ' . $newInvoice->getNewInvoiceNumber())
                                ->success()
                                ->send();
Log::info('Notifica');
Log::info('===== FINE AZIONE NOTA CREDITO =====');
                            // Reindirizza alla nuova fattura
                            return redirect($this->getResource()::getUrl('view', ['record' => $newInvoice]));

                        } catch (\Exception $e) {
                            if (DB::transactionLevel() > 0) {
                                DB::rollBack();                                                             // annullo la creazione: nessuna nota di credito salvata a metà
                            }
                            Notification::make()
                                ->title('Errore nella creazione della nota di credito')
                                ->body('Si è verificato un errore: ' . $e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                Actions\Action::make('converti_in_fattura')
                    // ->hidden(fn(Invoice $record) => !is_null($record->parent_id))
                    ->hidden(fn(Invoice $record) => $record->parent_id || $record->sdi_status == SdiStatus::PREAVVISO || $record->sdi_status == SdiStatus::QUADRATURA)
                    ->label('Converti in fattura')
                    ->icon('heroicon-o-document-duplicate')
                    ->color('warning')
                    ->visible(fn($record) => $record->docType->name == 'TD00')
                    ->requiresConfirmation()
                    ->modalHeading('Converti in Fattura')
                    ->modalDescription('Vuoi convertire il preavviso di fattura in una fattura?')
                    ->modalSubmitActionLabel('Converti')
                    ->action(function (Invoice $record) {
                        try {
                            DB::beginTransaction();

                            $record->doc_type_id = DocType::where('name', 'TD01')->first()->id;
                            $record->number = $record->calculateNextInvoiceNumber();
                            $record->invoice_date = today();
                            $record->sdi_status = SdiStatus::DA_INVIARE;

                            $record->save();                                                        // salvo la fattura (il boot method genererà automaticamente invoice_uid)
                                                                                                    // (prima del commit, così in caso di errore la conversione viene annullata)
                            DB::commit();

                            Notification::make()
                                ->title('Fattura convertita con successo')
                                ->body('Nuova fattura creata con numero: ' . $record->getNewInvoiceNumber())
                                ->success()
                                ->send();

                            // Reindirizza alla nuova fattura
                            return redirect($this->getResource()::getUrl('edit', ['record' => $record]));

                        } catch (\Exception $e) {
                            if (DB::transactionLevel() > 0) {
                                DB::rollBack();                                                     // annullo la conversione: il preavviso resta invariato
                            }
                            $record->refresh();                                                     // ripristino i dati del preavviso modificati in memoria
                            Notification::make()
                                ->title('Errore nella conversione in fattura')
                                ->body('Si è verificato un errore: ' . $e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),
                    Actions\Action::make('addFile')
                        ->label('Carica allegati')
                        ->icon('heroicon-o-document-arrow-up')
                        ->color('info')
                        ->modalSubmitActionLabel('Carica')
                        ->modalWidth('lg')
                        ->form([
                            FileUpload::make('attachments')
                                ->label('Seleziona File')
                                ->multiple()
                                ->disk(fn() => config('filesystems.default'))   // closure = runtime
                                ->directory(fn($record) => 'invoices/attachments/' . $record->id)
                                ->getUploadedFileNameForStorageUsing(function ($file, $record) {
                                    $filename  = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
                                    $extension = $file->getClientOriginalExtension();
                                    $finalName = $filename . '.' . $extension;
                                    $disk      = config('filesystems.default');
                                    $basePath  = 'invoices/attachments/' . $record->id;
                                    $counter   = 1;
                                    while (Storage::disk($disk)->exists($basePath . '/' . $finalName)) {
                                        $finalName = $filename . '_' . $counter . '.' . $extension;
                                        $counter++;
                                    }
                                    return $finalName;
                                })
                                ->required(),
                        ])
                        ->action(function (array $data, $record) {
                            Notification::make()
                                ->title('Caricamento completato')
                                ->body('I file sono stati caricati correttamente.')
                                ->success()
                                ->send();
                        }),

                    Actions\Action::make('subFile')
                        ->label('Elimina allegati')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->form([
                            Select::make('files_to_delete')
                                ->label('Seleziona i file da eliminare')
                                ->multiple()                                     // <-- multiplo
                                ->options(function ($record) {
                                    if (!$record || !$record->id) {
                                        return [];
                                    }

                                    $basePath = 'invoices/attachments/' . $record->id;
                                    $files = Storage::files($basePath);

                                    return collect($files)->mapWithKeys(function ($file) {
                                        return [$file => basename($file)];
                                    })->toArray();
                                })
                                ->required()
                                ->native(false)
                                ->searchable(),
                        ])
                        ->requiresConfirmation()
                        ->modalHeading('Elimina allegati')
                        ->modalDescription('Questa azione non può essere annullata.')
                        ->modalSubmitActionLabel('Elimina')
                        ->modalCancelActionLabel('Annulla')
                        ->action(function (array $data) {
                            $files = $data['files_to_delete'] ?? [];
                            if (!is_array($files)) {
                                $files = [$files];
                            }

                            $deleted = [];
                            $notFound = [];

                            foreach ($files as $file) {
                                if (Storage::exists($file)) {
                                    Storage::delete($file);
                                    $deleted[] = basename($file);
                                } else {
                                    $notFound[] = basename($file);
                                }
                            }

                            if (!empty($deleted)) {
                                Notification::make()
                                    ->title('File eliminati: ' . count($deleted))
                                    ->body(implode(', ', $deleted))
                                    ->success()
                                    ->send();
                            }

                            if (!empty($notFound)) {
                                Notification::make()
                                    ->title('File non trovati: ' . count($notFound))
                                    ->body(implode(', ', $notFound))
                                    ->warning()
                                    ->send();
                            }
                        }),
                Actions\Action::make('attachments')
                    ->label('Scarica allegati')
                    ->color('info')
                    ->icon('heroicon-o-paper-clip')
                    ->visible(fn ($record) => (bool) count($record->postalExpenses) > 0)
                    ->requiresConfirmation()
                    ->modalHeading('Selezione archivio')
                    ->modalDescription('Seleziona il contenuto dell\'archivio degli allegati')
                    ->modalSubmitActionLabel('Selezione')
                    ->form([
                        Select::make('selection')->label('Contenuto archivio')
                            ->options([
                                    "all" => "Tutto",
                                    "postal" => "Solo spese postali"
                                ]
                            )
                            ->default('soft'),
                    ])
                    ->action(function ($record, $data) {
                        set_time_limit(300);
                        $disk = config('filesystems.default');
                        $zip = new ZipArchive();
                        $zipFileName = 'spese_postali_' . $record->id . '_' . time() . '.zip';
                        $zipPath = storage_path('app/temp/' . $zipFileName);

                        if (!is_dir(storage_path('app/temp'))) {
                            mkdir(storage_path('app/temp'), 0755, true);
                        }

                        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
                            $addedFiles = 0;
                            $fileCounter = 0;

                            // Allegati delle spese postali (sempre inclusi)
                            foreach ($record->postalExpenses as $index => $expense) {
                                $attachments = [
                                    'atto'          => $expense->act_attachment_path,
                                    'notifica'      => $expense->notify_attachment_path,
                                    'rifatturazione'=> $expense->reinvoice_attachment_path,
                                ];

                                foreach ($attachments as $type => $path) {
                                    if (!$path || !Storage::disk($disk)->exists($path)) {
                                        continue;
                                    }

                                    try {
                                        $stream = Storage::disk($disk)->readStream($path);
                                        if ($stream === false) {
                                            throw new \Exception("Impossibile aprire lo stream");
                                        }

                                        $tempFile = tempnam(sys_get_temp_dir(), 'zip_');
                                        file_put_contents($tempFile, stream_get_contents($stream));
                                        if (is_resource($stream)) fclose($stream);

                                        $fileName = basename($path);
                                        $zipEntryName = sprintf('%02d_%s_%s', ++$fileCounter, $type, $fileName);

                                        $zip->addFile($tempFile, $fileName);
                                        $addedFiles++;

                                        register_shutdown_function(function() use ($tempFile) {
                                            if (file_exists($tempFile)) @unlink($tempFile);
                                        });
                                    } catch (\Exception $e) {
                                        logger()->error("Errore download file", ['path' => $path, 'error' => $e->getMessage()]);
                                    }
                                }
                            }

                            // === AGGIUNTA: File extra nella cartella invoices/attachments ===
                            if ($data['selection'] == 'all') {
                                $extraFolder = 'invoices/attachments/' . $record->id;                       // $record->attachment_path

                                if (Storage::disk($disk)->exists($extraFolder)) {
                                    $files = Storage::disk($disk)->files($extraFolder);

                                    foreach ($files as $path) {
                                        try {
                                            $stream = Storage::disk($disk)->readStream($path);
                                            if ($stream === false) continue;

                                            $tempFile = tempnam(sys_get_temp_dir(), 'zip_');
                                            file_put_contents($tempFile, stream_get_contents($stream));
                                            fclose($stream);

                                            $fileName = basename($path);
                                            $zipEntryName = sprintf('%02d_allegato_extra_%s', ++$fileCounter, $fileName);

                                            $zip->addFile($tempFile, $fileName);
                                            $addedFiles++;

                                            register_shutdown_function(function() use ($tempFile) {
                                                if (file_exists($tempFile)) @unlink($tempFile);
                                            });
                                        } catch (\Exception $e) {
                                            logger()->error("Errore file extra", ['path' => $path, 'error' => $e->getMessage()]);
                                        }
                                    }
                                }
                            }

                            $zip->close();

                            if ($addedFiles > 0) {
                                return response()->download($zipPath)->deleteFileAfterSend(true);
                            } else {
                                @unlink($zipPath);
                                Notification::make()->title('Nessun file trovato')->warning()->send();
                            }
                        } else {
                            Notification::make()->title('Errore nella creazione dello ZIP')->danger()->send();
                        }
                    }),
                Actions\EditAction::make()
                    ->label('Gestisci')
                    ->hidden(fn($record) => $record->sdi_status != SdiStatus::DA_INVIARE                                // posso modificare se non è stata inviata
                                            && $record->sdi_status != SdiStatus::RIFIUTATA                              // posso modificare se è stata rifiutata
                                            && $record->sdi_status != SdiStatus::SCARTATA                               // posso modificare se è stata scartata
                                            && $record->sdi_status != SdiStatus::PREAVVISO                              // posso modificare se è un preavviso
                                            && $record->sdi_status != SdiStatus::QUADRATURA),                           // posso modificare se è una quadratura saldi
            ])
            ->label('Operazioni')
            ->icon('heroicon-m-ellipsis-vertical')
            ->color('info')
            ->button(),
        ];
    }

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public static function generateDescriptionFromModel(Invoice $invoice): string
    {
        $description = '';
        $year = substr($invoice->budget_year, 2);

        if (filled($invoice->doc_type_id)) {
            // Carichiamo il tipo documento con la relazione se non è già presente
            $docType = $invoice->docType ?: DocType::with('docGroup')->find($invoice->doc_type_id);

            if ($docType?->docGroup?->name === 'Note di variazione') {

                $description = '(ab' . $year . ') ' . $docType->description;

                // $reversalGroupType = ReversalGroupType::tryFrom($invoice->reversal_group_type)?->getLabel();
                $reversalGroupType = $invoice->reversal_group_type?->getLabel();
                if ($reversalGroupType) {
                    $description .= ' a storno ' . lcfirst($reversalGroupType);
                }

                $parent = $invoice->parent ?: Invoice::find($invoice->parent_id);
                if ($parent) {
                    $description .= ' della ' . lcfirst($parent->docType->description);
                    $description .= ' n.ro ' . $parent->getNewInvoiceNumber();
                    $description .= ' del ' . \Carbon\Carbon::parse($parent->invoice_date)->format('d/m/Y');

                    $motivation = ReversalMotivationType::find($invoice->reversal_motivation_type_id)?->name;
                    if ($motivation) {
                        $description .= ' per ' . lcfirst($motivation) . '.';
                    }
                }
            } else {
                // Caso fatture normali
                $contractDetail = $invoice->contract?->lastDetail;
                $contractDescription = $contractDetail?->invoice_description;

                $description = '(ab' . $year . ') ' . $contractDescription . ' ';

                if ($invoice->invoice_reference) {
                    if ($invoice->reference_date_from) {
                        $description .= 'per il periodo dal ' . \Carbon\Carbon::parse($invoice->reference_date_from)->format('d/m/Y');
                        if ($invoice->reference_date_to) {
                            $description .= ' al ' . \Carbon\Carbon::parse($invoice->reference_date_to)->format('d/m/Y');
                        }
                    }

                    if ($invoice->reference_number_from) {
                        $description .= ' dal verbale numero ' . $invoice->reference_number_from;
                        if ($invoice->reference_number_to) {
                            $description .= ' al verbale numero ' . $invoice->reference_number_to;
                            $total = $invoice->reference_number_to - $invoice->reference_number_from + 1;
                            if ($total > 0) {
                                $description .= ' per un totale di ' . $total . ' verbali';
                            }
                        }
                    }
                }
            }
        }

        return trim($description);
    }
}
