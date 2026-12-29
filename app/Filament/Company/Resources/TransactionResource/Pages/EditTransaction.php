<?php

namespace App\Filament\Company\Resources\TransactionResource\Pages;

use App\Filament\Company\Resources\TransactionResource;
use App\Models\Transaction;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditTransaction extends EditRecord
{
    use \App\Filament\Support\LocksRecordWhileEditing;          // un solo utente in modifica [Ticket 333]

    protected static string $resource = TransactionResource::class;

    protected function getHeaderActions(): array
    {
        $currentTransaction = $this->record;
        // // Precedente per ID: semplicemente ID minore
        // $previousITransaction = Transaction::where('id', '<', $currentTransaction->id)->orderBy('id', 'desc')->first();
        // // Successivo per ID: semplicemente ID maggiore
        // $nextITransaction = Transaction::where('id', '>', $currentTransaction->id)->orderBy('id', 'asc')->first();
        // // Precedente per date: data precedente O stessa data con ID minore
        // $previousDTransaction = Transaction::where(function ($query) use ($currentTransaction) {
                // $query->where('date', '<', $currentTransaction->date)
                    // ->orWhere(function ($q) use ($currentTransaction) {
                        // $q->where('date', '=', $currentTransaction->date)
                        // ->where('id', '<', $currentTransaction->id);
                    // });
            // })
            // ->orderBy('date', 'desc')->orderBy('id', 'desc')->first();
        // // Successivo per date: data successiva O stessa data con ID maggiore
        // $nextDTransaction = Transaction::where(function ($query) use ($currentTransaction) {
                // $query->where('date', '>', $currentTransaction->date)
                    // ->orWhere(function ($q) use ($currentTransaction) {
                        // $q->where('date', '=', $currentTransaction->date)
                        // ->where('id', '>', $currentTransaction->id);
                    // });
            // })
            // ->orderBy('date', 'asc')->orderBy('id', 'asc')->first();
        // [Ticket 333] scorrimento limitato all'azienda della registrazione: prima scorreva le registrazioni di tutte le aziende
        $sameCompany = fn () => Transaction::where('company_id', $currentTransaction->company_id);
        // Precedente per ID: semplicemente ID minore
        $previousITransaction = $sameCompany()->where('id', '<', $currentTransaction->id)->orderBy('id', 'desc')->first();
        // Successivo per ID: semplicemente ID maggiore
        $nextITransaction = $sameCompany()->where('id', '>', $currentTransaction->id)->orderBy('id', 'asc')->first();
        // Precedente per date: data precedente O stessa data con ID minore
        $previousDTransaction = $sameCompany()->where(function ($query) use ($currentTransaction) {
                $query->where('date', '<', $currentTransaction->date)
                    ->orWhere(function ($q) use ($currentTransaction) {
                        $q->where('date', '=', $currentTransaction->date)
                        ->where('id', '<', $currentTransaction->id);
                    });
            })
            ->orderBy('date', 'desc')->orderBy('id', 'desc')->first();
        // Successivo per date: data successiva O stessa data con ID maggiore
        $nextDTransaction = $sameCompany()->where(function ($query) use ($currentTransaction) {
                $query->where('date', '>', $currentTransaction->date)
                    ->orWhere(function ($q) use ($currentTransaction) {
                        $q->where('date', '=', $currentTransaction->date)
                        ->where('id', '>', $currentTransaction->id);
                    });
            })
            ->orderBy('date', 'asc')->orderBy('id', 'asc')->first();
        return [
            // Scorrimento
            Actions\Action::make('previous_d_transaction')
                ->label('Data prec.')
                ->color('info')
                ->icon('heroicon-o-arrow-left-circle')
                ->visible(function () use ($previousDTransaction) { return $previousDTransaction;})
                ->action(function () use ($previousDTransaction) {
                    // $this->redirect(TransactionResource::getUrl('edit', ['record' => $previousDTransaction->id]));
                    $this->redirect(static::editOrViewUrl($previousDTransaction));     // visualizzazione se la destinazione è bloccata o non modificabile [Ticket 333]
                }),
            Actions\Action::make('next_d_transaction')
                ->label('Data succ.')
                ->color('info')
                ->icon('heroicon-o-arrow-right-circle')
                ->visible(function () use ($nextDTransaction) { return $nextDTransaction;})
                ->action(function () use ($nextDTransaction) {
                    // $this->redirect(TransactionResource::getUrl('edit', ['record' => $nextDTransaction->id]));
                    $this->redirect(static::editOrViewUrl($nextDTransaction));     // visualizzazione se la destinazione è bloccata o non modificabile [Ticket 333]
                }),
            Actions\Action::make('previous_i_transaction')
                ->label('Id prec.')
                ->color('gray')
                ->icon('heroicon-o-arrow-left-circle')
                ->visible(function () use ($previousITransaction) { return $previousITransaction;})
                ->action(function () use ($previousITransaction) {
                    // $this->redirect(TransactionResource::getUrl('edit', ['record' => $previousITransaction->id]));
                    $this->redirect(static::editOrViewUrl($previousITransaction));     // visualizzazione se la destinazione è bloccata o non modificabile [Ticket 333]
                }),
            Actions\Action::make('next_i_transaction')
                ->label('Id succ.')
                ->color('gray')
                ->icon('heroicon-o-arrow-right-circle')
                ->visible(function () use ($nextITransaction) { return $nextITransaction;})
                ->action(function () use ($nextITransaction) {
                    // $this->redirect(TransactionResource::getUrl('edit', ['record' => $nextITransaction->id]));
                    $this->redirect(static::editOrViewUrl($nextITransaction));     // visualizzazione se la destinazione è bloccata o non modificabile [Ticket 333]
                }),
            // Actions\ViewAction::make(),
            // Actions\DeleteAction::make(),
        ];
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
                ->modalHeading('Conferma eliminazione voce prima nota')
                ->modalDescription('Sei sicuro di voler eliminare questa voce? Questa azione non può essere annullata.')
                ->modalSubmitActionLabel('Elimina')
                ->modalCancelActionLabel('Annulla');
    }

    protected function getCancelFormAction(): Actions\Action
    {
        return Actions\Action::make('cancel')
            ->label('Indietro')
            ->color('gray')
            ->url(function () {
                if ($this->previousUrl && str($this->previousUrl)->contains('/transactions?')) {
                    return $this->previousUrl;
                }
                return TransactionResource::getUrl('index');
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
