<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Correzione dati [Ticket 314]: riallinea il totale note (total_note) delle fatture passive
 * alle note di variazione collegate (note di credito meno note di debito, come
 * PassiveInvoice::getNotesTotal()). Alcune note collegate dopo la creazione non avevano
 * aggiornato la fattura, che risultava così non pagata pur essendo stornata.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::select("
            SELECT p.id, p.total_note,
                COALESCE((SELECT SUM(n.total) FROM passive_invoices n WHERE n.parent_id = p.id AND n.doc_type = 'TD04'), 0)
              - COALESCE((SELECT SUM(n.total) FROM passive_invoices n WHERE n.parent_id = p.id AND n.doc_type = 'TD05'), 0) AS notes_total
            FROM passive_invoices p
        ");

        foreach ($rows as $row) {
            if (abs((float) $row->total_note - (float) $row->notes_total) > 0.005) {
                // aggiornamento diretto, senza passare dal modello (e dai suoi eventi)
                DB::table('passive_invoices')->where('id', $row->id)->update(['total_note' => $row->notes_total]);
            }
        }
    }

    public function down(): void
    {
        // correzione dati: i valori precedenti erano errati, non vengono ripristinati
    }
};
