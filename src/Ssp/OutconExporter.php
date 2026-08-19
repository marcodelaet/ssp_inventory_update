<?php

namespace App\Ssp;

use PhpOffice\PhpSpreadsheet\Spreadsheet;

class OutconExporter extends BaseExporter
{
    public function __construct()
    {
        $this->sspName = 'outcon';
        $this->templatePath = __DIR__ . '/../../SSPs/Outcon/Planilha POD\'s (Retail Media) - Mar25.xlsx';
    }

    protected function writeExcel(array $records, string $filepath): void
    {
        $spreadsheet = $this->loadTemplate() ?? new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $row = 3;
        foreach ($records as $record) {
            $sheet->setCellValue("A$row", $record['outcon_publisher_id'] ?: $record['planning_code']);
            $sheet->setCellValue("B$row", $record['planning_code']);
            $sheet->setCellValue("C$row", $record['display_name'] ?: $record['planning_code']);
            $sheet->setCellValue("D$row", $record['venue'] ?: $record['venue_name']);
            $sheet->setCellValue("E$row", $record['network']);
            $sheet->setCellValue("F$row", $record['city']);
            $sheet->setCellValue("G$row", $record['address']);
            $sheet->setCellValue("H$row", $record['latitude']);
            $sheet->setCellValue("I$row", $record['longitude']);
            $sheet->setCellValue("J$row", $record['cpm']);
            $sheet->setCellValue("K$row", $record['loop_seconds']);
            $sheet->setCellValue("AK$row", $record['resolution_width']);
            $sheet->setCellValue("AL$row", $record['resolution_height']);
            $sheet->setCellValue("AT$row", $record['outcon_screen_id'] ?: $record['planning_code']);
            $row++;
        }

        $this->saveSpreadsheet($spreadsheet, $filepath);
    }
}
