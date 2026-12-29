<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Menù ad albero [Ticket 301]: popola il menù standard dei due pannelli con la struttura di oggi
 * (stessi gruppi, stesse pagine, stesso ordine), così al rilascio la barra laterale non cambia.
 * Le pagine oggi nascoste (es. quelle dell'Archivio, il cui 'Repertorio' non è nel menù) non vengono inserite:
 * restano tra le 'non collocate' di 'Organizza menù'.
 */
return new class extends Migration
{
    /**
     * Struttura iniziale: chiave stringa = cartella, valore stringa = classe della pagina
     */
    private const MENUS = [
        'company' => [
            'Filament\Pages\Dashboard',
            'Fatturazione attiva' => [
                'App\Filament\Company\Resources\NewInvoiceResource',
                'App\Filament\Company\Resources\NewActivePaymentsResource',
                'App\Filament\Company\Resources\NewContractResource',
                'App\Filament\Company\Resources\ClientResource',
                'App\Filament\Company\Resources\SdiRequestResource',
            ],
            'Fatturazione passiva' => [
                'App\Filament\Company\Resources\PassiveInvoiceResource',
                'App\Filament\Company\Resources\PassivePaymentResource',
                'App\Filament\Company\Resources\PassiveDownloadResource',
                'App\Filament\Company\Resources\DeadlineResource',
                'App\Filament\Company\Resources\SupplierResource',
            ],
            'Prima nota' => [
                'App\Filament\Company\Resources\TransactionResource',
            ],
            'Costi di notifica' => [
                'App\Filament\Company\Resources\PostalExpenseResource',
            ],
            'Polizze' => [
                'App\Filament\Company\Resources\BailResource',
            ],
            'Generale' => [
                'App\Filament\Company\Resources\AttachmentResource',
                'App\Filament\Company\Resources\TemplateResource',
            ],
            'Tabelle' => [
                'App\Filament\Company\Resources\BankAccountResource',
                'App\Filament\Company\Resources\InstrumentResource',
                'App\Filament\Company\Resources\ShipmentTypeResource',
                'App\Filament\Company\Resources\SendTypeResource',
                'App\Filament\Company\Resources\ActTypeResource',
                'App\Filament\Company\Resources\InsuranceResource',
                'App\Filament\Company\Resources\AgencyResource',
                'App\Filament\Company\Resources\PiValidationResource',
                'App\Filament\Company\Resources\ModelTypeResource',
                'App\Filament\Company\Resources\ModelSubTypeResource',
            ],
        ],
        'admin' => [
            'Filament\Pages\Dashboard',
            'Parametri' => [
                'App\Filament\Pages\OrganizeMenu',
            ],
            'Tabelle' => [
                'App\Filament\Resources\UserResource',
                'App\Filament\Resources\CompanyResource',
                'App\Filament\Resources\AccrualTypeResource',
                'App\Filament\Resources\ManageTypeResource',
                'App\Filament\Resources\DocGroupResource',
                'App\Filament\Resources\DocTypeResource',
                'App\Filament\Resources\ReversalMotivationTypeResource',
                'App\Filament\Resources\LimitMotivationTypeResource',
                'App\Filament\Resources\CityResource',
                'App\Filament\Resources\ProvinceResource',
                'App\Filament\Resources\RegionResource',
                'App\Filament\Resources\StateResource',
            ],
            'Filament Shield' => [
                'BezhanSalleh\FilamentShield\Resources\RoleResource',
            ],
        ],
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (self::MENUS as $panel => $nodes) {
            $this->insertNodes($panel, $nodes, null);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('menu_nodes')->whereNull('company_id')->delete();                                         // i nodi interni seguono le cartelle (cascade)
    }

    private function insertNodes(string $panel, array $nodes, ?int $parentId): void
    {
        $order = 0;
        $now = now();

        foreach ($nodes as $key => $value) {
            $order++;

            if (is_array($value)) {                                                                         // cartella con i suoi nodi
                $folderId = DB::table('menu_nodes')->insertGetId([
                    'panel' => $panel,
                    'company_id' => null,
                    'parent_id' => $parentId,
                    'type' => 'folder',
                    'title' => $key,
                    'item' => null,
                    'order' => $order,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->insertNodes($panel, $value, $folderId);

                continue;
            }

            DB::table('menu_nodes')->insert([                                                               // pagina
                'panel' => $panel,
                'company_id' => null,
                'parent_id' => $parentId,
                'type' => 'item',
                'title' => null,
                'item' => $value,
                'order' => $order,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
};
