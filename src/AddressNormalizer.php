<?php

namespace App;

class AddressNormalizer
{
    public const COMPONENT_FIELDS = ['postal_code', 'neighborhood', 'city', 'state', 'country'];
    public const STREET_FIELDS = ['street', 'street_number'];
    public const OPTIONAL_FIELDS = ['complement'];
    public const REQUIRED_FIELDS = ['postal_code', 'neighborhood', 'city', 'state', 'country', 'street', 'street_number'];

    public const FIELD_LABELS = [
        'postal_code' => 'CEP',
        'neighborhood' => 'Bairro',
        'city' => 'Cidade',
        'state' => 'Estado',
        'country' => 'País',
        'street' => 'Logradouro',
        'street_number' => 'Número',
        'complement' => 'Complemento',
    ];

    public function normalizeFromLegacy(array $record, string $source): array
    {
        $fullAddress = $this->extractFullAddress($record, $source);
        $parsed = $this->formatAddressNameFields($this->parseBrazilianAddress($fullAddress));

        foreach (self::REQUIRED_FIELDS as $field) {
            if (empty($record[$field]) && !empty($parsed[$field])) {
                $record[$field] = $parsed[$field];
            }
        }

        if (empty($record['country'])) {
            $record['country'] = 'Brasil';
        }

        if (empty($record['state']) && !empty($parsed['state'])) {
            $record['state'] = $parsed['state'];
        }

        if (empty($record['city']) && !empty($parsed['city'])) {
            $record['city'] = $parsed['city'];
        }

        return $this->formatAddressNameFields($record);
    }

    public function fromGeocode(array $geoAddress, ?string $displayName = null): array
    {
        $state = $geoAddress['state'] ?? $geoAddress['region'] ?? null;
        if (!empty($geoAddress['ISO3166-2-lvl4']) && preg_match('/BR-([A-Z]{2})/', $geoAddress['ISO3166-2-lvl4'], $m)) {
            $state = $m[1];
        } elseif (is_string($state) && preg_match('/\(([^)]+)\)/', $state, $m)) {
            $state = trim($m[1]);
        } elseif (is_string($state) && strlen($state) > 2) {
            $state = $this->stateNameToUf($state) ?? $state;
        }

        $country = $geoAddress['country'] ?? 'Brasil';
        if (strcasecmp($country, 'Brazil') === 0 || strcasecmp($country, 'Brasil') === 0) {
            $country = 'Brasil';
        }

        return $this->formatAddressNameFields(array_filter([
            'postal_code' => $this->normalizePostalCode($geoAddress['postcode'] ?? null),
            'neighborhood' => $this->pickNeighborhoodFromGeocode($geoAddress, $displayName),
            'city' => $this->pickCityFromGeocode($geoAddress, $displayName),
            'state' => $state,
            'country' => $country,
            'street' => $geoAddress['road'] ?? $geoAddress['pedestrian'] ?? $geoAddress['footway'] ?? null,
            'street_number' => $geoAddress['house_number'] ?? null,
        ], fn ($value) => $value !== null && $value !== ''));
    }

    public function formatPlaceName(?string $value): ?string
    {
        $value = $this->trimOrNull($value);
        if ($value === null) {
            return null;
        }

        $words = preg_split('/\s+/u', $value) ?: [];
        $formatted = [];

        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }

            $lower = mb_strtolower($word, 'UTF-8');
            $first = mb_substr($lower, 0, 1, 'UTF-8');
            $rest = mb_substr($lower, 1, null, 'UTF-8');
            $formatted[] = mb_strtoupper($first, 'UTF-8') . $rest;
        }

        if ($formatted === []) {
            return null;
        }

        return implode(' ', $formatted);
    }

    public function formatCountry(?string $value): ?string
    {
        $value = $this->trimOrNull($value);
        if ($value === null) {
            return null;
        }

        if (strcasecmp($value, 'Brazil') === 0 || strcasecmp($value, 'Brasil') === 0) {
            return 'Brasil';
        }

        return $this->formatPlaceName($value);
    }

    public function normalizeAddressNameFields(array $data): array
    {
        return $this->formatAddressNameFields($data);
    }

    public function buildFullAddress(array $record): string
    {
        $streetParts = [];
        $streetLine = trim($record['street'] ?? '');
        if ($streetLine !== '') {
            if (!empty($record['street_number'])) {
                $streetLine .= ', ' . $record['street_number'];
            }
            $streetParts[] = $streetLine;
        }
        if (!empty($record['complement'])) {
            $streetParts[] = $record['complement'];
        }

        $parts = array_filter([
            implode(' - ', $streetParts) ?: null,
            $record['neighborhood'] ?? null,
            $record['city'] ?? null,
            $record['state'] ?? null,
            $this->formatPostalCode($record['postal_code'] ?? null),
            $record['country'] ?? null,
        ]);

        return implode(' - ', $parts);
    }

    public function missingFields(array $record): array
    {
        return $this->missingFieldsFromList($record, self::REQUIRED_FIELDS);
    }

    public function missingComponentFields(array $record): array
    {
        return $this->missingFieldsFromList($record, self::COMPONENT_FIELDS);
    }

    public function missingStreetFields(array $record): array
    {
        return $this->missingFieldsFromList($record, self::STREET_FIELDS);
    }

    public function formatFieldLabels(array $fields): string
    {
        return implode(', ', array_map(
            fn ($field) => self::FIELD_LABELS[$field] ?? $field,
            $fields
        ));
    }

    public function mergeMissingOnly(array $record, array $suggested): array
    {
        $merged = [];
        foreach ($suggested as $field => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if ($this->isEmptyField($record, $field)) {
                $merged[$field] = $value;
            }
        }

        return $merged;
    }

    /**
     * Campos de endereço preenchidos no cadastro, porém divergentes da sugestão (ex.: geolocalização).
     *
     * @return string[]
     */
    public function mismatchComponentFields(array $record, array $suggested): array
    {
        $mismatched = [];
        foreach (self::COMPONENT_FIELDS as $field) {
            if ($this->isEmptyField($record, $field)) {
                continue;
            }
            $suggestedValue = $suggested[$field] ?? null;
            if ($suggestedValue === null || trim((string) $suggestedValue) === '') {
                continue;
            }
            if ($field === 'neighborhood') {
                if (!$this->isPlausibleNeighborhood(
                    (string) $suggestedValue,
                    [],
                    null,
                    $record['city'] ?? null,
                    array_merge($record, $suggested)
                )) {
                    continue;
                }
                if ($this->looksLikeSublocality((string) $suggestedValue)
                    && !$this->looksLikeSublocality((string) $record[$field])) {
                    continue;
                }
            }
            if ($field === 'state' && !$this->isValidBrazilianUf((string) $suggestedValue)) {
                continue;
            }
            if ($field === 'city' && !$this->isPlausibleCity((string) $suggestedValue, $record)) {
                continue;
            }
            if (!$this->valuesMatch($record[$field], $suggestedValue)) {
                $mismatched[] = $field;
            }
        }

        return $mismatched;
    }

    /**
     * Seleciona sugestões para campos ausentes ou explicitamente marcados para correção.
     */
    public function pickSuggestedCorrections(array $record, array $suggested, array $fields): array
    {
        $picked = [];
        foreach ($fields as $field) {
            $value = $suggested[$field] ?? null;
            if ($value === null || trim((string) $value) === '') {
                continue;
            }
            $picked[$field] = $value;
        }

        if (!$this->isEmptyField($record, 'street_number')) {
            unset($picked['street_number'], $picked['complement']);
        }

        return $this->stripInvalidStreetSuggestion($record, $this->stripInvalidNeighborhoodSuggestion($record, $this->stripInvalidCitySuggestion($record, $picked)));
    }

    private function stripInvalidCitySuggestion(array $record, array $suggested): array
    {
        if (!isset($suggested['city'])) {
            return $suggested;
        }

        $city = trim((string) $suggested['city']);
        if ($city === '' || !$this->isPlausibleCity($city, $record, $suggested)) {
            unset($suggested['city']);
        }

        return $suggested;
    }

    public function isPlausibleCity(string $value, array $record, array $context = []): bool
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) < 3) {
            return false;
        }

        if ($this->looksLikeSublocality($value)) {
            return false;
        }

        $neighborhood = trim((string) ($context['neighborhood'] ?? $record['neighborhood'] ?? ''));
        if ($neighborhood !== '' && $this->valuesMatch($value, $neighborhood)) {
            return false;
        }

        if (!$this->isEmptyField($record, 'neighborhood')
            && $this->valuesMatch($value, $record['neighborhood'])
            && ($this->isEmptyField($record, 'city') || !$this->valuesMatch($value, $record['city']))) {
            return false;
        }

        return true;
    }

    private function stripInvalidNeighborhoodSuggestion(array $record, array $suggested): array
    {
        if (!isset($suggested['neighborhood'])) {
            return $suggested;
        }

        $neighborhood = trim((string) $suggested['neighborhood']);
        if ($neighborhood === ''
            || !$this->isPlausibleNeighborhood(
                $neighborhood,
                [],
                null,
                $record['city'] ?? null,
                array_merge($record, $suggested)
            )
            || $this->looksLikeMunicipalityName($neighborhood)) {
            unset($suggested['neighborhood']);

            return $suggested;
        }

        if (!$this->isEmptyField($record, 'neighborhood')
            && $this->looksLikeSublocality((string) $record['neighborhood'])
            && !$this->looksLikeSublocality($neighborhood)
            && $this->looksLikeBusinessOrPoi($neighborhood, [], null)) {
            unset($suggested['neighborhood']);
        }

        if (!$this->isEmptyField($record, 'neighborhood')
            && $this->looksLikeSublocality($neighborhood)
            && !$this->looksLikeSublocality((string) $record['neighborhood'])) {
            unset($suggested['neighborhood']);
        }

        return $suggested;
    }

    public function applyManualAddressInput(array $updates, array $record, array $manual): array
    {
        if (!empty($manual['street_number']) && $this->isEmptyField($record, 'street_number')) {
            $updates['street_number'] = trim((string) $manual['street_number']);
        }

        if (!empty($manual['complement']) && $this->isEmptyField($record, 'complement')) {
            $updates['complement'] = trim((string) $manual['complement']);
        }

        return $updates;
    }

    public function suggestComponents(array $record, string $source, ?GeocodingService $geocoder = null, ?int &$geocodeUsed = null, int $geocodeLimit = 0): array
    {
        $record = $this->hydrateLegacyLocationFields($record, $source);
        $parsed = $this->parseBrazilianAddress($this->extractFullAddress($record, $source));
        $reference = array_filter($parsed, fn ($value) => $value !== null && trim((string) $value) !== '');
        $suggested = $this->mergeMissingOnly($record, $parsed);

        $lat = isset($record['latitude']) ? (float) $record['latitude'] : null;
        $lng = isset($record['longitude']) ? (float) $record['longitude'] : null;
        $hasCoords = $lat !== null && $lng !== null && (abs($lat) > 0.000001 || abs($lng) > 0.000001);

        $meta = ['geocode_display' => null, 'geocode_used' => false, 'geocode_status' => null];

        if ($hasCoords && $geocoder !== null) {
            $allowRemote = $geocodeUsed === null || $geocodeUsed < $geocodeLimit;
            $geoMeta = $geocoder->reverseWithMeta($lat, $lng, $allowRemote);
            if ($geoMeta['source'] === 'remote' && $geocodeUsed !== null) {
                $geocodeUsed++;
            }

            $meta['geocode_status'] = $geoMeta['source'];
            $geo = $geoMeta['data'];
            if ($geo) {
                $meta['geocode_display'] = $geo['display_name'] ?? null;
                $meta['geocode_used'] = true;
                $fromGeo = $this->fromGeocode($geo['address'] ?? [], $geo['display_name'] ?? null);
                $reference = array_merge($reference, array_filter(
                    $fromGeo,
                    fn ($value) => $value !== null && trim((string) $value) !== ''
                ));
                $suggested = array_merge($suggested, $this->mergeMissingOnly($record, $fromGeo));
            }
        }

        if ($this->isEmptyField($record, 'country') && empty($suggested['country'])) {
            $suggested['country'] = 'Brasil';
            if (empty($reference['country'])) {
                $reference['country'] = 'Brasil';
            }
        }

        $suggested = $this->stripInvalidSuggestions($record, $suggested);
        $reference = $this->stripInvalidSuggestions($record, $reference);

        return ['suggested' => $suggested, 'reference' => $reference, 'meta' => $meta];
    }

    private function stripInvalidSuggestions(array $record, array $suggested): array
    {
        $suggested = $this->stripInvalidStreetSuggestion($record, $suggested);
        $suggested = $this->stripInvalidNeighborhoodSuggestion($record, $suggested);
        $suggested = $this->stripInvalidCitySuggestion($record, $suggested);

        return $suggested;
    }

    public function finalizeAddressUpdates(array $record, array $updates, array $explicitFields = []): array
    {
        $explicitFields = array_values(array_unique($explicitFields));

        foreach (['street', 'street_number'] as $streetField) {
            if (!array_key_exists($streetField, $updates)) {
                continue;
            }

            $wasMissing = $this->isEmptyField($record, $streetField);
            $explicitlyProvided = in_array($streetField, $explicitFields, true);
            if (!$wasMissing && !$explicitlyProvided) {
                unset($updates[$streetField]);
            }
        }

        if (isset($updates['street'], $updates['neighborhood'])
            && $this->valuesMatch($updates['street'], $updates['neighborhood'])) {
            unset($updates['street']);
        }

        if (isset($updates['street']) && !$this->isEmptyField($record, 'street')
            && $this->valuesMatch($updates['street'], $record['street'])) {
            unset($updates['street']);
        }

        if (isset($updates['street']) && !$this->isEmptyField($record, 'neighborhood')
            && $this->valuesMatch($updates['street'], $record['neighborhood'])) {
            unset($updates['street']);
        }

        return $this->formatAddressNameFields($updates);
    }

    private function stripInvalidStreetSuggestion(array $record, array $suggested): array
    {
        if (isset($suggested['street'], $suggested['neighborhood'])
            && $this->valuesMatch($suggested['street'], $suggested['neighborhood'])) {
            unset($suggested['street']);
        }

        if (isset($suggested['street']) && !$this->isEmptyField($record, 'neighborhood')
            && $this->valuesMatch($suggested['street'], $record['neighborhood'])) {
            unset($suggested['street']);
        }

        return $suggested;
    }

    /**
     * Incorpora sugestões externas (ex.: Planning vinculado) sem sobrescrever campos já preenchidos no cadastro.
     * Valores externos têm prioridade sobre sugestões já presentes no array $suggested.
     */
    public function mergeExternalSuggestions(array $record, array $suggested, array $external): array
    {
        $external = $this->mergeMissingOnly($record, $external);
        if (empty($external)) {
            return $this->stripInvalidSuggestions($record, $suggested);
        }

        $merged = array_merge($suggested, $external);

        return $this->stripInvalidSuggestions($record, $merged);
    }

    private function looksLikeStreetPrefix(string $value): bool
    {
        return (bool) preg_match(
            '/^(rua|r\.|av\.?|avenida|alameda|al\.|travessa|tv\.|rodovia|br\-|estrada|praça|praca|largo|via|viela)\b/iu',
            trim($value)
        );
    }

    private function valuesMatch(mixed $left, mixed $right): bool
    {
        return mb_strtolower(trim((string) $left)) === mb_strtolower(trim((string) $right));
    }

    private function pickNeighborhoodFromGeocode(array $geoAddress, ?string $displayName = null): ?string
    {
        $city = $this->pickCityFromGeocode($geoAddress, $displayName);
        $candidates = array_values(array_filter(
            $this->collectNeighborhoodCandidates($geoAddress, $city),
            fn (array $candidate): bool => $this->isPlausibleNeighborhood($candidate['value'], $geoAddress, $displayName, $city)
        ));
        $picked = !empty($candidates) ? $this->selectMainNeighborhood($candidates) : null;
        if ($picked !== null) {
            return $picked;
        }

        if ($displayName !== null && $displayName !== '') {
            return $this->pickNeighborhoodFromDisplayName($displayName, $city, $geoAddress);
        }

        return null;
    }

    private function pickCityFromGeocode(array $geoAddress, ?string $displayName = null): ?string
    {
        $candidates = [];
        foreach (['municipality', 'town', 'city', 'county'] as $field) {
            $value = $this->trimOrNull($geoAddress[$field] ?? null);
            if ($value !== null) {
                $candidates[$field] = $value;
            }
        }

        if ($candidates === []) {
            return null;
        }

        if ($displayName === null || trim($displayName) === '') {
            return $candidates['municipality']
                ?? $candidates['town']
                ?? $candidates['city']
                ?? $candidates['county']
                ?? null;
        }

        $parts = array_values(array_filter(
            array_map('trim', explode(',', $displayName)),
            static fn (string $part): bool => $part !== ''
        ));

        $matches = [];
        foreach ($parts as $index => $part) {
            foreach ($candidates as $field => $candidate) {
                if ($this->valuesMatch($part, $candidate)) {
                    $matches[] = [
                        'index' => $index,
                        'name' => $part,
                        'field' => $field,
                    ];
                }
            }
        }

        if ($matches !== []) {
            foreach ($matches as $match) {
                if ($match['index'] === 0) {
                    continue;
                }

                $before = $parts[$match['index'] - 1];
                if ($this->isPlausibleNeighborhood($before, $geoAddress, $displayName, $match['name'])) {
                    return $match['name'];
                }
            }

            usort($matches, static function (array $a, array $b): int {
                $fieldPriority = [
                    'municipality' => 1,
                    'town' => 2,
                    'city' => 3,
                    'county' => 4,
                ];
                $left = $fieldPriority[$a['field']] ?? 99;
                $right = $fieldPriority[$b['field']] ?? 99;
                if ($left !== $right) {
                    return $left <=> $right;
                }

                return $a['index'] <=> $b['index'];
            });

            return $matches[0]['name'];
        }

        return $candidates['municipality']
            ?? $candidates['town']
            ?? $candidates['city']
            ?? $candidates['county']
            ?? null;
    }

    private function extractCityFromGeocode(array $geoAddress): ?string
    {
        return $this->trimOrNull(
            $geoAddress['city']
            ?? $geoAddress['town']
            ?? $geoAddress['municipality']
            ?? $geoAddress['village']
            ?? null
        );
    }

    /**
     * @return string[]
     */
    private function collectMunicipalityNames(array $geoAddress, ?string $displayName = null, ?string $selectedCity = null): array
    {
        $names = [];

        foreach (['city', 'town', 'municipality', 'county', 'state_district'] as $field) {
            $value = $this->trimOrNull($geoAddress[$field] ?? null);
            if ($value !== null) {
                $names[] = mb_strtolower($value);
            }
        }

        if ($selectedCity !== null && trim($selectedCity) !== '') {
            $names[] = mb_strtolower(trim($selectedCity));
        }

        if ($displayName !== null && $displayName !== '') {
            foreach (explode(',', $displayName) as $part) {
                $part = trim($part);
                if ($part !== '' && $this->looksLikeMunicipalityName($part)) {
                    $names[] = mb_strtolower($part);
                }
            }
        }

        return array_values(array_unique($names));
    }

    private function looksLikeMunicipalityName(string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return false;
        }

        if (preg_match('/^(são|sao|santa|santo)\s+/iu', $value)) {
            return true;
        }

        if (preg_match('/\b(do|da|de)\s+(campo|freitas|serra|mar|paulo|guaçu|guacu|calha|par|sol|januário|januario)\b/iu', $value)) {
            return true;
        }

        return false;
    }

    /**
     * @return list<array{value: string, field: string, priority: int, is_sublocality: bool}>
     */
    private function collectNeighborhoodCandidates(array $geoAddress, ?string $city): array
    {
        $fields = [
            'city_district' => 1,
            'suburb' => 2,
            'neighbourhood' => 3,
            'quarter' => 4,
        ];

        $candidates = [];
        foreach ($fields as $field => $priority) {
            $value = $this->trimOrNull($geoAddress[$field] ?? null);
            if ($value === null) {
                continue;
            }
            if ($city !== null && $this->valuesMatch($value, $city)) {
                continue;
            }

            $candidates[] = [
                'value' => $value,
                'field' => $field,
                'priority' => $priority,
                'is_sublocality' => $this->looksLikeSublocality($value),
            ];
        }

        return $candidates;
    }

    /**
     * @param list<array{value: string, field: string, priority: int, is_sublocality: bool}> $candidates
     */
    private function selectMainNeighborhood(array $candidates): ?string
    {
        if (empty($candidates)) {
            return null;
        }

        usort($candidates, static function (array $a, array $b): int {
            $priority = $a['priority'] <=> $b['priority'];
            if ($priority !== 0) {
                return $priority;
            }

            if ($a['is_sublocality'] !== $b['is_sublocality']) {
                return $a['is_sublocality'] <=> $b['is_sublocality'];
            }

            return strcmp($a['value'], $b['value']);
        });

        return $candidates[0]['value'];
    }

    private function pickNeighborhoodFromDisplayName(string $displayName, ?string $city, array $geoAddress): ?string
    {
        $parts = array_values(array_filter(
            array_map('trim', explode(',', $displayName)),
            static fn (string $part): bool => $part !== ''
        ));

        if (empty($parts)) {
            return null;
        }

        $cityIndex = null;
        if ($city !== null) {
            foreach ($parts as $index => $part) {
                if ($this->valuesMatch($part, $city)) {
                    $cityIndex = $index;
                    break;
                }
            }
        }

        if ($cityIndex === null || $cityIndex === 0) {
            return null;
        }

        foreach (['city_district', 'suburb'] as $field) {
            $district = $this->trimOrNull($geoAddress[$field] ?? null);
            if ($district === null) {
                continue;
            }

            for ($index = $cityIndex - 1; $index >= 0; $index--) {
                if ($this->valuesMatch($parts[$index], $district)
                    && $this->isPlausibleNeighborhood($parts[$index], $geoAddress, $displayName, $city)) {
                    return $parts[$index];
                }
            }
        }

        $direct = $parts[$cityIndex - 1] ?? null;
        if ($direct !== null && $this->isPlausibleNeighborhood($direct, $geoAddress, $displayName, $city)) {
            return $direct;
        }

        for ($index = $cityIndex - 2; $index >= 0; $index--) {
            $part = $parts[$index];
            if ($this->isPlausibleNeighborhood($part, $geoAddress, $displayName, $city)) {
                return $part;
            }
        }

        return null;
    }

    public function isPlausibleNeighborhood(
        string $value,
        array $geoAddress = [],
        ?string $displayName = null,
        ?string $selectedCity = null,
        array $context = []
    ): bool {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) < 3) {
            return false;
        }

        if ($this->looksLikeStreetPrefix($value)) {
            return false;
        }

        $street = trim((string) ($context['street'] ?? ''));
        if ($street !== '' && $this->valuesMatch($value, $street)) {
            return false;
        }

        if ($selectedCity !== null && $this->valuesMatch($value, $selectedCity)) {
            return false;
        }

        if ($this->looksLikeMunicipalityName($value)) {
            return false;
        }

        $municipalities = $this->collectMunicipalityNames($geoAddress, $displayName, $selectedCity);
        if (in_array(mb_strtolower($value), $municipalities, true)) {
            return false;
        }

        if ($this->looksLikeBusinessOrPoi($value, $geoAddress, $displayName)) {
            return false;
        }

        if ($this->isNonNeighborhoodDisplayPart($value, $geoAddress)) {
            return false;
        }

        return true;
    }

    private function looksLikeBusinessOrPoi(string $value, array $geoAddress, ?string $displayName = null): bool
    {
        $value = trim($value);
        if ($value === '') {
            return true;
        }

        foreach (['name', 'shop', 'amenity', 'leisure', 'office', 'brand', 'operator', 'building'] as $field) {
            $geoValue = $this->trimOrNull($geoAddress[$field] ?? null);
            if ($geoValue !== null && $this->valuesMatch($value, $geoValue)) {
                return true;
            }
        }

        if (preg_match(
            '/\b(atacad(?:ista|ao)?|supermercad[oa]|hipermercad[oa]|mercad[oa]|loja|shopping|'
            . 'posto|farm[aá]cia|drogaria|caf[eé]|restaurante|lanchonete|padaria|banco|hotel|motel|'
            . 'centro comercial|galeria|dep[oó]sito|distribuidor[aa]?|varejo|'
            . 'assai|assa[ií]|carrefour|extra|walmart|p[aã]o de a[cç][uú]car|'
            . 'atacado|wholesale|retail)\b/iu',
            $value
        )) {
            return true;
        }

        if ($displayName !== null && $displayName !== '') {
            $firstPart = trim(explode(',', $displayName, 2)[0] ?? '');
            if ($firstPart !== ''
                && $this->valuesMatch($value, $firstPart)
                && !$this->looksLikeSublocality($value)) {
                return true;
            }
        }

        return false;
    }

    private function isNonNeighborhoodDisplayPart(string $part, array $geoAddress): bool
    {
        if (preg_match('/^\d+$/', $part)) {
            return true;
        }

        if (preg_match('/^\d{5}-?\d{3}$/', $part)) {
            return true;
        }

        if (preg_match('/^regi[aã]o\b/iu', $part)) {
            return true;
        }

        if (preg_match('/^(brasil|brazil)$/iu', $part)) {
            return true;
        }

        $road = $this->trimOrNull($geoAddress['road'] ?? null);
        if ($road !== null && $this->valuesMatch($part, $road)) {
            return true;
        }

        $state = $this->trimOrNull($geoAddress['state'] ?? null);
        if ($state !== null && $this->valuesMatch($part, $state)) {
            return true;
        }

        return false;
    }

    private function trimOrNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);
        return $trimmed === '' ? null : $trimmed;
    }

    private function isContainedIn(string $needle, string $haystack): bool
    {
        $needle = mb_strtolower(trim($needle));
        $haystack = mb_strtolower(trim($haystack));
        if ($needle === '' || $haystack === '' || $needle === $haystack) {
            return false;
        }

        return str_contains($haystack, $needle);
    }

    private function looksLikeSublocality(string $value): bool
    {
        return (bool) preg_match(
            '/^(vila|vl\.?|jardim|jd\.?|parque|pq\.?|chácara|chacara|conjunto|cj\.?|loteamento|'
            . 'residencial|res\.?|recanto|conj\.?|bairro|setor|largo|aeroporto|distrito|'
            . 'núcleo|nucleo)\b/iu',
            trim($value)
        );
    }

    public function hydrateLegacyLocationFields(array $record, string $source): array
    {
        if (!$this->isEmptyField($record, 'state')) {
            $record['state'] = $this->normalizeState($record['state']);
        }

        if ($this->isEmptyField($record, 'street') && !empty($record['address']) && $source !== 'onsign') {
            $parsed = $this->parseBrazilianAddress($record['address']);
            if (!empty($parsed['street'])) {
                $record['street'] = $parsed['street'];
            }
        }

        if ($this->isEmptyField($record, 'street') && !empty($record['location']) && $source === 'onsign') {
            $parsed = $this->parseBrazilianAddress($record['location']);
            if (!empty($parsed['street'])) {
                $record['street'] = $parsed['street'];
            }
        }

        if ($this->isEmptyField($record, 'street_number') && !empty($record['address']) && $source !== 'onsign') {
            $parsed = $this->parseBrazilianAddress($record['address']);
            if (!empty($parsed['street_number'])) {
                $record['street_number'] = $parsed['street_number'];
            }
        }

        if ($this->isEmptyField($record, 'street_number') && !empty($record['location']) && $source === 'onsign') {
            $parsed = $this->parseBrazilianAddress($record['location']);
            if (!empty($parsed['street_number'])) {
                $record['street_number'] = $parsed['street_number'];
            }
        }

        return $this->formatAddressNameFields($record);
    }

    public function filterSuggestedForRecord(array $record, array $suggested): array
    {
        $filtered = $this->mergeMissingOnly($record, $suggested);

        if (!$this->isEmptyField($record, 'street_number')) {
            unset($filtered['street_number'], $filtered['complement']);
        }

        return $this->stripInvalidStreetSuggestion($record, $filtered);
    }

    public function getLegacyAddressText(array $record, string $source): ?string
    {
        if ($source === 'onsign' && !empty($record['location'])) {
            return trim((string) $record['location']);
        }

        if (!empty($record['address'])) {
            return trim((string) $record['address']);
        }

        return null;
    }

    public function legacyAddressContainsStreet(?string $legacyAddress, ?string $street): bool
    {
        if ($legacyAddress === null || $street === null) {
            return false;
        }

        $legacy = mb_strtolower(trim($legacyAddress));
        $needle = mb_strtolower(trim($street));
        if ($needle === '' || mb_strlen($needle) < 3) {
            return false;
        }

        return str_contains($legacy, $needle);
    }

    public function extractLegacyStreet(array $record, string $source): ?string
    {
        $legacy = $this->getLegacyAddressText($record, $source);
        if ($legacy === null || $legacy === '') {
            return null;
        }

        $parsed = $this->parseBrazilianAddress($legacy);
        if (!empty($parsed['street'])) {
            return $this->formatPlaceName(trim($parsed['street'])) ?? trim($parsed['street']);
        }

        $parts = preg_split('/\s*[-,|]\s*/', $legacy) ?: [];
        $first = trim($parts[0] ?? $legacy);
        if ($first !== '' && $this->looksLikeStreetPrefix($first)) {
            return $this->formatPlaceName($first) ?? $first;
        }

        return $first !== '' ? ($this->formatPlaceName($first) ?? $first) : null;
    }

    /**
     * Garante que street seja gravado quando vazio no cadastro, usando escolha manual,
     * sugestão do checking ou extração do endereço legado (address/location).
     */
    public function ensureStreetPersisted(array $record, string $source, array $updates, array $payload = []): array
    {
        if (!$this->isEmptyField($record, 'street') || !empty($updates['street'])) {
            return $updates;
        }

        $candidates = [
            trim((string) ($payload['manual']['street'] ?? '')),
            trim((string) ($payload['suggested']['street'] ?? '')),
            trim((string) ($updates['street'] ?? '')),
            trim((string) ($this->extractLegacyStreet($record, $source) ?? '')),
        ];

        $hydrated = $this->hydrateLegacyLocationFields($record, $source);
        $hydratedStreet = trim((string) ($hydrated['street'] ?? ''));
        if ($hydratedStreet !== '') {
            $candidates[] = $hydratedStreet;
        }

        foreach ($candidates as $street) {
            if ($street === '' || $this->isInvalidStreetCandidate($record, $street)) {
                continue;
            }

            $updates['street'] = $street;
            break;
        }

        return $this->formatAddressNameFields($updates);
    }

    public function streetsAreSimilar(?string $left, ?string $right): bool
    {
        if ($left === null || $right === null) {
            return false;
        }

        $normalizedLeft = $this->normalizeStreetForComparison($left);
        $normalizedRight = $this->normalizeStreetForComparison($right);
        if ($normalizedLeft === '' || $normalizedRight === '') {
            return false;
        }

        if ($normalizedLeft === $normalizedRight) {
            return true;
        }

        if (str_contains($normalizedLeft, $normalizedRight) || str_contains($normalizedRight, $normalizedLeft)) {
            return true;
        }

        $tokensLeft = array_values(array_filter(explode(' ', $normalizedLeft), fn ($token) => strlen($token) > 2));
        $tokensRight = array_values(array_filter(explode(' ', $normalizedRight), fn ($token) => strlen($token) > 2));
        if (empty($tokensLeft) || empty($tokensRight)) {
            return false;
        }

        $intersect = count(array_intersect($tokensLeft, $tokensRight));
        $minTokens = min(count($tokensLeft), count($tokensRight));

        return $minTokens > 0 && ($intersect / $minTokens) >= 0.7;
    }

    /**
     * @return array{
     *     needs_choice: bool,
     *     options: array<int, array{source: string, label: string, value: string}>,
     *     similar: bool,
     *     default_source: ?string
     * }
     */
    public function resolveStreetChoice(array $record, string $source, ?string $geoStreet = null): array
    {
        if (!$this->isEmptyField($record, 'street')) {
            return [
                'needs_choice' => false,
                'options' => [],
                'similar' => false,
                'default_source' => null,
            ];
        }

        $legacyStreet = $this->trimOrNull($this->extractLegacyStreet($record, $source));
        $geoStreet = $this->trimOrNull($geoStreet);

        if ($geoStreet && $this->isInvalidStreetCandidate($record, $geoStreet)) {
            $geoStreet = null;
        }

        $options = [];
        if ($legacyStreet) {
            $options[] = [
                'source' => 'legacy',
                'label' => 'Endereço cadastrado (address)',
                'value' => $this->formatPlaceName($legacyStreet) ?? $legacyStreet,
            ];
        }
        if ($geoStreet) {
            $options[] = [
                'source' => 'geolocation',
                'label' => 'Geolocalização',
                'value' => $this->formatPlaceName($geoStreet) ?? $geoStreet,
            ];
        }

        if (empty($options)) {
            return [
                'needs_choice' => false,
                'options' => [],
                'similar' => false,
                'default_source' => null,
            ];
        }

        if (count($options) === 2 && $this->valuesMatch($options[0]['value'], $options[1]['value'])) {
            return [
                'needs_choice' => true,
                'options' => [$options[0]],
                'similar' => true,
                'default_source' => $options[0]['source'],
            ];
        }

        $similar = count($options) === 2
            && $this->streetsAreSimilar($options[0]['value'], $options[1]['value']);

        $defaultSource = count($options) === 1
            ? $options[0]['source']
            : ($similar ? 'legacy' : null);

        return [
            'needs_choice' => true,
            'options' => $options,
            'similar' => $similar,
            'default_source' => $defaultSource,
        ];
    }

    private function normalizeStreetForComparison(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = iconv('UTF-8', 'ASCII//TRANSLIT', $value) ?: $value;
        $value = preg_replace('/[^a-z0-9\s]/', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        $replacements = [
            '/\bav\b/' => 'avenida',
            '/\bavenida\b/' => 'avenida',
            '/\br\b/' => 'rua',
            '/\brua\b/' => 'rua',
            '/\best\b/' => 'estrada',
            '/\bestrada\b/' => 'estrada',
            '/\brod\b/' => 'rodovia',
            '/\brodovia\b/' => 'rodovia',
            '/\btrav\b/' => 'travessa',
            '/\btravessa\b/' => 'travessa',
            '/\bal\b/' => 'alameda',
            '/\balameda\b/' => 'alameda',
        ];

        foreach ($replacements as $pattern => $replacement) {
            $value = preg_replace($pattern, $replacement, $value) ?? $value;
        }

        return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }

    /**
     * @return array{street: ?string, contained_in_legacy: bool, needs_confirmation: bool}
     * @deprecated Use resolveStreetChoice()
     */
    public function resolveStreetForComponentApply(
        array $record,
        string $source,
        ?string $displayStreet = null,
        ?string $suggestedStreet = null
    ): array {
        if (!$this->isEmptyField($record, 'street')) {
            return ['street' => null, 'contained_in_legacy' => false, 'needs_confirmation' => false];
        }

        $legacy = $this->getLegacyAddressText($record, $source);
        $hydrated = $this->hydrateLegacyLocationFields($record, $source);

        $displayStreet = $this->trimOrNull($displayStreet ?? ($hydrated['street'] ?? null));
        if ($displayStreet === null && $legacy !== null) {
            $parsed = $this->parseBrazilianAddress($legacy);
            $displayStreet = $this->trimOrNull($parsed['street'] ?? null);
        }

        if ($displayStreet && $legacy && $this->legacyAddressContainsStreet($legacy, $displayStreet)) {
            return [
                'street' => $displayStreet,
                'contained_in_legacy' => true,
                'needs_confirmation' => false,
            ];
        }

        $fallback = $this->trimOrNull($suggestedStreet);
        if ($fallback && $this->isInvalidStreetCandidate($record, $fallback)) {
            $fallback = null;
        }

        if ($fallback) {
            return [
                'street' => $fallback,
                'contained_in_legacy' => false,
                'needs_confirmation' => true,
            ];
        }

        return ['street' => null, 'contained_in_legacy' => false, 'needs_confirmation' => false];
    }

    private function isInvalidStreetCandidate(array $record, string $street): bool
    {
        if (!$this->isEmptyField($record, 'neighborhood')
            && $this->valuesMatch($street, $record['neighborhood'])) {
            return true;
        }

        return false;
    }

    public function normalizeState(?string $state): ?string
    {
        if ($state === null || trim($state) === '') {
            return null;
        }

        $state = trim($state);
        if (strlen($state) === 2) {
            $uf = strtoupper($state);

            return $this->isValidBrazilianUf($uf) ? $uf : null;
        }

        $uf = $this->stateNameToUf($state);

        return $uf ?? null;
    }

    public function isValidBrazilianUf(string $value): bool
    {
        static $valid = [
            'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG',
            'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO',
        ];

        return in_array(strtoupper(trim($value)), $valid, true);
    }

    private function missingFieldsFromList(array $record, array $fields): array
    {
        $missing = [];
        foreach ($fields as $field) {
            if ($this->isEmptyField($record, $field)) {
                $missing[] = $field;
            }
        }

        return $missing;
    }

    public function isEmptyField(array $record, string $field): bool
    {
        if (!array_key_exists($field, $record)) {
            return true;
        }

        $value = $record[$field];
        return $value === null || $value === '';
    }

    private function stateNameToUf(string $name): ?string
    {
        $map = [
            'acre' => 'AC', 'alagoas' => 'AL', 'amapa' => 'AP', 'amazonas' => 'AM',
            'bahia' => 'BA', 'ceara' => 'CE', 'distrito federal' => 'DF', 'espirito santo' => 'ES',
            'goias' => 'GO', 'maranhao' => 'MA', 'mato grosso' => 'MT', 'mato grosso do sul' => 'MS',
            'minas gerais' => 'MG', 'para' => 'PA', 'paraiba' => 'PB', 'parana' => 'PR',
            'pernambuco' => 'PE', 'piaui' => 'PI', 'rio de janeiro' => 'RJ', 'rio grande do norte' => 'RN',
            'rio grande do sul' => 'RS', 'rondonia' => 'RO', 'roraima' => 'RR', 'santa catarina' => 'SC',
            'sao paulo' => 'SP', 'sergipe' => 'SE', 'tocantins' => 'TO',
        ];

        $key = strtolower(trim(iconv('UTF-8', 'ASCII//TRANSLIT', $name) ?: $name));
        return $map[$key] ?? null;
    }

    public function hasStructuredAddress(array $record): bool
    {
        return !empty($record['street']) || !empty($record['city']);
    }

    public function parseBrazilianAddress(?string $address): array
    {
        if ($address === null || trim($address) === '') {
            return [];
        }

        $text = trim(preg_replace('/\s+/', ' ', $address));
        $parsed = [];

        if (preg_match('/\b(\d{5})-?(\d{3})\b/', $text, $m)) {
            $parsed['postal_code'] = $m[1] . $m[2];
            $text = trim(str_replace($m[0], '', $text), " ,-");
        }

        if (preg_match_all('/\b([A-Z]{2})\b/u', $text, $matches)) {
            $validUfs = [];
            foreach ($matches[1] as $candidate) {
                $uf = strtoupper($candidate);
                if ($this->isValidBrazilianUf($uf)) {
                    $validUfs[] = $uf;
                }
            }

            if ($validUfs !== []) {
                $parsed['state'] = $validUfs[count($validUfs) - 1];
            }
        }

        if (preg_match('/\b(Brasil|Brazil)\b/i', $text, $m)) {
            $parsed['country'] = 'Brasil';
        }

        $parts = preg_split('/\s*[-,|]\s*/', $text) ?: [];
        $parts = array_values(array_filter(array_map('trim', $parts)));

        if (!empty($parts)) {
            $first = array_shift($parts);
            if (preg_match('/^(.*?)[,\s]+(\d+[A-Za-z]?)$/', $first, $m)) {
                $parsed['street'] = trim($m[1]);
                $parsed['street_number'] = trim($m[2]);
            } elseif ($this->looksLikeStreetPrefix($first)) {
                $parsed['street'] = $first;
            } elseif (count($parts) === 0) {
                $parsed['street'] = $first;
            } else {
                $parts = array_merge([$first], $parts);
            }

            foreach ($parts as $part) {
                if (!empty($parsed['state']) && strtoupper($part) === $parsed['state']) {
                    continue;
                }
                if (!empty($parsed['postal_code']) && preg_match('/^\d{5}-?\d{3}$/', $part)) {
                    continue;
                }
                if (empty($parsed['neighborhood']) && strlen($part) > 2 && !preg_match('/^\d+$/', $part)) {
                    if ($this->looksLikeStreetPrefix($part)) {
                        continue;
                    }
                    $parsed['neighborhood'] = $part;
                    continue;
                }
                if (empty($parsed['city']) && strlen($part) > 2 && !preg_match('/^\d+$/', $part)) {
                    if (!empty($parsed['neighborhood']) && $this->valuesMatch($part, $parsed['neighborhood'])) {
                        continue;
                    }
                    $parsed['city'] = $part;
                }
            }
        }

        if (empty($parsed['country'])) {
            $parsed['country'] = 'Brasil';
        }

        return $this->formatAddressNameFields($parsed);
    }

    public function normalizePostalCode(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $digits = preg_replace('/\D/', '', $value);
        return strlen($digits) === 8 ? $digits : null;
    }

    public function formatPostalCode(?string $value): ?string
    {
        $digits = $this->normalizePostalCode($value);
        if (!$digits) {
            return null;
        }

        return substr($digits, 0, 5) . '-' . substr($digits, 5);
    }

    private function formatAddressNameFields(array $data): array
    {
        foreach (['city', 'street', 'neighborhood'] as $field) {
            if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
                continue;
            }

            if ($field === 'city') {
                continue;
            }

            $formatted = $this->formatPlaceName((string) $data[$field]);
            if ($formatted !== null) {
                $data[$field] = $formatted;
            }
        }

        if (array_key_exists('country', $data) && $data['country'] !== null && $data['country'] !== '') {
            $formatted = $this->formatCountry((string) $data['country']);
            if ($formatted !== null) {
                $data['country'] = $formatted;
            }
        }

        if (array_key_exists('state', $data) && $data['state'] !== null && $data['state'] !== '') {
            $normalized = $this->normalizeState((string) $data['state']);
            if ($normalized !== null) {
                $data['state'] = $normalized;
            } else {
                unset($data['state']);
            }
        }

        if (array_key_exists('city', $data) && $data['city'] !== null && $data['city'] !== '') {
            if (!$this->isPlausibleCity((string) $data['city'], $data, $data)) {
                unset($data['city']);
            } else {
                $formatted = $this->formatPlaceName((string) $data['city']);
                if ($formatted !== null) {
                    $data['city'] = $formatted;
                }
            }
        }

        if (array_key_exists('neighborhood', $data) && $data['neighborhood'] !== null && $data['neighborhood'] !== '') {
            if (!$this->isPlausibleNeighborhood(
                (string) $data['neighborhood'],
                [],
                null,
                $data['city'] ?? null,
                $data
            )) {
                unset($data['neighborhood']);
            } else {
                $formatted = $this->formatPlaceName((string) $data['neighborhood']);
                if ($formatted !== null) {
                    $data['neighborhood'] = $formatted;
                }
            }
        }

        return $data;
    }

    private function extractFullAddress(array $record, string $source): ?string
    {
        if (!empty($record['address'])) {
            return $record['address'];
        }

        if ($source === 'onsign' && !empty($record['location'])) {
            return $record['location'];
        }

        return $this->buildFullAddress($record) ?: null;
    }
}
