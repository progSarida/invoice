<?php

namespace App\Filament\Company\Resources\NewActivePaymentsResource\Pages;

use App\Filament\Support\ScrollsFilteredNavigation;
use App\Filament\Company\Resources\NewActivePaymentsResource;
use App\Models\ActivePayments;
use App\Models\Invoice;
use Filament\Actions;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use App\Filament\Support\LocksRecordWhileEditing;
use Illuminate\Database\Eloquent\Model;

class EditNewActivePayments extends EditRecord
{
    // scorrimento prec./succ. limitato all'elenco filtrato [Ticket 182, 184]
    use ScrollsFilteredNavigation;
    use LocksRecordWhileEditing;                // blocco in modifica, anche quando la fattura è aperta da un altro utente [Ticket 333]

    protected static string $resource = NewActivePaymentsResource::class;

    /**
     * Riscossione validata: solo visualizzazione; la validazione si toglie dall'icona Validato dell'elenco [Ticket 333]
     */
    protected static function editBlockReason(Model $record): ?string
    {
        return $record->validated
            ? 'La riscossione è validata: per modificarla togli la validazione dall\'elenco delle riscossioni.'
            : null;
    }

    protected function getRedirectUrl(): ?string
    {
        return static::editOrViewUrl($this->record);            // validata con questo salvataggio: va in visualizzazione [Ticket 333]
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if ($data['validated'] && !$this->record->validated) {
            $data['validation_date'] = now();
            $data['validated_by_user_id'] = Auth::id();
        }

        return $data;
    }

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
                    // $this->redirect(NewActivePaymentsResource::getUrl('edit', ['record' => $previousDPayment->id]));
                    $this->redirect(static::editOrViewUrl($previousDPayment));     // visualizzazione se la destinazione è bloccata o non modificabile [Ticket 333]
                }),
            Actions\Action::make('next_doc')
                ->label('Data succ.')
                ->color('info')
                ->icon('heroicon-o-arrow-right-circle')
                ->visible(function () use ($nextDPayment) { return $nextDPayment;})
                ->action(function () use ($nextDPayment) {
                    // $this->redirect(NewActivePaymentsResource::getUrl('edit', ['record' => $nextDPayment->id]));
                    $this->redirect(static::editOrViewUrl($nextDPayment));     // visualizzazione se la destinazione è bloccata o non modificabile [Ticket 333]
                }),
            // Actions\DeleteAction::make()
            //     ->visible(fn (): bool => Auth::user()->isManager())
            //     ->disabled(fn () => $this->record->validated),
            // Actions\ForceDeleteAction::make()
            //     ->visible(fn (): bool => Auth::user()->isManager())
            //     ->disabled(fn () => $this->record->validated),
            // Actions\RestoreAction::make()
            //     ->visible(fn (): bool => Auth::user()->isManager())
            //     ->disabled(fn () => $this->record->validated),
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
                ->modalHeading('Conferma eliminazione riscossione')
                ->modalDescription('Sei sicuro di voler eliminare questa riscossione? Questa azione non può essere annullata.')
                ->modalSubmitActionLabel('Elimina')
                ->modalCancelActionLabel('Annulla');
    }

    protected function getCancelFormAction(): Actions\Action
    {
        return Actions\Action::make('cancel')
            ->label('Indietro')
            ->color('gray')
            ->url(function () {
                if ($this->previousUrl && str($this->previousUrl)->contains('/new-active-payments?')) {
                    return $this->previousUrl;
                }
                return NewActivePaymentsResource::getUrl('index');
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
