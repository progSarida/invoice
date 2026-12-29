<?php

use App\Services\MenuTree;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * [Ticket 302] Pagina Partitari nel menù ad albero del pannello aziende: in fondo alla cartella 'Generale',
 * in ogni menù che la ha (quello standard e quelli delle aziende), se non è già collocata.
 */
return new class extends Migration
{
    private const PANEL = 'company';

    private const FOLDER = 'Generale';

    private const ITEM = 'App\Filament\Company\Pages\Partitari';

    public function up(): void
    {
        $folders = DB::table('menu_nodes')
            ->where('panel', self::PANEL)
            ->where('type', 'folder')
            ->where('title', self::FOLDER)
            ->get(['id', 'company_id']);

        foreach ($folders as $folder) {
            $placed = DB::table('menu_nodes')
                ->where('panel', self::PANEL)
                ->where('item', self::ITEM)
                ->when(
                    $folder->company_id,
                    fn ($q) => $q->where('company_id', $folder->company_id),
                    fn ($q) => $q->whereNull('company_id'),
                )
                ->exists();

            if ($placed) {
                continue;
            }

            DB::table('menu_nodes')->insert([
                'panel' => self::PANEL,
                'company_id' => $folder->company_id,
                'parent_id' => $folder->id,
                'type' => 'item',
                'title' => null,
                'item' => self::ITEM,
                'order' => (int) DB::table('menu_nodes')->where('parent_id', $folder->id)->max('order') + 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            MenuTree::forget(self::PANEL, $folder->company_id);                                             // la barra laterale rilegge l'albero
        }
    }

    public function down(): void
    {
        $companyIds = DB::table('menu_nodes')
            ->where('panel', self::PANEL)
            ->where('item', self::ITEM)
            ->pluck('company_id')
            ->unique();

        DB::table('menu_nodes')
            ->where('panel', self::PANEL)
            ->where('item', self::ITEM)
            ->delete();

        foreach ($companyIds as $companyId) {
            MenuTree::forget(self::PANEL, $companyId);
        }
    }
};
