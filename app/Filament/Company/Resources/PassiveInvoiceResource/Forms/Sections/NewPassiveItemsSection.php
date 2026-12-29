<?php

namespace App\Filament\Company\Resources\PassiveInvoiceResource\Forms\Sections;

use App\Filament\Company\Resources\PassiveInvoiceResource\Forms\Schemas\PassiveItemFields;
use App\Models\PassiveInvoice;
use App\Services\CurrencyService;
use Filament\Forms;
use Filament\Forms\Components\Section;
use Filament\Forms\Get;
use Filament\Forms\Set;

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
                    // ->defaultItems(0)
                    ->defaultItems(1)                                                               // una voce già pronta da compilare [Ticket 327]
                    ->required()                                                                    // senza voci la fattura non avrebbe importo [Ticket 327]
                    ->minItems(1)
                    ->validationMessages([
                        'required' => 'Inserire almeno una voce.',
                        'min' => 'Inserire almeno una voce.',
                    ])
                    ->live()                                                                        // il Dovuto dei Totali segue le voci [Ticket 327]
                    ->afterStateUpdated(fn (Get $get, Set $set) => self::updateTotal($get, $set))
                    ->addActionLabel('Aggiungi voce')
                    ->reorderable(false)
                    ->collapsible()
                    ->itemLabel(fn (array $state): ?string => $state['description'] ?? null),
            ]);
    }

    /**
     * [Ticket 327] Dovuto dei Totali in creazione: somma dei totali delle voci compilate,
     * come farà PassiveInvoice::updateTotal sulle voci salvate
     */
    private static function updateTotal(Get $get, Set $set): void
    {
        $total = collect($get('new_passive_items') ?? [])
            ->sum(fn (array $item): float => (float) CurrencyService::parseNumber($item['total_price'] ?? null));

        $set('total', number_format($total, 2, ',', '.'));
    }
}
