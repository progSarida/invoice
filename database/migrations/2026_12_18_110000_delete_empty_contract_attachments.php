<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Correzione dati [Ticket 309]: elimina gli allegati di tipo contratto senza file (nome "unknown",
 * percorso vuoto), creati salvando un dettaglio contratto senza allegare l'atto. Da ora la riga in
 * attachments viene registrata solo in presenza del file (ContractDetail::saved).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('attachments')
            ->where('attachment_type', 'contract')
            ->where(fn ($query) => $query->whereNull('attachment_path')->orWhere('attachment_path', ''))
            ->delete();
    }

    public function down(): void
    {
        // correzione dati: le righe eliminate non contenevano alcun file, non vengono ripristinate
    }
};
