<?php

namespace App;

class ScreenMetricsHelper
{
    private const MIN_RESOLUTION = 320;
    private const MAX_RESOLUTION = 16384;
    private const MIN_DIMENSION_CM = 10;
    private const MAX_DIMENSION_CM = 2000;

    public function parseResolution(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return null;
        }

        $text = strtolower(trim((string) $value));
        if (preg_match('/(\d{2,5})\s*[x×*]\s*(\d{2,5})/', $text, $m)) {
            return ['width' => (int) $m[1], 'height' => (int) $m[2]];
        }

        return null;
    }

    public function validateResolution(?int $width, ?int $height): array
    {
        $issues = [];

        if ($width === null || $height === null) {
            return ['missing', 'Resolução não informada ou em formato inválido'];
        }

        foreach (['width' => $width, 'height' => $height] as $label => $value) {
            if ($value < self::MIN_RESOLUTION || $value > self::MAX_RESOLUTION) {
                $issues[] = "Valor de {$label} fora do intervalo esperado ({$value}px)";
            }
        }

        if ($width > 0 && $height > 0) {
            $ratio = max($width, $height) / min($width, $height);
            if ($ratio > 4) {
                $issues[] = 'Proporção de resolução incomum';
            }
        }

        return $issues;
    }

    public function feetToCm(?float $feet): ?float
    {
        if ($feet === null || $feet <= 0) {
            return null;
        }

        return round($feet * 30.48, 2);
    }

    public function inchesToCm(?float $inches): ?float
    {
        if ($inches === null || $inches <= 0) {
            return null;
        }

        return round($inches * 2.54, 2);
    }

    public function suggestDimensionsCm(array $record, string $source): array
    {
        $suggested = [];

        if ($source === 'planning') {
            if (empty($record['width_cm']) && !empty($record['panel_width_ft'])) {
                $suggested['width_cm'] = $this->feetToCm((float) $record['panel_width_ft']);
            }
            if (empty($record['height_cm']) && !empty($record['panel_height_ft'])) {
                $suggested['height_cm'] = $this->feetToCm((float) $record['panel_height_ft']);
            }
        }

        if ($source === 'onsign') {
            foreach (['width_cm' => ['width', 'largura'], 'height_cm' => ['height', 'altura']] as $target => $keys) {
                if (!empty($record[$target])) {
                    continue;
                }
                foreach ($keys as $key) {
                    if (!empty($record[$key])) {
                        $suggested[$target] = $this->convertLooseDimension($record[$key]);
                    }
                }
            }
        }

        return array_filter($suggested, fn ($value) => $value !== null && $value > 0);
    }

    public function validateDimensions(?float $widthCm, ?float $heightCm): array
    {
        $issues = [];

        if ($widthCm === null || $heightCm === null) {
            return ['missing', 'Dimensões em centímetros não informadas'];
        }

        foreach (['largura' => $widthCm, 'altura' => $heightCm] as $label => $value) {
            if ($value < self::MIN_DIMENSION_CM || $value > self::MAX_DIMENSION_CM) {
                $issues[] = "Valor de {$label} fora do intervalo esperado ({$value} cm)";
            }
        }

        return $issues;
    }

    public function haversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return $earthRadius * (2 * atan2(sqrt($a), sqrt(1 - $a)));
    }

    private function convertLooseDimension(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        $text = strtolower(trim((string) $value));
        if (preg_match('/([\d.,]+)\s*(ft|feet|pés|pes)/', $text, $m)) {
            return $this->feetToCm((float) str_replace(',', '.', $m[1]));
        }
        if (preg_match('/([\d.,]+)\s*(in|inch|pol)/', $text, $m)) {
            return $this->inchesToCm((float) str_replace(',', '.', $m[1]));
        }
        if (preg_match('/([\d.,]+)\s*(cm|cent)/', $text, $m)) {
            return round((float) str_replace(',', '.', $m[1]), 2);
        }
        if (preg_match('/([\d.,]+)/', $text, $m)) {
            $number = (float) str_replace(',', '.', $m[1]);
            return $number > 0 ? round($number, 2) : null;
        }

        return null;
    }
}
