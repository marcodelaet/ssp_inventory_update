<?php

namespace App;

use PDO;

class UserService
{
    private AuthService $auth;
    private NotificationService $notifications;
    private array $config;

    public function __construct()
    {
        $appConfig = require __DIR__ . '/../config/app.php';
        $this->config = $appConfig['auth'] ?? [];
        $this->auth = new AuthService();
        $this->notifications = new NotificationService($this->config['notifications'] ?? []);
    }

    public function listUsers(): array
    {
        $db = Database::getConnection();
        $rows = $db->query(
            'SELECT id, username, email, phone, role, is_active, totp_enabled, two_factor_method,
                    must_change_password, last_login_at, created_at, updated_at
             FROM users
             ORDER BY username'
        )->fetchAll();

        return [
            'success' => true,
            'users' => array_map(fn ($row) => $this->publicUser($row), $rows),
        ];
    }

    public function createUser(array $input, string $createdBy): array
    {
        $username = Security::sanitizeUsername($input['username'] ?? '');
        $email = Security::sanitizeEmail($input['email'] ?? null);
        $phone = Security::sanitizePhone($input['phone'] ?? null);
        $role = Security::sanitizeString($input['role'] ?? 'user', 20);
        $channel = Security::sanitizeString($input['notify_channel'] ?? 'email', 20);

        if ($username === '') {
            throw new \InvalidArgumentException('Usuário é obrigatório.');
        }

        if (!in_array($role, ['admin', 'user'], true)) {
            throw new \InvalidArgumentException('Perfil inválido.');
        }

        if (!in_array($channel, ['email', 'sms', 'whatsapp'], true)) {
            throw new \InvalidArgumentException('Canal de envio inválido.');
        }

        $recipient = match ($channel) {
            'email' => $email,
            'sms', 'whatsapp' => $phone,
            default => null,
        };

        if ($recipient === null || $recipient === '') {
            throw new \InvalidArgumentException('Informe o contato correspondente ao canal de envio.');
        }

        if ($this->usernameExists($username)) {
            throw new \InvalidArgumentException('Usuário já cadastrado.');
        }

        $password = Security::generateTemporaryPassword();

        $db = Database::getConnection();
        $stmt = $db->prepare(
            'INSERT INTO users (username, email, phone, password_hash, role, must_change_password)
             VALUES (?, ?, ?, ?, ?, 1)'
        );
        $stmt->execute([
            $username,
            $email,
            $phone,
            Security::hashPassword($password),
            $role,
        ]);

        $userId = (int) $db->lastInsertId();
        $this->notifications->sendNewUserCredentials($channel, $recipient, $username, $password);
        $this->audit($userId, 'user_created', ['created_by' => $createdBy, 'channel' => $channel]);

        return [
            'success' => true,
            'user' => $this->publicUser($this->findUserById($userId)),
            'message' => 'Usuário criado e senha temporária enviada.',
        ];
    }

    public function updateUser(int $userId, array $input, string $updatedBy): array
    {
        $user = $this->findUserById($userId);
        if (!$user) {
            throw new \RuntimeException('Usuário não encontrado.');
        }

        $email = array_key_exists('email', $input) ? Security::sanitizeEmail($input['email']) : $user['email'];
        $phone = array_key_exists('phone', $input) ? Security::sanitizePhone($input['phone']) : $user['phone'];
        $role = array_key_exists('role', $input) ? Security::sanitizeString($input['role'], 20) : $user['role'];
        $isActive = array_key_exists('is_active', $input) ? ((bool) $input['is_active'] ? 1 : 0) : (int) $user['is_active'];

        if (!in_array($role, ['admin', 'user'], true)) {
            throw new \InvalidArgumentException('Perfil inválido.');
        }

        $db = Database::getConnection();
        $stmt = $db->prepare(
            'UPDATE users SET email = ?, phone = ?, role = ?, is_active = ?, updated_at = NOW() WHERE id = ?'
        );
        $stmt->execute([$email, $phone, $role, $isActive, $userId]);
        $this->audit($userId, 'user_updated', ['updated_by' => $updatedBy]);

        return [
            'success' => true,
            'user' => $this->publicUser($this->findUserById($userId)),
        ];
    }

    public function resetUserPassword(int $userId, string $channel, string $resetBy): array
    {
        $user = $this->findUserById($userId);
        if (!$user) {
            throw new \RuntimeException('Usuário não encontrado.');
        }

        if (!in_array($channel, ['email', 'sms', 'whatsapp'], true)) {
            throw new \InvalidArgumentException('Canal inválido.');
        }

        $recipient = match ($channel) {
            'email' => $user['email'] ?? null,
            'sms', 'whatsapp' => $user['phone'] ?? null,
            default => null,
        };

        if ($recipient === null || $recipient === '') {
            throw new \RuntimeException('Usuário sem contato para o canal selecionado.');
        }

        $password = Security::generateTemporaryPassword();
        $hash = Security::hashPassword($password);

        $db = Database::getConnection();
        $stmt = $db->prepare(
            'UPDATE users SET password_hash = ?, must_change_password = 1, updated_at = NOW() WHERE id = ?'
        );
        $stmt->execute([$hash, $userId]);

        $this->notifications->sendPasswordReset($channel, $recipient, $password, $user['username']);
        $this->audit($userId, 'password_reset_by_admin', ['reset_by' => $resetBy, 'channel' => $channel]);

        return [
            'success' => true,
            'message' => 'Nova senha enviada ao usuário.',
        ];
    }

    private function usernameExists(string $username): bool
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);

        return (bool) $stmt->fetch();
    }

    private function findUserById(int $id): ?array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    private function publicUser(array $user): array
    {
        return [
            'id' => (int) $user['id'],
            'username' => $user['username'],
            'email' => $user['email'],
            'phone' => $user['phone'],
            'role' => $user['role'],
            'is_active' => (int) $user['is_active'] === 1,
            'totp_enabled' => (int) ($user['totp_enabled'] ?? 0) === 1,
            'two_factor_method' => $user['two_factor_method'] ?? 'none',
            'must_change_password' => (int) ($user['must_change_password'] ?? 0) === 1,
            'last_login_at' => $user['last_login_at'] ?? null,
            'created_at' => $user['created_at'] ?? null,
            'updated_at' => $user['updated_at'] ?? null,
        ];
    }

    private function audit(int $userId, string $eventType, array $details = []): void
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'INSERT INTO auth_audit (user_id, event_type, ip_address, user_agent, details)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId,
            $eventType,
            Security::clientIp(),
            Security::userAgent(),
            $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
        ]);
    }
}
