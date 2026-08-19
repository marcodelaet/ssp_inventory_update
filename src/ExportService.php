<?php

namespace App;

use App\Ssp\AdsmovilExporter;
use App\Ssp\HivestackExporter;
use App\Ssp\AdmoohExporter;
use App\Ssp\OutconExporter;

class ExportService
{
    private array $exporters = [
        'adsmovil' => AdsmovilExporter::class,
        'hivestack' => HivestackExporter::class,
        'admooh' => AdmoohExporter::class,
        'outcon' => OutconExporter::class,
    ];

    public function export(string $ssp, ?array $filters = null): array
    {
        if (!isset($this->exporters[$ssp])) {
            throw new \RuntimeException("SSP não suportada: $ssp");
        }

        $class = $this->exporters[$ssp];
        $exporter = new $class();
        return $exporter->export($filters);
    }

    public function listAvailable(): array
    {
        return array_keys($this->exporters);
    }

    public function getExportHistory(int $limit = 20): array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT * FROM ssp_exports ORDER BY exported_at DESC LIMIT ?');
        $stmt->execute([$limit]);
        return $stmt->fetchAll();
    }
}
