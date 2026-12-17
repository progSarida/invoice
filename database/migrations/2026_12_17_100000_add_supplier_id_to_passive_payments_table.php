<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pagamenti anticipati: un pagamento passivo può essere registrato prima che arrivi la fattura.
 * - la fattura diventa facoltativa;
 * - il pagamento è sempre collegato al fornitore (preso dalla fattura se presente, altrimenti indicato a mano).
 *
 * MySQL non consente di cambiare l'obbligatorietà di una colonna usata in una chiave esterna:
 * le chiavi esterne vengono quindi (ri)create dopo aver sistemato le colonne.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('passive_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('supplier_id')->nullable()->after('passive_invoice_id');
        });

        // pagamenti già registrati: eredito il fornitore dalla fattura collegata
        DB::table('passive_payments')
            ->join('passive_invoices', 'passive_invoices.id', '=', 'passive_payments.passive_invoice_id')
            ->update(['passive_payments.supplier_id' => DB::raw('passive_invoices.supplier_id')]);

        Schema::table('passive_payments', function (Blueprint $table) {
            $table->dropForeign(['passive_invoice_id']);
        });

        Schema::table('passive_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('supplier_id')->nullable(false)->change();               // il fornitore è sempre obbligatorio
            $table->unsignedBigInteger('passive_invoice_id')->nullable()->change();             // la fattura è facoltativa (pagamento anticipato)
        });

        Schema::table('passive_payments', function (Blueprint $table) {
            $table->foreign('passive_invoice_id')->references('id')->on('passive_invoices')->cascadeOnUpdate();    // come prima
            $table->foreign('supplier_id')->references('id')->on('suppliers')->cascadeOnUpdate();
        });
    }

    /**
     * Reverse the migrations.
     * (fallisce se esistono pagamenti anticipati ancora senza fattura: vanno prima collegati o eliminati)
     */
    public function down(): void
    {
        Schema::table('passive_payments', function (Blueprint $table) {
            $table->dropForeign(['supplier_id']);
            $table->dropForeign(['passive_invoice_id']);
        });

        Schema::table('passive_payments', function (Blueprint $table) {
            $table->dropColumn('supplier_id');
            $table->unsignedBigInteger('passive_invoice_id')->nullable(false)->change();
        });

        Schema::table('passive_payments', function (Blueprint $table) {
            $table->foreign('passive_invoice_id')->references('id')->on('passive_invoices')->cascadeOnUpdate();
        });
    }
};
