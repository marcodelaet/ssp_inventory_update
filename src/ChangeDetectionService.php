<?php

namespace App;

class ChangeDetectionService
{
    private DataMapper $mapper;

    public function __construct()
    {
        $this->mapper = new DataMapper();
    }

    /**
     * Processa linhas em streaming para reduzir uso de memória.
     *
     * @return array{changes: array, total_rows: int, mapped: int, skipped: int, unchanged: int, network: ?string}
     */
    public function analyzeImport(string $source, iterable $rows, ?string $network = null): array
    {
        $existing = $this->getExistingRecords($source);
        $changes = [];
        $processedKeys = [];
        $totalRows = 0;
        $mapped = 0;
        $unchanged = 0;

        foreach ($rows as $row) {
            $totalRows++;
            $mappedRecord = $this->mapRecord($source, $row, $network);
            $key = $this->extractKey($source, $mappedRecord);

            if (!$key) {
                continue;
            }

            if ($source === 'invian' && $network !== null && !$this->mapper->invianRecordInNetwork($mappedRecord, $network)) {
                $mappedRecord['network'] = $network;
            }

            $mapped++;
            $processedKeys[$key] = true;
            $slimData = $this->slimMapped($mappedRecord);
            $newHash = hash('sha256', json_encode($row, JSON_UNESCAPED_UNICODE));

            if (!isset($existing[$key])) {
                $changes[] = [
                    'type' => 'new',
                    'key' => $key,
                    'data' => $slimData,
                ];
                continue;
            }

            $oldRecord = $existing[$key];
            if (($oldRecord['data_hash'] ?? '') === $newHash) {
                $unchanged++;
                continue;
            }

            $fieldChanges = $this->compareFields($oldRecord, $mappedRecord, $source);
            if (empty($fieldChanges)) {
                $changes[] = [
                    'type' => 'modified',
                    'key' => $key,
                    'field' => '_raw',
                    'old' => 'hash:' . ($oldRecord['data_hash'] ?? ''),
                    'new' => 'hash:' . $newHash,
                    'data' => $slimData,
                ];
                continue;
            }

            foreach ($fieldChanges as $fc) {
                $changes[] = [
                    'type' => 'modified',
                    'key' => $key,
                    'field' => $fc['field'],
                    'old' => $fc['old'],
                    'new' => $fc['new'],
                    'data' => $slimData,
                ];
            }
        }

        foreach ($existing as $key => $record) {
            if (!isset($processedKeys[$key]) && !empty($record['is_active'])) {
                if ($source === 'invian' && $network !== null) {
                    if (!$this->mapper->invianRecordInNetwork($record, $network)) {
                        continue;
                    }
                }

                $changes[] = [
                    'type' => 'removed',
                    'key' => $key,
                    'data' => null,
                    'network' => $source === 'invian' ? $network : null,
                ];
            }
        }

        unset($existing, $processedKeys);

        return [
            'changes' => $changes,
            'total_rows' => $totalRows,
            'mapped' => $mapped,
            'skipped' => $totalRows - $mapped,
            'unchanged' => $unchanged,
            'network' => $network,
        ];
    }

    /** @deprecated Use analyzeImport() */
    public function detectChanges(string $source, array $newRows, ?string $network = null): array
    {
        return $this->analyzeImport($source, $newRows, $network)['changes'];
    }

    private function getExistingRecords(string $source): array
    {
        $db = Database::getConnection();
        $records = [];

        match ($source) {
            'planning' => $this->fetchExisting($db, 'planning_screens', 'planning_code', $records, $source),
            'onsign' => $this->fetchExisting($db, 'onsign_screens', 'player_name', $records, $source),
            'invian' => $this->fetchExisting($db, 'invian_screens', 'player_id', $records, $source),
            default => null,
        };

        return $records;
    }

    private function fetchExisting(\PDO $db, string $table, string $keyField, array &$records, string $source): void
    {
        $compareFields = $this->compareFieldNames($source);
        $columns = array_merge([$keyField, 'data_hash', 'is_active'], $compareFields);
        $columns = array_unique($columns);
        $columnList = implode(', ', $columns);

        $stmt = $db->query("SELECT {$columnList} FROM {$table}");
        while ($row = $stmt->fetch()) {
            $records[$row[$keyField]] = $row;
        }
    }

    private function compareFieldNames(string $source): array
    {
        return match ($source) {
            'planning' => ['display_name', 'network', 'venue', 'city', 'latitude', 'longitude', 'cpm', 'monthly_rate'],
            'onsign' => ['player_id', 'network', 'venue_name', 'location', 'screen_brand', 'screen_model'],
            'invian' => ['unit_code', 'face', 'network', 'city', 'address', 'enabled'],
            default => [],
        };
    }

    private function extractKey(string $source, array $mapped): ?string
    {
        $key = match ($source) {
            'planning' => $mapped['planning_code'] ?? null,
            'onsign' => $mapped['player_name'] ?? null,
            'invian' => $mapped['player_id'] ?? null,
            default => null,
        };

        return $key !== null && $key !== '' ? (string) $key : null;
    }

    private function mapRecord(string $source, array $row, ?string $network): array
    {
        return match ($source) {
            'planning' => $this->mapper->mapPlanning($row),
            'onsign' => $this->mapper->mapOnsign($row),
            'invian' => $this->mapper->mapInvian($row, $network),
            default => $row,
        };
    }

    private function slimMapped(array $mapped): array
    {
        unset($mapped['raw_data']);
        return $mapped;
    }

    private function compareFields(array $old, array $new, string $source): array
    {
        $fields = $this->compareFieldNames($source);
        $changes = [];

        foreach ($fields as $field) {
            $oldVal = $old[$field] ?? null;
            $newVal = $new[$field] ?? null;
            if ((string) $oldVal !== (string) $newVal) {
                $changes[] = ['field' => $field, 'old' => $oldVal, 'new' => $newVal];
            }
        }

        return $changes;
    }
}
