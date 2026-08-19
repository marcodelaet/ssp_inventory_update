<?php

namespace App;

class RuleEngine
{
    /**
     * Avalia fórmula tipo Excel sobre um registro.
     * Variáveis: {campo} referencia colunas do registro.
     * Funções: UPPER(), LOWER(), TRIM(), LEFT(c,n), RIGHT(c,n), MID(c,s,n),
     *          REPLACE(c,old,new), CONCAT(a,b,...), REGEX(c,pattern), EXTRACT(c,pattern)
     */
    public function evaluate(string $formula, array $record): ?string
    {
        $formula = trim($formula);
        if ($formula === '') {
            return null;
        }

        $expression = $this->substituteFields($formula, $record);
        return $this->evaluateExpression($expression);
    }

    public function testRule(string $formula, array $records): array
    {
        $results = [];
        foreach ($records as $record) {
            $result = $this->evaluate($formula, $record);
            $results[] = [
                'input' => $record,
                'output' => $result,
            ];
        }
        return $results;
    }

    private function substituteFields(string $formula, array $record): string
    {
        return preg_replace_callback('/\{([^}]+)\}/', function ($matches) use ($record) {
            $field = trim($matches[1]);
            $value = $record[$field] ?? '';
            if (is_numeric($value)) {
                return (string)$value;
            }
            return '"' . addslashes((string)$value) . '"';
        }, $formula);
    }

    private function evaluateExpression(string $expr): ?string
    {
        $expr = trim($expr);

        // Funções aninhadas
        while (preg_match('/(UPPER|LOWER|TRIM|LEFT|RIGHT|MID|REPLACE|CONCAT|REGEX|EXTRACT)\(/i', $expr, $m, PREG_OFFSET_CAPTURE)) {
            $funcStart = $m[0][1];
            $funcName = strtoupper($m[1][0]);
            $parenStart = $funcStart + strlen($m[0][0]) - 1;
            $argsStr = $this->extractFunctionArgs($expr, $parenStart);
            $args = $this->parseArgs($argsStr);
            $result = $this->callFunction($funcName, $args);
            $funcEnd = $parenStart + strlen($argsStr) + 2;
            $expr = substr($expr, 0, $funcStart) . '"' . addslashes((string)$result) . '"' . substr($expr, $funcEnd);
        }

        // Concatenação com &
        if (str_contains($expr, '&')) {
            $parts = explode('&', $expr);
            $result = '';
            foreach ($parts as $part) {
                $result .= $this->parseLiteral(trim($part));
            }
            return $result !== '' ? $result : null;
        }

        $literal = $this->parseLiteral($expr);
        return $literal !== '' ? $literal : null;
    }

    private function extractFunctionArgs(string $expr, int $parenStart): string
    {
        $depth = 0;
        $len = strlen($expr);
        for ($i = $parenStart; $i < $len; $i++) {
            if ($expr[$i] === '(') {
                $depth++;
            } elseif ($expr[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    return substr($expr, $parenStart + 1, $i - $parenStart - 1);
                }
            }
        }
        return '';
    }

    private function parseArgs(string $argsStr): array
    {
        $args = [];
        $current = '';
        $depth = 0;
        $inQuote = false;

        for ($i = 0; $i < strlen($argsStr); $i++) {
            $char = $argsStr[$i];
            if ($char === '"' && ($i === 0 || $argsStr[$i - 1] !== '\\')) {
                $inQuote = !$inQuote;
                $current .= $char;
            } elseif (!$inQuote && $char === ',' && $depth === 0) {
                $args[] = trim($current);
                $current = '';
            } else {
                if (!$inQuote) {
                    if ($char === '(') $depth++;
                    if ($char === ')') $depth--;
                }
                $current .= $char;
            }
        }
        if ($current !== '') {
            $args[] = trim($current);
        }
        return $args;
    }

    private function callFunction(string $name, array $args): string
    {
        $parsed = array_map(fn($a) => $this->parseLiteral($a), $args);

        return match ($name) {
            'UPPER' => strtoupper($parsed[0] ?? ''),
            'LOWER' => strtolower($parsed[0] ?? ''),
            'TRIM' => trim($parsed[0] ?? ''),
            'LEFT' => substr($parsed[0] ?? '', 0, (int)($parsed[1] ?? 0)),
            'RIGHT' => substr($parsed[0] ?? '', -(int)($parsed[1] ?? 0)),
            'MID' => substr($parsed[0] ?? '', (int)($parsed[1] ?? 0), (int)($parsed[2] ?? 0)),
            'REPLACE' => str_replace($parsed[1] ?? '', $parsed[2] ?? '', $parsed[0] ?? ''),
            'CONCAT' => implode('', $parsed),
            'REGEX' => (preg_match('/' . ($parsed[1] ?? '') . '/i', $parsed[0] ?? '', $m) ? ($m[0] ?? '') : ''),
            'EXTRACT' => (preg_match('/' . ($parsed[1] ?? '') . '/i', $parsed[0] ?? '', $m) ? ($m[1] ?? $m[0] ?? '') : ''),
            default => '',
        };
    }

    private function parseLiteral(string $value): string
    {
        $value = trim($value);
        if (strlen($value) >= 2 && $value[0] === '"' && $value[-1] === '"') {
            return stripcslashes(substr($value, 1, -1));
        }
        return $value;
    }
}
