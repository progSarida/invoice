<?php

namespace App\Filament\Exports\Jobs;

use App\Filament\Exports\Contracts\HasXlsxColumnTypes;
use App\Filament\Exports\Enums\XlsxColumnType;
use Filament\Actions\Exports\Jobs\CreateXlsxFile as BaseCreateXlsxFile;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\File;
use Illuminate\Support\Str;
use League\Csv\Reader as CsvReader;
use League\Csv\Statement;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Sostituisce il job di Filament che crea l'XLSX dal CSV (registrato in AppServiceProvider).
 * Filament scrive ogni cella come testo: qui le colonne che l'exporter dichiara come importi
 * o date diventano numeri e date veri di Excel, formattati (Ticket 266).
 * Il resto è identico al job originale.
 */
class CreateXlsxFile extends BaseCreateXlsxFile
{
    public function handle(): void
    {
        $disk = $this->export->getFileDisk();

        $writer = app(Writer::class);
        $writer->openToFile($temporaryFile = tempnam(sys_get_temp_dir(), $this->export->file_name));

        $csvDelimiter = $this->exporter::getCsvDelimiter();

        $columnTypes = $this->getColumnTypesByIndex();

        $dataRowCount = 0;  // righe di dati scritte, per la riga dei totali

        $writeRowsFromFile = function (string $file, ?Style $style = null, bool $isHeader = false) use ($csvDelimiter, $disk, $writer, $columnTypes, &$dataRowCount) {
            $csvReader = CsvReader::from($disk->readStream($file));     // createFromStream() del job originale è deprecato da league/csv 9.27
            $csvReader->setDelimiter($csvDelimiter);
            $csvResults = (new Statement)->process($csvReader);

            foreach ($csvResults->getRecords() as $row) {
                if (! $isHeader) {
                    $dataRowCount++;
                }

                if ($isHeader || empty($columnTypes)) {
                    $writer->addRow(Row::fromValues($row, $style));

                    continue;
                }

                $cells = [];

                foreach (array_values($row) as $index => $value) {
                    $type = $columnTypes[$index] ?? null;

                    if ($type === null || ! is_string($value)) {
                        $cells[] = Cell::fromValue($value);

                        continue;
                    }

                    $converted = $type->convert($value);

                    // il formato numero/data si applica solo se la conversione è riuscita
                    $cells[] = is_string($converted)
                        ? Cell::fromValue($converted)
                        : Cell::fromValue($converted, $type->getStyle());
                }

                $writer->addRow(new Row($cells, $style));
            }
        };

        $cellStyle = $this->exporter->getXlsxCellStyle();

        $writeRowsFromFile(
            $this->export->getFileDirectory() . DIRECTORY_SEPARATOR . 'headers.csv',
            $this->exporter->getXlsxHeaderCellStyle() ?? $cellStyle,
            true,
        );

        foreach ($disk->files($this->export->getFileDirectory()) as $file) {
            if (str($file)->endsWith('headers.csv')) {
                continue;
            }

            if (! str($file)->endsWith('.csv')) {
                continue;
            }

            $writeRowsFromFile($file, $cellStyle);
        }

        $this->writeTotalsRow($writer, $columnTypes, $dataRowCount);

        $writer->close();

        $disk->putFileAs(
            $this->export->getFileDirectory(),
            new File($temporaryFile),
            "{$this->export->file_name}.xlsx",
            Filesystem::VISIBILITY_PRIVATE,
        );

        unlink($temporaryFile);
    }

    /**
     * Dopo i dati: due righe vuote e la riga dei totali, con una formula SOMMA sotto ogni colonna di importo.
     * La formula (invece del valore) si aggiorna se in Excel si correggono i dati; le righe vuote tengono
     * il totale fuori dall'area che Excel considera per filtri e ordinamenti.
     * Nessuna riga se non ci sono dati o colonne di importo tra quelle esportate.
     *
     * @param  array<int, XlsxColumnType>  $columnTypes
     */
    protected function writeTotalsRow(Writer $writer, array $columnTypes, int $dataRowCount): void
    {
        $moneyColumns = array_keys(array_filter($columnTypes, fn (XlsxColumnType $type) => $type === XlsxColumnType::Money));

        if ($dataRowCount === 0 || empty($moneyColumns)) {
            return;
        }

        $firstDataRow = 2;  // riga 1: intestazioni
        $lastDataRow = $dataRowCount + 1;

        $cells = [];

        for ($index = 0; $index < count($this->columnMap); $index++) {
            if (in_array($index, $moneyColumns, true)) {
                $column = Coordinate::stringFromColumnIndex($index + 1);
                $cells[] = Cell::fromValue(
                    "=SUM({$column}{$firstDataRow}:{$column}{$lastDataRow})",   // nel file la formula è in inglese, Excel la mostra come SOMMA
                    XlsxColumnType::Money->getStyle()->setFontBold(),
                );
            } elseif ($index === 0) {
                $cells[] = Cell::fromValue('Totale', (new Style())->setFontBold());
            } else {
                $cells[] = Cell::fromValue(null);
            }
        }

        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(new Row($cells));
    }

    /**
     * Posizione della colonna nel CSV => tipo.
     * Il CSV ha le colonne nell'ordine di columnMap (quelle scelte nella modale di export).
     *
     * @return array<int, XlsxColumnType>
     */
    protected function getColumnTypesByIndex(): array
    {
        if (! $this->exporter instanceof HasXlsxColumnTypes) {
            return [];
        }

        $declared = $this->exporter::getXlsxColumnTypes();
        $types = [];

        foreach (array_keys($this->columnMap) as $index => $columnName) {
            foreach ($declared as $pattern => $type) {
                if (Str::is($pattern, $columnName)) {
                    $types[$index] = $type;

                    break;
                }
            }
        }

        return $types;
    }
}
