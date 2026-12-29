<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Lo svincolo non è più uno stato di pagamento ma la casella 'Svincolata' del rinnovo, ricavata dalla data di
 * svincolo [Ticket 229]. Allinea i dati:
 * - le righe fittizie create per registrare lo svincolo (stato Svincolata, inizio = scadenza, senza premio)
 *   passano data e attestazione di svincolo al rinnovo precedente della stessa polizza e vengono eliminate
 *   (in invoice: le due polizze del Comune di Torriglia);
 * - gli stati non più selezionabili (Svincolata, In scadenza, Scaduta) diventano Pagata se c'è la data di
 *   pagamento, altrimenti Da pagare.
 */
return new class extends Migration
{
    public function up(): void
    {
        $fictitiousDetails = DB::table('bail_details')
            ->where('bail_status', 'released')
            ->whereColumn('bill_start', 'bill_deadline')
            ->where(fn ($query) => $query->whereNull('premium')->orWhere('premium', 0))
            ->get();

        foreach ($fictitiousDetails as $fictitious) {
            $renewal = DB::table('bail_details')
                ->where('bail_id', $fictitious->bail_id)
                ->where('id', '!=', $fictitious->id)
                ->where('bill_start', '<', $fictitious->bill_start)
                ->whereNull('release_date')
                ->orderByDesc('bill_start')
                ->first();

            if (! $renewal) {
                Log::warning("[Ticket 229] Svincolo del rinnovo {$fictitious->id} (polizza {$fictitious->bail_id}) lasciato com'è: nessun rinnovo precedente a cui spostarlo");
                continue;
            }

            DB::table('bail_details')->where('id', $renewal->id)->update([
                'release_date' => $fictitious->release_date,
                'release_path' => $fictitious->release_path,
                'updated_at' => now(),
            ]);
            // i record della sezione Allegati seguono lo svincolo; quelli della quietanza della riga fittizia non servono più
            DB::table('attachments')->where('attachment_type', 'bail_release')->where('element_id', $fictitious->id)->update(['element_id' => $renewal->id]);
            DB::table('attachments')->where('attachment_type', 'bail_detail')->where('element_id', $fictitious->id)->delete();
            DB::table('bail_details')->where('id', $fictitious->id)->delete();

            Log::info("[Ticket 229] Svincolo spostato dalla riga fittizia {$fictitious->id} al rinnovo {$renewal->id} (polizza {$fictitious->bail_id}); riga fittizia eliminata");
        }

        $obsoleteStatuses = ['released', 'expiring', 'expired'];
        $payed = DB::table('bail_details')->whereIn('bail_status', $obsoleteStatuses)->whereNotNull('pay_date')->update(['bail_status' => 'payed']);
        $toPay = DB::table('bail_details')->whereIn('bail_status', $obsoleteStatuses)->update(['bail_status' => 'to_pay']);

        Log::info("[Ticket 229] Stati non più selezionabili: {$payed} rinnovi diventati Pagata, {$toPay} Da pagare");
    }

    public function down(): void
    {
        // non reversibile: le righe fittizie eliminate e gli stati precedenti non sono ricostruibili
        // (i dettagli dell'operazione sono nel log)
    }
};
