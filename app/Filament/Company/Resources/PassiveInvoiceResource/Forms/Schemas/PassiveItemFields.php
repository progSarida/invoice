<?php

namespace App\Filament\Company\Resources\PassiveInvoiceResource\Forms\Schemas;

use App\Enums\TransactionType;
use App\Services\CurrencyService;
use Filament\Forms;
use Filament\Forms\Components\View;
use Filament\Forms\Get;
use Filament\Forms\Set;

/**
 * Campi di una voce di fattura passiva, condivisi tra il RelationManager delle voci (fattura già salvata)
 * e il repeater della pagina di creazione (voci inserite insieme alla fattura).
 */
class PassiveItemFields
{
    public static function make(): array
    {
        return [
                Forms\Components\TextInput::make('description')->label('Descrizione')
                    ->required()
                    ->maxLength(255)
                    ->columnSpan('full'),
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
                            ->columnSpan(4),
                        Forms\Components\DatePicker::make('end_date')
                            ->label('Data fine periodo')
                            ->extraInputAttributes(['class' => 'text-center'])
                            ->columnSpan(4),
                        Forms\Components\TextInput::make('quantity')->label('Quantità')
                            ->columnSpan(4)
                            ->live(onBlur: true)
                            ->numeric()
                            ->nullable()
                            ->extraInputAttributes(['class' => 'text-right'])
                            // ->afterStateUpdated(function (Get $get, Set $set, $state) {
                            //     $amount = $get('unit_price');
                            //     if(str_contains($state, ',')){                                  // Se contiene una virgola
                            //         $amount = str_replace(',', '.', str_replace('.', '', $amount));                                          // rimuovo i punti e sostituisco la virgola
                            //     }
                            //     else {
                            //         $amount = $state ?? 0;
                            //     }
                            //     if($amount && $state){
                            //         if (!is_numeric($amount) || !is_numeric($state)) return;
                            //         // Calcolo importo in base a quantità e prezzo unitario
                            //         $unit_price = $amount ?? 0;
                            //         $amount = $state * $unit_price;
                            //         $set('total_price', $amount);
                            //     }
                            //     else {
                            //         $set('total_price', 0);
                            //     }
                            // })
                            ->afterStateUpdated(function (Get $get, Set $set, $state) {
                                $unit_price = CurrencyService::parseNumber($get('unit_price'));
                                $quantity = $state;

                                if($unit_price && $quantity){
                                    if (!is_numeric($quantity)) return;
                                    $amount = $quantity * $unit_price;
                                    $set('total_price', $amount);
                                }
                                // else {
                                //     $set('total_price', 0);
                                // }
                            }),
                            // ->live(debounce: 500)
                            // ->debounce(3000),
                            // ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                            // ->dehydrateStateUsing(fn ($state): ?float => CurrencyService::parseNumber($state)),
                        Forms\Components\TextInput::make('measure_unit')->label('Unità di misura')
                            ->live(onBlur: true)
                            ->hintIcon('heroicon-o-information-circle', tooltip: 'L\'unità di misura deve essere lunga al massimo 10 caratteri (0-9, a-z, A-Z)')
                            ->rules([
                                'nullable',
                                'max:10',
                                'regex:/^[a-zA-Z0-9]{1,10}$/',
                            ])
                            ->columnSpan(4)
                            ->maxLength(255),
                        Forms\Components\TextInput::make('unit_price')->label('Prezzo unitario')
                            ->live(onBlur: true)
                            ->columnSpan(4)
                            // ->live(debounce: 500)
                            ->debounce(3000)
                            // ->afterStateUpdated(function (Get $get, Set $set, $state) {
                            //     $quantity = $get('quantity');
                            //     if(str_contains($state, ',')){                                  // Se contiene una virgola
                            //         $amount = str_replace(',', '.', str_replace('.', '', $state));                                          // rimuovo i punti e sostituisco la virgola
                            //     }
                            //     else {
                            //         $amount = $state ?? 0;
                            //     }
                            //     if($amount && $quantity){
                            //         if (!is_numeric($amount) || !is_numeric($quantity)) return;
                            //         // Calcolo importo in base a quantità e prezzo unitario
                            //         $unit_price = $amount ?? 0;
                            //         $amount = $quantity * $unit_price;
                            //         $set('total_price', $amount);
                            //     }
                            //     else {
                            //         $set('total_price', 0);
                            //     }
                            // })
                            // ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                            // ->dehydrateStateUsing(fn ($state): ?float => is_string($state) ? (float) str_replace(',', '.', str_replace('.', '', $state)) : $state),
                            ->afterStateUpdated(function (Get $get, Set $set, $state) {
                                $quantity = $get('quantity');
                                $unit_price = CurrencyService::parseNumber($state);

                                if($unit_price && $quantity){
                                    if (!is_numeric($quantity)) return;
                                    $amount = $quantity * $unit_price;
                                    $set('total_price', $amount);
                                }
                                // else {
                                //     $set('total_price', 0);
                                // }
                            })
                            ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                            ->dehydrateStateUsing(fn ($state): ?float => CurrencyService::parseNumber($state))
                    ]),
                Forms\Components\TextInput::make('total_price')
                    ->label('Totale')
                    ->required()
                    ->live(onBlur: true)                                                            // in creazione aggiorna il Dovuto dei Totali [Ticket 327]
                    // ->numeric()
                    ->extraInputAttributes(['class' => 'text-right'])
                    ->afterStateUpdated(function ($state, $component) {
                        $float = CurrencyService::parseNumber($state);
                        $formatted = number_format($float, 2, ',', '.');
                        $component->state($formatted);
                    })
                    // ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                    // ->dehydrateStateUsing(fn ($state): ?float => is_string($state) ? (float) str_replace(',', '.', str_replace('.', '', $state)) : $state)
                    ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                    ->dehydrateStateUsing(fn ($state): ?float => CurrencyService::parseNumber($state))
                    ->prefix('€')
                    ->columnSpan(4),
                Forms\Components\TextInput::make('vat_rate')
                    ->label('Aliquota IVA')
                    ->required()
                    // ->numeric()
                    ->formatStateUsing(fn ($state) => (int) $state)
                    ->extraInputAttributes(['class' => 'text-right'])
                    ->prefix('%')
                    ->columnSpan(4),
                View::make('links.exchange-link')
                    ->columnSpan(3),
        ];
    }
}
