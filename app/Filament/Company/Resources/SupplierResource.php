<?php

namespace App\Filament\Company\Resources;

use App\Filament\Support\SearchLabel;
use App\Filament\Company\Resources\SupplierResource\Pages;
use App\Filament\Company\Resources\SupplierResource\RelationManagers;
use App\Models\Province;
use App\Models\State;
use App\Models\Supplier;
use App\Services\CurrencyService;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Auth;

class SupplierResource extends Resource
{
    protected static ?string $model = Supplier::class;

    public static ?string $pluralModelLabel = 'Fornitori';

    public static ?string $modelLabel = 'Fornitore';

    protected static ?string $navigationIcon = 'ri-user-2-line';

    protected static ?string $navigationGroup = 'Fatturazione passiva';

    protected static ?int $navigationSort = 5;

    public static function form(Form $form): Form
    {
        return $form
            ->columns(6)
            // ->disabled(function ($record): bool { return $record !== null && !Auth::user()->isManager(); })
            ->schema([
                TextInput::make('denomination')
                    ->label('Denominazione')
                    ->columnSpan(3),
                TextInput::make('tax_code')
                    ->label('Codice fiscale')
                    ->rule(self::uniqueFiscalCodeRule('tax_code'))
                    ->columnSpan(1),
                TextInput::make('vat_code')
                    ->label('Partita IVA')
                    ->rule(self::uniqueFiscalCodeRule('vat_code'))
                    ->columnSpan(1),
                TextInput::make('address')
                    ->label('Indirizzo')
                    ->columnSpan(3),
                TextInput::make('civic_number')
                    ->label('Civico')
                    ->columnSpan(1),
                TextInput::make('city')
                    ->label('Città')
                    ->columnSpan(1),
                TextInput::make('zip_code')
                    ->label('CAP')
                    ->columnSpan(1),
                Placeholder::make('')
                    ->columnSpan(2),
                Select::make('province')
                    ->label('Provincia')
                    ->options(function () {
                        return Province::pluck('name', 'code')->toArray();
                    })
                    ->searchable()
                    ->reactive()
                    ->columnSpan(2),
                Select::make('country')
                    ->label('Paese')
                    ->options(function () {
                        return State::pluck('name', 'alpha2')->toArray();
                    })
                    ->searchable()
                    ->reactive()
                    ->columnSpan(2),
                Select::make('rea_office')
                    ->label('Ufficio REA')
                    ->visible(fn (Get $get) => !is_null($get('rea_office')))
                    ->options(function () {
                        return Province::pluck('name', 'code')->toArray();
                    })
                    ->searchable()
                    ->reactive()
                    ->columnSpan(1),
                Placeholder::make('')
                    ->columnSpan(1)
                    ->visible(fn (Get $get) => is_null($get('rea_office'))),
                TextInput::make('rea_number')
                    ->label('Numero REA')
                    ->visible(fn (Get $get) => !is_null($get('rea_number')))
                    ->columnSpan(1),
                Placeholder::make('')
                    ->columnSpan(1)
                    ->visible(fn (Get $get) => is_null($get('rea_number'))),
                TextInput::make('capital')
                    ->label('Capitale sociale')
                    ->visible(fn (Get $get) => !is_null($get('capital')))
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
                    // ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                    // ->dehydrateStateUsing(fn ($state): ?float => is_string($state) ? (float) str_replace(',', '.', str_replace('.', '', $state)) : $state)
                    ->afterStateUpdated(function ($state, $component) {
                        $float = CurrencyService::parseNumber($state);
                        $formatted = number_format($float, 2, ',', '.');
                        $component->state($formatted);
                    })
                    ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                    ->dehydrateStateUsing(fn ($state): ?float => CurrencyService::parseNumber($state))
                    ->suffix('€')
                    ->columnSpan(1),
                Placeholder::make('')
                    ->columnSpan(1)
                    ->visible(fn (Get $get) => is_null($get('capital'))),
                TextInput::make('sole_share')
                    ->label('Socio unico')
                    ->visible(fn (Get $get) => !is_null($get('sole_share')) && $get('sole_share') !== '')
                    ->formatStateUsing(function ($state) {
                        return match ($state) {
                            'SU' => 'Socio unico',
                            'SM' => 'Più soci',
                            '' => '',
                            null => '',
                            default => 'N/D',
                        };
                    })
                    ->columnSpan(1),
                Placeholder::make('')
                    ->columnSpan(1)
                    ->visible(fn (Get $get) => is_null($get('sole_share')) || $get('sole_share') === ''),
                TextInput::make('liquidation_status')
                    ->label('Stato liquidazione')
                    ->visible(fn (Get $get) => !is_null($get('liquidation_status')) && $get('liquidation_status') !== '')
                    ->formatStateUsing(function ($state) {
                        return match ($state) {
                            'LN' => 'Non in liquidazione',
                            'LS' => 'In liquidazione',
                            null => '',
                            default => '',
                        };
                    })
                    ->columnSpan(1),
                Placeholder::make('')
                    ->columnSpan(1)
                    ->visible(fn (Get $get) => is_null($get('liquidation_status')) || $get('liquidation_status') === ''),
                Placeholder::make('')
                    ->columnSpan(1),
                TextInput::make('phone')
                    ->label('Telefono')
                    ->columnSpan(1),
                TextInput::make('fax')
                    ->label('Fax')
                    ->columnSpan(1),
                TextInput::make('email')
                    ->label('Email')
                    ->columnSpan(3),
                Placeholder::make('')
                    ->columnSpan(1),
                ...self::paymentFields(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('denomination')->label(SearchLabel::make('Denominazione'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('full_address')
                    ->label('Indirizzo Completo')
                    ->toggleable() // Rimosso isToggledHiddenByDefault per renderla visibile
                    ->getStateUsing(function ($record) {
                        $parts = array_filter([
                            $record->address,
                            $record->civic_number,
                            $record->city,
                        ]);
                        return !empty($parts) ? implode(' ', $parts) : 'N/D';
                    }),
                TextColumn::make('zip_code')
                    ->label(SearchLabel::make('Cap'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('tax_code')->label(SearchLabel::make('Codice fiscale'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('vat_code')->label(SearchLabel::make('Partita Iva'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('phone')->label(SearchLabel::make('Telefono'))
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('email')->label(SearchLabel::make('Email'))
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')->label('Data creazione')
                    ->date('d/m/Y H:m:s')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('card_expiration_date')
                    ->label('Data scadenza carta'),
                Tables\Columns\TextColumn::make('updated_at')->label('Data aggiornamento')
                    ->date('d/m/Y H:m:s')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([// Filtro per postalizzazione/notifica
                Tables\Filters\TernaryFilter::make('notify_expense')
                    ->label('Servizi di postalizzazione/notifica')
                    ->placeholder('Tutti')
                    ->trueLabel('Solo abilitati')
                    ->falseLabel('Solo disabilitati'),

                // Filtro per pagamento automatico
                Tables\Filters\TernaryFilter::make('auto_payment')
                    ->label('Pagamento automatico con carta')
                    ->placeholder('Tutti')
                    ->trueLabel('Solo abilitati')
                    ->falseLabel('Solo disabilitati'),

                // Filtro data creazione
                Filter::make('create_date_range')
                    ->form([
                        DatePicker::make('create_from_date')
                            ->label('Data creazione da'),
                        DatePicker::make('create_to_date')
                            ->label('Data creazione a'),
                    ])
                    ->query(function (Builder $query, array $data) {
                        if (! empty($data['create_from_date'])) {
                            $query->whereDate('created_at', '>=', $data['create_from_date']);
                        }
                        if (! empty($data['create_to_date'])) {
                            $query->whereDate('created_at', '<=', $data['create_to_date']);
                        }
                    })
                    ->indicateUsing(function (array $data): ?string {
                        if (! empty($data['create_from_date']) && ! empty($data['create_to_date'])) {
                            return "Data creazione dal {$data['create_from_date']} al {$data['create_to_date']}";
                        }
                        if (! empty($data['create_from_date'])) {
                            return "Data creazione dal {$data['create_from_date']}";
                        }
                        if (! empty($data['create_to_date'])) {
                            return "Data creazione al {$data['create_to_date']}";
                        }
                        return null;
                    }),
            ])
            ->deferFilters()                                    // i filtri si applicano solo cliccando il pulsante
            ->filtersApplyAction(
                fn (Tables\Actions\Action $action) => $action
                    ->label('Applica filtri')
                    ->icon('heroicon-m-magnifying-glass')
                    // allineo il pulsante a destra del pannello dei filtri
                    ->extraAttributes(['style' => 'display: flex; width: fit-content; margin-inline-start: auto;']),
            )
            ->actions([
                Tables\Actions\ViewAction::make(),
                // Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        // ->visible(fn (): bool => Auth::user()->isManager()),
                        ->visible(fn (): bool => Auth::user()->isManager())
                        ->before(fn (\Illuminate\Support\Collection $records, Tables\Actions\DeleteBulkAction $action) => \App\Services\RecordLocks::cancelBulkIfLocked($records, $action)),   // non elimina fornitori in modifica da altri [Ticket 333]
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSuppliers::route('/'),
            'create' => Pages\CreateSupplier::route('/create'),
            'edit' => Pages\EditSupplier::route('/{record}/edit'),
            'view' => Pages\ViewSupplier::route('/{record}'),
        ];
    }

    // Regola di validazione: partita IVA / codice fiscale non già presente su un altro fornitore dell'azienda
    public static function uniqueFiscalCodeRule(string $column): Closure
    {
        return fn ($record) => function (string $attribute, $value, Closure $fail) use ($column, $record) {
            $code = trim((string) $value);
            if ($code === '') {
                return;
            }
            // stessa normalizzazione del salvataggio del modello: tolgo il prefisso paese dai codici di 13 caratteri
            if (strlen($code) === 13) {
                $code = substr($code, 2);
            }
            $existing = Supplier::where('company_id', Filament::getTenant()->id)
                ->where(fn ($q) => $q->where($column, $code)->orWhere($column, 'like', '__' . $code))
                ->when($record instanceof Supplier && $record->exists, fn ($q) => $q->where('id', '<>', $record->id))
                ->get()
                ->first(fn ($s) => strlen((string) $s->{$column}) === 13 ? substr($s->{$column}, 2) === $code : $s->{$column} === $code);
            if ($existing) {
                $label = $column === 'vat_code' ? 'Partita IVA' : 'Codice fiscale';
                $fail("{$label} già presente per il fornitore {$existing->denomination}");
            }
        };
    }

    // Campi del pagamento automatico/postalizzazione (usati sia nel form fornitore che nella finestra "Nuovo" della fattura passiva)
    public static function paymentFields(): array
    {
        return [
            Toggle::make('notify_expense')
                ->label('Fornitore di servizi di postalizzazione/notifica')
                ->columnSpan(2),
            Toggle::make('auto_payment')
                ->label('Pagamento automatico con carta di credito')
                ->live()
                ->columnSpan(2),
            TextInput::make('card_expiration_date')
                ->placeholder('MM/AA')
                ->label('Data scadenza carta')
                ->regex('/^(?!00)(?!1[3-9])[01]\d\/\d{2}$/')
                ->validationMessages(['regex' => 'La data scadenza carta deve essere nel formato MM/AA (es. 01/31)'])
                ->columnSpan(1)
                ->visible(fn (Get $get) => $get('auto_payment') === true),
        ];
    }

    public static function modalForm(Form $form): Form
    {
        return $form
            ->columns(6)
            // ->disabled(function ($record): bool { return $record !== null && !Auth::user()->isManager(); })
            ->schema([
                TextInput::make('denomination')
                    ->label('Denominazione')
                    ->columnSpan(3),
                TextInput::make('tax_code')
                    ->label('Codice fiscale')
                    ->rule(self::uniqueFiscalCodeRule('tax_code'))
                    ->columnSpan(1),
                TextInput::make('vat_code')
                    ->label('Partita IVA')
                    ->rule(self::uniqueFiscalCodeRule('vat_code'))
                    ->columnSpan(1),
                TextInput::make('address')
                    ->label('Indirizzo')
                    ->columnSpan(3),
                TextInput::make('civic_number')
                    ->label('Civico')
                    ->columnSpan(1),
                TextInput::make('city')
                    ->label('Città')
                    ->columnSpan(1),
                TextInput::make('zip_code')
                    ->label('CAP')
                    ->columnSpan(1),
                Placeholder::make('')
                    ->columnSpan(2),
                Select::make('province')
                    ->label('Provincia')
                    ->options(function () {
                        return Province::pluck('name', 'code')->toArray();
                    })
                    ->searchable()
                    ->reactive()
                    ->columnSpan(2),
                Select::make('country')
                    ->label('Paese')
                    ->options(function () {
                        return State::pluck('name', 'alpha2')->toArray();
                    })
                    ->searchable()
                    ->reactive()
                    ->columnSpan(2),
                Select::make('rea_office')
                    ->label('Ufficio REA')
                    ->visible(fn (Get $get) => !is_null($get('rea_office')))
                    ->options(function () {
                        return Province::pluck('name', 'code')->toArray();
                    })
                    ->searchable()
                    ->reactive()
                    ->columnSpan(1),
                Placeholder::make('')
                    ->columnSpan(1)
                    ->visible(fn (Get $get) => is_null($get('rea_office'))),
                TextInput::make('rea_number')
                    ->label('Numero REA')
                    ->visible(fn (Get $get) => !is_null($get('rea_number')))
                    ->columnSpan(1),
                Placeholder::make('')
                    ->columnSpan(1)
                    ->visible(fn (Get $get) => is_null($get('rea_number'))),
                TextInput::make('capital')
                    ->label('Capitale sociale')
                    ->visible(fn (Get $get) => !is_null($get('capital')))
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
                    // ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                    // ->dehydrateStateUsing(fn ($state): ?float => is_string($state) ? (float) str_replace(',', '.', str_replace('.', '', $state)) : $state)
                    ->afterStateUpdated(function ($state, $component) {
                        $float = CurrencyService::parseNumber($state);
                        $formatted = number_format($float, 2, ',', '.');
                        $component->state($formatted);
                    })
                    ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                    ->dehydrateStateUsing(fn ($state): ?float => CurrencyService::parseNumber($state))
                    ->suffix('€')
                    ->columnSpan(1),
                Placeholder::make('')
                    ->columnSpan(1)
                    ->visible(fn (Get $get) => is_null($get('capital'))),
                TextInput::make('sole_share')
                    ->label('Socio unico')
                    ->visible(fn (Get $get) => !is_null($get('sole_share')) && $get('sole_share') !== '')
                    ->formatStateUsing(function ($state) {
                        return match ($state) {
                            'SU' => 'Socio unico',
                            'SM' => 'Più soci',
                            '' => '',
                            null => '',
                            default => 'N/D',
                        };
                    })
                    ->columnSpan(1),
                Placeholder::make('')
                    ->columnSpan(1)
                    ->visible(fn (Get $get) => is_null($get('sole_share')) || $get('sole_share') === ''),
                TextInput::make('liquidation_status')
                    ->label('Stato liquidazione')
                    ->visible(fn (Get $get) => !is_null($get('liquidation_status')) && $get('liquidation_status') !== '')
                    ->formatStateUsing(function ($state) {
                        return match ($state) {
                            'LN' => 'Non in liquidazione',
                            'LS' => 'In liquidazione',
                            null => '',
                            default => '',
                        };
                    })
                    ->columnSpan(1),
                Placeholder::make('')
                    ->columnSpan(1)
                    ->visible(fn (Get $get) => is_null($get('liquidation_status')) || $get('liquidation_status') === ''),
                Placeholder::make('')
                    ->columnSpan(1),
                TextInput::make('phone')
                    ->label('Telefono')
                    ->columnSpan(1),
                TextInput::make('fax')
                    ->label('Fax')
                    ->columnSpan(1),
                TextInput::make('email')
                    ->label('Email')
                    ->columnSpan(3),
                Placeholder::make('')
                    ->columnSpan(1),
                ...self::paymentFields(),
            ]);

    }
}
