<?php

namespace App\Filament\Exports\Enums;

use OpenSpout\Common\Entity\Style\Style;

/**
 * Tipo di dato di una colonna nell'export XLSX.
 * Filament genera l'XLSX a partire dal CSV, quindi tutte le celle arriverebbero come testo:
 * le colonne tipizzate vengono convertite in numeri/date veri di Excel (Ticket 266).
 */
enum XlsxColumnType
{
    case Money;     // importo: numero con 2 decimali e separatore delle migliaia
    case Date;      // data senza ora
    case DateTime;  // data con ora

    public function getStyle(): Style
    {
        return (new Style())->setFormat(match ($this) {
            self::Money => '#,##0.00',
            self::Date => 'dd/mm/yyyy',
            self::DateTime => 'dd/mm/yyyy hh:mm:ss',
        });
    }

    /**
     * Converte il valore letto dal CSV nel tipo della colonna.
     * Se il valore non è interpretabile (vuoto, 'N/D', ...) viene lasciato com'è.
     */
    public function convert(string $value): float|\DateTimeImmutable|string
    {
        $trimmed = trim($value);

        if ($trimmed === '') {
            return $value;
        }

        return match ($this) {
            self::Money => self::toNumber($trimmed) ?? $value,
            self::Date => self::toDate($trimmed, false) ?? $value,
            self::DateTime => self::toDate($trimmed, true) ?? $value,
        };
    }

    /**
     * Accetta sia il formato italiano (1.234,56 / 1234,56) sia quello col punto decimale (1234.56).
     */
    private static function toNumber(string $value): ?float
    {
        $value = str_replace(['€', ' ', "\u{00A0}"], '', $value);

        if (! preg_match('/^[-+]?[\d.,]+$/', $value)) {
            return null;
        }

        if (str_contains($value, ',')) {
            // virgola decimale: i punti sono separatori delle migliaia
            $value = str_replace(['.', ','], ['', '.'], $value);
        } elseif (substr_count($value, '.') > 1) {
            // più punti senza virgola: sono tutti separatori delle migliaia
            $value = str_replace('.', '', $value);
        }

        return is_numeric($value) ? round((float) $value, 2) : null;
    }

    private static function toDate(string $value, bool $withTime): ?\DateTimeImmutable
    {
        $formats = $withTime
            ? ['!Y-m-d H:i:s', '!Y-m-d H:i', '!d/m/Y H:i:s', '!d/m/Y H:i', '!d/m/Y', '!d-m-Y', '!Y-m-d']
            : ['!d/m/Y', '!d-m-Y', '!Y-m-d', '!Y-m-d H:i:s', '!d/m/Y H:i:s'];

        foreach ($formats as $format) {
            $date = \DateTimeImmutable::createFromFormat($format, $value);
            $errors = \DateTimeImmutable::getLastErrors();

            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $withTime ? $date : $date->setTime(0, 0);
            }
        }

        return null;
    }
}
