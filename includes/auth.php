<?php
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/security.php';

function isLoggedIn(): bool
{
    return isset($_SESSION['user_id']);
}

function requirePasswordChangeComplete(): void
{
    if (isLoggedIn() && !empty($_SESSION['must_change_password'])) {
        $current = basename((string) ($_SERVER['PHP_SELF'] ?? ''));
        if ($current !== 'change_password.php') {
            header('Location: ' . BASE_URL . '/modules/authentication/change_password.php');
            exit;
        }
    }
}

function requireLogin(): void
{
    if (!isLoggedIn()) {
        header('Location: ' . BASE_URL . '/modules/authentication/login.php');
        exit;
    }
    global $pdo;
    touchUserSession($pdo);
    if (!isLoggedIn()) {
        header('Location: ' . BASE_URL . '/modules/authentication/login.php');
        exit;
    }
    requirePasswordChangeComplete();
}

function login(string $username, string $password): array
{
    global $pdo;

    $stmt = $pdo->prepare('SELECT * FROM users WHERE username = :username OR email = :email LIMIT 1');
    $stmt->execute(['username' => $username, 'email' => $username]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password'])) {
        logActivity($pdo, isset($user['user_id']) ? (int) $user['user_id'] : null, 'login_failed', 'Failed login attempt for "' . substr($username, 0, 100) . '".', 'failed');
        return ['success' => false, 'message' => 'Invalid username or password'];
    }

    if ($user['status'] !== 'active') {
        logActivity($pdo, (int) $user['user_id'], 'login_failed', 'Login blocked for inactive account.', 'failed');
        return ['success' => false, 'message' => 'Your account has been deactivated'];
    }

    session_regenerate_id(true);
    ensureSessionToken();
    $_SESSION['user_id'] = $user['user_id'];
    $_SESSION['username'] = $user['username'];
    $_SESSION['full_name'] = $user['full_name'];
    $_SESSION['role'] = $user['role'];
    $_SESSION['profile_image'] = $user['profile_image'] ?? null;
    $_SESSION['must_change_password'] = !empty($user['must_change_password']) ? 1 : 0;

    try {
        $updateLogin = $pdo->prepare('UPDATE users SET last_login = CURRENT_TIMESTAMP WHERE user_id = ?');
        $updateLogin->execute([$user['user_id']]);
    } catch (Throwable $e) {
        // last_login is optional; do not block authentication
    }

    registerUserSession($pdo, (int) $user['user_id']);
    logActivity($pdo, (int) $user['user_id'], 'login_success', 'Successful login.');

    return ['success' => true, 'message' => 'Login successful', 'must_change_password' => !empty($user['must_change_password'])];
}

function logout(): void
{
    global $pdo;
    $uid = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
    $sid = session_id();
    if ($uid && isset($pdo)) {
        try {
            logActivity($pdo, $uid, 'logout', 'User logged out.');
            revokeUserSession($pdo, $uid, $sid, $sid);
        } catch (Throwable $e) {
            error_log('logout tracking error: ' . $e->getMessage());
        }
    }
    forceLocalLogout(true);
}

function hasRole(string $role): bool
{
    return isset($_SESSION['role']) && $_SESSION['role'] === $role;
}
