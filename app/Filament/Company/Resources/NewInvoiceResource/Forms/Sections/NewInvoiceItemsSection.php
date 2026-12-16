<?php

namespace App\Filament\Company\Resources\NewInvoiceResource\Forms\Sections;

use App\Filament\Company\Resources\NewInvoiceResource\Forms\Schemas\InvoiceItemFields;
use App\Models\Invoice;
use Filament\Forms;
use Filament\Forms\Components\Section;
use Filament\Forms\Get;

/**
 * Voci documento inserite durante la creazione della fattura.
 * Le voci vengono salvate in CreateNewInvoice::handleRecordCreation, dopo la fattura;
 * a fattura salvata la gestione passa al RelationManager delle voci.
 */
class NewInvoiceItemsSection
{
    public static function make(): Forms\Components\Section
    {
        return Section::make('Voci documento')
            ->collapsible()
            ->visible(fn (?Invoice $record, Get $get) => $record === null && blank($get('parent_id')))    // solo in creazione; le note di credito copiano le voci della fattura stornata
            ->schema([
                Forms\Components\Repeater::make('new_invoice_items')
                    ->hiddenLabel()
                    ->schema(InvoiceItemFields::make())
                    ->columns(12)
                    ->defaultItems(0)
                    ->addActionLabel('Aggiungi voce')
                    ->reorderable(false)
                    ->collapsible()
                    ->itemLabel(fn (array $state): ?string => $state['description'] ?? null),
            ]);
    }
}
