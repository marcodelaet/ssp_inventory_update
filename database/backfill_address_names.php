<?php

require_once __DIR__ . '/../vendor/autoload.php';

use App\AddressNormalizer;
use App\Database;

$dryRun = in_array('--dry-run', $argv, true);
$args = array_values(array_filter($argv, static fn (string $arg): bool => $arg !== '--dry-run'));
$source = $args[1] ?? null;
$limit = isset($args[2]) ? (int) $args[2] : 0;

$tables = [
    'planning' => 'planning_screens',
    'onsign' => 'onsign_screens',
    'invian' => 'invian_screens',
];

if (in_array('-h', $argv, true) || in_array('--help', $argv, true)) {
    echo "Uso: php database/backfill_address_names.php [planning|onsign|invian] [limite] [--dry-run]\n";
    echo "Normaliza cidade, bairro, logradouro e país (ucfirst por palavra; Brazil -> Brasil).\n";
    echo "Sem fonte informada, processa planning, onsign e invian.\n";
    exit(0);
}

if ($source !== null && $source !== '' && !isset($tables[$source])) {
    echo "Fonte inválida: {$source}. Use planning, onsign ou invian.\n";
    exit(1);
}

$fields = ['city', 'neighborhood', 'street', 'country'];
$normalizer = new AddressNormalizer();
$db = Database::getConnection();
$sources = $source ? [$source => $tables[$source]] : $tables;

$stats = [
    'scanned' => 0,
    'updated' => 0,
    'unchanged' => 0,
    'by_source' => [],
    'by_field' => array_fill_keys($fields, 0),
];

foreach ($sources as $sourceName => $table) {
    $stats['by_source'][$sourceName] = ['scanned' => 0, 'updated' => 0, 'unchanged' => 0];

    $sql = "SELECT id, city, neighborhood, street, country FROM {$table} ORDER BY id";
    if ($limit > 0) {
        $sql .= ' LIMIT ' . (int) $limit;
    }

    $rows = $db->query($sql)->fetchAll();
    foreach ($rows as $row) {
        $stats['scanned']++;
        $stats['by_source'][$sourceName]['scanned']++;

        $current = [
            'city' => $row['city'] ?? null,
            'neighborhood' => $row['neighborhood'] ?? null,
            'street' => $row['street'] ?? null,
            'country' => $row['country'] ?? null,
        ];
        $normalized = $normalizer->normalizeAddressNameFields($current);

        $updates = [];
        foreach ($fields as $field) {
            $before = trim((string) ($current[$field] ?? ''));
            $after = trim((string) ($normalized[$field] ?? ''));
            if ($before === '' && $after === '') {
                continue;
            }
            if ($before !== $after) {
                $updates[$field] = $after === '' ? null : $after;
                $stats['by_field'][$field]++;
            }
        }

        if ($updates === []) {
            $stats['unchanged']++;
            $stats['by_source'][$sourceName]['unchanged']++;
            continue;
        }

        if ($dryRun) {
            echo "[dry-run] {$sourceName}#{$row['id']}\n";
            foreach ($updates as $field => $value) {
                $old = $current[$field] ?? '';
                echo "  {$field}: \"{$old}\" -> \"{$value}\"\n";
            }
            $stats['updated']++;
            $stats['by_source'][$sourceName]['updated']++;
            continue;
        }

        $setParts = [];
        $values = [];
        foreach ($updates as $field => $value) {
            $setParts[] = "{$field} = ?";
            $values[] = $value;
        }
        $values[] = (int) $row['id'];

        $stmt = $db->prepare(
            'UPDATE ' . $table . ' SET ' . implode(', ', $setParts) . ', updated_at = NOW() WHERE id = ?'
        );
        $stmt->execute($values);

        $stats['updated']++;
        $stats['by_source'][$sourceName]['updated']++;
    }
}

echo ($dryRun ? "Simulação concluída.\n" : "Backfill concluído.\n");
echo "Registros analisados: {$stats['scanned']}\n";
echo "Atualizados: {$stats['updated']}\n";
echo "Sem alteração: {$stats['unchanged']}\n";
echo "Campos alterados:\n";
foreach ($fields as $field) {
    echo "  {$field}: {$stats['by_field'][$field]}\n";
}
echo "Por fonte:\n";
foreach ($stats['by_source'] as $sourceName => $sourceStats) {
    echo "  {$sourceName}: {$sourceStats['updated']} atualizados / {$sourceStats['scanned']} analisados\n";
}
