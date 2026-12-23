<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Shared guards for the HR Excel imports: bounded sheet reads, capped error lists
 * and detection of numeric cells that already lost their leading zeros.
 */
final class ExcelImportGuard
{
    public const MAX_ERRORS = 50;

    private const MAX_ZIP_ENTRIES = 200;

    private const MAX_UNCOMPRESSED_BYTES = 30 * 1024 * 1024;

    /**
     * Load the first sheet of an uploaded .xlsx after rejecting non-zip files and zip bombs
     * (a 2 MB upload can otherwise inflate to gigabytes of sheet XML before the row filter applies).
     *
     * @throws \RuntimeException
     */
    public static function loadFirstSheet(string $path, int $maxRow, string $lastColumn): Worksheet
    {
        self::assertSafeArchive($path);

        return self::reader($maxRow, $lastColumn)->load($path)->getSheet(0);
    }

    private static function assertSafeArchive(string $path): void
    {
        $zip = new \ZipArchive;

        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException('Bukan arsip xlsx yang valid.');
        }

        try {
            if ($zip->numFiles > self::MAX_ZIP_ENTRIES) {
                throw new \RuntimeException('Arsip xlsx memiliki terlalu banyak entri.');
            }

            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $total += (int) ($zip->statIndex($i)['size'] ?? 0);
            }

            if ($total > self::MAX_UNCOMPRESSED_BYTES) {
                throw new \RuntimeException('Isi arsip xlsx terlalu besar setelah diekstrak.');
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Reader that only loads rows 1..$maxRow and columns A..$lastColumn.
     */
    public static function reader(int $maxRow, string $lastColumn): XlsxReader
    {
        $reader = new XlsxReader;
        $reader->setReadDataOnly(true);
        $reader->setReadFilter(new class($maxRow, Coordinate::columnIndexFromString($lastColumn)) implements IReadFilter
        {
            public function __construct(private readonly int $maxRow, private readonly int $lastColumnIndex) {}

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row <= $this->maxRow && Coordinate::columnIndexFromString($columnAddress) <= $this->lastColumnIndex;
            }
        });

        return $reader;
    }

    /**
     * @param  list<string>  $errors
     * @return list<string>
     */
    public static function capErrors(array $errors): array
    {
        if (count($errors) <= self::MAX_ERRORS) {
            return $errors;
        }

        $extra = count($errors) - self::MAX_ERRORS;
        $errors = array_slice($errors, 0, self::MAX_ERRORS);
        $errors[] = "... dan {$extra} error lainnya.";

        return $errors;
    }

    /**
     * True when the cell holds a number (digits-only text typed into a General cell), which
     * silently drops leading zeros.
     */
    public static function isNumericCell(Worksheet $sheet, int $column, int $row): bool
    {
        if (! $sheet->cellExists([$column, $row])) {
            return false;
        }

        $cell = $sheet->getCell([$column, $row]);

        return $cell->getDataType() === DataType::TYPE_NUMERIC && $cell->getValue() !== null && $cell->getValue() !== '';
    }
}
