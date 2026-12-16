<?php

namespace App\Filament\Company\Resources\NewInvoiceResource\Forms\Schemas;

use App\Enums\TransactionType;
use App\Enums\VatCodeType;
use App\Models\InvoiceElement;
use App\Services\CurrencyService;
use Filament\Forms;
use Filament\Forms\Get;
use Filament\Forms\Set;

/**
 * Campi di una voce documento, condivisi tra il RelationManager delle voci (fattura già salvata)
 * e il repeater della pagina di creazione (voci inserite insieme alla fattura).
 */
class InvoiceItemFields
{
    /**
     * @param  bool|\Closure  $elementRequired  obbligatorietà del campo 'Elemento'
     */
    public static function make(bool|\Closure $elementRequired = true): array
    {
        return [
                Forms\Components\Select::make('invoice_element_id')
                    ->label('Elemento')
                    ->required($elementRequired) // per permettere modifica di voci di fatture vecchie o di note di credito legate a fatture vecchie
                    ->live()
                    ->options(InvoiceElement::pluck('name', 'id'))
                    ->searchable()
                    ->afterStateUpdated(function (Get $get, Set $set, $state) {
                        if ($state) {
                            $el = InvoiceElement::find($state);
                            $set('description', $el->description);
                            $set('transection_type', $el->transaction_type);
                            $set('quantity', $el->quantity);
                            $set('measure_unit', $el->measure_unit);
                            $set('unit_price', $el->unit_price);
                            $set('amount', $el->amount);
                            $set('vat_code_type', $el->vat_code_type);

                            // Calcolo importo IVA e totale
                            $rate = $el->vat_code_type?->getRate() / 100 ?? 0;
                            $amount = $el->amount ?? 0;
                            $vatAmount = $amount * $rate;
                            $total = $amount + $vatAmount;

                            $set('vat_amount', number_format($vatAmount, 2, '.', ''));
                            $set('total', number_format($total, 2, '.', ''));
                        }
                    })
                    ->columnSpan(4)
                    ->preload(),
                Forms\Components\TextInput::make('description')->label('Voce visualizzata in fattura')
                    ->required()
                    ->columnSpan(8)
                    ->maxLength(255),

                Forms\Components\Section::make('Opzioni')
                    // ->collapsible()
                    ->columns(12)
                    ->collapsed()
                    ->label('')
                    ->schema([
                        Forms\Components\Select::make('transaction_type')
                            ->label('Tipo di transazione')
                            ->options(
                                collect(TransactionType::cases())->mapWithKeys(fn ($case) => [
                                    $case->value => $case->getLabel(),
                                ])->toArray()
                            )
                            ->columnSpan(4),
                        Forms\Components\DatePicker::make('start_date')
                            ->label('Data inizio periodo')
                            ->extraInputAttributes(['class' => 'text-center'])
                            ->columnSpan(3),
                        Forms\Components\DatePicker::make('end_date')
                            ->label('Data fine periodo')
                            ->extraInputAttributes(['class' => 'text-center'])
                            ->columnSpan(3),
                        Forms\Components\TextInput::make('quantity')->label('Quantità')
                            ->columnSpan(4)
                            ->live(onBlur: true)
                            ->required(fn(Get $get) => $get('measure_unit') || $get('unit_price'))
                            ->numeric()
                            ->extraInputAttributes(['class' => 'text-right'])
                            // ->live(debounce: 500)
                            // ->debounce(3000)
                            ->afterStateUpdated(function (Get $get, Set $set, $state) {
                                // $unit_price = $get('unit_price');
                                // if(str_contains($unit_price, ',')){                                  // Se contiene una virgola
                                //     $unit_price = str_replace(',', '.', str_replace('.', '', $unit_price));                                          // rimuovo i punti e sostituisco la virgola
                                // }
                                // else {
                                //     $unit_price = $unit_price ?? 0;
                                // }
                                $unit_price = CurrencyService::parseNumber($get('unit_price'));
                                if($state && $unit_price){
                                    if (!is_numeric($state) || !is_numeric($unit_price)) return;
                                    // Calcolo importo in base a quantità e prezzo unitario
                                    $quantity = $state ?? 0;
                                    $amount = $quantity * $unit_price;
                                    $set('amount', $amount);
                                    // Calcolo importo IVA e totale quando amount cambia
                                    // $rate = $get('vat_code_type')?->getRate() / 100 ?? 0;
                                    // $rate = \App\Enums\VatCodeType::tryFrom($get('vat_code_type'))?->getRate() / 100 ?? 0;
                                    $vatCode = $get('vat_code_type');
                                    if (!$vatCode instanceof \App\Enums\VatCodeType) {
                                        $vatCode = \App\Enums\VatCodeType::tryFrom($vatCode);
                                    }
                                    $rate = $vatCode?->getRate() / 100 ?? 0;
                                    $vatAmount = $amount * $rate;
                                    $total = $amount + $vatAmount;

                                    $set('vat_amount', number_format($vatAmount, 2, ',', '.'));
                                    $set('total', number_format($total, 2, ',', '.'));
                                }
                                // else {
                                //     $set('amount', number_format(0, 2, ',', '.'));
                                //     $set('vat_amount', number_format(0, 2, ',', '.'));
                                //     $set('total', number_format(0, 2, ',', '.'));
                                // }
                            })
                            ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                            ->dehydrateStateUsing(fn ($state): ?float => is_string($state) ? (float) str_replace(',', '.', str_replace('.', '', $state)) : $state),
                        Forms\Components\TextInput::make('measure_unit')->label('Unità di misura')
                            ->live(onBlur: true)
                            ->hintIcon('heroicon-o-information-circle', tooltip: 'L\'unità di misura deve essere lunga al massimo 10 caratteri (0-9, a-z, A-Z)')
                            ->rules([
                                'nullable',
                                'max:10',
                                'regex:/^[a-zA-Z0-9]{1,10}$/',
                            ])
                            ->required(fn(Get $get) => $get('quantity') || $get('unit_price'))
                            ->extraInputAttributes(['class' => 'text-right'])
                            ->columnSpan(4)
                            ->maxLength(255),
                        Forms\Components\TextInput::make('unit_price')->label('Prezzo unitario')
                            ->live(onBlur: true)
                            ->required(fn(Get $get) => $get('quantity') || $get('measure_unit'))
                            ->columnSpan(4)
                            ->extraInputAttributes(['class' => 'text-right'])
                            // ->live(debounce: 500)
                            // ->debounce(3000)
                            ->afterStateUpdated(function (Get $get, Set $set, $state) {
                                $quantity = $get('quantity');
                                // if(str_contains($state, ',')){                                  // Se contiene una virgola
                                //     $amount = str_replace(',', '.', str_replace('.', '', $state));                                          // rimuovo i punti e sostituisco la virgola
                                // }
                                // else {
                                //     $amount = $state ?? 0;
                                // }
                                $amount = CurrencyService::parseNumber($state);
                                if($amount && $quantity){
                                    if (!is_numeric($amount) || !is_numeric($quantity)) return;
                                    // Calcolo importo in base a quantità e prezzo unitario
                                    $unit_price = $amount ?? 0;
                                    $amount = $quantity * $unit_price;
                                    $set('amount', $amount);
                                    // Calcolo importo IVA e totale quando amount cambia
                                    // $rate = $get('vat_code_type')?->getRate() / 100 ?? 0;
                                    // $rate = \App\Enums\VatCodeType::tryFrom($get('vat_code_type'))?->getRate() / 100 ?? 0;
                                    $vatCode = $get('vat_code_type');
                                    if (!$vatCode instanceof \App\Enums\VatCodeType) {
                                        $vatCode = \App\Enums\VatCodeType::tryFrom($vatCode);
                                    }
                                    $rate = $vatCode?->getRate() / 100 ?? 0;
                                    $vatAmount = $amount * $rate;
                                    $total = $amount + $vatAmount;

                                    $set('vat_amount', number_format($vatAmount, 2, ',', '.'));
                                    $set('total', number_format($total, 2, ',', '.'));
                                }
                                // else {
                                //      $set('amount', number_format(0, 2, ',', '.'));
                                //     $set('vat_amount', number_format(0, 2, ',', '.'));
                                //     $set('total', number_format(0, 2, ',', '.'));
                                // }
                            })
                            // ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                            // ->dehydrateStateUsing(fn ($state): ?float => is_string($state) ? (float) str_replace(',', '.', str_replace('.', '', $state)) : $state)
                            ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                            ->dehydrateStateUsing(fn ($state): ?float => CurrencyService::parseNumber($state)),
                    ]),

                Forms\Components\TextInput::make('amount')->label('Importo')
                    ->required()
                    ->live(onBlur: true)
                    ->columnSpan(4)
                    ->prefix('€')
                    ->maxLength(255)
                    ->extraInputAttributes(['class' => 'text-right'])
                    // ->live(debounce: 500)
                    // ->debounce(3000)
                    ->afterStateUpdated(function (Get $get, Set $set, $state) {
                        // if (!is_numeric($state)) return;
                        // Calcolo importo IVA e totale quando amount cambia
                        // $rate = $get('vat_code_type')?->getRate() / 100 ?? 0;
                        // $rate = \App\Enums\VatCodeType::tryFrom($get('vat_code_type'))?->getRate() / 100 ?? 0;

                        $vatCode = $get('vat_code_type');
                        if (!$vatCode instanceof \App\Enums\VatCodeType) {
                            $vatCode = \App\Enums\VatCodeType::tryFrom($vatCode);
                        }
                        $rate = $vatCode?->getRate() / 100 ?? 0;
                        // if(str_contains($state, ',')){                                  // Se contiene una virgola
                        //     $amount = str_replace(',', '.', str_replace('.', '', $state));                                          // rimuovo i punti e sostituisco la virgola
                        // }
                        // else {
                        //     $amount = $state ?? 0;
                        // }
                        $amount = CurrencyService::parseNumber($state);
                        $vatAmount = $amount * $rate;
                        $total = $amount + $vatAmount;

                        $set('amount', number_format($amount, 2, ',', '.'));
                        $set('vat_amount', number_format($vatAmount, 2, ',', '.'));
                        $set('total', number_format($total, 2, ',', '.'));
                    })
                    // ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                    // ->dehydrateStateUsing(fn ($state): ?float => is_string($state) ? (float) str_replace(',', '.', str_replace('.', '', $state)) : $state),
                    ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                    ->dehydrateStateUsing(fn ($state): ?float => CurrencyService::parseNumber($state)),
                Forms\Components\Select::make('vat_code_type')
                    ->label('Aliquota IVA')
                    ->required()
                    ->columnSpan(8)
                    ->extraInputAttributes(['class' => 'text-right'])
                    // ->options(VatCodeType::class)
                    ->options(
                        collect(VatCodeType::cases())
                            ->reject(fn ($case) => $case === VatCodeType::VC06A)
                            ->mapWithKeys(fn ($case) => [$case->value => $case->getLabel()])
                            ->toArray()
                    )
                    ->searchable()->live()
                    ->afterStateUpdated(function (Get $get, Set $set, $state) {
                        // $rate = $state ? VatCodeType::tryFrom($state)?->getRate() / 100 : 0;
                        $vatCode = $state;
                        if (!$vatCode instanceof \App\Enums\VatCodeType) {
                            $vatCode = \App\Enums\VatCodeType::tryFrom($vatCode);
                        }
                        $rate = $vatCode?->getRate() / 100 ?? 0;
                        // $rate = $state instanceof VatCodeType ?( $state->getRate() / 100) : (VatCodeType::tryFrom($state)?->getRate() / 100);
                        // $amount = $get('amount') ?? 0;
                        $amount = CurrencyService::parseNumber($get('amount'));
                        $vatAmount = $amount * $rate;
                        $total = $amount + $vatAmount;

                        $set('vat_amount', number_format($vatAmount, 2, ',', '.'));
                        $set('total', number_format($total, 2, ',', '.'));
                    })
                    ->preload(),
                Forms\Components\TextInput::make('vat_amount')
                    ->label('Importo IVA')
                    ->readOnly()
                    // ->numeric()
                    ->prefix('€')
                    ->columnSpan(4)
                    ->extraInputAttributes(['class' => 'text-right'])
                    ->formatStateUsing(function (Get $get, Set $set) {
                        $rate = VatCodeType::tryFrom($get('vat_code_type'))?->getRate() / 100 ?? 0;
                        $amount = CurrencyService::parseNumber($get('amount')) * $rate;
                        return number_format($amount, 2, ',', '.');
                    })
                    ->default(0.00),
                Forms\Components\TextInput::make('total')
                    ->label('Totale')
                    ->readOnly()
                    // ->numeric()
                    ->prefix('€')
                    ->columnSpan(8)
                    ->default(0.00)
                    ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                    ->dehydrateStateUsing(fn ($state): ?float => is_string($state) ? (float) str_replace(',', '.', str_replace('.', '', $state)) : $state),
                // Forms\Components\Toggle::make('is_with_vat')->label('Iva')
                //     ->required(),
        ];
    }
}
