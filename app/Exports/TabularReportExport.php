<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * One sheet, string-typed cells: keeps NIK leading zeros, HH:mm values, dates and
 * "lat,lng" intact for spreadsheet export, and keeps sanitised cells literal.
 */
class TabularReportExport extends StringValueBinder implements FromArray, WithColumnWidths, WithCustomValueBinder, WithHeadings, WithStyles, WithTitle
{
    /**
     * @param  list<string>  $headings
     * @param  list<list<string>>  $rows
     * @param  array<string, int>  $customColumnWidths  Column letter => width; empty keeps the default 22.
     * @param  list<string>  $textColumns  Column letters formatted as Text so typed digits keep leading zeros.
     */
    public function __construct(
        private readonly string $sheetTitle,
        private readonly array $headings,
        private readonly array $rows,
        private readonly array $customColumnWidths = [],
        private readonly array $textColumns = [],
    ) {}

    /**
     * @return list<list<string>>
     */
    public function array(): array
    {
        return $this->rows;
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return $this->headings;
    }

    public function title(): string
    {
        return $this->sheetTitle;
    }

    /**
     * Fixed widths instead of auto-sizing (which scans every cell).
     *
     * @return array<string, int>
     */
    public function columnWidths(): array
    {
        if ($this->customColumnWidths !== []) {
            return $this->customColumnWidths;
        }

        $widths = [];
        foreach (array_keys($this->headings) as $index) {
            $widths[Coordinate::stringFromColumnIndex($index + 1)] = 22;
        }

        return $widths;
    }

    /**
     * @return array<int, array<string, array<string, bool>>>
     */
    public function styles(Worksheet $sheet): array
    {
        foreach ($this->textColumns as $column) {
            // 1000 rows covers the 500-row import limit without styling a whole column.
            $sheet->getStyle("{$column}2:{$column}1000")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        }

        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
