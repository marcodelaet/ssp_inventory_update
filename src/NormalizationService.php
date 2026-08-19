<?php

namespace App;

class NormalizationService
{
    public function getCrossReferenceReport(): array
    {
        $db = Database::getConnection();

        $stats = [
            'planning_total' => $this->count('planning_screens'),
            'onsign_total' => $this->count('onsign_screens'),
            'invian_total' => $this->count('invian_screens'),
            'onsign_linked' => $this->countLinked('onsign'),
            'invian_linked' => $this->countLinked('invian'),
        ];

        $stats['onsign_unlinked'] = $stats['onsign_total'] - $stats['onsign_linked'];
        $stats['invian_unlinked'] = $stats['invian_total'] - $stats['invian_linked'];

        return [
            'stats' => $stats,
            'onsign_matched' => $this->getLinkedRecords('onsign'),
            'onsign_unmatched' => $this->getUnlinkedRecords('onsign'),
            'invian_matched' => $this->getLinkedRecords('invian'),
            'invian_unmatched' => $this->getUnlinkedRecords('invian'),
        ];
    }

    public function getLinkedRecords(string $source): array
    {
        $db = Database::getConnection();
        $linkField = $source === 'onsign' ? 'onsign_id' : 'invian_id';
        $sourceTable = $source === 'onsign' ? 'onsign_screens' : 'invian_screens';

        $sourceCols = $source === 'onsign'
            ? 's.id AS source_id, s.player_name, s.player_id, s.network, s.venue_name, s.location, s.city'
            : 's.id AS source_id, s.player_id, s.unit_code, s.face, s.network, s.city';

        $stmt = $db->query(
            "SELECT l.id AS link_id, l.planning_id, l.confidence, l.link_type, l.notes AS link_notes,
                    p.planning_code, p.display_name AS planning_name, p.venue, p.city AS planning_city,
                    {$sourceCols}
             FROM screen_links l
             JOIN planning_screens p ON l.planning_id = p.id
             JOIN {$sourceTable} s ON l.{$linkField} = s.id
             WHERE l.{$linkField} IS NOT NULL AND s.is_active = 1
             ORDER BY s.network, l.confidence DESC, p.planning_code"
        );
        return $stmt->fetchAll();
    }

    public function getUnlinkedRecords(string $source): array
    {
        $db = Database::getConnection();
        $linkField = $source === 'onsign' ? 'onsign_id' : 'invian_id';
        $sourceTable = $source === 'onsign' ? 'onsign_screens' : 'invian_screens';

        $stmt = $db->query(
            "SELECT s.* FROM $sourceTable s
             LEFT JOIN screen_links l ON s.id = l.$linkField
             WHERE s.is_active = 1 AND l.id IS NULL
             ORDER BY s.id"
        );
        return $stmt->fetchAll();
    }

    private function count(string $table): int
    {
        $db = Database::getConnection();
        return (int)$db->query("SELECT COUNT(*) FROM $table WHERE is_active = 1")->fetchColumn();
    }

    private function countLinked(string $source): int
    {
        $db = Database::getConnection();
        $linkField = $source === 'onsign' ? 'onsign_id' : 'invian_id';
        return (int)$db->query("SELECT COUNT(DISTINCT $linkField) FROM screen_links WHERE $linkField IS NOT NULL")->fetchColumn();
    }
}
