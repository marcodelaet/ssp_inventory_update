<?php

require_once __DIR__ . '/../vendor/autoload.php';

use App\CheckingService;

$source = $argv[1] ?? null;
$limit = isset($argv[2]) ? (int) $argv[2] : 5000;

$service = new CheckingService();
$result = $service->backfillEmptyStreets($source !== '' ? $source : null, $limit);

echo "Backfill concluído.\n";
echo "Atualizados: {$result['updated']}\n";
echo "Ignorados: {$result['skipped']}\n";
