<?php

namespace App;

class ImportService
{
    private ExcelReader $reader;
    private ChangeDetectionService $changeDetector;
    private DataMapper $mapper;

    public function __construct()
    {
        $this->reader = new ExcelReader();
        $this->changeDetector = new ChangeDetectionService();
        $this->mapper = new DataMapper();
    }

    public function processUpload(string $filePath, string $originalFilename): array
    {
        $this->reader->load($filePath);
        $headerRow = $this->reader->findHeaderRow();
        $headers = $this->reader->getHeaders();

        $source = $this->reader->detectSource($originalFilename, [$headers]);
        if ($source === 'unknown') {
            $source = $this->detectFromHeaders($headers);
        }

        if ($source === 'unknown') {
            $this->reader->unload();
            throw new \RuntimeException('Não foi possível identificar a base de origem do arquivo.');
        }

        $network = null;
        if ($source === 'invian') {
            $network = $this->resolveInvianNetwork($originalFilename);
        }

        $analysis = $this->changeDetector->analyzeImport($source, $this->reader->getRows(), $network);
        $changes = $analysis['changes'];
        $this->reader->unload();

        $fileHash = hash_file('sha256', $filePath);
        $db = Database::getConnection();

        $stmt = $db->prepare(
            'INSERT INTO import_batches (source_system, filename, network, file_hash, file_path, total_rows, status)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $source,
            $originalFilename,
            $network,
            $fileHash,
            $filePath,
            $analysis['total_rows'],
            'pending',
        ]);
        $batchId = (int) $db->lastInsertId();

        $insertChange = $db->prepare(
            'INSERT INTO import_changes (batch_id, change_type, record_key, field_name, old_value, new_value, record_data)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        foreach ($changes as $change) {
            $insertChange->execute([
                $batchId,
                $change['type'],
                $change['key'],
                $change['field'] ?? null,
                $change['old'] ?? null,
                $change['new'] ?? null,
                json_encode($change['data'] ?? null, JSON_UNESCAPED_UNICODE),
            ]);
        }

        Database::log('import_upload', 'import_batch', $batchId, [
            'source' => $source,
            'filename' => $originalFilename,
            'network' => $network,
            'total_rows' => $analysis['total_rows'],
            'changes' => count($changes),
        ]);

        $changeSummary = $this->summarizeChanges($changes);
        $changeSummary['unchanged'] = $analysis['unchanged'];

        return [
            'batch_id' => $batchId,
            'source' => $source,
            'network' => $network,
            'header_row' => $headerRow,
            'headers' => array_values(array_filter($headers)),
            'total_rows' => $analysis['total_rows'],
            'mapping_stats' => [
                'mapped' => $analysis['mapped'],
                'skipped' => $analysis['skipped'],
                'total' => $analysis['total_rows'],
            ],
            'changes' => $changeSummary,
            'summary' => $this->buildChangeSummary($changes, $source, $network),
            'network_scope' => $source === 'invian' && $network
                ? "Alterações limitadas à rede {$network}. Outras redes não serão afetadas."
                : null,
        ];
    }

    private function resolveInvianNetwork(string $filename): string
    {
        $network = $this->reader->detectInvianNetworkFromSheet()
            ?? $this->reader->detectInvianNetwork($filename);

        if (!$network) {
            throw new \RuntimeException(
                'Não foi possível identificar a rede Invian. ' .
                'Verifique se a célula B4 da planilha contém o nome da rede (Media Owner).'
            );
        }

        return $network;
    }

    public function approveBatch(int $batchId, string $user = 'user', ?string $notes = null): array
    {
        $batch = $this->getBatch($batchId);
        if (!$batch) {
            throw new \RuntimeException('Lote de importação não encontrado.');
        }

        if ($batch['status'] === 'applied') {
            throw new \RuntimeException('Este lote já foi aplicado.');
        }

        $changes = $this->getBatchChanges($batchId);
        $applied = ['new' => 0, 'modified' => 0, 'removed' => 0, 'saved' => 0, 'skipped' => 0, 'errors' => []];

        $filePath = $this->resolveBatchFilePath($batch);
        if ($filePath && file_exists($filePath)) {
            $fileResult = $this->applyRowsFromFile($batch, $filePath);
            $applied = array_merge($applied, $fileResult);
        } else {
            $changeResult = $this->applyFromChanges($batch, $changes);
            $applied = array_merge($applied, $changeResult);
        }

        foreach ($changes as $change) {
            if (($change['change_type'] ?? '') !== 'removed') {
                continue;
            }
            $this->deactivateRecord(
                $batch['source_system'],
                $change['record_key'],
                $batch['source_system'] === 'invian' ? ($batch['network'] ?? null) : null
            );
            $applied['removed']++;
        }

        if ($applied['saved'] === 0 && $applied['removed'] === 0) {
            $headers = [];
            if ($filePath && file_exists($filePath)) {
                $this->reader->load($filePath);
                $this->reader->findHeaderRow();
                $headers = array_values(array_filter($this->reader->getHeaders()));
                $this->reader->unload();
            }

            throw new \RuntimeException(
                'Nenhum registro foi gravado no banco. ' .
                ($applied['skipped'] > 0 ? "{$applied['skipped']} linha(s) ignorada(s) por falta de identificador." : '') .
                (!empty($headers) ? ' Colunas detectadas: ' . implode(', ', array_slice($headers, 0, 12)) . (count($headers) > 12 ? '...' : '') . '.' : '') .
                (!empty($applied['errors']) ? ' Erros: ' . implode('; ', array_slice($applied['errors'], 0, 3)) : '')
            );
        }

        $db = Database::getConnection();
        $stmt = $db->prepare(
            'UPDATE import_batches SET status = ?, reviewed_at = NOW(), reviewed_by = ?, review_notes = ? WHERE id = ?'
        );
        $stmt->execute(['applied', $user, $notes, $batchId]);

        Database::log('import_approved', 'import_batch', $batchId, $applied, $user);

        return [
            'batch_id' => $batchId,
            'applied' => $applied,
            'status' => 'applied',
            'success' => true,
        ];
    }

    private function applyRowsFromFile(array $batch, string $filePath): array
    {
        $source = $batch['source_system'];
        $network = $batch['network'] ?? null;
        $result = ['new' => 0, 'modified' => 0, 'saved' => 0, 'skipped' => 0, 'errors' => []];

        $this->reader->load($filePath);
        $this->reader->findHeaderRow();

        $db = Database::getConnection();
        $db->beginTransaction();

        try {
            $index = 0;
            foreach ($this->reader->getRows() as $row) {
                $mapped = $this->mapRow($source, $row, $network);
                if (!$this->hasRequiredKey($source, $mapped)) {
                    $result['skipped']++;
                    continue;
                }

                $existed = $this->recordExists($source, $mapped);
                if ($this->persistRecord($source, $mapped)) {
                    $result['saved']++;
                    $result[$existed ? 'modified' : 'new']++;
                } else {
                    $result['errors'][] = 'Linha ' . ($index + 1) . ': falha ao gravar ' . $this->recordKey($source, $mapped);
                }
                $index++;
            }

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        } finally {
            $this->reader->unload();
        }

        return $result;
    }

    private function applyFromChanges(array $batch, array $changes): array
    {
        $source = $batch['source_system'];
        $network = $batch['network'] ?? null;
        $result = ['new' => 0, 'modified' => 0, 'saved' => 0, 'skipped' => 0, 'errors' => []];
        $processedKeys = [];

        $db = Database::getConnection();
        $db->beginTransaction();

        try {
            foreach ($changes as $change) {
                $type = $change['change_type'] ?? '';
                if (!in_array($type, ['new', 'modified'], true)) {
                    continue;
                }

                $recordKey = $change['record_key'] ?? '';
                if ($recordKey === '' || isset($processedKeys[$recordKey])) {
                    continue;
                }
                $processedKeys[$recordKey] = true;

                $data = $this->parseRecordData($change['record_data'] ?? null);
                $mapped = $this->normalizeStoredRecord($source, $data, $network);

                if (!$this->hasRequiredKey($source, $mapped)) {
                    $result['skipped']++;
                    $result['errors'][] = "Registro {$recordKey}: identificador ausente após mapeamento";
                    continue;
                }

                if ($this->persistRecord($source, $mapped)) {
                    $result['saved']++;
                    $result[$type === 'new' ? 'new' : 'modified']++;
                } else {
                    $result['errors'][] = "Registro {$recordKey}: falha ao gravar";
                }
            }

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        return $result;
    }

    private function persistRecord(string $source, array $mapped): bool
    {
        $db = Database::getConnection();

        return match ($source) {
            'planning' => $this->upsertPlanning($db, $mapped),
            'onsign' => $this->upsertOnsign($db, $mapped),
            'invian' => $this->upsertInvian($db, $mapped),
            default => false,
        };
    }

    private function normalizeStoredRecord(string $source, array $data, ?string $network): array
    {
        if (isset($data['raw_data']) && is_array($data['raw_data'])) {
            return $this->mapRow($source, $data['raw_data'], $network);
        }

        if ($this->hasRequiredKey($source, $data)) {
            return $data;
        }

        return $this->mapRow($source, $data, $network);
    }

    private function parseRecordData(mixed $recordData): array
    {
        if (is_array($recordData)) {
            return $recordData;
        }
        if (is_string($recordData) && $recordData !== '') {
            $decoded = json_decode($recordData, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    private function mapRow(string $source, array $row, ?string $network): array
    {
        return match ($source) {
            'planning' => $this->mapper->mapPlanning($row),
            'onsign' => $this->mapper->mapOnsign($row),
            'invian' => $this->mapper->mapInvian($row, $network),
            default => $row,
        };
    }

    private function hasRequiredKey(string $source, array $record): bool
    {
        return match ($source) {
            'planning' => !empty($record['planning_code']),
            'onsign' => !empty($record['player_name']),
            'invian' => !empty($record['player_id']) || !empty($record['unit_code']),
            default => false,
        };
    }

    private function recordKey(string $source, array $record): string
    {
        return match ($source) {
            'planning' => (string) ($record['planning_code'] ?? ''),
            'onsign' => (string) ($record['player_name'] ?? ''),
            'invian' => (string) ($record['player_id'] ?? ''),
            default => '',
        };
    }

    private function recordExists(string $source, array $record): bool
    {
        $db = Database::getConnection();
        $key = $this->recordKey($source, $record);
        if ($key === '') {
            return false;
        }

        $table = match ($source) {
            'planning' => ['planning_screens', 'planning_code'],
            'onsign' => ['onsign_screens', 'player_name'],
            'invian' => ['invian_screens', 'player_id'],
            default => null,
        };

        if (!$table) {
            return false;
        }

        $stmt = $db->prepare("SELECT id FROM {$table[0]} WHERE {$table[1]} = ? LIMIT 1");
        $stmt->execute([$key]);

        return (bool) $stmt->fetch();
    }

    private function resolveBatchFilePath(array $batch): ?string
    {
        if (!empty($batch['file_path']) && file_exists($batch['file_path'])) {
            return $batch['file_path'];
        }

        $config = require __DIR__ . '/../config/app.php';
        $uploadDir = $config['upload_path'];
        $safeName = basename($batch['filename']);
        $matches = glob($uploadDir . '/*_' . $safeName) ?: [];

        if ($matches) {
            usort($matches, fn ($a, $b) => filemtime($b) <=> filemtime($a));
            return $matches[0];
        }

        return null;
    }

    public function getBatchDetail(int $batchId): array
    {
        $batch = $this->getBatch($batchId);
        if (!$batch) {
            throw new \RuntimeException('Lote de importação não encontrado.');
        }

        $changes = $this->getBatchChanges($batchId);

        return [
            'batch' => $batch,
            'changes' => $changes,
            'summary' => $this->buildChangeSummary($changes, $batch['source_system'], $batch['network'] ?? null),
        ];
    }

    public function buildChangeSummary(array $changes, string $source, ?string $network = null): array
    {
        $grouped = [];
        $labels = $this->fieldLabels();

        foreach ($changes as $change) {
            $type = $change['change_type'] ?? $change['type'] ?? 'unknown';
            if ($type === 'unchanged') {
                continue;
            }

            $key = $change['record_key'] ?? $change['key'] ?? '';
            if ($key === '') {
                continue;
            }

            $recordData = $this->parseRecordData($change['record_data'] ?? null);
            if (empty($recordData) && isset($change['data'])) {
                $recordData = $change['data'];
            }

            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'key' => $key,
                    'type' => $type,
                    'label' => $this->recordLabel($source, $key, $recordData),
                    'changes' => [],
                ];
            }

            if ($type === 'removed') {
                $grouped[$key]['type'] = 'removed';
                $grouped[$key]['description'] = $source === 'invian' && $network
                    ? "Tela removida da rede {$network}"
                    : 'Tela removida do inventário';
                continue;
            }

            if ($type === 'new') {
                $grouped[$key]['type'] = 'new';
                $grouped[$key]['description'] = 'Nova tela será adicionada ao inventário';
                continue;
            }

            $field = $change['field_name'] ?? $change['field'] ?? null;
            if ($field && $field !== '_raw') {
                $grouped[$key]['type'] = 'modified';
                $grouped[$key]['changes'][] = [
                    'field' => $labels[$field] ?? $field,
                    'old' => $change['old_value'] ?? $change['old'] ?? '',
                    'new' => $change['new_value'] ?? $change['new'] ?? '',
                ];
            } elseif ($type === 'modified' && empty($grouped[$key]['changes'])) {
                $grouped[$key]['description'] = 'Dados da tela foram atualizados';
            }
        }

        return array_values($grouped);
    }

    private function recordLabel(string $source, string $key, ?array $recordData): string
    {
        if (!$recordData) {
            return $key;
        }

        $normalized = $this->normalizeStoredRecord($source, $recordData, null);

        return match ($source) {
            'planning' => $normalized['display_name'] ?? $normalized['planning_code'] ?? $key,
            'onsign' => $normalized['player_name'] ?? $key,
            'invian' => trim(($normalized['unit_code'] ?? '') . ' ' . ($normalized['face'] ?? '')) ?: $key,
            default => $key,
        };
    }

    private function fieldLabels(): array
    {
        return [
            'display_name' => 'Nome',
            'network' => 'Rede',
            'venue' => 'Local',
            'venue_name' => 'Nome do Local',
            'city' => 'Cidade',
            'state' => 'Estado',
            'address' => 'Endereço',
            'latitude' => 'Latitude',
            'longitude' => 'Longitude',
            'player_id' => 'ID do Player',
            'player_name' => 'Nome do Player',
            'unit_code' => 'Unidade',
            'face' => 'Face',
            'location' => 'Localização',
            'screen_brand' => 'Marca',
            'screen_model' => 'Modelo',
            'enabled' => 'Habilitado',
            'cpm' => 'CPM',
            'monthly_rate' => 'Valor Mensal',
        ];
    }

    public function rejectBatch(int $batchId, string $user = 'user', ?string $notes = null): array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'UPDATE import_batches SET status = ?, reviewed_at = NOW(), reviewed_by = ?, review_notes = ? WHERE id = ?'
        );
        $stmt->execute(['rejected', $user, $notes, $batchId]);

        Database::log('import_rejected', 'import_batch', $batchId, ['notes' => $notes], $user);

        return ['batch_id' => $batchId, 'status' => 'rejected'];
    }

    private function upsertPlanning(\PDO $db, array $record): bool
    {
        if (empty($record['planning_code'])) {
            return false;
        }

        $rawData = $record['raw_data'] ?? $record;
        $hash = hash('sha256', json_encode($rawData, JSON_UNESCAPED_UNICODE));
        $stmt = $db->prepare(
            'INSERT INTO planning_screens (planning_code, display_name, network, venue, city, state, address,
             latitude, longitude, screen_type, format, slots_per_loop, loop_seconds, spots_per_hour,
             resolution_width, resolution_height, panel_width_ft, panel_height_ft, cpm, monthly_rate, raw_data, data_hash)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
             display_name=VALUES(display_name), network=VALUES(network), venue=VALUES(venue), city=VALUES(city),
             state=VALUES(state), address=VALUES(address), latitude=VALUES(latitude), longitude=VALUES(longitude),
             screen_type=VALUES(screen_type), format=VALUES(format), slots_per_loop=VALUES(slots_per_loop),
             loop_seconds=VALUES(loop_seconds), spots_per_hour=VALUES(spots_per_hour),
             resolution_width=VALUES(resolution_width), resolution_height=VALUES(resolution_height),
             panel_width_ft=VALUES(panel_width_ft), panel_height_ft=VALUES(panel_height_ft),
             cpm=VALUES(cpm), monthly_rate=VALUES(monthly_rate), raw_data=VALUES(raw_data),
             data_hash=VALUES(data_hash), is_active=1, updated_at=NOW()'
        );

        return $stmt->execute([
            $record['planning_code'], $record['display_name'], $record['network'], $record['venue'],
            $record['city'], $record['state'], $record['address'], $record['latitude'], $record['longitude'],
            $record['screen_type'], $record['format'], $record['slots_per_loop'], $record['loop_seconds'],
            $record['spots_per_hour'], $record['resolution_width'], $record['resolution_height'],
            $record['panel_width_ft'], $record['panel_height_ft'], $record['cpm'], $record['monthly_rate'],
            json_encode($rawData, JSON_UNESCAPED_UNICODE), $hash,
        ]);
    }

    private function upsertOnsign(\PDO $db, array $record): bool
    {
        if (empty($record['player_name'])) {
            return false;
        }

        $rawData = $record['raw_data'] ?? $record;
        $hash = hash('sha256', json_encode($rawData, JSON_UNESCAPED_UNICODE));
        $stmt = $db->prepare(
            'INSERT INTO onsign_screens (player_name, player_id, legacy_player_id, network, venue_name, location,
             city, state, latitude, longitude, screen_brand, screen_model, resolution,
             adsmovil_uuid, hivestack_api_key, outcon_publisher_id, outcon_screen_id, raw_data, data_hash)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
             player_id=VALUES(player_id), legacy_player_id=VALUES(legacy_player_id), network=VALUES(network),
             venue_name=VALUES(venue_name), location=VALUES(location), city=VALUES(city), state=VALUES(state),
             latitude=VALUES(latitude), longitude=VALUES(longitude), screen_brand=VALUES(screen_brand),
             screen_model=VALUES(screen_model), resolution=VALUES(resolution),
             adsmovil_uuid=VALUES(adsmovil_uuid), hivestack_api_key=VALUES(hivestack_api_key),
             outcon_publisher_id=VALUES(outcon_publisher_id), outcon_screen_id=VALUES(outcon_screen_id),
             raw_data=VALUES(raw_data), data_hash=VALUES(data_hash), is_active=1, updated_at=NOW()'
        );

        return $stmt->execute([
            $record['player_name'], $record['player_id'], $record['legacy_player_id'], $record['network'],
            $record['venue_name'], $record['location'], $record['city'], $record['state'],
            $record['latitude'], $record['longitude'], $record['screen_brand'], $record['screen_model'],
            $record['resolution'], $record['adsmovil_uuid'], $record['hivestack_api_key'],
            $record['outcon_publisher_id'], $record['outcon_screen_id'],
            json_encode($rawData, JSON_UNESCAPED_UNICODE), $hash,
        ]);
    }

    private function upsertInvian(\PDO $db, array $record): bool
    {
        if (empty($record['player_id']) && !empty($record['unit_code'])) {
            $face = $record['face'] ?? '';
            $record['player_id'] = $record['unit_code'] . ($face !== '' ? '-' . $face : '');
        }

        if (empty($record['player_id'])) {
            return false;
        }

        if (empty($record['unit_code'])) {
            $record['unit_code'] = $record['player_id'];
        }

        $rawData = $record['raw_data'] ?? $record;
        $hash = hash('sha256', json_encode($rawData, JSON_UNESCAPED_UNICODE));
        $stmt = $db->prepare(
            'INSERT INTO invian_screens (player_id, unit_code, face, network, city, screen_type, address,
             schedule, latitude, longitude, width_cm, height_cm, enabled, raw_data, data_hash)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
             unit_code=VALUES(unit_code), face=VALUES(face), network=VALUES(network), city=VALUES(city),
             screen_type=VALUES(screen_type), address=VALUES(address), schedule=VALUES(schedule),
             latitude=VALUES(latitude), longitude=VALUES(longitude), width_cm=VALUES(width_cm),
             height_cm=VALUES(height_cm), enabled=VALUES(enabled), raw_data=VALUES(raw_data),
             data_hash=VALUES(data_hash), is_active=1, updated_at=NOW()'
        );

        return $stmt->execute([
            $record['player_id'], $record['unit_code'], $record['face'], $record['network'],
            $record['city'], $record['screen_type'], $record['address'], $record['schedule'],
            $record['latitude'], $record['longitude'], $record['width_cm'], $record['height_cm'],
            $record['enabled'], json_encode($rawData, JSON_UNESCAPED_UNICODE), $hash,
        ]);
    }

    private function deactivateRecord(string $source, string $key, ?string $network = null): void
    {
        $db = Database::getConnection();

        if ($source === 'invian') {
            if (!$network) {
                return;
            }

            $stmt = $db->prepare('SELECT id, network, unit_code FROM invian_screens WHERE player_id = ? AND is_active = 1 LIMIT 1');
            $stmt->execute([$key]);
            $record = $stmt->fetch();
            if (!$record || !$this->mapper->invianRecordInNetwork($record, $network)) {
                return;
            }

            $update = $db->prepare('UPDATE invian_screens SET is_active = 0, updated_at = NOW() WHERE id = ?');
            $update->execute([$record['id']]);
            return;
        }

        $table = match ($source) {
            'planning' => ['planning_screens', 'planning_code'],
            'onsign' => ['onsign_screens', 'player_name'],
            default => null,
        };

        if ($table) {
            $stmt = $db->prepare("UPDATE {$table[0]} SET is_active = 0, updated_at = NOW() WHERE {$table[1]} = ?");
            $stmt->execute([$key]);
        }
    }

    private function detectFromHeaders(array $headers): string
    {
        $joined = strtolower(implode('|', array_filter($headers)));
        if (str_contains($joined, 'nome do player')) {
            return 'onsign';
        }
        if (str_contains($joined, 'player id') && str_contains($joined, 'unidade')) {
            return 'invian';
        }
        if (str_contains($joined, 'board name') || str_contains($joined, 'código') || str_contains($joined, 'codigo') || str_contains($joined, 'código do ativo')) {
            return 'planning';
        }
        return 'unknown';
    }

    private function getBatch(int $batchId): ?array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT * FROM import_batches WHERE id = ?');
        $stmt->execute([$batchId]);
        return $stmt->fetch() ?: null;
    }

    private function getBatchChanges(int $batchId): array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT * FROM import_changes WHERE batch_id = ?');
        $stmt->execute([$batchId]);
        return $stmt->fetchAll();
    }

    private function summarizeChanges(array $changes): array
    {
        $summary = ['new' => 0, 'modified' => 0, 'removed' => 0, 'unchanged' => 0];
        foreach ($changes as $change) {
            $type = $change['type'] ?? '';
            if (isset($summary[$type])) {
                $summary[$type]++;
            }
        }
        return $summary;
    }
}
