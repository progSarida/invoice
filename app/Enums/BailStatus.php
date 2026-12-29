<?php

namespace App\Enums;
use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

enum BailStatus: string implements HasLabel
{
    case TO_PAY = "to_pay";                                         // da pagare [Ticket 229]
    case PAYED = "payed";
    case EXPIRING = "expiring";                                     // non più selezionabile: dipende dalle date [Ticket 229]
    case EXPIRED = "expired";                                       // non più selezionabile: dipende dalle date [Ticket 229]
    case RELEASED = "released";                                     // non più selezionabile: lo svincolo è la casella 'Svincolata' del rinnovo [Ticket 229]

    public function getLabel(): string
    {
        return match($this) {
            self::TO_PAY => 'Da pagare',
            self::PAYED => 'Pagata',
            self::EXPIRING => 'In scadenza',
            self::EXPIRED => 'Scaduta',
            self::RELEASED => 'Svincolata',

        };
    }

    /**
     * Stati di pagamento selezionabili nel rinnovo della polizza [Ticket 229]
     */
    public static function paymentOptions(): array
    {
        return [
            self::TO_PAY->value => self::TO_PAY->getLabel(),
            self::PAYED->value => self::PAYED->getLabel(),
        ];
    }
}
