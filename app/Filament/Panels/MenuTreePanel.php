<?php

namespace App\Filament\Panels;

use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;

/**
 * Pannello con il menù ad albero [Ticket 301].
 *
 * Panel::getUrl() di Filament ricava l'indirizzo d'ingresso dalla prima voce della navigazione; con il menù ad albero
 * la navigazione di Filament è vuota e getUrl() ripiega sul percorso nudo del pannello ('/company'), senza l'azienda.
 * Nei pannelli con tenant questo rimanda a RedirectToTenantController, che a sua volta usa getUrl() e rimanda di nuovo
 * a '/company' ('Passa alle aziende', ingresso dopo il login). Qui si ripiega invece sulla dashboard dell'azienda.
 */
class MenuTreePanel extends Panel
{
    public function getUrl(?Model $tenant = null): ?string
    {
        $url = parent::getUrl($tenant);

        if (! $this->hasTenancy() || $url !== url($this->getPath()) || ! $this->auth()->hasUser()) {
            return $url;
        }

        $tenant ??= Filament::getUserDefaultTenant($this->auth()->user());

        if (! $tenant) {
            return $url;
        }

        return Dashboard::getUrl(panel: $this->getId(), tenant: $tenant);
    }
}
