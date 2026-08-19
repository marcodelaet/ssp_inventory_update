<?php

/**
 * Localiza a raiz do projeto (composer.json) a partir de public/ ou public/api/.
 * Suporta deploy com document root em public/ e APP_ROOT via variável de ambiente.
 */
function ssp_app_root(): string
{
    static $root = null;
    if ($root !== null) {
        return $root;
    }

    $envRoot = getenv('APP_ROOT');
    if (is_string($envRoot) && $envRoot !== '') {
        $envRoot = rtrim(str_replace('\\', '/', $envRoot), '/');
        if (is_file($envRoot . '/composer.json')) {
            return $root = $envRoot;
        }
    }

    $startDirs = array_unique([
        dirname(__DIR__),
        __DIR__,
        dirname(__DIR__, 2),
        dirname(__DIR__, 3),
    ]);

    foreach ($startDirs as $dir) {
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        if ($dir === '' || !is_dir($dir)) {
            continue;
        }

        $cursor = $dir;
        for ($depth = 0; $depth < 8; $depth++) {
            if (is_file($cursor . '/composer.json')) {
                return $root = $cursor;
            }

            $parent = dirname($cursor);
            if ($parent === $cursor) {
                break;
            }
            $cursor = $parent;
        }
    }

    throw new RuntimeException(
        'Raiz do projeto não encontrada. Deploy a estrutura completa (vendor, config, src) '
        . 'ou defina APP_ROOT apontando para a pasta com composer.json.'
    );
}

function ssp_autoload_path(): string
{
    return ssp_app_root() . '/vendor/autoload.php';
}

function ssp_require_autoload(): void
{
    $autoload = ssp_autoload_path();
    if (!is_file($autoload)) {
        throw new RuntimeException(
            'Dependências não instaladas em ' . $autoload . '. '
            . 'Na raiz do projeto execute: composer install --no-dev'
        );
    }

    require_once $autoload;
}

function ssp_config_path(string $relative = ''): string
{
    $path = ssp_app_root() . '/config' . ($relative !== '' ? '/' . ltrim($relative, '/') : '');

    return $path;
}

function ssp_storage_path(string $relative = ''): string
{
    $path = ssp_app_root() . '/storage' . ($relative !== '' ? '/' . ltrim($relative, '/') : '');

    return $path;
}
