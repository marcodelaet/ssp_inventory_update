<?php

namespace App;

class QrCodeRenderer
{
    public static function toDataUri(string $text): ?string
    {
        $png = self::renderPng($text);

        return $png !== null
            ? 'data:image/png;base64,' . base64_encode($png)
            : null;
    }

    private static function renderPng(string $text): ?string
    {
        $config = require __DIR__ . '/../config/app.php';
        $enabled = (bool) ($config['auth']['qr_server_enabled'] ?? true);
        if (!$enabled) {
            return null;
        }

        $url = 'https://quickchart.io/qr?format=png&size=256&margin=1&text=' . rawurlencode($text);
        $context = stream_context_create([
            'http' => [
                'timeout' => 8,
                'header' => "User-Agent: SSPInventoryUpdate/1.0\r\n",
            ],
        ]);

        $png = @file_get_contents($url, false, $context);
        if ($png === false || $png === '') {
            return null;
        }

        return $png;
    }
}
