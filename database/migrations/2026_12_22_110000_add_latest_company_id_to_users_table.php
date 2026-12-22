<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ultima azienda usata da ogni utente [Ticket 236]:
 * all'ingresso nel pannello aziende l'utente viene portato sull'ultima azienda su cui ha lavorato
 * invece che sempre sulla prima; se l'azienda viene eliminata il riferimento si azzera.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('latest_company_id')->nullable()->after('is_admin')
                ->constrained('companies')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('latest_company_id');
        });
    }
};
