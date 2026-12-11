<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';

function startBdeSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

function createCsrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function verifyCsrfToken(?string $token): bool
{
    return isset($_SESSION['csrf_token'])
        && is_string($token)
        && hash_equals($_SESSION['csrf_token'], $token);
}

function authenticateUser(string $email, string $password, string $expectedRole): bool
{
    $email = strtolower(trim($email));
    $pdo = bdeDatabase();
    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? null;

    $attemptLimit = $pdo->prepare(
        "SELECT COUNT(*) FROM login_attempts
         WHERE was_successful = 0
           AND attempted_at >= CURRENT_TIMESTAMP - INTERVAL 15 MINUTE
           AND (email_used = :email OR ip_address = :ip)"
    );
    $attemptLimit->execute(['email' => $email, 'ip' => $ipAddress]);
    if ((int) $attemptLimit->fetchColumn() >= 8) {
        recordLoginAttempt($pdo, null, $email, $expectedRole, $ipAddress, false);
        return false;
    }

    $statement = $pdo->prepare(
        'SELECT users.id, users.email, users.full_name, users.password_hash, roles.code AS role
         FROM users
         INNER JOIN roles ON roles.id = users.role_id
         WHERE users.email = :email AND users.is_active = 1'
    );
    $statement->execute(['email' => $email]);
    $account = $statement->fetch();
    $allowedRoles = $expectedRole === 'etudiant'
        ? ['etudiant']
        : ['moderateur', 'admin', 'eleve_admin', 'owner'];
    $valid = $account !== false
        && in_array($account['role'], $allowedRoles, true)
        && password_verify($password, $account['password_hash']);

    recordLoginAttempt($pdo, $account === false ? null : (int) $account['id'], $email, $expectedRole, $ipAddress, $valid);
    if (!$valid) {
        return false;
    }

    session_regenerate_id(true);
    $_SESSION['bde_user'] = [
        'id' => (int) $account['id'],
        'email' => $account['email'],
        'name' => $account['full_name'],
        'role' => $account['role'],
    ];
    createCsrfToken();

    return true;
}

function recordLoginAttempt(PDO $pdo, ?int $userId, ?string $email, string $requestedRole, ?string $ipAddress, bool $successful): void
{
    $statement = $pdo->prepare(
        'INSERT INTO login_attempts (user_id, email_used, requested_role, ip_address, was_successful)
         VALUES (:user_id, :email_used, :requested_role, :ip_address, :was_successful)'
    );
    $statement->execute([
        'user_id' => $userId,
        'email_used' => $email === null ? null : substr($email, 0, 190),
        'requested_role' => $requestedRole,
        'ip_address' => $ipAddress,
        'was_successful' => $successful ? 1 : 0,
    ]);
}

function continueAsGuest(): void
{
    session_regenerate_id(true);
    $_SESSION['bde_user'] = [
        'email' => null,
        'name' => 'Invité',
        'role' => 'invite',
    ];
    createCsrfToken();
    try {
        recordLoginAttempt(bdeDatabase(), null, null, 'invite', null, true);
    } catch (PDOException $exception) {
        error_log($exception->getMessage());
    }
}

function currentBdeUser(): ?array
{
    return $_SESSION['bde_user'] ?? null;
}

function requireModerator(): void
{
    $user = currentBdeUser();
    if ($user === null || !in_array($user['role'], ['moderateur', 'admin', 'eleve_admin', 'owner'], true)) {
        http_response_code(403);
        exit('Accès réservé à la modération.');
    }
}

function isBdeOwner(?array $user = null): bool
{
    $user ??= currentBdeUser();
    return $user !== null && $user['role'] === 'owner';
}

function logoutBdeUser(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $cookie = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $cookie['path'], $cookie['domain'], $cookie['secure'], $cookie['httponly']);
    }
    session_destroy();
}