<?php

namespace App;

/**
 * Deriva códigos Planning a partir de Player Name (OnSign) ou Unit Code + Face (Invian).
 */
class PlanningCodeResolver
{
    private DataMapper $mapper;

    public function __construct(?DataMapper $mapper = null)
    {
        $this->mapper = $mapper ?? new DataMapper();
    }

    /**
     * Chave da unidade (ex.: 0001-GUA) a partir de OnSign ou Invian.
     */
    public function extractUnitKey(string $source, array $record): ?string
    {
        if ($source === 'onsign') {
            $candidates = $this->resolveFromOnsign($record);

            return $candidates[0] ?? null;
        }

        if ($source === 'invian') {
            return $this->extractInvianUnitKey($record);
        }

        return null;
    }

    /**
     * Chave da unidade Invian para propagação de endereço entre faces da mesma loja.
     * Ex.: 318-ASSAÍ-FORTALEZA-JOQUEI-CLUBE-AÉREOS → 318-ASSAÍ-FORTALEZA-JOQUEI-CLUBE
     *      3000 - VM INTERNA → 3000
     */
    public function extractInvianUnitKey(array $record): ?string
    {
        $unitCode = trim((string) ($record['unit_code'] ?? ''));
        $playerId = trim((string) ($record['player_id'] ?? ''));
        $network = (string) ($record['network'] ?? '');
        $face = trim((string) ($record['face'] ?? ''));

        $identifier = $unitCode !== '' ? $unitCode : $playerId;
        if ($identifier === '') {
            return null;
        }

        if ($this->isNetwork($network, ['casasbahia', 'viavarejo', 'pontofrio'])
            || preg_match('/casas[\s\-]*bahia|via[\s\-]*varejo|ponto[\s\-]*frio/i', $identifier)) {
            $number = $this->extractLeadingNumber($identifier);
            if ($number !== null) {
                return ltrim($number, '0') === '' ? '0' : ltrim($number, '0');
            }
            if (preg_match('/^(\d+)/', $identifier, $match)) {
                return $match[1];
            }
        }

        if ($this->isNetwork($network, ['assai']) || preg_match('/assai|assaí/i', $identifier)) {
            $withoutFace = $this->stripInvianFaceSuffix($identifier, $face);
            if ($withoutFace !== null && $withoutFace !== '') {
                return $this->normalizeUnitKey($withoutFace);
            }
        }

        $withoutFace = $this->stripInvianFaceSuffix($identifier, $face);
        if ($withoutFace !== null && $withoutFace !== '' && $withoutFace !== $identifier) {
            return $this->normalizeUnitKey($withoutFace);
        }

        if (preg_match('/^(\d{4,5}-[A-Z0-9]{2,8})(?:-.+)?$/iu', $identifier, $match)) {
            return $this->normalizeUnitKey($match[1]);
        }

        if (preg_match('/^(\d+)\s*-\s*.+$/u', $identifier, $match)) {
            return $match[1];
        }

        return $this->normalizeUnitKey($identifier);
    }

    private function stripInvianFaceSuffix(string $identifier, string $knownFace = ''): ?string
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        if (preg_match('/^(\d+)\s*-\s*(.+)$/u', $identifier, $match)
            && !str_contains($identifier, '-ASSA')
            && !preg_match('/^\d{4,5}-/u', $identifier)) {
            return trim($match[1]);
        }

        $parts = preg_split('/\s*-\s*/u', $identifier) ?: [];
        if (count($parts) < 2) {
            return $identifier;
        }

        $last = array_pop($parts);
        if ($this->isInvianFaceSegment($last, $knownFace)) {
            return implode('-', $parts);
        }

        $parts[] = $last;

        return implode('-', $parts);
    }

    private function isInvianFaceSegment(string $segment, string $knownFace = ''): bool
    {
        $segmentNorm = $this->normalizeText($segment);
        if ($segmentNorm === '') {
            return false;
        }

        if ($knownFace !== '' && $this->normalizeText($knownFace) === $segmentNorm) {
            return true;
        }

        if (preg_match('/^(portico|aereos?|corredor(es)?|entrada|checkout|atendimento|testeira|colchoes)$/u', $segmentNorm)) {
            return true;
        }

        return (bool) preg_match('/^(a[eé]reos?|p[oó]rtico|corredor(es)?)$/iu', trim($segment));
    }

    private function normalizeUnitKey(string $key): string
    {
        return mb_strtoupper(trim($key), 'UTF-8');
    }

    /**
     * @return string[] Candidatos em ordem de prioridade
     */
    public function resolveFromOnsign(array $record): array
    {
        $playerName = trim((string) ($record['player_name'] ?? ''));
        if ($playerName === '') {
            return [];
        }

        $candidates = [];

        // 0001-GUA-T01 / 0001-GUA-LED / 0001-GUA-RUA → 0001-GUA
        if (preg_match('/^(\d{4,5}-[A-Z0-9]{2,8})(?:-.+)?$/i', $playerName, $m)) {
            $candidates[] = strtoupper($m[1]);
        }

        $parts = explode('-', strtoupper($playerName));
        if (count($parts) >= 2 && ctype_digit($parts[0])) {
            $num = $this->formatNumber($parts[0]);
            $sigla = $parts[1];
            $candidates[] = "{$num}-{$sigla}";
            if ($parts[0] !== ltrim($num, '0') && $parts[0] !== $num) {
                $candidates[] = "{$parts[0]}-{$sigla}";
            }
        }

        return $this->uniqueCandidates($candidates);
    }

    /**
     * @return string[] Candidatos em ordem de prioridade
     */
    public function resolveFromInvian(array $record): array
    {
        $unitCode = trim((string) ($record['unit_code'] ?? ''));
        if ($unitCode === '') {
            return [];
        }

        $face = trim((string) ($record['face'] ?? ''));
        $network = (string) ($record['network'] ?? '');

        $candidates = match (true) {
            $this->isNetwork($network, ['assai']) => $this->resolveAssai($unitCode, $face),
            $this->isNetwork($network, ['casasbahia', 'viavarejo']) => $this->resolveViaVarejo($unitCode),
            $this->isNetwork($network, ['cencosud', 'prezunic', 'giga', 'gbarbosa', 'bretas', 'gigaatacado']) => $this->resolveCencosud($unitCode),
            default => $this->resolveByUnitContent($unitCode, $face),
        };

        return $this->uniqueCandidates(array_merge($candidates, $this->resolveGeneric($unitCode)));
    }

    public function findPlanningId(array $candidates, array $planningIndex): ?int
    {
        foreach ($candidates as $code) {
            $upper = strtoupper($code);
            if (isset($planningIndex[$upper])) {
                return $planningIndex[$upper];
            }
        }

        return null;
    }

    /**
     * @param array<string, int> $planningIndex mapa planning_code => id
     */
    public function buildPlanningIndex(array $planningRecords): array
    {
        $index = [];
        foreach ($planningRecords as $record) {
            $code = strtoupper((string) ($record['planning_code'] ?? ''));
            if ($code !== '') {
                $index[$code] = (int) $record['id'];
            }
        }
        return $index;
    }

    private function resolveAssai(string $unitCode, string $face): array
    {
        if ($face === '') {
            if (preg_match('/-P[ÓO]RTICO$/iu', $unitCode)) {
                $face = 'Pórtico';
            } elseif (preg_match('/-A[ÉE]REOS?(\d*)?$/iu', $unitCode)) {
                $face = 'Aéreo';
            }
        }

        $number = $this->extractLeadingNumber($unitCode);
        if ($number === null) {
            return [];
        }

        $suffix = $this->assaiFaceSuffix($face);
        $siglas = ['ASI', 'ASU'];
        $candidates = [];

        foreach ($siglas as $sigla) {
            $base = "{$number}-{$sigla}";
            $this->pushAssaiVariants($candidates, $base, $suffix);
        }

        return $candidates;
    }

    private function pushAssaiVariants(array &$candidates, string $base, ?string $suffix): void
    {
        if ($suffix === 'P') {
            $candidates[] = "{$base}-P";
            $candidates[] = $base;
            return;
        }

        if ($suffix === 'C') {
            $candidates[] = "{$base}-C";
            $candidates[] = $base;
            return;
        }

        $candidates[] = $base;
        $candidates[] = "{$base}-C";
        $candidates[] = "{$base}-P";
    }

    private function assaiFaceSuffix(string $face): ?string
    {
        if ($face === '') {
            return null;
        }

        $normalized = $this->normalizeText($face);

        if ($normalized === 'portico') {
            return 'P';
        }

        if (preg_match('/^(entrada|aereo(\s*\d+)*)$/', $normalized)) {
            return 'C';
        }

        return null;
    }

    private function resolveViaVarejo(string $unitCode): array
    {
        $isPontoFrio = (bool) preg_match('/ponto[\s\-]*frio/i', $unitCode);
        $sigla = $isPontoFrio ? 'PTF' : 'CBS';

        return $this->candidatesFromNumber($unitCode, $sigla);
    }

    private function resolveCencosud(string $unitCode): array
    {
        $candidates = [];
        $upper = strtoupper($unitCode);

        if (preg_match('/^G(\d+)/i', $unitCode, $m)) {
            $num = $this->formatNumber($m[1]);
            if (stripos($unitCode, 'giga') !== false || stripos($unitCode, 'atacado') !== false) {
                $candidates[] = "{$num}-GIGA";
            }
        }

        if (preg_match('/^B(\d+)/i', $unitCode, $m)) {
            $num = $this->formatNumber($m[1]);
            $brand = $this->detectCencosudBrand($unitCode);
            if ($brand) {
                $candidates[] = "{$num}-{$brand}";
            }
        }

        if (preg_match('/^PZ(\d+)/i', $unitCode, $m)) {
            $num = $this->formatNumber($m[1]);
            $candidates[] = "{$num}-PZN";
        }

        if (preg_match('/^P(\d+)/i', $unitCode, $m) && !preg_match('/^PZ/i', $upper)) {
            $num = $this->formatNumber($m[1]);
            $candidates[] = "{$num}-PZN";
        }

        if (empty($candidates)) {
            $brand = $this->detectCencosudBrand($unitCode);
            $number = $this->extractFirstNumber($unitCode);
            if ($brand && $number !== null) {
                $candidates = array_merge($candidates, $this->candidatesFromNumber($unitCode, $brand));
            }
        }

        return $candidates;
    }

    private function detectCencosudBrand(string $text): ?string
    {
        $lower = mb_strtolower($text, 'UTF-8');

        if (str_contains($lower, 'prezunic')) {
            return 'PZN';
        }
        if (preg_match('/g[\s\-]?barbosa/i', $text)) {
            return 'GBB';
        }
        if (str_contains($lower, 'bretas')) {
            return 'BRE';
        }
        if (str_contains($lower, 'giga') || str_contains($lower, 'atacado')) {
            return 'GIGA';
        }

        return null;
    }

    private function resolveByUnitContent(string $unitCode, string $face): array
    {
        if (preg_match('/assai|assaí/i', $unitCode)) {
            return $this->resolveAssai($unitCode, $face);
        }
        if (preg_match('/ponto[\s\-]*frio|via[\s\-]*varejo|casas[\s\-]*bahia/i', $unitCode)) {
            return $this->resolveViaVarejo($unitCode);
        }
        if (preg_match('/cencosud|prezunic|gbarbosa|bretas|giga/i', $unitCode)) {
            return $this->resolveCencosud($unitCode);
        }

        return [];
    }

    private function resolveGeneric(string $unitCode): array
    {
        $candidates = [];

        if (preg_match_all('/(\d{3,5}-[A-Z]{2,6}(?:-[A-Z])?)/i', $unitCode, $matches)) {
            foreach ($matches[1] as $match) {
                $parts = explode('-', strtoupper($match));
                if (count($parts) >= 2 && ctype_digit($parts[0])) {
                    $candidates[] = $this->formatNumber($parts[0]) . '-' . $parts[1] . (isset($parts[2]) ? '-' . $parts[2] : '');
                }
            }
        }

        $number = $this->extractLeadingNumber($unitCode);
        if ($number && preg_match('/-([A-Z]{2,6})(?:-|$)/i', $unitCode, $m)) {
            $candidates[] = "{$number}-" . strtoupper($m[1]);
        }

        return $candidates;
    }

    private function candidatesFromNumber(string $text, string $sigla): array
    {
        $candidates = [];
        $raw = $this->extractFirstNumber($text);
        if ($raw === null) {
            return [];
        }

        $padded = $this->formatNumber($raw);
        $candidates[] = "{$padded}-{$sigla}";

        if ($raw !== $padded && !str_starts_with($raw, '0')) {
            $candidates[] = "{$raw}-{$sigla}";
        }

        return $candidates;
    }

    private function extractLeadingNumber(string $text): ?string
    {
        if (preg_match('/^(\d+)/', $text, $m)) {
            return $this->formatNumber($m[1]);
        }
        return null;
    }

    private function extractFirstNumber(string $text): ?string
    {
        if (preg_match('/(\d{3,5})/', $text, $m)) {
            return $m[1];
        }
        return null;
    }

    private function formatNumber(string $digits): string
    {
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            return '0000';
        }
        return str_pad($digits, 4, '0', STR_PAD_LEFT);
    }

    private function isNetwork(string $network, array $aliases): bool
    {
        $normalized = $this->mapper->normalizeNetworkName($network);
        if ($normalized === null) {
            return false;
        }

        foreach ($aliases as $alias) {
            if ($normalized === $this->mapper->normalizeNetworkName($alias)) {
                return true;
            }
            if (str_contains($normalized, $this->mapper->normalizeNetworkName($alias) ?? '')) {
                return true;
            }
        }

        return false;
    }

    private function normalizeText(string $text): string
    {
        $text = mb_strtolower(trim($text), 'UTF-8');
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if ($ascii !== false) {
            $text = strtolower($ascii);
        }
        return preg_replace('/\s+/', ' ', $text) ?? $text;
    }

    private function uniqueCandidates(array $candidates): array
    {
        $seen = [];
        $result = [];
        foreach ($candidates as $code) {
            $code = strtoupper(trim($code));
            if ($code === '' || isset($seen[$code])) {
                continue;
            }
            $seen[$code] = true;
            $result[] = $code;
        }
        return $result;
    }
}
