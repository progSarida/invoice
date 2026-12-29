<?php

namespace App\Filament\Company\Resources\NewInvoiceResource\Forms\Sections;

use App\Filament\Company\Resources\NewInvoiceResource\Forms\Schemas\InvoiceItemFields;
use App\Filament\Company\Resources\PostalExpenseResource;
use App\Models\DocType;
use App\Models\Invoice;
use App\Models\PostalExpense;
use Filament\Forms;
use Filament\Forms\Components\Actions\Action;
use Filament\Forms\Components\Section;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;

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
            ->key('new-invoice-items')                                                                      // chiave per richiamare le azioni dell'intestazione (anche nei test)
            ->collapsible()
            ->visible(fn (?Invoice $record, Get $get) => $record === null && blank($get('parent_id')))    // solo in creazione; le note di credito copiano le voci della fattura stornata
            ->headerActions([                                                                               // stesse azioni sulle spese di notifica del RelationManager delle voci
                self::postalExpensesAction(),
                self::createPostalExpenseAction(),
            ])
            ->schema([
                Forms\Components\Repeater::make('new_invoice_items')
                    ->hiddenLabel()
                    ->schema(InvoiceItemFields::make())
                    ->columns(12)
                    ->defaultItems(0)
                    // fatture e note di variazione non possono essere a zero: senza spese di notifica serve almeno una voce;
                    // i preavvisi (TD00) possono essere creati senza voci [Ticket 327]
                    ->required(fn (Get $get): bool => self::itemsRequired($get))
                    ->minItems(fn (Get $get): ?int => self::itemsRequired($get) ? 1 : null)
                    ->validationMessages([
                        'required' => 'Inserire almeno una voce: solo i preavvisi possono essere senza voci.',
                        'min' => 'Inserire almeno una voce: solo i preavvisi possono essere senza voci.',
                    ])
                    ->addActionLabel('Aggiungi voce')
                    ->reorderable(false)
                    ->collapsible()
                    ->itemLabel(fn (array $state): ?string => $state['description'] ?? null),

                Forms\Components\Repeater::make('new_postal_expenses')                                      // spese di notifica scelte con l'azione 'Spese di notifica'
                    ->label('Spese di notifica da fatturare')
                    ->visible(fn (Get $get) => filled($get('new_postal_expenses')))
                    ->schema([
                        Forms\Components\Hidden::make('id'),
                        Forms\Components\TextInput::make('description')
                            ->label('Descrizione')
                            ->disabled()
                            ->columnSpan(6),
                        Forms\Components\TextInput::make('amount')
                            ->label('Importo')
                            ->disabled()
                            ->prefix('€')
                            ->columnSpan(3),
                        Forms\Components\DatePicker::make('date')
                            ->label('Data')
                            ->extraInputAttributes(['class' => 'text-center'])
                            ->disabled()
                            ->columnSpan(3),
                    ])
                    ->columns(12)
                    ->defaultItems(0)
                    ->addable(false)
                    ->reorderable(false),
            ]);
    }

    /**
     * [Ticket 327] Le voci sono obbligatorie se il documento non è un preavviso (TD00)
     * e non ci sono spese di notifica da fatturare (diventano voci al salvataggio)
     */
    private static function itemsRequired(Get $get): bool
    {
        $docTypeId = $get('doc_type_id');

        if (blank($docTypeId) || filled($get('new_postal_expenses'))) {
            return false;
        }

        return DocType::whereKey($docTypeId)->value('name') !== 'TD00';
    }

    /**
     * Spese di notifica del contratto non ancora rifatturate.
     */
    private static function availablePostalExpenses(?int $contractId)
    {
        if (!$contractId) {
            return collect();
        }

        return PostalExpense::where('new_contract_id', $contractId)
            ->where('reinvoice_id', null)
            ->get();
    }

    /**
     * Azione 'Spese di notifica': come nel RelationManager delle voci, ma le spese scelte
     * vengono solo memorizzate nel form e trasformate in voci al salvataggio della fattura.
     */
    private static function postalExpensesAction(): Action
    {
        return Action::make('add_postal_expenses')
            ->label('Spese di notifica')
            ->modalHidden(fn (Get $get) => blank($get('contract_id')))                                     // senza contratto non c'è niente da proporre: l'azione mostra solo l'avviso
            ->form(fn (Get $get) => blank($get('contract_id')) ? [] : [
                Forms\Components\Repeater::make('postal_expenses')
                    ->label('Spese postali')
                    ->schema([
                        Forms\Components\Hidden::make('id'),
                        Forms\Components\TextInput::make('description')
                            ->label('Descrizione')
                            ->disabled()
                            ->columnSpan(6),
                        Forms\Components\TextInput::make('amount')
                            ->label('Importo')
                            ->disabled()
                            ->prefix('€')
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
            ->fillForm(function (Get $get): array {
                $alreadySelected = collect($get('new_postal_expenses') ?? [])->pluck('id')->filter()->all();   // riapertura: ripropongo la selezione già fatta

                return [
                    'postal_expenses' => self::availablePostalExpenses($get('contract_id'))->map(function ($expense) use ($alreadySelected) {
                        $amount = ($expense->notify_amount ?? 0) + ($expense->mark_expense_amount ?? 0);

                        return [
                            'id' => $expense->id,
                            'description' => 'Spese di notifica da ' . ($expense->supplier_id ? $expense->supplier->denomination : $expense->supplier_name),
                            'amount' => number_format($amount, 2, ',', '.'),
                            'date' => $expense->created_at?->format('Y-m-d'),
                            'selected' => empty($alreadySelected) || in_array($expense->id, $alreadySelected),
                        ];
                    })->values()->toArray()
                ];
            })
            ->action(function (array $data, Get $get, Set $set): void {
                if (blank($get('contract_id'))) {
                    Notification::make()
                        ->title('Seleziona prima il contratto')
                        ->body('Le spese di notifica da fatturare sono quelle del contratto della fattura.')
                        ->warning()
                        ->send();
                    return;
                }

                $selectedIds = collect($data['postal_expenses'] ?? [])
                    ->filter(fn ($expense) => $expense['selected'] === true)
                    ->pluck('id');

                if ($selectedIds->isEmpty()) {
                    $set('new_postal_expenses', []);
                    Notification::make()
                        ->title('Nessuna spesa selezionata')
                        ->warning()
                        ->send();
                    return;
                }

                // ricostruisco i dati dal database: i campi disabilitati della modale non vengono restituiti
                $set('new_postal_expenses', self::availablePostalExpenses($get('contract_id'))
                    ->whereIn('id', $selectedIds)
                    ->mapWithKeys(function ($expense) {
                        $amount = ($expense->notify_amount ?? 0) + ($expense->mark_expense_amount ?? 0);

                        return [(string) \Illuminate\Support\Str::uuid() => [
                            'id' => $expense->id,
                            'description' => 'Spese di notifica da ' . ($expense->supplier_id ? $expense->supplier->denomination : $expense->supplier_name),
                            'amount' => number_format($amount, 2, ',', '.'),
                            'date' => $expense->created_at?->format('Y-m-d'),
                        ]];
                    })->toArray());

                Notification::make()
                    ->title('Spese selezionate: saranno aggiunte alla fattura al salvataggio')
                    ->success()
                    ->send();
            })
            ->modalHeading('Seleziona spese di notifica')
            ->modalDescription('Seleziona le spese postali da aggiungere alla fattura')
            ->modalSubmitActionLabel('Aggiungi alla fattura')
            ->modalCancelActionLabel('Annulla');
    }

    /**
     * Link alla creazione di una spesa di notifica per il contratto, se non ce ne sono da rifatturare.
     */
    private static function createPostalExpenseAction(): Action
    {
        return Action::make('create_postal_expense')
            ->label('Crea spesa di notifica')
            ->visible(fn (Get $get) => filled($get('contract_id'))
                && self::availablePostalExpenses($get('contract_id'))->isEmpty())
            ->url(fn (Get $get) => PostalExpenseResource::getUrl('create', ['new_contract_id' => $get('contract_id')]))
            ->openUrlInNewTab();
    }
}
