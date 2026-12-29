<?php

namespace App\Filament\Company\Resources;

use App\Filament\Support\SearchLabel;
use App\Filament\Company\Resources\BankAccountResource\Pages;
use App\Filament\Company\Resources\BankAccountResource\RelationManagers;
use App\Models\BankAccount;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class BankAccountResource extends Resource
{
    use \App\Filament\Support\GlobalSearchToView;                                  // ricerca globale in visualizzazione [Ticket 333]

    protected static ?string $model = BankAccount::class;

    public static ?string $pluralModelLabel = 'Conti correnti';

    public static ?string $modelLabel = 'Conto corrente';

    protected static ?string $navigationIcon = 'phosphor-bank';

    protected static ?string $navigationGroup = 'Tabelle';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return ["Iban"=>$record->iban, "bic"=>$record->bic];
    }

    // sostituito da GlobalSearchToView: la ricerca globale porta in visualizzazione [Ticket 333]
    // public static function getGlobalSearchResultUrl(Model $record): string
    // {
    //     return BankAccountResource::getUrl('edit', ['record' => $record]);
    // }

    public static function form(Form $form): Form
    {
        return $form
            ->columns(12)
            ->schema([
                Forms\Components\TextInput::make('position')
                    ->label('Posizione')
                    ->required()
                    ->maxLength(255)
                    // ->autofocus()
                    ->columnspan(2),
                Forms\Components\TextInput::make('name')
                    ->label('Denominazione')
                    ->required()
                    ->maxLength(255)
                    // ->autofocus()
                    ->columnspan(5),
                Forms\Components\TextInput::make('holder')
                    ->label('Intestatario')
                    ->required()
                    ->maxLength(255)
                    ->default(fn () => filament()->getTenant()?->name)
                    ->columnspan(5),
                Forms\Components\TextInput::make('agency')
                    ->label('Agenzia')
                    ->maxLength(255)
                    ->columnspan(6),
                Forms\Components\TextInput::make('number')
                    ->label('Conto corrente')
                    ->required()
                    ->maxLength(255)
                    ->columnspan(6),
                Forms\Components\TextInput::make('iban')
                    ->label('IBAN')
                    ->required()
                    ->maxLength(27)
                    ->hintIcon('heroicon-o-information-circle', tooltip: 'Codice internazionale per identificare il conto bancario')
                    ->columnSpan(4),
                Forms\Components\TextInput::make('bic')
                    ->label('BIC')
                    ->required()
                    ->maxLength(255)
                    ->columnspan(4),
                Forms\Components\TextInput::make('swift')
                    ->label('SWIFT')
                    ->required()
                    ->maxLength(255)
                    ->columnspan(4),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('position', 'asc')
            ->columns([
                Tables\Columns\TextColumn::make('position')
                    ->label(SearchLabel::make('Posizione'))
                    ->searchable(),
                Tables\Columns\TextColumn::make('name')
                    ->label(SearchLabel::make('Denominazione'))
                    ->searchable(),
                Tables\Columns\TextColumn::make('holder')
                    ->label(SearchLabel::make('Intestatario'))
                    ->searchable(),
                Tables\Columns\TextColumn::make('iban')
                    ->label(SearchLabel::make('IBAN'))
                    ->searchable(),
                Tables\Columns\TextColumn::make('number')
                    ->label(SearchLabel::make('N. conto'))
                    ->searchable(),
                // Tables\Columns\TextColumn::make('bic')
                //     ->label('BIC')
                //     ->searchable(),
                // Tables\Columns\TextColumn::make('swift')
                //     ->label('SWIFT')
                //     ->searchable(),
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
                Tables\Actions\ViewAction::make(),
                // Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    // Tables\Actions\DeleteBulkAction::make(),
                    Tables\Actions\DeleteBulkAction::make()
                        ->before(fn (\Illuminate\Support\Collection $records, Tables\Actions\DeleteBulkAction $action) => \App\Services\RecordLocks::cancelBulkIfLocked($records, $action)),   // non elimina conti in modifica da altri [Ticket 333]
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
            'index' => Pages\ListBankAccounts::route('/'),
            'create' => Pages\CreateBankAccount::route('/create'),
            'edit' => Pages\EditBankAccount::route('/{record}/edit'),
            'view' => Pages\ViewBankAccount::route('/{record}'),
        ];
    }
}
