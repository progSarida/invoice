<?php

namespace App\Filament\Company\Resources\InsuranceResource\Pages;

use App\Filament\Company\Resources\InsuranceResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewInsurance extends ViewRecord
{
    protected static string $resource = InsuranceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('back')
                ->label('Indietro')
                ->url($this->getResource()::getUrl('index'))
                ->color('gray'),
            // Actions\EditAction::make(),
            Actions\EditAction::make()->disabledWhenRecordLocked(),     // disattivato se un altro utente è in modifica [Ticket 333]
        ];
    }
}
