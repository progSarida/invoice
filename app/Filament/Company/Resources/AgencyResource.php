<?php

namespace App\Filament\Company\Resources;

use App\Filament\Support\SearchLabel;
use App\Filament\Company\Resources\AgencyResource\Pages;
use App\Filament\Company\Resources\AgencyResource\RelationManagers;
use App\Models\Agency;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class AgencyResource extends Resource
{
    protected static ?string $model = Agency::class;
    public static ?string $pluralModelLabel = 'Agenzie';
    public static ?string $modelLabel = 'Agenzia';
    protected static ?string $navigationIcon = 'phosphor-house-light';
    protected static ?string $navigationGroup = 'Tabelle';
    protected static ?int $navigationSort = 7;

    public static function form(Form $form): Form
    {
        return $form
            ->columns(6)
            ->schema([
                Forms\Components\Select::make('insurance_id')
                    ->label('Compagnia assicurativa')
                    ->options(function () {
                        return \App\Models\Insurance::query()
                            ->pluck('name', 'id')
                            ->toArray();
                    })
                    ->searchable()
                    ->columnSpan(3),
                Forms\Components\TextInput::make('name')->label('Denominazione')
                    ->required()
                    ->maxLength(255)
                    ->columnspan(3),
                Forms\Components\TextInput::make('description')->label('Descrizione')
                    ->maxLength(255)
                    ->columnspan(6),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')->label(SearchLabel::make('Nome'))
                    ->searchable(),
                Tables\Columns\TextColumn::make('description')->label(SearchLabel::make('Descrizione'))
                    ->searchable(),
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
                        ->before(fn (\Illuminate\Support\Collection $records, Tables\Actions\DeleteBulkAction $action) => \App\Services\RecordLocks::cancelBulkIfLocked($records, $action)),   // non elimina agenzie in modifica da altri [Ticket 333]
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
            'index' => Pages\ListAgencies::route('/'),
            'create' => Pages\CreateAgency::route('/create'),
            'edit' => Pages\EditAgency::route('/{record}/edit'),
            'view' => Pages\ViewAgency::route('/{record}'),
        ];
    }

    public static function modalForm(Form $form): Form
    {
        return $form
            ->columns(6)
            ->schema([
                Forms\Components\Select::make('insurance_id')
                    ->label('Compagnia assicurativa')
                    ->options(function () {
                        return \App\Models\Insurance::query()
                            ->pluck('name', 'id')
                            ->toArray();
                    })
                    ->searchable()
                    ->columnSpan(3),
                Forms\Components\TextInput::make('name')->label('Denominazione')
                    ->required()
                    ->maxLength(255)
                    ->columnspan(3),
                Forms\Components\TextInput::make('description')->label('Descrizione')
                    ->maxLength(255)
                    ->columnspan(6),
            ]);

    }
}
