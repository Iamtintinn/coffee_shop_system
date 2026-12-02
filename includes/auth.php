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

function currentRole(): string
{
    return isset($_SESSION['role']) && is_string($_SESSION['role']) ? $_SESSION['role'] : '';
}

function roleAllowedModules(string $role): array
{
    $allModules = [
        'dashboard', 'pos', 'kitchen', 'products', 'inventory', 'orders',
        'customers', 'discounts', 'reports', 'users', 'profile', 'qr_menu', 'settings',
    ];

    $cashierModules = [
        'dashboard', 'pos', 'kitchen', 'products', 'inventory',
        'customers', 'discounts', 'qr_menu', 'settings', 'profile',
    ];

    $cookModules = [
        'dashboard', 'kitchen', 'settings', 'profile',
    ];

    switch ($role) {
        case 'admin':
        case 'manager':
            return $allModules;
        case 'cashier':
            return $cashierModules;
        case 'cook':
            return $cookModules;
        default:
            return ['dashboard', 'profile'];
    }
}

function userCanAccessModule(string $module): bool
{
    return in_array($module, roleAllowedModules(currentRole()), true);
}

function appModuleFromScript(?string $script): ?string
{
    $script = str_replace('\\', '/', (string) $script);
    $file = basename($script);
    $dir = basename(dirname($script));

    switch ($dir) {
        case 'dashboard':
            return 'dashboard';
        case 'pos':
            return $file === 'kitchen_queue.php' ? 'kitchen' : 'pos';
        case 'products':
            return 'products';
        case 'inventory':
            return 'inventory';
        case 'orders':
            return 'orders';
        case 'customers':
            return 'customers';
        case 'discounts':
            return 'discounts';
        case 'reports':
            return 'reports';
        case 'users':
            return $file === 'profile.php' ? 'profile' : 'users';
        case 'settings':
            return $file === 'profile.php' ? 'profile' : 'settings';
        case 'qr_menu':
            return 'qr_menu';
        default:
            return null;
    }
}

function renderAccessDenied(string $message = 'You do not have permission to access this page.'): void
{
    if (session_status() === PHP_SESSION_NONE) {
        require_once __DIR__ . '/../config/session.php';
    }
    if (!defined('APP_NAME') || !defined('BASE_URL')) {
        require_once __DIR__ . '/../config/constants.php';
    }

    http_response_code(403);
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, private');

    $safeMessage = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
    $brand = htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8');
    $baseUrl = htmlspecialchars(rtrim(BASE_URL, '/'), ENT_QUOTES, 'UTF-8');
    $year = date('Y');

    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<title>' . $brand . ' | Access denied</title>'
        . '<link rel="preconnect" href="https://fonts.googleapis.com">'
        . '<link href="https://fonts.googleapis.com/css2?family=Outfit:wght@600;700;800&family=Plus+Jakarta+Sans:wght@400;600;700&display=swap" rel="stylesheet">'
        . '<style>'
        . '*{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
        . 'padding:24px;background:radial-gradient(circle at 12% 8%,rgba(255,255,255,.6),transparent 26%),'
        . 'radial-gradient(circle at 92% 16%,rgba(169,107,67,.1),transparent 24%),#f6efe5;'
        . 'color:#5d493a;font-family:"Plus Jakarta Sans",sans-serif;-webkit-font-smoothing:antialiased}'
        . '.card{width:100%;max-width:460px;padding:40px 32px;border:1px solid rgba(83,54,33,.12);border-radius:24px;'
        . 'background:#fffdf9;box-shadow:0 24px 60px -34px rgba(55,35,22,.42);text-align:center}'
        . '.mark{width:64px;height:64px;margin:0 auto 20px;padding:3px;border-radius:50%;background:#fff;'
        . 'box-shadow:0 8px 20px -12px rgba(82,52,31,.6)}.mark img{width:100%;height:100%}'
        . '.kicker{color:#6d432a;font-size:10px;font-weight:800;letter-spacing:.18em;text-transform:uppercase}'
        . 'h1{margin:10px 0 0;color:#2f2118;font-family:"Outfit",sans-serif;font-size:28px;font-weight:800;letter-spacing:-.03em}'
        . 'p{margin:14px auto 0;max-width:34ch;font-size:14px;line-height:1.7;color:#8c7867}'
        . '.actions{margin-top:26px;display:flex;gap:10px;justify-content:center;flex-wrap:wrap}'
        . '.btn{display:inline-flex;align-items:center;justify-content:center;padding:12px 22px;border:1px solid transparent;'
        . 'border-radius:999px;font-size:13.5px;font-weight:800;text-decoration:none;transition:transform .18s ease,background .2s ease}'
        . '.btn-primary{background:linear-gradient(135deg,#6d432a,#a96b43);color:#fff8ec;box-shadow:0 12px 24px -14px rgba(82,52,31,.7)}'
        . '.btn-primary:hover{transform:translateY(-1px)}'
        . '.btn-ghost{background:transparent;border-color:rgba(83,54,33,.2);color:#2f2118}'
        . '.btn-ghost:hover{background:#faf4eb;border-color:#a96b43}'
        . 'footer{margin-top:30px;font-size:11px;color:#a08d7a}'
        . '</style></head><body><main class="card">'
        . '<div class="mark"><img src="' . $baseUrl . '/assets/images/brew-bean-logo.svg" alt=""></div>'
        . '<span class="kicker">' . $brand . '</span>'
        . '<h1>Access denied</h1>'
        . '<p>' . $safeMessage . '</p>'
        . '<div class="actions">'
        . '<a class="btn btn-primary" href="' . $baseUrl . '/modules/dashboard/dashboard.php">Back to dashboard</a>'
        . '<a class="btn btn-ghost" href="' . $baseUrl . '/modules/authentication/logout.php">Sign out</a>'
        . '</div>'
        . '<footer>&copy; ' . $year . ' ' . $brand . '</footer>'
        . '</main></body></html>';

    exit;
}

function requireModuleAccess(?string $module = null): void
{
    requireLogin();

    if ($module === null) {
        $module = appModuleFromScript($_SERVER['PHP_SELF'] ?? null);
    }

    if ($module !== null && !userCanAccessModule($module)) {
        renderAccessDenied('Your role does not have access to this module. Please contact an administrator if you believe this is a mistake.');
    }
}
