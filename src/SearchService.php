<?php

namespace App;

class SearchService
{
    public function search(string $query, ?string $source = null, ?string $network = null): array
    {
        $db = Database::getConnection();
        $results = [];
        $like = '%' . $query . '%';
        $networkFilter = ($network !== null && $network !== '');

        if (!$source || $source === 'planning') {
            $sql = 'SELECT p.*, "planning" as source,
                        ol.player_name as onsign_name, ol.player_id as onsign_id,
                        il.player_id as invian_player_id, il.unit_code as invian_unit
                 FROM planning_screens p
                 LEFT JOIN screen_links sl ON p.id = sl.planning_id
                 LEFT JOIN onsign_screens ol ON sl.onsign_id = ol.id
                 LEFT JOIN invian_screens il ON sl.invian_id = il.id
                 WHERE p.is_active = 1 AND (
                    p.planning_code LIKE ? OR p.display_name LIKE ? OR p.venue LIKE ? OR p.city LIKE ?
                 )';
            $params = [$like, $like, $like, $like];
            if ($networkFilter) {
                $sql .= ' AND p.network = ?';
                $params[] = $network;
            }
            $sql .= ' LIMIT 50';
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $results['planning'] = $stmt->fetchAll();
        }

        if (!$source || $source === 'onsign') {
            $sql = 'SELECT o.*, "onsign" as source,
                        p.planning_code, p.display_name as planning_name
                 FROM onsign_screens o
                 LEFT JOIN screen_links sl ON o.id = sl.onsign_id
                 LEFT JOIN planning_screens p ON sl.planning_id = p.id
                 WHERE o.is_active = 1 AND (
                    o.player_name LIKE ? OR o.player_id LIKE ? OR o.venue_name LIKE ? OR o.network LIKE ?
                 )';
            $params = [$like, $like, $like, $like];
            if ($networkFilter) {
                $sql .= ' AND o.network = ?';
                $params[] = $network;
            }
            $sql .= ' LIMIT 50';
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $results['onsign'] = $stmt->fetchAll();
        }

        if (!$source || $source === 'invian') {
            $sql = 'SELECT i.*, "invian" as source,
                        p.planning_code, p.display_name as planning_name
                 FROM invian_screens i
                 LEFT JOIN screen_links sl ON i.id = sl.invian_id
                 LEFT JOIN planning_screens p ON sl.planning_id = p.id
                 WHERE i.is_active = 1 AND (
                    i.player_id LIKE ? OR i.unit_code LIKE ? OR i.face LIKE ? OR i.network LIKE ?
                 )';
            $params = [$like, $like, $like, $like];
            if ($networkFilter) {
                $sql .= ' AND i.network = ?';
                $params[] = $network;
            }
            $sql .= ' LIMIT 50';
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
            $results['invian'] = $stmt->fetchAll();
        }

        return $results;
    }

    public function getNetworks(?string $source = null): array
    {
        $db = Database::getConnection();
        $tables = [];

        if (!$source || $source === 'planning') {
            $tables[] = 'planning_screens';
        }
        if (!$source || $source === 'onsign') {
            $tables[] = 'onsign_screens';
        }
        if (!$source || $source === 'invian') {
            $tables[] = 'invian_screens';
        }

        $networks = [];
        foreach ($tables as $table) {
            $stmt = $db->query(
                "SELECT DISTINCT network FROM {$table}
                 WHERE is_active = 1 AND network IS NOT NULL AND network != ''
                 ORDER BY network"
            );
            foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $network) {
                $networks[$network] = true;
            }
        }

        $list = array_keys($networks);
        sort($list, SORT_NATURAL | SORT_FLAG_CASE);

        return $list;
    }

    public function getUnifiedView(int $planningId): ?array
    {
        $db = Database::getConnection();

        $stmt = $db->prepare('SELECT * FROM planning_screens WHERE id = ?');
        $stmt->execute([$planningId]);
        $planning = $stmt->fetch();
        if (!$planning) return null;

        $planning = $this->decodeRecord($planning);

        $stmt = $db->prepare(
            'SELECT o.* FROM onsign_screens o
             JOIN screen_links l ON o.id = l.onsign_id
             WHERE l.planning_id = ?'
        );
        $stmt->execute([$planningId]);
        $onsign = $this->decodeRecords($stmt->fetchAll());

        $stmt = $db->prepare(
            'SELECT i.* FROM invian_screens i
             JOIN screen_links l ON i.id = l.invian_id
             WHERE l.planning_id = ?'
        );
        $stmt->execute([$planningId]);
        $invian = $this->decodeRecords($stmt->fetchAll());

        return [
            'planning' => $planning,
            'onsign' => $onsign,
            'invian' => $invian,
        ];
    }

    public function getScreenDetail(string $source, int $id): ?array
    {
        $tables = [
            'planning' => 'planning_screens',
            'onsign' => 'onsign_screens',
            'invian' => 'invian_screens',
        ];

        if (!isset($tables[$source])) {
            throw new \InvalidArgumentException("Fonte inválida: {$source}");
        }

        $db = Database::getConnection();
        $table = $tables[$source];
        $stmt = $db->prepare("SELECT * FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);
        $record = $stmt->fetch();

        if (!$record) {
            return null;
        }

        $record = $this->decodeRecord($record);
        $links = $this->getScreenLinks($source, $id);

        return [
            'source' => $source,
            'record' => $record,
            'links' => $links,
            'is_linked' => $source !== 'planning' && !empty($links['planning']),
        ];
    }

    private function decodeRecord(?array $record): ?array
    {
        if (!$record) {
            return null;
        }

        if (!empty($record['raw_data']) && is_string($record['raw_data'])) {
            $record['raw_data'] = json_decode($record['raw_data'], true);
        }

        return $record;
    }

    /** @param array<int, array<string, mixed>> $records */
    private function decodeRecords(array $records): array
    {
        return array_values(array_filter(array_map(
            fn ($record) => $this->decodeRecord($record),
            $records
        )));
    }

    private function getScreenLinks(string $source, int $id): array
    {
        $db = Database::getConnection();

        if ($source === 'planning') {
            $view = $this->getUnifiedView($id);
            if (!$view) {
                return ['planning' => [], 'onsign' => [], 'invian' => []];
            }

            return [
                'planning' => [$view['planning']],
                'onsign' => $view['onsign'],
                'invian' => $view['invian'],
            ];
        }

        $linkField = $source === 'onsign' ? 'onsign_id' : 'invian_id';
        $stmt = $db->prepare(
            "SELECT l.id AS link_id, l.link_type, l.confidence, l.notes,
                    p.*
             FROM screen_links l
             JOIN planning_screens p ON l.planning_id = p.id
             WHERE l.{$linkField} = ?
             ORDER BY l.id"
        );
        $stmt->execute([$id]);
        $planningLinks = $this->decodeRecords($stmt->fetchAll());

        return [
            'planning' => $planningLinks,
            'onsign' => [],
            'invian' => [],
        ];
    }
}
