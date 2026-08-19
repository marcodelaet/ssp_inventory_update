<?php

namespace App;

class MatchingService
{
    private RuleEngine $ruleEngine;
    private PlanningCodeResolver $codeResolver;

    public function __construct()
    {
        $this->ruleEngine = new RuleEngine();
        $this->codeResolver = new PlanningCodeResolver();
    }

    public function autoMatchAll(): array
    {
        $results = [
            'onsign' => $this->matchSourceToPlanning('onsign'),
            'invian' => $this->matchSourceToPlanning('invian'),
        ];
        return $results;
    }

    public function matchSourceToPlanning(string $source): array
    {
        $db = Database::getConnection();
        $matched = 0;
        $unmatched = 0;
        $details = [];

        $sourceRecords = $this->getUnlinkedSourceRecords($source);
        $planningRecords = $this->getPlanningRecords();
        $planningIndex = $this->codeResolver->buildPlanningIndex($planningRecords);

        foreach ($sourceRecords as $sourceRecord) {
            $planningId = $this->findPlanningMatch($source, $sourceRecord, $planningRecords, $planningIndex);

            if ($planningId) {
                $this->createLink($planningId, $source, $sourceRecord['id'], 'auto', 100);
                $matched++;
                $details[] = ['source_id' => $sourceRecord['id'], 'planning_id' => $planningId, 'status' => 'matched'];
            } else {
                $unmatched++;
                $details[] = ['source_id' => $sourceRecord['id'], 'status' => 'unmatched', 'record' => $sourceRecord];
            }
        }

        Database::log('auto_match', $source, null, ['matched' => $matched, 'unmatched' => $unmatched]);

        return ['matched' => $matched, 'unmatched' => $unmatched, 'details' => $details];
    }

    public function manualLink(string $source, int $sourceId, int $planningId, ?string $notes = null): array
    {
        $db = Database::getConnection();
        $linkField = $source === 'onsign' ? 'onsign_id' : 'invian_id';

        $stmt = $db->prepare("SELECT id FROM screen_links WHERE {$linkField} = ? LIMIT 1");
        $stmt->execute([$sourceId]);
        $existing = $stmt->fetch();

        if ($existing) {
            return $this->updateLink((int) $existing['id'], $source, $planningId, $notes);
        }

        $this->createLink($planningId, $source, $sourceId, 'manual', 100, null, $notes);
        Database::log('manual_link', $source, $sourceId, ['planning_id' => $planningId]);

        return ['success' => true, 'planning_id' => $planningId, 'source_id' => $sourceId];
    }

    public function manualLinkByCode(string $source, int $sourceId, string $planningCode, ?string $notes = null): array
    {
        $planning = $this->findPlanningByCode(trim($planningCode));
        if (!$planning) {
            throw new \RuntimeException("Código Planning '{$planningCode}' não encontrado no inventário.");
        }

        return $this->manualLink($source, $sourceId, (int) $planning['id'], $notes);
    }

    public function updateLink(int $linkId, string $source, int $planningId, ?string $notes = null): array
    {
        $db = Database::getConnection();
        $planning = $this->findPlanningById($planningId);
        if (!$planning) {
            throw new \RuntimeException('Registro Planning não encontrado.');
        }

        $check = $db->prepare('SELECT id FROM screen_links WHERE id = ?');
        $check->execute([$linkId]);
        if (!$check->fetch()) {
            throw new \RuntimeException('Vínculo não encontrado.');
        }

        $stmt = $db->prepare(
            'UPDATE screen_links
             SET planning_id = ?, link_type = ?, confidence = ?, notes = ?, updated_at = NOW()
             WHERE id = ?'
        );
        $stmt->execute([$planningId, 'manual', 100, $notes, $linkId]);

        Database::log('update_link', $source, $linkId, [
            'planning_id' => $planningId,
            'planning_code' => $planning['planning_code'],
        ]);

        return [
            'success' => true,
            'link_id' => $linkId,
            'planning_id' => $planningId,
            'planning_code' => $planning['planning_code'],
        ];
    }

    public function updateLinkByCode(int $linkId, string $source, string $planningCode, ?string $notes = null): array
    {
        $planning = $this->findPlanningByCode(trim($planningCode));
        if (!$planning) {
            throw new \RuntimeException("Código Planning '{$planningCode}' não encontrado no inventário.");
        }

        return $this->updateLink($linkId, $source, (int) $planning['id'], $notes);
    }

    public function removeLink(int $linkId, string $source): array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('DELETE FROM screen_links WHERE id = ?');
        $stmt->execute([$linkId]);

        if ($stmt->rowCount() === 0) {
            throw new \RuntimeException('Vínculo não encontrado.');
        }

        Database::log('remove_link', $source, $linkId, []);

        return ['success' => true, 'link_id' => $linkId];
    }

    public function searchPlanningCodes(string $query, int $limit = 20): array
    {
        $db = Database::getConnection();
        $like = '%' . $query . '%';
        $stmt = $db->prepare(
            'SELECT id, planning_code, display_name, network, city
             FROM planning_screens
             WHERE is_active = 1
               AND (planning_code LIKE ? OR display_name LIKE ? OR venue LIKE ? OR city LIKE ?)
             ORDER BY planning_code
             LIMIT ?'
        );
        $stmt->bindValue(1, $like);
        $stmt->bindValue(2, $like);
        $stmt->bindValue(3, $like);
        $stmt->bindValue(4, $like);
        $stmt->bindValue(5, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function learnMapping(string $source, string $sourceField, string $sourcePattern, string $planningCode, string $patternType = 'exact'): array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'INSERT INTO learned_mappings (source_system, source_field, source_pattern, planning_code, pattern_type, use_count)
             VALUES (?, ?, ?, ?, ?, 1)
             ON DUPLICATE KEY UPDATE planning_code = VALUES(planning_code), use_count = use_count + 1, updated_at = NOW()'
        );
        $stmt->execute([$source, $sourceField, $sourcePattern, $planningCode, $patternType]);

        $planning = $this->findPlanningByCode($planningCode);
        if ($planning) {
            $sourceRecord = $this->findSourceByPattern($source, $sourceField, $sourcePattern);
            if ($sourceRecord) {
                $this->createLink($planning['id'], $source, $sourceRecord['id'], 'learned', 95);
            }
        }

        Database::log('learn_mapping', $source, null, [
            'field' => $sourceField,
            'pattern' => $sourcePattern,
            'planning_code' => $planningCode,
        ]);

        return ['success' => true, 'planning_code' => $planningCode];
    }

    public function suggestPlanningCode(string $source, array $sourceRecord): ?string
    {
        $candidates = match ($source) {
            'onsign' => $this->codeResolver->resolveFromOnsign($sourceRecord),
            'invian' => $this->codeResolver->resolveFromInvian($sourceRecord),
            default => [],
        };

        if (!empty($candidates)) {
            return $candidates[0];
        }

        $patterns = $this->getPlanningCodePatterns();
        if (!empty($patterns['prefix']) && !empty($patterns['next_number'])) {
            return $patterns['prefix'] . '-T' . str_pad($patterns['next_number'], 2, '0', STR_PAD_LEFT);
        }

        return null;
    }

    public function createPlanningCode(string $code, array $data = []): array
    {
        $db = Database::getConnection();
        $mapper = new DataMapper();

        $record = array_merge($mapper->mapPlanning($data), [
            'planning_code' => $code,
            'raw_data' => $data,
        ]);

        $this->upsertPlanningRecord($record);

        $planning = $this->findPlanningByCode($code);
        Database::log('create_planning_code', 'planning', $planning['id'] ?? null, ['code' => $code]);

        return ['success' => true, 'planning_code' => $code, 'planning_id' => $planning['id'] ?? null];
    }

    private function upsertPlanningRecord(array $record): void
    {
        if (empty($record['planning_code'])) return;

        $db = Database::getConnection();
        $hash = hash('sha256', json_encode($record['raw_data']));
        $stmt = $db->prepare(
            'INSERT INTO planning_screens (planning_code, display_name, network, venue, city, state, address,
             latitude, longitude, screen_type, format, raw_data, data_hash)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
             display_name=VALUES(display_name), raw_data=VALUES(raw_data), data_hash=VALUES(data_hash),
             is_active=1, updated_at=NOW()'
        );
        $stmt->execute([
            $record['planning_code'], $record['display_name'], $record['network'], $record['venue'],
            $record['city'], $record['state'], $record['address'], $record['latitude'], $record['longitude'],
            $record['screen_type'], $record['format'],
            json_encode($record['raw_data'], JSON_UNESCAPED_UNICODE), $hash,
        ]);
    }

    private function findPlanningMatch(string $source, array $sourceRecord, array $planningRecords, array $planningIndex): ?int
    {
        // 1. Aprendizado manual
        $learned = $this->checkLearnedMappings($source, $sourceRecord);
        if ($learned) {
            return $learned;
        }

        // 2. Regras ativas (fórmulas cadastradas)
        $ruleMatch = $this->checkRules($source, $sourceRecord, $planningRecords);
        if ($ruleMatch) {
            return $ruleMatch;
        }

        // 3. Regras built-in: Player Name / Unit Code → Planning code
        $builtIn = $this->matchByPlanningCodeRules($source, $sourceRecord, $planningIndex);
        if ($builtIn) {
            return $builtIn;
        }

        // 4. Match exato por código embutido no texto
        $codeMatch = $this->matchByCodePattern($source, $sourceRecord, $planningRecords);
        if ($codeMatch) {
            return $codeMatch;
        }

        // 5. Match por coordenadas (tolerância ~100m)
        $coordMatch = $this->matchByCoordinates($sourceRecord, $planningRecords);
        if ($coordMatch) {
            return $coordMatch;
        }

        // 6. Match fuzzy por nome/local
        return $this->matchByFuzzyName($source, $sourceRecord, $planningRecords);
    }

    private function matchByPlanningCodeRules(string $source, array $record, array $planningIndex): ?int
    {
        $candidates = match ($source) {
            'onsign' => $this->codeResolver->resolveFromOnsign($record),
            'invian' => $this->codeResolver->resolveFromInvian($record),
            default => [],
        };

        return $this->codeResolver->findPlanningId($candidates, $planningIndex);
    }

    private function checkLearnedMappings(string $source, array $record): ?int
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT * FROM learned_mappings WHERE source_system = ? ORDER BY use_count DESC');
        $stmt->execute([$source]);
        $mappings = $stmt->fetchAll();

        foreach ($mappings as $mapping) {
            $fieldValue = $record[$mapping['source_field']] ?? ($record['raw_data'][$mapping['source_field']] ?? '');
            if ($this->patternMatches($fieldValue, $mapping['source_pattern'], $mapping['pattern_type'])) {
                $planning = $this->findPlanningByCode($mapping['planning_code']);
                if ($planning) {
                    $db->prepare('UPDATE learned_mappings SET use_count = use_count + 1 WHERE id = ?')->execute([$mapping['id']]);
                    return $planning['id'];
                }
            }
        }
        return null;
    }

    private function checkRules(string $source, array $record, array $planningRecords): ?int
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT * FROM matching_rules WHERE source_system = ? AND is_active = 1');
        $stmt->execute([$source]);
        $rules = $stmt->fetchAll();

        $rawData = is_string($record['raw_data'] ?? null)
            ? json_decode($record['raw_data'], true)
            : ($record['raw_data'] ?? $record);

        foreach ($rules as $rule) {
            $result = $this->ruleEngine->evaluate($rule['formula'], $rawData);
            if ($result) {
                foreach ($planningRecords as $p) {
                    if (strcasecmp($p['planning_code'], $result) === 0) {
                        $db->prepare('UPDATE matching_rules SET success_count = success_count + 1 WHERE id = ?')->execute([$rule['id']]);
                        return $p['id'];
                    }
                }
            }
            $db->prepare('UPDATE matching_rules SET fail_count = fail_count + 1 WHERE id = ?')->execute([$rule['id']]);
        }
        return null;
    }

    private function matchByCodePattern(string $source, array $record, array $planningRecords): ?int
    {
        $index = $this->codeResolver->buildPlanningIndex($planningRecords);
        $searchFields = match ($source) {
            'onsign' => [$record['player_name'] ?? ''],
            'invian' => [$record['unit_code'] ?? '', ($record['unit_code'] ?? '') . '-' . ($record['face'] ?? '')],
            default => [],
        };

        foreach ($searchFields as $text) {
            if (preg_match_all('/(\d{4,5}-[A-Z]{2,6}(?:-[A-Z0-9]+)?)/i', $text, $matches)) {
                foreach ($matches[1] as $code) {
                    $code = strtoupper($code);
                    if ($id = $this->codeResolver->findPlanningId([$code], $index)) {
                        return $id;
                    }
                    $parts = explode('-', $code);
                    if (count($parts) >= 2) {
                        $base = $parts[0] . '-' . $parts[1];
                        if ($id = $this->codeResolver->findPlanningId([$base], $index)) {
                            return $id;
                        }
                    }
                }
            }
        }
        return null;
    }

    private function matchByCoordinates(array $record, array $planningRecords): ?int
    {
        $lat = $record['latitude'] ?? null;
        $lng = $record['longitude'] ?? null;
        if (!$lat || !$lng) return null;

        $best = null;
        $bestDist = 0.001; // ~100m

        foreach ($planningRecords as $p) {
            if (!$p['latitude'] || !$p['longitude']) continue;
            $dist = sqrt(pow($lat - $p['latitude'], 2) + pow($lng - $p['longitude'], 2));
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $best = $p['id'];
            }
        }
        return $best;
    }

    private function matchByFuzzyName(string $source, array $record, array $planningRecords): ?int
    {
        $searchName = match ($source) {
            'onsign' => $record['player_name'] ?? $record['venue_name'] ?? '',
            'invian' => ($record['unit_code'] ?? '') . ' ' . ($record['face'] ?? ''),
            default => '',
        };

        $searchName = $this->normalize($searchName);
        if (strlen($searchName) < 5) return null;

        $best = null;
        $bestScore = 0;

        foreach ($planningRecords as $p) {
            $planningName = $this->normalize($p['planning_code'] . ' ' . ($p['display_name'] ?? '') . ' ' . ($p['venue'] ?? ''));
            similar_text($searchName, $planningName, $score);
            if ($score > $bestScore && $score >= 70) {
                $bestScore = $score;
                $best = $p['id'];
            }
        }
        return $best;
    }

    private function patternMatches(string $value, string $pattern, string $type): bool
    {
        return match ($type) {
            'exact' => strcasecmp(trim($value), trim($pattern)) === 0,
            'contains' => stripos($value, $pattern) !== false,
            'regex' => (bool)preg_match('/' . $pattern . '/i', $value),
            default => false,
        };
    }

    private function createLink(int $planningId, string $source, int $sourceId, string $type, float $confidence, ?int $ruleId = null, ?string $notes = null): void
    {
        $db = Database::getConnection();

        $existing = $db->prepare('SELECT id FROM screen_links WHERE planning_id = ? AND ' . ($source === 'onsign' ? 'onsign_id' : 'invian_id') . ' = ?');
        $existing->execute([$planningId, $sourceId]);
        if ($existing->fetch()) return;

        $fields = ['planning_id', 'link_type', 'confidence', 'rule_id', 'notes'];
        $values = [$planningId, $type, $confidence, $ruleId, $notes];

        if ($source === 'onsign') {
            $fields[] = 'onsign_id';
            $values[] = $sourceId;
        } else {
            $fields[] = 'invian_id';
            $values[] = $sourceId;
        }

        $placeholders = implode(',', array_fill(0, count($values), '?'));
        $stmt = $db->prepare('INSERT INTO screen_links (' . implode(',', $fields) . ') VALUES (' . $placeholders . ')');
        $stmt->execute($values);
    }

    private function getUnlinkedSourceRecords(string $source): array
    {
        $db = Database::getConnection();
        $table = $source === 'onsign' ? 'onsign_screens' : 'invian_screens';
        $linkField = $source === 'onsign' ? 'onsign_id' : 'invian_id';

        $stmt = $db->query(
            "SELECT s.* FROM $table s
             LEFT JOIN screen_links l ON s.id = l.$linkField
             WHERE s.is_active = 1 AND l.id IS NULL"
        );
        return $stmt->fetchAll();
    }

    private function getPlanningRecords(): array
    {
        $db = Database::getConnection();
        return $db->query('SELECT * FROM planning_screens WHERE is_active = 1')->fetchAll();
    }

    private function findPlanningByCode(string $code): ?array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT * FROM planning_screens WHERE planning_code = ?');
        $stmt->execute([$code]);
        return $stmt->fetch() ?: null;
    }

    private function findPlanningById(int $id): ?array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT * FROM planning_screens WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    private function findSourceByPattern(string $source, string $field, string $pattern): ?array
    {
        $db = Database::getConnection();
        $table = $source === 'onsign' ? 'onsign_screens' : 'invian_screens';
        $column = match ($field) {
            'player_name', 'Nome do Player' => 'player_name',
            'unit_code', 'Unidade' => 'unit_code',
            'player_id', 'Player ID' => 'player_id',
            default => $field,
        };

        $stmt = $db->prepare("SELECT * FROM $table WHERE $column LIKE ? AND is_active = 1 LIMIT 1");
        $stmt->execute(['%' . $pattern . '%']);
        return $stmt->fetch() ?: null;
    }

    private function getPlanningCodePatterns(): array
    {
        $db = Database::getConnection();
        $stmt = $db->query("SELECT planning_code FROM planning_screens WHERE planning_code REGEXP '^[0-9]{4}-[A-Z]{3}' ORDER BY planning_code DESC LIMIT 1");
        $last = $stmt->fetch();

        if ($last && preg_match('/^(\d{4,5}-[A-Z]{2,6})/', $last['planning_code'], $m)) {
            return ['prefix' => $m[1], 'next_number' => 1];
        }
        return ['prefix' => null, 'next_number' => 1];
    }

    private function normalize(string $text): string
    {
        $text = strtolower($text);
        $text = preg_replace('/[^a-z0-9\s\-]/', '', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text));
        return preg_replace('/\s+/', ' ', trim($text));
    }
}
