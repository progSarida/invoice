<?php

namespace App\Filament\Exports\Contracts;

use App\Filament\Exports\Enums\XlsxColumnType;

/**
 * Exporter che dichiarano il tipo delle proprie colonne per l'XLSX (Ticket 266).
 */
interface HasXlsxColumnTypes
{
    /**
     * Nome colonna => tipo. Il nome accetta il carattere jolly '*' (es. 'item_*_amount').
     * Le colonne non elencate restano testo.
     *
     * @return array<string, XlsxColumnType>
     */
    public static function getXlsxColumnTypes(): array;
}
