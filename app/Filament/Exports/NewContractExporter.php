<?php
namespace App\Filament\Exports;
use App\Filament\Exports\Contracts\HasXlsxColumnTypes;
use App\Filament\Exports\Enums\XlsxColumnType;
use App\Models\NewContract;
use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;

class NewContractExporter extends Exporter implements HasXlsxColumnTypes
{
    protected static ?string $model = NewContract::class;

    // Colonne esportate in XLSX come numeri/date veri di Excel (Ticket 266)
    public static function getXlsxColumnTypes(): array
    {
        return [
            'amount' => XlsxColumnType::Money,
            'start_validity_date' => XlsxColumnType::Date,
            'end_validity_date' => XlsxColumnType::Date,
            'latest_contract_detail_date' => XlsxColumnType::Date,
            'created_at' => XlsxColumnType::DateTime,
            'updated_at' => XlsxColumnType::DateTime,
        ];
    }

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('id')
                ->label('ID'),
            ExportColumn::make('company.name')
                ->label('Azienda'),
            ExportColumn::make('client.denomination')
                ->label('Cliente'),
            ExportColumn::make('tax_types') // MODIFICA: Rinominato da 'tax_type' a 'tax_types'
                ->label('Entrate')
                ->formatStateUsing(function ($state) {
                    return !empty($state) ? implode(', ', $state) : 'N/A'; // MODIFICA: Unisce le etichette con virgola
                }),
            ExportColumn::make('start_validity_date')
                ->label('Inizio contratto')
                ->formatStateUsing(fn ($state) => $state ? \Carbon\Carbon::parse($state)->format('d/m/Y') : null),
            ExportColumn::make('end_validity_date')
                ->label('Fine contratto')
                ->formatStateUsing(fn ($state) => $state ? \Carbon\Carbon::parse($state)->format('d/m/Y') : null),
            ExportColumn::make('accrualType.name')
                ->label('Competenza'),
            ExportColumn::make('payment_type')
                ->label('Tipo pagamento')
                ->formatStateUsing(fn ($state) => $state?->getLabel() ?? null),
            ExportColumn::make('cig_code')
                ->label('CIG'),
            ExportColumn::make('cup_code')
                ->label('CUP'),
            ExportColumn::make('office_code')
                ->label('Codice ufficio'),
            ExportColumn::make('office_name')
                ->label('Nome ufficio'),
            ExportColumn::make('amount')
                ->label('Importo')
                ->formatStateUsing(fn ($state) => is_numeric($state) ? number_format($state, 2, ',', '.') : $state),
            ExportColumn::make('latest_contract_detail_number')
                ->label('Numero contratto')
                ->formatStateUsing(function ($record) {
                    $latestDetail = $record->contractDetails()->orderBy('created_at', 'desc')->first();
                    return $latestDetail?->number ?? 'N/A';
                }),
            ExportColumn::make('latest_contract_detail_type')
                ->label('Tipo contratto')
                ->formatStateUsing(function ($record) {
                    $latestDetail = $record->contractDetails()->orderBy('created_at', 'desc')->first();
                    return $latestDetail?->contract_type?->getLabel() ?? 'N/A';
                }),
            ExportColumn::make('latest_contract_detail_date')
                ->label('Data contratto')
                ->formatStateUsing(function ($record) {
                    $latestDetail = $record->contractDetails()->orderBy('created_at', 'desc')->first();
                    return $latestDetail?->date?->format('d/m/Y') ?? 'N/A';
                }),
            ExportColumn::make('latest_contract_detail_description')
                ->label('Descrizione')
                ->formatStateUsing(function ($record) {
                    $latestDetail = $record->contractDetails()->orderBy('created_at', 'desc')->first();
                    return $latestDetail?->description ?? 'N/A';
                }),
            ExportColumn::make('created_at')->enabledByDefault(false),
            ExportColumn::make('updated_at')->enabledByDefault(false),
        ];
    }

    // public static function getCompletedNotificationBody(Export $export): string
    // {
    //     $body = 'Your new contract export has completed and ' . number_format($export->successful_rows) . ' ' . str('row')->plural($export->successful_rows) . ' exported.';
    //     if ($failedRowsCount = $export->getFailedRowsCount()) {
    //         $body .= ' ' . number_format($failedRowsCount) . ' ' . str('row')->plural($failedRowsCount) . ' failed to export.';
    //     }
    //     return $body;
    // }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $append1 = $export->successful_rows === 1 ? 'riga è stata' : 'righe sono state';
        $failedRowsCount = $export->getFailedRowsCount();
        $append2 = $export->successful_rows === 1 ? 'riga ha ' : 'righe hanno';
        $body = 'L\'esportazione dei contratti è stata completata e ' . number_format($export->successful_rows) . ' ' . $append1 . ' esportate.';

        if ($failedRowsCount) {
            $body .= '<br>' . number_format($failedRowsCount) . ' ' . $append2 . ' fallito l\'esportazione.';
        }

        return $body;
    }
}
