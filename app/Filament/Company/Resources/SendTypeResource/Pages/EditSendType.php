<?php

namespace App\Filament\Company\Resources\SendTypeResource\Pages;

use App\Filament\Company\Resources\SendTypeResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditSendType extends EditRecord
{
    use \App\Filament\Support\LocksRecordWhileEditing;          // un solo utente in modifica [Ticket 333]

    protected static string $resource = SendTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }
}
