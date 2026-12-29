<?php

namespace App\Filament\Company\Resources\PiValidationResource\Pages;

use App\Filament\Company\Resources\PiValidationResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditPiValidation extends EditRecord
{
    use \App\Filament\Support\LocksRecordWhileEditing;          // un solo utente in modifica [Ticket 333]

    protected static string $resource = PiValidationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }
}
