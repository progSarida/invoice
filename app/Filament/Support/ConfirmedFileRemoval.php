<?php

namespace App\Filament\Support;

use Filament\Forms\Components\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Get;
use Filament\Forms\Set;

/**
 * Rimozione di un allegato solo con conferma [Ticket 105].
 *
 * La (x) di FileUpload toglie il file al primo clic e compare anche nei form in sola lettura:
 * il campo va dichiarato ->deletable(false) e la rimozione passa da questo pulsante, visibile
 * solo se il campo è modificabile e ha un file. Il file viene tolto dal record al salvataggio.
 */
class ConfirmedFileRemoval
{
    public static function action(string $field, string $label): Action
    {
        return Action::make('remove_' . $field)
            ->label('Rimuovi')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Rimuovi ' . $label)
            ->modalDescription('L\'allegato verrà tolto definitivamente al salvataggio. Vuoi procedere?')
            ->modalSubmitActionLabel('Rimuovi')
            ->visible(fn (Get $get, FileUpload $component): bool => filled($get($field)) && !$component->isDisabled())
            ->action(fn (Set $set) => $set($field, null));
    }
}
