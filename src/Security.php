<?php

namespace App;

class Security
{
    private static bool $bootstrapped = false;

    public static function bootstrap(array $config): void
    {
        if (self::$bootstrapped) {
            return;
        }

        self::$bootstrapped = true;
        self::applySecurityHeaders();
        self::startSession($config['auth'] ?? []);
    }

    public static function applySecurityHeaders(): void
    {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    }

    public static function startSession(array $authConfig): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            self::touchSession($authConfig);

            return;
        }

        $sessionName = $authConfig['session_name'] ?? 'SSPSESSID';
        $lifetime = (int) ($authConfig['session_lifetime'] ?? 3600);
        $cookiePath = self::sessionCookiePath($authConfig);
        $savePath = self::sessionSavePath();

        session_name($sessionName);
        session_save_path($savePath);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => $cookiePath,
            'secure' => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');

        session_start();

        if (self::sessionExpired($lifetime)) {
            self::destroySession();
            session_name($sessionName);
            session_save_path($savePath);
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => $cookiePath,
                'secure' => self::isHttps(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();
        }

        self::initializeSessionState($lifetime);
    }

    private static function touchSession(array $authConfig): void
    {
        $lifetime = (int) ($authConfig['session_lifetime'] ?? 3600);
        if (self::sessionExpired($lifetime)) {
            self::destroySession();
            self::startSession($authConfig);

            return;
        }

        self::initializeSessionState($lifetime);
    }

    public static function syncSessionCookie(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $params = session_get_cookie_params();
        setcookie(session_name(), session_id(), [
            'expires' => 0,
            'path' => $params['path'] ?: '/',
            'domain' => $params['domain'],
            'secure' => (bool) $params['secure'],
            'httponly' => (bool) $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    private static function initializeSessionState(int $lifetime): void
    {
        $now = time();
        if (!isset($_SESSION['_created_at'])) {
            $_SESSION['_created_at'] = $now;
        }

        $_SESSION['_last_activity'] = $now;

        if (empty($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }
    }

    private static function sessionExpired(int $lifetime): bool
    {
        if ($lifetime <= 0 || empty($_SESSION)) {
            return false;
        }

        $lastActivity = (int) ($_SESSION['_last_activity'] ?? $_SESSION['_created_at'] ?? 0);
        if ($lastActivity <= 0) {
            return false;
        }

        return (time() - $lastActivity) > $lifetime;
    }

    private static function sessionSavePath(): string
    {
        if (function_exists('ssp_storage_path')) {
            $savePath = ssp_storage_path('sessions');
        } else {
            $savePath = dirname(__DIR__) . '/storage/sessions';
        }

        if (!is_dir($savePath)) {
            mkdir($savePath, 0755, true);
        }

        return $savePath;
    }

    private static function sessionCookiePath(array $authConfig = []): string
    {
        $configured = $authConfig['session_cookie_path'] ?? getenv('SESSION_COOKIE_PATH');
        if (is_string($configured) && $configured !== '') {
            return self::normalizeCookiePath($configured);
        }

        $uri = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '';
        if (str_contains($uri, '/inventario/') || rtrim($uri, '/') === '/inventario') {
            return '/inventario/';
        }

        $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        if (preg_match('#^(.*)/inventario/api/index\.php$#', $script, $matches)) {
            $base = rtrim($matches[1], '/');

            return ($base === '' ? '' : $base) . '/inventario/';
        }

        $directory = str_replace('\\', '/', dirname($script));
        $directory = rtrim($directory, '/');

        return ($directory === '' || $directory === '.') ? '/' : $directory . '/';
    }

    private static function normalizeCookiePath(string $path): string
    {
        if ($path === '/') {
            return '/';
        }

        return rtrim($path, '/') . '/';
    }

    public static function destroySession(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public static function csrfToken(): string
    {
        return (string) ($_SESSION['_csrf_token'] ?? '');
    }

    public static function validateCsrf(?string $token): void
    {
        $expected = self::csrfToken();
        if ($expected === '' || $token === null || $token === '') {
            throw new \RuntimeException('Token CSRF ausente.', 403);
        }

        if (!hash_equals($expected, $token)) {
            throw new \RuntimeException('Token CSRF inválido.', 403);
        }
    }

    public static function requireCsrfForMutation(string $method, ?array $jsonInput = null): void
    {
        if (!in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return;
        }

        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        if (!is_string($token) || $token === '') {
            $token = is_array($jsonInput) ? ($jsonInput['csrf_token'] ?? null) : null;
        }

        self::validateCsrf(is_string($token) ? $token : null);
    }

    public static function clientIp(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        return is_string($ip) ? substr($ip, 0, 45) : '0.0.0.0';
    }

    public static function userAgent(): ?string
    {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
        return is_string($ua) ? substr($ua, 0, 500) : null;
    }

    public static function sanitizeString(?string $value, int $maxLength = 255): string
    {
        $value = trim((string) $value);
        $value = strip_tags($value);
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '';

        return mb_substr($value, 0, $maxLength);
    }

    public static function sanitizeEmail(?string $email): ?string
    {
        $email = self::sanitizeString($email, 255);
        if ($email === '') {
            return null;
        }

        $filtered = filter_var($email, FILTER_VALIDATE_EMAIL);

        return is_string($filtered) ? strtolower($filtered) : null;
    }

    public static function sanitizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if ($digits === '') {
            return null;
        }

        return mb_substr($digits, 0, 20);
    }

    public static function sanitizeUsername(?string $username): string
    {
        $username = self::sanitizeString($username, 50);
        $username = preg_replace('/[^a-zA-Z0-9._-]/', '', $username) ?? '';

        return strtolower($username);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function generateToken(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public static function generateNumericCode(int $length = 6): string
    {
        $max = (10 ** $length) - 1;
        $number = random_int(0, $max);

        return str_pad((string) $number, $length, '0', STR_PAD_LEFT);
    }

    public static function generateTemporaryPassword(int $length = 8): string
    {
        if ($length < 4) {
            throw new \InvalidArgumentException('Senha temporária deve ter pelo menos 4 caracteres.');
        }

        $lowercase = 'abcdefghjkmnpqrstuvwxyz';
        $uppercase = 'ABCDEFGHJKMNPQRSTUVWXYZ';
        $digits = '23456789';
        $special = '!@#$%&*';

        $password = [
            $lowercase[random_int(0, strlen($lowercase) - 1)],
            $uppercase[random_int(0, strlen($uppercase) - 1)],
            $digits[random_int(0, strlen($digits) - 1)],
            $special[random_int(0, strlen($special) - 1)],
        ];

        $all = $lowercase . $uppercase . $digits . $special;
        for ($i = 4; $i < $length; $i++) {
            $password[] = $all[random_int(0, strlen($all) - 1)];
        }

        for ($i = count($password) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$password[$i], $password[$j]] = [$password[$j], $password[$i]];
        }

        return implode('', $password);
    }

    public static function generatePassword(int $length = 14): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789!@#$%&*';
        $password = '';
        $max = strlen($alphabet) - 1;

        for ($i = 0; $i < $length; $i++) {
            $password .= $alphabet[random_int(0, $max)];
        }

        return $password;
    }

    public static function validatePasswordStrength(string $password, int $minLength = 10): void
    {
        if (mb_strlen($password) < $minLength) {
            throw new \InvalidArgumentException("A senha deve ter pelo menos {$minLength} caracteres.");
        }

        if (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/\d/', $password)) {
            throw new \InvalidArgumentException('A senha deve conter letras maiúsculas, minúsculas e números.');
        }
    }

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function passwordNeedsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_DEFAULT);
    }

    private static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }

        return (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    }
}
