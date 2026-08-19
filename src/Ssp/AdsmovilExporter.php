<?php

namespace App\Ssp;

use PhpOffice\PhpSpreadsheet\Spreadsheet;

class AdsmovilExporter extends BaseExporter
{
    public function __construct()
    {
        $this->sspName = 'adsmovil';
        $this->templatePath = __DIR__ . '/../../SSPs/Adsmovil/new_upload_inventario_adsmovil_20260729.xlsx';
    }

    protected function writeExcel(array $records, string $filepath): void
    {
        $spreadsheet = $this->loadTemplate() ?? new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $headers = [
            'Inventory ID/UUID', 'Board Name', 'Display Name', 'Ref ID', 'Screen Facing',
            'Board Format', 'Category', 'Latitude', 'Longitude', 'Country', 'State', 'District',
            'Active', 'Available', 'No of Panels', 'No of Screens',
            'Resolution Width (Panel 1 - px)', 'Resolution Height (Panel 1 - px)',
            'Panel Width (Panel 1 - ft)', 'Panel Height (Panel 1 - ft)',
            'Description', 'Screen Start Time', 'Screen End Time',
            'Loop Duration (Secs)', 'Spot Duration (Secs)', 'Spots / Hour',
            'No.of Clients', 'Maximum Spots Per Day', 'Minimum Spots Per Day',
            'Mode of Operation', 'Currency (Local)', 'Selling Rate (Monthly)',
            'Venue Type', 'Media Owner', 'Site Description', 'Floor CPM',
        ];

        $headerRow = 3;
        foreach ($headers as $i => $header) {
            $sheet->setCellValueByColumnAndRow($i + 1, $headerRow, $header);
        }

        $row = $headerRow + 1;
        foreach ($records as $record) {
            $sheet->setCellValue("A$row", $record['adsmovil_uuid'] ?: 'New Inventory');
            $sheet->setCellValue("B$row", $record['planning_code']);
            $sheet->setCellValue("C$row", $record['display_name'] ?: $record['planning_code']);
            $sheet->setCellValue("D$row", 'Face1');
            $sheet->setCellValue("E$row", 'PUBLIC');
            $sheet->setCellValue("F$row", $record['format'] ?: 'LED TV');
            $sheet->setCellValue("G$row", $record['screen_type'] ?: 'INDOOR');
            $sheet->setCellValue("H$row", $record['latitude']);
            $sheet->setCellValue("I$row", $record['longitude']);
            $sheet->setCellValue("J$row", 'Brazil');
            $sheet->setCellValue("K$row", $record['state'] ?: 'São Paulo');
            $sheet->setCellValue("L$row", $record['city']);
            $sheet->setCellValue("M$row", 'true');
            $sheet->setCellValue("N$row", 'YES');
            $sheet->setCellValue("O$row", 1);
            $sheet->setCellValue("P$row", 1);
            $sheet->setCellValue("Q$row", $record['resolution_width']);
            $sheet->setCellValue("R$row", $record['resolution_height']);
            $sheet->setCellValue("S$row", $record['panel_width_ft']);
            $sheet->setCellValue("T$row", $record['panel_height_ft']);
            $sheet->setCellValue("U$row", $record['planning_code']);
            $sheet->setCellValue("X$row", '07:00:00');
            $sheet->setCellValue("Y$row", '22:00:00');
            $sheet->setCellValue("Z$row", $record['loop_seconds'] ?: 120);
            $sheet->setCellValue("AA$row", 10);
            $sheet->setCellValue("AB$row", $record['spots_per_hour'] ?: 30);
            $sheet->setCellValue("AF$row", 'Loop Based');
            $sheet->setCellValue("AJ$row", 'Brazilian Real');
            $sheet->setCellValue("AK$row", $record['monthly_rate']);
            $sheet->setCellValue("AM$row", $record['network']);
            $sheet->setCellValue("AO$row", $record['cpm']);
            $row++;
        }

        $this->saveSpreadsheet($spreadsheet, $filepath);
    }
}
