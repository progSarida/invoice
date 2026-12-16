<?php

namespace App\Filament\Company\Resources\PassiveInvoiceResource\Forms\Sections;

use App\Filament\Company\Resources\PassiveInvoiceResource\Forms\Schemas\PassiveItemFields;
use App\Models\PassiveInvoice;
use Filament\Forms;
use Filament\Forms\Components\Section;

/**
 * Voci in fattura inserite durante la creazione della fattura passiva.
 * Le voci vengono salvate in CreatePassiveInvoice::handleRecordCreation, dopo la fattura;
 * a fattura salvata la gestione passa al RelationManager delle voci.
 */
class NewPassiveItemsSection
{
    public static function make(): Forms\Components\Section
    {
        return Section::make('Voci in fattura')
            ->collapsible()
            ->visible(fn (?PassiveInvoice $record) => $record === null)                          // solo in creazione
            ->schema([
                Forms\Components\Repeater::make('new_passive_items')
                    ->hiddenLabel()
                    ->schema(PassiveItemFields::make())
                    ->columns(12)
                    ->defaultItems(0)
                    ->addActionLabel('Aggiungi voce')
                    ->reorderable(false)
                    ->collapsible()
                    ->itemLabel(fn (array $state): ?string => $state['description'] ?? null),
            ]);
    }
}
