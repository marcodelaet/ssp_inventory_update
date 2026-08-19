<?php

namespace App;

class AddressLookupService
{
    /** @var array<int, array{table: string, city: string, state: string, neighborhood: string}> */
    private const SOURCES = [
        ['table' => 'planning_screens', 'city' => 'city', 'state' => 'state', 'neighborhood' => 'neighborhood'],
        ['table' => 'onsign_screens', 'city' => 'city', 'state' => 'state', 'neighborhood' => 'neighborhood'],
        ['table' => 'invian_screens', 'city' => 'city', 'state' => 'state', 'neighborhood' => 'neighborhood'],
    ];

    public function searchCities(string $query, ?string $state = null, int $limit = 20): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2) {
            return [];
        }

        $limit = max(1, min($limit, 50));
        $like = '%' . $query . '%';
        $parts = [];
        $params = [];

        foreach (self::SOURCES as $source) {
            $sql = "SELECT DISTINCT TRIM({$source['city']}) AS value, TRIM({$source['state']}) AS state
                    FROM {$source['table']}
                    WHERE is_active = 1
                      AND {$source['city']} IS NOT NULL
                      AND TRIM({$source['city']}) <> ''
                      AND {$source['city']} LIKE ?";
            $partParams = [$like];

            if ($state !== null && trim($state) !== '') {
                $sql .= " AND UPPER(TRIM({$source['state']})) = UPPER(?)";
                $partParams[] = trim($state);
            }

            $parts[] = $sql;
            $params = array_merge($params, $partParams);
        }

        $sql = 'SELECT value, MAX(state) AS state
                FROM (' . implode(' UNION ALL ', $parts) . ') AS combined
                GROUP BY value
                ORDER BY value ASC
                LIMIT ' . (int) $limit;

        $db = Database::getConnection();
        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        return array_map(static function (array $row): array {
            return [
                'value' => $row['value'],
                'state' => $row['state'] !== '' ? $row['state'] : null,
            ];
        }, $stmt->fetchAll());
    }

    public function searchNeighborhoods(string $query, ?string $city = null, ?string $state = null, int $limit = 20): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2) {
            return [];
        }

        $limit = max(1, min($limit, 50));
        $like = '%' . $query . '%';
        $parts = [];
        $params = [];

        foreach (self::SOURCES as $source) {
            $sql = "SELECT DISTINCT TRIM({$source['neighborhood']}) AS value, TRIM({$source['city']}) AS city, TRIM({$source['state']}) AS state
                    FROM {$source['table']}
                    WHERE is_active = 1
                      AND {$source['neighborhood']} IS NOT NULL
                      AND TRIM({$source['neighborhood']}) <> ''
                      AND {$source['neighborhood']} LIKE ?";
            $partParams = [$like];

            if ($city !== null && trim($city) !== '') {
                $sql .= " AND TRIM({$source['city']}) = ?";
                $partParams[] = trim($city);
            }

            if ($state !== null && trim($state) !== '') {
                $sql .= " AND UPPER(TRIM({$source['state']})) = UPPER(?)";
                $partParams[] = trim($state);
            }

            $parts[] = $sql;
            $params = array_merge($params, $partParams);
        }

        $sql = 'SELECT value, MAX(city) AS city, MAX(state) AS state
                FROM (' . implode(' UNION ALL ', $parts) . ') AS combined
                GROUP BY value
                ORDER BY value ASC
                LIMIT ' . (int) $limit;

        $db = Database::getConnection();
        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        return array_map(static function (array $row): array {
            return [
                'value' => $row['value'],
                'city' => $row['city'] !== '' ? $row['city'] : null,
                'state' => $row['state'] !== '' ? $row['state'] : null,
            ];
        }, $stmt->fetchAll());
    }
}
