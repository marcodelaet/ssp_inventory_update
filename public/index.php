<?php
// Front controller - redireciona para index.html ou API
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (preg_match('#/inventario/api(/|$)#', $uri) || preg_match('#/api(/|$)#', $uri)) {
    require __DIR__ . '/api/index.php';
    exit;
}

if (str_starts_with($uri, '/inventario/storage/') || str_starts_with($uri, '/storage/')) {
    $relative = preg_replace('#^/(inventario/)?storage/#', '', $uri);
    $file = __DIR__ . '/../storage/' . $relative;
    if (!is_file($file) && is_file(__DIR__ . '/bootstrap.php')) {
        require_once __DIR__ . '/bootstrap.php';
        $file = ssp_storage_path($relative);
    }
    if (file_exists($file)) {
        $mime = match(pathinfo($file, PATHINFO_EXTENSION)) {
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'json' => 'application/json',
            default => 'application/octet-stream',
        };
        header('Content-Type: ' . $mime);
        header('Content-Disposition: attachment; filename="' . basename($file) . '"');
        readfile($file);
        exit;
    }
    http_response_code(404);
    exit;
}

readfile(__DIR__ . '/index.html');
