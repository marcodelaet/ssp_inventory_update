<?php

require_once __DIR__ . '/../vendor/autoload.php';

use App\DataMapper;
use App\ExcelReader;

$file = $argv[1] ?? null;
if (!$file || !file_exists($file)) {
    fwrite(STDERR, "Uso: php database/inspect-excel.php <caminho-planilha.xlsx>\n");
    exit(1);
}

$reader = new ExcelReader();
$reader->load($file);
$headerRow = $reader->findHeaderRow();
$headers = array_values(array_filter($reader->getHeaders()));
$rows = $reader->getAllRows();
$mapper = new DataMapper();

echo "Arquivo: {$file}\n";
echo "Linha cabeçalho: {$headerRow}\n";
echo "Colunas (" . count($headers) . "): " . implode(' | ', array_slice($headers, 0, 20));
if (count($headers) > 20) {
    echo ' | ...';
}
echo "\n";
echo "Linhas de dados: " . count($rows) . "\n\n";

$sample = $rows[0] ?? [];
if ($sample) {
    echo "Primeira linha (chaves):\n";
    foreach (array_slice($sample, 0, 15, true) as $k => $v) {
        echo "  [{$k}] => " . substr((string) $v, 0, 80) . "\n";
    }
    echo "\nMapeamento Planning:\n";
    print_r($mapper->mapPlanning($sample));
    echo "\nMapeamento Invian:\n";
    print_r($mapper->mapInvian($sample));
}

$withPlanning = 0;
$withInvian = 0;
foreach ($rows as $row) {
    if (!empty($mapper->mapPlanning($row)['planning_code'])) {
        $withPlanning++;
    }
    if (!empty($mapper->mapInvian($row)['player_id'])) {
        $withInvian++;
    }
}
echo "\nLinhas com planning_code: {$withPlanning}\n";
echo "Linhas com player_id: {$withInvian}\n";
