<?php

namespace App\Ssp;

use PhpOffice\PhpSpreadsheet\Spreadsheet;

class HivestackExporter extends BaseExporter
{
    public function __construct()
    {
        $this->sspName = 'hivestack';
        $this->templatePath = __DIR__ . '/../../SSPs/Hivestack/Updated_20260714_175322_Retail Media (16Jun26) - Hivestack Master Inventory Management Spreadsheet.xlsx';
    }

    protected function writeExcel(array $records, string $filepath): void
    {
        $spreadsheet = $this->loadTemplate() ?? new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $row = 5;
        foreach ($records as $record) {
            $sheet->setCellValue("A$row", $record['hivestack_api_key'] ?: $record['planning_code']);
            $sheet->setCellValue("B$row", $record['display_name'] ?: $record['planning_code']);
            $sheet->setCellValue("C$row", $record['venue'] ?: $record['venue_name']);
            $sheet->setCellValue("D$row", $record['city']);
            $sheet->setCellValue("E$row", $record['state']);
            $sheet->setCellValue("F$row", $record['latitude']);
            $sheet->setCellValue("G$row", $record['longitude']);
            $sheet->setCellValue("H$row", $record['resolution_width'] . 'x' . $record['resolution_height']);
            $sheet->setCellValue("I$row", $record['screen_type'] ?: 'Indoor');
            $sheet->setCellValue("J$row", $record['network']);
            $row++;
        }

        $this->saveSpreadsheet($spreadsheet, $filepath);
    }
}
