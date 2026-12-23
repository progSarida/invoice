<?php

namespace App\Filament\Company\Resources\BailResource\RelationManagers;

use App\Enums\BailStatus;
use App\Filament\Support\ConfirmedFileRemoval;
use App\Models\Bail;
use App\Models\BailDetail;
use App\Models\Client;
use Filament\Forms;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
// use Illuminate\Database\Eloquent\Builder;
// use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Storage;

class BailDetailsRelationManager extends RelationManager
{
    protected static string $relationship = 'bailDetails';

    protected static ?string $title = 'Storico polizza';

    protected static ?string $modelLabel = 'Rinnovo polizza';

    // stati con pagamento avvenuto, che abilitano il campo 'In data' [Ticket 318]
    // (lo stato arriva come stringa dal form o come enum dal record)
    protected static function isPaidStatus($state): bool
    {
        $status = $state instanceof BailStatus ? $state : BailStatus::tryFrom((string) $state);

        // return in_array($status, [BailStatus::PAYED, BailStatus::RELEASED], true);
        // lo svincolo non è più uno stato di pagamento [Ticket 229]
        return $status === BailStatus::PAYED;
    }

    /**
     * Senza la spunta 'Svincolata' data e attestazione di svincolo vengono svuotate (i campi nascosti non arrivano
     * al salvataggio); la spunta non è una colonna, si ricava dalla data di svincolo [Ticket 229]
     */
    protected static function applyReleaseCheckbox(array $data): array
    {
        if (empty($data['is_released'])) {
            $data['release_date'] = null;
            $data['release_path'] = null;
        }
        unset($data['is_released']);

        return $data;
    }

    public function form(Form $form): Form
    {
        return $form
            ->columns(6)
            ->schema([
                // Forms\Components\DatePicker::make('bill_start')->label('Inizio Polizza')
                //     ->required()
                //     ->extraInputAttributes(['class' => 'text-center'])
                //     ->default(function(){
                //         $bail = $this->getOwnerRecord();
                //         $prev = $bail->lastDetail;
                //         // if($prev) return \Carbon\Carbon::parse($prev->bill_deadline)->addYear($bail->year_duration)->addMonth($bail->month_duration)->addDays($bail->day_duration); // è un rinnovo
                //         // else return \Carbon\Carbon::parse($bail->bill_date);                                                                                                        // prima creazione
                //         if($prev) return $prev->bill_deadline->addYear($bail->year_duration)->addMonth($bail->month_duration)->addDays($bail->day_duration);                        // è un rinnovo
                //         else return $bail->bill_date;                                                                                                                               // prima creazione
                //     })
                //     ->columnSpan(2),
                Forms\Components\DatePicker::make('bill_start')
                    ->label('Inizio Polizza')
                    ->required()
                    ->extraInputAttributes(['class' => 'text-center'])
                    ->default(function () {
                        $bail = $this->getOwnerRecord();
                        $prev = $bail->lastDetail;
                        if ($prev && $prev->bill_deadline) { return $prev->bill_deadline; }                                                                                                 // rinnovo
                        return $bail->bill_date;                                                                                                                                            // prima creazione
                    })
                    ->columnSpan(2),
                // Forms\Components\DatePicker::make('bill_deadline')->label('Scadenza Polizza')
                //     ->required()
                //     ->extraInputAttributes(['class' => 'text-center'])
                //     ->default(function(Get $get){
                //         $bail = $this->getOwnerRecord();
                //         $prev = $bail->lastDetail;
                //         // if($prev) return \Carbon\Carbon::parse($get('bill_start'))->addYear($bail->year_duration)->addMonth($bail->month_duration)->addDays($bail->day_duration);   // è un rinnovo
                //         // else return \Carbon\Carbon::parse($bail->bill_date)->addYear($bail->year_duration)->addMonth($bail->month_duration)->addDays($bail->day_duration);          // prima creazione
                //         if($prev) return \Carbon\Carbon::parse($get('bill_start'))->addYear($bail->year_duration)->addMonth($bail->month_duration)->addDays($bail->day_duration);   // è un rinnovo
                //         else return $bail->bill_date->addYear($bail->year_duration)->addMonth($bail->month_duration)->addDays($bail->day_duration);                                 // prima creazione
                //     })
                //     ->columnSpan(2),
                Forms\Components\DatePicker::make('bill_deadline')
                    ->label('Scadenza Polizza')
                    ->required()
                    ->extraInputAttributes(['class' => 'text-center'])
                    ->default(function (Get $get) {
                        $bail = $this->getOwnerRecord();
                        $prev = $bail->lastDetail;
                        $billStart = $get('bill_start');
                        // if ($prev && $prev->bill_deadline) {
                        //     return \Carbon\Carbon::parse($billStart)->addYears((int) $bail->year_duration)->addMonths((int) $bail->month_duration)->addDays((int) $bail->day_duration);     // rinnovo
                        //     }
                        // return \Carbon\Carbon::parse($bail->bill_date)->addYears((int) $bail->year_duration)->addMonths((int) $bail->month_duration)->addDays((int) $bail->day_duration);   // prima creazione

                        // durata della polizza; se non è indicata, un anno: i rinnovi sono di norma annuali [Ticket 105]
                        $years = (int) $bail->year_duration;
                        $months = (int) $bail->month_duration;
                        $days = (int) $bail->day_duration;
                        if ($years === 0 && $months === 0 && $days === 0) {
                            $years = 1;
                        }
                        $start = ($prev && $prev->bill_deadline) ? $billStart : $bail->bill_date;                                                                                        // rinnovo / prima creazione
                        return \Carbon\Carbon::parse($start)->addYears($years)->addMonths($months)->addDays($days);
                    })
                    ->columnSpan(2),

                Placeholder::make('')
                    ->label('')
                    ->columnSpan(2),

                Forms\Components\TextInput::make('premium')->label('Importo Premio')
                    ->columnSpan(2)
                    ->required()
                    ->default(function (Get $get) {
                        $bail = $this->getOwnerRecord();
                        $prev = $bail->lastDetail;
                        // if ($prev) { return $bail->renewal_premium; }
                        // rinnovo: premio per rinnovo della polizza; se non è indicato, il premio del rinnovo precedente [Ticket 105]
                        if ($prev) { return (float) $bail->renewal_premium > 0 ? $bail->renewal_premium : $prev->premium; }
                        return $bail->first_premium;;
                    })
                    // ->numeric()
                    ->live(onBlur: true)
                    ->debounce(3000)
                    ->extraInputAttributes(['class' => 'text-right'])
                    ->afterStateUpdated(function ($state, $component) {
                        $clean = preg_replace('/[^\d,\.-]/', '', $state);
                        $number = str_replace(',', '.', $clean);
                        $float = floatval($number);
                        $formatted = number_format($float, 2, ',', '.');
                        $component->state($formatted);
                    })
                    ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                    ->dehydrateStateUsing(fn ($state): ?float => is_string($state) ? (float) str_replace(',', '.', str_replace('.', '', $state)) : $state)
                    // ->nullable()
                    ->prefix('€'),
                Forms\Components\Select::make('bail_status')->label('Stato Pagamento')
                    ->columnSpan(2)
                    ->live()
                    // ->options(\App\Enums\BailStatus::class)
                    // solo Da pagare / Pagata, obbligatorio; un nuovo rinnovo parte da pagare [Ticket 229]
                    ->options(BailStatus::paymentOptions())
                    ->required()
                    ->default(BailStatus::TO_PAY->value)
                    // 'In data' si attiva con Pagata o Svincolata (proponendo oggi se vuota) e si svuota con gli altri stati [Ticket 318]
                    ->afterStateUpdated(function ($state, Get $get, Set $set) {
                        if (! self::isPaidStatus($state)) {
                            $set('pay_date', null);
                        } elseif (blank($get('pay_date'))) {
                            $set('pay_date', now()->toDateString());
                        }
                    }),
                    // ->nullable(),                                                // in Filament nullable() annulla required() [Ticket 229]
                Forms\Components\DatePicker::make('pay_date')->label('In Data')
                    ->extraInputAttributes(['class' => 'text-center'])
                    ->columnSpan(2)
                    // attiva solo con Pagata o Svincolata; salvata anche da disattivata, così lo svuotamento arriva al database [Ticket 318]
                    ->disabled(fn (Get $get): bool => ! self::isPaidStatus($get('bail_status')))
                    ->dehydrated()
                    // obbligatoria se la polizza è pagata [Ticket 229]
                    ->required(fn (Get $get): bool => self::isPaidStatus($get('bail_status'))),
                    // ->nullable(),                                                // in Filament nullable() annulla required() [Ticket 229]

                Forms\Components\DatePicker::make('receipt_date')->label('Data Quietanza')
                    ->extraInputAttributes(['class' => 'text-center'])
                    ->columnSpan(2)
                    ->nullable(),
                Forms\Components\FileUpload::make('attachment_path')->label('Quietanza')
                    ->live()
                    // niente (x): la rimozione chiede sempre conferma e non è disponibile in visualizzazione [Ticket 105]
                    ->deletable(false)
                    ->hintAction(ConfirmedFileRemoval::action('attachment_path', 'quietanza'))
                    // ->disk('public')
                    // ->directory('bail/bill-attachments')
                    // ->directory(function (Get $get) {
                    //     $ownerRecord = $this->getOwnerRecord();
                    //     $client = Client::find($ownerRecord->client_id)->denomination;
                    //     return "bail/bill-attachments/{$client}_{$ownerRecord->bill_number}";
                    // })
                    // // ->visibility('public')
                    // ->getUploadedFileNameForStorageUsing(
                    //     fn ($file, Get $get): string => 'Quietanza_' . $get('receipt_date') . '.' . $file->getClientOriginalExtension()
                    // )
                    // cartella e nome comuni a tutti gli allegati della polizza; la quietanza prende il periodo del
                    // rinnovo, sempre presente, così due rinnovi non si sovrascrivono il file [Ticket 105]
                    ->directory(fn (): string => Bail::attachmentDirectory($this->getOwnerRecord()->client?->denomination, $this->getOwnerRecord()->bill_number))
                    ->getUploadedFileNameForStorageUsing(
                        fn ($file, Get $get): string => Bail::attachmentFileName($this->getOwnerRecord()->client?->denomination, $this->getOwnerRecord()->bill_number, 'Quietanza', [$get('bill_start'), $get('bill_deadline')], $file->getClientOriginalExtension())
                    )
                    ->columnSpan(3)
                    ->extraAttributes(['class' => 'file-upload-with-preview']),

                Forms\Components\Actions::make([
                    \Filament\Forms\Components\Actions\Action::make('view_receipt')
                        // ->label('Visualizza')
                        ->label('Quietanza')
                        ->tooltip('Visualizza quietanza')
                        ->icon('heroicon-o-eye')
                        // ->url(fn($record): ?string => $record && $record->attachment_path ? Storage::url($record->attachment_path) : null)
                        ->url(fn($record): ?string => $record && $record->attachment_path ? Storage::temporaryUrl($record->attachment_path,now()->addMinutes(1)) : null)
                        ->openUrlInNewTab()
                        ->hidden(fn ($record) => !$record || !$record->attachment_path),
                ])
                ->columnSpan(1),

                // svincolo separato dallo stato di pagamento: la spunta mostra data e attestazione di svincolo [Ticket 229]
                Forms\Components\Checkbox::make('is_released')
                    ->label('Svincolata')
                    ->live()
                    ->columnSpanFull()
                    ->afterStateHydrated(fn (Forms\Components\Checkbox $component, ?BailDetail $record) => $component->state(filled($record?->release_date)))
                    // togliendo la spunta prima di salvare uno svincolo nuovo si svuotano i campi appena compilati
                    ->afterStateUpdated(function ($state, Set $set) {
                        if (! $state) {
                            $set('release_date', null);
                            $set('release_path', null);
                        }
                    })
                    // svincolo già salvato: la spunta si toglie solo con 'Annulla svincolo', che chiede conferma
                    ->disabled(fn (Get $get, ?BailDetail $record): bool => filled($record?->release_date) && filled($get('release_date')))
                    ->dehydrated()
                    ->hintAction(
                        \Filament\Forms\Components\Actions\Action::make('cancel_release')
                            ->label('Annulla svincolo')
                            ->icon('heroicon-o-trash')
                            ->color('danger')
                            ->requiresConfirmation()
                            ->modalHeading('Annulla svincolo')
                            ->modalDescription('Data e attestazione di svincolo verranno tolte definitivamente al salvataggio. Vuoi procedere?')
                            ->modalSubmitActionLabel('Annulla svincolo')
                            ->visible(fn (Get $get, ?BailDetail $record, string $operation): bool => $operation === 'edit' && filled($record?->release_date) && filled($get('release_date')))
                            ->action(function (Set $set) {
                                $set('is_released', false);
                                $set('release_date', null);
                                $set('release_path', null);
                            })
                    ),

                Forms\Components\DatePicker::make('release_date')->label('Data Svincolo')
                    ->extraInputAttributes(['class' => 'text-center'])
                    ->columnSpan(2)
                    ->required()
                    // ->visible(fn (Get $get) => $get('bail_status') === BailStatus::RELEASED->value),
                    ->visible(fn (Get $get): bool => (bool) $get('is_released')),                                // [Ticket 229]
                Forms\Components\FileUpload::make('release_path')->label('Attestazione di Svincolo')
                    ->live()
                    // niente (x): la rimozione chiede sempre conferma e non è disponibile in visualizzazione [Ticket 105]
                    ->deletable(false)
                    ->hintAction(ConfirmedFileRemoval::action('release_path', 'attestazione di svincolo'))
                    ->required()
                    // ->disk('public')
                    // ->directory('bail/bill-attachments')
                    // ->directory(function (Get $get) {
                    //     $ownerRecord = $this->getOwnerRecord();
                    //     $client = Client::find($ownerRecord->client_id)->denomination;
                    //     return "bail/bill-attachments/{$client}_{$ownerRecord->bill_number}";
                    // })
                    // // ->visibility('public')
                    // ->getUploadedFileNameForStorageUsing(
                    //     fn ($file, Get $get): string => 'Svincolo_' . $get('release_date') . '.' . $file->getClientOriginalExtension()
                    // )
                    // cartella e nome comuni a tutti gli allegati della polizza [Ticket 105]
                    ->directory(fn (): string => Bail::attachmentDirectory($this->getOwnerRecord()->client?->denomination, $this->getOwnerRecord()->bill_number))
                    ->getUploadedFileNameForStorageUsing(
                        fn ($file, Get $get): string => Bail::attachmentFileName($this->getOwnerRecord()->client?->denomination, $this->getOwnerRecord()->bill_number, 'Svincolo', [$get('release_date')], $file->getClientOriginalExtension())
                    )
                    ->columnSpan(3)
                    ->extraAttributes(['class' => 'file-upload-with-preview'])
                    // ->visible(fn (Get $get) => $get('bail_status') === BailStatus::RELEASED->value),
                    ->visible(fn (Get $get): bool => (bool) $get('is_released')),                                // [Ticket 229]
                Forms\Components\Actions::make([
                    \Filament\Forms\Components\Actions\Action::make('view_release')
                        // ->label('Visualizza')
                        // ->label('Quietanza')
                        // ->tooltip('Visualizza quietanza')
                        // apre l'attestazione di svincolo, non la quietanza [Ticket 105]
                        ->label('Svincolo')
                        ->tooltip('Visualizza attestazione di svincolo')
                        ->icon('heroicon-o-eye')
                        // ->url(fn($record): ?string => $record && $record->attachment_path ? Storage::url($record->attachment_path) : null)
                        // ->url(fn($record): ?string => $record && $record->attachment_path ? Storage::temporaryUrl($record->attachment_path,now()->addMinutes(1)) : null)
                        ->url(fn($record): ?string => $record && $record->release_path ? Storage::temporaryUrl($record->release_path,now()->addMinutes(1)) : null)
                        ->openUrlInNewTab()
                        ->hidden(fn ($record) => !$record || !$record->release_path),
                ])
                ->columnSpan(1),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('bill_start')
                    ->label('Inizio Polizza')
                    ->date()
                    ->formatStateUsing(fn ($state) => $state ? \Carbon\Carbon::parse($state)->format('d/m/Y') : 'N/A'),
                Tables\Columns\TextColumn::make('bill_deadline')
                    ->label('Scadenza Polizza')
                    ->date()
                    ->formatStateUsing(fn ($state) => $state ? \Carbon\Carbon::parse($state)->format('d/m/Y') : 'N/A'),
                Tables\Columns\TextColumn::make('premium')->label('Premio')
                    ->money('EUR', true, 'it_IT'),
                Tables\Columns\TextColumn::make('bail_status')
                    ->label('Stato')
                    ->formatStateUsing(fn ($state) => $state?->getLabel() ?? 'N/A'),
                // lo svincolo non è più uno stato: colonna a parte con la data [Ticket 229]
                Tables\Columns\TextColumn::make('release_date')
                    ->label('Svincolata il')
                    ->date('d/m/Y'),
            ])
            ->defaultSort('bill_start', 'desc')
            ->filters([
                //
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()
                    ->modalHeading('Crea rinnovo polizza')
                    ->mutateFormDataUsing(fn (array $data): array => self::applyReleaseCheckbox($data)),        // [Ticket 229]
            ])
            ->actions([
                Tables\Actions\ViewAction::make()
                    ->modalHeading('Visualizza rinnovo polizza'),
                Tables\Actions\EditAction::make()
                    ->modalHeading('Modifica rinnovo polizza')
                    ->mutateFormDataUsing(fn (array $data): array => self::applyReleaseCheckbox($data)),        // [Ticket 229]
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }
}
