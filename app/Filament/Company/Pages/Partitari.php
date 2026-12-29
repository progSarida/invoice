<?php

namespace App\Filament\Company\Pages;

use App\Filament\Company\Resources\ClientResource;
use App\Filament\Company\Resources\SupplierResource;
use App\Models\Client;
use App\Models\DocType;
use App\Models\PassiveInvoice;
use App\Models\Supplier;
use App\Services\Ledger\ClientLedger;
use App\Services\Ledger\SupplierLedger;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Pages\Page;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\MaxWidth;
use Illuminate\Database\Eloquent\Model;

/**
 * Partitari [Ticket 302]: stampa dei partitari clienti e fornitori da un'unica pagina in Generale,
 * con due schede larghe metà pagina. Ogni scheda ha il modulo che prima era nella finestra 'Partitario'
 * del suo elenco (stessi campi e stessi valori iniziali) e il suo pulsante Stampa; i valori restano
 * passando da una scheda all'altra. Calcolo e stampa sono in App\Services\Ledger.
 * Ogni scheda si vede solo a chi può vedere l'elenco clienti o fornitori.
 */
class Partitari extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'tabler-report-search';

    protected static ?string $navigationGroup = 'Generale';

    protected static ?string $navigationLabel = 'Partitari';

    protected static ?string $title = 'Partitari';

    protected static ?string $slug = 'partitari';

    protected static string $view = 'filament.company.pages.partitari';

    public ?array $clientData = [];

    public ?array $supplierData = [];

    public string $activeTab = 'clients';                                                                  // scheda aperta: clients o suppliers

    public static function canAccess(): bool
    {
        return static::canClients() || static::canSuppliers();
    }

    public static function canClients(): bool
    {
        return ClientResource::canViewAny();
    }

    public static function canSuppliers(): bool
    {
        return SupplierResource::canViewAny();
    }

    public function mount(): void
    {
        $this->activeTab = static::canClients() ? 'clients' : 'suppliers';                               // senza accesso ai clienti si apre Fornitori

        $this->clientForm->fill();
        $this->supplierForm->fill();
    }

    public function getMaxContentWidth(): MaxWidth|string|null
    {
        return MaxWidth::Full;
    }

    protected function getForms(): array
    {
        return [
            'clientForm',
            'supplierForm',
        ];
    }

    /**
     * Modulo del partitario clienti: quello dell'azione 'Partitario' di ListClients
     */
    public function clientForm(Form $form): Form
    {
        return $form
            ->statePath('clientData')
            ->schema([
                Grid::make(12)
                    ->schema([
                        Select::make('client_id')
                            ->label('Cliente')
                            ->placeholder('Tutti')
                            ->multiple()
                            ->columnSpan(6)
                            ->getSearchResultsUsing(function (string $search) {
                                // Rimuovi spazi multipli e trim
                                $search = trim(preg_replace('/\s+/', ' ', $search));

                                $query = Client::query();

                                // Cerca separatori (spazio, virgola, slash, trattino)
                                $parts = preg_split('/[\s,\/\-]+/', $search, -1, PREG_SPLIT_NO_EMPTY);

                                if (count($parts) >= 2) {
                                    // Cerca ogni "parte" all'interno del campo denomination
                                    $query->where(function ($q) use ($parts) {
                                        foreach ($parts as $part) {
                                            $q->where('denomination', 'LIKE', "%{$part}%");
                                        }
                                    });
                                } elseif (count($parts) === 1) {
                                    $value = $parts[0];
                                    $query->where(function ($q) use ($value) {
                                        $q->where('denomination', 'LIKE', "%{$value}%");
                                    });
                                }

                                // Esegui la query e mappatura
                                return $query
                                    ->orderBy('denomination', 'asc')
                                    ->limit(50)
                                    ->get()
                                    ->mapWithKeys(fn ($record) => [$record->id => $record->denomination ?? 'N/A'])
                                    ->toArray();
                            })
                            ->getOptionLabelUsing(fn (?int $value) => $value ? Client::find($value)?->denomination : null)
                            ->getOptionLabelsUsing(function (array $values) {                                 // etichette dei clienti selezionati (select multipla)
                                return Client::whereIn('id', $values)->pluck('denomination', 'id')->toArray();
                            })
                            ->getOptionLabelFromRecordUsing(fn (Model $record) => $record->denomination)
                            ->live()
                            ->searchable('denomination')
                            ->preload()
                            ->optionsLimit(5),
                        DatePicker::make('from_date')
                            ->label('Da data')
                            ->extraInputAttributes(['class' => 'text-center'])
                            ->default('1901-01-01')
                            ->columnSpan(3),
                        DatePicker::make('to_date')
                            ->label('A data')
                            ->extraInputAttributes(['class' => 'text-center'])
                            ->default(now()->subYear()->endOfYear()->toDateString())
                            ->columnSpan(3),
                        Radio::make('type')
                            ->label('Partitario per')
                            ->options([
                                'accrual' => 'Competenza',
                                'year' => 'Esercizio',
                            ])
                            ->live()
                            ->default('accrual')
                            ->inline()
                            ->columnSpan(5)
                            // Quando cambia il tipo, aggiorniamo dinamicamente la selezione di docTypes
                            ->afterStateUpdated(function ($state, callable $set) {
                                $names = $state === 'accrual' ? ['TD00', 'TD04', 'TD05'] : ['TD00'];

                                $defaultDocTypes = Filament::getTenant()
                                    ->docTypes()
                                    ->whereNotIn('name', $names)
                                    ->pluck('name')
                                    ->toArray();

                                $set('docTypes', $defaultDocTypes);
                            }),
                        Checkbox::make('prec_residue')
                            ->label('Con residuo precedente')
                            ->columnSpan(4)
                            ->default(true),
                        Section::make('Documenti da inserire')
                            ->description(fn ($get) => $get('type') === 'accrual' ? 'Le note di credito e di debito non sono selezionabili perchè saranno recuperate anche al di fuori del periodo indicato a partire dalle fatture' : '')
                            ->columns(24)
                            ->collapsed()
                            ->schema([
                                CheckboxList::make('docTypes')
                                    ->label('')
                                    ->required()
                                    ->options(fn () => Filament::getTenant()->docTypes()->pluck('description', 'name')->toArray())
                                    ->columns(2)
                                    ->disableOptionWhen(fn (string $value, $get): bool => $get('type') === 'accrual' && in_array($value, ['TD04', 'TD05']))   // in competenza le note arrivano dalle fatture
                                    ->dehydrated(true)
                                    ->columnSpan(['sm' => 'full', 'md' => 24])
                                    ->default(function ($get) {
                                        $names = $get('type') === 'accrual' ? ['TD00', 'TD04', 'TD05'] : ['TD00'];
                                        return Filament::getTenant()->docTypes()->whereNotIn('name', $names)->pluck('name')->toArray();
                                    })
                                    ->gridDirection('row'),
                            ])
                            ->columnSpanFull(),
                        Placeholder::make('last')
                            ->label('')
                            ->columnSpan(9),
                        Select::make('output_format')
                            ->label('Formato di output')
                            ->options([
                                'pdf' => 'PDF',
                                'excel' => 'Excel',
                            ])
                            ->default('pdf')
                            ->columnSpan(3),
                    ]),
            ]);
    }

    /**
     * Modulo del partitario fornitori: quello dell'azione 'Partitario' di ListSuppliers
     */
    public function supplierForm(Form $form): Form
    {
        return $form
            ->statePath('supplierData')
            ->schema([
                Grid::make(12)
                    ->schema([
                        Select::make('supplier_id')
                            ->label('Fornitore')
                            ->placeholder('Tutti')
                            ->columnSpan(6)
                            ->getSearchResultsUsing(function (string $search) {
                                // Rimuovi spazi multipli e trim
                                $search = trim(preg_replace('/\s+/', ' ', $search));

                                $query = Supplier::query();

                                // Cerca separatori (spazio, virgola, slash, trattino)
                                $parts = preg_split('/[\s,\/\-]+/', $search, -1, PREG_SPLIT_NO_EMPTY);

                                if (count($parts) >= 2) {
                                    // Cerca ogni "parte" all'interno del campo denomination
                                    $query->where(function ($q) use ($parts) {
                                        foreach ($parts as $part) {
                                            $q->where('denomination', 'LIKE', "%{$part}%");
                                        }
                                    });
                                } elseif (count($parts) === 1) {
                                    $value = $parts[0];
                                    $query->where(function ($q) use ($value) {
                                        $q->where('denomination', 'LIKE', "%{$value}%");
                                    });
                                }

                                // Esegui la query e mappatura
                                return $query
                                    ->orderBy('denomination', 'asc')
                                    ->limit(50)
                                    ->get()
                                    ->mapWithKeys(fn ($record) => [$record->id => $record->denomination ?? 'N/A'])
                                    ->toArray();
                            })
                            ->getOptionLabelUsing(fn (?int $value) => $value ? Supplier::find($value)?->denomination : null)
                            ->getOptionLabelFromRecordUsing(fn (Model $record) => $record->denomination)
                            ->live()
                            ->searchable('denomination')
                            ->preload()
                            ->optionsLimit(5),
                        DatePicker::make('from_date')
                            ->label('Da data')
                            ->extraInputAttributes(['class' => 'text-center'])
                            ->default(now()->startOfYear())
                            ->columnSpan(3),
                        DatePicker::make('to_date')
                            ->label('A data')
                            ->extraInputAttributes(['class' => 'text-center'])
                            ->default(today())
                            ->columnSpan(3),
                        Radio::make('type')
                            ->label('Partitario per')
                            ->options([
                                'accrual' => 'Competenza',
                                'year' => 'Esercizio',
                            ])
                            ->live()
                            ->default('accrual')
                            ->inline()
                            ->afterStateUpdated(function ($state, callable $set) {
                                $names = PassiveInvoice::distinct()->orderBy('doc_type')->pluck('doc_type')->toArray();
                                $filter = ['TD17', 'TD18', 'TD19'];                                       // INSERIRE DOCUMENTI NON PREVISTI NEL PARTITARIO
                                if ($state === 'accrual') { $filter[] = 'TD04'; }
                                $names = array_values(array_diff($names, $filter));

                                $set('docTypes', DocType::whereIn('name', $names)->pluck('name')->toArray());
                            })
                            ->columnSpan(5),
                        Checkbox::make('prec_residue')
                            ->label('Con residuo precedente')
                            ->columnSpan(4)
                            ->default(true),
                        Checkbox::make('advance_payments')                                          // pagamenti senza fattura collegata
                            ->label('Con pagamenti anticipati')
                            ->columnSpan(3)
                            ->default(false),
                        Section::make('Documenti da inserire')
                            ->columns(24)
                            ->collapsed()
                            ->schema([
                                CheckboxList::make('docTypes')
                                    ->label('')
                                    ->required()
                                    ->options(fn () => DocType::pluck('description', 'name')->toArray())
                                    ->columns(2)
                                    ->dehydrated(true)
                                    ->columnSpan(['sm' => 'full', 'md' => 24])
                                    ->default(function () {
                                        $names = PassiveInvoice::distinct()->orderBy('doc_type')->pluck('doc_type')->toArray();
                                        $filter = ['TD04', 'TD17', 'TD18', 'TD19'];                 // INSERIRE DOCUMENTI NON PREVISTI NEL PARTITARIO
                                        $names = array_values(array_diff($names, $filter));
                                        return DocType::whereIn('name', $names)->pluck('name')->toArray();
                                    })
                                    ->gridDirection('row'),
                            ])
                            ->columnSpanFull(),
                        Placeholder::make('last')
                            ->label('')
                            ->columnSpan(9),
                        Select::make('output_format')
                            ->label('Formato di output')
                            ->options([
                                'pdf' => 'PDF',
                                'excel' => 'Excel',
                            ])
                            ->default('pdf')
                            ->columnSpan(3),
                    ]),
            ]);
    }

    public function printClientsAction(): Action
    {
        return Action::make('printClients')
            ->label('Stampa')
            ->icon('heroicon-o-printer')
            ->tooltip('Stampa partitario clienti')
            ->color(Color::rgb('rgb(255, 0, 0)'))
            ->visible(fn () => static::canClients())
            ->action(fn () => app(ClientLedger::class)->print($this->clientForm->getState()));
    }

    public function printSuppliersAction(): Action
    {
        return Action::make('printSuppliers')
            ->label('Stampa')
            ->icon('heroicon-o-printer')
            ->tooltip('Stampa partitario fornitori')
            ->color(Color::rgb('rgb(255, 0, 0)'))
            ->visible(fn () => static::canSuppliers())
            ->action(fn () => app(SupplierLedger::class)->print($this->supplierForm->getState()));
    }
}
