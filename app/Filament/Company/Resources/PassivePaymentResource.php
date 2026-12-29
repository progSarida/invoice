<?php

namespace App\Filament\Company\Resources;

use App\Filament\Support\SearchLabel;
use App\Enums\PaymentType;
use App\Models\Supplier;
use App\Services\CurrencyService;
use Carbon\Carbon;
use Filament\Forms;
use Filament\Tables;
use Filament\Forms\Form;
use Filament\Tables\Table;
use App\Models\PassivePayment;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
// use Illuminate\Database\Eloquent\SoftDeletingScope;
use App\Filament\Company\Resources\PassivePaymentResource\Pages;
// use App\Filament\Company\Resources\PassivePaymentResource\RelationManagers;
use App\Models\DocType;
use App\Models\PassiveInvoice;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Support\Enums\MaxWidth;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Support\Facades\Auth;
use App\Filament\Support\ConfirmedFileRemoval;
use Illuminate\Support\Facades\Storage;

class PassivePaymentResource extends Resource
{
    protected static ?string $model = PassivePayment::class;

    public static ?string $pluralModelLabel = 'Pagamenti';                                 // ex 'Pagamenti passivi' [Ticket 282]

    public static ?string $modelLabel = 'Pagamento';                                       // ex 'Pagamento passivo' [Ticket 282]

    protected static ?string $navigationIcon = 'fluentui-payment-20-o';

    protected static ?string $navigationGroup = 'Fatturazione passiva';

    protected static ?int $navigationSort = 2;

    public static function form(Form $form): Form
    {
        return $form
            ->columns(12)
            // ->disabled(function ($record): bool { return $record !== null && !Auth::user()->isManager(); })
            ->schema([
                // Scelta tra pagamento di una fattura (si indica la fattura, il fornitore è il suo) e pagamento anticipato (si indica solo il fornitore).
                // Non è un campo del database: in modifica è spuntata se il pagamento non ha fattura.
                Forms\Components\Checkbox::make('without_invoice')
                    ->label('Pagamento in assenza di fattura')
                    ->inline(false)                                                         // allineata alla select accanto, che ha l'etichetta sopra
                    ->live()
                    ->dehydrated(false)
                    ->afterStateHydrated(fn (Forms\Components\Checkbox $component, ?Model $record) => $component->state($record !== null && blank($record->passive_invoice_id)))
                    ->afterStateUpdated(function (bool $state, Set $set) {
                        // passando da un tipo all'altro tolgo la scelta fatta con l'altra select
                        if ($state) {
                            $set('passive_invoice_id', null);
                        }
                        $set('supplier_id', null);
                        $set('amount', null);                                               // l'importo proposto era il residuo della fattura
                    })
                    ->disabled(fn ($get) => $get('validated'))
                    ->columnSpan(3),
                // Fornitore del pagamento: preso dalla fattura se indicata, altrimenti obbligatorio (pagamento anticipato, registrato prima dell'arrivo della fattura)
                Forms\Components\Select::make('supplier_id')
                    ->label('Fornitore')
                    ->relationship(
                        name: 'supplier',
                        titleAttribute: 'denomination',
                        modifyQueryUsing: fn (Builder $query) => $query->where('company_id', Filament::getTenant()->id)->orderBy('denomination')
                    )
                    ->searchable()
                    ->placeholder('Seleziona il fornitore')
                    // ->hintIcon('heroicon-o-information-circle', tooltip: "Restringe la ricerca delle fatture al fornitore. Senza fattura il pagamento viene registrato come anticipato e potrà essere collegato alla fattura quando arriva.")
                    ->hintIcon('heroicon-o-information-circle', tooltip: "Il pagamento viene registrato come anticipato e potrà essere collegato alla fattura quando arriva.")
                    // ->required(fn ($get) => blank($get('passive_invoice_id')))
                    ->required(fn ($get) => (bool) $get('without_invoice'))                 // solo per il pagamento in assenza di fattura (convalidata anche da nascosta, perché salvata)
                    ->live()
                    // ->afterStateUpdated(function ($state, $get, Set $set) {
                    //     // se la fattura scelta è di un altro fornitore la tolgo
                    //     $invoiceId = $get('passive_invoice_id');
                    //     if ($invoiceId && PassiveInvoice::whereKey($invoiceId)->value('supplier_id') != $state) {
                    //         $set('passive_invoice_id', null);
                    //     }
                    // })
                    // ->disabled(fn ($get) => filled($get('passive_invoice_id')) || $get('validated'))  // con la fattura il fornitore è quello della fattura
                    ->disabled(fn ($get) => $get('validated'))
                    ->visible(fn ($get) => (bool) $get('without_invoice'))                  // con la fattura il fornitore è quello della fattura, assegnato in automatico
                    ->dehydrated()
                    ->dehydratedWhenHidden()                                                // salvato anche quando nascosto (valorizzato dalla fattura)
                    // ->columnSpan(6),
                    ->columnSpan(9),
                Forms\Components\Select::make('passive_invoice_id')
                    ->label('Fattura validata da pagare')
                    ->relationship(name: 'passiveInvoice', titleAttribute: 'id')
                    ->searchable()
                    // ->placeholder('Nessuna fattura (pagamento anticipato)')
                    ->placeholder('Seleziona la fattura')
                    // ->hintIcon('heroicon-o-information-circle', tooltip: "Ricerca su fornitore, numero, importo o data fattura; aggiungere alla ricerca 'pagate' per ricercare tra le fatture pagate. Digitare 'tutte' per mostrare tutte le fatture non pagate. Lasciare vuoto per registrare un pagamento anticipato.")
                    // ->hintIcon('heroicon-o-information-circle', tooltip: "Ricerca su fornitore, numero, importo o data fattura (solo fatture validate). Aggiungere 'pagate' per cercare tra le fatture pagate. Digitare 'tutte' per mostrare le fatture non pagate (massimo 50). Se il fornitore è indicato prima della fattura, la ricerca è limitata alle sue fatture. Lasciare vuoto per registrare un pagamento anticipato.")
                    ->hintIcon('heroicon-o-information-circle', tooltip: "Ricerca su fornitore, numero, importo o data fattura (solo fatture validate). Aggiungere 'pagate' per cercare tra le fatture pagate. Digitare 'tutte' per mostrare le fatture non pagate (massimo 50). Per un pagamento senza fattura spuntare 'Pagamento in assenza di fattura'.")
                    ->getSearchResultsUsing(function (string $search, ?Model $record, $get) {
                        // $supplierId = $get('supplier_id');                                              // fornitore scelto: restringe la ricerca alle sue fatture
                        // fornitore scelto prima della fattura: restringe la ricerca alle sue fatture; se la fattura è già indicata
                        // il fornitore è quello della fattura (e non modificabile), quindi per cambiarla si cerca tra tutti i fornitori
                        // $supplierId = blank($get('passive_invoice_id')) ? $get('supplier_id') : null;
                        $supplierId = null;                                                             // la select del fornitore è solo per i pagamenti in assenza di fattura: la ricerca è su tutti i fornitori
                        $companyId = Filament::getTenant()?->id;                                        // solo le fatture dell'azienda di sessione
                        $search = trim(preg_replace('/\s+/', ' ', $search));
                        $terms = explode(' ', $search);

                        if(str_contains(strtolower($search), "pagate")){
                            $terms = array_filter($terms, function($term) {
                                $termLower = strtolower(trim($term));
                                // Ritorna true solo se la parola NON è "pagate" (o "pagato", "pagati", ecc.)
                                return !in_array($termLower, ['pagate', 'pagate', 'pagato', 'pagati', 'pagata']);
                            });
                            $terms = array_values($terms);
                            $tolerance = PassiveInvoice::paymentTolerance();                            // tolleranza sul residuo dell'azienda di sessione
                            $query = PassiveInvoice::query()
                                ->where(function ($query) use ($record, $tolerance) {
                                    // Continua a mostrare le fatture non pagate...
                                    $query->paid($tolerance)
                                    // ...OPPURE la fattura che è già associata a questo pagamento (se siamo in edit)
                                    ->when($record, fn($q) => $q->orWhere('id', $record->passive_invoice_id));
                                });
                        } else {
                            $tolerance = PassiveInvoice::paymentTolerance();                            // tolleranza sul residuo dell'azienda di sessione
                            $query = PassiveInvoice::query()
                                ->where(function ($query) use ($record, $tolerance) {
                                    // Continua a mostrare le fatture non pagate...
                                    $query->unpaid($tolerance)
                                    // ...OPPURE la fattura che è già associata a questo pagamento (se siamo in edit)
                                    ->when($record, fn($q) => $q->orWhere('id', $record->passive_invoice_id));
                                });
                        }

                        if(str_contains(strtolower($search), "tutte")){
                            $list = $query->where('doc_type', '!=', 'TD04')
                                ->where('passive_invoices.company_id', $companyId)                      // solo le fatture dell'azienda di sessione
                                ->payable()                                                             // escludo autofatture e fatture estere da autofatturare [Ticket 282]
                                ->whereHas('piValidation', fn($sub) => $sub->where('pi_validation_status', 'ok'))
                                ->when($supplierId, fn ($q) => $q->where('supplier_id', $supplierId))  // solo le fatture del fornitore scelto
                                ->with(['supplier'])
                                ->limit(50)
                                // ->toSql();dd($list);
                                ->get()
                                ->mapWithKeys(fn (PassiveInvoice $i) => [$i->id => static::getPassiveInvoiceLabel($i)]) // Usa una funzione helper
                                ->toArray();
                        } else {
                            $list = $query->where('doc_type', '!=', 'TD04')
                                ->where('passive_invoices.company_id', $companyId)                      // solo le fatture dell'azienda di sessione
                                ->payable()                                                             // escludo autofatture e fatture estere da autofatturare [Ticket 282]
                                ->whereHas('piValidation', fn($sub) => $sub->where('pi_validation_status', 'ok'))
                                ->when($supplierId, fn ($q) => $q->where('supplier_id', $supplierId))  // solo le fatture del fornitore scelto
                                ->where(function ($mainQuery) use ($terms) {
                                    foreach ($terms as $term) {
                                        $mainQuery->where(function ($subQuery) use ($term) {
                                            $subQuery->whereHas('supplier', fn($s) => $s->where('denomination', 'like', "%{$term}%"))
                                                ->orWhere('number', 'like', "%{$term}%")
                                                ->orWhere('total', 'like', "%{$term}%")
                                                ->orWhere('invoice_date', 'like', "%{$term}%");
                                        });
                                    }
                                })
                                ->with(['supplier'])
                                ->limit(50)
                                ->get()
                                ->mapWithKeys(fn (PassiveInvoice $i) => [$i->id => static::getPassiveInvoiceLabel($i)]) // Usa una funzione helper
                                ->toArray();
                        }
                        return $list;
                    })
                    // FONDAMENTALE: Questo risolve il problema della label mancante all'avvio
                    ->getOptionLabelUsing(function ($value) {
                        $invoice = PassiveInvoice::with('supplier')->find($value);
                        return $invoice ? static::getPassiveInvoiceLabel($invoice) : null;
                    })
                    ->afterStateUpdated(function ($state, Set $set) {
                        $passiveInvoice = PassiveInvoice::find($state);
                        if ($passiveInvoice) {
                            $amount = $passiveInvoice->residual;
                            if($passiveInvoice->isPaid(PassiveInvoice::paymentTolerance()))
                                Notification::make()
                                    ->title('Attenzione! La fattura selezionata è già stata pagata')
                                    ->danger()
                                    ->duration(6000)
                                    ->send();
                            $set('amount', number_format($amount, 2, ",", "."));
                            $set('bank', $passiveInvoice->bank);
                            $set('iban', $passiveInvoice->iban);
                            $set('payment_type', $passiveInvoice->payment_type);
                            $set('supplier_id', $passiveInvoice->supplier_id);                  // il fornitore del pagamento è quello della fattura
                        }
                    })
                    ->live()
                    // ->required()
                    // facoltativa: senza fattura il pagamento è anticipato (fornitore obbligatorio)
                    ->required(fn ($get) => !$get('without_invoice'))                       // solo per il pagamento di una fattura (convalidata anche da nascosta, perché salvata)
                    ->rule(fn () => \App\Services\RecordLocks::parentRule(PassiveInvoice::class, 'La fattura', 'pagamenti'))   // [Ticket 333] niente pagamenti nuovi su una fattura in modifica da un altro
                    ->disabled(fn ($get) => $get('validated'))
                    ->visible(fn ($get) => !$get('without_invoice'))
                    ->dehydratedWhenHidden()                                                // salvata vuota quando si passa al pagamento in assenza di fattura
                    // ->columnSpan(6),
                    ->columnSpan(9),
                Forms\Components\TextInput::make('amount')
                    ->label('Importo')
                    ->required()
                    // ->disabled(fn ($get) => !$get('passive_invoice_id') || $get('validated'))
                    ->disabled(fn ($get) => (!$get('passive_invoice_id') && !$get('supplier_id')) || $get('validated'))  // basta il fornitore per un pagamento anticipato
                    ->live(onBlur: true)
                    ->debounce(2000)
                    ->extraInputAttributes(['class' => 'text-right'])
                    // ->afterStateUpdated(function ($state, $component) {
                    //     if(str_contains($state, ',')){                                  // Se contiene una virgola
                    //         $amount = str_replace(',', '.', str_replace('.', '', $state));                                          // rimuovo i punti e sostituisco la virgola
                    //     }
                    //     else {
                    //         $amount = $state ?? 0;
                    //     }
                    //     $clean = preg_replace('/[^\d,\.-]/', '', $amount);
                    //     $number = str_replace(',', '.', $clean);
                    //     $float = floatval($number);
                    //     $formatted = number_format($float, 2, ',', '.');
                    //     $component->state($formatted);
                    // })
                    ->afterStateUpdated(function ($state, $component) {
                        $float = CurrencyService::parseNumber($state);
                        $formatted = number_format($float, 2, ',', '.');
                        $component->state($formatted);
                    })
                    // ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                    // ->dehydrateStateUsing(fn ($state): ?float => is_string($state) ? (float) str_replace(',', '.', str_replace('.', '', $state)) : $state)
                    ->formatStateUsing(fn ($state): ?string => $state !== null ? number_format($state, 2, ',', '.') : null)
                    ->dehydrateStateUsing(fn ($state): ?float => CurrencyService::parseNumber($state))
                    // ->rules(['numeric', 'min:0'])
                    ->suffix('€')
                    ->columnSpan(2),
                Forms\Components\DatePicker::make('payment_date')
                    ->label('Data pagamento')
                    ->required()
                    ->extraInputAttributes(['class' => 'text-center'])
                    ->disabled(fn ($get) => $get('validated'))
                    ->date()
                    ->afterStateUpdated(function ($state, Set $set) {
                        if (!$state) {
                            return;
                        }

                        $currentMonth = now()->month;
                        $date = \Carbon\Carbon::parse($state);
                        $selectedYear = \Carbon\Carbon::parse($state)->year;
                        $currentYear = now()->year;

                        if ($currentMonth !== 1 && $date->year !== $currentYear) {
                            $corrected = $date->copy()->setYear($currentYear);
                            $set('payment_date', $corrected->format('Y-m-d'));

                            Notification::make()
                                ->title('Anno corretto automaticamente')
                                ->body("Hai inserito una data del {$selectedYear}, ma l'anno corrente è il {$currentYear}.")
                                ->warning()
                                ->send();
                        }
                    })
                    ->columnSpan(2),
                // Forms\Components\Placeholder::make('')
                //     ->content('')
                //     ->columnSpan(1),
                Forms\Components\Toggle::make('validated')
                    ->label('Validato')
                    ->live()
                    ->default(false)
                    ->afterStateUpdated(function (Set $set, bool $state) {
                        if ($state) {
                            $set('validation_date', now()->format('Y-m-d'));
                            $set('validation_user_id', Auth::id());
                        } else {
                            // Per "annullare" la validazione quando il toggle viene disattivato
                            $set('validation_date', null);
                            $set('validation_user_id', null);
                        }
                    })
                    ->visible(fn($record) => $record)
                    ->columnSpan(2),
                //
                Forms\Components\TextInput::make('bank')
                    ->label('Banca da accreditare')
                    ->columnSpan(8),
                Forms\Components\TextInput::make('iban')
                    ->label('IBAN da accreditare')
                    ->columnSpan(3),
                Forms\Components\Select::make('bank_account_id')->label('Conto di debito')
                    ->relationship(
                        name: 'bankAccount',
                        modifyQueryUsing: fn (Builder $query) =>
                        $query->where('company_id',Filament::getTenant()->id)->orderBy('position', 'asc')
                    )
                    ->getOptionLabelFromRecordUsing(
                        fn (Model $record) => "{$record->name} - $record->iban"
                    )
                    ->searchable()
                    ->required()
                    ->columnSpan(5)
                    ->preload(),
                Forms\Components\Select::make('payment_type')
                    ->label('Metodo di pagamento')
                    // ->columnSpan(5)
                    ->columnSpan(4)                                                         // ex 5: sta sulla stessa riga di IBAN e Conto di debito (3 + 5 + 4)
                    ->options(
                        collect(PaymentType::cases())
                            ->sortBy(fn (PaymentType $type) => $type->getLabel(), SORT_NATURAL | SORT_FLAG_CASE)     // ordine alfabetico, ex getOrder() [Ticket 307]
                            ->mapWithKeys(fn (PaymentType $type) => [
                                $type->getCode() => $type->getLabel()
                            ])
                            ->toArray()
                    ),
                Forms\Components\Placeholder::make('')
                    ->columnSpan(1),
                Forms\Components\Textarea::make('note')->label('Note')
                    ->columnSpanFull(),
                ...static::attachmentComponents(),                                         // allegato del pagamento [Ticket 295]
                //
                Forms\Components\DatePicker::make('registration_date')
                    ->label('Data registrazione')
                    ->extraInputAttributes(['class' => 'text-center'])
                    ->disabled()
                    ->date()
                    ->columnSpan(2),
                Forms\Components\Select::make('registered_by_user_id')
                    ->label('Registrato da')
                    ->relationship('registrationUser', 'name')
                    ->disabled()
                    ->columnSpan(3),
                Forms\Components\DatePicker::make('validation_date')
                    ->label('Data validazione')
                    ->extraInputAttributes(['class' => 'text-center'])
                    ->disabled()
                    ->dehydrated()
                    ->visible(fn ($get) => $get('validated'))
                    ->columnSpan(2),
                Forms\Components\Select::make('validation_user_id')
                    ->label('Validato da')
                    ->relationship('validationUser', 'name')
                    ->disabled()
                    ->dehydrated()
                    ->visible(fn ($get) => $get('validated'))
                    ->columnSpan(3),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('payment_date', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('id')->label(SearchLabel::make('Id'))
                    ->searchable()->sortable()->toggleable(isToggledHiddenByDefault: true),
                // Tables\Columns\TextColumn::make('passiveInvoice.supplier.denomination')
                Tables\Columns\TextColumn::make('supplier.denomination')                       // fornitore del pagamento: presente anche nei pagamenti anticipati
                    ->label(SearchLabel::make('Fornitore'))
                    ->limit(45)
                    // ->tooltip(fn($record) => $record->passiveInvoice->supplier->denomination)
                    ->tooltip(fn($record) => $record->supplier?->denomination)
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('passiveInvoice.docType.description')
                    ->label(SearchLabel::make('Tipo documento'))
                    ->limit(45)
                    // ->tooltip(fn($record) => DocType::where('name', $record->passiveInvoice->doc_type)->first()->description)
                    ->tooltip(fn($record) => $record->passiveInvoice?->docType?->description)   // senza fattura (pagamento anticipato) non c'è tooltip
                    ->placeholder('—')
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('passiveInvoice.number')
                    ->label(SearchLabel::make('Fattura'))
                    ->getStateUsing(function ($record) {
                        $invoice = $record->passiveInvoice;
                        if (!$invoice) {
                            // return 'Nessuna fattura';
                            return null;                                                        // pagamento anticipato: mostra il placeholder
                        }
                        // return "{$invoice->number}/{$invoice->invoice_date?->format('d-m-Y')}";
                        return $invoice->number;                                                // la data va nella descrizione sotto il numero [Ticket 280]
                    })
                    ->description(fn ($record) => $record->passiveInvoice?->invoice_date
                        ? 'del ' . Carbon::parse($record->passiveInvoice->invoice_date)->format('d/m/Y')
                        : null)                                     // data della fattura sotto il numero [Ticket 280]
                    ->placeholder('Pagamento anticipato')
                    ->alignRight()
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('amount')->label(SearchLabel::make('Importo'))
                    ->formatStateUsing(fn ($state) => number_format($state, 2, ',', '.') . ' €')
                    ->sortable()
                    ->alignRight()
                    ->summarize([
                        Tables\Columns\Summarizers\Sum::make()
                            ->label('')
                            ->money('EUR', true, 'it_IT'),
                    ])
                    ->searchable()->sortable(),
                Tables\Columns\TextColumn::make('payment_date')
                    ->label(SearchLabel::make('Data pag.'))
                    ->getStateUsing(function ($record) {
                        return $record->payment_date
                            ? Carbon::parse($record->payment_date)->format('d/m/Y')
                            : 'Nessuna data';
                    })
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        // Proviamo a convertire la stringa "15/05/2023" in "2023-05-15"
                        try {
                            $date = \Carbon\Carbon::createFromFormat('d/m/Y', $search)->format('Y-m-d');
                            return $query->whereDate('payment_date', $date);
                        } catch (\Exception $e) {
                            // Se l'utente sta ancora scrivendo o il formato non è valido,
                            // cerchiamo come stringa parziale nel formato DB
                            return $query->where('payment_date', 'like', "%{$search}%");
                        }
                    })
                    ->sortable(),
                Tables\Columns\TextColumn::make('registration_date')
                    ->label(SearchLabel::make('Data reg.'))
                    ->getStateUsing(function ($record) {
                        return $record->registration_date
                            ? Carbon::parse($record->registration_date)->format('d/m/Y')
                            : 'Nessuna data';
                    })
                    ->sortable()
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        // Proviamo a convertire la stringa "15/05/2023" in "2023-05-15"
                        try {
                            $date = \Carbon\Carbon::createFromFormat('d/m/Y', $search)->format('Y-m-d');
                            return $query->whereDate('payment_date', $date);
                        } catch (\Exception $e) {
                            // Se l'utente sta ancora scrivendo o il formato non è valido,
                            // cerchiamo come stringa parziale nel formato DB
                            return $query->where('registration_date', 'like', "%{$search}%");
                        }
                    })
                    ->sortable()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('registrationUser.name')
                    ->label(SearchLabel::make('Registrato da'))
                    ->getStateUsing(fn ($record) => optional($record->registrationUser)->name ?? 'Nessun utente')
                    ->sortable()
                    ->searchable()->sortable()->toggleable(isToggledHiddenByDefault: true),
                // Tables\Columns\ToggleColumn::make('validated')
                //     ->label('Validato')
                //     ->sortable()
                //     ->afterStateUpdated(function (\App\Models\PassivePayment $record, bool $state) {
                //         if ($state) {
                //             $record->validation_date = now();
                //             $record->validation_user_id = Auth::id();
                //         } else {
                //             // Se vuoi "annullare" la validazione quando il toggle viene disattivato
                //             $record->validation_date = null;
                //             $record->validation_user_id = null;
                //         }

                //         $record->save();
                //     }),
                static::attachmentColumn(),                                                 // [Ticket 295]
                Tables\Columns\IconColumn::make('validated')
                    ->label('Validato')
                    ->boolean()
                    ->sortable()
                    // ->tooltip(fn (\App\Models\PassivePayment $record) => !auth()->user()->can('update', $record)
                    //     ? '' : ($record->validated
                    //     ? 'Annulla validazione pagamento.'
                    //     : 'Valida pagamento.')
                    // )
                    ->tooltip(fn (\App\Models\PassivePayment $record) => !auth()->user()->can('update', $record)
                        ? '' : (($lock = \App\Services\RecordLocks::lockedByOther($record))   // pagamento o sua fattura in modifica da un altro utente [Ticket 333]
                        ? \App\Services\RecordLocks::reason($lock, $record)
                        : ($record->validated
                        ? 'Annulla validazione pagamento.'
                        : 'Valida pagamento.'))
                    )
                    ->disabled(function (\App\Models\PassivePayment $record) {
                        // Disabilita se l'utente NON può aggiornare il record
                        // return !auth()->user()->can('update', $record);
                        return !auth()->user()->can('update', $record) || \App\Services\RecordLocks::lockedByOther($record);    // [Ticket 333]
                    })
                    ->action(
                        Tables\Actions\Action::make('toggleValidated')
                            ->requiresConfirmation()
                            ->disabled(function (\App\Models\PassivePayment $record) {
                                // return !auth()->user()->can('update', $record);
                                return !auth()->user()->can('update', $record) || \App\Services\RecordLocks::lockedByOther($record);    // [Ticket 333]
                            })
                            ->modalHeading(fn (\App\Models\PassivePayment $record) => $record->validated
                                ? 'Rimuovere validazione?'
                                : 'Confermare validazione?'
                            )
                            ->modalDescription(fn (\App\Models\PassivePayment $record) => $record->validated
                                ? 'Il pagamento verrà marcato come non validato.'
                                : 'Il pagamento verrà marcato come validato.'
                            )
                            ->modalSubmitActionLabel('Conferma')
                            ->action(function (\App\Models\PassivePayment $record) {
                                $newState = ! $record->validated;
                                if ($newState) {
                                    $record->validation_date = now();
                                    $record->validation_user_id = Auth::user()->id;
                                } else {
                                    $record->validation_date = null;
                                    $record->validation_user_id = null;
                                }
                                $record->validated = $newState;
                                $record->save();
                            })
                    ),
            ])
            ->filtersFormWidth(MaxWidth::FiveExtraLarge)
            ->filtersFormColumns(12)
            ->filters([
                SelectFilter::make('supplier_id')
                    ->label('Fornitore')
                    // ->multiple()
                    ->searchable()
                    // ->preload()
                    // ->columnSpan(['default' => 'full', 'lg' => 10])
                    // ->columnSpan(['default' => 'full', 'lg' => 8])                         // ex 10: lascia spazio al filtro dei pagamenti anticipati
                    ->columnSpan(['default' => 'full', 'lg' => 10])                        // di nuovo 10: il filtro dei pagamenti anticipati è dopo 'Ritenuta d'acconto'
                    ->options(function () {
                        // $suppliers = Supplier::select('suppliers.id', 'suppliers.denomination')
                        //     ->join('passive_invoices', 'suppliers.id', '=', 'passive_invoices.supplier_id')
                        //     ->distinct()
                        //     ->get()
                        //     ->pluck('denomination', 'id')
                        //     ->toArray();
                        // fornitori che hanno pagamenti (anche anticipati) nell'azienda di sessione
                        $suppliers = Supplier::select('suppliers.id', 'suppliers.denomination')
                            ->join('passive_payments', 'suppliers.id', '=', 'passive_payments.supplier_id')
                            ->where('passive_payments.company_id', Filament::getTenant()->id)
                            ->distinct()
                            ->orderBy('suppliers.denomination')
                            ->get()
                            ->pluck('denomination', 'id')
                            ->toArray();
                        return $suppliers;
                    })
                    ->query(function (Builder $query, array $data): Builder {
                        if (!isset($data['value'])) {
                            return $query;
                        }
                        // return $query->whereHas('passiveInvoice', function (Builder $innerQuery) use ($data) {
                        //     $innerQuery->where('supplier_id', $data['value']);
                        // });
                        return $query->where('passive_payments.supplier_id', $data['value']);  // il fornitore è sul pagamento
                    })
                    ->getOptionLabelUsing(fn ($record) => $record?->description),
                // filtro 'Anticipati' spostato dopo 'Ritenuta d'acconto'
                SelectFilter::make('validated')
                    ->label('Validati')
                    ->options([
                        'si' => 'Sì',
                        'no' => 'No',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (!isset($data['value'])) {
                            return $query;
                        }
                        return $query->when($data['value'] === 'si', fn ($q) => $q->where('validated', true))
                                    ->when($data['value'] === 'no', fn ($q) => $q->where('validated', false));
                    })
                    ->columnSpan(['default' => 'full', 'lg' => 2])
                    ->preload(),
                SelectFilter::make('select_doc_type')
                    ->label('Seleziona tipo documento')
                    // Definisco le opzioni prendendole da DocType
                    ->options(function () {
                        return DocType::orderBy('doc_group_id')->pluck('description', 'name')->toArray();
                    })
                    ->columnSpan(['default' => 'full', 'lg' => 6])
                    ->multiple()
                    ->searchable()
                    ->preload()
                    // Specifico noi come filtrare la query principale
                    ->query(function (Builder $query, array $data): Builder {
                        if (empty($data['values'])) {
                            return $query;
                        }
                        // Entro nella relazione passiveInvoice e filtro sulla sua colonna doc_type
                        return $query->whereHas('passiveInvoice', function (Builder $innerQuery) use ($data) {
                            $innerQuery->whereIn('doc_type', $data['values']);
                        });
                    }),
                SelectFilter::make('exclude_doc_type')
                    ->label('Escludi tipo documento')
                    // Definisco le opzioni prendendole da DocType
                    ->options(function () {
                        return DocType::orderBy('doc_group_id')->pluck('description', 'name')->toArray();
                    })
                    ->columnSpan(['default' => 'full', 'lg' => 6])
                    ->multiple()
                    ->searchable()
                    ->preload()
                    // Specifico noi come filtrare la query principale
                    ->query(function (Builder $query, array $data): Builder {
                        if (empty($data['values'])) {
                            return $query;
                        }
                        // Entro nella relazione passiveInvoice e filtro sulla sua colonna doc_type
                        // return $query->whereHas('passiveInvoice', function (Builder $innerQuery) use ($data) {
                        //     $innerQuery->whereNotIn('doc_type', $data['values']);
                        // });
                        // i pagamenti anticipati non hanno un tipo documento da escludere: restano visibili
                        return $query->where(fn (Builder $q) => $q
                            ->advance()
                            ->orWhereHas('passiveInvoice', function (Builder $innerQuery) use ($data) {
                                $innerQuery->whereNotIn('doc_type', $data['values']);
                            }));
                    }),
                Filter::make('invoice_date_range')                          // filtro per data della fattura [Ticket 293]
                    ->columns(2)
                    ->form([
                        DatePicker::make('invoice_from_date')
                            ->label('Data fattura da')
                            ->extraInputAttributes(['class' => 'text-center'])
                            ->live(debounce: 1000)                          // serve ad attivare afterStateUpdated
                            ->afterStateUpdated(function ($state, Set $set) {
                                if ($state) {
                                    $set('invoice_to_date', $state);
                                }
                            })
                            ->columnSpan(1),
                        DatePicker::make('invoice_to_date')
                            ->label('Data fattura a')
                            ->extraInputAttributes(['class' => 'text-center'])
                            ->columnSpan(1),
                    ])
                    ->columnSpan(['default' => 'full', 'lg' => 6])
                    ->query(function (Builder $query, array $data) {
                        // la data è quella della fattura passiva collegata al pagamento
                        if (! empty($data['invoice_from_date'])) {
                            $query->whereHas('passiveInvoice', fn (Builder $inner) => $inner->whereDate('invoice_date', '>=', $data['invoice_from_date']));
                        }
                        if (! empty($data['invoice_to_date'])) {
                            $query->whereHas('passiveInvoice', fn (Builder $inner) => $inner->whereDate('invoice_date', '<=', $data['invoice_to_date']));
                        }
                    })
                    ->indicateUsing(function (array $data): ?string {
                        if ($data['invoice_from_date'] && $data['invoice_to_date']) {
                            return "Data fattura dal " . Carbon::parse($data['invoice_from_date'])->format('d/m/Y') . " al " . Carbon::parse($data['invoice_to_date'])->format('d/m/Y');
                        }
                        if ($data['invoice_from_date']) {
                            return "Data fattura dal " . Carbon::parse($data['invoice_from_date'])->format('d/m/Y');
                        }
                        if ($data['invoice_to_date']) {
                            return "Data fattura al " . Carbon::parse($data['invoice_to_date'])->format('d/m/Y');
                        }
                        return null;
                    }),
                Filter::make('payment_date_range')
                    ->columns(2)
                    ->form([
                        DatePicker::make('payment_from_date')
                            ->label('Data pagamento da')
                            ->extraInputAttributes(['class' => 'text-center'])
                            ->default(now()->year . '-01-01')
                            ->live(debounce: 1000) // <--- Fondamentale per attivare afterStateUpdated
                            ->afterStateUpdated(function ($state, Set $set) {
                                if ($state) {
                                    $set('payment_to_date', $state);
                                }
                            })
                            ->columnSpan(1),
                        DatePicker::make('payment_to_date')
                            ->label('Data pagamento a')
                            ->extraInputAttributes(['class' => 'text-center'])
                            ->default(now()->year . '-12-31')
                            ->columnSpan(1),
                    ])
                    ->columnSpan(['default' => 'full', 'lg' => 6])
                    ->query(function (Builder $query, array $data) {
                        if (! empty($data['payment_from_date'])) {
                            $query->whereDate('payment_date', '>=', $data['payment_from_date']);
                        }
                        if (! empty($data['payment_to_date'])) {
                            $query->whereDate('payment_date', '<=', $data['payment_to_date']);
                        }
                    })
                    ->indicateUsing(function (array $data): ?string {
                        if ($data['payment_from_date'] && $data['payment_to_date']) {
                            return "Data pagamento dal " . Carbon::parse($data['payment_from_date'])->format('d/m/Y') . " al " . Carbon::parse($data['payment_to_date'])->format('d/m/Y');
                        }
                        if ($data['payment_from_date']) {
                            return "Data pagamento dal " . Carbon::parse($data['payment_from_date'])->format('d/m/Y');
                        }
                        if ($data['payment_to_date']) {
                            return "Data pagamento al " . Carbon::parse($data['payment_to_date'])->format('d/m/Y');
                        }
                        return null;
                    }),
                Filter::make('registration_date_range')
                    ->columns(2)
                    ->form([
                        DatePicker::make('registration_from_date')
                            ->label('Data registrazione da')
                            ->extraInputAttributes(['class' => 'text-center'])
                            ->columnSpan(1),
                        DatePicker::make('registration_to_date')
                            ->label('Data registrazione a')
                            ->extraInputAttributes(['class' => 'text-center'])
                            ->columnSpan(1),
                    ])
                    ->columnSpan(['default' => 'full', 'lg' => 6])
                    ->query(function (Builder $query, array $data) {
                        if (! empty($data['registration_from_date'])) {
                            $query->whereDate('registration_date', '>=', $data['registration_from_date']);
                        }
                        if (! empty($data['registration_to_date'])) {
                            $query->whereDate('registration_date', '<=', $data['registration_to_date']);
                        }
                    })
                    ->indicateUsing(function (array $data): ?string {
                        if ($data['registration_from_date'] && $data['registration_to_date']) {
                            return "Data registrazione dal " . Carbon::parse($data['registration_from_date'])->format('d/m/Y') . " al " . Carbon::parse($data['registration_to_date'])->format('d/m/Y');
                        }
                        if ($data['registration_from_date']) {
                            return "Data registrazione dal " . Carbon::parse($data['registration_from_date'])->format('d/m/Y');
                        }
                        if ($data['registration_to_date']) {
                            return "Data registrazione al " . Carbon::parse($data['registration_to_date'])->format('d/m/Y');
                        }
                        return null;
                    }),
                SelectFilter::make('withholdings')
                    ->label('Ritenuta d\'acconto')
                    ->options([
                        'yes' => 'Con ritenuta',
                        'no' => 'Senza ritenuta',
                    ])
                    // ->columnSpan(['default' => 'full', 'lg' => 2])
                    ->columnSpan(['default' => 'full', 'lg' => 3])                         // ex 2: completa la riga di Registrazione con il filtro dei pagamenti anticipati
                    ->query(function (Builder $query, array $data): Builder {
                        if (! isset($data['value'])) {
                            return $query;
                        }
                        // Entro nella relazione passiveInvoice e applico gli scope della fattura
                        return $query->when($data['value'] === 'yes', fn ($q) => $q->whereHas('passiveInvoice', fn (Builder $inner) => $inner->withholdings()))
                                    ->when($data['value'] === 'no', fn ($q) => $q->whereHas('passiveInvoice', fn (Builder $inner) => $inner->withoutWithholdings()));
                    }),
                SelectFilter::make('advance')                                       // spostato qui dalla riga del fornitore
                    ->label('Anticipati')
                    ->options([
                        'si' => 'Sì',
                        'no' => 'No',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (!isset($data['value'])) {
                            return $query;
                        }
                        // pagamenti anticipati: registrati senza fattura, in attesa di essere collegati
                        return $query->when($data['value'] === 'si', fn ($q) => $q->advance())
                                    ->when($data['value'] === 'no', fn ($q) => $q->whereNotNull('passive_payments.passive_invoice_id'));
                    })
                    // ->columnSpan(['default' => 'full', 'lg' => 2]),
                    ->columnSpan(['default' => 'full', 'lg' => 3]),                        // Registrazione 6 + Ritenuta 3 + Anticipati 3

                SelectFilter::make('payment_type')
                    ->label('Metodo di pagamento')
                    ->options(
                        collect(PaymentType::cases())
                            ->sortBy(fn (PaymentType $type) => $type->getLabel(), SORT_NATURAL | SORT_FLAG_CASE)     // ordine alfabetico, ex getOrder() [Ticket 307]
                            ->mapWithKeys(fn (PaymentType $type) => [
                                $type->getCode() => $type->getLabel()                        // sui pagamenti passivi è salvato il codice
                            ])
                            ->toArray()
                    )
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['value'] ?? null)) {
                            return $query;
                        }
                        return $query->where('passive_payments.payment_type', $data['value']);
                    })
                    // ->columnSpan(['default' => 'full', 'lg' => 4]),        // ex 5: completa la riga di Registrazione e Ritenuta [Ticket 293]
                    ->columnSpan(['default' => 'full', 'lg' => 4]),        // ora sulla riga del Conto (4 + 8)

                // spostato in fondo su tutta la riga dopo l'aggiunta del filtro data fattura [Ticket 293]
                SelectFilter::make('bank_account_id')
                    ->label('Conto')
                    ->relationship(
                        name: 'bankAccount',
                        titleAttribute: 'name',
                        modifyQueryUsing: fn (Builder $query) =>
                        $query->where('company_id',Filament::getTenant()->id)->orderBy('position', 'asc')
                    )
                    ->getOptionLabelFromRecordUsing(
                        fn (Model $record) => "{$record->name} {$record->iban}"
                    )
                    // ->columnSpan(['default' => 'full', 'lg' => 12]),       // ex 5 [Ticket 293]
                    ->columnSpan(['default' => 'full', 'lg' => 8]),        // accanto al Metodo di pagamento (4 + 8)
            ])
            ->deferFilters()                                    // i filtri si applicano solo cliccando il pulsante
            ->filtersApplyAction(
                fn (Tables\Actions\Action $action) => $action
                    ->label('Applica filtri')
                    ->icon('heroicon-m-magnifying-glass')
                    // allineo il pulsante a destra del pannello dei filtri
                    ->extraAttributes(['style' => 'display: flex; width: fit-content; margin-inline-start: auto;']),
            )
            ->persistFiltersInSession()
            ->actions([
                Tables\Actions\ViewAction::make(),
                // Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        // ->visible(fn (): bool => Auth::user()->isManager()),
                        ->visible(fn (): bool => Auth::user()->isManager())
                        ->before(fn (\Illuminate\Support\Collection $records, Tables\Actions\DeleteBulkAction $action) => \App\Services\RecordLocks::cancelBulkIfLocked($records, $action)),   // non elimina pagamenti bloccati (o con la fattura in modifica da altri) [Ticket 333]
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
            'index' => Pages\ListPassivePayments::route('/'),
            'create' => Pages\CreatePassivePayment::route('/create'),
            'edit' => Pages\EditPassivePayment::route('/{record}/edit'),
            'view' => Pages\ViewPassivePayment::route('/{record}'),
        ];
    }

    /**
     * Campo dell'allegato del pagamento, usato qui e nella scheda Pagamenti della fattura passiva [Ticket 295].
     * $resolveContext restituisce [fornitore, fattura, data pagamento] per cartella e nome del file; di default li prende dal form.
     * L'allegato si può aggiungere anche a un pagamento validato; rimuoverlo o sostituirlo solo finché non è validato.
     */
    public static function attachmentUpload(?\Closure $resolveContext = null): Forms\Components\FileUpload
    {
        $resolveContext ??= fn (Forms\Get $get): array => [$get('supplier_id'), $get('passive_invoice_id'), $get('payment_date')];

        return Forms\Components\FileUpload::make('attachment_path')
            ->label('Allegato')
            ->disk(fn () => config('filesystems.default'))                         // lo stesso disco del link per aprirlo e della cancellazione
            ->acceptedFileTypes(['application/pdf', 'image/*'])
            ->live()
            // niente (x): la rimozione chiede sempre conferma, come negli allegati delle polizze
            ->deletable(false)
            ->hintAction(
                ConfirmedFileRemoval::action('attachment_path', 'allegato')
                    ->visible(fn (Forms\Get $get, Forms\Components\FileUpload $component, ?Model $record): bool => filled($get('attachment_path')) && !$component->isDisabled() && !$record?->validated)
            )
            ->directory(fn (Forms\Components\FileUpload $component): string => PassivePayment::attachmentDirectory($component->evaluate($resolveContext)[0]))
            ->getUploadedFileNameForStorageUsing(function ($file, Forms\Components\FileUpload $component) use ($resolveContext): string {
                [$supplierId, $invoiceId, $paymentDate] = $component->evaluate($resolveContext);
                return PassivePayment::attachmentFileName($supplierId, $invoiceId, $paymentDate, $file->getClientOriginalExtension());
            })
            // pagamento validato con l'allegato già salvato: non si sostituisce più
            ->disabled(fn (?Model $record): bool => (bool) $record?->validated && filled($record?->attachment_path))
            ->columnSpan(6)
            ->extraAttributes(['class' => 'file-upload-with-preview']);
    }

    /**
     * Allegato, pulsante per aprirlo e riempitivo della riga (6 + 2 + 4) [Ticket 295]
     */
    public static function attachmentComponents(?\Closure $resolveContext = null): array
    {
        return [
            static::attachmentUpload($resolveContext),
            Forms\Components\Actions::make([
                Forms\Components\Actions\Action::make('view_attachment')
                    ->label('Allegato')
                    ->tooltip('Visualizza allegato')
                    ->icon('heroicon-o-eye')
                    ->url(fn (?Model $record): ?string => $record?->attachment_path ? Storage::temporaryUrl($record->attachment_path, now()->addMinutes(1)) : null)
                    ->openUrlInNewTab()
                    ->hidden(fn (?Model $record): bool => blank($record?->attachment_path)),
            ])
                ->verticallyAlignCenter()
                ->columnSpan(2),
            Forms\Components\Placeholder::make('attachment_spacer')
                ->label('')
                ->columnSpan(4),
        ];
    }

    /**
     * Colonna con la graffetta: apre l'allegato del pagamento, se c'è [Ticket 295]
     */
    public static function attachmentColumn(): Tables\Columns\IconColumn
    {
        return Tables\Columns\IconColumn::make('attachment_path')
            ->label('Allegato')
            ->icon(fn (?string $state): ?string => filled($state) ? 'heroicon-o-paper-clip' : null)
            ->tooltip(fn (?string $state): ?string => filled($state) ? 'Apri allegato' : null)
            ->url(fn (PassivePayment $record): ?string => $record->attachment_path ? Storage::temporaryUrl($record->attachment_path, now()->addMinutes(5)) : null)
            ->openUrlInNewTab()
            ->alignCenter()
            ->toggleable();
    }

    protected static function getPassiveInvoiceLabel(PassiveInvoice $record): string
    {
        $supplierName = $record->supplier?->denomination ?? 'Fornitore sconosciuto';
        $date = $record->invoice_date ? $record->invoice_date->format('d/m/Y') : 'Data N.D.';
        $total = number_format($record->total, 2, ',', '.') . '€';
        $number = $record->number ?? 'S.N.';

        $residuo = $record->residual;
        $add = ($residuo > 0 && ($record->total_payment > 0 || $record->total_note > 0))
            ? " [" . number_format($residuo, 2, ",", ".") . "€]"
            : '';

        $type = $record->docType->docGroup->name;
        $label = '';
        switch($type){
            case 'Preavvisi di fattura':
                $label = 'PF';
                break;
            case 'Fatture':
                $label = 'FT';
                break;
            case 'Note di variazione':
                $label = 'NV';
                break;
            case 'Autofatture':
                $label = 'AF';
                break;
        }

        return "{$supplierName} - {$label} {$number} del {$date} - Tot: {$total}" . $add;
    }
}
