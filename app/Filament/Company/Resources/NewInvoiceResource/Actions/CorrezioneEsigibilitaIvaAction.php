<?php

namespace App\Filament\Company\Resources\NewInvoiceResource\Actions;

use App\Enums\PaymentStatus;
use App\Enums\ReversalGroupType;
use App\Enums\SdiStatus;
use App\Filament\Company\Resources\NewInvoiceResource\Pages\ViewNewInvoice;
use App\Models\DocType;
use App\Models\Invoice;
use App\Models\ReversalMotivationType;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * AZIONE TEMPORANEA - correzione esigibilità IVA Gestopark (dicembre 2026)
 *
 * Situazione di partenza:
 *  - fattura n. 002/01/2026 emessa per errore in split payment (riepilogo IVA 'S'); dopo l'invio la spunta 'Includi IVA'
 *    è stata attivata, quindi is_total_with_vat non corrisponde più all'XML inviato e va riportato a false
 *  - nota di credito n. 003/01/2026 a storno totale emessa per errore ad esigibilità immediata (is_total_with_vat = true)
 *
 * Documenti creati (tutti con data di oggi, in stato "Da inviare"):
 *  1. nota di credito in split payment a storno totale della fattura 002/01
 *  2. fattura ad esigibilità immediata a storno totale della nota di credito 003/01
 *  3. fattura corretta ad esigibilità immediata, con le stesse voci della fattura 002/01
 *
 * Infine la nota di credito 003/01 viene collegata alla fattura di storno (punto 2),
 * in modo che i residui di fattura 002/01 e fattura di storno risultino a zero.
 *
 * Due pulsanti distinti:
 *  - make():               documenti di storno (punti 1 e 2), visibile solo finché lo storno non è stato eseguito
 *  - makeCorrectInvoice(): fattura corretta (punto 3), visibile solo dopo lo storno e finché la fattura corretta non è stata creata
 *
 * Il pulsante è visibile solo finché la correzione non è stata eseguita.
 * Da eliminare (file e righe in ListNewInvoices::getHeaderActions) a correzione eseguita.
 */
class CorrezioneEsigibilitaIvaAction
{
    // Documenti da correggere
    protected const CLIENT = 'Gestopark%';                                                          // denominazione cliente
    protected const SECTIONAL = '01';                                                               // sezionario
    protected const YEAR = 2026;                                                                    // anno
    protected const INVOICE_NUMBER = 2;                                                             // fattura errata
    protected const NOTE_NUMBER = 3;                                                                // nota di credito errata
    protected const MOTIVATION = 'Errata imputazione';                                              // motivazione della nuova nota di credito

    // Pulsante 1: documenti di storno (nota di credito in split e fattura a storno della nota di credito errata)
    public static function make(): Action
    {
        return Action::make('correzione_esigibilita_iva')
            ->label('Storno Gestopark')
            ->icon('heroicon-o-wrench-screwdriver')
            ->color('danger')
            ->visible(function () {
                $documents = static::findDocuments();
                return $documents && static::check(...$documents) === null;                         // nascosto se i documenti non ci sono o la correzione è già stata eseguita
            })
            ->requiresConfirmation()
            ->modalHeading('Correzione esigibilità IVA Gestopark - storno')
            ->modalDescription('Verranno creati, con data di oggi e in stato "Da inviare": nota di credito in split payment a storno della fattura 002/01 e fattura ad esigibilità immediata a storno della nota di credito 003/01. La nota di credito 003/01 verrà collegata alla fattura di storno. La fattura corretta si crea dopo, con il pulsante "Fattura corretta Gestopark".')
            ->modalSubmitActionLabel('Crea documenti')
            ->action(function () {
                $documents = static::findDocuments();
                $error = $documents ? static::check(...$documents) : 'Documenti da correggere non trovati.';
                $motivationId = ReversalMotivationType::where('name', static::MOTIVATION)->value('id');
                if (!$error && !$motivationId) {
                    $error = 'Motivazione "' . static::MOTIVATION . '" non trovata.';
                }
                if ($error) {
                    Notification::make()
                        ->title('Correzione non eseguita')
                        ->body($error)
                        ->danger()
                        ->persistent()
                        ->send();
                    return;
                }
                [$invoice, $wrongNote] = $documents;

                try {
                    Log::info('===== INIZIO CORREZIONE ESIGIBILITA IVA =====');
                    [$newNote, $reversalInvoice] = DB::transaction(function () use ($invoice, $wrongNote, $motivationId) {
                        // Riallineo la fattura errata all'XML inviato (split payment).
                        // Update diretto senza eventi del modello, come per lo spostamento della nota più sotto
                        Invoice::whereKey($invoice->id)->update(['is_total_with_vat' => false]);
                        $invoice->refresh();
                        Log::info("Fattura {$invoice->id} riportata in split payment (is_total_with_vat = false)");

                        $newNote = static::createSplitNote($invoice, $motivationId);
                        $reversalInvoice = static::createImmediateInvoice($invoice, $wrongNote, $wrongNote);

                        // Collego la nota di credito errata alla fattura di storno.
                        // Update diretto senza eventi del modello: l'hook 'updating' azzererebbe la rifatturazione delle spese postali
                        Invoice::whereKey($wrongNote->id)->update(['parent_id' => $reversalInvoice->id]);
                        Log::info("Nota di credito {$wrongNote->id} collegata alla fattura di storno {$reversalInvoice->id}");

                        $invoice->refresh()->updateTotalNotes();                                    // ricalcolo il totale note sulla vecchia fattura madre
                        $reversalInvoice->refresh()->updateTotalNotes();                            // e sulla nuova
                        Log::info('Ricalcolati i totali note di credito');

                        return [$newNote, $reversalInvoice];
                    });
                    Log::info('===== FINE CORREZIONE ESIGIBILITA IVA =====');

                    Notification::make()
                        ->title('Documenti creati')
                        ->body(
                            'Nota di credito (split payment): ' . $newNote->getNewInvoiceNumber() . '<br>' .
                            'Fattura a storno della nota di credito: ' . $reversalInvoice->getNewInvoiceNumber() . '<br>' .
                            'Controllarli prima dell\'invio allo SdI.'
                        )
                        ->success()
                        ->persistent()
                        ->send();
                } catch (\Throwable $e) {
                    Log::error('Correzione esigibilità IVA fallita: ' . $e->getMessage());
                    Notification::make()
                        ->title('Errore: nessun documento creato')
                        ->body($e->getMessage())
                        ->danger()
                        ->persistent()
                        ->send();
                }
            });
    }

    // Pulsante 2: fattura corretta ad esigibilità immediata (solo dopo il pulsante 1)
    public static function makeCorrectInvoice(): Action
    {
        return Action::make('correzione_esigibilita_iva_fattura_corretta')
            ->label('Fattura corretta Gestopark')
            ->icon('heroicon-o-wrench-screwdriver')
            ->color('danger')
            ->visible(function () {
                $documents = static::findDocuments();
                return $documents && static::checkCorrectInvoice(...$documents) === null;           // nascosto se lo storno non è stato eseguito o la fattura corretta è già stata creata
            })
            ->requiresConfirmation()
            ->modalHeading('Correzione esigibilità IVA Gestopark - fattura corretta')
            ->modalDescription('Verrà creata, con data di oggi e in stato "Da inviare", la fattura corretta ad esigibilità immediata con le stesse voci della fattura 002/01.')
            ->modalSubmitActionLabel('Crea fattura')
            ->action(function () {
                $documents = static::findDocuments();
                $error = $documents ? static::checkCorrectInvoice(...$documents) : 'Documenti da correggere non trovati.';
                if ($error) {
                    Notification::make()
                        ->title('Fattura corretta non creata')
                        ->body($error)
                        ->danger()
                        ->persistent()
                        ->send();
                    return;
                }
                [$invoice] = $documents;

                try {
                    Log::info('===== INIZIO CORREZIONE ESIGIBILITA IVA - FATTURA CORRETTA =====');
                    $correctInvoice = DB::transaction(fn () => static::createImmediateInvoice($invoice, $invoice, null));
                    Log::info('===== FINE CORREZIONE ESIGIBILITA IVA - FATTURA CORRETTA =====');

                    Notification::make()
                        ->title('Fattura corretta creata')
                        ->body(
                            'Fattura corretta: ' . $correctInvoice->getNewInvoiceNumber() . '<br>' .
                            'Controllarla prima dell\'invio allo SdI.'
                        )
                        ->success()
                        ->persistent()
                        ->send();
                } catch (\Throwable $e) {
                    Log::error('Correzione esigibilità IVA (fattura corretta) fallita: ' . $e->getMessage());
                    Notification::make()
                        ->title('Errore: fattura corretta non creata')
                        ->body($e->getMessage())
                        ->danger()
                        ->persistent()
                        ->send();
                }
            });
    }

    // Recupera fattura e nota di credito errate: [fattura, nota] oppure null se non trovate
    protected static function findDocuments(): ?array
    {
        $document = fn (string $docType, int $number) => Invoice::query()
            ->where('company_id', Filament::getTenant()->id)
            ->where('year', static::YEAR)
            ->where('number', $number)
            ->whereHas('sectional', fn (Builder $q) => $q->where('description', static::SECTIONAL))
            ->whereHas('client', fn (Builder $q) => $q->where('denomination', 'like', static::CLIENT))
            ->whereHas('docType', fn (Builder $q) => $q->where('name', $docType))
            ->first();

        $invoice = $document('TD01', static::INVOICE_NUMBER);
        $wrongNote = $document('TD04', static::NOTE_NUMBER);

        return $invoice && $wrongNote ? [$invoice, $wrongNote] : null;
    }

    // Voce automatica di riepilogo IVA in scissione dei pagamenti
    protected static function splitResume($query)
    {
        return $query->where('auto', true)->where('description', 'like', 'Riepilogo IVA - S %');
    }

    // Controlli prima di creare i documenti: in caso di problemi restituisce il messaggio di errore
    protected static function check(Invoice $invoice, Invoice $wrongNote): ?string
    {
        if ((int) $wrongNote->parent_id !== (int) $invoice->id) {
            return 'La nota di credito non è collegata alla fattura: la correzione potrebbe essere già stata eseguita.';
        }
        if (!static::splitResume($invoice->invoiceItems())->exists()) {
            return 'La fattura non è stata emessa in split payment.';
        }
        if (!$wrongNote->is_total_with_vat) {
            return 'La nota di credito non è ad esigibilità immediata.';
        }
        if ($invoice->children()->count() !== 1) {
            return 'La fattura ha già altri documenti collegati oltre alla nota di credito errata: la correzione potrebbe essere già stata eseguita.';
        }
        if ($invoice->activePayments()->exists()) {
            return 'La fattura ha pagamenti registrati: correzione da valutare a mano.';
        }
        $postal = $invoice->invoiceItems()->whereNotNull('postal_expense_id')->exists()
            || $wrongNote->invoiceItems()->whereNotNull('postal_expense_id')->exists();
        if ($postal) {
            return 'I documenti contengono spese postali rifatturate: correzione da valutare a mano.';
        }
        return null;
    }

    // Controlli prima di creare la fattura corretta: in caso di problemi restituisce il messaggio di errore
    protected static function checkCorrectInvoice(Invoice $invoice, Invoice $wrongNote): ?string
    {
        // lo storno è stato eseguito se la nota di credito errata è collegata alla fattura di storno creata dal pulsante 1
        $reversalInvoice = $wrongNote->invoice;
        $reversalDone = $reversalInvoice
            && (int) $reversalInvoice->id !== (int) $invoice->id
            && str_contains((string) $reversalInvoice->description, 'Fattura a storno totale della nota di credito n.ro ' . $wrongNote->getNewInvoiceNumber());
        if (!$reversalDone) {
            return 'Lo storno non è ancora stato eseguito: usare prima il pulsante "Storno Gestopark".';
        }
        if ($invoice->is_total_with_vat) {
            return 'La fattura errata non è stata riportata in split payment.';
        }
        // la fattura corretta ha la stessa descrizione della fattura errata ed è successiva alla fattura di storno
        $correctExists = Invoice::query()
            ->where('company_id', $invoice->company_id)
            ->where('client_id', $invoice->client_id)
            ->where('doc_type_id', $invoice->doc_type_id)
            ->where('description', $invoice->description)
            ->where('id', '>', $reversalInvoice->id)
            ->exists();
        if ($correctExists) {
            return 'La fattura corretta è già stata creata.';
        }
        return null;
    }

    // Campi comuni ai nuovi documenti: anno, numero, data di oggi, pagamenti e dati SdI azzerati
    protected static function resetDocument(Invoice $document): void
    {
        $document->year = now()->year;                                                              // imposto anno corrente
        $document->invoice_date = now()->format('Y-m-d');                                           // imposto la data di oggi
        $document->number = $document->calculateNextInvoiceNumber();                                // genero il numero fattura
        $document->free_description = null;
        $document->payment_status = PaymentStatus::WAITING;                                         // imposto lo stato pagamento a 'In attesa'
        $document->last_payment_date = null;                                                        // resetto la data dell'ultimo pagamento
        $document->total_payment = 0.0;                                                             // azzero i totali associati
        $document->total_notes = 0.0;
        $document->sdi_status = SdiStatus::DA_INVIARE;                                              // resetto i campi dello sdi (unici per fattura)
        $document->sdi_info = null;
        $document->service_code = null;
        $document->sdi_code = null;
        $document->sdi_date = null;
        $document->pdf_path = null;
        $document->xml_path = null;
        $document->total = 0.0;                                                                     // i totali vengono ricalcolati dalle voci
        $document->no_vat_total = 0.0;
        $document->vat = 0.0;
    }

    // 1. Nota di credito in split payment a storno totale della fattura errata
    //    (stessa logica dell'azione 'Crea Nota di credito' della pagina di dettaglio)
    protected static function createSplitNote(Invoice $invoice, int $motivationId): Invoice
    {
        $note = $invoice->replicate();
        $note->is_total_with_vat = false;                                                           // split payment, impostato esplicitamente (prima delle voci, determina il riepilogo IVA)
        $note->contract_detail_id = null;
        $note->doc_type_id = DocType::where('name', 'TD04')->first()->id;
        $note->reversal_group_type = ReversalGroupType::FULL;
        $note->reversal_motivation_type_id = $motivationId;
        $note->parent_id = $invoice->id;
        static::resetDocument($note);
        $note->description = ViewNewInvoice::generateDescriptionFromModel($note);
        $note->save();                                                                              // l'hook created copia le voci della fattura, genera le voci automatiche e aggiorna il totale note
        Log::info("Creata nota di credito in split payment {$note->id}");

        return $note;
    }

    // 2. e 3. Fattura ad esigibilità immediata con le voci del documento indicato
    //    $reversed: nota di credito stornata (fattura di storno) oppure null (fattura corretta)
    protected static function createImmediateInvoice(Invoice $invoice, Invoice $itemsSource, ?Invoice $reversed): Invoice
    {
        $newInvoice = $invoice->replicate();                                                        // stessi dati della fattura errata (contratto, riferimenti, anni di bilancio e competenza)
        $newInvoice->parent_id = null;
        $newInvoice->is_total_with_vat = true;                                                      // 'Includi IVA': esigibilità immediata (va impostato prima delle voci, determina il riepilogo IVA)
        static::resetDocument($newInvoice);
        if ($reversed) {
            $newInvoice->description = '(ab' . substr($newInvoice->budget_year, 2) . ') Fattura a storno totale della nota di credito n.ro '
                . $reversed->getNewInvoiceNumber() . ' del ' . $reversed->invoice_date->format('d/m/Y');
        }                                                                                           // altrimenti (fattura corretta) resta la descrizione della fattura errata, copiata da replicate()
        $newInvoice->save();

        $items = $itemsSource->invoiceItems()->where('auto', false)->get();                         // copio solo le voci manuali (come per le note di credito)
        foreach ($items as $item) {
            $newItem = $item->replicate();
            $newItem->invoice_id = $newInvoice->id;
            $newItem->save();
        }
        if (isset($newItem)) {                                                                      // rigenero bollo e voci automatiche (riepiloghi IVA, casse, ritenute)
            $newItem->checkStampDuty();
            $newItem->autoInsert();
        }
        $newInvoice->refresh()->updateTotal();
        Log::info("Creata fattura ad esigibilità immediata {$newInvoice->id}" . ($reversed ? " a storno della nota {$reversed->id}" : ''));

        return $newInvoice;
    }
}
