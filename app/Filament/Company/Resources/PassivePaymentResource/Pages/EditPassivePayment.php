<?php

namespace App\Filament\Company\Resources\PassivePaymentResource\Pages;

use App\Filament\Support\ScrollsFilteredNavigation;
use App\Filament\Company\Resources\PassivePaymentResource;
use App\Models\PassiveInvoice;
use App\Models\PassivePayment;
use App\Models\PiValidation;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditPassivePayment extends EditRecord
{
    // scorrimento prec./succ. limitato all'elenco filtrato [Ticket 182, 184]
    use ScrollsFilteredNavigation;
    use \App\Filament\Support\LocksRecordWhileEditing;          // un solo utente in modifica, anche quando la fattura del pagamento è in modifica da un altro [Ticket 333]

    protected static string $resource = PassivePaymentResource::class;

    protected function getHeaderActions(): array
    {
        $currentPayment = $this->record;
        // Precedente per payment_date: data precedente O stessa data con ID minore
        $previousDPayment = $this->filteredNavigationQuery()->where(function ($query) use ($currentPayment) {
                $query->where('payment_date', '<', $currentPayment->payment_date)
                    ->orWhere(function ($q) use ($currentPayment) {
                        $q->where('payment_date', '=', $currentPayment->payment_date)
                        ->where('id', '<', $currentPayment->id);
                    });
            })
            ->orderBy('payment_date', 'desc')->orderBy('id', 'desc')->first();
        // Successivo per payment_date: data successiva O stessa data con ID maggiore
        $nextDPayment = $this->filteredNavigationQuery()->where(function ($query) use ($currentPayment) {
                $query->where('payment_date', '>', $currentPayment->payment_date)
                    ->orWhere(function ($q) use ($currentPayment) {
                        $q->where('payment_date', '=', $currentPayment->payment_date)
                        ->where('id', '>', $currentPayment->id);
                    });
            })
            ->orderBy('payment_date', 'asc')->orderBy('id', 'asc')->first();

        return [
            Actions\Action::make('previous_doc')
                ->label('Data prec.')
                ->color('info')
                ->icon('heroicon-o-arrow-left-circle')
                ->visible(function () use ($previousDPayment) { return $previousDPayment;})
                ->action(function () use ($previousDPayment) {
                    // $this->redirect(PassivePaymentResource::getUrl('edit', ['record' => $previousDPayment->id]));
                    $this->redirect(static::editOrViewUrl($previousDPayment));     // visualizzazione se la destinazione è bloccata o non modificabile [Ticket 333]
                }),
            Actions\Action::make('next_doc')
                ->label('Data succ.')
                ->color('info')
                ->icon('heroicon-o-arrow-right-circle')
                ->visible(function () use ($nextDPayment) { return $nextDPayment;})
                ->action(function () use ($nextDPayment) {
                    // $this->redirect(PassivePaymentResource::getUrl('edit', ['record' => $nextDPayment->id]));
                    $this->redirect(static::editOrViewUrl($nextDPayment));     // visualizzazione se la destinazione è bloccata o non modificabile [Ticket 333]
                }),
            // Actions\DeleteAction::make()
            //     ->visible(fn (): bool => Auth::user()->isManager()),
        ];
    }

    /**
     * Fattura a cui era collegato il pagamento prima del salvataggio
     */
    protected ?int $previousInvoiceId = null;

    protected function beforeSave(): void
    {
        $this->previousInvoiceId = $this->record->passive_invoice_id;
    }

    /**
     * Se il pagamento è stato tolto dalla fattura (pagamento in assenza di fattura o spostato su
     * un'altra fattura) e alla fattura non restano pagamenti, la validazione 'Pagamento anticipato'
     * messa in automatico al collegamento torna 'Da validare', come con "Scollega" nel relation manager.
     */
    protected function afterSave(): void
    {
        if (!$this->previousInvoiceId || $this->previousInvoiceId == $this->record->passive_invoice_id) {
            return;
        }

        $invoice = PassiveInvoice::find($this->previousInvoiceId);
        if ($invoice && $invoice->passivePayments()->doesntExist() && $invoice->piValidation?->name === PiValidation::ADVANCE_PAYMENT) {
            $invoice->update(['pi_validation_id' => null]);

            Notification::make()
                ->title('Fattura tornata "Da validare"')
                ->body("La fattura {$invoice->number} non ha più pagamenti ed era stata validata in automatico come pagamento anticipato.")
                ->warning()
                ->send();
        }
    }

    protected function getFormActions(): array
    {
        return [
            $this->getSaveFormAction()->color('success'),
            $this->getCancelFormAction(),
            $this->getResetFormAction(),
            $this->getDeleteFormAction()
                ->extraAttributes([
                    'class' => ' md:ml-auto md:w-auto ',
                ]),
        ];
    }

    protected function getDeleteFormAction()
    {
        return Actions\DeleteAction::make('delete')
                ->requiresConfirmation()
                ->modalHeading('Conferma eliminazione pagamento')
                ->modalDescription('Sei sicuro di voler eliminare questo pagamento? Questa azione non può essere annullata.')
                ->modalSubmitActionLabel('Elimina')
                ->modalCancelActionLabel('Annulla');
    }

    protected function getCancelFormAction(): Actions\Action
    {
        return Actions\Action::make('cancel')
            ->label('Indietro')
            ->color('gray')
            ->url(function () {
                if ($this->previousUrl && str($this->previousUrl)->contains('/passive-payments?')) {
                    return $this->previousUrl;
                }
                return PassivePaymentResource::getUrl('index');
            });
    }

    protected function getResetFormAction(): Actions\Action
    {
        return Actions\Action::make('reset')
            ->label('Annulla')
            ->color('gray')
            ->action(function () {
                $this->data = $this->getRecord()->toArray();
                $this->fillForm();
            });
    }
}
