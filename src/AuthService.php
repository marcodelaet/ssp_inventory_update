<?php

namespace App;

use PDO;

class AuthService
{
    private array $config;
    private TotpService $totp;
    private NotificationService $notifications;

    public function __construct()
    {
        $appConfig = require __DIR__ . '/../config/app.php';
        $this->config = $appConfig['auth'] ?? [];
        $this->totp = new TotpService();
        $this->notifications = new NotificationService($this->config['notifications'] ?? []);
    }

    public function csrfToken(): string
    {
        return Security::csrfToken();
    }

    public function currentUser(): ?array
    {
        if (empty($_SESSION['user_id'])) {
            return null;
        }

        $user = $this->findUserById((int) $_SESSION['user_id']);
        if (!$user || !(int) $user['is_active']) {
            $this->logout();
            return null;
        }

        return $this->publicUser($user);
    }

    public function login(string $username, string $password): array
    {
        $username = Security::sanitizeUsername($username);
        if ($username === '' || $password === '') {
            throw new \InvalidArgumentException('Usuário e senha são obrigatórios.', 400);
        }

        $user = $this->findUserByUsername($username);
        if (!$user || !(int) $user['is_active']) {
            $this->registerFailedAttempt(null, $username);
            throw new \RuntimeException('Credenciais inválidas.', 401);
        }

        $this->assertNotLocked($user);

        if (!Security::verifyPassword($password, $user['password_hash'])) {
            $this->registerFailedAttempt((int) $user['id'], $username);
            throw new \RuntimeException('Credenciais inválidas.', 401);
        }

        $this->resetFailedAttempts((int) $user['id']);

        if ($this->requiresTwoFactor($user)) {
            return $this->beginTwoFactorChallenge($user);
        }

        return $this->establishSession($user);
    }

    public function verifyTwoFactor(string $challengeToken, string $code, ?string $method = null): array
    {
        $challenge = $this->findChallenge('login_2fa', $challengeToken);
        if (!$challenge) {
            throw new \RuntimeException('Desafio de verificação inválido ou expirado.');
        }

        $user = $this->findUserById((int) $challenge['user_id']);
        if (!$user || !(int) $user['is_active']) {
            throw new \RuntimeException('Usuário inválido.');
        }

        $method = $method ?: ($user['two_factor_method'] !== 'none' ? $user['two_factor_method'] : 'totp');
        $valid = false;

        if ($method === 'totp' && (int) $user['totp_enabled'] === 1 && !empty($user['totp_secret'])) {
            $valid = $this->totp->verify($user['totp_secret'], $code);
        } elseif (in_array($method, ['sms', 'whatsapp', 'email'], true)) {
            $valid = !empty($challenge['code_hash'])
                && hash_equals($challenge['code_hash'], Security::hashToken($code));
        }

        if (!$valid) {
            throw new \RuntimeException('Código de verificação inválido.');
        }

        $this->markChallengeUsed((int) $challenge['id']);

        return $this->establishSession($user);
    }

    public function logout(): array
    {
        $userId = $_SESSION['user_id'] ?? null;
        if ($userId) {
            $this->audit((int) $userId, 'logout');
        }

        Security::destroySession();

        return ['success' => true];
    }

    public function forgotPassword(string $identifier, string $channel): array
    {
        $channel = Security::sanitizeString($channel, 20);
        if (!in_array($channel, ['email', 'sms', 'whatsapp'], true)) {
            throw new \InvalidArgumentException('Canal inválido.');
        }

        $user = $this->findUserByIdentifier($identifier);
        if (!$user) {
            return [
                'success' => true,
                'message' => 'Se o cadastro existir, a nova senha será enviada pelo canal escolhido.',
            ];
        }

        $recipient = $this->resolveRecipient($user, $channel);
        if ($recipient === null) {
            throw new \RuntimeException('Este usuário não possui contato cadastrado para o canal selecionado.');
        }

        $newPassword = Security::generateTemporaryPassword();
        $this->updatePassword((int) $user['id'], $newPassword, true);
        $this->notifications->sendPasswordReset($channel, $recipient, $newPassword, $user['username']);
        $this->audit((int) $user['id'], 'password_reset_requested', ['channel' => $channel]);

        return [
            'success' => true,
            'message' => 'Se o cadastro existir, a nova senha será enviada pelo canal escolhido.',
        ];
    }

    public function changePassword(int $userId, string $currentPassword, string $newPassword): array
    {
        $user = $this->findUserById($userId);
        if (!$user) {
            throw new \RuntimeException('Usuário não encontrado.');
        }

        if (!Security::verifyPassword($currentPassword, $user['password_hash'])) {
            throw new \RuntimeException('Senha atual incorreta.');
        }

        Security::validatePasswordStrength($newPassword, (int) ($this->config['password_min_length'] ?? 10));
        $this->updatePassword($userId, $newPassword, false);
        $this->audit($userId, 'password_changed');

        return ['success' => true, 'message' => 'Senha alterada com sucesso.'];
    }

    public function setupTotp(int $userId): array
    {
        $user = $this->findUserById($userId);
        if (!$user) {
            throw new \RuntimeException('Usuário não encontrado.');
        }

        $secret = $this->totp->generateSecret();
        $_SESSION['pending_totp_secret'] = $secret;

        $provisioningUri = $this->totp->getProvisioningUri($secret, $user['username']);

        return [
            'success' => true,
            'secret' => $secret,
            'provisioning_uri' => $provisioningUri,
            'qr_data_url' => QrCodeRenderer::toDataUri($provisioningUri),
        ];
    }

    public function confirmTotp(int $userId, string $code): array
    {
        $secret = $_SESSION['pending_totp_secret'] ?? null;
        if (!$secret || !$this->totp->verify($secret, $code)) {
            throw new \RuntimeException('Código do autenticador inválido.');
        }

        $db = Database::getConnection();
        $stmt = $db->prepare(
            'UPDATE users SET totp_secret = ?, totp_enabled = 1, two_factor_method = ?, updated_at = NOW() WHERE id = ?'
        );
        $stmt->execute([$secret, 'totp', $userId]);
        unset($_SESSION['pending_totp_secret']);
        $this->audit($userId, 'totp_enabled');

        return ['success' => true, 'message' => 'Autenticador configurado com sucesso.'];
    }

    public function disableTotp(int $userId, string $currentPassword): array
    {
        $user = $this->findUserById($userId);
        if (!$user || !Security::verifyPassword($currentPassword, $user['password_hash'])) {
            throw new \RuntimeException('Senha atual incorreta.');
        }

        $db = Database::getConnection();
        $stmt = $db->prepare(
            'UPDATE users SET totp_secret = NULL, totp_enabled = 0, two_factor_method = ?, updated_at = NOW() WHERE id = ?'
        );
        $stmt->execute(['none', $userId]);
        $this->audit($userId, 'totp_disabled');

        return ['success' => true, 'message' => 'Autenticador removido.'];
    }

    public function updateTwoFactorMethod(int $userId, string $method, string $currentPassword): array
    {
        if (!in_array($method, ['none', 'totp', 'sms', 'whatsapp', 'email'], true)) {
            throw new \InvalidArgumentException('Método 2FA inválido.');
        }

        $user = $this->findUserById($userId);
        if (!$user || !Security::verifyPassword($currentPassword, $user['password_hash'])) {
            throw new \RuntimeException('Senha atual incorreta.');
        }

        if ($method === 'totp' && (int) $user['totp_enabled'] !== 1) {
            throw new \RuntimeException('Configure o autenticador antes de ativar este método.');
        }

        if (in_array($method, ['sms', 'whatsapp', 'email'], true) && $this->resolveRecipient($user, $method) === null) {
            throw new \RuntimeException('Cadastre o contato necessário antes de usar este método.');
        }

        $db = Database::getConnection();
        $stmt = $db->prepare('UPDATE users SET two_factor_method = ?, updated_at = NOW() WHERE id = ?');
        $stmt->execute([$method, $userId]);
        $this->audit($userId, 'two_factor_method_updated', ['method' => $method]);

        return ['success' => true, 'message' => 'Método de verificação atualizado.'];
    }

    public function usernameForAudit(): string
    {
        return $_SESSION['username'] ?? 'user';
    }

    private function establishSession(array $user): array
    {
        session_regenerate_id(true);

        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['_created_at'] = time();
        $_SESSION['_last_activity'] = time();
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));

        Security::syncSessionCookie();

        $db = Database::getConnection();
        $stmt = $db->prepare('UPDATE users SET last_login_at = NOW(), failed_login_attempts = 0, locked_until = NULL WHERE id = ?');
        $stmt->execute([(int) $user['id']]);

        $this->audit((int) $user['id'], 'login_success');

        $public = $this->publicUser($user);

        return [
            'success' => true,
            'user' => $public,
            'csrf_token' => Security::csrfToken(),
            'must_change_password' => (int) $user['must_change_password'] === 1,
        ];
    }

    private function beginTwoFactorChallenge(array $user): array
    {
        $token = Security::generateToken();
        $method = $user['two_factor_method'] !== 'none' ? $user['two_factor_method'] : 'totp';
        $codeHash = null;

        if (in_array($method, ['sms', 'whatsapp', 'email'], true)) {
            $recipient = $this->resolveRecipient($user, $method);
            if ($recipient === null) {
                throw new \RuntimeException('Contato para verificação em dois fatores não cadastrado.');
            }

            $code = Security::generateNumericCode(6);
            $codeHash = Security::hashToken($code);
            $this->notifications->sendTwoFactorCode($method, $recipient, $code, $user['username']);
        }

        $this->createChallenge((int) $user['id'], 'login_2fa', $token, $codeHash, $method);

        return [
            'success' => true,
            'requires_2fa' => true,
            'challenge_token' => $token,
            'method' => $method,
            'csrf_token' => Security::csrfToken(),
        ];
    }

    private function requiresTwoFactor(array $user): bool
    {
        if ((int) $user['totp_enabled'] === 1) {
            return true;
        }

        return in_array($user['two_factor_method'], ['sms', 'whatsapp', 'email'], true);
    }

    private function publicUser(array $user): array
    {
        return [
            'id' => (int) $user['id'],
            'username' => $user['username'],
            'email' => $user['email'],
            'phone' => $user['phone'],
            'role' => $user['role'],
            'totp_enabled' => (int) $user['totp_enabled'] === 1,
            'two_factor_method' => $user['two_factor_method'],
            'must_change_password' => (int) $user['must_change_password'] === 1,
        ];
    }

    private function findUserById(int $id): ?array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);

        return $stmt->fetch() ?: null;
    }

    private function findUserByUsername(string $username): ?array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);

        return $stmt->fetch() ?: null;
    }

    private function findUserByIdentifier(string $identifier): ?array
    {
        $identifier = trim($identifier);
        $email = Security::sanitizeEmail($identifier);
        $phone = Security::sanitizePhone($identifier);
        $username = Security::sanitizeUsername($identifier);

        $db = Database::getConnection();
        $stmt = $db->prepare(
            'SELECT * FROM users WHERE username = ? OR email = ? OR phone = ? LIMIT 1'
        );
        $stmt->execute([$username, $email, $phone]);

        return $stmt->fetch() ?: null;
    }

    private function resolveRecipient(array $user, string $channel): ?string
    {
        return match ($channel) {
            'email' => $user['email'] ?? null,
            'sms', 'whatsapp' => $user['phone'] ?? null,
            default => null,
        };
    }

    private function updatePassword(int $userId, string $password, bool $mustChange): void
    {
        Security::validatePasswordStrength($password, (int) ($this->config['password_min_length'] ?? 10));
        $hash = Security::hashPassword($password);

        $db = Database::getConnection();
        $stmt = $db->prepare(
            'UPDATE users SET password_hash = ?, must_change_password = ?, updated_at = NOW() WHERE id = ?'
        );
        $stmt->execute([$hash, $mustChange ? 1 : 0, $userId]);
    }

    private function registerFailedAttempt(?int $userId, string $username): void
    {
        $this->audit($userId, 'login_failed', ['username' => $username]);

        if ($userId === null) {
            return;
        }

        $maxAttempts = (int) ($this->config['max_login_attempts'] ?? 5);
        $lockMinutes = (int) ($this->config['lockout_minutes'] ?? 15);

        $db = Database::getConnection();
        $stmt = $db->prepare(
            'UPDATE users
             SET failed_login_attempts = failed_login_attempts + 1,
                 locked_until = CASE
                     WHEN failed_login_attempts + 1 >= ? THEN DATE_ADD(NOW(), INTERVAL ? MINUTE)
                     ELSE locked_until
                 END
             WHERE id = ?'
        );
        $stmt->execute([$maxAttempts, $lockMinutes, $userId]);
    }

    private function resetFailedAttempts(int $userId): void
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE id = ?'
        );
        $stmt->execute([$userId]);
    }

    private function assertNotLocked(array $user): void
    {
        if (empty($user['locked_until'])) {
            return;
        }

        if (strtotime((string) $user['locked_until']) > time()) {
            throw new \RuntimeException('Conta temporariamente bloqueada por tentativas inválidas. Tente novamente mais tarde.');
        }
    }

    private function createChallenge(
        int $userId,
        string $type,
        string $token,
        ?string $codeHash,
        ?string $channel
    ): void {
        $ttl = (int) ($this->config['two_factor_code_ttl'] ?? 300);
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'INSERT INTO auth_challenges (user_id, challenge_type, token_hash, code_hash, delivery_channel, expires_at, ip_address)
             VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), ?)'
        );
        $stmt->execute([
            $userId,
            $type,
            Security::hashToken($token),
            $codeHash,
            $channel,
            $ttl,
            Security::clientIp(),
        ]);
    }

    private function findChallenge(string $type, string $token): ?array
    {
        $db = Database::getConnection();
        $stmt = $db->prepare(
            'SELECT * FROM auth_challenges
             WHERE challenge_type = ?
               AND token_hash = ?
               AND used_at IS NULL
               AND expires_at > NOW()
             ORDER BY id DESC
             LIMIT 1'
        );
        $stmt->execute([$type, Security::hashToken($token)]);

        return $stmt->fetch() ?: null;
    }

    private function markChallengeUsed(int $challengeId): void
    {
        $db = Database::getConnection();
        $stmt = $db->prepare('UPDATE auth_challenges SET used_at = NOW() WHERE id = ?');
        $stmt->execute([$challengeId]);
    }

    private function audit(?int $userId, string $eventType, array $details = []): void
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
