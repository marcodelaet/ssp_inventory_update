<?php
// Router para servidor embutido do PHP: php -S localhost:8080 -t public public/router.php

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$file = __DIR__ . $uri;

if ($uri !== '/' && is_file($file)) {
    return false;
}

if (str_starts_with($uri, '/inventario/api') || str_starts_with($uri, '/api')) {
    require __DIR__ . '/api/index.php';
    return true;
}

if (str_starts_with($uri, '/inventario/storage/')) {
    require __DIR__ . '/index.php';
    return true;
}

require __DIR__ . '/index.php';
return true;
