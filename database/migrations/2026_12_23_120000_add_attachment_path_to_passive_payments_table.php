<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Allegato del pagamento passivo (es. distinta del bonifico, contabile della banca) [Ticket 295]
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('passive_payments', function (Blueprint $table) {
            $table->string('attachment_path')->nullable()->after('note');                       // percorso dell'allegato sul disco predefinito
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('passive_payments', function (Blueprint $table) {
            $table->dropColumn('attachment_path');
        });
    }
};
