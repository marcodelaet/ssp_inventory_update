<?php

use App\AddressLookupService;
use App\AuthService;
use App\CheckingService;
use App\Database;
use App\ExportService;
use App\GeocodingService;
use App\ImportService;
use App\MatchingService;
use App\NormalizationService;
use App\NotificationService;
use App\RuleEngine;
use App\SearchService;
use App\Security;
use App\UserService;

/**
 * Bootstrap da API — garante resposta JSON mesmo em erros PHP.
 */
ob_start();

require_once __DIR__ . '/../bootstrap.php';

try {
    ssp_require_autoload();
} catch (Throwable $e) {
    ob_clean();
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode([
        'error' => $e->getMessage(),
        'success' => false,
        'hint' => 'Defina APP_ROOT no servidor ou faça deploy de vendor/, config/ e src/ junto com public/.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$config = require ssp_config_path('app.php');
if (!empty($config['memory_limit'])) {
    ini_set('memory_limit', $config['memory_limit']);
}

ini_set('display_errors', '0');
date_default_timezone_set('America/Sao_Paulo');

Security::bootstrap($config);

set_exception_handler(function (\Throwable $e) {
    ob_clean();
    header('Content-Type: application/json; charset=utf-8');
    $code = (int) $e->getCode();
    if ($code < 400 || $code > 599) {
        $code = 500;
    }
    http_response_code($code);
    echo json_encode([
        'error' => $e->getMessage(),
        'success' => false,
    ], JSON_UNESCAPED_UNICODE);
    exit;
});

register_shutdown_function(function () {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        ob_clean();
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
        echo json_encode([
            'error' => $error['message'],
            'file' => basename($error['file']),
            'line' => $error['line'],
            'success' => false,
        ], JSON_UNESCAPED_UNICODE);
    }
});

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    ob_clean();
    http_response_code(204);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
$rawPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$path = normalizeApiPath($rawPath);

$currentUser = null;

try {
    if (!isPublicApiRoute($method, $path, $rawPath)) {
        $auth = new AuthService();
        $currentUser = $auth->currentUser();
        if (!$currentUser) {
            ob_clean();
            http_response_code(401);
            echo json_encode(['error' => 'Não autenticado', 'success' => false], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    if (requiresCsrfValidation($method, $path, $rawPath)) {
        Security::requireCsrfForMutation($method, getJsonInput());
    }

    $m = [];

    $response = match (true) {
        routeIs($path, $rawPath, '/health', $method, 'GET') => handleHealth(),
        routeIs($path, $rawPath, '/auth/csrf', $method, 'GET') => handleAuthCsrf(),
        routeIs($path, $rawPath, '/auth/me', $method, 'GET') => handleAuthMe(),
        routeIs($path, $rawPath, '/auth/login', $method, 'POST') => handleAuthLogin(),
        routeIs($path, $rawPath, '/auth/verify-2fa', $method, 'POST') => handleAuthVerifyTwoFactor(),
        routeIs($path, $rawPath, '/auth/forgot-password', $method, 'POST') => handleAuthForgotPassword(),
        routeIs($path, $rawPath, '/auth/logout', $method, 'POST') => handleAuthLogout(),
        routeIs($path, $rawPath, '/auth/change-password', $method, 'POST') => handleAuthChangePassword($currentUser),
        routeIs($path, $rawPath, '/auth/2fa/setup', $method, 'POST') => handleAuthSetupTotp($currentUser),
        routeIs($path, $rawPath, '/auth/2fa/confirm', $method, 'POST') => handleAuthConfirmTotp($currentUser),
        routeIs($path, $rawPath, '/auth/2fa/disable', $method, 'POST') => handleAuthDisableTotp($currentUser),
        routeIs($path, $rawPath, '/auth/2fa/method', $method, 'POST') => handleAuthUpdateTwoFactorMethod($currentUser),
        routeIs($path, $rawPath, '/auth/notifications/diagnostics', $method, 'GET') => handleAuthNotificationDiagnostics($currentUser),
        routeIs($path, $rawPath, '/users', $method, 'GET') => handleUsersList($currentUser),
        routeIs($path, $rawPath, '/users', $method, 'POST') => handleUsersCreate($currentUser),
        routeMatches($path, $rawPath, '#^/users/(\d+)$#', $m) && $method === 'PUT' => handleUsersUpdate($currentUser, (int) $m[1]),
        routeMatches($path, $rawPath, '#^/users/(\d+)/reset-password$#', $m) && $method === 'POST' => handleUsersResetPassword($currentUser, (int) $m[1]),
        routeIs($path, $rawPath, '/dashboard', $method, 'GET') => handleDashboard(),
        routeIs($path, $rawPath, '/upload', $method, 'POST') => handleUpload(),
        routeIs($path, $rawPath, '/import/approve', $method, 'POST') => handleImportApprove(),
        routeIs($path, $rawPath, '/import/reject', $method, 'POST') => handleImportReject(),
        routeIs($path, $rawPath, '/import/batches', $method, 'GET') => handleImportBatches(),
        routeMatches($path, $rawPath, '#^/import/batches/(\d+)$#', $m) && $method === 'GET' => handleImportBatchDetail((int) $m[1]),
        routeIs($path, $rawPath, '/search', $method, 'GET') => handleSearch(),
        routeIs($path, $rawPath, '/search/networks', $method, 'GET') => handleSearchNetworks(),
        routeIs($path, $rawPath, '/normalize', $method, 'GET') => handleNormalize(),
        routeIs($path, $rawPath, '/match/auto', $method, 'POST') => handleAutoMatch(),
        routeIs($path, $rawPath, '/match/manual', $method, 'POST') => handleManualMatch(),
        routeIs($path, $rawPath, '/match/relink', $method, 'POST') => handleRelink(),
        routeIs($path, $rawPath, '/match/unlink', $method, 'POST') => handleUnlink(),
        routeMatches($path, $rawPath, '#^/match/planning-search#') && $method === 'GET' => handlePlanningSearch(),
        routeIs($path, $rawPath, '/match/learn', $method, 'POST') => handleLearnMapping(),
        routeIs($path, $rawPath, '/match/suggest', $method, 'POST') => handleSuggestCode(),
        routeIs($path, $rawPath, '/match/create-code', $method, 'POST') => handleCreateCode(),
        routeIs($path, $rawPath, '/rules', $method, 'GET') => handleGetRules(),
        routeIs($path, $rawPath, '/rules', $method, 'POST') => handleCreateRule(),
        routeIs($path, $rawPath, '/rules/test', $method, 'POST') => handleTestRule(),
        routeMatches($path, $rawPath, '#^/rules/(\d+)$#', $m) && $method === 'DELETE' => handleDeleteRule((int) $m[1]),
        routeIs($path, $rawPath, '/export', $method, 'POST') => handleExport(),
        routeIs($path, $rawPath, '/export/history', $method, 'GET') => handleExportHistory(),
        routeIs($path, $rawPath, '/screens/unified', $method, 'GET') => handleUnifiedView(),
        routeMatches($path, $rawPath, '#^/screens/(planning|onsign|invian)/(\d+)$#', $m) && $method === 'GET' => handleScreenDetail($m[1], (int) $m[2]),
        routeIs($path, $rawPath, '/checking/screen', $method, 'GET') => handleCheckingScreen(),
        routeIs($path, $rawPath, '/checking/networks', $method, 'GET') => handleCheckingNetworks(),
        routeIs($path, $rawPath, '/checking/address-lookup/cities', $method, 'GET') => handleAddressLookupCities(),
        routeIs($path, $rawPath, '/checking/address-lookup/neighborhoods', $method, 'GET') => handleAddressLookupNeighborhoods(),
        routeIs($path, $rawPath, '/checking/geocode', $method, 'GET') => handleCheckingGeocode(),
        routeIs($path, $rawPath, '/checking/apply', $method, 'POST') => handleCheckingApply(),
        routeIs($path, $rawPath, '/checking/ignore', $method, 'POST') => handleCheckingIgnore(),
        routeIs($path, $rawPath, '/checking/unignore', $method, 'POST') => handleCheckingUnignore(),
        routeIs($path, $rawPath, '/checking/backfill-streets', $method, 'POST') => handleCheckingBackfillStreets(),
        routeIs($path, $rawPath, '/checking', $method, 'GET') => handleCheckingRun(),
        default => ['error' => 'Endpoint não encontrado', 'path' => $path, 'http_code' => 404],
    };

    if (isset($response['error']) && !isset($response['success'])) {
        http_response_code($response['http_code'] ?? 404);
    }

    ob_clean();
    echo json_encode($response, JSON_UNESCAPED_UNICODE);
} catch (\Throwable $e) {
    ob_clean();
    $code = (int) $e->getCode();
    if ($code < 400 || $code > 599) {
        $code = 500;
    }
    http_response_code($code);
    echo json_encode([
        'error' => $e->getMessage(),
        'success' => false,
    ], JSON_UNESCAPED_UNICODE);
}

function canonicalApiRoute(string $path): string
{
    if ($path === '' || $path === false) {
        return '/';
    }

    if (!str_starts_with($path, '/')) {
        $path = '/' . $path;
    }

    if (str_starts_with($path, '/inventario/')) {
        $path = substr($path, strlen('/inventario'));
    }

    if (str_starts_with($path, '/api/')) {
        $path = substr($path, 4);
    } elseif ($path === '/api') {
        $path = '/';
    }

    if ($path === '') {
        return '/';
    }

    if (!str_starts_with($path, '/')) {
        $path = '/' . $path;
    }

    return $path;
}

function normalizeApiPath(string $requestPath): string
{
    if (preg_match('#/inventario/api(/.*)?$#', $requestPath, $matches)) {
        $path = $matches[1] ?? '/';
    } else {
        $path = preg_replace('#^/inventario/api#', '', $requestPath) ?: '/';
    }

    return canonicalApiRoute($path);
}

function pathEndsWithRoute(string $rawPath, string $route): bool
{
    return str_ends_with(rtrim($rawPath, '/'), $route);
}

function routeIs(string $path, string $rawPath, string $route, string $method, string $expectedMethod): bool
{
    if ($method !== $expectedMethod) {
        return false;
    }

    return canonicalApiRoute($path) === $route || ($rawPath !== '' && pathEndsWithRoute($rawPath, $route));
}

function routeMatches(string $path, string $rawPath, string $pattern, ?array &$matches = null): bool
{
    $candidates = array_values(array_unique(array_filter([
        canonicalApiRoute($path),
        canonicalApiRoute($rawPath),
        normalizeApiPath($rawPath),
    ], static fn (string $candidate): bool => $candidate !== '')));

    foreach ($candidates as $candidate) {
        if (preg_match($pattern, $candidate, $found)) {
            $matches = $found;

            return true;
        }
    }

    if ($rawPath !== '' && preg_match('#(/[^?]+)#', $rawPath, $suffixMatch)) {
        $suffix = canonicalApiRoute($suffixMatch[1]);
        if (preg_match($pattern, $suffix, $found)) {
            $matches = $found;

            return true;
        }
    }

    return false;
}

function isPublicApiRoute(string $method, string $path, string $rawPath = ''): bool
{
    $path = canonicalApiRoute($path);

    if (match (true) {
        $method === 'GET' && $path === '/health' => true,
        $method === 'GET' && $path === '/auth/csrf' => true,
        $method === 'GET' && $path === '/auth/me' => true,
        $method === 'POST' && $path === '/auth/login' => true,
        $method === 'POST' && $path === '/auth/verify-2fa' => true,
        $method === 'POST' && $path === '/auth/forgot-password' => true,
        default => false,
    }) {
        return true;
    }

    if ($rawPath === '') {
        return false;
    }

    $suffixes = [
        'GET' => ['/health', '/auth/csrf', '/auth/me'],
        'POST' => ['/auth/login', '/auth/verify-2fa', '/auth/forgot-password'],
    ];

    foreach ($suffixes[$method] ?? [] as $suffix) {
        if (pathEndsWithRoute($rawPath, $suffix)) {
            return true;
        }
    }

    return false;
}

function requiresCsrfValidation(string $method, string $path, string $rawPath = ''): bool
{
    if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        return false;
    }

    if (isPublicAuthMutationRoute($method, $path, $rawPath)) {
        return false;
    }

    return true;
}

function getJsonInput(): array
{
    static $cache = null;
    if ($cache === null) {
        $cache = json_decode(file_get_contents('php://input') ?: '', true) ?? [];
    }

    return $cache;
}

function isPublicAuthMutationRoute(string $method, string $path, string $rawPath = ''): bool
{
    $path = canonicalApiRoute($path);

    if ($method === 'POST' && in_array($path, ['/auth/login', '/auth/verify-2fa', '/auth/forgot-password'], true)) {
        return true;
    }

    if ($rawPath === '' || $method !== 'POST') {
        return false;
    }

    foreach (['/auth/login', '/auth/verify-2fa', '/auth/forgot-password'] as $suffix) {
        if (pathEndsWithRoute($rawPath, $suffix)) {
            return true;
        }
    }

    return false;
}

function requireAdmin(?array $user): void
{
    if (($user['role'] ?? '') !== 'admin') {
        throw new \RuntimeException('Acesso restrito a administradores.', 403);
    }
}

function auditUsername(?array $user): string
{
    return $user['username'] ?? 'user';
}

function handleAuthCsrf(): array
{
    return [
        'success' => true,
        'csrf_token' => Security::csrfToken(),
    ];
}

function handleAuthMe(): array
{
    $auth = new AuthService();
    $user = $auth->currentUser();

    return [
        'success' => true,
        'authenticated' => $user !== null,
        'user' => $user,
        'csrf_token' => Security::csrfToken(),
    ];
}

function handleAuthLogin(): array
{
    $data = getJsonInput();
    $auth = new AuthService();

    return $auth->login(
        (string) ($data['username'] ?? ''),
        (string) ($data['password'] ?? '')
    );
}

function handleAuthVerifyTwoFactor(): array
{
    $data = getJsonInput();
    $auth = new AuthService();

    return $auth->verifyTwoFactor(
        (string) ($data['challenge_token'] ?? ''),
        (string) ($data['code'] ?? ''),
        isset($data['method']) ? (string) $data['method'] : null
    );
}

function handleAuthForgotPassword(): array
{
    $data = getJsonInput();
    $auth = new AuthService();

    return $auth->forgotPassword(
        (string) ($data['identifier'] ?? ''),
        (string) ($data['channel'] ?? 'email')
    );
}

function handleAuthLogout(): array
{
    $auth = new AuthService();
    return $auth->logout();
}

function handleAuthChangePassword(?array $user): array
{
    $data = getJsonInput();
    $auth = new AuthService();

    return $auth->changePassword(
        (int) $user['id'],
        (string) ($data['current_password'] ?? ''),
        (string) ($data['new_password'] ?? '')
    );
}

function handleAuthSetupTotp(?array $user): array
{
    $auth = new AuthService();
    return $auth->setupTotp((int) $user['id']);
}

function handleAuthConfirmTotp(?array $user): array
{
    $data = getJsonInput();
    $auth = new AuthService();

    return $auth->confirmTotp((int) $user['id'], (string) ($data['code'] ?? ''));
}

function handleAuthDisableTotp(?array $user): array
{
    $data = getJsonInput();
    $auth = new AuthService();

    return $auth->disableTotp((int) $user['id'], (string) ($data['current_password'] ?? ''));
}

function handleAuthUpdateTwoFactorMethod(?array $user): array
{
    $data = getJsonInput();
    $auth = new AuthService();

    return $auth->updateTwoFactorMethod(
        (int) $user['id'],
        (string) ($data['method'] ?? 'none'),
        (string) ($data['current_password'] ?? '')
    );
}

function handleAuthNotificationDiagnostics(?array $user): array
{
    requireAdmin($user);

    $service = new NotificationService();
    $diagnostics = $service->diagnostics();

    return [
        'success' => true,
        'diagnostics' => $diagnostics,
        'trial_hints' => [
            'sms' => 'Conta trial só envia templates fixos (sms_2fa, sms_account_alerts, etc.). Senha/código real ficam em storage/logs/notifications.log (twilio:trial_payload). Para SMS personalizado, faça upgrade da conta Twilio.',
            'whatsapp' => 'WhatsApp exige ContentSid (template HX...) da página Try out WhatsApp. Configure twilio.whatsapp_content_sids. Para 2FA use template de autenticação; variável {{1}} recebe o código automaticamente.',
        ],
    ];
}

function handleUsersList(?array $user): array
{
    requireAdmin($user);
    $service = new UserService();
    return $service->listUsers();
}

function handleUsersCreate(?array $user): array
{
    requireAdmin($user);
    $service = new UserService();
    return $service->createUser(getJsonInput(), auditUsername($user));
}

function handleUsersUpdate(?array $user, int $userId): array
{
    requireAdmin($user);
    $service = new UserService();
    return $service->updateUser($userId, getJsonInput(), auditUsername($user));
}

function handleUsersResetPassword(?array $user, int $userId): array
{
    requireAdmin($user);
    $data = getJsonInput();
    $service = new UserService();
    return $service->resetUserPassword($userId, (string) ($data['channel'] ?? 'email'), auditUsername($user));
}

function handleHealth(): array
{
    $sessionPath = session_save_path();

    try {
        Database::getConnection();
        return [
            'success' => true,
            'database' => 'connected',
            'host' => Database::getResolvedHost(),
            'session_path' => $sessionPath,
            'session_writable' => is_writable($sessionPath),
        ];
    } catch (\Throwable $e) {
        return [
            'success' => false,
            'database' => 'error',
            'error' => $e->getMessage(),
            'hint' => 'Execute: php database/test-connection.php',
            'session_path' => $sessionPath,
            'session_writable' => is_writable($sessionPath),
        ];
    }
}

function handleDashboard(): array
{
    try {
        $db = Database::getConnection();
        return [
            'success' => true,
            'planning' => (int) $db->query('SELECT COUNT(*) FROM planning_screens WHERE is_active=1')->fetchColumn(),
            'onsign' => (int) $db->query('SELECT COUNT(*) FROM onsign_screens WHERE is_active=1')->fetchColumn(),
            'invian' => (int) $db->query('SELECT COUNT(*) FROM invian_screens WHERE is_active=1')->fetchColumn(),
            'links' => (int) $db->query('SELECT COUNT(*) FROM screen_links')->fetchColumn(),
            'pending_imports' => (int) $db->query("SELECT COUNT(*) FROM import_batches WHERE status='pending'")->fetchColumn(),
            'recent_logs' => $db->query('SELECT * FROM audit_log ORDER BY created_at DESC LIMIT 10')->fetchAll(),
        ];
    } catch (\Throwable $e) {
        return [
            'success' => false,
            'error' => $e->getMessage(),
            'hint' => 'Verifique a conexão MySQL. Execute: php database/test-connection.php',
        ];
    }
}

function handleUpload(): array
{
    if (empty($_FILES['file'])) {
        return ['error' => 'Nenhum arquivo enviado', 'http_code' => 400, 'success' => false];
    }

    $file = $_FILES['file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['error' => 'Erro no upload: ' . $file['error'], 'http_code' => 400, 'success' => false];
    }

    $config = require ssp_config_path('app.php');
    $uploadDir = $config['upload_path'];
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }

    $filename = date('Ymd_His') . '_' . basename($file['name']);
    $dest = $uploadDir . '/' . $filename;
    move_uploaded_file($file['tmp_name'], $dest);

    $service = new ImportService();
    $result = $service->processUpload($dest, $file['name']);
    $result['success'] = true;
    return $result;
}

function handleImportApprove(): array
{
    global $currentUser;
    $data = getJsonInput();
    $service = new ImportService();
    $result = $service->approveBatch((int) $data['batch_id'], auditUsername($currentUser), $data['notes'] ?? null);
    $result['success'] = true;
    return $result;
}

function handleImportReject(): array
{
    global $currentUser;
    $data = getJsonInput();
    $service = new ImportService();
    $result = $service->rejectBatch((int) $data['batch_id'], auditUsername($currentUser), $data['notes'] ?? null);
    $result['success'] = true;
    return $result;
}

function handleImportBatches(): array
{
    $db = Database::getConnection();
    $status = $_GET['status'] ?? null;
    $sql = 'SELECT * FROM import_batches';
    if ($status) {
        $sql .= ' WHERE status = ' . $db->quote($status);
    }
    $sql .= ' ORDER BY uploaded_at DESC LIMIT 50';
    return ['batches' => $db->query($sql)->fetchAll()];
}

function handleImportBatchDetail(int $id): array
{
    try {
        $service = new ImportService();
        return $service->getBatchDetail($id);
    } catch (\RuntimeException $e) {
        return ['error' => $e->getMessage(), 'http_code' => 404];
    }
}

function handleSearch(): array
{
    $query = $_GET['q'] ?? '';
    $source = $_GET['source'] ?? null;
    $network = $_GET['network'] ?? null;
    if ($source === '') {
        $source = null;
    }
    if ($network === '') {
        $network = null;
    }
    if (strlen($query) < 2) {
        return ['error' => 'Query muito curta', 'http_code' => 400];
    }

    $service = new SearchService();
    return ['results' => $service->search($query, $source, $network)];
}

function handleSearchNetworks(): array
{
    $source = $_GET['source'] ?? null;
    if ($source === '') {
        $source = null;
    }

    $service = new SearchService();
    return ['networks' => $service->getNetworks($source)];
}

function handleNormalize(): array
{
    $service = new NormalizationService();
    return $service->getCrossReferenceReport();
}

function handleAutoMatch(): array
{
    $service = new MatchingService();
    $result = $service->autoMatchAll();
    $result['success'] = true;
    return $result;
}

function handleManualMatch(): array
{
    $data = getJsonInput();
    $service = new MatchingService();

    if (!empty($data['planning_code'])) {
        return $service->manualLinkByCode(
            $data['source'],
            (int) $data['source_id'],
            $data['planning_code'],
            $data['notes'] ?? null
        );
    }

    return $service->manualLink(
        $data['source'],
        (int) $data['source_id'],
        (int) $data['planning_id'],
        $data['notes'] ?? null
    );
}

function handleRelink(): array
{
    $data = getJsonInput();
    $service = new MatchingService();

    if (!empty($data['planning_code'])) {
        return $service->updateLinkByCode(
            (int) $data['link_id'],
            $data['source'],
            $data['planning_code'],
            $data['notes'] ?? null
        );
    }

    return $service->updateLink(
        (int) $data['link_id'],
        $data['source'],
        (int) $data['planning_id'],
        $data['notes'] ?? null
    );
}

function handleUnlink(): array
{
    $data = getJsonInput();
    $service = new MatchingService();
    return $service->removeLink((int) $data['link_id'], $data['source']);
}

function handlePlanningSearch(): array
{
    $query = trim($_GET['q'] ?? '');
    if (strlen($query) < 2) {
        return ['results' => []];
    }

    $service = new MatchingService();
    return ['results' => $service->searchPlanningCodes($query)];
}

function handleLearnMapping(): array
{
    $data = getJsonInput();
    $service = new MatchingService();
    return $service->learnMapping(
        $data['source'],
        $data['source_field'],
        $data['source_pattern'],
        $data['planning_code'],
        $data['pattern_type'] ?? 'exact'
    );
}

function handleSuggestCode(): array
{
    $data = getJsonInput();
    $service = new MatchingService();
    $db = Database::getConnection();
    $table = $data['source'] === 'onsign' ? 'onsign_screens' : 'invian_screens';
    $stmt = $db->prepare("SELECT * FROM $table WHERE id = ?");
    $stmt->execute([(int) $data['source_id']]);
    $record = $stmt->fetch();

    if (!$record) {
        return ['error' => 'Registro não encontrado', 'http_code' => 404];
    }

    return ['suggested_code' => $service->suggestPlanningCode($data['source'], $record)];
}

function handleCreateCode(): array
{
    $data = getJsonInput();
    $service = new MatchingService();
    return $service->createPlanningCode($data['code'], $data['data'] ?? []);
}

function handleGetRules(): array
{
    $db = Database::getConnection();
    return ['rules' => $db->query('SELECT * FROM matching_rules ORDER BY created_at DESC')->fetchAll()];
}

function handleCreateRule(): array
{
    $data = getJsonInput();
    $db = Database::getConnection();
    $stmt = $db->prepare('INSERT INTO matching_rules (name, source_system, formula, description) VALUES (?, ?, ?, ?)');
    $stmt->execute([$data['name'], $data['source_system'], $data['formula'], $data['description'] ?? null]);
    Database::log('create_rule', 'matching_rule', (int) $db->lastInsertId());
    return ['success' => true, 'id' => (int) $db->lastInsertId()];
}

function handleTestRule(): array
{
    $data = getJsonInput();
    $engine = new RuleEngine();
    $db = Database::getConnection();
    $source = $data['source_system'];
    $table = $source === 'onsign' ? 'onsign_screens' : 'invian_screens';
    $records = $db->query("SELECT raw_data FROM $table WHERE is_active = 1 LIMIT 20")->fetchAll();

    $testRecords = array_map(fn ($r) => json_decode($r['raw_data'], true), $records);
    $results = $engine->testRule($data['formula'], $testRecords);

    return ['results' => $results];
}

function handleDeleteRule(int $id): array
{
    $db = Database::getConnection();
    $db->prepare('UPDATE matching_rules SET is_active = 0 WHERE id = ?')->execute([$id]);
    return ['success' => true];
}

function handleExport(): array
{
    $data = getJsonInput();
    $service = new ExportService();
    $result = $service->export($data['ssp'], $data['filters'] ?? null);
    $result['success'] = true;
    return $result;
}

function handleExportHistory(): array
{
    $service = new ExportService();
    return ['exports' => $service->getExportHistory(), 'available' => $service->listAvailable()];
}

function handleUnifiedView(): array
{
    $planningId = (int) ($_GET['planning_id'] ?? 0);
    if (!$planningId) {
        return ['error' => 'planning_id obrigatório', 'http_code' => 400];
    }

    $service = new SearchService();
    $view = $service->getUnifiedView($planningId);
    if (!$view) {
        return ['error' => 'Registro não encontrado', 'http_code' => 404];
    }
    return $view;
}

function handleScreenDetail(string $source, int $id): array
{
    $service = new SearchService();
    $detail = $service->getScreenDetail($source, $id);
    if (!$detail) {
        return ['error' => 'Registro não encontrado', 'http_code' => 404];
    }

    $checking = new CheckingService();
    $detail['checking_suppressions'] = $checking->getSuppressionsForScreen($source, $id);

    return $detail;
}

function handleCheckingIgnore(): array
{
    $data = getJsonInput();
    $source = $data['source'] ?? '';
    $screenId = (int) ($data['screen_id'] ?? 0);
    $checkType = trim($data['check_type'] ?? '');

    if ($source === '' || $screenId <= 0 || $checkType === '') {
        return ['error' => 'source, screen_id e check_type são obrigatórios', 'http_code' => 400];
    }

    $service = new CheckingService();
    $result = $service->ignoreCheck($source, $screenId, $checkType, $data['reason'] ?? null);
    $result['success'] = true;

    return $result;
}

function handleCheckingUnignore(): array
{
    $data = getJsonInput();
    $source = $data['source'] ?? '';
    $screenId = (int) ($data['screen_id'] ?? 0);
    $checkType = trim($data['check_type'] ?? '');

    if ($source === '' || $screenId <= 0 || $checkType === '') {
        return ['error' => 'source, screen_id e check_type são obrigatórios', 'http_code' => 400];
    }

    $service = new CheckingService();
    $result = $service->clearSuppression($source, $screenId, $checkType);
    $result['success'] = true;

    return $result;
}

function handleCheckingBackfillStreets(): array
{
    $data = getJsonInput();
    $source = trim($data['source'] ?? '');
    $limit = max(1, min(20000, (int) ($data['limit'] ?? 5000)));

    $service = new CheckingService();
    $result = $service->backfillEmptyStreets($source !== '' ? $source : null, $limit);
    $result['success'] = true;

    return $result;
}

function handleCheckingRun(): array
{
    $config = require dirname(__DIR__, 2) . '/config/app.php';
    @set_time_limit(180);
    if (!empty($config['memory_limit'])) {
        @ini_set('memory_limit', (string) $config['memory_limit']);
    }

    $types = array_filter(array_map('trim', explode(',', $_GET['types'] ?? '')));
    $service = new CheckingService();
    $result = $service->runChecks([
        'source' => $_GET['source'] ?? 'all',
        'network' => $_GET['network'] ?? null,
        'types' => $types,
        'limit' => (int) ($_GET['limit'] ?? ($config['checking_batch_limit'] ?? 50)),
        'offset' => (int) ($_GET['offset'] ?? 0),
        'geocode_limit' => (int) ($_GET['geocode_limit'] ?? ($config['checking_geocode_limit'] ?? 15)),
    ]);
    $result['success'] = true;
    return $result;
}

function handleCheckingScreen(): array
{
    $source = $_GET['source'] ?? '';
    $screenId = (int) ($_GET['screen_id'] ?? 0);
    if ($source === '' || $screenId <= 0) {
        return ['error' => 'source e screen_id são obrigatórios', 'http_code' => 400];
    }

    $types = array_filter(array_map('trim', explode(',', $_GET['types'] ?? '')));
    $force = filter_var($_GET['force'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $service = new CheckingService();
    $result = $service->runChecksForScreen($source, $screenId, [
        'types' => $types,
        'geocode_limit' => (int) ($_GET['geocode_limit'] ?? 10),
        'force' => $force,
    ]);
    $result['success'] = true;
    return $result;
}

function handleCheckingApply(): array
{
    $data = getJsonInput();
    $service = new CheckingService();
    $result = $service->applyFix(
        $data['source'],
        (int) $data['screen_id'],
        $data['action'],
        $data['payload'] ?? []
    );
    $result['success'] = true;
    return $result;
}

function handleCheckingNetworks(): array
{
    $source = $_GET['source'] ?? null;
    if ($source === '' || $source === 'all') {
        $source = null;
    }
    $service = new CheckingService();
    return ['networks' => $service->getNetworks($source)];
}

function handleAddressLookupCities(): array
{
    $query = trim($_GET['q'] ?? '');
    $state = trim($_GET['state'] ?? '');

    $service = new AddressLookupService();

    return [
        'results' => $service->searchCities($query, $state !== '' ? $state : null),
    ];
}

function handleAddressLookupNeighborhoods(): array
{
    $query = trim($_GET['q'] ?? '');
    $city = trim($_GET['city'] ?? '');
    $state = trim($_GET['state'] ?? '');

    $service = new AddressLookupService();

    return [
        'results' => $service->searchNeighborhoods(
            $query,
            $city !== '' ? $city : null,
            $state !== '' ? $state : null
        ),
    ];
}

function handleCheckingGeocode(): array
{
    $query = trim($_GET['q'] ?? '');
    if ($query === '') {
        return ['error' => 'Parâmetro q é obrigatório', 'http_code' => 400];
    }

    $geocoder = new GeocodingService();
    $result = $geocoder->forwardWithMeta($query, true);
    if (!$result['data']) {
        return [
            'success' => false,
            'error' => $result['error'] ?? 'Endereço não encontrado',
            'http_code' => 404,
        ];
    }

    return [
        'success' => true,
        'latitude' => $result['data']['latitude'],
        'longitude' => $result['data']['longitude'],
        'display_name' => $result['data']['display_name'] ?? null,
        'source' => $result['source'],
    ];
}
