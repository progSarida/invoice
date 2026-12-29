<?php

namespace App\Filament\Support;

use App\Services\MenuTree;
use Illuminate\Database\Eloquent\Model;

/**
 * La ricerca globale porta sempre alla pagina di visualizzazione, mai alla modifica.
 * Senza pagina di visualizzazione (o senza permesso di vederla) il record non compare
 * tra i risultati [Ticket 333]
 */
trait GlobalSearchToView
{
    /**
     * Le resource che non compaiono nel menù non compaiono nemmeno nella ricerca globale [Ticket 333]
     */
    public static function canGloballySearch(): bool
    {
        return parent::canGloballySearch() && MenuTree::contains(static::class);
    }

    public static function getGlobalSearchResultUrl(Model $record): ?string
    {
        if (static::hasPage('view') && static::canView($record)) {
            return static::getUrl('view', ['record' => $record]);
        }

        return null;
    }
}
