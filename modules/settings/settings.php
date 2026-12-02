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
function settingsSvgIcon(string $name, string $class = ''): string
{
    $icons = [
        'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/>',
        'lock' => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'monitor' => '<rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/>',
        'alert' => '<path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
        'login' => '<path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"/>',
        'activity' => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>',
        'sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/>',
        'layout' => '<rect x="3" y="3" width="18" height="18" rx="2"/><line x1="9" y1="3" x2="9" y2="21"/>',
        'bell' => '<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>',
        'check' => '<polyline points="20 6 9 17 4 12"/>',
    ];
    $path = $icons[$name] ?? $icons['activity'];
    $class = trim('settings-svg ' . $class);
    return '<svg class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $path . '</svg>';
}
function settingsActivityPresentation(string $action, string $status): array
{
    $icons = [
        'login_success' => 'login',
        'login_failed' => 'login',
        'logout' => 'logout',
        'password_change' => 'lock',
        'password_change_failed' => 'lock',
        'settings_change' => 'settings',
        'settings_change_failed' => 'settings',
        'session_revoked' => 'monitor',
        'sessions_revoked_all' => 'monitor',
    ];
    $labels = [
        'login_success' => 'Successful sign-in',
        'login_failed' => 'Failed sign-in attempt',
        'logout' => 'Signed out',
        'password_change' => 'Password updated',
        'password_change_failed' => 'Password update failed',
        'settings_change' => 'Preferences updated',
        'settings_change_failed' => 'Preferences update failed',
        'session_revoked' => 'Device signed out',
        'sessions_revoked_all' => 'Other sessions signed out',
    ];
    return [
        'icon' => $icons[$action] ?? 'activity',
        'label' => $labels[$action] ?? ucwords(str_replace(['_', '-'], ' ', $action)),
        'tone' => $status === 'failed' ? 'danger' : ($status === 'success' ? 'success' : 'neutral'),
    ];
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
$body_class = 'dashboard-page settings-page';
require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<div class="settings-page-wrap">
    <header class="settings-hero">
        <nav class="settings-breadcrumb" aria-label="Breadcrumb">
            <span class="settings-breadcrumb-current">Administration</span>
            <span class="settings-breadcrumb-sep" aria-hidden="true">/</span>
            <span aria-current="page">Settings</span>
        </nav>
        <div class="settings-hero-copy">
            <h1>Settings</h1>
            <p>Manage your account security, active sessions, and system preferences.</p>
        </div>
    </header>

    <?php if ($notice): ?>
        <div class="flash-message <?= ($notice['type'] ?? 'success') === 'error' ? 'error' : 'success' ?>">
            <span class="msg-icon"><?php if (($notice['type'] ?? 'success') === 'error'): ?><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg><?php else: ?><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg><?php endif; ?></span>
            <?= htmlspecialchars($notice['message'] ?? '') ?>
        </div>
    <?php endif; ?>

    <div class="settings-shell">
        <section class="settings-card settings-security-card" id="security">
            <div class="settings-card-head">
                <div class="settings-card-title">
                    <span class="settings-card-icon"><?= settingsSvgIcon('shield') ?></span>
                    <div>
                        <h2>Account Security</h2>
                        <p>Update your password and keep your account protected.</p>
                    </div>
                </div>
            </div>
            <div class="settings-card-body">
                <div class="settings-security-layout">
                    <div class="settings-password-panel">
                        <form method="post" action="<?= BASE_URL ?>/modules/settings/settings.php" id="settingsPasswordForm" class="modal-form settings-password-form">
                            <?= settingsCsrfField() ?>
                            <input type="hidden" name="action" value="change_password">
                            <div class="settings-field-grid">
                                <div class="form-group settings-field--full settings-current-password">
                                    <label for="current_password">Current Password</label>
                                    <div class="input-wrapper">
                                        <input type="password" id="current_password" name="current_password" placeholder="Enter your current password" required autocomplete="current-password">
                                        <span class="input-icon"><?= settingsSvgIcon('lock') ?></span>
                                        <button type="button" class="toggle-password" data-toggle-password="current_password" aria-label="Show or hide password"><svg class="eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg><svg class="eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg></button>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label for="new_password">New Password</label>
                                    <div class="input-wrapper">
                                        <input type="password" id="new_password" name="new_password" placeholder="Create a new password" required minlength="8" autocomplete="new-password">
                                        <span class="input-icon"><?= settingsSvgIcon('lock') ?></span>
                                        <button type="button" class="toggle-password" data-toggle-password="new_password" aria-label="Show or hide password"><svg class="eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg><svg class="eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg></button>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label for="confirm_password">Confirm New Password</label>
                                    <div class="input-wrapper">
                                        <input type="password" id="confirm_password" name="confirm_password" placeholder="Re-enter your new password" required minlength="8" autocomplete="new-password">
                                        <span class="input-icon"><?= settingsSvgIcon('check') ?></span>
                                        <button type="button" class="toggle-password" data-toggle-password="confirm_password" aria-label="Show or hide password"><svg class="eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg><svg class="eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg></button>
                                    </div>
                                </div>
                            </div>
                            <div class="settings-form-actions">
                                <span class="settings-form-note">You will remain signed in after a successful password update.</span>
                                <button type="submit" class="settings-btn-primary">Update Password</button>
                            </div>
                        </form>
                    </div>

                    <aside class="password-strength-card settings-strength-card" data-strength="weak" aria-live="polite">
                        <div class="settings-strength-head">
                            <span class="settings-strength-title">Password strength</span>
                            <span id="passwordStrengthLabel" class="settings-strength-badge" data-state="weak">Weak</span>
                        </div>
                        <div class="password-strength-bar"><div id="passwordStrengthFill"></div></div>
                        <p class="settings-strength-copy">Use a unique password with a mix of letters, numbers, and symbols.</p>
                        <ul class="password-requirements" id="passwordRequirements">
                            <li data-rule="length"><span class="req-icon">•</span>At least 8 characters</li>
                            <li data-rule="upper"><span class="req-icon">•</span>One uppercase letter</li>
                            <li data-rule="lower"><span class="req-icon">•</span>One lowercase letter</li>
                            <li data-rule="number"><span class="req-icon">•</span>One number</li>
                            <li data-rule="special"><span class="req-icon">•</span>One special character</li>
                        </ul>
                    </aside>
                </div>
            </div>
        </section>

        <section class="settings-card settings-overview-card" id="security-overview">
            <div class="settings-card-head">
                <div class="settings-card-title">
                    <span class="settings-card-icon settings-card-icon--green"><?= settingsSvgIcon('check') ?></span>
                    <div>
                        <h2>Security Overview</h2>
                        <p>A quick snapshot of your account security.</p>
                    </div>
                </div>
            </div>
            <div class="settings-card-body">
                <div class="security-overview-grid">
                    <?php $lastSuccess = $securityOverview['last_success'] ? strtotime((string) $securityOverview['last_success']) : null; ?>
                    <div class="security-metric">
                        <div class="security-metric-icon"><?= settingsSvgIcon('clock') ?></div>
                        <div class="security-metric-body">
                            <span class="security-metric-label">Last Successful Login</span>
                            <span class="security-metric-value <?= $lastSuccess ? '' : 'is-muted' ?>">
                                <?php if ($lastSuccess): ?><?= htmlspecialchars(date('M d, Y', $lastSuccess)) ?><small><?= htmlspecialchars(date('h:i A', $lastSuccess)) ?></small><?php else: ?>Unavailable<?php endif; ?>
                            </span>
                            <span class="security-metric-help">Your most recent authenticated sign-in.</span>
                        </div>
                    </div>
                    <?php $lastPasswordChange = $securityOverview['last_password_change'] ? strtotime((string) $securityOverview['last_password_change']) : null; ?>
                    <div class="security-metric">
                        <div class="security-metric-icon"><?= settingsSvgIcon('lock') ?></div>
                        <div class="security-metric-body">
                            <span class="security-metric-label">Last Password Change</span>
                            <span class="security-metric-value <?= $lastPasswordChange ? '' : 'is-muted' ?>">
                                <?php if ($lastPasswordChange): ?><?= htmlspecialchars(date('M d, Y', $lastPasswordChange)) ?><small><?= htmlspecialchars(date('h:i A', $lastPasswordChange)) ?></small><?php else: ?>No record<?php endif; ?>
                            </span>
                            <span class="security-metric-help">Update regularly to keep your account safe.</span>
                        </div>
                    </div>
                    <div class="security-metric">
                        <div class="security-metric-icon"><?= settingsSvgIcon('monitor') ?></div>
                        <div class="security-metric-body">
                            <span class="security-metric-label">Active Sessions</span>
                            <span class="security-metric-value is-number"><?= (int) $securityOverview['active_sessions'] ?></span>
                            <span class="security-metric-help">Devices currently signed in to your account.</span>
                        </div>
                    </div>
                    <div class="security-metric <?= ((int) $securityOverview['recent_failed'] > 0) ? 'is-alert' : '' ?>">
                        <div class="security-metric-icon"><?= settingsSvgIcon('alert') ?></div>
                        <div class="security-metric-body">
                            <span class="security-metric-label">Failed Attempts (30 days)</span>
                            <span class="security-metric-value is-number"><?= (int) $securityOverview['recent_failed'] ?></span>
                            <span class="security-metric-help">Failed sign-ins recorded in the last 30 days.</span>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="settings-card settings-sessions-card" id="sessions">
            <div class="settings-card-head">
                <div class="settings-card-title">
                    <span class="settings-card-icon"><?= settingsSvgIcon('monitor') ?></span>
                    <div>
                        <h2>Where You&rsquo;re Logged In</h2>
                        <p>Review active authenticated sessions and sign out devices you no longer use.</p>
                    </div>
                </div>
                <div class="settings-card-actions">
                    <form method="post" action="<?= BASE_URL ?>/modules/settings/settings.php" onsubmit="return confirm('Log out all other devices? This will end their active sessions.');">
                        <?= settingsCsrfField() ?><input type="hidden" name="action" value="revoke_other_sessions">
                        <button type="submit" class="settings-btn-danger settings-btn-sm">Log Out Other Sessions</button>
                    </form>
                </div>
            </div>
            <div class="settings-card-body">
                <?php if (empty($sessions)): ?>
                    <div class="settings-empty">
                        <span class="settings-empty-icon"><?= settingsSvgIcon('monitor') ?></span>
                        <p>No active sessions found.</p>
                    </div>
                <?php else: ?>
                    <div class="session-list">
                        <?php foreach ($sessions as $s): $isCurrent = hash_equals($currentSid, (string) $s['session_id']); ?>
                            <div class="session-card <?= $isCurrent ? 'is-current' : '' ?>">
                                <div class="session-main">
                                    <div class="session-icon"><?= settingsSvgIcon('monitor') ?></div>
                                    <div class="session-copy">
                                        <div class="session-title">
                                            <?= htmlspecialchars((string) ($s['device_name'] ?: 'Unknown device')) ?> &middot; <?= htmlspecialchars((string) ($s['browser_name'] ?: 'Browser')) ?>
                                            <?php if ($isCurrent): ?><span class="settings-badge settings-badge--success session-current-badge">This Device</span><?php endif; ?>
                                        </div>
                                        <div class="session-details">
                                            <span><small>Operating system</small><strong><?= htmlspecialchars((string) ($s['os_name'] ?: 'Unknown OS')) ?></strong></span>
                                            <span><small>IP address</small><strong><?= htmlspecialchars((string) ($s['ip_address'] ?: 'Not provided')) ?></strong></span>
                                            <span><small>Location</small><strong><?= htmlspecialchars((string) ($s['location'] ?: 'Unavailable')) ?></strong></span>
                                            <span><small>Last activity</small><strong><?= htmlspecialchars(date('M d, Y h:i A', strtotime((string) $s['last_active_at']))) ?></strong></span>
                                        </div>
                                    </div>
                                </div>
                                <div class="session-actions">
                                    <?php if ($isCurrent): ?>
                                        <span class="session-now">Active now</span>
                                    <?php else: ?>
                                        <form method="post" action="<?= BASE_URL ?>/modules/settings/settings.php" onsubmit="return confirm('Log out this device/session?');">
                                            <?= settingsCsrfField() ?><input type="hidden" name="action" value="revoke_session"><input type="hidden" name="session_id" value="<?= htmlspecialchars((string) $s['session_id']) ?>">
                                            <button type="submit" class="settings-btn-danger settings-btn-sm">Log Out</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </section>

        <section class="settings-card settings-activity-card" id="activity-log">
            <div class="settings-card-head">
                <div class="settings-card-title">
                    <span class="settings-card-icon"><?= settingsSvgIcon('activity') ?></span>
                    <div>
                        <h2>Activity Log</h2>
                        <p>Recent account activity, newest first.</p>
                    </div>
                </div>
                <span class="settings-count-pill"><?= number_format($activityTotal) ?> records</span>
            </div>
            <div class="settings-card-body">
                <?php if (empty($activities)): ?>
                    <div class="settings-empty">
                        <span class="settings-empty-icon"><?= settingsSvgIcon('activity') ?></span>
                        <p>No account activity recorded yet.</p>
                    </div>
                <?php else: ?>
                    <div class="settings-table-wrap">
                        <table class="data-table settings-activity-table">
                            <colgroup>
                                <col class="activity-col-description">
                                <col class="activity-col-date">
                                <col class="activity-col-ip">
                                <col class="activity-col-device">
                                <col class="activity-col-status">
                            </colgroup>
                            <thead><tr><th>Activity</th><th>Date &amp; Time</th><th>IP Address</th><th>Device / Browser</th><th>Status</th></tr></thead>
                            <tbody>
                                <?php foreach ($activities as $a): $uaInfo = parseUserAgentInfo((string) ($a['user_agent'] ?? '')); $activityStatus = (string) ($a['status'] ?? 'success'); $activityMeta = settingsActivityPresentation((string) $a['action'], $activityStatus); ?>
                                    <tr>
                                        <td class="activity-description-cell">
                                            <div class="activity-description-main">
                                                <span class="activity-type-icon <?= $activityMeta['tone'] === 'danger' ? 'is-danger' : '' ?>"><?= settingsSvgIcon($activityMeta['icon']) ?></span>
                                                <div>
                                                    <strong class="activity-action-label"><?= htmlspecialchars($activityMeta['label']) ?></strong>
                                                    <p class="activity-description-text"><?= htmlspecialchars((string) ($a['description'] ?? '')) ?></p>
                                                </div>
                                            </div>
                                        </td>
                                        <td class="activity-date-cell" data-label="Date &amp; Time"><time datetime="<?= htmlspecialchars((string) $a['created_at']) ?>"><strong><?= htmlspecialchars(date('M d, Y', strtotime((string) $a['created_at']))) ?></strong><span><?= htmlspecialchars(date('h:i A', strtotime((string) $a['created_at']))) ?></span></time></td>
                                        <td class="activity-ip-cell" data-label="IP Address"><span><?= htmlspecialchars((string) ($a['ip_address'] ?: 'Not provided')) ?></span></td>
                                        <td class="activity-device-cell" data-label="Device / Browser"><strong><?= htmlspecialchars($uaInfo['device'] . ' · ' . $uaInfo['browser']) ?></strong><span><?= htmlspecialchars($uaInfo['os']) ?></span></td>
                                        <td data-label="Status"><span class="settings-badge settings-badge--<?= $activityMeta['tone'] ?>"><?= htmlspecialchars(ucfirst($activityStatus)) ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <nav class="settings-pagination" aria-label="Activity log pages">
                        <span class="settings-pagination-info">Page <?= $activityPage ?> of <?= $activityPages ?> &middot; <?= number_format($activityTotal) ?> activities</span>
                        <div class="settings-pagination-actions">
                            <?php if ($activityPage > 1): ?><a class="settings-page-btn" href="<?= BASE_URL ?>/modules/settings/settings.php?activity_page=<?= $activityPage - 1 ?>#activity-log">Previous</a><?php endif; ?>
                            <?php if ($activityPage < $activityPages): ?><a class="settings-page-btn settings-page-btn--primary" href="<?= BASE_URL ?>/modules/settings/settings.php?activity_page=<?= $activityPage + 1 ?>#activity-log">View More</a><?php endif; ?>
                        </div>
                    </nav>
                <?php endif; ?>
            </div>
        </section>

        <section class="settings-card settings-preferences-card" id="preferences">
            <div class="settings-card-head">
                <div class="settings-card-title">
                    <span class="settings-card-icon"><?= settingsSvgIcon('settings') ?></span>
                    <div>
                        <h2>System Preferences</h2>
                        <p>Personalize how Brew &amp; Bean looks and behaves for you.</p>
                    </div>
                </div>
            </div>
            <div class="settings-card-body">
                <form method="post" action="<?= BASE_URL ?>/modules/settings/settings.php" class="modal-form settings-preferences-form">
                    <?= settingsCsrfField() ?><input type="hidden" name="action" value="save_preferences">
                    <div class="settings-pref-grid">
                        <div class="settings-pref-card">
                            <span class="settings-pref-icon"><?= settingsSvgIcon('sun') ?></span>
                            <div class="settings-pref-copy">
                                <label for="theme">Theme Appearance</label>
                                <p>Choose the color theme used across your workspace.</p>
                                <div class="settings-select-wrap">
                                    <select id="theme" name="theme">
                                        <option value="light" <?= $pref['theme'] === 'light' ? 'selected' : '' ?>>Light Mode</option>
                                        <option value="dark" <?= $pref['theme'] === 'dark' ? 'selected' : '' ?>>Dark Mode</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        <div class="settings-pref-card">
                            <span class="settings-pref-icon"><?= settingsSvgIcon('layout') ?></span>
                            <div class="settings-pref-copy">
                                <label for="sidebar_collapsed">Sidebar Preference</label>
                                <p>Control whether the navigation starts expanded or compact.</p>
                                <div class="settings-select-wrap">
                                    <select id="sidebar_collapsed" name="sidebar_collapsed">
                                        <option value="0" <?= !$pref['sidebar_collapsed'] ? 'selected' : '' ?>>Expanded</option>
                                        <option value="1" <?= $pref['sidebar_collapsed'] ? 'selected' : '' ?>>Collapsed</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="settings-pref-row">
                        <span class="settings-pref-icon"><?= settingsSvgIcon('bell') ?></span>
                        <div class="settings-pref-copy">
                            <label for="notifications_enabled">System Notifications</label>
                            <p>Controls in-app notification visibility where supported.</p>
                        </div>
                        <div class="settings-switch-wrap">
                            <span class="settings-switch-state"><?= $pref['notifications_enabled'] ? 'Enabled' : 'Disabled' ?></span>
                            <label class="settings-switch" aria-label="Toggle system notifications">
                                <input type="checkbox" id="notifications_enabled" name="notifications_enabled" value="1" <?= $pref['notifications_enabled'] ? 'checked' : '' ?> role="switch">
                                <span class="settings-switch-track" aria-hidden="true"><span></span></span>
                            </label>
                        </div>
                    </div>
                    <div class="settings-form-actions">
                        <span class="settings-form-note">Preferences apply across your workspace after saving.</span>
                        <button type="submit" class="settings-btn-primary">Save Preferences</button>
                    </div>
                </form>
            </div>
        </section>
    </div>
</div>

<style>
body.settings-page {
    --st-ink: #2f2118;
    --st-text: #5f4b3d;
    --st-muted: #8a7666;
    --st-line: rgba(79, 52, 32, .12);
    --st-line-strong: rgba(79, 52, 32, .2);
    --st-surface: #fffdfa;
    --st-surface-soft: #faf5ee;
    --st-surface-tint: #f6ede3;
    --st-accent: #a96b43;
    --st-accent-strong: #7b4a2d;
    --st-accent-soft: #f6e7da;
    --st-green: #4b7e38;
    --st-green-soft: rgba(75, 126, 56, .12);
    --st-danger: #b44b44;
    --st-danger-soft: rgba(180, 75, 68, .1);
    --st-shadow: 0 1px 2px rgba(47, 33, 24, .04), 0 20px 46px -34px rgba(68, 42, 24, .34);
}
body.settings-page.dark-mode {
    --st-ink: #f4e9dc;
    --st-text: #d8c6b4;
    --st-muted: #b7a28d;
    --st-line: rgba(231, 205, 177, .14);
    --st-line-strong: rgba(231, 205, 177, .24);
    --st-surface: #201a16;
    --st-surface-soft: #27201b;
    --st-surface-tint: #2d241e;
    --st-accent: #e3a071;
    --st-accent-strong: #f2c09a;
    --st-accent-soft: rgba(185, 113, 63, .18);
    --st-green: #b7dcae;
    --st-green-soft: rgba(106, 139, 77, .18);
    --st-danger: #f0a8a3;
    --st-danger-soft: rgba(180, 75, 68, .16);
    --st-shadow: 0 1px 2px rgba(0, 0, 0, .2), 0 24px 52px -34px rgba(0, 0, 0, .6);
}
body.settings-page .settings-page-wrap {
    width: 100%;
    max-width: none;
    margin: 0;
    display: grid;
    gap: 18px;
}
body.settings-page .settings-hero {
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 4px 2px 2px;
}
body.settings-page .settings-breadcrumb {
    display: flex;
    align-items: center;
    gap: 7px;
    color: var(--st-muted);
    font-size: 10.5px;
    font-weight: 800;
    letter-spacing: .09em;
    text-transform: uppercase;
}
body.settings-page .settings-breadcrumb-current {
    color: var(--st-muted);
}
body.settings-page .settings-breadcrumb-sep {
    color: var(--st-line-strong);
    font-weight: 500;
}
body.settings-page .settings-breadcrumb [aria-current="page"] {
    color: var(--st-accent-strong);
}
body.settings-page .settings-hero h1 {
    margin: 0;
    color: var(--st-ink);
    font-family: 'Outfit', sans-serif;
    font-size: clamp(28px, 3vw, 36px);
    font-weight: 800;
    line-height: 1.08;
    letter-spacing: -.045em;
}
body.settings-page .settings-hero p {
    max-width: 70ch;
    margin: 0;
    color: var(--st-muted);
    font-size: 13.5px;
    line-height: 1.6;
}
body.settings-page .flash-message {
    margin: 0;
    padding: 12px 16px;
    border-radius: 12px;
    box-shadow: none;
}
body.settings-page.dark-mode .flash-message.success {
    background: rgba(75, 126, 56, .14);
    border-color: rgba(183, 220, 174, .28);
    color: #cde8c2;
}
body.settings-page.dark-mode .flash-message.error {
    background: rgba(180, 75, 68, .16);
    border-color: rgba(240, 168, 163, .28);
    color: #f4c4bf;
}
body.settings-page .settings-shell {
    display: grid;
    gap: 18px;
    min-width: 0;
}
body.settings-page .settings-card {
    min-width: 0;
    overflow: hidden;
    border: 1px solid var(--st-line);
    border-radius: 20px;
    background: var(--st-surface);
    box-shadow: var(--st-shadow);
}
body.settings-page .settings-card-head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 18px;
    padding: 21px 25px;
    border-bottom: 1px solid var(--st-line);
    background: linear-gradient(180deg, rgba(255, 255, 255, .28), transparent);
}
body.settings-page.dark-mode .settings-card-head {
    background: linear-gradient(180deg, rgba(255, 255, 255, .025), transparent);
}
body.settings-page .settings-card-title {
    display: flex;
    align-items: flex-start;
    gap: 14px;
    min-width: 0;
}
body.settings-page .settings-card-icon,
body.settings-page .session-icon,
body.settings-page .settings-pref-icon,
body.settings-page .security-metric-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 auto;
    color: var(--st-accent-strong);
    background: var(--st-accent-soft);
}
body.settings-page .settings-card-icon {
    width: 44px;
    height: 44px;
    border-radius: 13px;
    box-shadow: inset 0 0 0 1px rgba(169, 107, 67, .08);
}
body.settings-page .settings-card-icon--green {
    color: var(--st-green);
    background: var(--st-green-soft);
}
body.settings-page .settings-card-icon svg {
    width: 22px;
    height: 22px;
}
body.settings-page .settings-card-title h2 {
    margin: 1px 0 0;
    color: var(--st-ink);
    font-family: 'Outfit', sans-serif;
    font-size: 17px;
    font-weight: 700;
    line-height: 1.25;
    letter-spacing: -.02em;
}
body.settings-page .settings-card-title p {
    margin: 4px 0 0;
    color: var(--st-muted);
    font-size: 12px;
    line-height: 1.5;
}
body.settings-page .settings-card-body {
    min-width: 0;
    padding: 24px 25px;
}
body.settings-page .settings-card-actions {
    display: flex;
    align-items: center;
    gap: 10px;
    flex: 0 0 auto;
}
body.settings-page .settings-count-pill {
    flex: 0 0 auto;
    padding: 6px 11px;
    border: 1px solid var(--st-line);
    border-radius: 999px;
    background: var(--st-surface-soft);
    color: var(--st-muted);
    font-size: 10.5px;
    font-weight: 800;
    letter-spacing: .04em;
    text-transform: uppercase;
    white-space: nowrap;
}
body.settings-page .settings-security-layout {
    display: grid;
    grid-template-columns: minmax(0, 1.45fr) minmax(290px, .85fr);
    gap: 22px;
    align-items: start;
}
body.settings-page .settings-password-panel,
body.settings-page .settings-password-form {
    min-width: 0;
    width: 100%;
    max-width: none;
    margin: 0;
    padding: 0;
}
body.settings-page .settings-field-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
}
body.settings-page .settings-field--full {
    grid-column: 1 / -1;
}
body.settings-page .settings-password-form .form-group {
    margin-bottom: 0;
}
body.settings-page .settings-password-form label,
body.settings-page .settings-pref-copy label {
    display: block;
    margin: 0 0 7px;
    color: var(--st-muted);
    font-size: 10.5px;
    font-weight: 800;
    letter-spacing: .07em;
    text-transform: uppercase;
}
body.settings-page .input-wrapper input {
    width: 100%;
    height: 44px;
    padding: 10px 38px;
    border: 1px solid var(--st-line-strong);
    border-radius: 11px;
    background: var(--st-surface);
    color: var(--st-ink);
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 13px;
    transition: border-color .2s ease, box-shadow .2s ease, background .2s ease;
}
body.settings-page .input-wrapper input::placeholder {
    color: var(--st-muted);
    opacity: .72;
}
body.settings-page .input-wrapper input:hover {
    border-color: rgba(169, 107, 67, .4);
    background: var(--st-surface);
}
body.settings-page .input-wrapper input:focus {
    border-color: var(--st-accent);
    background: var(--st-surface);
    box-shadow: 0 0 0 4px rgba(169, 107, 67, .12);
}
body.settings-page .input-wrapper .input-icon {
    left: 13px;
    color: var(--st-muted);
}
body.settings-page .input-wrapper .input-icon svg {
    width: 16px;
    height: 16px;
    stroke: var(--st-muted);
}
body.settings-page .input-wrapper .toggle-password {
    right: 10px;
    color: var(--st-muted);
}
body.settings-page .input-wrapper .toggle-password:hover {
    color: var(--st-accent);
}
body.settings-page .settings-form-actions {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    margin-top: 20px;
    padding-top: 18px;
    border-top: 1px solid var(--st-line);
    flex-wrap: wrap;
}
body.settings-page .settings-form-note {
    color: var(--st-muted);
    font-size: 11.5px;
    line-height: 1.5;
}
body.settings-page .settings-btn-primary,
body.settings-page.app-shell-page .btn-primary.settings-btn-primary {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-height: 42px;
    padding: 11px 18px;
    border: 1px solid rgba(255, 255, 255, .08);
    border-radius: 11px;
    background: linear-gradient(135deg, #7a4a2d, #4d2d1b);
    color: #fffaf5;
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 12.5px;
    font-weight: 800;
    letter-spacing: .01em;
    box-shadow: 0 10px 24px -12px rgba(77, 45, 27, .55);
    cursor: pointer;
    transition: transform .18s ease, box-shadow .18s ease, background .18s ease;
}
body.settings-page .settings-btn-primary:hover {
    background: linear-gradient(135deg, #8b5836, #5a351f);
    box-shadow: 0 14px 28px -14px rgba(77, 45, 27, .68);
    transform: translateY(-1px);
}
body.settings-page.dark-mode .settings-btn-primary {
    background: linear-gradient(135deg, #b9784d, #8a5433);
    color: #1d1510;
    border-color: rgba(255, 255, 255, .08);
}
body.settings-page.dark-mode .settings-btn-primary:hover {
    background: linear-gradient(135deg, #c8895d, #99603c);
}
body.settings-page .settings-btn-danger,
body.settings-page.app-shell-page .settings-btn-danger {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    min-height: 36px;
    padding: 8px 13px;
    border: 1px solid rgba(180, 75, 68, .34);
    border-radius: 10px;
    background: transparent;
    color: var(--st-danger);
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 11.5px;
    font-weight: 800;
    line-height: 1.2;
    box-shadow: none;
    cursor: pointer;
    transition: color .18s ease, background .18s ease, border-color .18s ease;
}
body.settings-page .settings-btn-danger:hover {
    border-color: rgba(180, 75, 68, .56);
    background: var(--st-danger-soft);
    color: var(--st-danger);
}
body.settings-page .settings-btn-sm {
    min-height: 34px;
    padding: 7px 12px;
    font-size: 11px;
}
body.settings-page .settings-strength-card {
    margin: 0;
    padding: 18px;
    border: 1px solid var(--st-line);
    border-radius: 15px;
    background: var(--st-surface-soft);
}
body.settings-page .settings-strength-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 12px;
}
body.settings-page .settings-strength-title {
    color: var(--st-ink);
    font-size: 12px;
    font-weight: 800;
}
body.settings-page .settings-strength-badge {
    padding: 3px 8px;
    border-radius: 999px;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: .04em;
    text-transform: uppercase;
    background: var(--st-surface-tint);
    color: var(--st-muted);
}
body.settings-page .settings-strength-badge[data-state="weak"] {
    color: var(--st-danger);
    background: var(--st-danger-soft);
}
body.settings-page .settings-strength-badge[data-state="good"] {
    color: #a16207;
    background: rgba(217, 119, 6, .12);
}
body.settings-page.dark-mode .settings-strength-badge[data-state="good"] {
    color: #f3c77a;
    background: rgba(217, 119, 6, .16);
}
body.settings-page .settings-strength-badge[data-state="strong"] {
    color: var(--st-green);
    background: var(--st-green-soft);
}
body.settings-page .password-strength-bar {
    height: 7px;
    overflow: hidden;
    border-radius: 999px;
    background: var(--st-line);
}
body.settings-page #passwordStrengthFill {
    width: 0;
    height: 100%;
    border-radius: inherit;
    background: var(--st-danger);
    transition: width .25s ease, background .25s ease;
}
body.settings-page .settings-strength-card[data-strength="good"] #passwordStrengthFill {
    background: #d97706;
}
body.settings-page .settings-strength-card[data-strength="strong"] #passwordStrengthFill {
    background: var(--st-green);
}
body.settings-page .settings-strength-copy {
    margin: 11px 0 15px;
    color: var(--st-muted);
    font-size: 11.5px;
    line-height: 1.55;
}
body.settings-page .password-requirements {
    display: grid;
    grid-template-columns: 1fr;
    gap: 8px;
    margin: 0;
    padding: 0;
    list-style: none;
}
body.settings-page .password-requirements li {
    display: flex;
    align-items: center;
    gap: 8px;
    color: var(--st-muted);
    font-size: 11.5px;
    line-height: 1.35;
}
body.settings-page .password-requirements li.met {
    color: var(--st-green);
    font-weight: 600;
}
body.settings-page .password-requirements .req-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 16px;
    height: 16px;
    flex: 0 0 16px;
    border: 1px solid var(--st-line-strong);
    border-radius: 50%;
    color: var(--st-muted);
    font-size: 10px;
    line-height: 1;
}
body.settings-page .password-requirements li.met .req-icon {
    border-color: var(--st-green);
    background: var(--st-green-soft);
    color: var(--st-green);
}
body.settings-page .security-overview-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
}
body.settings-page .security-metric {
    display: flex;
    flex-direction: column;
    gap: 14px;
    min-height: 156px;
    padding: 18px;
    border: 1px solid var(--st-line);
    border-radius: 15px;
    background: var(--st-surface-soft);
}
body.settings-page .security-metric.is-alert {
    border-color: rgba(180, 75, 68, .28);
    background: linear-gradient(180deg, var(--st-danger-soft), var(--st-surface-soft) 68%);
}
body.settings-page .security-metric-icon {
    width: 38px;
    height: 38px;
    border-radius: 11px;
}
body.settings-page .security-metric.is-alert .security-metric-icon {
    color: var(--st-danger);
    background: var(--st-danger-soft);
}
body.settings-page .security-metric-icon svg {
    width: 19px;
    height: 19px;
}
body.settings-page .security-metric-body {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 0;
}
body.settings-page .security-metric-label {
    color: var(--st-muted);
    font-size: 9.5px;
    font-weight: 800;
    letter-spacing: .07em;
    line-height: 1.4;
    text-transform: uppercase;
}
body.settings-page .security-metric-value {
    display: flex;
    flex-direction: column;
    gap: 1px;
    color: var(--st-ink);
    font-family: 'Outfit', sans-serif;
    font-size: 17px;
    font-weight: 700;
    line-height: 1.2;
    letter-spacing: -.02em;
    overflow-wrap: anywhere;
}
body.settings-page .security-metric-value small {
    color: var(--st-muted);
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 10.5px;
    font-weight: 600;
    letter-spacing: 0;
}
body.settings-page .security-metric-value.is-muted {
    color: var(--st-muted);
    font-size: 15px;
}
body.settings-page .security-metric-value.is-number {
    font-size: 30px;
    line-height: 1;
}
body.settings-page .security-metric-help {
    margin-top: auto;
    color: var(--st-muted);
    font-size: 10.5px;
    line-height: 1.45;
}
body.settings-page .session-list {
    display: grid;
    gap: 12px;
}
body.settings-page .session-card {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 18px;
    align-items: center;
    padding: 18px 20px;
    border: 1px solid var(--st-line);
    border-radius: 16px;
    background: var(--st-surface-soft);
}
body.settings-page .session-card.is-current {
    border-color: rgba(75, 126, 56, .28);
    background: linear-gradient(120deg, var(--st-green-soft), var(--st-surface-soft) 52%);
    box-shadow: inset 3px 0 0 var(--st-green);
}
body.settings-page .session-main {
    display: flex;
    align-items: flex-start;
    gap: 14px;
    min-width: 0;
}
body.settings-page .session-icon {
    width: 42px;
    height: 42px;
    border-radius: 12px;
}
body.settings-page .session-icon svg {
    width: 21px;
    height: 21px;
}
body.settings-page .session-copy {
    flex: 1;
    width: 100%;
    min-width: 0;
}
body.settings-page .session-title {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    margin: 0 0 11px;
    color: var(--st-ink);
    font-size: 13px;
    font-weight: 800;
    line-height: 1.4;
}
body.settings-page .session-current-badge {
    font-size: 9px;
}
body.settings-page .session-details {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(118px, 1fr));
    gap: 10px 18px;
}
body.settings-page .session-details > span {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-width: 0;
}
body.settings-page .session-details small {
    color: var(--st-muted);
    font-size: 9.5px;
    font-weight: 800;
    letter-spacing: .06em;
    text-transform: uppercase;
}
body.settings-page .session-details strong {
    color: var(--st-text);
    font-size: 11.5px;
    font-weight: 600;
    line-height: 1.4;
    overflow-wrap: anywhere;
}
body.settings-page .session-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    flex: 0 0 auto;
}
body.settings-page .session-actions form {
    margin: 0;
}
body.settings-page .session-now {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    color: var(--st-green);
    font-size: 10.5px;
    font-weight: 800;
    letter-spacing: .05em;
    text-transform: uppercase;
    white-space: nowrap;
}
body.settings-page .session-now::before {
    content: '';
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: currentColor;
    box-shadow: 0 0 0 3px var(--st-green-soft);
}
body.settings-page .settings-table-wrap {
    overflow-x: auto;
    border: 1px solid var(--st-line);
    border-radius: 14px;
    background: var(--st-surface);
    -webkit-overflow-scrolling: touch;
}
body.settings-page .settings-activity-table {
    width: 100%;
    min-width: 940px;
    border-collapse: separate;
    border-spacing: 0;
    table-layout: fixed;
}
body.settings-page .settings-activity-table th {
    padding: 12px 16px;
    border-bottom: 1px solid var(--st-line);
    background: var(--st-surface-soft);
    color: var(--st-muted);
    font-size: 9.5px;
    font-weight: 800;
    letter-spacing: .08em;
    text-align: left;
    text-transform: uppercase;
    white-space: nowrap;
}
body.settings-page .settings-activity-table td {
    padding: 14px 16px;
    border-bottom: 1px solid var(--st-line);
    color: var(--st-text);
    font-size: 11.5px;
    vertical-align: middle;
}
body.settings-page .settings-activity-table tbody tr:last-child td {
    border-bottom: 0;
}
body.settings-page .settings-activity-table tbody tr:hover td {
    background: var(--st-surface-soft);
}
body.settings-page .activity-col-description { width: 38%; }
body.settings-page .activity-col-date { width: 14%; }
body.settings-page .activity-col-ip { width: 15%; }
body.settings-page .activity-col-device { width: 20%; }
body.settings-page .activity-col-status { width: 13%; }
body.settings-page .activity-description-main {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    min-width: 0;
}
body.settings-page .activity-type-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 34px;
    height: 34px;
    flex: 0 0 34px;
    border-radius: 10px;
    color: var(--st-accent-strong);
    background: var(--st-accent-soft);
}
body.settings-page .activity-type-icon.is-danger {
    color: var(--st-danger);
    background: var(--st-danger-soft);
}
body.settings-page .activity-type-icon svg {
    width: 17px;
    height: 17px;
}
body.settings-page .activity-action-label {
    display: block;
    color: var(--st-ink);
    font-size: 12px;
    font-weight: 700;
    line-height: 1.45;
}
body.settings-page .activity-description-text {
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
    margin: 2px 0 0;
    color: var(--st-muted);
    font-size: 10.5px;
    line-height: 1.45;
}
body.settings-page .activity-date-cell time {
    display: flex;
    flex-direction: column;
    gap: 2px;
}
body.settings-page .activity-date-cell strong,
body.settings-page .activity-device-cell strong {
    color: var(--st-text);
    font-size: 11.5px;
    font-weight: 700;
    line-height: 1.4;
}
body.settings-page .activity-date-cell span,
body.settings-page .activity-device-cell span,
body.settings-page .activity-ip-cell span {
    display: block;
    color: var(--st-muted);
    font-size: 10.5px;
    line-height: 1.4;
    overflow-wrap: anywhere;
}
body.settings-page .settings-badge {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 4px 9px;
    border-radius: 999px;
    font-size: 9.5px;
    font-weight: 800;
    letter-spacing: .05em;
    line-height: 1.2;
    text-transform: uppercase;
    white-space: nowrap;
}
body.settings-page .settings-badge::before {
    content: '';
    width: 5px;
    height: 5px;
    border-radius: 50%;
    background: currentColor;
}
body.settings-page .settings-badge--success {
    color: var(--st-green);
    background: var(--st-green-soft);
}
body.settings-page .settings-badge--danger {
    color: var(--st-danger);
    background: var(--st-danger-soft);
}
body.settings-page .settings-badge--neutral {
    color: var(--st-muted);
    background: var(--st-surface-tint);
}
body.settings-page .settings-pagination {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-top: 16px;
    padding-top: 15px;
    border-top: 1px solid var(--st-line);
    flex-wrap: wrap;
}
body.settings-page .settings-pagination-info {
    color: var(--st-muted);
    font-size: 11px;
    line-height: 1.5;
}
body.settings-page .settings-pagination-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
body.settings-page .settings-page-btn,
body.settings-page.app-shell-page .settings-page-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 34px;
    padding: 7px 13px;
    border: 1px solid var(--st-line-strong);
    border-radius: 9px;
    background: var(--st-surface);
    color: var(--st-text);
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 11px;
    font-weight: 700;
    line-height: 1.2;
    text-decoration: none;
    cursor: pointer;
    transition: border-color .18s ease, background .18s ease, color .18s ease;
}
body.settings-page .settings-page-btn:hover {
    border-color: var(--st-accent);
    background: var(--st-surface-soft);
    color: var(--st-accent-strong);
}
body.settings-page .settings-page-btn--primary {
    border-color: transparent;
    background: var(--st-accent-strong);
    color: #fffaf5;
}
body.settings-page.dark-mode .settings-page-btn--primary {
    background: var(--st-accent);
    color: #1d1510;
}
body.settings-page .settings-page-btn--primary:hover {
    background: var(--st-accent);
    color: #fffaf5;
}
body.settings-page.dark-mode .settings-page-btn--primary:hover {
    background: var(--st-accent-strong);
    color: #1d1510;
}
body.settings-page .settings-empty {
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 9px;
    padding: 34px 20px;
    border: 1px dashed var(--st-line-strong);
    border-radius: 14px;
    background: var(--st-surface-soft);
    text-align: center;
}
body.settings-page .settings-empty-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 38px;
    height: 38px;
    border-radius: 11px;
    color: var(--st-muted);
    background: var(--st-surface-tint);
}
body.settings-page .settings-empty-icon svg {
    width: 19px;
    height: 19px;
}
body.settings-page .settings-empty p {
    margin: 0;
    color: var(--st-muted);
    font-size: 12px;
}
body.settings-page .settings-preferences-form {
    width: 100%;
    max-width: none;
    margin: 0;
    padding: 0;
}
body.settings-page .settings-pref-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
}
body.settings-page .settings-pref-card,
body.settings-page .settings-pref-row {
    display: flex;
    align-items: flex-start;
    gap: 14px;
    padding: 18px;
    border: 1px solid var(--st-line);
    border-radius: 15px;
    background: var(--st-surface-soft);
}
body.settings-page .settings-pref-row {
    align-items: center;
    margin-top: 16px;
}
body.settings-page .settings-pref-icon {
    width: 40px;
    height: 40px;
    border-radius: 11px;
}
body.settings-page .settings-pref-icon svg {
    width: 19px;
    height: 19px;
}
body.settings-page .settings-pref-copy {
    flex: 1;
    min-width: 0;
}
body.settings-page .settings-pref-copy p {
    margin: -2px 0 0;
    color: var(--st-muted);
    font-size: 11.5px;
    line-height: 1.5;
}
body.settings-page .settings-select-wrap {
    position: relative;
    margin-top: 12px;
}
body.settings-page .settings-select-wrap select {
    width: 100%;
    height: 42px;
    padding: 0 38px 0 12px;
    border: 1px solid var(--st-line-strong);
    border-radius: 10px;
    background: var(--st-surface);
    color: var(--st-ink);
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 12.5px;
    font-weight: 600;
    appearance: none;
    -webkit-appearance: none;
    cursor: pointer;
    color-scheme: light;
    transition: border-color .18s ease, box-shadow .18s ease;
}
body.settings-page.dark-mode .settings-select-wrap select {
    color-scheme: dark;
}
body.settings-page .settings-select-wrap select:focus {
    outline: none;
    border-color: var(--st-accent);
    box-shadow: 0 0 0 4px rgba(169, 107, 67, .12);
}
body.settings-page .settings-select-wrap::after {
    content: '';
    position: absolute;
    right: 14px;
    top: 50%;
    width: 7px;
    height: 7px;
    border-right: 2px solid var(--st-muted);
    border-bottom: 2px solid var(--st-muted);
    transform: translateY(-68%) rotate(45deg);
    pointer-events: none;
}
body.settings-page .settings-switch-wrap {
    display: flex;
    align-items: center;
    gap: 10px;
    flex: 0 0 auto;
}
body.settings-page .settings-switch-state {
    min-width: 52px;
    color: var(--st-muted);
    font-size: 10.5px;
    font-weight: 700;
    text-align: right;
}
body.settings-page .settings-switch {
    position: relative;
    display: inline-flex;
    flex: 0 0 auto;
    cursor: pointer;
}
body.settings-page .settings-switch input {
    position: absolute;
    width: 1px;
    height: 1px;
    opacity: 0;
    pointer-events: none;
}
body.settings-page .settings-switch-track {
    display: block;
    width: 44px;
    height: 24px;
    border-radius: 999px;
    background: var(--st-line-strong);
    transition: background .2s ease;
}
body.settings-page .settings-switch-track span {
    display: block;
    width: 18px;
    height: 18px;
    margin: 3px;
    border-radius: 50%;
    background: #fff;
    box-shadow: 0 1px 4px rgba(0, 0, 0, .24);
    transition: transform .2s ease;
}
body.settings-page .settings-switch input:checked + .settings-switch-track {
    background: var(--st-green);
}
body.settings-page .settings-switch input:checked + .settings-switch-track span {
    transform: translateX(20px);
}
body.settings-page .settings-switch input:focus-visible + .settings-switch-track {
    outline: 3px solid rgba(169, 107, 67, .28);
    outline-offset: 2px;
}
@media (max-width: 1050px) {
    body.settings-page .security-overview-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
@media (max-width: 900px) {
    body.settings-page .settings-security-layout {
        grid-template-columns: 1fr;
    }
    body.settings-page .settings-strength-card {
        max-width: 520px;
    }
}
@media (max-width: 720px) {
    body.settings-page .settings-page-wrap,
    body.settings-page .settings-shell {
        gap: 15px;
    }
    body.settings-page .settings-card {
        border-radius: 17px;
    }
    body.settings-page .settings-card-head,
    body.settings-page .settings-card-body {
        padding-left: 18px;
        padding-right: 18px;
    }
    body.settings-page .settings-card-head {
        flex-wrap: wrap;
    }
    body.settings-page .settings-card-actions {
        width: 100%;
    }
    body.settings-page .settings-card-actions form {
        width: 100%;
    }
    body.settings-page .settings-card-actions .settings-btn-danger {
        width: 100%;
    }
    body.settings-page .settings-table-wrap {
        overflow: visible;
        border: 0;
        border-radius: 0;
        background: transparent;
    }
    body.settings-page .settings-activity-table {
        min-width: 0;
        table-layout: auto;
    }
    body.settings-page .settings-activity-table colgroup,
    body.settings-page .settings-activity-table thead {
        display: none;
    }
    body.settings-page .settings-activity-table,
    body.settings-page .settings-activity-table tbody,
    body.settings-page .settings-activity-table tr,
    body.settings-page .settings-activity-table td {
        display: block;
        width: 100%;
    }
    body.settings-page .settings-activity-table tbody tr {
        margin-bottom: 10px;
        padding: 14px 15px;
        border: 1px solid var(--st-line);
        border-radius: 12px;
        background: var(--st-surface-soft);
    }
    body.settings-page .settings-activity-table tbody tr:last-child {
        margin-bottom: 0;
    }
    body.settings-page .settings-activity-table td {
        padding: 0;
        border: 0;
    }
    body.settings-page .settings-activity-table td + td {
        margin-top: 10px;
        padding-top: 10px;
        border-top: 1px dashed var(--st-line);
    }
    body.settings-page .settings-activity-table td[data-label]::before {
        content: attr(data-label);
        display: block;
        margin-bottom: 3px;
        color: var(--st-muted);
        font-size: 9px;
        font-weight: 800;
        letter-spacing: .08em;
        text-transform: uppercase;
    }
    body.settings-page .settings-activity-table tbody tr:hover td {
        background: transparent;
    }
    body.settings-page .activity-description-text {
        display: block;
        overflow: visible;
        -webkit-line-clamp: unset;
    }
    body.settings-page .settings-field-grid,
    body.settings-page .settings-pref-grid {
        grid-template-columns: 1fr;
    }
    body.settings-page .session-card {
        grid-template-columns: 1fr;
        gap: 14px;
        padding: 16px;
    }
    body.settings-page .session-actions {
        justify-content: flex-start;
        padding-left: 56px;
    }
    body.settings-page .session-actions .settings-btn-danger {
        width: auto;
    }
    body.settings-page .settings-pref-row {
        align-items: flex-start;
    }
    body.settings-page .settings-switch-wrap {
        margin-left: auto;
    }
    body.settings-page .settings-form-actions {
        align-items: stretch;
    }
    body.settings-page .settings-form-actions .settings-btn-primary {
        width: 100%;
    }
}
@media (max-width: 560px) {
    body.settings-page .settings-hero h1 {
        font-size: 28px;
    }
    body.settings-page .settings-card-title {
        gap: 11px;
    }
    body.settings-page .settings-card-icon {
        width: 39px;
        height: 39px;
    }
    body.settings-page .security-overview-grid {
        grid-template-columns: 1fr;
    }
    body.settings-page .security-metric {
        min-height: 0;
    }
    body.settings-page .settings-pref-card,
    body.settings-page .settings-pref-row {
        padding: 15px;
    }
    body.settings-page .settings-pref-row {
        flex-wrap: wrap;
    }
    body.settings-page .settings-switch-wrap {
        width: 100%;
        justify-content: space-between;
        padding-left: 54px;
    }
    body.settings-page .session-details {
        grid-template-columns: 1fr;
    }
    body.settings-page .session-actions {
        padding-left: 0;
    }
    body.settings-page .settings-pagination {
        align-items: flex-start;
        flex-direction: column;
    }
    body.settings-page .settings-pagination-actions,
    body.settings-page .settings-page-btn {
        width: 100%;
    }
}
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
    var password = document.getElementById('new_password'), confirm = document.getElementById('confirm_password'), form = document.getElementById('settingsPasswordForm'), fill = document.getElementById('passwordStrengthFill'), label = document.getElementById('passwordStrengthLabel'), strengthCard = document.querySelector('.settings-strength-card');
    var reqs = {length:function(v){return v.length>=8;},upper:function(v){return /[A-Z]/.test(v);},lower:function(v){return /[a-z]/.test(v);},number:function(v){return /[0-9]/.test(v);},special:function(v){return /[^A-Za-z0-9]/.test(v);}};
    function updateStrength(){ if(!password) return; var v=password.value||'', met=0; Object.keys(reqs).forEach(function(k){ var ok=reqs[k](v); if(ok) met++; var item=document.querySelector('[data-rule="'+k+'"]'); if(item){item.classList.toggle('met',ok); var icon=item.querySelector('.req-icon'); if(icon) icon.textContent=ok?'✓':'•';}}); var pct=(met/5)*100, state=met<=2?'weak':(met<=4?'good':'strong'); if(fill){fill.style.width=pct+'%'; fill.style.background='';} if(label){label.textContent=state==='weak'?'Weak':(state==='good'?'Good':'Strong'); label.dataset.state=state;} if(strengthCard){strengthCard.dataset.strength=state;} }
    if (password) { password.addEventListener('input', updateStrength); updateStrength(); }
    if (form) { form.addEventListener('submit', function(e){ var v=password.value||''; var allMet=Object.keys(reqs).every(function(k){return reqs[k](v);}); if(!allMet){e.preventDefault(); alert('Please meet all password requirements.'); return;} if(v!==confirm.value){e.preventDefault(); alert('Password confirmation does not match.'); } }); }
    document.querySelectorAll('.settings-switch input').forEach(function(input){ var row=input.closest('.settings-pref-row'), state=row?row.querySelector('.settings-switch-state'):null; function sync(){ if(state) state.textContent=input.checked?'Enabled':'Disabled'; } input.addEventListener('change', sync); sync(); });
})();
</script>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
