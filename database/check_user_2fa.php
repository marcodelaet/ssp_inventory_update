<?php

/**
 * Verifica e (opcionalmente) remove 2FA de um usuário.
 *
 * Uso:
 *   php database/check_user_2fa.php marcodelaet
 *   php database/check_user_2fa.php marcodelaet --fix
 */

require_once __DIR__ . '/../public/bootstrap.php';

try {
    ssp_require_autoload();
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}

use App\Database;
use App\Security;

$username = Security::sanitizeUsername($argv[1] ?? '');
$fix = in_array('--fix', $argv, true);

if ($username === '') {
    fwrite(STDERR, "Uso: php database/check_user_2fa.php <usuario> [--fix]\n");
    exit(1);
}

$db = Database::getConnection();
$stmt = $db->prepare(
    'SELECT id, username, email, is_active, totp_enabled, totp_secret, two_factor_method,
            failed_login_attempts, locked_until, must_change_password, last_login_at
     FROM users WHERE username = ? LIMIT 1'
);
$stmt->execute([$username]);
$user = $stmt->fetch();

if (!$user) {
    fwrite(STDERR, "Usuário '{$username}' não encontrado.\n");
    exit(1);
}

echo "=== Usuário: {$user['username']} (id {$user['id']}) ===\n\n";
echo 'Ativo:              ' . ((int) $user['is_active'] === 1 ? 'sim' : 'NAO') . "\n";
echo 'totp_enabled:       ' . $user['totp_enabled'] . "\n";
echo 'totp_secret:        ' . ($user['totp_secret'] ? 'definido' : 'NULL') . "\n";
echo 'two_factor_method:  ' . $user['two_factor_method'] . "\n";
echo 'Conta bloqueada:    ' . ($user['locked_until'] ? $user['locked_until'] : 'nao') . "\n";
echo 'Tentativas falhas:  ' . $user['failed_login_attempts'] . "\n";
echo 'Trocar senha:       ' . ((int) $user['must_change_password'] === 1 ? 'sim' : 'nao') . "\n";
echo 'Último login:       ' . ($user['last_login_at'] ?: 'nunca') . "\n";

$requires2fa = ((int) $user['totp_enabled'] === 1)
    || in_array($user['two_factor_method'], ['sms', 'whatsapp', 'email', 'totp'], true);

echo "\n2FA exigido no login: " . ($requires2fa ? 'SIM' : 'NAO') . "\n";

$challengeStmt = $db->prepare(
    "SELECT COUNT(*) FROM auth_challenges
     WHERE user_id = ? AND challenge_type = 'login_2fa' AND used_at IS NULL AND expires_at > NOW()"
);
$challengeStmt->execute([(int) $user['id']]);
$pendingChallenges = (int) $challengeStmt->fetchColumn();
echo "Desafios 2FA pendentes: {$pendingChallenges}\n";

$ok = ((int) $user['totp_enabled'] === 0)
    && $user['totp_secret'] === null
    && $user['two_factor_method'] === 'none';

echo "\nEstado esperado para login sem 2FA:\n";
echo "  totp_enabled = 0\n";
echo "  totp_secret = NULL\n";
echo "  two_factor_method = 'none'\n";
echo 'Resultado: ' . ($ok ? 'OK' : 'INCOMPLETO — ajuste necessário') . "\n";

if (!$fix) {
    if (!$ok) {
        echo "\nPara corrigir automaticamente:\n";
        echo "  php database/check_user_2fa.php {$username} --fix\n";
    }
    exit($ok ? 0 : 2);
}

$db->beginTransaction();

$update = $db->prepare(
    "UPDATE users
     SET totp_enabled = 0,
         totp_secret = NULL,
         two_factor_method = 'none',
         failed_login_attempts = 0,
         locked_until = NULL,
         updated_at = NOW()
     WHERE id = ?"
);
$update->execute([(int) $user['id']]);

$clear = $db->prepare(
    "DELETE FROM auth_challenges
     WHERE user_id = ? AND challenge_type = 'login_2fa' AND used_at IS NULL"
);
$clear->execute([(int) $user['id']]);

$db->commit();

echo "\n2FA removido e bloqueios/desafios pendentes limpos.\n";
echo "Peça ao usuário para limpar cookies do site e tentar login novamente.\n";
