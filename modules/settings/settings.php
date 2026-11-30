<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

function settingsCsrfToken(): string
{
    if (empty($_SESSION['settings_csrf_token'])) {
        $_SESSION['settings_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['settings_csrf_token'];
}
function settingsCsrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(settingsCsrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}
function verifySettingsCsrf(string $token): bool
{
    return !empty($_SESSION['settings_csrf_token']) && hash_equals($_SESSION['settings_csrf_token'], $token);
}
function setSettingsNotice(string $message, string $type = 'success'): void
{
    $_SESSION['settings_notice'] = ['message' => $message, 'type' => $type];
}
function pullSettingsNotice(): ?array
{
    if (!isset($_SESSION['settings_notice'])) return null;
    $n = $_SESSION['settings_notice'];
    unset($_SESSION['settings_notice']);
    return is_array($n) ? $n : ['message' => (string) $n, 'type' => 'success'];
}
function settingsPasswordRequirements(string $password): array
{
    return [
        'length' => strlen($password) >= 8,
        'upper' => (bool) preg_match('/[A-Z]/', $password),
        'lower' => (bool) preg_match('/[a-z]/', $password),
        'number' => (bool) preg_match('/[0-9]/', $password),
        'special' => (bool) preg_match('/[^A-Za-z0-9]/', $password),
    ];
}
function settingsPasswordMeetsRequirements(string $password): bool
{
    foreach (settingsPasswordRequirements($password) as $met) {
        if (!$met) return false;
    }
    return true;
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
$stmt = $pdo->prepare('SELECT user_id, password, role, status, last_login, updated_at FROM users WHERE user_id = ? LIMIT 1');
$stmt->execute([$userId]);
$user = $stmt->fetch();
if (!$user) logout();

$prefDefaults = ['theme' => 'light', 'sidebar_collapsed' => 0, 'notifications_enabled' => 1];
$pref = $prefDefaults;
try {
    $stmt = $pdo->prepare('SELECT theme, sidebar_collapsed, notifications_enabled FROM user_preferences WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if ($row) {
        $pref['theme'] = in_array($row['theme'], ['light', 'dark'], true) ? $row['theme'] : 'light';
        $pref['sidebar_collapsed'] = (int) $row['sidebar_collapsed'] ? 1 : 0;
        $pref['notifications_enabled'] = (int) $row['notifications_enabled'] ? 1 : 0;
    }
} catch (Throwable $e) {}

$activityPage = max(1, (int) ($_GET['activity_page'] ?? 1));
$activityPerPage = 8;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $csrf = (string) ($_POST['csrf_token'] ?? '');
    if (!verifySettingsCsrf($csrf)) {
        setSettingsNotice('Your session expired. Please try again.', 'error');
        redirect(BASE_URL . '/modules/settings/settings.php');
    }

    if ($action === 'change_password') {
        $current = (string) ($_POST['current_password'] ?? '');
        $new = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['confirm_password'] ?? '');
        $errors = [];
        if ($current === '' || $new === '' || $confirm === '') {
            $errors[] = 'All password fields are required.';
        } elseif (!password_verify($current, $user['password'])) {
            $errors[] = 'Current password is incorrect.';
        } elseif ($new !== $confirm) {
            $errors[] = 'New password confirmation does not match.';
        } elseif (!settingsPasswordMeetsRequirements($new)) {
            $errors[] = 'New password does not meet the required strength criteria.';
        } elseif (password_verify($new, $user['password'])) {
            $errors[] = 'New password must be different from your current password.';
        }
        if (empty($errors)) {
            $stmt = $pdo->prepare('UPDATE users SET password = ?, must_change_password = 0 WHERE user_id = ?');
            $stmt->execute([password_hash($new, PASSWORD_DEFAULT), $userId]);
            session_regenerate_id(true);
            $_SESSION['must_change_password'] = 0;
            registerUserSession($pdo, $userId);
            logActivity($pdo, $userId, 'password_change', 'Password changed from settings.');
            setSettingsNotice('Password changed successfully.');
        } else {
            logActivity($pdo, $userId, 'password_change_failed', 'Failed password change attempt from settings: ' . implode(' ', $errors), 'failed');
            setSettingsNotice(implode(' ', $errors), 'error');
        }
        redirect(BASE_URL . '/modules/settings/settings.php');
    }

    if ($action === 'save_preferences') {
        $theme = (string) ($_POST['theme'] ?? 'light');
        $sidebarCollapsed = isset($_POST['sidebar_collapsed']) && $_POST['sidebar_collapsed'] === '1' ? 1 : 0;
        $notificationsEnabled = isset($_POST['notifications_enabled']) && $_POST['notifications_enabled'] === '1' ? 1 : 0;
        if (!in_array($theme, ['light', 'dark'], true)) $theme = 'light';
        try {
            $stmt = $pdo->prepare('INSERT INTO user_preferences (user_id, theme, sidebar_collapsed, notifications_enabled) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE theme = VALUES(theme), sidebar_collapsed = VALUES(sidebar_collapsed), notifications_enabled = VALUES(notifications_enabled)');
            $stmt->execute([$userId, $theme, $sidebarCollapsed, $notificationsEnabled]);
            $_SESSION['user_preferences'] = ['theme' => $theme, 'sidebar_collapsed' => $sidebarCollapsed, 'notifications_enabled' => $notificationsEnabled];
            logActivity($pdo, $userId, 'settings_change', 'Updated system preferences (theme=' . $theme . ', sidebar=' . ($sidebarCollapsed ? 'collapsed' : 'expanded') . ', notifications=' . ($notificationsEnabled ? 'enabled' : 'disabled') . ').');
            setSettingsNotice('Preferences saved successfully.');
        } catch (Throwable $e) {
            error_log('Settings preference save error: ' . $e->getMessage());
            logActivity($pdo, $userId, 'settings_change_failed', 'Failed to save system preferences.', 'failed');
            setSettingsNotice('Failed to save preferences. Please try again.', 'error');
        }
        redirect(BASE_URL . '/modules/settings/settings.php');
    }

    if ($action === 'revoke_session') {
        $targetSid = trim((string) ($_POST['session_id'] ?? ''));
        $currentSid = currentSessionId();
        if ($targetSid === '' ) {
            setSettingsNotice('Invalid session.', 'error');
        } elseif ($targetSid === $currentSid) {
            setSettingsNotice('You cannot log out your current session from this button.', 'error');
        } else {
            $ok = revokeUserSession($pdo, $userId, $targetSid, $currentSid);
            if ($ok) {
                logActivity($pdo, $userId, 'session_revoked', 'Logged out another device/session.');
                setSettingsNotice('Session logged out successfully.');
            } else {
                setSettingsNotice('Session could not be found or was already logged out.', 'error');
            }
        }
        redirect(BASE_URL . '/modules/settings/settings.php#sessions');
    }

    if ($action === 'revoke_other_sessions') {
        $currentSid = currentSessionId();
        $count = revokeOtherUserSessions($pdo, $userId, $currentSid);
        logActivity($pdo, $userId, 'sessions_revoked_all', 'Logged out all other active sessions (' . $count . ').');
        setSettingsNotice($count > 0 ? 'All other devices have been logged out.' : 'No other active sessions were found.');
        redirect(BASE_URL . '/modules/settings/settings.php#sessions');
    }
}

$notice = pullSettingsNotice();

$activityTotal = 0; $activities = [];
try {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM activity_logs WHERE user_id = ?');
    $stmt->execute([$userId]);
    $activityTotal = (int) $stmt->fetchColumn();
    $activityPages = max(1, (int) ceil($activityTotal / $activityPerPage));
    if ($activityPage > $activityPages) $activityPage = $activityPages;
    $offset = ($activityPage - 1) * $activityPerPage;
    $stmt = $pdo->prepare('SELECT action, description, ip_address, user_agent, status, created_at FROM activity_logs WHERE user_id = ? ORDER BY created_at DESC, log_id DESC LIMIT ? OFFSET ?');
    $stmt->bindValue(1, $userId, PDO::PARAM_INT);
    $stmt->bindValue(2, $activityPerPage, PDO::PARAM_INT);
    $stmt->bindValue(3, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $activities = $stmt->fetchAll();
} catch (Throwable $e) { $activities = []; $activityPages = 1; }

$sessions = [];
try {
    $stmt = $pdo->prepare('SELECT session_id, ip_address, user_agent, device_name, browser_name, os_name, location, created_at, last_active_at, revoked_at FROM user_sessions WHERE user_id = ? AND revoked_at IS NULL ORDER BY last_active_at DESC');
    $stmt->execute([$userId]);
    $sessions = $stmt->fetchAll();
} catch (Throwable $e) { $sessions = []; }
$currentSid = currentSessionId();

$securityOverview = ['last_success' => null, 'last_password_change' => null, 'active_sessions' => count($sessions), 'recent_failed' => 0];
try {
    $stmt = $pdo->prepare("SELECT created_at FROM activity_logs WHERE user_id = ? AND status = 'success' AND action = 'login_success' ORDER BY created_at DESC LIMIT 1");
    $stmt->execute([$userId]); $securityOverview['last_success'] = $stmt->fetchColumn() ?: null;
    $stmt = $pdo->prepare("SELECT created_at FROM activity_logs WHERE user_id = ? AND action = 'password_change' AND status='success' ORDER BY created_at DESC LIMIT 1");
    $stmt->execute([$userId]); $securityOverview['last_password_change'] = $stmt->fetchColumn() ?: null;
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM activity_logs WHERE user_id = ? AND status = 'failed' AND created_at >= (NOW() - INTERVAL 30 DAY)");
    $stmt->execute([$userId]); $securityOverview['recent_failed'] = (int) $stmt->fetchColumn();
} catch (Throwable $e) {}

$page_title = 'Settings';
require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<div class="page-header">
    <div class="page-header-left">
        <h1>Settings</h1>
        <p>Manage account security, sessions, and preferences</p>
        <div class="page-header-accent"></div>
    </div>
</div>

<?php if ($notice): ?>
    <div class="flash-message <?= ($notice['type'] ?? 'success') === 'error' ? 'error' : 'success' ?>">
        <span class="msg-icon"><?php if (($notice['type'] ?? 'success') === 'error'): ?><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg><?php else: ?><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg><?php endif; ?></span>
        <?= htmlspecialchars($notice['message'] ?? '') ?>
    </div>
<?php endif; ?>

<div class="settings-stack">
    <div class="card card-full" id="security">
        <div class="card-header"><div class="card-header-left"><h2>Account Security</h2></div></div>
        <div class="card-body">
            <p class="supplier-meta" style="margin-bottom:16px;">Change your password. You will remain logged in after a successful update.</p>
            <form method="post" action="<?= BASE_URL ?>/modules/settings/settings.php" id="settingsPasswordForm" class="modal-form" style="padding:0;max-width:720px;">
                <?= settingsCsrfField() ?>
                <input type="hidden" name="action" value="change_password">
                <div class="form-grid">
                    <div class="form-group full"><label for="current_password">Current Password</label><div class="input-wrapper"><input type="password" id="current_password" name="current_password" required autocomplete="current-password"><button type="button" class="toggle-password" data-toggle-password="current_password" aria-label="Show or hide password"><svg class="eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg><svg class="eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg></button></div></div>
                    <div class="form-group"><label for="new_password">New Password</label><div class="input-wrapper"><input type="password" id="new_password" name="new_password" required minlength="8" autocomplete="new-password"><button type="button" class="toggle-password" data-toggle-password="new_password" aria-label="Show or hide password"><svg class="eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg><svg class="eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg></button></div></div>
                    <div class="form-group"><label for="confirm_password">Confirm New Password</label><div class="input-wrapper"><input type="password" id="confirm_password" name="confirm_password" required minlength="8" autocomplete="new-password"><button type="button" class="toggle-password" data-toggle-password="confirm_password" aria-label="Show or hide password"><svg class="eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg><svg class="eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg></button></div></div>
                </div>
                <div class="password-strength-card" aria-live="polite" style="margin-top:14px;"><div class="password-strength-header"><span>Password strength</span><span id="passwordStrengthLabel">Weak</span></div><div class="password-strength-bar"><div id="passwordStrengthFill"></div></div><ul class="password-requirements" id="passwordRequirements"><li data-rule="length"><span class="req-icon">•</span>At least 8 characters</li><li data-rule="upper"><span class="req-icon">•</span>One uppercase letter</li><li data-rule="lower"><span class="req-icon">•</span>One lowercase letter</li><li data-rule="number"><span class="req-icon">•</span>One number</li><li data-rule="special"><span class="req-icon">•</span>One special character</li></ul></div>
                <div style="display:flex;justify-content:flex-end;margin-top:16px;"><button type="submit" class="btn-primary" style="width:auto;">Save Password</button></div>
            </form>
        </div>
    </div>

    <div class="card card-full" id="activity-log">
        <div class="card-header"><div class="card-header-left"><h2>Activity Log</h2><p class="supplier-meta">Recent account activity, newest first.</p></div></div>
        <div class="card-body">
            <?php if (empty($activities)): ?>
                <div class="empty-state-card"><p>No account activity recorded yet.</p></div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>Activity</th><th>Date &amp; Time</th><th>IP Address</th><th>Device / Browser</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($activities as $a): $uaInfo = parseUserAgentInfo((string) ($a['user_agent'] ?? '')); ?>
                        <tr>
                            <td><strong><?= htmlspecialchars(ucwords(str_replace(['_','-'], ' ', (string) $a['action']))) ?></strong><div class="supplier-meta"><?= htmlspecialchars((string) ($a['description'] ?? '')) ?></div></td>
                            <td><?= htmlspecialchars(date('M d, Y h:i A', strtotime((string) $a['created_at']))) ?></td>
                            <td><?= htmlspecialchars((string) ($a['ip_address'] ?: '—')) ?></td>
                            <td><?= htmlspecialchars($uaInfo['device'] . ' · ' . $uaInfo['browser']) ?><div class="supplier-meta"><?= htmlspecialchars($uaInfo['os']) ?></div></td>
                            <td><span class="status-badge <?= ($a['status'] ?? 'success') === 'failed' ? 'status-inactive' : 'status-active' ?>"><?= htmlspecialchars(ucfirst((string) ($a['status'] ?? 'success'))) ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="settings-pagination">
                <span class="supplier-meta">Page <?= $activityPage ?> of <?= $activityPages ?> (<?= $activityTotal ?> activities)</span>
                <div class="settings-pagination-actions">
                    <?php if ($activityPage > 1): ?><a class="btn-secondary btn-sm" href="<?= BASE_URL ?>/modules/settings/settings.php?activity_page=<?= $activityPage - 1 ?>#activity-log">Previous</a><?php endif; ?>
                    <?php if ($activityPage < $activityPages): ?><a class="btn-primary btn-sm" href="<?= BASE_URL ?>/modules/settings/settings.php?activity_page=<?= $activityPage + 1 ?>#activity-log">View More</a><?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card card-full" id="sessions">
        <div class="card-header"><div class="card-header-left"><h2>Where You’re Logged In</h2><p class="supplier-meta">Active authenticated sessions for your account.</p></div><div class="card-header-right">
            <form method="post" action="<?= BASE_URL ?>/modules/settings/settings.php" onsubmit="return confirm('Log out all other devices? This will end their active sessions.');">
                <?= settingsCsrfField() ?><input type="hidden" name="action" value="revoke_other_sessions">
                <button type="submit" class="btn-secondary btn-sm">Log Out of All Other Devices</button>
            </form>
        </div></div>
        <div class="card-body">
            <?php if (empty($sessions)): ?><div class="empty-state-card"><p>No active sessions found.</p></div><?php else: ?>
            <div class="session-list">
                <?php foreach ($sessions as $s): $isCurrent = hash_equals($currentSid, (string) $s['session_id']); ?>
                <div class="session-card <?= $isCurrent ? 'current' : '' ?>">
                    <div class="session-main">
                        <div class="session-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg></div>
                        <div>
                            <div class="session-title"><?= htmlspecialchars((string) ($s['device_name'] ?: 'Unknown device')) ?> · <?= htmlspecialchars((string) ($s['browser_name'] ?: 'Browser')) ?>
                                <?php if ($isCurrent): ?><span class="status-badge status-active" style="margin-left:8px;">This Device</span><?php endif; ?>
                            </div>
                            <div class="supplier-meta"><?= htmlspecialchars((string) ($s['os_name'] ?: 'Unknown OS')) ?> · IP <?= htmlspecialchars((string) ($s['ip_address'] ?: '—')) ?></div>
                            <div class="supplier-meta">Location: <?= htmlspecialchars((string) ($s['location'] ?: 'Unavailable')) ?></div>
                            <div class="supplier-meta">Last active: <?= htmlspecialchars(date('M d, Y h:i A', strtotime((string) $s['last_active_at']))) ?></div>
                        </div>
                    </div>
                    <div class="session-actions">
                        <?php if ($isCurrent): ?>
                            <span class="supplier-meta">Current session</span>
                        <?php else: ?>
                            <form method="post" action="<?= BASE_URL ?>/modules/settings/settings.php" onsubmit="return confirm('Log out this device/session?');">
                                <?= settingsCsrfField() ?><input type="hidden" name="action" value="revoke_session"><input type="hidden" name="session_id" value="<?= htmlspecialchars((string) $s['session_id']) ?>">
                                <button type="submit" class="btn-secondary btn-sm">Log Out</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card card-full" id="security-overview">
        <div class="card-header"><div class="card-header-left"><h2>Security Overview</h2><p class="supplier-meta">A quick snapshot of your account security.</p></div></div>
        <div class="card-body">
            <div class="security-overview-grid">
                <div class="security-metric">
                    <div class="security-metric-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M12 8v4l3 3"/><circle cx="12" cy="12" r="10"/></svg></div>
                    <div class="security-metric-body">
                        <span class="security-metric-label">Last Successful Login</span>
                        <span class="security-metric-value"><?= htmlspecialchars($securityOverview['last_success'] ? date('M d, Y h:i A', strtotime((string) $securityOverview['last_success'])) : 'Unavailable') ?></span>
                    </div>
                </div>
                <div class="security-metric">
                    <div class="security-metric-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg></div>
                    <div class="security-metric-body">
                        <span class="security-metric-label">Last Password Change</span>
                        <span class="security-metric-value"><?= htmlspecialchars($securityOverview['last_password_change'] ? date('M d, Y h:i A', strtotime((string) $securityOverview['last_password_change'])) : 'No record') ?></span>
                    </div>
                </div>
                <div class="security-metric">
                    <div class="security-metric-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg></div>
                    <div class="security-metric-body">
                        <span class="security-metric-label">Active Sessions</span>
                        <span class="security-metric-value is-number"><?= (int) $securityOverview['active_sessions'] ?></span>
                    </div>
                </div>
                <div class="security-metric <?= ((int) $securityOverview['recent_failed'] > 0) ? 'is-alert' : '' ?>">
                    <div class="security-metric-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg></div>
                    <div class="security-metric-body">
                        <span class="security-metric-label">Failed Attempts (30 days)</span>
                        <span class="security-metric-value is-number"><?= (int) $securityOverview['recent_failed'] ?></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card card-full" id="preferences">
        <div class="card-header"><div class="card-header-left"><h2>System Preferences</h2></div></div>
        <div class="card-body">
            <form method="post" action="<?= BASE_URL ?>/modules/settings/settings.php" class="modal-form" style="padding:0;max-width:720px;">
                <?= settingsCsrfField() ?><input type="hidden" name="action" value="save_preferences">
                <div class="form-grid">
                    <div class="form-group"><label for="theme">Theme Appearance</label><select id="theme" name="theme"><option value="light" <?= $pref['theme'] === 'light' ? 'selected' : '' ?>>Light Mode</option><option value="dark" <?= $pref['theme'] === 'dark' ? 'selected' : '' ?>>Dark Mode</option></select></div>
                    <div class="form-group"><label for="sidebar_collapsed">Sidebar Preference</label><select id="sidebar_collapsed" name="sidebar_collapsed"><option value="0" <?= !$pref['sidebar_collapsed'] ? 'selected' : '' ?>>Expanded</option><option value="1" <?= $pref['sidebar_collapsed'] ? 'selected' : '' ?>>Collapsed</option></select></div>
                </div>
                <div class="card-header" style="padding:18px 0 0;margin:18px 0 0;border-top:1px solid var(--border-light,#eadfce);background:transparent;"><div class="card-header-left"><h2 style="font-size:16px;">Notification Preferences</h2></div></div>
                <div class="form-group" style="margin-top:14px;max-width:420px;"><label for="notifications_enabled">System Notifications</label><select id="notifications_enabled" name="notifications_enabled"><option value="1" <?= $pref['notifications_enabled'] ? 'selected' : '' ?>>Enabled</option><option value="0" <?= !$pref['notifications_enabled'] ? 'selected' : '' ?>>Disabled</option></select><span class="supplier-meta">Controls in-app notification visibility where supported.</span></div>
                <div style="display:flex;justify-content:flex-end;margin-top:16px;"><button type="submit" class="btn-primary" style="width:auto;">Save Preferences</button></div>
            </form>
        </div>
    </div>
</div>

<style>
.settings-stack{display:grid;gap:24px}
.settings-pagination{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-top:14px;flex-wrap:wrap}
.settings-pagination-actions{display:flex;gap:8px}
.session-list{display:grid;gap:12px}
.session-card{display:flex;justify-content:space-between;gap:16px;align-items:flex-start;padding:16px;border:1px solid var(--border-light,#eadfce);border-radius:14px;background:#fffaf7}
.session-card.current{border-color:rgba(111,78,55,.35);background:#fff7ef}
.session-main{display:flex;gap:12px;align-items:flex-start}
.session-icon{width:40px;height:40px;border-radius:10px;background:rgba(111,78,55,.1);color:var(--coffee-dark,#5a3825);display:flex;align-items:center;justify-content:center;flex-shrink:0}
.session-icon svg{width:22px;height:22px}
.session-title{font-weight:600;color:var(--coffee-dark,#3b2416);margin-bottom:2px}
.session-actions{display:flex;align-items:center}
.security-overview-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
.security-metric{display:flex;gap:14px;align-items:flex-start;padding:18px;border:1px solid var(--border-light,#eadfce);border-radius:14px;background:linear-gradient(180deg,#fffaf5 0%,#fff 100%);min-width:0}
.security-metric-icon{width:44px;height:44px;border-radius:12px;background:rgba(111,78,55,.1);color:var(--coffee-dark,#5a3825);display:flex;align-items:center;justify-content:center;flex-shrink:0}
.security-metric-icon svg{width:22px;height:22px}
.security-metric-body{display:flex;flex-direction:column;gap:6px;min-width:0}
.security-metric-label{font-size:12px;font-weight:700;letter-spacing:.04em;text-transform:uppercase;color:var(--text-muted,#7a6554);line-height:1.3}
.security-metric-value{font-size:15px;font-weight:600;color:var(--coffee-dark,#3b2416);line-height:1.45;word-break:break-word}
.security-metric-value.is-number{font-size:28px;line-height:1.1;font-weight:700}
.security-metric.is-alert .security-metric-icon{background:rgba(176,74,74,.12);color:#b04a4a}
.security-metric.is-alert .security-metric-value.is-number{color:#b04a4a}
.password-strength-card{margin:0 0 8px;padding:14px;border:1px solid var(--border-light,#eadfce);border-radius:12px;background:#fffaf5}
.password-strength-header{display:flex;justify-content:space-between;font-size:13px;font-weight:600;color:var(--coffee-dark,#3b2416);margin-bottom:8px}
.password-strength-bar{height:8px;background:#efe3d3;border-radius:999px;overflow:hidden;margin-bottom:10px}
#passwordStrengthFill{height:100%;width:0%;background:#c0392b;transition:width .2s ease,background .2s ease}
.password-requirements{list-style:none;padding:0;margin:0;display:grid;gap:6px;font-size:13px}
.password-requirements li{color:#b04a4a;display:flex;gap:8px;align-items:center}
.password-requirements li.met{color:#2e7d32}
.password-requirements .req-icon{width:16px;display:inline-flex;justify-content:center;font-weight:700}
body.dark-mode .password-strength-card,body.dark-mode .session-card,body.dark-mode .security-metric{background:#2a211b;border-color:#4a3a2f}
body.dark-mode .security-metric{background:linear-gradient(180deg,#2a211b 0%,#241c17 100%)}
body.dark-mode .session-card.current{background:#33261d;border-color:#7a5a42}
body.dark-mode .password-strength-header,body.dark-mode .session-title,body.dark-mode .security-metric-value{color:#f3e7d8}
body.dark-mode .security-metric-label{color:#b8a694}
body.dark-mode .password-strength-bar{background:#44352a}
@media (max-width: 1100px){.security-overview-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width: 720px){.session-card{flex-direction:column}.session-actions{width:100%}.session-actions form,.session-actions button{width:100%}.security-overview-grid{grid-template-columns:1fr}}
</style>
<script>
(function () {
    document.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.getAttribute('data-toggle-password'));
            if (!input) return;
            var type = input.getAttribute('type') === 'password' ? 'text' : 'password';
            input.setAttribute('type', type);
            var open = btn.querySelector('.eye-open'); var closed = btn.querySelector('.eye-closed');
            if (open) open.style.display = type === 'password' ? '' : 'none';
            if (closed) closed.style.display = type === 'text' ? '' : 'none';
        });
    });
    var password = document.getElementById('new_password'), confirm = document.getElementById('confirm_password'), form = document.getElementById('settingsPasswordForm'), fill = document.getElementById('passwordStrengthFill'), label = document.getElementById('passwordStrengthLabel');
    var reqs = {length:function(v){return v.length>=8;},upper:function(v){return /[A-Z]/.test(v);},lower:function(v){return /[a-z]/.test(v);},number:function(v){return /[0-9]/.test(v);},special:function(v){return /[^A-Za-z0-9]/.test(v);}};
    function updateStrength(){ if(!password) return; var v=password.value||'', met=0; Object.keys(reqs).forEach(function(k){ var ok=reqs[k](v); if(ok) met++; var item=document.querySelector('[data-rule="'+k+'"]'); if(item){item.classList.toggle('met',ok); var icon=item.querySelector('.req-icon'); if(icon) icon.textContent=ok?'✓':'•';}}); var pct=(met/5)*100; if(fill){fill.style.width=pct+'%'; fill.style.background=met<=2?'#c0392b':(met<=4?'#d97706':'#2e7d32');} if(label){label.textContent=met<=2?'Weak':(met<=4?'Good':'Strong'); label.style.color=fill?fill.style.background:'';} }
    if (password) { password.addEventListener('input', updateStrength); updateStrength(); }
    if (form) { form.addEventListener('submit', function(e){ var v=password.value||''; var allMet=Object.keys(reqs).every(function(k){return reqs[k](v);}); if(!allMet){e.preventDefault(); alert('Please meet all password requirements.'); return;} if(v!==confirm.value){e.preventDefault(); alert('Password confirmation does not match.'); } }); }
})();
</script>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
