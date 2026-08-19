<?php

namespace App\Ssp;

use PhpOffice\PhpSpreadsheet\Spreadsheet;

class AdmoohExporter extends BaseExporter
{
    public function __construct()
    {
        $this->sspName = 'admooh';
        $this->templatePath = __DIR__ . '/../../SSPs/Admooh/adMooH Bulk Import Base v2.0_20260716.xlsx';
    }

    protected function writeExcel(array $records, string $filepath): void
    {
        $spreadsheet = $this->loadTemplate() ?? new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $row = 2;
        foreach ($records as $record) {
            $sheet->setCellValue("A$row", $record['planning_code']);
            $sheet->setCellValue("B$row", $record['slots_per_loop'] ?: 2);
            $sheet->setCellValue("C$row", $record['loop_seconds'] ?: 520);
            $sheet->setCellValue("D$row", 30);
            $sheet->setCellValue("E$row", $record['display_name'] ?: $record['planning_code']);
            $sheet->setCellValue("F$row", 1);
            $sheet->setCellValue("G$row", $record['planning_code']);
            $sheet->setCellValue("H$row", $record['latitude']);
            $sheet->setCellValue("I$row", $record['longitude']);
            $sheet->setCellValue("Q$row", $record['city']);
            $sheet->setCellValue("R$row", $record['state']);
            $sheet->setCellValue("S$row", $record['address']);
            $sheet->setCellValue("V$row", $record['network']);
            $row++;
        }

        $this->saveSpreadsheet($spreadsheet, $filepath);
    }
}
