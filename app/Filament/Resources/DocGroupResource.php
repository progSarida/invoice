<?php

namespace App\Filament\Resources;

use App\Filament\Support\SearchLabel;
use App\Filament\Resources\DocGroupResource\Pages;
use App\Filament\Resources\DocGroupResource\RelationManagers;
use App\Models\DocGroup;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class DocGroupResource extends Resource
{
    protected static ?string $model = DocGroup::class;
    public static ?string $pluralModelLabel = 'Gruppi documenti';
    public static ?string $modelLabel = 'Gruppi documenti';
    protected static ?string $navigationIcon = 'heroicon-o-folder';
    protected static ?string $navigationGroup = 'Tabelle';
    protected static ?int $navigationSort = 5;

    public static function form(Form $form): Form
    {
        return $form
            ->columns(6)
            ->schema([
                Forms\Components\TextInput::make('name')->label('Nome')
                    ->required()
                    ->maxLength(255)
                    ->columnspan(2),
                Forms\Components\TextInput::make('description')->label('Descrizione')
                    ->maxLength(255)
                    ->columnspan(3),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->label('#'),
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
            ->recordUrl(function ($record) {
                return null;
            })
            ->actions([
                Tables\Actions\Action::make('info')
                    ->label('Bloccato')
                    ->icon('heroicon-o-information-circle')
                    ->color('gray')
                    ->tooltip('Impossibile modificare o eliminare. Rivolgersi alla programmazione.')
                    ->action(fn () => null)
                // Tables\Actions\EditAction::make(),
                // Tables\Actions\DeleteAction::make(),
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
            'index' => Pages\ListDocGroups::route('/'),
            'create' => Pages\CreateDocGroup::route('/create'),
            'edit' => Pages\EditDocGroup::route('/{record}/edit'),
        ];
    }
}
