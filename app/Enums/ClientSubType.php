<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ClientSubType: string implements HasLabel
{
    case EMPTY = '';
    case COMPANY = 'company';
    case MAN = 'man';
    case WOMAN = 'woman';
    case PROFESSIONAL = 'professional';
    case CITY = 'city';
    case UNION = 'union';
    case FEDERATION = 'federation';
    case PROVINCE = 'province';
    case OTHER_PRIVATE = 'other_private';                                   // [Ticket 317]
    case OTHER_PUBLIC = 'other_public';                                     // [Ticket 317]

    public function getLabel(): string
    {
        return match($this) {
            self::EMPTY => '',
            self::COMPANY => 'Azienda',
            self::MAN => 'Uomo',
            self::WOMAN => 'Donna',
            self::PROFESSIONAL => 'Professionista',
            self::CITY => 'Comune',
            self::UNION => 'Unione di comuni',
            self::FEDERATION => 'Federazione di comuni',
            self::PROVINCE => 'Provincia',
            // etichetta completa dove i sottotipi compaiono tutti insieme (filtri, PDF); con il tipo scelto è solo "Altro" [Ticket 317]
            self::OTHER_PRIVATE => 'Altro (privato)',
            self::OTHER_PUBLIC => 'Altro (PA)',
        };
    }

    /**
     * Etichetta dentro l'elenco di un solo tipo: i due "Altro" non serve distinguerli [Ticket 317]
     */
    public function getShortLabel(): string
    {
        return match($this) {
            self::OTHER_PRIVATE, self::OTHER_PUBLIC => 'Altro',
            default => $this->getLabel(),
        };
    }

    public function getType(): ?string
    {
        return match ($this) {
            // self::COMPANY, self::MAN, self::WOMAN, self::PROFESSIONAL, self::EMPTY => ClientType::PRIVATE->value,
            // self::CITY, self::UNION, self::FEDERATION, self::PROVINCE => ClientType::PUBLIC->value,
            self::COMPANY, self::MAN, self::WOMAN, self::PROFESSIONAL, self::EMPTY, self::OTHER_PRIVATE => ClientType::PRIVATE->value,     // [Ticket 317]
            self::CITY, self::UNION, self::FEDERATION, self::PROVINCE, self::OTHER_PUBLIC => ClientType::PUBLIC->value,                    // [Ticket 317]
            default => null,
        };
    }

    public static function groupedByType(): array
    {
        return [
            'private' => [
                self::EMPTY,
                self::COMPANY,
                self::MAN,
                self::WOMAN,
                self::PROFESSIONAL,
                self::OTHER_PRIVATE,                                        // [Ticket 317]
            ],
            'public' => [
                self::CITY,
                self::UNION,
                self::FEDERATION,
                self::PROVINCE,
                self::OTHER_PUBLIC,                                         // [Ticket 317]
            ],
        ];
    }

    public static function optionsForType(?string $categoria): array
    {
        if($categoria == '')
            return collect(self::cases())
                ->mapWithKeys(fn($case) => [$case->value => $case->getLabel()])
                ->toArray();
        else
            return collect(self::groupedByType()[$categoria] ?? [])
                // ->mapWithKeys(fn($case) => [$case->value => $case->getLabel()])
                ->mapWithKeys(fn($case) => [$case->value => $case->getShortLabel()])          // con il tipo scelto basta "Altro" [Ticket 317]
                ->toArray();
    }

    public function getRecipient(): string
    {
        return match($this) {
            self::EMPTY => 'Spett. le',
            self::COMPANY => 'Spett. le ditta',
            self::MAN => 'Egr. signore',
            self::WOMAN => 'Egr. signora',
            self::PROFESSIONAL => 'Spett. le',
            self::CITY => 'Spett. le Comune di',
            self::UNION => 'Spett. le',
            self::FEDERATION => 'Spett. le',
            self::PROVINCE => 'Spett. le Provincia di',
            self::OTHER_PRIVATE, self::OTHER_PUBLIC => 'Spett. le',         // [Ticket 317]
        };
    }

    public function isCompany(){
        return $this === self::COMPANY;
    }

    public function isPerson(){
        return $this === self::MAN || $this === self::WOMAN;
    }

    public function isProfessional(){
        return $this === self::PROFESSIONAL;
    }

    public function isPublic(){
        // return $this === self::CITY || $this === self::UNION || $this === self::FEDERATION || $this === self::PROVINCE;
        return $this === self::CITY || $this === self::UNION || $this === self::FEDERATION || $this === self::PROVINCE || $this === self::OTHER_PUBLIC;     // [Ticket 317]
    }
}
