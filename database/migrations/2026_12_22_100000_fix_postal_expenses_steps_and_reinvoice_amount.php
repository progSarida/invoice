<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Correzione dati delle spese di notifica (postal_expenses), allineata alle modifiche di
 * PostalExpense (avanzamento dei passaggi con reinvoiceReached()) e Invoice::syncPostalExpensesReinvoice():
 *
 * 1. spese senza tipo rifatturazione: tipo e flag ripresi dal contratto, come fa l'hook 'creating';
 * 2. spese già collegate alla fattura in cui il salvataggio della sezione spese ha segnato la registrazione
 *    al posto delle spese: utente e data spostati sul passaggio delle spese (deve precedere il punto 3);
 * 3. registrazione segnata prima che la spesa arrivasse alla rifatturazione (pagamento non segnato,
 *    rifatturazione non segnata o contratto senza rifatturazione): tolta, viene risegnata al salvataggio;
 * 4. rifatturazione segnata su contratti senza rifatturazione e senza fattura collegata: tolta;
 * 5. numero, data e importo di rifatturazione riallineati alla fattura collegata: l'importo è il
 *    totale finale della fattura, uguale per tutte le spese collegate alla stessa fattura.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            // 1) tipo rifatturazione mancante -> dal contratto
            DB::statement("
                UPDATE postal_expenses pe
                JOIN new_contracts nc ON nc.id = pe.new_contract_id
                SET pe.reinvoice_type = nc.reinvoice_type,
                    pe.reinvoice      = nc.reinvoice
                WHERE pe.reinvoice_type IS NULL
                  AND nc.reinvoice_type IS NOT NULL
            ");

            // 2) registrazione segnata al posto delle spese (modalità Stampatore, fattura passiva indicata, pagamento non segnato)
            DB::statement("
                UPDATE postal_expenses pe
                JOIN shipment_types st ON st.id = pe.shipment_type_id
                SET pe.expense_insert_user_id = pe.reinvoice_registration_user_id,
                    pe.expense_insert_date    = pe.reinvoice_registration_date
                WHERE pe.notify_type = 'spedizione'
                  AND LOWER(st.name) LIKE '%stampatore%'
                  AND pe.notify_insert_user_id IS NOT NULL
                  AND pe.passive_invoice_id IS NOT NULL
                  AND pe.expense_insert_user_id IS NULL
                  AND pe.payment_insert_user_id IS NULL
                  AND pe.reinvoice_registration_user_id IS NOT NULL
            ");

            // 3) registrazione segnata prima della rifatturazione o su contratto senza rifatturazione
            DB::statement("
                UPDATE postal_expenses
                SET reinvoice_registration_user_id = NULL,
                    reinvoice_registration_date    = NULL
                WHERE reinvoice_registration_user_id IS NOT NULL
                  AND (payment_insert_user_id IS NULL
                       OR reinvoice_insert_user_id IS NULL
                       OR reinvoice_type IS NULL
                       OR reinvoice_type <> 'full')
            ");

            // 4) rifatturazione segnata su contratti senza rifatturazione e senza fattura collegata
            DB::statement("
                UPDATE postal_expenses
                SET reinvoice_insert_user_id = NULL,
                    reinvoice_insert_date    = NULL
                WHERE reinvoice_insert_user_id IS NOT NULL
                  AND reinvoice_id IS NULL
                  AND (reinvoice_type IS NULL OR reinvoice_type <> 'full')
            ");

            // 5) dati di rifatturazione = dati della fattura collegata (importo = totale finale della fattura)
            DB::statement("
                UPDATE postal_expenses pe
                JOIN invoices i ON i.id = pe.reinvoice_id
                SET pe.reinvoice_number = i.number,
                    pe.reinvoice_date   = i.invoice_date,
                    pe.reinvoice_amount = i.total
            ");
        });
    }

    public function down(): void
    {
        // correzione dati: i valori precedenti erano incoerenti con la procedura e non vengono ripristinati
    }
};
