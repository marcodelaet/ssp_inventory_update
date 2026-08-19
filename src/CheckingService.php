<?php

namespace App;

class CheckingService
{
    private AddressNormalizer $addressNormalizer;
    private GeocodingService $geocoder;
    private ScreenMetricsHelper $metrics;
    private PlanningCodeResolver $codeResolver;
    private float $geoMismatchKm;
    private int $defaultBatchLimit;
    private int $defaultGeocodeLimit;
    private int $singleGeocodeLimit;

    public function __construct()
    {
        $config = require __DIR__ . '/../config/app.php';
        $this->addressNormalizer = new AddressNormalizer();
        $this->geocoder = new GeocodingService();
        $this->metrics = new ScreenMetricsHelper();
        $this->codeResolver = new PlanningCodeResolver();
        $this->geoMismatchKm = (float) ($config['checking_geo_mismatch_km'] ?? 0.5);
        $this->defaultBatchLimit = (int) ($config['checking_batch_limit'] ?? 50);
        $this->defaultGeocodeLimit = (int) ($config['checking_geocode_limit'] ?? 15);
        $this->singleGeocodeLimit = (int) ($config['checking_geocode_limit_single'] ?? 10);
    }

    public function runChecks(array $options = []): array
    {
        $source = $options['source'] ?? 'all';
        $network = $options['network'] ?? null;
        $types = $options['types'] ?? [];
        $limit = max(1, min(500, (int) ($options['limit'] ?? $this->defaultBatchLimit)));
        $offset = max(0, (int) ($options['offset'] ?? 0));
        $geocodeLimit = max(0, min(30, (int) ($options['geocode_limit'] ?? $this->defaultGeocodeLimit)));

        $sources = $source === 'all' ? ['planning', 'onsign', 'invian'] : [$source];
        $perSourceLimit = count($sources) > 1
            ? max(1, (int) floor($limit / count($sources)))
            : $limit;
        $issues = [];
        $summary = [
            'address_components' => 0,
            'address_street' => 0,
            'geo_mismatch' => 0,
            'invalid_resolution' => 0,
            'invalid_dimensions' => 0,
            'dimension_conversion' => 0,
        ];
        $geocodeUsed = 0;
        $inspectOptions = [
            'ignore_suppressions' => !empty($options['force']),
        ];

        foreach ($sources as $currentSource) {
            $records = $this->fetchRecords($currentSource, $network, $perSourceLimit, $offset);
            foreach ($records as $record) {
                $recordIssues = $this->inspectRecord($currentSource, $record, $types, $geocodeLimit, $geocodeUsed, $inspectOptions);
                foreach ($recordIssues as $issue) {
                    $summary[$issue['check_type']]++;
                    $issues[] = $issue;
                }
            }
        }

        return [
            'issues' => $issues,
            'summary' => $summary,
            'total_issues' => count($issues),
            'geocode_requests' => $geocodeUsed,
        ];
    }

    public function runChecksForScreen(string $source, int $screenId, array $options = []): array
    {
        $types = $options['types'] ?? [];
        $geocodeLimit = max(0, min(100, (int) ($options['geocode_limit'] ?? $this->singleGeocodeLimit)));

        $record = $this->fetchRecordById($source, $screenId);
        if (!$record) {
            throw new \RuntimeException('Registro não encontrado.');
        }

        $geocodeUsed = 0;
        $ignoreSuppressions = !empty($options['force']) || !empty($options['ignore_suppressions']);
        $issues = $this->inspectRecord($source, $record, $types, $geocodeLimit, $geocodeUsed, [
            'ignore_suppressions' => $ignoreSuppressions,
        ]);

        return [
            'issues' => $issues,
            'total_issues' => count($issues),
            'geocode_requests' => $geocodeUsed,
            'source' => $source,
            'screen_id' => $screenId,
        ];
    }

    public function applyFix(string $source, int $screenId, string $action, array $payload = []): array
    {
        $record = $this->fetchRecordById($source, $screenId);
        if (!$record) {
            throw new \RuntimeException('Registro não encontrado.');
        }

        $updates = match ($action) {
            'apply_reverse_geocode', 'apply_address_normalization', 'apply_address_components' => $this->buildAddressComponentsUpdate($record, $source, $payload),
            'apply_geo_mismatch' => match ($payload['correction_mode'] ?? 'address') {
                'coordinates' => $this->buildGeoCoordinatesUpdate($record, $payload),
                default => $this->buildGeoMismatchUpdate($record, $source, $payload),
            },
            'apply_dimension_conversion', 'apply_dimension_manual' => $this->buildDimensionUpdate($record, $source, $payload),
            'apply_resolution_parse', 'apply_resolution_manual' => $this->buildResolutionUpdate($record, $source, $payload),
            default => throw new \InvalidArgumentException("Ação inválida: {$action}"),
        };

        if (empty($updates)) {
            throw new \RuntimeException('Nenhuma alteração para aplicar.');
        }

        if ($this->shouldPersistStreetOnApply($action, $payload)) {
            $updates = $this->addressNormalizer->ensureStreetPersisted($record, $source, $updates, $payload);
        }

        if (empty($updates)) {
            throw new \RuntimeException('Nenhuma alteração para aplicar.');
        }

        $isCoordinatesCorrection = ($payload['correction_mode'] ?? 'address') === 'coordinates';
        $skipAddressRebuild = ($action === 'apply_geo_mismatch' || $action === 'apply_address_components')
            && $isCoordinatesCorrection;

        $baseUpdates = $updates;
        $unitKey = null;
        $targetIds = [$screenId];

        if ($this->shouldPropagateAddressToUnit($source, $action, $payload)) {
            $unitKey = $this->codeResolver->extractUnitKey($source, $record);
            if ($unitKey !== null) {
                $targetIds = $this->fetchUnitScreenIds($source, $unitKey);
                if (!in_array($screenId, $targetIds, true)) {
                    $targetIds[] = $screenId;
                }
            }
        }

        $appliedByScreen = [];
        foreach ($targetIds as $targetId) {
            $targetRecord = $targetId === $screenId
                ? $record
                : $this->fetchRecordById($source, $targetId);
            if (!$targetRecord) {
                continue;
            }

            $targetUpdates = $this->prepareRecordAddressUpdates(
                $targetRecord,
                $source,
                $baseUpdates,
                $skipAddressRebuild
            );
            if ($targetUpdates === []) {
                continue;
            }

            $this->executeRecordUpdate($source, $targetId, $targetUpdates);
            Database::log('checking_apply', $source, $targetId, [
                'action' => $action,
                'fields' => array_keys($targetUpdates),
                'unit_key' => $unitKey,
                'propagated' => $targetId !== $screenId,
            ]);
            $appliedByScreen[$targetId] = $targetUpdates;

            if ($action === 'apply_geo_mismatch') {
                $correctionMode = $payload['correction_mode'] ?? 'address';
                if ($correctionMode === 'coordinates') {
                    $this->ignoreCheck(
                        $source,
                        $targetId,
                        'geo_mismatch',
                        'Coordenadas confirmadas pelo usuário'
                    );
                } else {
                    $this->clearSuppression($source, $targetId, 'geo_mismatch');
                }
            } elseif ($action === 'apply_address_components') {
                $correctionMode = $payload['correction_mode'] ?? 'address';
                if ($correctionMode === 'coordinates') {
                    $this->ignoreCheck(
                        $source,
                        $targetId,
                        'address_components',
                        'Coordenadas corrigidas pelo usuário'
                    );
                } else {
                    $this->clearSuppression($source, $targetId, 'address_components');
                }
            } elseif (in_array($action, [
                'apply_reverse_geocode',
                'apply_address_normalization',
            ], true)) {
                $this->clearSuppression($source, $targetId, 'address_components');
            }
        }

        if ($appliedByScreen === []) {
            throw new \RuntimeException('Nenhuma alteração para aplicar.');
        }

        return [
            'success' => true,
            'source' => $source,
            'screen_id' => $screenId,
            'updated_fields' => $appliedByScreen[$screenId] ?? $baseUpdates,
            'updated_screen_ids' => array_map('intval', array_keys($appliedByScreen)),
            'unit_key' => $unitKey,
        ];
    }

    public function getNetworks(?string $source = null): array
    {
        $service = new SearchService();
        return $service->getNetworks($source ?: null);
    }

    public function ignoreCheck(string $source, int $screenId, string $checkType, ?string $reason = null): array
    {
        $record = $this->fetchRecordById($source, $screenId);
        if (!$record) {
            throw new \RuntimeException('Registro não encontrado.');
        }

        $contextHash = null;
        if ($checkType === 'geo_mismatch') {
            $contextHash = $this->buildGeoMismatchContextHash($record, $source);
        } elseif ($checkType === 'address_components') {
            $geocodeUsed = 0;
            $suggestion = $this->addressNormalizer->suggestComponents(
                $record,
                $source,
                $this->geocoder,
                $geocodeUsed,
                $this->singleGeocodeLimit
            );
            $reference = $suggestion['reference'] ?? $suggestion['suggested'];
            $missing = $this->addressNormalizer->missingComponentFields($record);
            $mismatched = $this->addressNormalizer->mismatchComponentFields($record, $reference);
            $fields = array_values(array_unique(array_merge($missing, $mismatched)));
            $contextHash = $this->buildAddressComponentsSuppressionHash($record, $source, $reference, $fields);
        }

        $targetIds = [$screenId];
        if ($checkType === 'address_components' && in_array($source, ['onsign', 'invian'], true)) {
            $unitKey = $this->codeResolver->extractUnitKey($source, $record);
            if ($unitKey !== null) {
                $targetIds = $this->fetchUnitScreenIds($source, $unitKey);
                if (!in_array($screenId, $targetIds, true)) {
                    $targetIds[] = $screenId;
                }
            }
        }

        $db = Database::getConnection();
        $stmt = $db->prepare(
            'INSERT INTO checking_suppressions (source_system, screen_id, check_type, context_hash, reason)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                context_hash = VALUES(context_hash),
                reason = VALUES(reason),
                ignored_by = \'user\',
                ignored_at = CURRENT_TIMESTAMP'
        );

        foreach ($targetIds as $targetId) {
            $stmt->execute([$source, $targetId, $checkType, $contextHash, $reason]);
            Database::log('checking_ignore', $source, $targetId, [
                'check_type' => $checkType,
                'context_hash' => $contextHash,
                'reason' => $reason,
                'propagated' => $targetId !== $screenId,
            ]);
        }

        return [
            'success' => true,
            'source' => $source,
            'screen_id' => $screenId,
            'check_type' => $checkType,
            'suppressed_screen_ids' => array_map('intval', $targetIds),
        ];
    }

    public function clearSuppression(string $source, int $screenId, string $checkType): array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'DELETE FROM checking_suppressions WHERE source_system = ? AND screen_id = ? AND check_type = ?'
        );
        $stmt->execute([$source, $screenId, $checkType]);
        $removed = $stmt->rowCount() > 0;

        if ($removed) {
            Database::log('checking_unignore', $source, $screenId, ['check_type' => $checkType]);
        }

        return [
            'success' => true,
            'source' => $source,
            'screen_id' => $screenId,
            'check_type' => $checkType,
            'removed' => $removed,
        ];
    }

    public function getSuppressionsForScreen(string $source, int $screenId): array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'SELECT check_type, context_hash, reason, ignored_at
             FROM checking_suppressions
             WHERE source_system = ? AND screen_id = ?
             ORDER BY ignored_at DESC'
        );
        $stmt->execute([$source, $screenId]);

        return $stmt->fetchAll();
    }

    private function findSuppression(string $source, int $screenId, string $checkType): ?array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'SELECT check_type, context_hash, reason, ignored_at
             FROM checking_suppressions
             WHERE source_system = ? AND screen_id = ? AND check_type = ?
             LIMIT 1'
        );
        $stmt->execute([$source, $screenId, $checkType]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    /**
     * Hash do endereço usado para invalidar supressões de geo_mismatch.
     * Coordenadas não entram no hash: após confirmar lat/lng, só revalida se o endereço mudar.
     */
    private function buildGeoMismatchContextHash(array $record, string $source): string
    {
        $record = $this->addressNormalizer->hydrateLegacyLocationFields($record, $source);
        $parts = [mb_strtolower(trim($this->resolveAddressQuery($record, $source)))];

        foreach (['street', 'street_number', 'complement', 'postal_code', 'neighborhood', 'city', 'state', 'country'] as $field) {
            $value = trim((string) ($record[$field] ?? ''));
            if ($value !== '') {
                $parts[] = $field . ':' . mb_strtolower($value);
            }
        }

        return hash('sha256', implode('|', array_filter($parts, static fn (string $part): bool => $part !== '')));
    }

    private function buildAddressComponentsSuppressionHash(
        array $record,
        string $source,
        array $reference,
        array $componentFields
    ): string {
        $record = $this->addressNormalizer->hydrateLegacyLocationFields($record, $source);

        $parts = [$this->buildGeoMismatchContextHash($record, $source)];
        foreach ($componentFields as $field) {
            $value = trim((string) ($reference[$field] ?? ''));
            if ($value !== '') {
                $parts[] = 'suggest:' . $field . ':' . mb_strtolower($value);
            }
        }

        $lat = isset($record['latitude']) ? round((float) $record['latitude'], 5) : null;
        $lng = isset($record['longitude']) ? round((float) $record['longitude'], 5) : null;
        if ($lat !== null && $lng !== null) {
            $parts[] = 'coords:' . $lat . ',' . $lng;
        }

        return hash('sha256', implode('|', $parts));
    }

    /**
     * @param string[] $missingComponents
     * @param string[] $mismatchedComponents
     * @return array{0: string[], 1: string[]}
     */
    private function filterSuppressedAddressComponents(
        string $source,
        array $record,
        array $reference,
        array $missingComponents,
        array $mismatchedComponents
    ): array {
        $candidateFields = array_values(array_unique(array_merge($missingComponents, $mismatchedComponents)));
        if ($candidateFields === []) {
            return [$missingComponents, $mismatchedComponents];
        }

        $screenId = (int) $record['id'];
        $suppression = $this->findSuppression($source, $screenId, 'address_components');
        if ($suppression === null) {
            return [$missingComponents, $mismatchedComponents];
        }

        $contextHash = $this->buildAddressComponentsSuppressionHash($record, $source, $reference, $candidateFields);
        $storedHash = $suppression['context_hash'] ?? null;
        if ($storedHash !== null && hash_equals((string) $storedHash, $contextHash)) {
            return [[], []];
        }

        $this->clearSuppression($source, $screenId, 'address_components');

        return [$missingComponents, $mismatchedComponents];
    }

    private function resolveAddressQuery(array $record, string $source = ''): string
    {
        if ($source !== '') {
            $record = $this->addressNormalizer->hydrateLegacyLocationFields($record, $source);
        }

        $query = $this->addressNormalizer->buildFullAddress($record);
        if ($query === '' && !empty($record['address'])) {
            $query = (string) $record['address'];
        }
        if ($query === '' && !empty($record['location'])) {
            $query = (string) $record['location'];
        }

        return trim($query);
    }

    private function inspectRecord(string $source, array $record, array $types, int $geocodeLimit, int &$geocodeUsed, array $options = []): array
    {
        $issues = [];
        $typeFilter = $types ? array_flip($types) : null;

        $addressIssues = $this->checkAddressComponents($source, $record, $typeFilter, $geocodeLimit, $geocodeUsed, $options);
        $issues = array_merge($issues, $addressIssues);

        $record = $this->addressNormalizer->hydrateLegacyLocationFields($record, $source);

        $lat = isset($record['latitude']) ? (float) $record['latitude'] : null;
        $lng = isset($record['longitude']) ? (float) $record['longitude'] : null;
        $hasCoords = $lat !== null && $lng !== null && (abs($lat) > 0.000001 || abs($lng) > 0.000001);
        $hasAddress = $this->addressNormalizer->hasStructuredAddress($record)
            || !empty($record['address'])
            || !empty($record['location']);

        if ($hasCoords && $hasAddress && (!$typeFilter || isset($typeFilter['geo_mismatch']))) {
            $query = $this->resolveAddressQuery($record, $source);

            if ($query !== '') {
                $screenId = (int) $record['id'];
                $contextHash = $this->buildGeoMismatchContextHash($record, $source);
                $shouldCheckGeoMismatch = true;

                if (empty($options['ignore_suppressions'])) {
                    $suppression = $this->findSuppression($source, $screenId, 'geo_mismatch');
                    if ($suppression !== null) {
                        $storedHash = $suppression['context_hash'] ?? null;
                        if ($storedHash === null || hash_equals((string) $storedHash, $contextHash)) {
                            $shouldCheckGeoMismatch = false;
                        } else {
                            $this->clearSuppression($source, $screenId, 'geo_mismatch');
                        }
                    }
                }

                if ($shouldCheckGeoMismatch) {
                    $allowRemote = $geocodeUsed < $geocodeLimit;
                    $forwardMeta = $this->geocoder->forwardWithMeta($query, $allowRemote);
                    if ($forwardMeta['source'] === 'remote') {
                        $geocodeUsed++;
                    }

                    $geo = $forwardMeta['data'];
                    if ($geo) {
                        $distance = $this->metrics->haversineKm($lat, $lng, $geo['latitude'], $geo['longitude']);
                        if ($distance > $this->geoMismatchKm) {
                            $allowRemote = $geocodeUsed < $geocodeLimit;
                            $reverseMeta = $this->geocoder->reverseWithMeta($lat, $lng, $allowRemote);
                            if ($reverseMeta['source'] === 'remote') {
                                $geocodeUsed++;
                            }

                            $reverse = $reverseMeta['data'];
                        $fromGeo = $reverse
                            ? $this->addressNormalizer->fromGeocode(
                                $reverse['address'] ?? [],
                                is_array($reverse) ? ($reverse['display_name'] ?? null) : null
                            )
                            : [];
                            $cadastro = $this->pickAddressFields($record, $source);
                            $cadastro['latitude'] = $lat;
                            $cadastro['longitude'] = $lng;
                            $cadastro['_full_address'] = $query;
                            $cadastro['_labels']['latitude'] = 'Latitude';
                            $cadastro['_labels']['longitude'] = 'Longitude';
                            $cadastro['_labels']['_full_address'] = 'Endereço completo';

                            $geolocalizacao = $this->formatSuggestedAddress($fromGeo);
                            $geolocalizacao['_full_address'] = is_array($reverse)
                                ? ($reverse['display_name'] ?? $geo['display_name'] ?? '')
                                : ($geo['display_name'] ?? '');
                            $geolocalizacao['_labels']['_full_address'] = 'Endereço completo';

                            $selectableFields = $this->geoMismatchSelectableFields($cadastro, $geolocalizacao);
                            $forwardCoordinates = [
                                'latitude' => (float) $geo['latitude'],
                                'longitude' => (float) $geo['longitude'],
                                'display_name' => $geo['display_name'] ?? null,
                            ];
                            $streetMeta = $this->buildStreetApplyMeta($source, $record, $fromGeo);

                            $issues[] = $this->makeIssue($source, $record, 'geo_mismatch', 'error',
                                'Coordenadas divergentes do endereço',
                                sprintf(
                                    'Distância estimada de %.2f km entre o endereço cadastrado e o ponto indicado pelas coordenadas. Se o cadastro estiver correto, use "Ignorar" para manter os dados atuais.',
                                    $distance
                                ),
                                $cadastro,
                                $geolocalizacao,
                                !empty($selectableFields) || !empty($forwardCoordinates),
                                'apply_geo_mismatch',
                                $this->addressIssueExtra($source, $record, array_merge([
                                    'selectable_fields' => $selectableFields,
                                    'forward_coordinates' => $forwardCoordinates,
                                    'distance_km' => round($distance, 2),
                                ], $streetMeta))
                            );
                        }
                    }
                }
            }
        }

        if (!$typeFilter || isset($typeFilter['invalid_resolution']) || isset($typeFilter['resolution_parse'])) {
            $issues = array_merge($issues, $this->checkResolution($source, $record, $typeFilter));
        }

        if (!$typeFilter || isset($typeFilter['invalid_dimensions']) || isset($typeFilter['dimension_conversion'])) {
            $issues = array_merge($issues, $this->checkDimensions($source, $record, $typeFilter));
        }

        return $issues;
    }

    private function checkAddressComponents(string $source, array $record, ?array $typeFilter, int $geocodeLimit, int &$geocodeUsed, array $options = []): array
    {
        $legacyTypes = ['address_incomplete', 'missing_address', 'address_components'];
        if ($typeFilter && !array_intersect_key($typeFilter, array_flip($legacyTypes)) && !isset($typeFilter['address_street'])) {
            return [];
        }

        $record = $this->addressNormalizer->hydrateLegacyLocationFields($record, $source);
        $missingComponents = $this->addressNormalizer->missingComponentFields($record);
        $missingStreet = $this->addressNormalizer->missingStreetFields($record);
        $issues = [];

        $addressSuggestion = $this->buildAddressSuggestions($source, $record, $geocodeLimit, $geocodeUsed);
        $suggested = $addressSuggestion['suggested'];
        $reference = $addressSuggestion['reference'] ?? $suggested;
        $meta = $addressSuggestion['meta'];
        $planningSource = $addressSuggestion['planning_source'];
        $mismatchedComponents = $this->addressNormalizer->mismatchComponentFields($record, $reference);
        if (empty($options['ignore_suppressions'])) {
            [$missingComponents, $mismatchedComponents] = $this->filterSuppressedAddressComponents(
                $source,
                $record,
                $reference,
                $missingComponents,
                $mismatchedComponents
            );
        }

        $needsComponentIssue = (!empty($missingComponents) || !empty($mismatchedComponents))
            && (!$typeFilter || isset($typeFilter['address_components']) || isset($typeFilter['address_incomplete']) || isset($typeFilter['missing_address']));
        $needsStreetIssue = !empty($missingStreet)
            && (!$typeFilter || isset($typeFilter['address_street']) || isset($typeFilter['address_incomplete']));

        if (!$needsComponentIssue && !$needsStreetIssue) {
            return [];
        }

        if ($needsComponentIssue) {
            $componentFields = array_values(array_unique(array_merge($missingComponents, $mismatchedComponents)));
            $suggestedComponents = $this->addressNormalizer->pickSuggestedCorrections($record, $reference, $componentFields);
            $suggestedComponents = $this->appendSuggestedStreetExtras($record, $suggestedComponents, $reference);

            $messageParts = [];
            if (!empty($missingComponents)) {
                $messageParts[] = 'Campos ausentes: ' . $this->addressNormalizer->formatFieldLabels($missingComponents) . '.';
            }
            if (!empty($mismatchedComponents)) {
                $messageParts[] = 'Campos incorretos: ' . $this->addressNormalizer->formatFieldLabels($mismatchedComponents) . '.';
            }
            $message = implode(' ', $messageParts);
            $message .= $this->formatAddressSuggestionHints($record, $meta, $planningSource);

            $streetMeta = $this->buildStreetApplyMeta($source, $record, $suggested);
            $extra = $this->addressIssueExtra($source, $record, $streetMeta);
            if ($planningSource) {
                $extra['planning_source'] = $planningSource;
            }

            $currentFields = $this->pickAddressFields($record, $source);
            $lat = isset($record['latitude']) ? (float) $record['latitude'] : null;
            $lng = isset($record['longitude']) ? (float) $record['longitude'] : null;
            $hasCoords = $lat !== null && $lng !== null && (abs($lat) > 0.000001 || abs($lng) > 0.000001);
            $canCorrectCoordinates = !empty($mismatchedComponents) && $hasCoords;
            $forwardCoordinates = null;

            if ($canCorrectCoordinates) {
                $currentFields['latitude'] = $lat;
                $currentFields['longitude'] = $lng;
                $currentFields['_labels']['latitude'] = 'Latitude';
                $currentFields['_labels']['longitude'] = 'Longitude';

                $query = $this->resolveAddressQuery($record, $source);
                if ($query !== '') {
                    $allowRemote = $geocodeUsed < $geocodeLimit;
                    $forwardMeta = $this->geocoder->forwardWithMeta($query, $allowRemote);
                    if ($forwardMeta['source'] === 'remote') {
                        $geocodeUsed++;
                    }

                    $forward = $forwardMeta['data'];
                    if ($forward) {
                        $forwardCoordinates = [
                            'latitude' => (float) $forward['latitude'],
                            'longitude' => (float) $forward['longitude'],
                            'display_name' => $forward['display_name'] ?? null,
                        ];
                    }
                }
            }

            $canApply = !empty($suggestedComponents) || $canCorrectCoordinates;

            $issues[] = $this->makeIssue(
                $source,
                $record,
                'address_components',
                'warning',
                !empty($mismatchedComponents) && empty($missingComponents)
                    ? 'Endereço divergente da geolocalização'
                    : 'CEP, bairro, cidade, estado ou país incompletos',
                $message,
                $currentFields,
                $this->formatSuggestedAddress($suggestedComponents),
                $canApply,
                'apply_address_components',
                array_merge($extra, [
                    'ignorable' => !empty($suggestedComponents),
                    'can_correct_coordinates' => $canCorrectCoordinates,
                    'forward_coordinates' => $forwardCoordinates,
                ])
            );
        }

        if ($needsStreetIssue) {
            $suggestedStreet = array_intersect_key($suggested, array_flip($missingStreet));
            $suggestedStreet = $this->appendSuggestedStreetExtras($record, $suggestedStreet, $suggested);
            $suggestedStreet = $this->addressNormalizer->filterSuggestedForRecord($record, $suggestedStreet);

            $streetMeta = $this->buildStreetApplyMeta($source, $record, $suggested);
            $extra = $this->addressIssueExtra($source, $record, $streetMeta);
            if ($planningSource) {
                $extra['planning_source'] = $planningSource;
            }

            if (!empty($suggestedStreet)) {
                $message = 'Campos ausentes: ' . $this->addressNormalizer->formatFieldLabels(array_keys($suggestedStreet)) . '.';
                if ($planningSource) {
                    $message .= $this->formatPlanningHint($planningSource);
                }

                $issues[] = $this->makeIssue(
                    $source,
                    $record,
                    'address_street',
                    'info',
                    'Logradouro ou número ausente',
                    $message,
                    $this->pickAddressFields($record, $source),
                    $this->formatSuggestedAddress($suggestedStreet),
                    true,
                    'apply_address_components',
                    $extra
                );
            } elseif (in_array('street_number', $missingStreet, true) && !in_array('street', $missingStreet, true)) {
                $suggestedForManual = $this->appendSuggestedStreetExtras($record, [], $suggested);

                $issues[] = $this->makeIssue(
                    $source,
                    $record,
                    'address_street',
                    'info',
                    'Número da localidade ausente',
                    !empty($suggestedForManual['street_number'])
                        ? 'Número sugerido disponível. Revise e aplique a correção.'
                        : 'Informe o número manualmente para completar o endereço.',
                    $this->pickAddressFields($record, $source),
                    $this->formatSuggestedAddress($suggestedForManual),
                    !empty($suggestedForManual['street_number']),
                    'apply_address_components',
                    $extra
                );
            }
        }

        return $issues;
    }

    /**
     * @return array{
     *     suggested: array<string, mixed>,
     *     meta: array<string, mixed>,
     *     planning_source: ?array
     * }
     */
    private function buildAddressSuggestions(string $source, array $record, int $geocodeLimit, int &$geocodeUsed): array
    {
        $result = $this->addressNormalizer->suggestComponents($record, $source, $this->geocoder, $geocodeUsed, $geocodeLimit);
        $planningSource = $this->fetchLinkedPlanningAddress($source, (int) $record['id']);

        if ($planningSource !== null) {
            $result['suggested'] = $this->addressNormalizer->mergeExternalSuggestions(
                $record,
                $result['suggested'],
                $planningSource['fields']
            );
            $result['reference'] = $this->addressNormalizer->mergeExternalSuggestions(
                $record,
                $result['reference'] ?? $result['suggested'],
                $planningSource['fields']
            );
            $result['meta']['planning_source'] = $planningSource;
        }

        return [
            'suggested' => $result['suggested'],
            'reference' => $result['reference'] ?? $result['suggested'],
            'meta' => $result['meta'],
            'planning_source' => $planningSource,
        ];
    }

    /**
     * @return ?array{
     *     planning_id: int,
     *     planning_code: ?string,
     *     link_type: ?string,
     *     confidence: ?float,
     *     fields: array<string, mixed>
     * }
     */
    private function fetchLinkedPlanningAddress(string $source, int $screenId): ?array
    {
        if (!in_array($source, ['onsign', 'invian'], true)) {
            return null;
        }

        $db = Database::getConnection();
        $linkField = $source === 'onsign' ? 'onsign_id' : 'invian_id';
        $stmt = $db->prepare(
            "SELECT l.link_type, l.confidence, p.*
             FROM screen_links l
             JOIN planning_screens p ON l.planning_id = p.id
             WHERE l.{$linkField} = ?
             ORDER BY l.confidence DESC, l.id ASC
             LIMIT 1"
        );
        $stmt->execute([$screenId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        $fields = $this->extractPlanningAddressFields($row);
        if (empty($fields)) {
            return null;
        }

        return [
            'planning_id' => (int) $row['id'],
            'planning_code' => $row['planning_code'] ?? null,
            'link_type' => $row['link_type'] ?? null,
            'confidence' => isset($row['confidence']) ? (float) $row['confidence'] : null,
            'fields' => $fields,
        ];
    }

    private function extractPlanningAddressFields(array $planning): array
    {
        $fields = array_merge(
            AddressNormalizer::COMPONENT_FIELDS,
            AddressNormalizer::STREET_FIELDS,
            AddressNormalizer::OPTIONAL_FIELDS
        );

        $extracted = [];
        foreach ($fields as $field) {
            $value = $planning[$field] ?? null;
            if ($value === null || trim((string) $value) === '') {
                continue;
            }

            if ($field === 'postal_code') {
                $value = $this->addressNormalizer->normalizePostalCode((string) $value);
            } elseif ($field === 'state') {
                $value = $this->addressNormalizer->normalizeState((string) $value);
            } elseif ($field === 'city') {
                $value = trim((string) $value);
                if ($value === '' || !$this->addressNormalizer->isPlausibleCity($value, $planning)) {
                    continue;
                }
            } elseif ($field === 'neighborhood') {
                $value = trim((string) $value);
                if ($value === ''
                    || !$this->addressNormalizer->isPlausibleNeighborhood(
                        $value,
                        [],
                        null,
                        $planning['city'] ?? null,
                        $planning
                    )) {
                    continue;
                }
            } else {
                $value = trim((string) $value);
            }

            if ($value !== null && $value !== '') {
                $extracted[$field] = $value;
            }
        }

        return $extracted;
    }

    private function formatPlanningHint(?array $planningSource): string
    {
        if ($planningSource === null) {
            return '';
        }

        $code = $planningSource['planning_code'] ?? ('#' . ($planningSource['planning_id'] ?? ''));

        return ' Sugestão via Planning vinculado (' . $code . ').';
    }

    private function formatAddressSuggestionHints(array $record, array $meta, ?array $planningSource): string
    {
        $hint = $this->formatPlanningHint($planningSource);
        $hint .= $this->formatGeocodeHint($record, $meta);

        return $hint;
    }

    private function appendSuggestedStreetExtras(array $record, array $target, array $fullSuggested): array
    {
        foreach (['street_number', 'complement'] as $field) {
            if (!$this->addressNormalizer->isEmptyField($record, $field)) {
                continue;
            }
            if (!empty($target[$field])) {
                continue;
            }
            $value = $fullSuggested[$field] ?? null;
            if ($value === null || trim((string) $value) === '') {
                continue;
            }
            $target[$field] = trim((string) $value);
        }

        return $target;
    }

    private function enrichAddressApplyPayload(string $source, array $record, array $payload): array
    {
        $suggested = $payload['suggested'] ?? [];
        unset($suggested['_labels']);
        $manual = $payload['manual'] ?? [];

        $needsExtras = false;
        foreach (['street_number', 'complement'] as $field) {
            if ($this->addressNormalizer->isEmptyField($record, $field)
                && empty($suggested[$field])
                && empty($manual[$field])) {
                $needsExtras = true;
                break;
            }
        }

        if (!$needsExtras) {
            return $payload;
        }

        $geocodeUsed = 0;
        $addressSuggestion = $this->buildAddressSuggestions($source, $record, $this->singleGeocodeLimit, $geocodeUsed);
        $extras = $this->appendSuggestedStreetExtras($record, [], $addressSuggestion['suggested']);

        foreach ($extras as $field => $value) {
            $suggested[$field] = $value;
        }

        $payload['suggested'] = $suggested;
        $payload['manual'] = $manual;

        return $payload;
    }

    private function formatSuggestedAddress(array $fields): array
    {
        $formatted = [];
        foreach ($fields as $key => $value) {
            if ($key === '_labels') {
                continue;
            }
            $formatted[$key] = $value;
        }

        foreach ($formatted as $key => $value) {
            $formatted['_labels'][$key] = AddressNormalizer::FIELD_LABELS[$key] ?? $key;
        }

        return $formatted;
    }

    private function checkResolution(string $source, array $record, ?array $typeFilter): array
    {
        if ($source !== 'onsign') {
            return [];
        }

        $issues = [];
        $width = $record['resolution_width'] ?? null;
        $height = $record['resolution_height'] ?? null;

        if ($source === 'onsign' && (empty($width) || empty($height)) && !empty($record['resolution'])) {
            $parsed = $this->metrics->parseResolution($record['resolution']);
            if ($parsed && (!$typeFilter || isset($typeFilter['resolution_parse']))) {
                $issues[] = $this->makeIssue($source, $record, 'resolution_parse', 'info',
                    'Resolução em formato textual',
                    'A resolução pode ser normalizada para largura e altura em pixels.',
                    ['resolution' => $record['resolution']],
                    $parsed,
                    true,
                    'apply_resolution_parse'
                );
                $width = $parsed['width'];
                $height = $parsed['height'];
            }
        }

        if (!$typeFilter || isset($typeFilter['invalid_resolution'])) {
            $validation = $this->metrics->validateResolution(
                $width !== null ? (int) $width : null,
                $height !== null ? (int) $height : null
            );
            if (!empty($validation)) {
                $issues[] = $this->makeIssue($source, $record, 'invalid_resolution', 'warning',
                    'Resolução inválida ou ausente',
                    implode('; ', $validation),
                    ['resolution_width' => $width, 'resolution_height' => $height, 'resolution' => $record['resolution'] ?? null],
                    [],
                    false,
                    'apply_resolution_manual'
                );
            }
        }

        return $issues;
    }

    private function checkDimensions(string $source, array $record, ?array $typeFilter): array
    {
        if ($source === 'planning') {
            return [];
        }

        $issues = [];
        $widthCm = isset($record['width_cm']) ? (float) $record['width_cm'] : null;
        $heightCm = isset($record['height_cm']) ? (float) $record['height_cm'] : null;
        $suggested = $this->metrics->suggestDimensionsCm($record, $source);

        if (!empty($suggested) && (!$typeFilter || isset($typeFilter['dimension_conversion']))) {
            $issues[] = $this->makeIssue($source, $record, 'dimension_conversion', 'info',
                'Dimensão disponível em outra unidade',
                'Converter e gravar dimensões em centímetros.',
                ['width_cm' => $widthCm, 'height_cm' => $heightCm, 'panel_width_ft' => $record['panel_width_ft'] ?? null, 'panel_height_ft' => $record['panel_height_ft'] ?? null],
                $suggested,
                true,
                'apply_dimension_conversion'
            );
            $widthCm = $widthCm ?? ($suggested['width_cm'] ?? null);
            $heightCm = $heightCm ?? ($suggested['height_cm'] ?? null);
        }

        if (!$typeFilter || isset($typeFilter['invalid_dimensions'])) {
            $validation = $this->metrics->validateDimensions($widthCm, $heightCm);
            if (!empty($validation)) {
                $issues[] = $this->makeIssue($source, $record, 'invalid_dimensions', 'warning',
                    'Dimensões inválidas ou ausentes',
                    implode('; ', $validation),
                    ['width_cm' => $widthCm, 'height_cm' => $heightCm],
                    $suggested,
                    !empty($suggested),
                    !empty($suggested) ? 'apply_dimension_conversion' : 'apply_dimension_manual'
                );
            }
        }

        return $issues;
    }

    private function addressIssueExtra(string $source, array $record, array $extra = []): array
    {
        $legacy = $this->addressNormalizer->getLegacyAddressText($record, $source);
        if ($legacy === null || $legacy === '') {
            return $extra;
        }

        return array_merge($extra, [
            'legacy_address' => $legacy,
            'legacy_address_label' => $source === 'onsign'
                ? 'Localização cadastrada (location)'
                : 'Endereço cadastrado (address)',
        ]);
    }

    private function makeIssue(
        string $source,
        array $record,
        string $checkType,
        string $severity,
        string $title,
        string $message,
        array $current,
        array $suggested,
        bool $canApply,
        ?string $applyAction,
        array $extra = []
    ): array {
        return array_merge([
            'id' => $source . ':' . $record['id'] . ':' . $checkType,
            'source' => $source,
            'screen_id' => (int) $record['id'],
            'screen_label' => $this->recordLabel($source, $record),
            'network' => $record['network'] ?? null,
            'check_type' => $checkType,
            'severity' => $severity,
            'title' => $title,
            'message' => $message,
            'current' => $current,
            'suggested' => $suggested,
            'can_apply' => $canApply && $applyAction !== null,
            'apply_action' => $applyAction,
        ], $extra);
    }

    private function recordLabel(string $source, array $record): string
    {
        return match ($source) {
            'planning' => $record['planning_code'] ?? ('#' . $record['id']),
            'onsign' => $record['player_name'] ?? $record['player_id'] ?? ('#' . $record['id']),
            'invian' => $record['unit_code'] ?? $record['player_id'] ?? ('#' . $record['id']),
            default => '#' . $record['id'],
        };
    }

    private function pickAddressFields(array $record, string $source): array
    {
        $record = $this->addressNormalizer->hydrateLegacyLocationFields($record, $source);

        $fields = array_merge(
            AddressNormalizer::COMPONENT_FIELDS,
            AddressNormalizer::STREET_FIELDS,
            AddressNormalizer::OPTIONAL_FIELDS
        );
        $picked = [];
        foreach ($fields as $field) {
            $picked[$field] = $record[$field] ?? null;
        }

        return $this->formatSuggestedAddress($picked);
    }

    private function buildStreetApplyMeta(string $source, array $record, array $geocodeSuggested = []): array
    {
        $dbStreetEmpty = $this->addressNormalizer->isEmptyField($record, 'street');
        if (!$dbStreetEmpty) {
            return [
                'street_db_empty' => false,
                'street_needs_choice' => false,
                'street_options' => [],
                'street_similar' => false,
                'street_default_source' => null,
            ];
        }

        $choice = $this->addressNormalizer->resolveStreetChoice(
            $record,
            $source,
            $geocodeSuggested['street'] ?? null
        );

        return [
            'street_db_empty' => true,
            'street_needs_choice' => $choice['needs_choice'],
            'street_options' => $choice['options'],
            'street_similar' => $choice['similar'],
            'street_default_source' => $choice['default_source'],
        ];
    }

    private function shouldPersistStreetOnApply(string $action, array $payload = []): bool
    {
        if (($payload['correction_mode'] ?? 'address') === 'coordinates') {
            return false;
        }

        return in_array($action, [
            'apply_reverse_geocode',
            'apply_address_normalization',
            'apply_address_components',
            'apply_geo_mismatch',
        ], true);
    }

    private function shouldPropagateAddressToUnit(string $source, string $action, array $payload = []): bool
    {
        if (($payload['correction_mode'] ?? 'address') === 'coordinates') {
            return in_array($source, ['onsign', 'invian'], true);
        }

        if (!in_array($source, ['onsign', 'invian'], true)) {
            return false;
        }

        return in_array($action, [
            'apply_reverse_geocode',
            'apply_address_normalization',
            'apply_address_components',
            'apply_geo_mismatch',
        ], true);
    }

    /**
     * @return int[]
     */
    private function fetchUnitScreenIds(string $source, string $unitKey): array
    {
        $db = Database::getConnection();
        $table = $this->tableForSource($source);
        $unitKey = strtoupper($unitKey);
        $likePrefix = $unitKey . '-%';

        if ($source === 'onsign') {
            $sql = "SELECT id FROM {$table}
                    WHERE is_active = 1
                      AND (UPPER(player_name) = ? OR UPPER(player_name) LIKE ?)
                    ORDER BY id";
            $stmt = $db->prepare($sql);
            $stmt->execute([$unitKey, $likePrefix]);
        } elseif ($source === 'invian') {
            if (preg_match('/^\d+$/', $unitKey)) {
                $regexp = '^' . preg_quote($unitKey, '/') . '([[:space:]]|-|$)';
                $sql = "SELECT id FROM {$table}
                        WHERE is_active = 1
                          AND (
                            UPPER(unit_code) REGEXP ?
                            OR UPPER(player_id) REGEXP ?
                          )
                        ORDER BY id";
                $stmt = $db->prepare($sql);
                $stmt->execute([$regexp, $regexp]);
            } else {
                $sql = "SELECT id FROM {$table}
                        WHERE is_active = 1
                          AND (
                            UPPER(unit_code) = ?
                            OR UPPER(unit_code) LIKE ?
                            OR UPPER(player_id) = ?
                            OR UPPER(player_id) LIKE ?
                          )
                        ORDER BY id";
                $stmt = $db->prepare($sql);
                $stmt->execute([$unitKey, $likePrefix, $unitKey, $likePrefix]);
            }
        } else {
            return [];
        }

        return array_map('intval', array_column($stmt->fetchAll(), 'id'));
    }

    private function prepareRecordAddressUpdates(
        array $record,
        string $source,
        array $baseUpdates,
        bool $skipAddressRebuild
    ): array {
        $updates = $baseUpdates;
        $legacyAddress = $this->addressNormalizer->getLegacyAddressText($record, $source);
        $legacyField = $source === 'onsign' ? 'location' : 'address';

        if ($legacyAddress !== null && $legacyAddress !== '') {
            unset($updates[$legacyField]);
        } elseif (!$skipAddressRebuild) {
            $fullAddress = $this->addressNormalizer->buildFullAddress(array_merge($record, $updates));
            if ($fullAddress !== '') {
                $updates[$legacyField] = $fullAddress;
            }
        }

        return $updates;
    }

    private function executeRecordUpdate(string $source, int $screenId, array $updates): void
    {
        $table = $this->tableForSource($source);
        $setParts = [];
        $values = [];
        foreach ($updates as $column => $value) {
            $setParts[] = "{$column} = ?";
            $values[] = $value;
        }
        $values[] = $screenId;

        $db = Database::getConnection();
        $sql = 'UPDATE ' . $table . ' SET ' . implode(', ', $setParts) . ', updated_at = NOW() WHERE id = ?';
        $stmt = $db->prepare($sql);
        $stmt->execute($values);
    }

    public function backfillEmptyStreets(?string $source = null, int $limit = 5000): array
    {
        $sources = $source ? [$source] : ['planning', 'onsign', 'invian'];
        $updated = 0;
        $skipped = 0;

        foreach ($sources as $currentSource) {
            $records = $this->fetchRecordsWithEmptyStreet($currentSource, $limit);
            foreach ($records as $record) {
                $updates = $this->addressNormalizer->ensureStreetPersisted($record, $currentSource, [], []);
                $street = trim((string) ($updates['street'] ?? ''));
                if ($street === '') {
                    $skipped++;
                    continue;
                }

                $table = $this->tableForSource($currentSource);
                $db = Database::getConnection();
                $stmt = $db->prepare("UPDATE {$table} SET street = ?, updated_at = NOW() WHERE id = ?");
                $stmt->execute([$street, (int) $record['id']]);
                $updated++;
            }
        }

        return [
            'success' => true,
            'updated' => $updated,
            'skipped' => $skipped,
        ];
    }

    private function fetchRecordsWithEmptyStreet(string $source, int $limit): array
    {
        $db = Database::getConnection();
        $table = $this->tableForSource($source);
        $legacyColumn = $source === 'onsign' ? 'location' : 'address';
        $sql = "SELECT * FROM {$table}
                WHERE is_active = 1
                  AND (street IS NULL OR TRIM(street) = '')
                  AND {$legacyColumn} IS NOT NULL
                  AND TRIM({$legacyColumn}) <> ''
                ORDER BY id
                LIMIT ?";
        $stmt = $db->prepare($sql);
        $stmt->bindValue(1, $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    private function buildAddressComponentsUpdate(array $record, string $source, array $payload): array
    {
        if (($payload['correction_mode'] ?? 'address') === 'coordinates') {
            return $this->buildGeoCoordinatesUpdate($record, $payload);
        }

        $payload = $this->enrichAddressApplyPayload($source, $record, $payload);
        $suggested = $payload['suggested'] ?? [];
        unset($suggested['_labels']);

        if (empty($suggested)) {
            $result = $this->addressNormalizer->suggestComponents($record, $source, $this->geocoder);
            $suggested = $result['suggested'];
        }

        $updates = $this->addressNormalizer->mergeMissingOnly($record, $suggested);
        $updates = $this->addressNormalizer->filterSuggestedForRecord($record, $updates);

        $explicitFields = array_keys(array_merge(
            array_filter($payload['suggested'] ?? [], fn ($value) => $value !== null && $value !== ''),
            array_filter($payload['manual'] ?? [], fn ($value) => $value !== null && $value !== '')
        ));
        foreach ($explicitFields as $field) {
            if (!in_array($field, AddressNormalizer::COMPONENT_FIELDS, true)) {
                continue;
            }
            if (!array_key_exists($field, $suggested) || $suggested[$field] === null || trim((string) $suggested[$field]) === '') {
                continue;
            }
            $updates[$field] = $suggested[$field];
        }

        $updates = $this->addressNormalizer->applyManualAddressInput(
            $updates,
            $record,
            $payload['manual'] ?? []
        );

        $updates = $this->addressNormalizer->finalizeAddressUpdates($record, $updates, $explicitFields);

        if (empty($record['country']) && empty($updates['country'])) {
            $updates['country'] = 'Brasil';
        }

        return $updates;
    }

    private function buildGeoMismatchUpdate(array $record, string $source, array $payload): array
    {
        $suggested = $payload['suggested'] ?? [];
        unset($suggested['_labels']);

        $selectedFields = $payload['selected_fields'] ?? array_keys($suggested);
        if (empty($selectedFields)) {
            return [];
        }

        $allowed = array_merge(
            AddressNormalizer::COMPONENT_FIELDS,
            AddressNormalizer::STREET_FIELDS,
            AddressNormalizer::OPTIONAL_FIELDS
        );
        $allowedMap = array_flip($allowed);

        $updates = [];
        foreach ($selectedFields as $field) {
            if (!isset($allowedMap[$field])) {
                continue;
            }
            if (!array_key_exists($field, $suggested) || $suggested[$field] === null || $suggested[$field] === '') {
                continue;
            }
            $updates[$field] = $suggested[$field];
        }

        if (!empty($updates['postal_code'])) {
            $updates['postal_code'] = $this->addressNormalizer->normalizePostalCode($updates['postal_code']);
        }
        if (!empty($updates['state'])) {
            $updates['state'] = $this->addressNormalizer->normalizeState($updates['state']);
        }

        $updates = $this->addressNormalizer->finalizeAddressUpdates($record, $updates, $selectedFields);
        $updates = $this->appendSuggestedStreetExtras($record, $updates, $suggested);

        return $updates;
    }

    private function buildGeoCoordinatesUpdate(array $record, array $payload): array
    {
        $coords = $payload['coordinates'] ?? [];
        if (!isset($coords['latitude'], $coords['longitude'])) {
            return [];
        }

        $lat = (float) $coords['latitude'];
        $lng = (float) $coords['longitude'];
        if (abs($lat) <= 0.000001 && abs($lng) <= 0.000001) {
            return [];
        }

        return [
            'latitude' => $lat,
            'longitude' => $lng,
        ];
    }

    private function geoMismatchSelectableFields(array $cadastro, array $geolocalizacao): array
    {
        $fields = array_merge(
            AddressNormalizer::COMPONENT_FIELDS,
            AddressNormalizer::STREET_FIELDS,
            AddressNormalizer::OPTIONAL_FIELDS
        );

        $selectable = [];
        foreach ($fields as $field) {
            $geoValue = $geolocalizacao[$field] ?? null;
            if ($geoValue === null || $geoValue === '') {
                continue;
            }

            $cadastroValue = $cadastro[$field] ?? null;
            if ($this->normalizeComparisonValue($cadastroValue) !== $this->normalizeComparisonValue($geoValue)) {
                $selectable[] = $field;
            }
        }

        return $selectable;
    }

    private function formatGeocodeHint(array $record, array $meta): string
    {
        if (!empty($meta['geocode_display'])) {
            return ' Sugestão via latitude/longitude: ' . $meta['geocode_display'] . '.';
        }

        $lat = isset($record['latitude']) ? (float) $record['latitude'] : null;
        $lng = isset($record['longitude']) ? (float) $record['longitude'] : null;
        $hasCoords = $lat !== null && $lng !== null && (abs($lat) > 0.000001 || abs($lng) > 0.000001);
        if (!$hasCoords) {
            return ' Cadastre latitude/longitude para preencher CEP, bairro, cidade, estado e país automaticamente.';
        }

        return match ($meta['geocode_status'] ?? null) {
            'limit' => ' Limite de consultas à geocodificação nesta execução. Execute o checking novamente para processar mais registros (coordenadas já consultadas usam cache local).',
            'failed' => ' O serviço de geocodificação (Nominatim) não respondeu para estas coordenadas. Verifique conexão com a internet e tente novamente.',
            default => ' Há coordenadas, mas a geocodificação não retornou endereço para este ponto.',
        };
    }

    private function normalizeComparisonValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        return strtolower(trim((string) $value));
    }

    private function buildDimensionUpdate(array $record, string $source, array $payload): array
    {
        $suggested = $payload['suggested'] ?? $this->metrics->suggestDimensionsCm($record, $source);
        unset($suggested['_labels']);
        $manual = $payload['manual'] ?? [];
        $updates = [];

        if (empty($record['width_cm'])) {
            if (!empty($manual['width_cm'])) {
                $updates['width_cm'] = round((float) $manual['width_cm'], 2);
            } elseif (!empty($suggested['width_cm'])) {
                $updates['width_cm'] = $suggested['width_cm'];
            }
        }

        if (empty($record['height_cm'])) {
            if (!empty($manual['height_cm'])) {
                $updates['height_cm'] = round((float) $manual['height_cm'], 2);
            } elseif (!empty($suggested['height_cm'])) {
                $updates['height_cm'] = $suggested['height_cm'];
            }
        }

        if (!empty($updates)) {
            $width = $updates['width_cm'] ?? ($record['width_cm'] ?? null);
            $height = $updates['height_cm'] ?? ($record['height_cm'] ?? null);
            $validation = $this->metrics->validateDimensions(
                $width !== null ? (float) $width : null,
                $height !== null ? (float) $height : null
            );
            if (!empty($validation)) {
                throw new \RuntimeException(implode('; ', $validation));
            }
        }

        return $updates;
    }

    private function buildResolutionUpdate(array $record, string $source, array $payload): array
    {
        if ($source !== 'onsign') {
            return [];
        }

        $suggested = $payload['suggested'] ?? [];
        unset($suggested['_labels']);
        if (empty($suggested) && !empty($record['resolution'])) {
            $suggested = $this->metrics->parseResolution($record['resolution']) ?? [];
        }

        $manual = $payload['manual'] ?? [];
        $updates = [];

        if (empty($record['resolution_width'])) {
            if (!empty($manual['resolution_width'])) {
                $updates['resolution_width'] = (int) $manual['resolution_width'];
            } elseif (!empty($suggested['width'])) {
                $updates['resolution_width'] = (int) $suggested['width'];
            } elseif (!empty($suggested['resolution_width'])) {
                $updates['resolution_width'] = (int) $suggested['resolution_width'];
            }
        }

        if (empty($record['resolution_height'])) {
            if (!empty($manual['resolution_height'])) {
                $updates['resolution_height'] = (int) $manual['resolution_height'];
            } elseif (!empty($suggested['height'])) {
                $updates['resolution_height'] = (int) $suggested['height'];
            } elseif (!empty($suggested['resolution_height'])) {
                $updates['resolution_height'] = (int) $suggested['resolution_height'];
            }
        }

        if (!empty($updates)) {
            $width = $updates['resolution_width'] ?? ($record['resolution_width'] ?? null);
            $height = $updates['resolution_height'] ?? ($record['resolution_height'] ?? null);
            $validation = $this->metrics->validateResolution(
                $width !== null ? (int) $width : null,
                $height !== null ? (int) $height : null
            );
            if (!empty($validation)) {
                throw new \RuntimeException(implode('; ', $validation));
            }
        }

        return $updates;
    }

    private function fetchRecords(string $source, ?string $network, int $limit, int $offset): array
    {
        $db = Database::getConnection();
        $table = $this->tableForSource($source);
        $sql = "SELECT * FROM {$table} WHERE is_active = 1";
        $params = [];

        if ($network) {
            $sql .= ' AND network = ?';
            $params[] = $network;
        }

        $sql .= ' ORDER BY id LIMIT ? OFFSET ?';
        $params[] = $limit;
        $params[] = $offset;

        $stmt = $db->prepare($sql);
        foreach ($params as $index => $value) {
            $stmt->bindValue($index + 1, $value, is_int($value) ? \PDO::PARAM_INT : \PDO::PARAM_STR);
        }
        $stmt->execute();

        return $stmt->fetchAll();
    }

    private function fetchRecordById(string $source, int $id): ?array
    {
        $db = Database::getConnection();
        $table = $this->tableForSource($source);
        $stmt = $db->prepare("SELECT * FROM {$table} WHERE id = ?");
        $stmt->execute([$id]);
        $record = $stmt->fetch();
        return $record ?: null;
    }

    private function tableForSource(string $source): string
    {
        return match ($source) {
            'planning' => 'planning_screens',
            'onsign' => 'onsign_screens',
            'invian' => 'invian_screens',
            default => throw new \InvalidArgumentException("Fonte inválida: {$source}"),
        };
    }
}
