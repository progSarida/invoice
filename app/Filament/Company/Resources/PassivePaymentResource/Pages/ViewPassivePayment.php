<?php

namespace App\Filament\Company\Resources\PassivePaymentResource\Pages;

use App\Filament\Support\ScrollsFilteredNavigation;
use App\Filament\Company\Resources\PassivePaymentResource;
use App\Models\PassivePayment;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewPassivePayment extends ViewRecord
{
    // scorrimento prec./succ. limitato all'elenco filtrato [Ticket 182, 184]
    use ScrollsFilteredNavigation;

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
            Actions\Action::make('back')
                ->label('Indietro')
                ->url($this->getResource()::getUrl('index'))
                ->color('gray'),
            Actions\Action::make('previous_doc')
                ->label('Data prec.')
                ->color('info')
                ->icon('heroicon-o-arrow-left-circle')
                ->visible(function () use ($previousDPayment) { return $previousDPayment;})
                ->action(function () use ($previousDPayment) {
                    $this->redirect(PassivePaymentResource::getUrl('view', ['record' => $previousDPayment->id]));
                }),
            Actions\Action::make('next_doc')
                ->label('Data succ.')
                ->color('info')
                ->icon('heroicon-o-arrow-right-circle')
                ->visible(function () use ($nextDPayment) { return $nextDPayment;})
                ->action(function () use ($nextDPayment) {
                    $this->redirect(PassivePaymentResource::getUrl('view', ['record' => $nextDPayment->id]));
                }),
            // Porta alla creazione di un nuovo pagamento
            Actions\Action::make('new_payment')
                ->label('Nuovo')
                ->visible(fn (): bool => PassivePaymentResource::canCreate())
                ->url(PassivePaymentResource::getUrl('create')),
            Actions\ActionGroup::make([
                // Actions\EditAction::make(),
                Actions\EditAction::make()
                    ->disabledWhenRecordLocked(),           // disabilitato se il record è in modifica da un altro utente [Ticket 333]
            ])
            ->label('Operazioni')
            ->icon('heroicon-m-ellipsis-vertical')
            ->color('info')
            ->button(),
        ];
    }
}
