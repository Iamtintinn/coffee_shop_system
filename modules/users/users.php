<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

if (!hasRole('admin')) {
    setMessage('You do not have permission to access User Management.');
    redirect(BASE_URL . '/modules/dashboard/dashboard.php');
}

function setUserNotice(string $message, string $type = 'success'): void
{
    $_SESSION['user_notice'] = ['message' => $message, 'type' => $type];
}

function pullUserNotice(): ?array
{
    if (!isset($_SESSION['user_notice'])) {
        return null;
    }

    $notice = $_SESSION['user_notice'];
    unset($_SESSION['user_notice']);

    if (!is_array($notice) || !isset($notice['message'])) {
        return ['message' => (string) $notice, 'type' => 'success'];
    }

    return [
        'message' => (string) $notice['message'],
        'type' => ($notice['type'] ?? 'success') === 'error' ? 'error' : 'success',
    ];
}

function userCsrfToken(): string
{
    if (empty($_SESSION['user_csrf_token'])) {
        $_SESSION['user_csrf_token'] = bin2hex(random_bytes(32));
    }

    return (string) $_SESSION['user_csrf_token'];
}

function userCsrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(userCsrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyUserCsrf(string $token): bool
{
    return !empty($_SESSION['user_csrf_token']) && hash_equals((string) $_SESSION['user_csrf_token'], $token);
}

function userRequestString(array $data, string $key, string $default = ''): string
{
    $value = $data[$key] ?? $default;
    return is_scalar($value) ? trim((string) $value) : $default;
}

function userDate(?string $date, bool $includeTime = false): string
{
    if (empty($date)) {
        return '—';
    }

    $timestamp = strtotime($date);
    if ($timestamp === false) {
        return '—';
    }

    return date($includeTime ? 'M j, Y g:i A' : 'M j, Y', $timestamp);
}

function userRoleLabel(string $role): string
{
    $labels = [
        'admin' => 'Admin',
        'manager' => 'Manager',
        'cashier' => 'Cashier',
        'cook' => 'Cook',
    ];

    return $labels[$role] ?? ucfirst($role);
}

function userRoleBadgeClass(string $role): string
{
    $classes = [
        'admin' => 'badge-admin',
        'manager' => 'badge-pending',
        'cashier' => 'badge-instock',
        'cook' => 'badge-warning',
    ];

    return $classes[$role] ?? 'badge-inactive';
}

function userStatusBadgeClass(string $status): string
{
    return $status === 'active' ? 'badge-instock' : 'badge-inactive';
}

function userHasRelatedRecords(PDO $pdo, int $userId): array
{
    $checks = [
        'orders' => 'SELECT COUNT(*) FROM orders WHERE user_id = ?',
        'activity_logs' => 'SELECT COUNT(*) FROM activity_logs WHERE user_id = ?',
        'held_orders' => 'SELECT COUNT(*) FROM held_orders WHERE held_by = ?',
        'stock_movements' => 'SELECT COUNT(*) FROM stock_movements WHERE performed_by = ?',
    ];

    $related = [];
    foreach ($checks as $label => $sql) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$userId]);
        $count = (int) $stmt->fetchColumn();
        if ($count > 0) {
            $related[$label] = $count;
        }
    }

    return $related;
}

function userPasswordRequirements(string $password): array
{
    return [
        'length' => strlen($password) >= 8,
        'upper' => (bool) preg_match('/[A-Z]/', $password),
        'lower' => (bool) preg_match('/[a-z]/', $password),
        'number' => (bool) preg_match('/[0-9]/', $password),
        'special' => (bool) preg_match('/[^A-Za-z0-9]/', $password),
    ];
}

function userPasswordMeetsRequirements(string $password): bool
{
    foreach (userPasswordRequirements($password) as $met) {
        if (!$met) {
            return false;
        }
    }
    return true;
}

function validateUserForm(PDO $pdo, array $form, int $userId, int $currentUserId): array
{
    $errors = [];
    $isEdit = $userId > 0;
    $existingUser = null;

    if ($isEdit) {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $existingUser = $stmt->fetch();
        if (!$existingUser) {
            $errors[] = 'User not found.';
        }
    }

    if ($form['username'] === '') {
        $errors[] = 'Username is required.';
    } elseif (strlen($form['username']) > 50) {
        $errors[] = 'Username must not exceed 50 characters.';
    } elseif (!preg_match('/^[A-Za-z0-9._-]+$/', $form['username'])) {
        $errors[] = 'Username may only contain letters, numbers, dots, underscores, and hyphens.';
    } else {
        $stmt = $pdo->prepare('SELECT user_id FROM users WHERE username = ? AND user_id <> ? LIMIT 1');
        $stmt->execute([$form['username'], $userId]);
        if ($stmt->fetch()) {
            $errors[] = 'A user with this username already exists.';
        }
    }

    if ($form['email'] === '') {
        $errors[] = 'Email address is required.';
    } elseif (strlen($form['email']) > 100) {
        $errors[] = 'Email address must not exceed 100 characters.';
    } elseif (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Email address must be valid.';
    } else {
        $stmt = $pdo->prepare('SELECT user_id FROM users WHERE email = ? AND user_id <> ? LIMIT 1');
        $stmt->execute([$form['email'], $userId]);
        if ($stmt->fetch()) {
            $errors[] = 'A user with this email already exists.';
        }
    }

    if ($form['full_name'] !== '' && strlen($form['full_name']) > 100) {
        $errors[] = 'Full name must not exceed 100 characters.';
    }

    if (!in_array($form['role'], ['admin', 'manager', 'cashier', 'cook'], true)) {
        $errors[] = 'Invalid user role.';
    }

    if (!in_array($form['status'], ['active', 'inactive'], true)) {
        $errors[] = 'Invalid account status.';
    }

    if ($isEdit) {
        if ($form['password'] !== '' && !userPasswordMeetsRequirements($form['password'])) {
            $errors[] = 'New password must be at least 8 characters and include uppercase, lowercase, number, and special character.';
        }
    }

    if ($form['password'] !== '' && $form['confirm_password'] !== $form['password']) {
        $errors[] = 'Password confirmation does not match.';
    }

    if ($existingUser) {
        $isSelf = (int) $existingUser['user_id'] === $currentUserId;
        $isProtectedAdmin = (int) $existingUser['user_id'] === 1 || $existingUser['username'] === 'admin';

        if ($isSelf && $form['status'] !== 'active') {
            $errors[] = 'You cannot deactivate your own account while logged in.';
        }

        if ($isSelf && $form['role'] !== 'admin') {
            $errors[] = 'You cannot change your own role from admin while logged in.';
        }

        if ($isProtectedAdmin && $form['role'] !== 'admin') {
            $errors[] = 'The primary administrator account must retain the admin role.';
        }

        if ($isProtectedAdmin && $form['status'] !== 'active') {
            $errors[] = 'The primary administrator account cannot be deactivated.';
        }
    }

    return $errors;
}

$blankUserForm = [
    'username' => '',
    'email' => '',
    'full_name' => '',
    'role' => 'cashier',
    'status' => 'active',
    'password' => '',
    'confirm_password' => '',
];

$currentUserId = (int) ($_SESSION['user_id'] ?? 0);
$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = userRequestString($_POST, 'action', userRequestString($_GET, 'action'));

if ($requestMethod === 'POST' && !verifyUserCsrf(userRequestString($_POST, 'csrf_token'))) {
    setUserNotice('Your session expired. Please try again.', 'error');
    redirect(BASE_URL . '/modules/users/users.php');
}

if ($requestMethod === 'POST' && $action === 'delete_user') {
    $userId = (int) userRequestString($_POST, 'user_id');

    if ($userId <= 0) {
        setUserNotice('Invalid user.', 'error');
        redirect(BASE_URL . '/modules/users/users.php');
    }

    if ($userId === $currentUserId) {
        setUserNotice('You cannot delete your own account while logged in.', 'error');
        redirect(BASE_URL . '/modules/users/users.php');
    }

    try {
        $stmt = $pdo->prepare('SELECT user_id, username, full_name, role FROM users WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        if (!$user) {
            setUserNotice('User not found.', 'error');
            redirect(BASE_URL . '/modules/users/users.php');
        }

        $isProtectedAdmin = (int) $user['user_id'] === 1 || $user['username'] === 'admin';
        if ($isProtectedAdmin) {
            setUserNotice('The primary administrator account cannot be deleted.', 'error');
            redirect(BASE_URL . '/modules/users/users.php');
        }

        $related = userHasRelatedRecords($pdo, $userId);
        if (!empty($related)) {
            $parts = [];
            foreach ($related as $label => $count) {
                $parts[] = $count . ' ' . str_replace('_', ' ', $label);
            }
            setUserNotice(
                'Cannot delete ' . ($user['full_name'] ?: $user['username']) . ' because related records exist (' . implode(', ', $parts) . '). Deactivate the account instead to preserve history.',
                'error'
            );
            redirect(BASE_URL . '/modules/users/users.php');
        }

        $stmt = $pdo->prepare('DELETE FROM users WHERE user_id = ?');
        $stmt->execute([$userId]);
        setUserNotice('User ' . ($user['full_name'] ?: $user['username']) . ' deleted successfully.');
    } catch (PDOException $e) {
        error_log('User delete error: ' . $e->getMessage());
        setUserNotice('Failed to delete user. Please try again.', 'error');
    }

    redirect(BASE_URL . '/modules/users/users.php');
}

if ($requestMethod === 'POST' && $action === 'toggle_user_status') {
    $userId = (int) userRequestString($_POST, 'user_id');
    $status = userRequestString($_POST, 'status');

    if ($userId <= 0 || !in_array($status, ['active', 'inactive'], true)) {
        setUserNotice('Invalid account status request.', 'error');
        redirect(BASE_URL . '/modules/users/users.php');
    }

    if ($userId === $currentUserId && $status !== 'active') {
        setUserNotice('You cannot deactivate your own account while logged in.', 'error');
        redirect(BASE_URL . '/modules/users/users.php');
    }

    try {
        $stmt = $pdo->prepare('SELECT user_id, username, role FROM users WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        if (!$user) {
            setUserNotice('User not found.', 'error');
            redirect(BASE_URL . '/modules/users/users.php');
        }

        $isProtectedAdmin = (int) $user['user_id'] === 1 || $user['username'] === 'admin';
        if ($isProtectedAdmin && $status !== 'active') {
            setUserNotice('The primary administrator account cannot be deactivated.', 'error');
            redirect(BASE_URL . '/modules/users/users.php');
        }

        $stmt = $pdo->prepare('UPDATE users SET status = ? WHERE user_id = ?');
        $stmt->execute([$status, $userId]);
        setUserNotice($status === 'active' ? 'User activated successfully.' : 'User deactivated successfully.');
    } catch (PDOException $e) {
        error_log('User status error: ' . $e->getMessage());
        setUserNotice('Failed to update account status. Please try again.', 'error');
    }

    redirect(BASE_URL . '/modules/users/users.php');
}

function generateTemporaryPassword(int $length = 14): string
{
    $length = max(12, min(16, $length));
    $sets = [
        'ABCDEFGHJKLMNPQRSTUVWXYZ',
        'abcdefghijkmnopqrstuvwxyz',
        '23456789',
        '@#$!%*?&',
    ];
    $all = implode('', $sets);
    $password = '';
    foreach ($sets as $set) {
        $password .= $set[random_int(0, strlen($set) - 1)];
    }
    for ($i = strlen($password); $i < $length; $i++) {
        $password .= $all[random_int(0, strlen($all) - 1)];
    }
    $chars = str_split($password);
    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }
    return implode('', $chars);
}

if ($requestMethod === 'POST' && in_array($action, ['add_user', 'update_user'], true)) {
    $isEdit = $action === 'update_user';
    $userId = $isEdit ? (int) userRequestString($_POST, 'user_id') : 0;

    $form = [
        'user_id' => $userId,
        'username' => userRequestString($_POST, 'username'),
        'email' => userRequestString($_POST, 'email'),
        'full_name' => userRequestString($_POST, 'full_name'),
        'role' => userRequestString($_POST, 'role', 'cashier'),
        'status' => userRequestString($_POST, 'status', 'active'),
        'password' => $isEdit ? (string) ($_POST['password'] ?? '') : '',
        'confirm_password' => $isEdit ? (string) ($_POST['confirm_password'] ?? '') : '',
    ];

    $errors = validateUserForm($pdo, $form, $userId, $currentUserId);
    $generatedPassword = null;

    if (empty($errors)) {
        try {
            $fullName = $form['full_name'] !== '' ? $form['full_name'] : null;
            if ($isEdit) {
                $params = [
                    $form['username'],
                    $form['email'],
                    $fullName,
                    $form['role'],
                    $form['status'],
                    $userId,
                ];
                $sql = 'UPDATE users SET username = ?, email = ?, full_name = ?, role = ?, status = ?';
                if ($form['password'] !== '') {
                    $sql .= ', password = ?, must_change_password = 0';
                    $params = [
                        $form['username'],
                        $form['email'],
                        $fullName,
                        $form['role'],
                        $form['status'],
                        password_hash($form['password'], PASSWORD_DEFAULT),
                        $userId,
                    ];
                }
                $sql .= ' WHERE user_id = ?';
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                setUserNotice('User updated successfully.');
            } else {
                $generatedPassword = generateTemporaryPassword(14);
                $stmt = $pdo->prepare('INSERT INTO users (username, email, password, full_name, role, status, must_change_password) VALUES (?, ?, ?, ?, ?, ?, 1)');
                $stmt->execute([
                    $form['username'],
                    $form['email'],
                    password_hash($generatedPassword, PASSWORD_DEFAULT),
                    $fullName,
                    $form['role'],
                    $form['status'],
                ]);
                $_SESSION['user_generated_credentials'] = [
                    'username' => $form['username'],
                    'email' => $form['email'],
                    'password' => $generatedPassword,
                ];
                setUserNotice('User account created successfully. Temporary password generated below.', 'success');
            }

            redirect(BASE_URL . '/modules/users/users.php');
        } catch (PDOException $e) {
            error_log('User save error: ' . $e->getMessage());
            if ((string) $e->getCode() === '23000') {
                $errors[] = 'A user with this username or email already exists.';
            } else {
                $errors[] = 'Failed to save user. Please try again.';
            }
        }
    }

    $formKey = $isEdit ? 'edit' : 'add';
    $safeForm = $form;
    $safeForm['password'] = '';
    $safeForm['confirm_password'] = '';
    $_SESSION['user_form_errors'] = [$formKey => $errors];
    $_SESSION['user_form_data'] = [$formKey => $safeForm];
    setUserNotice('Please correct the highlighted fields.', 'error');
    redirect(BASE_URL . '/modules/users/users.php?open=' . $formKey);
}

$formErrors = $_SESSION['user_form_errors'] ?? [];
$formData = $_SESSION['user_form_data'] ?? [];
$generatedCredentials = $_SESSION['user_generated_credentials'] ?? null;
unset($_SESSION['user_form_errors'], $_SESSION['user_form_data'], $_SESSION['user_generated_credentials']);

$addErrors = $formErrors['add'] ?? [];
$editErrors = $formErrors['edit'] ?? [];
$addForm = array_merge($blankUserForm, $formData['add'] ?? []);
$editForm = array_merge(['user_id' => 0], $blankUserForm, $formData['edit'] ?? []);
$addForm['password'] = '';
$addForm['confirm_password'] = '';
$editForm['password'] = '';
$editForm['confirm_password'] = '';

$search = userRequestString($_GET, 'q');
$roleFilter = userRequestString($_GET, 'role');
if (!in_array($roleFilter, ['admin', 'manager', 'cashier', 'cook'], true)) {
    $roleFilter = '';
}
$statusFilter = userRequestString($_GET, 'status');
if (!in_array($statusFilter, ['active', 'inactive'], true)) {
    $statusFilter = '';
}

$page = max(1, (int) userRequestString($_GET, 'page', '1'));
$perPage = 10;
$hasFilters = $search !== '' || $roleFilter !== '' || $statusFilter !== '';

$stats = ['total' => 0, 'active' => 0, 'inactive' => 0, 'admins' => 0];
try {
    $rows = $pdo->query('SELECT role, status FROM users')->fetchAll();
    $stats['total'] = count($rows);
    foreach ($rows as $row) {
        if ($row['status'] === 'active') {
            $stats['active']++;
        } else {
            $stats['inactive']++;
        }
        if ($row['role'] === 'admin') {
            $stats['admins']++;
        }
    }
} catch (PDOException $e) {
    error_log('User stats error: ' . $e->getMessage());
    setUserNotice('Failed to load user statistics. Please try again.', 'error');
}

$where = [];
$params = [];
if ($search !== '') {
    $where[] = '(username LIKE ? OR email LIKE ? OR full_name LIKE ?)';
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}
if ($roleFilter !== '') {
    $where[] = 'role = ?';
    $params[] = $roleFilter;
}
if ($statusFilter !== '') {
    $where[] = 'status = ?';
    $params[] = $statusFilter;
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$totalFiltered = 0;
$totalPages = 1;
$users = [];
try {
    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users $whereSql");
    $countStmt->execute($params);
    $totalFiltered = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalFiltered / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $sql = "
        SELECT u.user_id, u.username, u.email, u.full_name, u.role, u.status, u.created_at, u.updated_at,
               (SELECT COUNT(*) FROM orders o WHERE o.user_id = u.user_id) AS order_count,
               (SELECT COUNT(*) FROM activity_logs al WHERE al.user_id = u.user_id) AS activity_count,
               (SELECT COUNT(*) FROM held_orders ho WHERE ho.held_by = u.user_id) AS held_order_count,
               (SELECT COUNT(*) FROM stock_movements sm WHERE sm.performed_by = u.user_id) AS stock_movement_count
        FROM users u
        $whereSql
        ORDER BY FIELD(u.role, 'admin', 'manager', 'cashier', 'cook'), u.status ASC, u.full_name ASC, u.username ASC
        LIMIT $perPage OFFSET $offset
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $users = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log('User list error: ' . $e->getMessage());
    setUserNotice('Failed to load users. Please try again.', 'error');
}

$openRequested = userRequestString($_GET, 'open');
$openAddModal = $openRequested === 'add' || !empty($addErrors);
$openEditModal = $openRequested === 'edit' || !empty($editErrors);

$baseQuery = $_GET;
unset($baseQuery['page']);
$paginationBase = BASE_URL . '/modules/users/users.php';
if (!empty($baseQuery)) {
    $paginationBase .= '?' . http_build_query($baseQuery) . '&page=';
} else {
    $paginationBase .= '?page=';
}

$page_title = 'Users';
require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<div class="page-header">
    <div class="page-header-left">
        <h1>User Management</h1>
        <p>Manage staff accounts, roles, access, and account status</p>
        <div class="page-header-accent"></div>
    </div>
    <div class="page-header-actions">
        <button type="button" class="btn-primary" style="width:auto;" data-open-modal="addUserModal">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:16px;height:16px;"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
            Add User
        </button>
    </div>
</div>

<?php if ($notice = pullUserNotice()): ?>
    <div class="flash-message <?= $notice['type'] === 'error' ? 'error' : 'success' ?>">
        <span class="msg-icon">
            <?php if ($notice['type'] === 'error'): ?>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
            <?php else: ?>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <?php endif; ?>
        </span>
        <?= htmlspecialchars($notice['message']) ?>
    </div>
<?php endif; ?>

<?php if (is_array($generatedCredentials) && !empty($generatedCredentials['password'])): ?>
    <div class="card card-full" style="margin-bottom:20px;border:1px solid #d7ead8;background:#f5fbf6;">
        <div class="card-header">
            <div class="card-header-left"><h2>Temporary Login Credentials</h2></div>
        </div>
        <div class="card-body">
            <p style="margin-bottom:12px;">Account created for <strong><?= htmlspecialchars($generatedCredentials['username'] ?? '') ?></strong><?php if (!empty($generatedCredentials['email'])): ?> (<?= htmlspecialchars($generatedCredentials['email']) ?>)<?php endif; ?>. Securely provide these credentials to the new user.</p>
            <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;margin-bottom:10px;">
                <div><span class="supplier-meta">Temporary Password</span><div id="generatedTempPassword" style="font-family:monospace;font-size:18px;font-weight:700;letter-spacing:.5px;color:#2f4f2f;"><?= htmlspecialchars($generatedCredentials['password']) ?></div></div>
                <button type="button" class="btn-outline" id="copyTempPasswordBtn" style="width:auto;">Copy Password</button>
            </div>
            <p class="supplier-meta" style="color:#7a4b00;"><strong>Temporary password:</strong> shown only now. The user will be required to change it on first login.</p>
        </div>
    </div>
<?php endif; ?>

<div class="stats-grid">
    <div class="stat-card stat-sales">
        <div class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></div>
        <div class="stat-info"><span class="stat-label">Total Users</span><span class="stat-value"><?= $stats['total'] ?></span></div>
    </div>
    <div class="stat-card stat-orders">
        <div class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg></div>
        <div class="stat-info"><span class="stat-label">Active Accounts</span><span class="stat-value"><?= $stats['active'] ?></span></div>
    </div>
    <div class="stat-card stat-stock">
        <div class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg></div>
        <div class="stat-info"><span class="stat-label">Inactive Accounts</span><span class="stat-value"><?= $stats['inactive'] ?></span></div>
    </div>
    <div class="stat-card stat-pending">
        <div class="stat-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg></div>
        <div class="stat-info"><span class="stat-label">Administrators</span><span class="stat-value"><?= $stats['admins'] ?></span></div>
    </div>
</div>

<div class="card card-full">
    <div class="card-header">
        <div class="card-header-left">
            <span class="card-header-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg></span>
            <h2>User Directory</h2>
        </div>
        <div class="card-header-right"><span class="discount-result-count">Showing <?= count($users) ?> of <?= $totalFiltered ?></span></div>
    </div>
    <div class="card-body">
        <form method="get" class="supplier-filters discount-filters" action="<?= BASE_URL ?>/modules/users/users.php" role="search">
            <div class="supplier-search discount-search">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                <input type="search" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="Search name, username, or email..." aria-label="Search users">
            </div>
            <select name="role" class="supplier-filter-select discount-filter-select" aria-label="Filter by role">
                <option value="">All Roles</option>
                <option value="admin" <?= $roleFilter === 'admin' ? 'selected' : '' ?>>Admin</option>
                <option value="manager" <?= $roleFilter === 'manager' ? 'selected' : '' ?>>Manager</option>
                <option value="cashier" <?= $roleFilter === 'cashier' ? 'selected' : '' ?>>Cashier</option>
                <option value="cook" <?= $roleFilter === 'cook' ? 'selected' : '' ?>>Cook</option>
            </select>
            <select name="status" class="supplier-filter-select discount-filter-select" aria-label="Filter by status">
                <option value="">All Statuses</option>
                <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
            </select>
            <div class="supplier-filter-actions discount-filter-actions">
                <button type="submit" class="btn-outline supplier-filter-btn discount-filter-btn">Filter</button>
                <?php if ($hasFilters): ?>
                    <a href="<?= BASE_URL ?>/modules/users/users.php" class="btn-outline supplier-filter-btn discount-filter-btn">Reset</a>
                <?php endif; ?>
            </div>
        </form>

        <?php if ($stats['total'] === 0): ?>
            <p class="empty-state">No users found.</p>
        <?php elseif (empty($users)): ?>
            <p class="empty-state">No users match your search or filters. <a href="<?= BASE_URL ?>/modules/users/users.php" class="discount-clear-link">Clear filters</a></p>
        <?php else: ?>
            <div class="supplier-table-wrap discount-table-wrap">
                <table class="table supplier-table discount-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>User</th>
                            <th>Email</th>
                            <th>Role</th>
                            <th>Status</th>
                            <th>Activity</th>
                            <th>Created</th>
                            <th class="table-actions-heading">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $user): ?>
                            <?php
                            $isActive = $user['status'] === 'active';
                            $isSelf = (int) $user['user_id'] === $currentUserId;
                            $isProtectedAdmin = (int) $user['user_id'] === 1 || $user['username'] === 'admin';
                            $relatedCount = (int) $user['order_count'] + (int) $user['activity_count'] + (int) $user['held_order_count'] + (int) $user['stock_movement_count'];
                            $displayName = $user['full_name'] !== null && $user['full_name'] !== '' ? $user['full_name'] : $user['username'];
                            ?>
                            <tr>
                                <td><?= (int) $user['user_id'] ?></td>
                                <td>
                                    <div class="discount-name"><?= htmlspecialchars($displayName) ?></div>
                                    <div class="supplier-meta">@<?= htmlspecialchars($user['username']) ?><?= $isSelf ? ' · Current account' : '' ?></div>
                                </td>
                                <td><?= htmlspecialchars($user['email']) ?></td>
                                <td><span class="badge <?= userRoleBadgeClass($user['role']) ?>"><?= htmlspecialchars(userRoleLabel($user['role'])) ?></span></td>
                                <td><span class="badge <?= userStatusBadgeClass($user['status']) ?>"><?= $isActive ? 'Active' : 'Inactive' ?></span></td>
                                <td>
                                    <span class="discount-validity"><?= $relatedCount ?> related record<?= $relatedCount === 1 ? '' : 's' ?></span>
                                    <span class="supplier-meta"><?= (int) $user['order_count'] ?> orders · <?= (int) $user['activity_count'] ?> logs</span>
                                </td>
                                <td>
                                    <?= userDate($user['created_at']) ?>
                                    <div class="supplier-meta">Updated <?= userDate($user['updated_at']) ?></div>
                                </td>
                                <td>
                                    <div class="row-actions">
                                        <button type="button" class="edit-row-btn" title="Edit user" aria-label="Edit <?= htmlspecialchars($displayName) ?>" data-edit-user
                                            data-id="<?= (int) $user['user_id'] ?>"
                                            data-username="<?= htmlspecialchars($user['username'], ENT_QUOTES) ?>"
                                            data-email="<?= htmlspecialchars($user['email'], ENT_QUOTES) ?>"
                                            data-full-name="<?= htmlspecialchars($user['full_name'] ?? '', ENT_QUOTES) ?>"
                                            data-role="<?= htmlspecialchars($user['role'], ENT_QUOTES) ?>"
                                            data-status="<?= htmlspecialchars($user['status'], ENT_QUOTES) ?>"
                                            data-self="<?= $isSelf ? '1' : '0' ?>"
                                            data-protected="<?= $isProtectedAdmin ? '1' : '0' ?>">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4 12.5-12.5z"/></svg>
                                        </button>
                                        <form method="post" class="inline-delete-form" action="<?= BASE_URL ?>/modules/users/users.php"<?= ($isActive && !$isSelf && !$isProtectedAdmin) ? ' onsubmit="return confirm(\'Deactivate this account? The user will no longer be able to log in.\');"' : '' ?>>
                                            <?= userCsrfField() ?>
                                            <input type="hidden" name="action" value="toggle_user_status">
                                            <input type="hidden" name="user_id" value="<?= (int) $user['user_id'] ?>">
                                            <input type="hidden" name="status" value="<?= $isActive ? 'inactive' : 'active' ?>">
                                            <button type="submit" class="btn-icon <?= $isActive ? 'discount-status-btn' : 'btn-icon-success' ?>" title="<?= $isActive ? 'Deactivate account' : 'Activate account' ?>" aria-label="<?= $isActive ? 'Deactivate' : 'Activate' ?> <?= htmlspecialchars($displayName) ?>" <?= ($isSelf || ($isProtectedAdmin && $isActive)) ? 'disabled' : '' ?>>
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><path d="M18.36 6.64a9 9 0 1 1-12.73 0"/><line x1="12" y1="2" x2="12" y2="12"/></svg>
                                            </button>
                                        </form>
                                        <form method="post" class="inline-delete-form" action="<?= BASE_URL ?>/modules/users/users.php" data-confirm="Delete &quot;<?= htmlspecialchars($displayName, ENT_QUOTES) ?>&quot;? Users with related records cannot be deleted. This cannot be undone.">
                                            <?= userCsrfField() ?>
                                            <input type="hidden" name="action" value="delete_user">
                                            <input type="hidden" name="user_id" value="<?= (int) $user['user_id'] ?>">
                                            <button type="submit" class="btn-icon btn-icon-danger" title="Delete user" aria-label="Delete <?= htmlspecialchars($displayName) ?>" <?= ($isSelf || $isProtectedAdmin) ? 'disabled' : '' ?>>
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:15px;height:15px;"><polyline points="3 6 5 6 21 6"/><path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6"/><path d="M10 11v6M14 11v6"/><path d="M9 6V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"/></svg>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($totalPages > 1): ?>
                <div class="pagination" style="margin-top:16px;">
                    <?php if ($page > 1): ?><a href="<?= htmlspecialchars($paginationBase . ($page - 1)) ?>">&laquo; Prev</a><?php else: ?><span class="disabled">&laquo; Prev</span><?php endif; ?>
                    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                        <?php if ($i === 1 || $i === $totalPages || abs($i - $page) <= 2): ?>
                            <a class="<?= $i === $page ? 'active' : '' ?>" href="<?= htmlspecialchars($paginationBase . $i) ?>"><?= $i ?></a>
                        <?php elseif ($i === $page - 3 || $i === $page + 3): ?>
                            <span class="disabled">...</span>
                        <?php endif; ?>
                    <?php endfor; ?>
                    <?php if ($page < $totalPages): ?><a href="<?= htmlspecialchars($paginationBase . ($page + 1)) ?>">Next &raquo;</a><?php else: ?><span class="disabled">Next &raquo;</span><?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<div class="modal-overlay<?= $openAddModal ? ' open' : '' ?>" id="addUserModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="addUserTitle">
        <div class="modal-header">
            <h2 id="addUserTitle">Add User</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <form method="post" class="modal-form" action="<?= BASE_URL ?>/modules/users/users.php" autocomplete="off">
            <?= userCsrfField() ?>
            <input type="hidden" name="action" value="add_user">
            <div class="modal-body">
                <?php if (!empty($addErrors)): ?>
                    <div class="form-errors"><?php foreach ($addErrors as $error): ?><p><?= htmlspecialchars($error) ?></p><?php endforeach; ?></div>
                <?php endif; ?>
                <div class="form-grid">
                    <div class="form-group"><label for="addUserFullName">Full Name</label><input type="text" id="addUserFullName" name="full_name" maxlength="100" value="<?= htmlspecialchars($addForm['full_name']) ?>"></div>
                    <div class="form-group"><label for="addUserUsername">Username</label><input type="text" id="addUserUsername" name="username" maxlength="50" value="<?= htmlspecialchars($addForm['username']) ?>" required></div>
                    <div class="form-group"><label for="addUserEmail">Email Address</label><input type="email" id="addUserEmail" name="email" maxlength="100" value="<?= htmlspecialchars($addForm['email']) ?>" required></div>
                    <div class="form-group"><label for="addUserRole">Role</label><select id="addUserRole" name="role"><option value="admin" <?= $addForm['role'] === 'admin' ? 'selected' : '' ?>>Admin</option><option value="manager" <?= $addForm['role'] === 'manager' ? 'selected' : '' ?>>Manager</option><option value="cashier" <?= $addForm['role'] === 'cashier' ? 'selected' : '' ?>>Cashier</option><option value="cook" <?= $addForm['role'] === 'cook' ? 'selected' : '' ?>>Cook</option></select></div>
                    <div class="form-group"><label for="addUserStatus">Status</label><select id="addUserStatus" name="status"><option value="active" <?= $addForm['status'] === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $addForm['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
                    <div class="form-group full"><p class="supplier-meta" style="margin:0;padding:10px 12px;background:#fffaf5;border:1px solid #eadfce;border-radius:10px;">A secure temporary password will be generated automatically after account creation. The user will be required to change it on first login.</p></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn-outline" data-close-modal>Cancel</button><button type="submit" class="btn-primary">Create Account</button></div>
        </form>
    </div>
</div>

<div class="modal-overlay<?= $openEditModal ? ' open' : '' ?>" id="editUserModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="editUserTitle">
        <div class="modal-header">
            <h2 id="editUserTitle">Edit User</h2>
            <button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button>
        </div>
        <form method="post" class="modal-form" action="<?= BASE_URL ?>/modules/users/users.php" autocomplete="off">
            <?= userCsrfField() ?>
            <input type="hidden" name="action" value="update_user">
            <input type="hidden" name="user_id" value="<?= (int) ($editForm['user_id'] ?? 0) ?>">
            <div class="modal-body">
                <?php if (!empty($editErrors)): ?>
                    <div class="form-errors"><?php foreach ($editErrors as $error): ?><p><?= htmlspecialchars($error) ?></p><?php endforeach; ?></div>
                <?php endif; ?>
                <p class="supplier-meta" id="editUserMeta" style="margin-bottom:12px;">Leave password blank to keep the current password.</p>
                <div class="form-grid">
                    <div class="form-group"><label for="editUserFullName">Full Name</label><input type="text" id="editUserFullName" name="full_name" maxlength="100" value="<?= htmlspecialchars($editForm['full_name'] ?? '') ?>"></div>
                    <div class="form-group"><label for="editUserUsername">Username</label><input type="text" id="editUserUsername" name="username" maxlength="50" value="<?= htmlspecialchars($editForm['username'] ?? '') ?>" required></div>
                    <div class="form-group"><label for="editUserEmail">Email Address</label><input type="email" id="editUserEmail" name="email" maxlength="100" value="<?= htmlspecialchars($editForm['email'] ?? '') ?>" required></div>
                    <div class="form-group"><label for="editUserRole">Role</label><select id="editUserRole" name="role"><option value="admin" <?= ($editForm['role'] ?? 'cashier') === 'admin' ? 'selected' : '' ?>>Admin</option><option value="manager" <?= ($editForm['role'] ?? 'cashier') === 'manager' ? 'selected' : '' ?>>Manager</option><option value="cashier" <?= ($editForm['role'] ?? 'cashier') === 'cashier' ? 'selected' : '' ?>>Cashier</option><option value="cook" <?= ($editForm['role'] ?? 'cashier') === 'cook' ? 'selected' : '' ?>>Cook</option></select></div>
                    <div class="form-group"><label for="editUserStatus">Status</label><select id="editUserStatus" name="status"><option value="active" <?= ($editForm['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= ($editForm['status'] ?? 'active') === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
                    <div class="form-group"><label for="editUserPassword">New Password</label><input type="password" id="editUserPassword" name="password" minlength="8" autocomplete="new-password" placeholder="Leave blank to keep current password"></div>
                    <div class="form-group"><label for="editUserConfirmPassword">Confirm New Password</label><input type="password" id="editUserConfirmPassword" name="confirm_password" minlength="8" autocomplete="new-password" placeholder="Leave blank to keep current password"></div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn-outline" data-close-modal>Cancel</button><button type="submit" class="btn-primary">Save Changes</button></div>
        </form>
    </div>
</div>

<script>
(function () {
    var setupModal = function (modal) {
        if (!modal) return;
        var openModal = function () { modal.classList.add('open'); document.body.classList.add('modal-open'); };
        var closeModal = function () { modal.classList.remove('open'); document.body.classList.remove('modal-open'); };
        modal.querySelectorAll('[data-close-modal]').forEach(function (button) { button.addEventListener('click', closeModal); });
        modal.addEventListener('click', function (event) { if (event.target === modal) closeModal(); });
        document.addEventListener('keydown', function (event) { if (event.key === 'Escape' && modal.classList.contains('open')) closeModal(); });
        if (modal.classList.contains('open')) document.body.classList.add('modal-open');
        return { open: openModal, close: closeModal };
    };

    var addModal = document.getElementById('addUserModal');
    var addModalControls = setupModal(addModal);
    document.querySelectorAll('[data-open-modal="addUserModal"]').forEach(function (button) {
        button.addEventListener('click', function () { if (addModalControls) addModalControls.open(); });
    });

    var editModal = document.getElementById('editUserModal');
    var editModalControls = setupModal(editModal);
    var editForm = editModal ? editModal.querySelector('form') : null;
    var editMeta = document.getElementById('editUserMeta');

    document.querySelectorAll('[data-edit-user]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (!editForm || !editModalControls) return;
            var fields = editForm.elements;
            fields['user_id'].value = button.dataset.id || '';
            fields['username'].value = button.dataset.username || '';
            fields['email'].value = button.dataset.email || '';
            fields['full_name'].value = button.dataset.fullName || '';
            fields['role'].value = button.dataset.role || 'cashier';
            fields['status'].value = button.dataset.status || 'active';
            fields['password'].value = '';
            fields['confirm_password'].value = '';

            var isSelf = button.dataset.self === '1';
            var isProtected = button.dataset.protected === '1';
            fields['role'].disabled = false;
            fields['status'].disabled = false;
            var metaText = 'Leave password blank to keep the current password.';
            if (isSelf) {
                metaText = 'Current account: role and active status are protected while you are logged in.';
                fields['role'].disabled = true;
                fields['status'].disabled = true;
            } else if (isProtected) {
                metaText = 'Primary administrator: role and active status are protected.';
                fields['role'].disabled = true;
                fields['status'].disabled = true;
            }
            if (editMeta) editMeta.textContent = metaText;

            var errorBox = editModal.querySelector('.form-errors');
            if (errorBox) errorBox.remove();
            editModalControls.open();
        });
    });

    if (editForm) {
        editForm.addEventListener('submit', function () {
            var fields = editForm.elements;
            if (fields['role'].disabled) { fields['role'].disabled = false; }
            if (fields['status'].disabled) { fields['status'].disabled = false; }
        });
    }

    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!window.confirm(form.dataset.confirm || 'Are you sure?')) event.preventDefault();
        });
    });

    var copyBtn = document.getElementById('copyTempPasswordBtn');
    var tempPasswordEl = document.getElementById('generatedTempPassword');
    if (copyBtn && tempPasswordEl) {
        copyBtn.addEventListener('click', async function () {
            var text = tempPasswordEl.textContent || '';
            try {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    await navigator.clipboard.writeText(text);
                } else {
                    var ta = document.createElement('textarea');
                    ta.value = text;
                    document.body.appendChild(ta);
                    ta.select();
                    document.execCommand('copy');
                    document.body.removeChild(ta);
                }
                copyBtn.textContent = 'Copied';
                setTimeout(function () { copyBtn.textContent = 'Copy Password'; }, 1500);
            } catch (e) {
                copyBtn.textContent = 'Copy failed';
                setTimeout(function () { copyBtn.textContent = 'Copy Password'; }, 1500);
            }
        });
    }

    document.querySelectorAll('form.modal-form, form.inline-delete-form').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (event.defaultPrevented) return;
            var button = form.querySelector('[type="submit"]');
            if (button && !button.disabled) { button.disabled = true; button.textContent = 'Please wait...'; }
        });
    });
})();
</script>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
