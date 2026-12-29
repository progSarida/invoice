<?php

namespace App\Filament\Company\Resources\PiValidationResource\Pages;

use App\Filament\Company\Resources\PiValidationResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

// visualizzazione della validazione: la modifica si apre solo da qui, non più dalla riga dell'elenco [Ticket 333]
class ViewPiValidation extends ViewRecord
{
    protected static string $resource = PiValidationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('back')
                ->label('Indietro')
                ->url($this->getResource()::getUrl('index'))
                ->color('gray'),
            Actions\EditAction::make()->disabledWhenRecordLocked(),     // disattivato se un altro utente è in modifica [Ticket 333]
        ];
    }
}
