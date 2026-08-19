<?php

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database;
use App\Security;

$config = require __DIR__ . '/../config/app.php';
$authConfig = $config['auth'] ?? [];

$username = $authConfig['default_admin_username'] ?? 'admin';
$email = $authConfig['default_admin_email'] ?? null;
$password = $authConfig['default_admin_password'] ?? getenv('SSP_ADMIN_PASSWORD') ?: null;

if ($password === null || $password === '') {
    $password = Security::generatePassword(16);
    $generated = true;
} else {
    $generated = false;
}

$db = Database::getConnection();
$stmt = $db->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
$stmt->execute([$username]);

if ($stmt->fetch()) {
    echo "Admin já existe ({$username}). Nenhuma alteração feita.\n";
    exit(0);
}

Security::validatePasswordStrength($password, (int) ($authConfig['password_min_length'] ?? 10));

$stmt = $db->prepare(
    'INSERT INTO users (username, email, password_hash, role, must_change_password)
     VALUES (?, ?, ?, ?, 1)'
);
$stmt->execute([
    $username,
    $email,
    Security::hashPassword($password),
    'admin',
]);

echo "Administrador criado.\n";
echo "Usuário: {$username}\n";
if ($generated) {
    echo "Senha temporária: {$password}\n";
    echo "Altere a senha após o primeiro login.\n";
}
