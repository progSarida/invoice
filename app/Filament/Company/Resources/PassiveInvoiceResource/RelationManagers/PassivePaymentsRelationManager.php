<?php

namespace App\Filament\Company\Resources\PassiveInvoiceResource\RelationManagers;

use App\Enums\PaymentType;
use App\Enums\PiValidationStatus;
use App\Filament\Company\Resources\PassivePaymentResource;
use App\Models\PassivePayment;
use App\Models\PiValidation;
use App\Services\CurrencyService;
use App\Services\RecordLocks;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Tables;
use Filament\Forms\Form;
use Filament\Forms\Set;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Filament\Resources\RelationManagers\RelationManager;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\On;

class PassivePaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'passivePayments';

    /**
     * Ridisegna la scheda quando cambia la validazione della fattura dalla pagina:
     * così il pulsante "Nuovo" compare o sparisce subito, senza ricaricare [Ticket 284]
     */
    #[On('refreshPassivePayments')]
    public function refreshPassivePayments(): void
    {
        $this->ownerRecord->refresh();                                          // rilegge la fattura con la nuova validazione
        $this->ownerRecord->unsetRelation('piValidation');
    }

    protected static ?string $pluralModelLabel = 'Pagamenti';

    protected static ?string $modelLabel = 'Pagamento';

    protected static ?string $title = 'Pagamenti';

    public function form(Form $form): Form
    {
        return $form
            ->columns(12)
            ->schema([
                Forms\Components\TextInput::make('amount')
                    ->label('Importo')
                    ->required()
                    ->live(onBlur: true)
                    ->debounce(2000)
                    ->extraInputAttributes(['class' => 'text-right'])
                    // ->afterStateUpdated(function ($state, $component) {
                    //     if(str_contains($state, ',')){                                  // Se contiene una virgola
                    //         $amount = str_replace(',', '.', str_replace('.', '', $state));                                          // rimuovo i punti e sostituisco la virgola
                    //     }
                    //     else {
                    //         $amount = $state ?? 0;
                    //     }
                    //     $clean = preg_replace('/[^\d,\.-]/', '', $amount);
                    //     $number = str_replace(',', '.', $clean);
                    //     $float = floatval($number);
                    //     $formatted = number_format($float, 2, ',', '.');
                    //     $component->state($formatted);
                    // })
                    ->afterStateUpdated(function ($state, $component) {
                        $float = CurrencyService::parseNumber($state);
                        $formatted = number_format($float, 2, ',', '.');
                        $component->state($formatted);
                    })
                    // ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                    // ->dehydrateStateUsing(fn ($state): ?float => is_string($state) ? (float) str_replace(',', '.', str_replace('.', '', $state)) : $state)
                    ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                    ->dehydrateStateUsing(fn ($state): ?float => CurrencyService::parseNumber($state))
                    // ->rules(['numeric', 'min:0'])
                    ->suffix('€')
                    ->default(function ($livewire) {
                        // $livewire->ownerRecord restituisce l'istanza di PassiveInvoice a cui appartiene il RelationManager
                        $passiveInvoice = $livewire->ownerRecord;

                        if ($passiveInvoice) {
                            // Restituisce il residuo, pronto per il TextInput
                            return $passiveInvoice->residual;
                        }

                        return null;
                    })
                    ->columnSpan(4),
                Forms\Components\DatePicker::make('payment_date')
                    ->label('Data pagamento')
                    ->required()
                    ->extraInputAttributes(['class' => 'text-center'])
                    ->disabled(fn ($get) => $get('validated'))
                    ->date()
                    ->columnSpan(4),
                // Forms\Components\Placeholder::make('')
                //     ->content('')
                //     ->columnSpan(1),
                Forms\Components\Toggle::make('validated')
                    ->label('Validato')
                    ->live()
                    ->default(false)
                    ->afterStateUpdated(function (Set $set, bool $state) {
                        if ($state) {
                            $set('validation_date', now()->format('Y-m-d'));
                            $set('validation_user_id', Auth::id());
                        } else {
                            // Per "annullare" la validazione quando il toggle viene disattivato
                            $set('validation_date', null);
                            $set('validation_user_id', null);
                        }
                    })
                    ->visible(fn($record) => $record)
                    ->columnSpan(2),
                //
                Forms\Components\TextInput::make('bank')
                    ->label('Banca da accreditare')
                    ->columnSpan(8),
                Forms\Components\TextInput::make('iban')
                    ->label('IBAN da accreditare')
                    ->columnSpan(3),
                Forms\Components\Select::make('bank_account_id')->label('Conto di debito')
                    ->relationship(
                        name: 'bankAccount',
                        modifyQueryUsing: fn (Builder $query) =>
                        $query->where('company_id',Filament::getTenant()->id)->orderBy('position', 'asc')
                    )
                    ->getOptionLabelFromRecordUsing(
                        fn (Model $record) => "{$record->name} - $record->iban"
                    )
                    ->searchable()
                    ->required()
                    ->columnSpan(5)
                    ->preload(),
                Forms\Components\Select::make('payment_type')
                    ->label('Metodo di pagamento')
                    ->columnSpan(5)
                    ->options(
                        collect(PaymentType::cases())
                            ->sortBy(fn (PaymentType $type) => $type->getLabel(), SORT_NATURAL | SORT_FLAG_CASE)     // ordine alfabetico, ex getOrder() [Ticket 307]
                            ->mapWithKeys(fn (PaymentType $type) => [
                                $type->getCode() => $type->getLabel()
                            ])
                            ->toArray()
                    ),
                Forms\Components\Placeholder::make('')
                    ->columnSpan(1),
                Forms\Components\Textarea::make('note')->label('Note')
                    ->columnSpanFull(),
                // allegato del pagamento: fornitore e fattura sono quelli della scheda [Ticket 295]
                ...PassivePaymentResource::attachmentComponents(
                    fn (Forms\Get $get): array => [$this->getOwnerRecord()->supplier_id, $this->getOwnerRecord()->id, $get('payment_date')]
                ),
                //
                Forms\Components\DatePicker::make('registration_date')
                    ->label('Data registrazione')
                    ->extraInputAttributes(['class' => 'text-center'])
                    ->disabled()
                    ->date()
                    ->columnSpan(2),
                Forms\Components\Select::make('registered_by_user_id')
                    ->label('Registrato da')
                    ->relationship('registrationUser', 'name')
                    ->disabled()
                    ->columnSpan(3),
                Forms\Components\DatePicker::make('validation_date')
                    ->label('Data validazione')
                    ->extraInputAttributes(['class' => 'text-center'])
                    ->disabled()
                    ->dehydrated()
                    ->visible(fn ($get) => $get('validated'))
                    ->columnSpan(2),
                Forms\Components\Select::make('validation_user_id')
                    ->label('Validato da')
                    ->relationship('validationUser', 'name')
                    ->disabled()
                    ->dehydrated()
                    ->visible(fn ($get) => $get('validated'))
                    ->columnSpan(3),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('amount')
            ->columns([
                Tables\Columns\TextColumn::make('id')->label('Id')
                    ->searchable()->sortable()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('invoice_formatted')
                    ->label('Fattura')
                    ->getStateUsing(function ($record) {
                        $invoice = $record->passiveInvoice;
                        if (!$invoice) {
                            return 'Nessuna fattura';
                        }
                        return "{$invoice->number}/{$invoice->invoice_date->format('d-m-Y')}";
                    })
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('amount')->label('Importo')
                    ->alignRight()
                    ->formatStateUsing(fn ($state) => number_format($state, 2, ',', '.') . ' €')
                    ->searchable()->sortable(),
                Tables\Columns\TextColumn::make('payment_date')
                    ->label('Data pagamento')
                    ->getStateUsing(function ($record) {
                        return $record->payment_date
                            ? Carbon::parse($record->payment_date)->format('d/m/Y')
                            : 'Nessuna data';
                    })
                    ->sortable(),
                Tables\Columns\TextColumn::make('registration_date')
                    ->label('Data registrazione')
                    ->getStateUsing(function ($record) {
                        return $record->registration_date
                            ? Carbon::parse($record->registration_date)->format('d/m/Y')
                            : 'Nessuna data';
                    })
                    ->sortable(),
                Tables\Columns\TextColumn::make('registrationUser.name')
                    ->label('Registrato da')
                    ->getStateUsing(fn ($record) => optional($record->registrationUser)->name ?? 'Nessun utente')
                    ->sortable(),
                PassivePaymentResource::attachmentColumn(),                             // [Ticket 295]
                Tables\Columns\ToggleColumn::make('validated')
                    ->label('Validato')
                    ->sortable()
                    // ->disabled(fn ($record) => !Auth::user()?->can('update', $record))
                    ->disabled(fn ($record, $livewire) => !Auth::user()?->can('update', $record)
                        || RecordLocks::actionBlockReason($record, $livewire) !== null)    // anche se il pagamento è in modifica da un altro utente [Ticket 333]
                    ->tooltip(fn ($record, $livewire) => RecordLocks::actionBlockReason($record, $livewire))
                    ->afterStateUpdated(function (PassivePayment $record, bool $state) {
                        if ($state) {
                            $record->validation_date = today();
                            $record->validation_user_id = Auth::id();
                        } else {
                            // Per "annullare" la validazione quando il toggle viene disattivato
                            $record->validation_date = null;
                            $record->validation_user_id = null;
                        }

                        $record->save();
                    }),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()
                    ->visible(function ($record) {
                        $ownerRecord = $this->getOwnerRecord();
                        $piValidation = $ownerRecord?->piValidation;

                        if (!$piValidation) { return false; }

                        return $piValidation->pi_validation_status === PiValidationStatus::OK && Auth::user()?->can('create', PassivePayment::class);
                    })
                    ->beforeFormFilled(function () {
                        // il fornitore ha pagamenti anticipati: invito a collegarne uno invece di inserire un pagamento doppio
                        $invoice = $this->getOwnerRecord();
                        $count = PassivePayment::advance()
                            ->where('company_id', $invoice->company_id)
                            ->where('supplier_id', $invoice->supplier_id)
                            ->count();
                        if ($count > 0) {
                            Notification::make()
                                ->title($count === 1 ? 'Pagamento anticipato presente' : 'Pagamenti anticipati presenti')
                                ->body(($count === 1
                                        ? 'Il fornitore ha 1 pagamento anticipato'
                                        : "Il fornitore ha {$count} pagamenti anticipati")
                                    . ': valuta di collegarlo con "Collega pagamento anticipato" in alto nella pagina invece di inserire un nuovo pagamento.')
                                ->warning()
                                ->persistent()
                                ->send();
                        }
                    })
                    ->after(fn () => $this->dispatch('refreshEditPage'))
                    ->disabledWhenRecordLocked()                    // disabilitato se il blocco della fattura non è più di chi la sta modificando [Ticket 333]
                    ->modalWidth('6xl'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()
                    ->modalHeading('Visualizza pagamento')
                    ->visible(fn ($record) => $record->validated || !Auth::user()?->can('update', PassivePayment::class))
                    ->modalWidth('6xl'),
                Tables\Actions\EditAction::make()
                    ->modalHeading('Modifica pagamento')
                    ->visible(fn ($record) => !$record->validated && Auth::user()?->can('update', PassivePayment::class))
                    ->disabledWhenRecordLocked()                    // disabilitato se il pagamento è in modifica da un altro utente [Ticket 333]
                    ->modalWidth('6xl'),
                // pagamento validato (non più modificabile) ancora senza allegato: si può solo aggiungerlo [Ticket 295]
                Tables\Actions\Action::make('attach')
                    ->label('Allegato')
                    ->icon('heroicon-o-paper-clip')
                    ->visible(fn (PassivePayment $record) => $record->validated && blank($record->attachment_path) && Auth::user()?->can('update', PassivePayment::class))
                    ->disabledWhenRecordLocked()                    // [Ticket 333]
                    ->modalHeading('Allega documento al pagamento')
                    ->modalSubmitActionLabel('Salva')
                    ->form([
                        PassivePaymentResource::attachmentUpload(
                            fn (?Model $record): array => [$record?->supplier_id, $record?->passive_invoice_id, $record?->payment_date]
                        )
                            ->required()
                            ->columnSpanFull(),
                    ])
                    ->action(function (PassivePayment $record, array $data) {
                        $record->update(['attachment_path' => $data['attachment_path']]);
                        Notification::make()->title('Allegato salvato')->success()->send();
                    }),
                // Rimette il pagamento tra gli anticipati del fornitore (corregge un collegamento sbagliato senza eliminarlo)
                Tables\Actions\Action::make('unlink')
                    ->label('Scollega')
                    ->icon('heroicon-o-link-slash')
                    ->color('warning')
                    ->visible(fn ($record) => !$record->validated && Auth::user()?->can('update', PassivePayment::class))
                    ->requiresConfirmation()
                    ->disabledWhenRecordLocked()                    // [Ticket 333]
                    ->modalHeading('Scollega pagamento')
                    ->modalDescription('Il pagamento viene tolto dalla fattura e torna tra i pagamenti anticipati del fornitore, pronto per essere collegato a un\'altra fattura.')
                    ->modalSubmitActionLabel('Scollega')
                    ->action(function (PassivePayment $record) {
                        $invoice = $this->getOwnerRecord();
                        $resetValidation = false;

                        DB::transaction(function () use ($record, $invoice, &$resetValidation) {
                            $record->passive_invoice_id = null;                                 // il modello toglie l'importo dal totale pagato della fattura
                            $record->save();

                            // senza altri pagamenti, la validazione messa in automatico al collegamento torna 'Da validare'
                            $invoice->refresh();
                            if ($invoice->passivePayments()->doesntExist() && $invoice->piValidation?->name === PiValidation::ADVANCE_PAYMENT) {
                                $invoice->update(['pi_validation_id' => null]);
                                $resetValidation = true;
                            }
                        });

                        Notification::make()
                            ->title('Pagamento scollegato')
                            ->body('Il pagamento è tornato tra quelli anticipati del fornitore' . ($resetValidation ? ' e la fattura è tornata "Da validare".' : '.'))
                            ->success()
                            ->send();

                        $this->dispatch('refreshEditPage');                                     // aggiorno totali e validazione nella pagina
                        $this->refreshPassivePayments();                                        // e il pulsante "Nuovo" della scheda
                    }),
                Tables\Actions\DeleteAction::make()
                    ->visible(fn ($record) => !$record->validated && Auth::user()?->can('delete', PassivePayment::class))
                    ->disabledWhenRecordLocked(),                   // [Ticket 333]
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    // Tables\Actions\DeleteBulkAction::make(),
                    // stesse condizioni dell'eliminazione sulla riga: permesso di eliminazione e solo pagamenti non validati
                    Tables\Actions\DeleteBulkAction::make()
                        ->visible(fn () => Auth::user()?->can('delete', PassivePayment::class))
                        ->disabledWhenRecordLocked()                // [Ticket 333]
                        ->before(fn (Collection $records, Tables\Actions\DeleteBulkAction $action) => RecordLocks::cancelBulkIfLocked($records, $action))   // non elimina pagamenti aperti da altri [Ticket 333]
                        ->action(function (Collection $records) {
                            $deletable = $records->reject(fn (PassivePayment $payment) => $payment->validated);
                            $deletable->each->delete();                                         // uno alla volta: il modello aggiorna il totale pagato della fattura

                            $skipped = $records->count() - $deletable->count();
                            if ($skipped > 0) {
                                Notification::make()
                                    ->title($deletable->count() === 1 ? 'Eliminato 1 pagamento' : 'Eliminati ' . $deletable->count() . ' pagamenti')
                                    ->body($skipped === 1
                                        ? '1 pagamento validato non è stato eliminato.'
                                        : "{$skipped} pagamenti validati non sono stati eliminati.")
                                    ->warning()
                                    ->send();
                            } else {
                                Notification::make()->title('Pagamenti eliminati')->success()->send();
                            }

                            $this->dispatch('refreshEditPage');                                 // aggiorno i totali nella pagina
                        }),
                ]),
            ]);
    }
}
