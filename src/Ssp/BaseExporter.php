<?php

namespace App\Ssp;

use App\Database;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\IOFactory;

abstract class BaseExporter
{
    protected string $sspName;
    protected string $templatePath;

    public function export(?array $filters = null): array
    {
        $records = $this->getLinkedRecords($filters);
        $filename = $this->generateFilename();
        $exportPath = $this->getExportPath();

        if (!is_dir($exportPath)) {
            mkdir($exportPath, 0755, true);
        }

        $filepath = $exportPath . '/' . $filename;
        $this->writeExcel($records, $filepath);

        $this->logExport($filename, count($records), $filters);

        return [
            'filename' => $filename,
            'filepath' => $filepath,
            'total_rows' => count($records),
            'download_url' => 'storage/exports/' . $filename,
        ];
    }

    abstract protected function writeExcel(array $records, string $filepath): void;

    protected function getLinkedRecords(?array $filters): array
    {
        $db = Database::getConnection();
        $sql = 'SELECT p.*, o.player_name, o.player_id, o.adsmovil_uuid, o.hivestack_api_key,
                       o.outcon_publisher_id, o.outcon_screen_id, o.venue_name, o.location,
                       o.screen_brand, o.screen_model, o.resolution,
                       i.player_id as invian_id, i.unit_code, i.face, i.network as invian_network
                FROM planning_screens p
                LEFT JOIN screen_links sl ON p.id = sl.planning_id
                LEFT JOIN onsign_screens o ON sl.onsign_id = o.id
                LEFT JOIN invian_screens i ON sl.invian_id = i.id
                WHERE p.is_active = 1';

        $params = [];
        if (!empty($filters['network'])) {
            $sql .= ' AND p.network = ?';
            $params[] = $filters['network'];
        }
        if (!empty($filters['city'])) {
            $sql .= ' AND p.city = ?';
            $params[] = $filters['city'];
        }

        $sql .= ' ORDER BY p.planning_code';
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    protected function loadTemplate(): ?Spreadsheet
    {
        if ($this->templatePath && file_exists($this->templatePath)) {
            return IOFactory::load($this->templatePath);
        }
        return null;
    }

    protected function generateFilename(): string
    {
        return $this->sspName . '_export_' . date('Ymd_His') . '.xlsx';
    }

    protected function getExportPath(): string
    {
        $config = require __DIR__ . '/../../config/app.php';
        return $config['export_path'];
    }

    protected function logExport(string $filename, int $totalRows, ?array $filters): void
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'INSERT INTO ssp_exports (ssp_name, filename, total_rows, filters) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([
            $this->sspName,
            $filename,
            $totalRows,
            $filters ? json_encode($filters) : null,
        ]);
        Database::log('ssp_export', $this->sspName, null, ['filename' => $filename, 'rows' => $totalRows]);
    }

    protected function saveSpreadsheet(Spreadsheet $spreadsheet, string $filepath): void
    {
        $writer = new Xlsx($spreadsheet);
        $writer->save($filepath);
    }
}
