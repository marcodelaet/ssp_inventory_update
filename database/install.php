<?php

require_once __DIR__ . '/../vendor/autoload.php';

$config = require __DIR__ . '/../config/database.php';

function tryConnect(string $host, int $port, string $user, string $pass, string $charset): ?PDO
{
    try {
        $dsn = sprintf('mysql:host=%s;port=%d;charset=%s', $host, $port, $charset);
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        return $pdo;
    } catch (PDOException) {
        return null;
    }
}

function discoverHost(array $config): array
{
    $hosts = array_unique(array_merge(
        [$config['host']],
        $config['fallback_hosts'] ?? []
    ));

    foreach ($hosts as $host) {
        $pdo = tryConnect($host, $config['port'], $config['username'], $config['password'], $config['charset']);
        if ($pdo) {
            return ['pdo' => $pdo, 'host' => $host];
        }
    }

    return ['pdo' => null, 'host' => null, 'tried' => $hosts];
}

try {
    if (!extension_loaded('pdo_mysql')) {
        echo "Erro: extensão pdo_mysql não está instalada no PHP.\n";
        echo "Habilite extension=pdo_mysql no php.ini e reinicie.\n";
        exit(1);
    }

    $result = discoverHost($config);
    $pdo = $result['pdo'];
    $usedHost = $result['host'];

    if (!$pdo) {
        echo "Erro na instalação: não foi possível conectar ao MySQL.\n\n";
        echo "Hosts testados: " . implode(', ', $result['tried']) . ":{$config['port']}\n\n";
        echo "Diagnóstico:\n";
        echo "  1. Execute: php database/test-connection.php\n";
        echo "  2. Confirme que o MySQL está rodando (XAMPP/WAMP/serviço Windows)\n";
        echo "  3. Se o PHP roda no WSL/Docker, use:\n";
        echo "       set DB_HOST=host.docker.internal   (Windows CMD)\n";
        echo "       \$env:DB_HOST='host.docker.internal' (PowerShell)\n";
        echo "     Ou descubra o IP do Windows no WSL: cat /etc/resolv.conf\n";
        exit(1);
    }

    if ($usedHost !== $config['host']) {
        echo "Conectado via host alternativo: {$usedHost}\n";
    }

    \App\Database::saveLocalHost($usedHost);
    echo "Config salva em config/database.local.php (host: {$usedHost})\n\n";

    $schema = file_get_contents(__DIR__ . '/schema.sql');
    $statements = array_filter(array_map('trim', explode(';', $schema)));

    foreach ($statements as $statement) {
        if ($statement !== '') {
            $pdo->exec($statement);
        }
    }

    $dirs = [
        __DIR__ . '/../storage/uploads',
        __DIR__ . '/../storage/exports',
    ];
    foreach ($dirs as $dir) {
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
    }

    try {
        $pdo->exec('ALTER TABLE import_batches ADD COLUMN file_path VARCHAR(500) NULL AFTER file_hash');
        echo "Coluna file_path adicionada.\n";
    } catch (PDOException $e) {
        if (!str_contains($e->getMessage(), 'Duplicate column')) {
            echo "Aviso migrate: {$e->getMessage()}\n";
        }
    }

    echo "Banco de dados instalado com sucesso!\n";
    echo "Host: {$usedHost}:{$config['port']}\n";
    echo "Database: {$config['database']}\n";
    echo "Tabelas criadas.\n";
    echo "Diretórios storage criados.\n";
} catch (PDOException $e) {
    echo "Erro na instalação: " . $e->getMessage() . "\n\n";

    if (str_contains($e->getMessage(), '1045')) {
        echo "Dica: usuário ou senha incorretos.\n";
        echo "Crie o usuário no MySQL:\n";
        echo "  CREATE USER 'theled'@'%' IDENTIFIED BY 'abc@1234Led.';\n";
        echo "  GRANT ALL ON ssp_inventory.* TO 'theled'@'%';\n";
        echo "  FLUSH PRIVILEGES;\n";
    }

    exit(1);
}
