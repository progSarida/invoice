<?php

namespace App\Filament\Company\Resources;

use App\Filament\Support\SearchLabel;
use App\Enums\ContractType;
use App\Enums\TaxType;
use App\Filament\Company\Resources\ContractResource\Pages;
use App\Filament\Company\Resources\ContractResource\RelationManagers;
use App\Models\Contract;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Contracts\Support\Htmlable;

class ContractResource extends Resource
{
    use \App\Filament\Support\GlobalSearchToView;                                  // ricerca globale in visualizzazione [Ticket 333]

    protected static ?string $model = Contract::class;

    public static ?string $pluralModelLabel = 'Contratti archiviati';

    public static ?string $modelLabel = 'Contratto';

    protected static ?string $navigationIcon = 'tabler-contract';

    protected static ?string $navigationParentItem = 'Repertorio';

    protected static ?string $navigationGroup = 'Archivio';

    // protected static ?string $recordTitleAttribute = 'client.denomination';

    public static function getGlobalSearchResultTitle(Model $record): string | Htmlable
    {
        return $record->client->denomination;
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['number', 'client.denomination','tax_type'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return ["Tipo"=>$record->type->getLabel(),"Numero"=>$record->number ,"Entrata"=>$record->tax_type->getDescription()];
    }

    // sostituito da GlobalSearchToView: la ricerca globale porta in visualizzazione [Ticket 333]
    // public static function getGlobalSearchResultUrl(Model $record): string
    // {
    //     return ContractResource::getUrl('edit', ['record' => $record]);
    // }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('client_id')->label('Cliente')
                    ->relationship(name: 'client', titleAttribute: 'denomination')
                    ->required()
                    ->searchable()
                    ->preload(),
                Forms\Components\Select::make('tax_type')->label('Entrata')
                    ->options(TaxType::class)
                    ->required()
                    ->searchable()
                    ->preload(),
                Forms\Components\Select::make('type')->label('Tipo')
                    ->options(ContractType::class)
                    ->required()
                    ->searchable()
                    ->preload(),
                Forms\Components\TextInput::make('number')->label('Numero')
                    ->maxLength(255),
                Forms\Components\DatePicker::make('validity_date')->label('Data validità')
                    ->extraInputAttributes(['class' => 'text-center']),

                Forms\Components\DatePicker::make('contract_date')->label('Data contratto')
                    ->extraInputAttributes(['class' => 'text-center']),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('client.denomination')->label(SearchLabel::make('Cliente'))
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('tax_type')->label(SearchLabel::make('Entrata'))
                    ->searchable()
                    // ->badge()
                    ->sortable(),
                Tables\Columns\TextColumn::make('type')->label(SearchLabel::make('Tipo'))
                    // ->badge()
                    ->color('black')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('number')->label(SearchLabel::make('Numero'))
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('contract_date')->label('Data contratto')
                    ->date()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->actions([
                // Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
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
            'index' => Pages\ListContracts::route('/'),
            'create' => Pages\CreateContract::route('/create'),
            'edit' => Pages\EditContract::route('/{record}/edit'),
        ];
    }
}
