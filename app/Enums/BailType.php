<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

enum BailType: string implements HasLabel
{
    case INSURANCE = "insurance";
    case BAIL = "bail";                                             // cauzione definitiva: resta in essere finché non viene svincolata
    case PROVISIONAL_BAIL = "provisional_bail";                     // cauzione provvisoria: non necessita di svincolo [Ticket 105]

    public function getLabel(): string
    {
        return match($this) {
            self::INSURANCE => 'Assicurazione',
            self::BAIL => 'Cauzione definitiva',
            self::PROVISIONAL_BAIL => 'Cauzione provvisoria',
        };
    }

    /**
     * Cauzione, definitiva o provvisoria: ha premio iniziale e premio per rinnovo
     */
    public function isBail(): bool
    {
        return in_array($this, [self::BAIL, self::PROVISIONAL_BAIL], true);
    }

    /**
     * Solo la cauzione definitiva resta in essere dopo la scadenza finché non viene svincolata
     */
    public function requiresRelease(): bool
    {
        return $this === self::BAIL;
    }
}
