<?php

namespace App\Filament\Company\Resources;

use App\Filament\Support\SearchLabel;
use Filament\Forms;
use Filament\Tables;
use App\Models\State;
use App\Models\Client;
use App\Models\Province;
use Filament\Forms\Form;
use App\Enums\ClientType;
use Filament\Tables\Table;
use App\Enums\ClientSubType;
use Filament\Resources\Resource;
use Filament\Tables\Filters\Filter;
use Illuminate\Database\Eloquent\Model;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use App\Filament\Company\Resources\ClientResource\Pages;
use App\Filament\Company\Resources\ClientResource\RelationManagers;
use App\Filament\Company\Resources\ClientResource\RelationManagers\PostalExpensesRelationManager;
use Illuminate\Support\Facades\Auth;

class ClientResource extends Resource
{
    use \App\Filament\Support\GlobalSearchToView;                                  // ricerca globale in visualizzazione [Ticket 333]

    protected static ?string $model = Client::class;

    public static ?string $pluralModelLabel = 'Clienti';

    public static ?string $modelLabel = 'Cliente';

    protected static ?string $navigationIcon = 'ri-user-2-line';

    protected static ?string $navigationGroup = 'Fatturazione attiva';

    protected static ?int $navigationSort = 4;

    protected static ?int $navigationGroupSort = 2;

    protected static ?string $recordTitleAttribute = 'denomination';

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return ["Tipo"=>$record->type->getLabel(), "Codice cliente"=>$record->ipa_code];
    }

    // sostituito da GlobalSearchToView: la ricerca globale porta in visualizzazione [Ticket 333]
    // public static function getGlobalSearchResultUrl(Model $record): string
    // {
    //     return ClientResource::getUrl('edit', ['record' => $record]);
    // }

    public static function form(Form $form): Form
    {
        $italyId = State::where('name', 'Italy')->first()->id;

        return $form
            ->columns(12)
            // ->disabled(function ($record): bool { return $record !== null && !Auth::user()->isManager(); })
            ->schema([
                Forms\Components\Select::make('type')->label('Tipo')
                    ->options(ClientType::class)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->reactive()
                    ->afterStateUpdated(function (callable $set, $state) {
                        $set('subtype', null);
                    })
                    // ->autofocus(function ($record): bool { return $record !== null && Auth::user()->isManager(); })
                    ->columnspan(3),
                Forms\Components\Select::make('subtype')->label('Sottotipo')
                    ->options(function (callable $get) {
                        $type = $get('type');
                        return ClientSubType::optionsForType($type);
                    })
                    ->required()
                    ->searchable()
                    ->preload()
                    ->columnspan(3)
                    ->reactive()
                    ->afterStateUpdated(function (callable $set, $state) {
                        if (! $state) {
                            $set('type', null);
                            return;
                        }
                        $enum = ClientSubType::tryFrom($state);
                        if (! $enum) {
                            $set('type', null);
                            return;
                        }
                        $set('type', $enum->getType());
                    }),
                Forms\Components\TextInput::make('denomination')->label('Denominazione')
                    ->label(function (callable $get) {
                        $subtype = $get('subtype');
                        if (in_array($subtype, ['man', 'woman', 'professional'])) {
                            return 'Cognome e Nome';
                        }
                        return 'Denominazione';
                    })
                    ->required()
                    ->maxLength(255)
                    ->columnspan(4),
                Forms\Components\Select::make('state_id')->label('Paese')
                    ->options(State::all()->pluck('name', 'id')->toArray())
                    ->placeholder('')
                    ->required()
                    ->searchable()
                    ->preload()
                    ->reactive()
                    ->default($italyId)
                    ->afterStateUpdated(function (callable $set, $state) {
                        //
                    })
                    ->columnspan(2),
                Forms\Components\TextInput::make('address')->label('Indirizzo')
                    ->required()
                    ->maxLength(255)
                    ->columnspan(fn (callable $get) => $get('type') === ClientType::PUBLIC->value ? 5 : 6),     // senza link IPA occupa anche la sua colonna [Ticket 306]
                Forms\Components\View::make('links.ipa-link')
                    ->visible(fn (callable $get) => $get('type') === ClientType::PUBLIC->value)                  // l'IPA riguarda solo le pubbliche amministrazioni [Ticket 306]
                    ->columnSpan(1),
                Forms\Components\Select::make('city_id')->label('Città')
                    ->relationship(name: 'city', titleAttribute: 'name')
                    ->required()
                    ->searchable()
                    ->preload()
                    ->columnSpan(3)
                    ->reactive()
                    ->visible(fn (callable $get) => $get('state_id') == $italyId)
                    ->afterStateUpdated(function (callable $set, $state) {
                        if ($state) {
                            $city = \App\Models\City::find($state);
                            $set('zip_code', $city?->zip_code);
                            $set('province_id', $city?->province_id);
                        } else {
                            $set('zip_code', null);
                            $set('province_id', null);
                        }
                    }),
                Forms\Components\TextInput::make('zip_code')->label('Cap')
                    ->required()
                    ->maxLength(5)
                    ->visible(fn (callable $get) => $get('state_id') == $italyId)
                    ->columnspan(1),

                Forms\Components\Select::make('province_id')->label('Provincia')
                    ->options(Province::pluck('code', 'id')->toArray())
                    ->searchable()
                    ->preload()
                    ->disabled()
                    ->columnSpan(2)
                    ->reactive()
                    ->visible(fn (callable $get) => $get('state_id') == $italyId)
                    ->afterStateHydrated(function ($component, $state, $record) {
                        if ($record && $record->city_id) {
                            $city = \App\Models\City::find($record->city_id);
                            $component->state($city?->province_id);
                        }
                    }),
                Forms\Components\TextInput::make('place')->label('Luogo')
                    ->required()
                    ->maxLength(255)
                    ->visible(fn (callable $get) => $get('state_id') != $italyId)
                    ->columnspan(6),
                DatePicker::make('birth_date')
                    ->label('Data di nascita')
                    ->extraInputAttributes(['class' => 'text-center'])
                    ->date()
                    ->visible(fn (callable $get) => $get('type') === ClientType::PRIVATE->value && ($get('subtype') === 'man' || $get('subtype') === 'woman'))
                    ->columnSpan(3),
                Forms\Components\TextInput::make('birth_place')->label('Luogo di nascita')
                    ->maxLength(255)
                    ->visible(fn (callable $get) => $get('type') === ClientType::PRIVATE->value && ($get('subtype') === 'man' || $get('subtype') === 'woman'))
                    ->columnspan(3),
                Forms\Components\Placeholder::make('person')
                    ->label('')
                    ->content('')
                    ->visible(fn (callable $get) => $get('type') === ClientType::PRIVATE->value && ($get('subtype') === 'man' || $get('subtype') === 'woman'))
                    ->columnspan(6),
                Forms\Components\TextInput::make('tax_code')->label('Codice Fiscale')
                    ->maxLength(255)
                    ->required(fn (callable $get) => ($get('subtype') === 'man' || $get('subtype') === 'woman'))
                    ->columnspan(2),
                Forms\Components\TextInput::make('vat_code')->label('Partita Iva')
                    ->maxLength(255)
                    ->required(fn (callable $get) => ($get('subtype') !== 'man' && $get('subtype') !== 'woman'))
                    ->visible(fn (callable $get) => ($get('subtype') !== 'man' && $get('subtype') !== 'woman'))
                    ->columnspan(2),
                Forms\Components\Placeholder::make('man_woman')
                    ->label('')
                    ->content('')
                    ->visible(fn (callable $get) => $get('type') === ClientType::PRIVATE->value && ($get('subtype') === 'man' || $get('subtype') === 'woman'))
                    ->columnspan(2),
                Forms\Components\TextInput::make('ipa_code')
                    ->label('Codice cliente (SDI)')
                    ->maxLength(255)
                    ->visible(fn (callable $get) => $get('type') === ClientType::PRIVATE->value)
                    ->required(fn (callable $get) => $get('type') === ClientType::PRIVATE->value)
                    ->columnspan(2),
                Forms\Components\Placeholder::make('birth')
                    ->label('')
                    ->content('')
                    ->visible(fn (callable $get) => $get('type') !== ClientType::PRIVATE->value || ($get('subtype') !== 'man' && $get('subtype') !== 'woman'))
                    ->columnspan(1),
                Forms\Components\Placeholder::make('ipa_code')
                    ->label('')
                    ->content('')
                    ->visible(fn (callable $get) => $get('type') !== ClientType::PRIVATE->value)
                    ->columnspan(2),
                Forms\Components\Toggle::make('is_historical')
                    ->label('Cliente storico')
                    ->live()
                    ->dehydrated(fn ($state) => filled($state))
                    ->columnspan(2),
                Forms\Components\TextInput::make('residue')->label('Residuo al 31/12/2024')
                    ->maxLength(255)
                    ->visible(fn (callable $get) => $get('is_historical'))
                    ->columnspan(3),
                Forms\Components\Placeholder::make('residue')
                    ->label('')
                    ->content('')
                    ->visible(fn (callable $get) => !$get('is_historical'))
                    ->columnspan(3),
                Forms\Components\TextInput::make('phone')->label('Tel.')
                    ->maxLength(255)
                    ->columnspan(2),
                Forms\Components\TextInput::make('email')->label('Email')
                    ->email()
                    ->maxLength(255)
                    ->columnspan(5),
                Forms\Components\TextInput::make('pec')->label('Pec')
                    ->email()
                    ->maxLength(255)
                    ->columnspan(5),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('denomination', 'asc')
            ->columns([
                Tables\Columns\TextColumn::make('subtype')->label(SearchLabel::make('Sottotipo'))
                    // ->badge()
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('denomination')->label(SearchLabel::make('Denominazione'))
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('address')->label(SearchLabel::make('Indirizzo'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('city.name')->label(SearchLabel::make('Città'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('zip_code')->label(SearchLabel::make('Cap'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('tax_code')->label(SearchLabel::make('Codice fiscale'))
                    // ->toggleable(isToggledHiddenByDefault: true)
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('vat_code')->label(SearchLabel::make('Partita Iva'))
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('email')->label(SearchLabel::make('Email'))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('ipa_code')->label(SearchLabel::make('Codice cliente (SDI)'))
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('created_at')->label('Data creazione')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')->label('Data aggiornamento')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
                SelectFilter::make('type')->label('Tipo')->options(ClientType::class)->multiple(),
                SelectFilter::make('subtype')->label('Sottotipo')->options(ClientSubType::class)->multiple()
            // ],layout: FiltersLayout::AboveContentCollapsible)->filtersFormColumns(4)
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
                        ->visible(fn (): bool => Auth::user()->isManager())
                        ->before(fn (\Illuminate\Support\Collection $records, Tables\Actions\DeleteBulkAction $action) => \App\Services\RecordLocks::cancelBulkIfLocked($records, $action)),   // non elimina clienti in modifica da altri [Ticket 333]
                ]),
            ]);
            // ->checkIfRecordIsSelectableUsing(fn (Model $record): bool => ! \App\Services\RecordLocks::lockedByOther($record));    // clienti in modifica da altri non selezionabili [Ticket 333]
            //   tolto: Filament lo valuta su tutti i record filtrati a ogni caricamento (lento); controllo spostato nel before dell'eliminazione
    }

    public static function getRelations(): array
    {
        return [
            PostalExpensesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClients::route('/'),
            'create' => Pages\CreateClient::route('/create'),
            'edit' => Pages\EditClient::route('/{record}/edit'),
            'view' => Pages\ViewClient::route('/{record}'),
        ];
    }

    public static function modalForm(Form $form): Form
    {
        $italyId = State::where('name', 'Italy')->first()->id;

        return $form
            ->columns(12)
            // ->disabled(function ($record): bool { return $record !== null && !Auth::user()->isManager(); })
            ->schema([
                Forms\Components\Select::make('type')->label('Tipo')
                    ->options(ClientType::class)
                    ->required()
                    ->searchable()
                    ->preload()
                    ->reactive()
                    ->afterStateUpdated(function (callable $set, $state) {
                        $set('subtype', null);
                    })
                    // ->autofocus(function ($record): bool { return $record !== null && Auth::user()->isManager(); })
                    ->columnspan(3),
                Forms\Components\Select::make('subtype')->label('Sottotipo')
                    ->options(function (callable $get) {
                        $type = $get('type');
                        return ClientSubType::optionsForType($type);
                    })
                    ->required()
                    ->searchable()
                    ->preload()
                    ->columnspan(3)
                    ->reactive()
                    ->afterStateUpdated(function (callable $set, $state) {
                        if (! $state) {
                            $set('type', null);
                            return;
                        }
                        $enum = ClientSubType::tryFrom($state);
                        if (! $enum) {
                            $set('type', null);
                            return;
                        }
                        $set('type', $enum->getType());
                    }),
                Forms\Components\TextInput::make('denomination')->label('Denominazione')
                    ->label(function (callable $get) {
                        $subtype = $get('subtype');
                        if (in_array($subtype, ['man', 'woman', 'professional'])) {
                            return 'Cognome e Nome';
                        }
                        return 'Denominazione';
                    })
                    ->required()
                    ->maxLength(255)
                    ->columnspan(4),
                Forms\Components\Select::make('state_id')->label('Paese')
                    ->options(State::all()->pluck('name', 'id')->toArray())
                    ->placeholder('')
                    ->required()
                    ->searchable()
                    ->preload()
                    ->reactive()
                    ->default($italyId)
                    ->afterStateUpdated(function (callable $set, $state) {
                        //
                    })
                    ->columnspan(2),
                Forms\Components\TextInput::make('address')->label('Indirizzo')
                    ->required()
                    ->maxLength(255)
                    ->columnspan(fn (callable $get) => $get('type') === ClientType::PUBLIC->value ? 5 : 6),     // senza link IPA occupa anche la sua colonna [Ticket 306]
                Forms\Components\View::make('links.ipa-link')
                    ->visible(fn (callable $get) => $get('type') === ClientType::PUBLIC->value)                  // l'IPA riguarda solo le pubbliche amministrazioni [Ticket 306]
                    ->columnSpan(1),
                Forms\Components\Select::make('city_id')->label('Città')
                    ->relationship(name: 'city', titleAttribute: 'name')
                    ->required()
                    ->searchable()
                    ->preload()
                    ->columnSpan(3)
                    ->reactive()
                    ->visible(fn (callable $get) => $get('state_id') == $italyId)
                    ->afterStateUpdated(function (callable $set, $state) {
                        if ($state) {
                            $city = \App\Models\City::find($state);
                            $set('zip_code', $city?->zip_code);
                            $set('province_id', $city?->province_id);
                        } else {
                            $set('zip_code', null);
                            $set('province_id', null);
                        }
                    }),
                Forms\Components\TextInput::make('zip_code')->label('Cap')
                    ->required()
                    ->maxLength(5)
                    ->disabled()
                    ->visible(fn (callable $get) => $get('state_id') == $italyId)
                    ->columnspan(1),

                Forms\Components\Select::make('province_id')->label('Provincia')
                    ->options(Province::pluck('code', 'id')->toArray())
                    ->searchable()
                    ->preload()
                    ->disabled()
                    ->columnSpan(2)
                    ->reactive()
                    ->visible(fn (callable $get) => $get('state_id') == $italyId)
                    ->afterStateHydrated(function ($component, $state, $record) {
                        if ($record && $record->city_id) {
                            $city = \App\Models\City::find($record->city_id);
                            $component->state($city?->province_id);
                        }
                    }),
                Forms\Components\TextInput::make('place')->label('Luogo')
                    ->required()
                    ->maxLength(255)
                    ->visible(fn (callable $get) => $get('state_id') != $italyId)
                    ->columnspan(6),
                DatePicker::make('birth_date')
                    ->label('Data di nascita')
                    ->extraInputAttributes(['class' => 'text-center'])
                    ->date()
                    ->visible(fn (callable $get) => $get('type') === ClientType::PRIVATE->value && ($get('subtype') === 'man' || $get('subtype') === 'woman'))
                    ->columnSpan(3),
                Forms\Components\TextInput::make('birth_place')->label('Luogo di nascita')
                    ->maxLength(255)
                    ->visible(fn (callable $get) => $get('type') === ClientType::PRIVATE->value && ($get('subtype') === 'man' || $get('subtype') === 'woman'))
                    ->columnspan(3),
                Forms\Components\Placeholder::make('person')
                    ->label('')
                    ->content('')
                    ->visible(fn (callable $get) => $get('type') === ClientType::PRIVATE->value && ($get('subtype') === 'man' || $get('subtype') === 'woman'))
                    ->columnspan(6),
                Forms\Components\TextInput::make('tax_code')->label('Codice Fiscale')
                    ->maxLength(255)
                    ->required(fn (callable $get) => ($get('subtype') === 'man' || $get('subtype') === 'woman'))
                    ->columnspan(2),
                Forms\Components\TextInput::make('vat_code')->label('Partita Iva')
                    ->maxLength(255)
                    ->required(fn (callable $get) => ($get('subtype') !== 'man' && $get('subtype') !== 'woman'))
                    ->columnspan(2),
                Forms\Components\TextInput::make('ipa_code')
                    ->label('Codice cliente (SDI)')
                    ->maxLength(255)
                    ->visible(fn (callable $get) => $get('type') === ClientType::PRIVATE->value)
                    ->required(fn (callable $get) => $get('type') === ClientType::PRIVATE->value)
                    ->columnspan(2),
                Forms\Components\Placeholder::make('birth')
                    ->label('')
                    ->content('')
                    ->visible(fn (callable $get) => $get('type') !== ClientType::PRIVATE->value || ($get('subtype') !== 'man' && $get('subtype') !== 'woman'))
                    ->columnspan(1),
                Forms\Components\Placeholder::make('ipa_code')
                    ->label('')
                    ->content('')
                    ->visible(fn (callable $get) => $get('type') !== ClientType::PRIVATE->value)
                    ->columnspan(2),
                Forms\Components\Toggle::make('is_historical')
                    ->label('Cliente storico')
                    ->live()
                    ->dehydrated(fn ($state) => filled($state))
                    ->columnspan(2),
                Forms\Components\TextInput::make('residue')->label('Residuo al 31/12/2024')
                    ->maxLength(255)
                    ->visible(fn (callable $get) => $get('is_historical'))
                    ->columnspan(3),
                Forms\Components\Placeholder::make('residue')
                    ->label('')
                    ->content('')
                    ->visible(fn (callable $get) => !$get('is_historical'))
                    ->columnspan(3),
                Forms\Components\TextInput::make('phone')->label('Tel.')
                    ->maxLength(255)
                    ->columnspan(2),
                Forms\Components\TextInput::make('email')->label('Email')
                    ->email()
                    ->maxLength(255)
                    ->columnspan(5),
                Forms\Components\TextInput::make('pec')->label('Pec')
                    ->email()
                    ->maxLength(255)
                    ->columnspan(5),
            ]);

    }
}
