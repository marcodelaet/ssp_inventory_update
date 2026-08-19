<?php

namespace App;

class GeocodingService
{
    private string $cacheDir;
    private string $userAgent;
    private float $lastRequestAt = 0;

    public function __construct(?string $cacheDir = null, ?string $userAgent = null)
    {
        $config = require __DIR__ . '/../config/app.php';
        $this->cacheDir = $cacheDir ?? (__DIR__ . '/../storage/cache/geocode');
        $this->userAgent = $userAgent ?? ($config['geocoding_user_agent'] ?? 'SSPInventoryUpdate/1.0');
    }

    public function reverse(float $latitude, float $longitude): ?array
    {
        return $this->reverseWithMeta($latitude, $longitude, true)['data'];
    }

    /**
     * @return array{data: ?array, source: string, error: ?string}
     *         source: cache | remote | limit | failed
     */
    public function reverseWithMeta(float $latitude, float $longitude, bool $allowRemote = true): array
    {
        $key = $this->reverseCacheKey($latitude, $longitude);
        $cached = $this->readCache($key);
        if ($cached !== null) {
            return ['data' => $cached, 'source' => 'cache', 'error' => null];
        }

        if (!$allowRemote) {
            return ['data' => null, 'source' => 'limit', 'error' => null];
        }

        $url = 'https://nominatim.openstreetmap.org/reverse?' . http_build_query([
            'lat' => $latitude,
            'lon' => $longitude,
            'format' => 'json',
            'addressdetails' => 1,
            'accept-language' => 'pt-BR',
        ]);

        $payload = $this->request($url);
        if (!$payload || empty($payload['address'])) {
            return [
                'data' => null,
                'source' => 'failed',
                'error' => is_array($payload) ? 'Resposta sem endereço' : 'Falha na requisição ao Nominatim',
            ];
        }

        $result = [
            'latitude' => (float) $payload['lat'],
            'longitude' => (float) $payload['lon'],
            'display_name' => $payload['display_name'] ?? null,
            'address' => $payload['address'],
        ];

        $this->writeCache($key, $result);

        return ['data' => $result, 'source' => 'remote', 'error' => null];
    }

    public function forward(string $query): ?array
    {
        return $this->forwardWithMeta($query, true)['data'];
    }

    /**
     * @return array{data: ?array, source: string, error: ?string}
     */
    public function forwardWithMeta(string $query, bool $allowRemote = true): array
    {
        $normalizedQuery = trim(mb_strtolower($query));
        $key = 'forward_' . sha1($normalizedQuery);
        $cached = $this->readCache($key);
        if ($cached !== null) {
            return ['data' => $cached, 'source' => 'cache', 'error' => null];
        }

        if (!$allowRemote) {
            return ['data' => null, 'source' => 'limit', 'error' => null];
        }

        $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query([
            'q' => $query,
            'format' => 'json',
            'limit' => 1,
            'addressdetails' => 1,
            'countrycodes' => 'br',
            'accept-language' => 'pt-BR',
        ]);

        $payload = $this->request($url);
        if (!is_array($payload) || empty($payload[0])) {
            return [
                'data' => null,
                'source' => 'failed',
                'error' => is_array($payload) ? 'Nenhum resultado encontrado' : 'Falha na requisição ao Nominatim',
            ];
        }

        $item = $payload[0];
        $result = [
            'latitude' => (float) $item['lat'],
            'longitude' => (float) $item['lon'],
            'display_name' => $item['display_name'] ?? null,
            'address' => $item['address'] ?? [],
        ];

        $this->writeCache($key, $result);

        return ['data' => $result, 'source' => 'remote', 'error' => null];
    }

    private function reverseCacheKey(float $latitude, float $longitude): string
    {
        return 'reverse_' . round($latitude, 6) . '_' . round($longitude, 6);
    }

    private function request(string $url): mixed
    {
        $this->throttle();

        $headers = [
            "User-Agent: {$this->userAgent}",
            'Accept: application/json',
        ];

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_FOLLOWLOCATION => true,
            ]);
            $response = curl_exec($ch);
            curl_close($ch);
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => implode("\r\n", $headers) . "\r\n",
                    'timeout' => 20,
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $response = @file_get_contents($url, false, $context);
        }

        if ($response === false || $response === null || $response === '') {
            return null;
        }

        return json_decode($response, true);
    }

    private function throttle(): void
    {
        $elapsed = microtime(true) - $this->lastRequestAt;
        if ($elapsed < 1.1) {
            usleep((int) ((1.1 - $elapsed) * 1_000_000));
        }
        $this->lastRequestAt = microtime(true);
    }

    private function readCache(string $key): ?array
    {
        $path = $this->cachePath($key);
        if (!is_file($path)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? $data : null;
    }

    private function writeCache(string $key, array $data): void
    {
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0775, true);
        }

        file_put_contents($this->cachePath($key), json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    private function cachePath(string $key): string
    {
        return rtrim($this->cacheDir, '/\\') . DIRECTORY_SEPARATOR . $key . '.json';
    }
}
