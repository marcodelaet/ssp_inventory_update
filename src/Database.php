<?php

namespace App;

use PDO;
use PDOException;

class Database
{
    private static ?PDO $instance = null;
    private static ?string $resolvedHost = null;

    public static function getConnection(): PDO
    {
        if (self::$instance === null) {
            self::$instance = self::connect();
        }
        return self::$instance;
    }

    public static function getResolvedHost(): ?string
    {
        return self::$resolvedHost;
    }

    private static function connect(): PDO
    {
        $config = self::loadConfig();
        $port = $config['port'] ?? 3306;
        $hosts = self::resolveHosts($config);
        $errors = [];

        foreach ($hosts as $host) {
            try {
                $dsn = sprintf(
                    'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                    $host,
                    $port,
                    $config['database'],
                    $config['charset']
                );
                $pdo = new PDO($dsn, $config['username'], $config['password'], [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_TIMEOUT => 2,
                ]);
                self::$resolvedHost = $host;
                return $pdo;
            } catch (PDOException $e) {
                $errors[$host] = $e->getMessage();
            }
        }

        throw new PDOException(self::formatConnectionErrors($hosts, $errors));
    }

    private static function resolveHosts(array $config): array
    {
        $hosts = array_values(array_unique(array_merge(
            [$config['host']],
            $config['fallback_hosts'] ?? []
        )));

        $explicitHost = getenv('DB_HOST');
        if ($explicitHost === false || $explicitHost === '') {
            $hosts = array_values(array_filter(
                $hosts,
                static fn (string $host): bool => $host !== 'host.docker.internal'
            ));
        }

        return $hosts;
    }

    private static function formatConnectionErrors(array $hosts, array $errors): string
    {
        $lines = ['Não foi possível conectar ao MySQL.'];
        foreach ($hosts as $host) {
            if (!empty($errors[$host])) {
                $lines[] = "{$host}: {$errors[$host]}";
            }
        }

        $lines[] = 'Verifique se o serviço MySQL/MariaDB está em execução na porta configurada.';
        $lines[] = 'Execute: php database/test-connection.php';

        return implode(' ', $lines);
    }

    public static function saveLocalHost(string $host): void
    {
        $file = __DIR__ . '/../config/database.local.php';
        $content = "<?php\n\n// Gerado automaticamente — host MySQL funcional\nreturn [\n    'host' => " . var_export($host, true) . ",\n];\n";
        file_put_contents($file, $content);
    }

    private static function loadConfig(): array
    {
        $config = require __DIR__ . '/../config/database.php';
        $localFile = __DIR__ . '/../config/database.local.php';

        if (file_exists($localFile)) {
            $local = require $localFile;
            $config = array_merge($config, $local);
        }

        return $config;
    }

    public static function log(string $action, ?string $entityType = null, ?int $entityId = null, ?array $details = null, string $user = 'user'): void
    {
        $db = self::getConnection();
        $stmt = $db->prepare(
            'INSERT INTO audit_log (action, entity_type, entity_id, details, user_name) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $action,
            $entityType,
            $entityId,
            $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
            $user,
        ]);
    }
}
