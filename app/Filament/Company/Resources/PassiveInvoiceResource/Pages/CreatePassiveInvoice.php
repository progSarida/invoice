<?php

namespace App\Filament\Company\Resources\PassiveInvoiceResource\Pages;

use App\Filament\Company\Resources\PassiveInvoiceResource;
use Filament\Actions;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreatePassiveInvoice extends CreateRecord
{
    protected static string $resource = PassiveInvoiceResource::class;
    protected static bool $canCreateAnother = false;                                            // Elimina il pulsante 'Salva & nuovo'
    protected ?bool $hasDatabaseTransactions = true;                                            // Fattura e voci salvate insieme: se una voce fallisce non resta una fattura a metà

    protected function handleRecordCreation(array $data): Model
    {
        $newItems = $data['new_passive_items'] ?? [];                                          // voci inserite in creazione (non sono colonne della fattura)
        unset($data['new_passive_items']);

        $record = parent::handleRecordCreation($data);

        foreach ($newItems as $itemData) {                                                      // l'hook 'saved' della voce aggiorna il totale della fattura (e della fattura stornata, se nota)
            $record->passiveItems()->create($itemData);
        }

        return $record;
    }

    /**
     * Dopo la creazione porto l'utente dove può proseguire il lavoro: se può modificare
     * la fattura lo mando in modifica, altrimenti sulla sola consultazione.
     */
    protected function getRedirectUrl(): string
    {
        $resource = static::getResource();
        $record = $this->getRecord();

        if ($resource::canEdit($record)) {
            return $resource::getUrl('edit', ['record' => $record]);
        }

        if ($resource::canView($record)) {
            return $resource::getUrl('view', ['record' => $record]);
        }

        return $resource::getUrl('index');
    }
}
