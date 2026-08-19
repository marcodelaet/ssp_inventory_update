<?php

namespace App;

class DataMapper
{
    private AddressNormalizer $addressNormalizer;

    public function __construct(?AddressNormalizer $addressNormalizer = null)
    {
        $this->addressNormalizer = $addressNormalizer ?? new AddressNormalizer();
    }

    public function mapPlanning(array $data): array
    {
        $mapped = [
            'planning_code' => $this->resolvePlanningCode($data),
            'display_name' => $this->first($data, [
                'Denominação', 'Denominacao', 'Display Name', 'Nome', 'Nome da Tela', 'Descrição', 'Descricao', 'Screen Name',
            ]),
            'network' => $this->first($data, [
                'Rede (franquia)', 'Veículo', 'Veiculo', 'Rede', 'Network', 'Media Owner', 'Grupo', 'Publisher',
            ]),
            'venue' => $this->first($data, [
                'Complexo', 'Local', 'Venue', 'Estabelecimento', 'Loja', 'Venue Type', 'Bairro',
            ]),
            'city' => $this->formatCity($this->first($data, ['Cidade', 'City', 'District'])),
            'state' => $this->first($data, ['Estado', 'State', 'UF']),
            'address' => $this->first($data, ['Endereço', 'Endereco', 'Address', 'Site Description']),
            'latitude' => $this->float($this->first($data, ['Latitude', 'Lat'])),
            'longitude' => $this->float($this->first($data, ['Longitude', 'Long', 'Lng'])),
            'screen_type' => $this->first($data, ['Tipo de Ativo', 'Tipo', 'Category', 'Tipo de Tela']),
            'format' => $this->first($data, ['Formato (vertical)', 'Formato', 'Board Format', 'Format']),
            'slots_per_loop' => $this->int($this->first($data, ['Slots', 'Spots / Hour', 'Spots por Loop'])),
            'loop_seconds' => $this->int($this->first($data, ['Loop Duration (Secs)', 'Loop', 'Duração Loop'])),
            'spots_per_hour' => $this->int($this->first($data, ['Spots / Hour', 'Spots por Hora'])),
            'resolution_width' => $this->int($this->first($data, ['Resolution Width (Panel 1 - px)', 'Largura Resolução'])),
            'resolution_height' => $this->int($this->first($data, ['Resolution Height (Panel 1 - px)', 'Altura Resolução'])),
            'panel_width_ft' => $this->float($this->first($data, ['Panel Width (Panel 1 - ft)'])),
            'panel_height_ft' => $this->float($this->first($data, ['Panel Height (Panel 1 - ft)'])),
            'cpm' => $this->float($this->first($data, ['CPM', 'Floor CPM'])),
            'monthly_rate' => $this->float($this->first($data, [
                'Valor de Tabela (semanal)', 'Selling Rate (Monthly)', 'Valor Mensal',
            ])),
            'raw_data' => $data,
        ];

        if (empty($mapped['display_name'])) {
            $mapped['display_name'] = $mapped['planning_code'];
        }

        return $mapped;
    }

    public function mapOnsign(array $data): array
    {
        return [
            'player_name' => $this->first($data, ['Nome do Player', 'Player Name']),
            'player_id' => $this->first($data, ['ID do Player', 'Player ID']),
            'legacy_player_id' => $this->first($data, ['ID Legado do Player']),
            'network' => $this->first($data, ['Rede', 'Network', 'Organização']),
            'venue_name' => $this->first($data, ['Nome do Local', 'Local Name']),
            'location' => $this->first($data, ['Localização', 'Location']),
            'city' => $this->formatCity($this->extractCity($this->first($data, ['Tags do Player', 'Tags de Grupo']))),
            'state' => $this->extractState($this->first($data, ['Tags do Player', 'Tags de Grupo'])),
            'latitude' => null,
            'longitude' => null,
            'screen_brand' => $this->first($data, ['Marca da Tela', 'Screen Brand']),
            'screen_model' => $this->first($data, ['Modelo da Tela', 'Screen Model', 'Modelo do Aparelho']),
            'resolution' => $this->first($data, ['Resolução Nativa', 'Native Resolution']),
            'adsmovil_uuid' => $this->first($data, ['ADSMovil UUID', '* ADSMovil UUID', '*  ADSMovil UUID']),
            'hivestack_api_key' => $this->first($data, ['Hivestack API Key', '* Hivestack API Key']),
            'outcon_publisher_id' => $this->first($data, ['* Outcon Publisher ID']),
            'outcon_screen_id' => $this->first($data, ['* Outcon Screen ID']),
            'raw_data' => $data,
        ];
    }

    public function mapInvian(array $data, ?string $network = null): array
    {
        $unitCode = $this->first($data, [
            'Unidade', 'Unit', 'Unit Code', 'Código Unidade', 'Codigo Unidade', 'Cod Unidade',
        ]);
        $face = $this->first($data, ['Face', 'Frente', 'Screen Facing']);
        $playerId = $this->resolveInvianPlayerId($data, $unitCode, $face);
        $resolvedNetwork = $network ?? $this->extractNetworkFromUnit($unitCode);

        return [
            'player_id' => $playerId,
            'unit_code' => $unitCode ?? '',
            'face' => $face,
            'network' => $resolvedNetwork,
            'city' => $this->formatCity($this->first($data, ['Cidade', 'City', 'Municipio', 'Município'])),
            'screen_type' => $this->first($data, ['Tipo', 'Type', 'Categoria']),
            'address' => $this->first($data, ['Endereço', 'Endereco', 'Address']),
            'schedule' => $this->first($data, ['Horário', 'Horario', 'Schedule']),
            'latitude' => $this->float($this->first($data, ['Latitude', 'Lat'])),
            'longitude' => $this->float($this->first($data, ['Longitude', 'Long', 'Lng'])),
            'width_cm' => $this->float($this->first($data, ['Largura', 'Width'])),
            'height_cm' => $this->float($this->first($data, ['Altura', 'Height'])),
            'enabled' => $this->bool($this->first($data, ['Habilitado', 'Enabled', 'Ativo', 'Active'])),
            'raw_data' => $data,
        ];
    }

    public function resolvePlanningCode(array $data): ?string
    {
        $direct = $this->first($data, [
            'Código do Ativo', 'Codigo do Ativo', 'Cod Ativo',
            'Board Name', 'Board name', 'Inventory ID/UUID', 'Inventory ID', 'Inventory UUID',
            'Código', 'Codigo', 'CÓDIGO', 'Codigo Planning', 'Código Planning', 'Planning Code',
            'Ref ID', 'Screen ID', 'UUID', 'Screen Code', 'Cod Tela', 'Código Tela',
        ]);

        if ($direct) {
            $code = $this->normalizePlanningCode($direct);
            if ($code) {
                return $code;
            }
        }

        return $this->findPlanningCode($data);
    }

    public function resolveInvianPlayerId(array $data, ?string $unitCode = null, ?string $face = null): ?string
    {
        $playerId = $this->first($data, [
            'Player ID', 'Player Id', 'PlayerID', 'ID do Player', 'Id do Player',
            'ID Player', 'Player', 'ID', 'License ID', 'License Id', 'Licença', 'Licenca',
            'Identificador', 'Device ID', 'Device Id', 'Screen ID', 'Screen Id',
        ]);

        if (!$playerId) {
            $playerId = $this->firstHeaderMatching($data, '/(player.*id|id.*player|license.*id|device.*id)/i');
        }

        if ($playerId) {
            return $this->normalizeScalar($playerId);
        }

        $unitCode = $unitCode ?? $this->first($data, ['Unidade', 'Unit', 'Unit Code']);
        $face = $face ?? $this->first($data, ['Face', 'Frente']);

        if ($unitCode) {
            $suffix = $face !== null && $face !== '' ? '-' . $face : '';
            return $this->normalizeScalar($unitCode . $suffix);
        }

        return null;
    }

    private function first(array $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && $this->hasValue($data[$key])) {
                return $this->normalizeScalar($data[$key]);
            }
        }

        $normalizedKeys = $this->normalizeKeyMap($data);

        foreach ($keys as $key) {
            $needle = $this->normalizeKey($key);
            if (isset($normalizedKeys[$needle])) {
                return $normalizedKeys[$needle];
            }
        }

        foreach ($data as $header => $value) {
            if (!$this->hasValue($value)) {
                continue;
            }
            $headerNorm = $this->normalizeKey((string) $header);
            foreach ($keys as $key) {
                $keyNorm = $this->normalizeKey($key);
                if ($headerNorm === $keyNorm) {
                    return $this->normalizeScalar($value);
                }
                if (strlen(str_replace(' ', '', $keyNorm)) <= 2) {
                    continue;
                }
                if (str_contains($headerNorm, $keyNorm)) {
                    return $this->normalizeScalar($value);
                }
            }
        }

        return null;
    }

    private function firstHeaderMatching(array $data, string $pattern): ?string
    {
        foreach ($data as $header => $value) {
            if (!$this->hasValue($value)) {
                continue;
            }
            if (preg_match($pattern, $this->normalizeKey((string) $header))) {
                return $this->normalizeScalar($value);
            }
        }
        return null;
    }

    private function normalizeKeyMap(array $data): array
    {
        $map = [];
        foreach ($data as $header => $value) {
            if (!$this->hasValue($value)) {
                continue;
            }
            $map[$this->normalizeKey((string) $header)] = $this->normalizeScalar($value);
        }
        return $map;
    }

    private function normalizeKey(string $key): string
    {
        $key = preg_replace('/[\x{FEFF}\x{200B}]/u', '', $key) ?? $key;
        $key = preg_replace('/\s+/u', ' ', trim($key)) ?? trim($key);
        $key = mb_strtolower($key, 'UTF-8');
        $translit = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $key);
        if ($translit !== false) {
            $key = strtolower($translit);
        }
        return preg_replace('/[^a-z0-9\/]+/', ' ', $key) ?? $key;
    }

    private function normalizeScalar(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_float($value) && floor($value) == $value) {
            return (string) (int) $value;
        }
        return trim((string) $value);
    }

    private function hasValue(mixed $value): bool
    {
        return $value !== null && $value !== '';
    }

    public function extractNetworkFromUnit(?string $unit): ?string
    {
        if (!$unit) {
            return null;
        }
        if (preg_match('/^\d+-([^-]+)-/i', $unit, $m)) {
            return $m[1];
        }
        return null;
    }

    public function normalizeNetworkName(?string $network): ?string
    {
        if ($network === null || trim($network) === '') {
            return null;
        }

        $name = mb_strtolower(trim($network), 'UTF-8');
        $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
        if ($ascii !== false) {
            $name = strtolower($ascii);
        }

        $slug = preg_replace('/[^a-z0-9]+/', '', $name);
        return $slug !== '' ? $slug : $name;
    }

    public function networksMatch(?string $a, ?string $b): bool
    {
        $na = $this->normalizeNetworkName($a);
        $nb = $this->normalizeNetworkName($b);
        return $na !== null && $nb !== null && $na === $nb;
    }

    public function invianRecordInNetwork(array $record, string $network): bool
    {
        if ($this->networksMatch($record['network'] ?? null, $network)) {
            return true;
        }

        $unitCode = $record['unit_code'] ?? null;
        if ($unitCode) {
            return $this->networksMatch($this->extractNetworkFromUnit($unitCode), $network);
        }

        return false;
    }

    private function formatCity(?string $city): ?string
    {
        return $this->addressNormalizer->formatPlaceName($city);
    }

    private function extractCity(?string $tags): ?string
    {
        if (!$tags) {
            return null;
        }
        $states = ['SP', 'RJ', 'MG', 'RS', 'PR', 'SC', 'BA', 'CE', 'PE', 'DF'];
        foreach (explode("\n", $tags) as $tag) {
            $tag = trim($tag);
            if (!in_array($tag, $states) && strlen($tag) > 2 && !preg_match('/^\d/', $tag)) {
                if (preg_match('/(São Paulo|Rio de Janeiro|Fortaleza|Curitiba|Belo Horizonte|Salvador|Recife|Brasília)/i', $tag)) {
                    return $this->formatCity($tag);
                }
            }
        }
        return null;
    }

    private function extractState(?string $tags): ?string
    {
        if (!$tags) {
            return null;
        }
        foreach (explode("\n", $tags) as $tag) {
            if (preg_match('/^(SP|RJ|MG|RS|PR|SC|BA|CE|PE|DF|GO|PA|AM|MA|MS|MT|ES|PB|RN|AL|SE|PI|TO|RO|AC|AP|RR)$/i', trim($tag))) {
                return strtoupper(trim($tag));
            }
        }
        return null;
    }

    private function float($value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        return (float) str_replace(',', '.', preg_replace('/[^\d.,\-]/', '', (string) $value));
    }

    private function int($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        return (int) preg_replace('/[^\d]/', '', (string) $value);
    }

    private function bool($value): int
    {
        if ($value === null) {
            return 1;
        }
        $lower = strtolower((string) $value);
        return in_array($lower, ['sim', 'yes', 'true', '1', 'ativo', 'active'], true) ? 1 : 0;
    }

    private function normalizePlanningCode(string $value): ?string
    {
        $text = strtoupper(trim($value));
        if ($text === '') {
            return null;
        }

        if (preg_match('/^(\d{4}-[A-Z]{2,5}(?:-[A-Z0-9]+)*)$/', $text, $m)) {
            return $m[1];
        }

        if (preg_match('/(\d{4}-[A-Z]{2,5}(?:-[A-Z0-9]+)*)/', $text, $m)) {
            return $m[1];
        }

        if (preg_match('/^[A-Z0-9\-]{4,}$/', $text)) {
            return $text;
        }

        return $text;
    }

    private function findPlanningCode(array $data): ?string
    {
        foreach ($data as $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $code = $this->normalizePlanningCode((string) $value);
            if ($code && preg_match('/^\d{4}-[A-Z]{2,5}/', $code)) {
                return $code;
            }
        }

        return null;
    }
}
