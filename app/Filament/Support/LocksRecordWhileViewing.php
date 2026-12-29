<?php

namespace App\Filament\Support;

use App\Services\RecordLocks;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;

/**
 * Blocco del record per le pagine di visualizzazione (ViewRecord) che hanno pulsanti che modificano il record [Ticket 333]
 *
 * - all'apertura blocca il record, come la pagina di modifica; se lo tiene un altro utente la pagina si apre
 *   lo stesso, ma con i pulsanti che modificano disabilitati (->disabledWhenRecordLocked()) e il motivo nel tooltip;
 * - segnale ogni 30 secondi con l'indicazione dell'attività: dopo 5 minuti di inattività, o se il blocco passa
 *   a un altro utente, il blocco viene rilasciato e i pulsanti si disabilitano; si riattivano ricaricando la pagina;
 * - chiudendo o lasciando la pagina il blocco viene rilasciato.
 */
trait LocksRecordWhileViewing
{
    public bool $holdsRecordLock = false;

    public ?string $recordLockNotice = null;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        if (session()->pull('record-lock.idle') === RecordLocks::key($this->getRecord())) {    // si arriva dalla modifica chiusa per inattività
            $this->recordLockNotice = 'Pulsanti disattivati per inattività: ricarica la pagina per riattivarli.';

            return;
        }

        $this->holdsRecordLock = RecordLocks::acquire($this->getRecord());

        if (! $this->holdsRecordLock) {
            $this->recordLockNotice = 'Il record era in modifica da un altro utente: ricarica la pagina per riattivare i pulsanti.';
        }
    }

    /**
     * Segnale della pagina (ogni 30 secondi); $active indica se dall'ultimo segnale c'è stata attività
     */
    public function recordLockHeartbeat(bool $active = false): void
    {
        if (! $this->holdsRecordLock) {
            $this->skipRender();

            return;
        }

        $status = RecordLocks::heartbeat($this->getRecord(), auth()->id(), $active);

        if ($status === RecordLocks::OK) {
            $this->skipRender();

            return;
        }

        $this->holdsRecordLock = false;                                                         // nuovo rendering: i pulsanti si disabilitano

        if ($status === RecordLocks::IDLE) {
            $this->recordLockNotice = 'Pulsanti disattivati per inattività: ricarica la pagina per riattivarli.';
            $body = 'Nessuna attività per ' . intdiv(RecordLocks::IDLE_SECONDS, 60) . ' minuti: i pulsanti che modificano sono stati disattivati. Ricarica la pagina per riattivarli.';
        } else {
            $this->recordLockNotice = 'Il record è passato a un altro utente: ricarica la pagina per riattivare i pulsanti.';
            $body = RecordLocks::reason(RecordLocks::lockedByOther($this->getRecord())) . ': i pulsanti che modificano sono stati disattivati.';
        }

        Notification::make()
            ->title('Blocco rilasciato')
            ->body($body)
            ->warning()
            ->persistent()
            ->send();
    }

    /**
     * Motivo per cui i pulsanti che modificano vanno disabilitati anche se nessuno ha il record (letto da RecordLocks)
     */
    public function recordLockMissingReason(): ?string
    {
        return $this->holdsRecordLock ? null : $this->recordLockNotice;
    }

    /**
     * Script del segnale, dell'attività e del rilascio alla chiusura, solo finché la pagina ha il blocco
     */
    public function getFooter(): ?View
    {
        if (! $this->holdsRecordLock) {
            return null;
        }

        return view('filament.support.record-lock', [
            'type' => $this->getRecord()->getMorphClass(),
            'id' => $this->getRecord()->getKey(),
            'interval' => RecordLocks::HEARTBEAT_SECONDS * 1000,
        ]);
    }
}
