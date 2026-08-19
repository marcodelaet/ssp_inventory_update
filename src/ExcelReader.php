<?php

namespace App;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ExcelReader
{
    private ?Worksheet $sheet = null;
    private array $headers = [];
    private int $headerRow = 1;
    private int $dataStartRow = 2;
    private int $lastColumnIndex = 0;
    private mixed $spreadsheet = null;

    public function load(string $filePath, int $sheetIndex = 0): self
    {
        $this->unload();

        /** @var IReader $reader */
        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);

        $this->spreadsheet = $reader->load($filePath);
        $this->sheet = $this->spreadsheet->getSheet($sheetIndex);
        $this->lastColumnIndex = 0;

        return $this;
    }

    public function unload(): void
    {
        if ($this->spreadsheet !== null) {
            $this->spreadsheet->disconnectWorksheets();
            unset($this->spreadsheet);
            $this->spreadsheet = null;
        }
        $this->sheet = null;
        $this->headers = [];
        $this->lastColumnIndex = 0;
        gc_collect_cycles();
    }

    public function detectSource(string $filename, array $firstRows): string
    {
        $lower = strtolower($filename);

        if (str_contains($lower, 'licenses_') || str_contains($lower, 'invian')) {
            return 'invian';
        }
        if (str_contains($lower, 'onsign') || str_contains($lower, 'players_')) {
            return 'onsign';
        }
        if (str_contains($lower, 'planning') || str_contains($lower, 'inventario')) {
            return 'planning';
        }

        foreach ($firstRows as $row) {
            if (is_string($row)) {
                $joined = strtolower($row);
            } else {
                $values = array_map('strtolower', array_filter(array_values($row)));
                $joined = implode('|', $values);
            }

            if (str_contains($joined, 'player id') && str_contains($joined, 'unidade')) {
                return 'invian';
            }
            if (str_contains($joined, 'nome do player') || str_contains($joined, 'id do player')) {
                return 'onsign';
            }
            if (
                str_contains($joined, 'board name') ||
                str_contains($joined, 'inventory id') ||
                str_contains($joined, 'display name') ||
                str_contains($joined, 'codigo do ativo') ||
                str_contains($joined, 'código do ativo')
            ) {
                return 'planning';
            }
        }

        return 'unknown';
    }

    public function detectInvianNetwork(string $filename): ?string
    {
        if (preg_match('/licenses_([^_]+)_/i', $filename, $matches)) {
            return trim(str_replace('_', ' ', $matches[1]));
        }
        return null;
    }

    public function detectInvianNetworkFromSheet(): ?string
    {
        $this->ensureSheet();

        $network = $this->readCell('B4');
        if ($network !== null && $network !== '') {
            return $network;
        }

        for ($row = 1; $row <= 12; $row++) {
            $values = $this->readRowValues($row);
            foreach ($values as $index => $value) {
                if (!is_scalar($value) || $value === '') {
                    continue;
                }
                if (preg_match('/media\s*owner/i', (string) $value)) {
                    $next = $values[$index + 1] ?? null;
                    if ($next !== null && $next !== '') {
                        return trim((string) $next);
                    }
                }
            }
        }

        return null;
    }

    private function readCell(string $coordinate): ?string
    {
        $this->ensureSheet();
        $value = $this->sheet->getCell($coordinate)->getValue();

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if ($value === null || $value === '') {
            return null;
        }

        return trim((string) $value);
    }

    public function findHeaderRow(int $maxScan = 30): int
    {
        $this->ensureSheet();
        $highestRow = min($maxScan, $this->sheet->getHighestRow());
        $bestRow = 1;
        $bestScore = 0;

        for ($row = 1; $row <= $highestRow; $row++) {
            $values = $this->readRowValues($row);
            $nonEmpty = array_filter($values, fn ($v) => $v !== null && $v !== '');

            if (count($nonEmpty) < 3) {
                continue;
            }

            $score = $this->scoreHeaderRow($values);
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestRow = $row;
            }
        }

        if ($bestScore > 0) {
            $this->applyHeaderRow($bestRow);
            return $bestRow;
        }

        $this->applyHeaderRow($this->findDensestRow($highestRow));
        return $this->headerRow;
    }

    private function applyHeaderRow(int $row): void
    {
        $values = $this->readRowValues($row);
        $this->headerRow = $row;
        $this->dataStartRow = $row + 1;
        $this->headers = $this->normalizeHeaders($values);
        $this->lastColumnIndex = $this->detectLastColumnIndex($values);
    }

    private function findDensestRow(int $highestRow): int
    {
        $bestRow = 1;
        $bestCount = 0;

        for ($row = 1; $row <= $highestRow; $row++) {
            $values = $this->readRowValues($row);
            $count = count(array_filter($values, fn ($v) => $v !== null && $v !== ''));
            if ($count > $bestCount) {
                $bestCount = $count;
                $bestRow = $row;
            }
        }

        return $bestRow;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getHeaderRow(): int
    {
        return $this->headerRow;
    }

    public function getRows(): \Generator
    {
        $this->ensureSheet();
        $highestRow = $this->sheet->getHighestRow();
        $maxCol = $this->getLastColumnIndex();

        for ($row = $this->dataStartRow; $row <= $highestRow; $row++) {
            $values = $this->readRowValues($row, $maxCol);
            if ($this->isEmptyRow($values)) {
                continue;
            }

            $record = [];
            foreach ($this->headers as $colIndex => $header) {
                if ($header !== '') {
                    $record[$header] = $values[$colIndex] ?? null;
                }
            }

            if (!empty($record)) {
                yield $record;
            }
        }
    }

    public function getAllRows(): array
    {
        return iterator_to_array($this->getRows(), false);
    }

    private function getLastColumnIndex(): int
    {
        if ($this->lastColumnIndex > 0) {
            return $this->lastColumnIndex;
        }

        $this->lastColumnIndex = Coordinate::columnIndexFromString($this->sheet->getHighestColumn());
        return $this->lastColumnIndex;
    }

    private function detectLastColumnIndex(array $headerValues): int
    {
        $sheetMax = Coordinate::columnIndexFromString($this->sheet->getHighestColumn());
        $last = 0;

        foreach ($headerValues as $index => $value) {
            if ($value !== null && $value !== '') {
                $last = max($last, $index + 1);
            }
        }

        return max($last, min($sheetMax, $last + 2));
    }

    private function scoreHeaderRow(array $values): int
    {
        $keywords = [
            'player id' => 5,
            'id do player' => 5,
            'unidade' => 5,
            'face' => 3,
            'nome do player' => 5,
            'board name' => 5,
            'inventory id' => 5,
            'display name' => 4,
            'codigo do ativo' => 6,
            'código do ativo' => 6,
            'denominacao' => 4,
            'denominação' => 4,
            'codigo' => 3,
            'código' => 3,
            'latitude' => 2,
            'longitude' => 2,
            'habilitado' => 2,
            'tipo' => 1,
            'cidade' => 2,
            'media owner' => 3,
            'venue' => 2,
            'ref id' => 3,
            'veiculo' => 3,
            'veículo' => 3,
        ];

        $score = 0;
        foreach ($values as $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $text = strtolower(trim((string) $value));
            foreach ($keywords as $keyword => $points) {
                if (str_contains($text, $keyword)) {
                    $score += $points;
                }
            }
        }

        return $score;
    }

    private function readRowValues(int $row, ?int $highestColIndex = null): array
    {
        $this->ensureSheet();
        $highestColIndex = $highestColIndex ?? $this->getLastColumnIndex();
        $values = [];

        for ($colIndex = 1; $colIndex <= $highestColIndex; $colIndex++) {
            $col = Coordinate::stringFromColumnIndex($colIndex);
            $value = $this->sheet->getCell($col . $row)->getValue();
            if ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            }
            if (is_string($value)) {
                $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
            }
            $values[$colIndex - 1] = $value;
        }

        return $values;
    }

    private function normalizeHeaders(array $values): array
    {
        $headers = [];
        $seen = [];

        foreach ($values as $index => $value) {
            $header = $this->cleanHeader((string) ($value ?? ''));
            if ($header === '') {
                $headers[$index] = '';
                continue;
            }

            $base = $header;
            $counter = 1;
            while (isset($seen[$header])) {
                $counter++;
                $header = $base . '_' . $counter;
            }
            $seen[$header] = true;
            $headers[$index] = $header;
        }

        return $headers;
    }

    private function cleanHeader(string $header): string
    {
        $header = preg_replace('/[\x{FEFF}\x{200B}]/u', '', $header) ?? $header;
        $header = preg_replace('/\s+/u', ' ', trim($header)) ?? trim($header);
        return $header;
    }

    private function isEmptyRow(array $values): bool
    {
        foreach ($values as $value) {
            if ($value !== null && $value !== '') {
                return false;
            }
        }
        return true;
    }

    private function ensureSheet(): void
    {
        if ($this->sheet === null) {
            throw new \RuntimeException('Planilha não carregada.');
        }
    }
}
