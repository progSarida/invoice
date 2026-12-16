<?php

namespace App\Filament\Company\Resources\PassiveInvoiceResource\RelationManagers;

use App\Enums\TransactionType;
use App\Enums\VatCodeType;
use App\Filament\Company\Resources\PassiveInvoiceResource\Forms\Schemas\PassiveItemFields;
use App\Services\CurrencyService;
use Filament\Forms;
use Filament\Forms\Components\View;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class PassiveItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'passiveItems';

    protected static ?string $pluralModelLabel = 'Voci in fattura';

    protected static ?string $modelLabel = 'Voce in fattura';

    protected static ?string $title = 'Voci in fattura';

    public function form(Form $form): Form
    {
        return $form
            ->columns(12)
            ->schema(PassiveItemFields::make());
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('description')
            ->columns([
                Tables\Columns\TextColumn::make('description')
                    ->label('Descrizione')
                    ->wrap(),
                Tables\Columns\TextColumn::make('start_date')
                    ->label('Inizio periodo')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('end_date')
                    ->label('Fine periodo')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('quantity')
                    ->label('Quantità')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('total_price')
                    ->money('EUR', true, 'it_IT')
                    ->alignRight()
                    ->summarize([
                        Tables\Columns\Summarizers\Sum::make()
                            ->label('')
                            ->money('EUR', true, 'it_IT'),
                            // ->formatStateUsing(fn ($state) => number_format($state, 2, ',', '.') . ' €'),
                    ])
                    ->label('Totale'),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()
                    ->visible(fn() => !$this->getOwnerRecord()->downloaded),
            ])
            ->actions([
                Tables\Actions\ViewAction::make()
                    ->visible(fn() => $this->getOwnerRecord()->downloaded),
                Tables\Actions\EditAction::make()
                    ->visible(fn() => !$this->getOwnerRecord()->downloaded),
                Tables\Actions\DeleteAction::make()
                    ->visible(fn() => !$this->getOwnerRecord()->downloaded),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->visible(fn() => !$this->getOwnerRecord()->downloaded),
                ]),
            ]);
    }
}
