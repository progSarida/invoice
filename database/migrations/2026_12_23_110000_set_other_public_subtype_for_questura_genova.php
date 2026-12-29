<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nuovo sottotipo cliente "Altro" (other_private / other_public) [Ticket 317]:
 * la Questura di Genova era stata inserita come "Provincia" perché per la pubblica amministrazione
 * non c'era un sottotipo adatto; passa ad "Altro (PA)".
 * Il cliente è cercato per denominazione (prima "Questura da Genova", poi corretta in "Questura di genova")
 * e non per id, che potrebbe essere diverso tra gli ambienti.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('clients')
            ->where('type', 'public')
            ->where('subtype', 'province')
            ->where(fn ($query) => $query->where('denomination', 'like', 'Questura di genova')
                ->orWhere('denomination', 'like', 'Questura da genova'))
            ->update(['subtype' => 'other_public']);
    }

    /**
     * Reverse the migrations.
     * (ripristina il sottotipo "Provincia")
     */
    public function down(): void
    {
        DB::table('clients')
            ->where('type', 'public')
            ->where('subtype', 'other_public')
            ->where(fn ($query) => $query->where('denomination', 'like', 'Questura di genova')
                ->orWhere('denomination', 'like', 'Questura da genova'))
            ->update(['subtype' => 'province']);
    }
};
