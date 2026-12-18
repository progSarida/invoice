<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Correzione dati [Ticket 285]: riallinea la data ultimo pagamento (last_payment_date) delle fatture
 * alla data più recente dei pagamenti collegati, oppure la svuota se non ce ne sono. L'eliminazione di
 * un pagamento, l'anticipo della sua data o lo spostamento su un'altra fattura non la ricalcolavano.
 * - fatture passive: tutte, rispetto ai pagamenti (passive_payments);
 * - fatture attive: solo le nuove (flow = 'out'), rispetto alle riscossioni (active_payments); le
 *   fatture storiche hanno la data ultimo pagamento ma non le riscossioni registrate, e restano invariate.
 */
return new class extends Migration
{
    public function up(): void
    {
        $passive = DB::select("
            SELECT i.id, (SELECT MAX(p.payment_date) FROM passive_payments p WHERE p.passive_invoice_id = i.id) AS latest
            FROM passive_invoices i
            WHERE NOT (i.last_payment_date <=> (SELECT MAX(p.payment_date) FROM passive_payments p WHERE p.passive_invoice_id = i.id))
        ");

        foreach ($passive as $row) {
            // aggiornamento diretto, senza passare dal modello (e dai suoi eventi)
            DB::table('passive_invoices')->where('id', $row->id)->update(['last_payment_date' => $row->latest]);
        }

        $active = DB::select("
            SELECT i.id, (SELECT MAX(p.payment_date) FROM active_payments p WHERE p.invoice_id = i.id) AS latest
            FROM invoices i
            WHERE i.flow = 'out'
              AND NOT (i.last_payment_date <=> (SELECT MAX(p.payment_date) FROM active_payments p WHERE p.invoice_id = i.id))
        ");

        foreach ($active as $row) {
            // aggiornamento diretto, senza passare dal modello (e dai suoi eventi)
            DB::table('invoices')->where('id', $row->id)->update(['last_payment_date' => $row->latest]);
        }
    }

    public function down(): void
    {
        // correzione dati: i valori precedenti erano errati, non vengono ripristinati
    }
};
