<?php

require_once __DIR__ . '/../vendor/autoload.php';

$config = require __DIR__ . '/../config/app.php';
$notifications = $config['auth']['notifications'] ?? [];
$twilio = $notifications['twilio'] ?? [];

echo "driver=" . ($notifications['driver'] ?? '(missing)') . PHP_EOL;
echo "curl=" . (function_exists('curl_init') ? 'yes' : 'no') . PHP_EOL;
echo "allow_url_fopen=" . (ini_get('allow_url_fopen') ? 'yes' : 'no') . PHP_EOL;
echo "account_sid=" . (empty($twilio['account_sid']) ? 'empty' : substr($twilio['account_sid'], 0, 8) . '...') . PHP_EOL;
echo "auth_token=" . (empty($twilio['auth_token']) ? 'empty' : 'set') . PHP_EOL;
echo "sms_from=" . ($twilio['sms_from'] ?? '') . PHP_EOL;
echo "whatsapp_from=" . ($twilio['whatsapp_from'] ?? '') . PHP_EOL;
