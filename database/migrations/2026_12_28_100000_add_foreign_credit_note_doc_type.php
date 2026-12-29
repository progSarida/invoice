<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nuovo tipo documento interno 0002 per le note di credito dei fornitori esteri,
 * che come le fatture estere (0000) richiedono l'integrazione/autofattura (TD17/TD18/TD19
 * con importi negativi). Sta nel gruppo "Fatture" come il 0000: gli importi si registrano
 * negativi [Ticket 334]
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('doc_types')->where('name', '0002')->exists()) {
            return;
        }

        $groupId = DB::table('doc_groups')->where('name', 'Fatture')->value('id');

        DB::table('doc_types')->insert([
            'doc_group_id' => $groupId,
            'name' => '0002',
            'description' => 'Nota di credito estera-necessita autofattura',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('doc_types')->where('name', '0002')->delete();
    }
};
