<?php

require_once __DIR__ . '/../vendor/autoload.php';

use App\NotificationService;

if ($argc < 3) {
    echo "Uso: php database/test_notification.php <sms|whatsapp> <telefone>\n";
    echo "Exemplo: php database/test_notification.php sms 11999999999\n";
    exit(1);
}

$channel = strtolower($argv[1]);
$phone = $argv[2];

if (!in_array($channel, ['sms', 'whatsapp'], true)) {
    echo "Canal inválido. Use sms ou whatsapp.\n";
    exit(1);
}

try {
    $service = new NotificationService();
    $service->sendTwoFactorCode($channel, $phone, '123456', 'teste');
    echo "Mensagem enviada. Verifique o telefone e storage/logs/notifications.log\n";
} catch (Throwable $e) {
    echo "Erro: {$e->getMessage()}\n";
    exit(1);
}
