<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spese di notifica collegate a un preavviso di fattura (TD00) [Ticket 313]:
 * finché il preavviso non è convertito la spesa non è rifatturata, quindi numero e data di rifatturazione
 * restano vuoti (prima riportavano il numero 0 e la data del preavviso). L'importo resta: è quello che verrà rifatturato.
 * Alla conversione in fattura numero e data vengono compilati da Invoice::syncPostalExpensesReinvoice().
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('postal_expenses')
            ->join('invoices', 'invoices.id', '=', 'postal_expenses.reinvoice_id')
            ->join('doc_types', 'doc_types.id', '=', 'invoices.doc_type_id')
            ->where('doc_types.name', 'TD00')
            ->update([
                'postal_expenses.reinvoice_number' => null,
                'postal_expenses.reinvoice_date' => null,
            ]);
    }

    /**
     * Reverse the migrations.
     * (ripristina i valori precedenti: numero e data del preavviso)
     */
    public function down(): void
    {
        DB::table('postal_expenses')
            ->join('invoices', 'invoices.id', '=', 'postal_expenses.reinvoice_id')
            ->join('doc_types', 'doc_types.id', '=', 'invoices.doc_type_id')
            ->where('doc_types.name', 'TD00')
            ->update([
                'postal_expenses.reinvoice_number' => DB::raw('invoices.number'),
                'postal_expenses.reinvoice_date' => DB::raw('invoices.invoice_date'),
            ]);
    }
};
