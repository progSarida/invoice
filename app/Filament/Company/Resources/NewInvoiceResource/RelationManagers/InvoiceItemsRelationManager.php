<?php

namespace App\Filament\Company\Resources\NewInvoiceResource\RelationManagers;

use App\Enums\TransactionType;
use App\Services\CurrencyService;
use Filament\Forms;
use Filament\Tables;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Forms\Form;
use App\Enums\VatCodeType;
use App\Filament\Company\Resources\PostalExpenseResource;
use App\Filament\Company\Resources\NewInvoiceResource\Forms\Schemas\InvoiceItemFields;
use Filament\Tables\Table;
use App\Models\InvoiceItem;
use App\Models\InvoiceElement;
use App\Models\PostalExpense;
use Filament\Resources\RelationManagers\RelationManager;
use Illuminate\Support\Facades\Auth;

class InvoiceItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'invoiceItems';

    protected static ?string $pluralModelLabel = 'Voci documento';

    protected static ?string $modelLabel = 'Voce documento';

    protected static ?string $title = 'Voci documento';

    public function form(Form $form): Form
    {
        return $form
            ->columns(12)
            ->schema(InvoiceItemFields::make(
                fn() => !is_null($this->getOwnerRecord()->flow) || !is_null($this->getOwnerRecord()->invoice?->flow) // per permettere modifica di voci di fatture vecchie o di note di credito legate a fatture vecchie
            ));
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('description')
            ->modifyQueryUsing(fn ($query) =>
                $query->selectRaw('invoice_items.*, COALESCE(amount, total) as display_total')
            )
            ->columns([
                Tables\Columns\TextColumn::make('description')->label('Elemento')
                    ->limit(50)
                    ->tooltip(fn ($state) => strlen($state) > 50 ? $state : null),
                Tables\Columns\TextColumn::make('amount')->label('Importo')
                    // ->formatStateUsing(fn ($state) => number_format($state, 2, ',', '.') . ' €')
                    // ->numeric()
                    ->alignRight()
                    ->money('EUR', true, 'it_IT')
                    ->sortable()
                    ->summarize([
                        Tables\Columns\Summarizers\Sum::make()
                            ->label('')
                            ->money('EUR', true, 'it_IT'),
                            // ->formatStateUsing(fn ($state) => number_format($state, 2, ',', '.') . ' €'),
                    ]),
                Tables\Columns\TextColumn::make('vat_code_type')
                    ->label('Aliquota IVA')
                    // ->numeric()
                    ->alignRight()
                    ->formatStateUsing(fn ($state) => $state?->getRate() . '%')
                    ->sortable(),
                Tables\Columns\TextColumn::make('vat_amount')->label('Importo IVA')
                    ->getStateUsing(function ($record) {
                        $rate = $record->vat_code_type?->getRate() / 100;
                        return $record->vat_code_type == null ? '' : $record->amount * $rate;
                    })
                    ->alignRight()
                    ->money('EUR', true, 'it_IT')
                    ->sortable(),
                //     ->summarize([
                //         Tables\Columns\Summarizers\Sum::make()
                //             ->label('')
                //             ->money('EUR', true, 'it_IT'),
                //     ]),
                Tables\Columns\TextColumn::make('display_total')
                    ->label('Totale')
                    ->money('EUR', true, 'it_IT')
                    ->alignRight()
                    ->sortable()
                    ->summarize([
                        Tables\Columns\Summarizers\Sum::make()
                            ->label('')
                            ->money('EUR', true, 'it_IT'),
                    ]),
                // Tables\Columns\TextColumn::make('total')->label('Totale')
                //     // ->formatStateUsing(fn ($state) => number_format($state, 2, ',', '.') . ' €')
                //     // ->numeric()
                //     ->getStateUsing(function ($record) {
                //         return $record->amount ?? $record->total;
                //     })
                //     ->money('EUR', true, 'it_IT')
                //     ->sortable()
                //     ->summarize([
                //         Tables\Columns\Summarizers\Sum::make()
                //             ->label('')
                //             ->money('EUR', true, 'it_IT'),
                //             // ->formatStateUsing(fn ($state) => number_format($state, 2, ',', '.') . ' €'),
                //     ]),
                // Tables\Columns\IconColumn::make('is_with_vat')->label('Iva')
                //     ->boolean(),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                Tables\Actions\CreateAction::make()
                    ->hidden(fn() => !is_null($this->getOwnerRecord()->parent_id))
                    ->mutateFormDataUsing(function (array $data): array {
                        $data['invoice_id'] = $this->getOwnerRecord()->id;
                        return $data;
                    })
                    ->using(function (array $data): InvoiceItem {
                        $item = InvoiceItem::create($data);
                        $item->calculateTotal();
                        $item->save();
                        $item->checkStampDuty();
                        $item->autoInsert();
                        return $item;
                    }),
                Tables\Actions\Action::make('Spese di notifica')
                    ->hidden(function() {
                        $pageClass = $this->getPageClass();
                        if (str_contains($pageClass, 'View')) {
                            return true;
                        }
                        return !is_null($this->getOwnerRecord()->parent_id) ;
                    })
                    ->form([
                        Forms\Components\Repeater::make('postal_expenses')
                            ->label('Spese postali')
                            ->schema([
                                Forms\Components\TextInput::make('description')
                                    ->label('Descrizione')
                                    ->disabled()
                                    ->columnSpan(6),
                                Forms\Components\TextInput::make('amount')
                                    ->label('Importo')
                                    ->disabled()
                                    ->prefix('€')
                                    // ->live(debounce: 500)
                                    // ->debounce(3000)
                                    ->columnSpan(2),
                                Forms\Components\DatePicker::make('date')
                                    ->label('Data')
                                    ->extraInputAttributes(['class' => 'text-center'])
                                    ->disabled()
                                    ->columnSpan(2),
                                Forms\Components\Checkbox::make('selected')
                                    ->label('Fattura')
                                    ->columnSpan(2),
                            ])
                            ->columns(12)
                            ->defaultItems(0)
                            ->addable(false)
                            ->deletable(false)
                            ->reorderable(false)
                    ])
                    ->modalWidth('5xl')
                    ->fillForm(function (): array {
                        $contractId = $this->getOwnerRecord()->contract_id;
                        $postalExpenses = PostalExpense::where('new_contract_id', $contractId)
                            ->where('reinvoice_id', null)
                            ->get();


                        return [
                            'postal_expenses' => $postalExpenses->map(function ($expense) {
                                // $amount = ($expense->notify_amount ?? 0) + ($expense->notify_expense_amount ?? 0) + ($expense->mark_expense_amount ?? 0);
                                $amount = ($expense->notify_amount ?? 0) + ($expense->mark_expense_amount ?? 0);

                                return [
                                    'id' => $expense->id,
                                    'description' => 'Spese di notifica da ' . ($expense->supplier_id ? $expense->supplier->denomination : $expense->supplier_name),
                                    // 'amount' => $expense->amount,
                                    'amount' => number_format($amount, 2, ',', '.'),
                                    'date' => $expense->created_at?->format('Y-m-d'),
                                    'selected' => true,
                                ];
                            })->toArray()
                        ];
                    })
                    ->action(function (array $data): void {
                        $selectedExpenses = collect($data['postal_expenses'])
                            ->filter(fn($expense) => $expense['selected'] === true);

                        if ($selectedExpenses->isEmpty()) {
                            // Notifica se nessun elemento è stato selezionato
                            \Filament\Notifications\Notification::make()
                                ->title('Nessuna spesa selezionata')
                                ->warning()
                                ->send();
                            return;
                        }

                        // Crea gli invoice items per le spese selezionate
                        $invoice = $this->getOwnerRecord();
                        // dd($selectedExpenses);
                        foreach ($selectedExpenses as $expenseData) {
                            $totPostalExpense = 0;
                            $expense = PostalExpense::find($expenseData['id']);

                            if ($expense) {
                                // $amount = ($expense->notify_amount ?? 0) + ($expense->notify_expense_amount ?? 0) + ($expense->mark_expense_amount ?? 0);
                                // $totPostalExpense += ($expense->notify_amount ?? 0) + ($expense->notify_expense_amount ?? 0) + ($expense->mark_expense_amount ?? 0);
                                $totPostalExpense += ($expense->notify_amount ?? 0) + ($expense->mark_expense_amount ?? 0);
                                // // Crea l'invoice item
                                // $invoiceItem = InvoiceItem::create([
                                //     'invoice_id' => $invoice->id,
                                //     // 'description' => 'Rimborso spese di notifica da ' . ($expense->supplier_id ? $expense->supplier->denomination : $expense->supplier_name),
                                //     'description' => 'Rimborsi escl.Art. 15 ex D.P.R. 633/72',
                                //     'amount' => $amount,
                                //     'total' => $amount,
                                //     'vat_code_type' => VatCodeType::VC06,
                                //     'auto' => false,
                                //     'postal_expense_id' => $expense->id
                                // ]);

                                // // $invoiceItem->invoice->updateTotal();
                                // $invoiceItem->save();
                                // $invoiceItem->checkStampDuty();
                                // $invoiceItem->autoInsert();
                                // $invoiceItem->invoice->updateTotal();

                                // // Aggiorna la spesa postale con l'ID della fattura
                                // PostalExpense::withoutEvents(function () use ($expense, $invoice) {
                                //     $expense->update([
                                //         'reinvoice_id' => $invoice->id,
                                //         'reinvoice_number' => $invoice->number,
                                //         'reinvoice_date' => $invoice->invoice_date,
                                //         'reinvoice_amount' => $invoice->total,
                                //         'reinvoice_insert_user_id' => Auth::id(),
                                //         'reinvoice_insert_date' => today()
                                //     ]);
                                // });

                                // $expense->update([
                                //     'reinvoice_id' => $invoice->id,
                                //     'reinvoice_number' => $invoice->number,
                                //     'reinvoice_date' => $invoice->invoice_date,
                                //     'reinvoice_amount' => $invoice->total,
                                //     'reinvoice_insert_user_id' => Auth::id(),
                                //     'reinvoice_insert_date' => today()
                                // ]);

                                // Crea l'invoice item
                                $invoiceItem = InvoiceItem::create([
                                    'invoice_id' => $invoice->id,
                                    // 'description' => 'Rimborso spese di notifica da ' . ($expense->supplier_id ? $expense->supplier->denomination : $expense->supplier_name),
                                    'description' => 'Rimborsi escl.Art. 15 ex D.P.R. 633/72',
                                    'amount' => $totPostalExpense,
                                    'total' => $totPostalExpense,
                                    'vat_code_type' => VatCodeType::VC06,
                                    'auto' => false,
                                    'postal_expense_id' => $expense->id
                                ]);

                                // $invoiceItem->invoice->updateTotal();
                                $invoiceItem->save();
                                $invoiceItem->checkStampDuty();
                                $invoiceItem->autoInsert();
                                $invoiceItem->invoice->updateTotal();

                                // Aggiorna la spesa postale con l'ID della fattura
                                PostalExpense::withoutEvents(function () use ($expense, $invoice, $totPostalExpense) {
                                    $expense->update([
                                        'reinvoice_id' => $invoice->id,
                                        'reinvoice_number' => $invoice->number,
                                        'reinvoice_date' => $invoice->invoice_date,
                                        'reinvoice_amount' => $invoice->total + $totPostalExpense,
                                        'reinvoice_insert_user_id' => Auth::id(),
                                        'reinvoice_insert_date' => today()
                                    ]);
                                });
                            }
                        }

                        $invoice->refresh()->syncPostalExpensesReinvoice();                                      // importo di rifatturazione = totale finale della fattura, per tutte le spese collegate (anche quelle collegate in precedenza)

                        // Notifica di successo
                        \Filament\Notifications\Notification::make()
                            ->title('Spese aggiunte alla fattura')
                            ->success()
                            ->send();
                    })
                    ->modalHeading('Seleziona spese di notifica')
                    ->modalDescription('Seleziona le spese postali da aggiungere alla fattura')
                    ->modalSubmitActionLabel('Aggiungi alla fattura')
                    ->modalCancelActionLabel('Annulla'),

                Tables\Actions\Action::make('create_postal_expense')
                    ->label('Crea spesa di notifica')
                    ->hidden(function () {
                        $pageClass = $this->getPageClass();
                        if (str_contains($pageClass, 'View')) {
                            return true;
                        }
                        $contractId = $this->getOwnerRecord()->contract_id;
                        return PostalExpense::where('new_contract_id', $contractId)
                            ->where('reinvoice_id', null)
                            ->exists();
                    })
                    ->url(function () {
                        $contractId = $this->getOwnerRecord()->contract_id;
                        return PostalExpenseResource::getUrl('create', ['new_contract_id' => $contractId]);
                    })
                    ->openUrlInNewTab(),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->hidden(fn($record) => $record->vat_code_type == VatCodeType::VC06A || $record->auto || $record->postal_expense_id)
                    ->using(function (InvoiceItem $record, array $data): InvoiceItem {
                        $record->fill($data);
                        $record->calculateTotal();
                        $record->save();
                        $record->checkStampDuty();
                        $record->autoInsert();
                        return $record;
                    }),
                Tables\Actions\DeleteAction::make()
                    // ->visible(fn ($record) => $record->vat_code_type !== VatCodeType::VC06A && $record->auto !== true)
                    ->visible(fn ($record) => (Auth::user()->isSuperAdmin() && !$record->auto) || $record->invoice_element_id || $record->postal_expense_id)
                    ->using(function (InvoiceItem $record): InvoiceItem {
                        $invoice = $record->invoice;

                        if ($record->postal_expense_id) {
                            $postalExpense = PostalExpense::find($record->postal_expense_id);
                            if ($postalExpense) {
                                if($invoice->invoice){
                                    PostalExpense::withoutEvents(function () use ($postalExpense, $invoice) {
                                        $postalExpense->update([
                                            'reinvoice_id' => $invoice->parent_id,
                                            'reinvoice_number' => $invoice->invoice->number,
                                            'reinvoice_date' => $invoice->invoice->invoice_date,
                                            'reinvoice_amount' => $invoice->invoice->total,
                                            'reinvoice_insert_user_id' => Auth::id(),
                                            'reinvoice_insert_date' => today()
                                        ]);
                                    });
                                }
                                else{
                                    PostalExpense::withoutEvents(function () use ($postalExpense) {                                 // Disabilita gli observer
                                        $postalExpense->update([
                                            'reinvoice_id' => null,
                                            'reinvoice_number' => null,
                                            'reinvoice_date' => null,
                                            'reinvoice_amount' => null,
                                            'reinvoice_insert_user_id' => null,
                                            'reinvoice_insert_date' => null
                                        ]);
                                    });
                                }

                            }
                        }

                        // $invoice->updateTotal();
                        $record->delete();
                        $invoice->invoiceCheckStampDuty();
                        $record->autoInsert();
                        $invoice->updateTotal();

                        return $record;
                    }),
                // Tables\Actions\DeleteAction::make(),                                                                             // solo per test
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }
}
