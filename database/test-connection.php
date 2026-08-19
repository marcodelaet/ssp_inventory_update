<?php

require_once __DIR__ . '/../vendor/autoload.php';

$config = require __DIR__ . '/../config/database.php';

function tryConnect(string $host, int $port, string $user, string $pass, string $charset): ?PDO
{
    try {
        $dsn = sprintf('mysql:host=%s;port=%d;charset=%s', $host, $port, $charset);
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 3,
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

    return ['pdo' => null, 'host' => null];
}

echo "=== Teste de conexão MySQL ===\n\n";
echo "PHP: " . PHP_VERSION . " (" . PHP_OS . ")\n";
echo "PDO MySQL: " . (extension_loaded('pdo_mysql') ? 'sim' : 'NAO INSTALADO') . "\n\n";

$hosts = array_unique(array_merge(
    [$config['host']],
    $config['fallback_hosts'] ?? []
));

foreach ($hosts as $host) {
    echo "Testando {$host}:{$config['port']} ... ";
    $pdo = tryConnect($host, $config['port'], $config['username'], $config['password'], $config['charset']);
    if ($pdo) {
        $version = $pdo->query('SELECT VERSION()')->fetchColumn();
        echo "OK (MySQL {$version})\n";
    } else {
        echo "FALHOU\n";
    }
}

echo "\n";
$result = discoverHost($config);
if ($result['pdo']) {
    echo "Host funcional encontrado: {$result['host']}\n";
    \App\Database::saveLocalHost($result['host']);
    echo "Salvo em config/database.local.php\n";
    echo "Reinicie o servidor web (Apache) e recarregue a página.\n";
} else {
    echo "Nenhum host funcionou.\n";
    echo "Verifique se o MySQL está rodando e se o usuário '{$config['username']}' existe.\n";
}
