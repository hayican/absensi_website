<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class MultiSheetReportExport implements Export, WithMultipleSheets
{
    /**
     * @param  list<TabularReportExport>  $sheets
     */
    public function __construct(private readonly array $sheets) {}

    /**
     * @return list<TabularReportExport>
     */
    public function sheets(): array
    {
        return $this->sheets;
    }
}
