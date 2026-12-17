<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Reports;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InstitutionalSpreadsheetExporter
{
    private const HEADER_FONT_COLOR = 'FF0B5578';

    private const ALTERNATE_ROW_COLOR = 'FFF3F7FA';

    public function download(
        string $filename,
        string $sheetName,
        array $headers,
        callable $appendRows
    ): StreamedResponse {
        if ($headers === []) {
            throw new \InvalidArgumentException('El reporte debe incluir al menos una columna.');
        }

        $path = tempnam(sys_get_temp_dir(), 'cefam-xlsx-');
        if ($path === false) {
            throw new RuntimeException('No fue posible preparar el archivo Excel.');
        }

        $lastColumn = count($headers) - 1;
        $writer = new Writer;
        $writerOpened = false;
        $finished = false;

        try {
            $writer->openToFile($path);
            $writerOpened = true;

            $sheet = $writer->getCurrentSheet();
            $sheet->setName($sheetName);
            $sheet->setSheetView(new SheetView(showGridLines: false, freezeRow: 2));

            foreach ($headers as $index => $header) {
                $sheet->setColumnWidth(
                    (float) min(36, max(14, mb_strlen((string) $header) + 3)),
                    $index + 1
                );
            }

            $headerStyle = new Style(
                fontBold: true,
                fontSize: 10,
                fontColor: self::HEADER_FONT_COLOR,
                fontName: 'Arial',
                cellAlignment: CellAlignment::LEFT,
                shouldWrapText: true,
                backgroundColor: 'FFFFFFFF'
            );
            $rowStyle = new Style(
                fontSize: 10,
                fontColor: 'FF243746',
                fontName: 'Arial',
                shouldWrapText: true
            );
            $alternateRowStyle = $rowStyle->withBackgroundColor(self::ALTERNATE_ROW_COLOR);

            $writer->addRow(Row::fromValuesWithStyle(array_values($headers), $headerStyle, height: 32));

            $writtenRows = 0;
            $appendRows(function (array $values) use (
                $writer,
                $rowStyle,
                $alternateRowStyle,
                $headers,
                &$writtenRows
            ): void {
                if (count($values) !== count($headers)) {
                    throw new \LogicException('La cantidad de datos no coincide con las columnas del reporte.');
                }

                $style = $writtenRows % 2 === 0 ? $rowStyle : $alternateRowStyle;
                $safeValues = array_map([SpreadsheetValueSanitizer::class, 'spreadsheetSafe'], $values);
                $writer->addRow(Row::fromValuesWithStyle($safeValues, $style, height: 24));
                $writtenRows++;
            });

            $sheet->setAutoFilter(new AutoFilter(
                fromColumnIndex: 0,
                fromRow: 1,
                toColumnIndex: $lastColumn,
                toRow: max(1, $writtenRows + 1)
            ));

            $writer->close();
            $writerOpened = false;
            $finished = true;
        } finally {
            if (! $finished) {
                try {
                    if ($writerOpened) {
                        $writer->close();
                    }
                } finally {
                    if (is_file($path) && ! unlink($path)) {
                        throw new RuntimeException('No fue posible limpiar el archivo Excel temporal.');
                    }
                }
            }
        }

        return response()->streamDownload(static function () use ($path): void {
            try {
                $stream = fopen($path, 'rb');
                if ($stream === false) {
                    throw new RuntimeException('No fue posible leer el archivo Excel generado.');
                }

                try {
                    if (fpassthru($stream) === false) {
                        throw new RuntimeException('No fue posible transmitir el archivo Excel generado.');
                    }
                } finally {
                    fclose($stream);
                }
            } finally {
                if (is_file($path) && ! unlink($path)) {
                    throw new RuntimeException('No fue posible limpiar el archivo Excel temporal.');
                }
            }
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
