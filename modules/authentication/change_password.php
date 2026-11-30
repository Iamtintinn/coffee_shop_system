<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

if (!isLoggedIn()) {
    redirect(BASE_URL . '/modules/authentication/login.php');
}

if (empty($_SESSION['must_change_password'])) {
    redirect(BASE_URL . '/modules/dashboard/dashboard.php');
}

if (empty($_SESSION['change_password_csrf'])) {
    $_SESSION['change_password_csrf'] = bin2hex(random_bytes(32));
}

function passwordRequirements(string $password): array
{
    return [
        'length' => strlen($password) >= 8,
        'upper' => (bool) preg_match('/[A-Z]/', $password),
        'lower' => (bool) preg_match('/[a-z]/', $password),
        'number' => (bool) preg_match('/[0-9]/', $password),
        'special' => (bool) preg_match('/[^A-Za-z0-9]/', $password),
    ];
}

function passwordMeetsRequirements(string $password): bool
{
    foreach (passwordRequirements($password) as $met) {
        if (!$met) {
            return false;
        }
    }
    return true;
}

$error = '';
$userId = (int) $_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string) ($_POST['csrf_token'] ?? '');
    $newPassword = (string) ($_POST['new_password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    if (empty($_SESSION['change_password_csrf']) || !hash_equals($_SESSION['change_password_csrf'], $csrf)) {
        $error = 'Your session expired. Please try again.';
    } elseif ($newPassword === '' || $confirmPassword === '') {
        $error = 'Please enter and confirm your new password.';
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'Password confirmation does not match.';
    } elseif (!passwordMeetsRequirements($newPassword)) {
        $error = 'New password does not meet the required strength criteria.';
    } else {
        $stmt = $pdo->prepare('SELECT password FROM users WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $user = $stmt->fetch();

        if (!$user) {
            logout();
        } elseif (password_verify($newPassword, $user['password'])) {
            $error = 'New password must not be the same as your temporary password.';
        } else {
            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare('UPDATE users SET password = ?, must_change_password = 0 WHERE user_id = ?');
            $stmt->execute([$hash, $userId]);

            session_regenerate_id(true);
            $_SESSION['must_change_password'] = 0;
            ensureSessionToken();
            registerUserSession($pdo, $userId);
            logActivity($pdo, $userId, 'password_change', 'Password changed during first-login requirement.');
            unset($_SESSION['change_password_csrf']);
            setMessage('Password updated successfully. Welcome!');
            redirect(BASE_URL . '/modules/dashboard/dashboard.php');
        }
    }
}

$page_title = 'Change Password';
$body_class = 'login-split-body';
require_once __DIR__ . '/../../includes/header.php';
?>
<div class="login-split-page">
    <div class="login-split-card">
        <div class="login-brand-panel">
            <div class="login-brand-logo">
                <div class="login-brand-mark">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                </div>
                <div><h1><?= APP_NAME ?></h1><p>Account Security</p></div>
            </div>
            <div class="login-brand-message">
                <h2>Secure your<br>account.</h2>
                <p>Your account was created with a temporary password. Set a strong personal password before continuing.</p>
            </div>
        </div>
        <div class="login-form-panel">
            <div class="login-form-inner">
                <h2>Change Password</h2>
                <p class="login-subtitle">Welcome! For your account security, please create a new password before continuing.</p>

                <?php if ($error): ?>
                    <div class="flash-message error"><span class="msg-icon"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg></span><span><?= htmlspecialchars($error) ?></span></div>
                <?php endif; ?>

                <form method="POST" action="" id="changePasswordForm" novalidate>
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['change_password_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                    <div class="form-group">
                        <label for="new_password">New Password</label>
                        <div class="input-wrapper">
                            <input type="password" id="new_password" name="new_password" required minlength="8" autocomplete="new-password">
                            <button type="button" class="toggle-password" data-toggle-password="new_password" aria-label="Show or hide password">
                                <svg class="eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                <svg class="eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                            </button>
                        </div>
                    </div>

                    <div class="form-group">
                        <label for="confirm_password">Confirm New Password</label>
                        <div class="input-wrapper">
                            <input type="password" id="confirm_password" name="confirm_password" required minlength="8" autocomplete="new-password">
                            <button type="button" class="toggle-password" data-toggle-password="confirm_password" aria-label="Show or hide password">
                                <svg class="eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                <svg class="eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                            </button>
                        </div>
                    </div>

                    <div class="password-strength-card" aria-live="polite">
                        <div class="password-strength-header"><span>Password strength</span><span id="passwordStrengthLabel">Weak</span></div>
                        <div class="password-strength-bar"><div id="passwordStrengthFill"></div></div>
                        <ul class="password-requirements" id="passwordRequirements">
                            <li data-rule="length"><span class="req-icon">•</span>At least 8 characters</li>
                            <li data-rule="upper"><span class="req-icon">•</span>One uppercase letter</li>
                            <li data-rule="lower"><span class="req-icon">•</span>One lowercase letter</li>
                            <li data-rule="number"><span class="req-icon">•</span>One number</li>
                            <li data-rule="special"><span class="req-icon">•</span>One special character</li>
                        </ul>
                    </div>

                    <button type="submit" class="btn-primary" id="changePasswordBtn"><span class="btn-text">Save New Password</span><div class="spinner"></div></button>
                </form>
                <p class="login-copyright"><a href="<?= BASE_URL ?>/modules/authentication/logout.php">Sign out</a></p>
            </div>
        </div>
    </div>
</div>
<style>
.password-strength-card{margin:0 0 18px;padding:14px;border:1px solid var(--border-light,#eadfce);border-radius:12px;background:#fffaf5}
.password-strength-header{display:flex;justify-content:space-between;font-size:13px;font-weight:600;color:var(--coffee-dark,#3b2416);margin-bottom:8px}
.password-strength-bar{height:8px;background:#efe3d3;border-radius:999px;overflow:hidden;margin-bottom:10px}
#passwordStrengthFill{height:100%;width:0%;background:#c0392b;transition:width .2s ease,background .2s ease}
.password-requirements{list-style:none;padding:0;margin:0;display:grid;gap:6px;font-size:13px}
.password-requirements li{color:#b04a4a;display:flex;gap:8px;align-items:center}
.password-requirements li.met{color:#2e7d32}
.password-requirements .req-icon{width:16px;display:inline-flex;justify-content:center;font-weight:700}
</style>
<script>
(function () {
    var password = document.getElementById('new_password');
    var confirm = document.getElementById('confirm_password');
    var form = document.getElementById('changePasswordForm');
    var fill = document.getElementById('passwordStrengthFill');
    var label = document.getElementById('passwordStrengthLabel');
    var reqs = {
        length: function (v) { return v.length >= 8; },
        upper: function (v) { return /[A-Z]/.test(v); },
        lower: function (v) { return /[a-z]/.test(v); },
        number: function (v) { return /[0-9]/.test(v); },
        special: function (v) { return /[^A-Za-z0-9]/.test(v); }
    };

    function updateStrength() {
        var v = password.value || '';
        var met = 0;
        Object.keys(reqs).forEach(function (key) {
            var ok = reqs[key](v);
            if (ok) met++;
            var item = document.querySelector('[data-rule="' + key + '"]');
            if (item) {
                item.classList.toggle('met', ok);
                var icon = item.querySelector('.req-icon');
                if (icon) icon.textContent = ok ? '✓' : '•';
            }
        });
        var pct = (met / 5) * 100;
        fill.style.width = pct + '%';
        fill.style.background = met <= 2 ? '#c0392b' : (met <= 4 ? '#d97706' : '#2e7d32');
        label.textContent = met <= 2 ? 'Weak' : (met <= 4 ? 'Good' : 'Strong');
        label.style.color = fill.style.background;
    }

    document.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.getAttribute('data-toggle-password'));
            if (!input) return;
            var type = input.getAttribute('type') === 'password' ? 'text' : 'password';
            input.setAttribute('type', type);
            btn.querySelector('.eye-open').style.display = type === 'password' ? '' : 'none';
            btn.querySelector('.eye-closed').style.display = type === 'text' ? '' : 'none';
        });
    });

    password.addEventListener('input', updateStrength);
    updateStrength();

    form.addEventListener('submit', function (e) {
        var v = password.value || '';
        var allMet = Object.keys(reqs).every(function (k) { return reqs[k](v); });
        if (!allMet) {
            e.preventDefault();
            alert('Please meet all password requirements before continuing.');
            return;
        }
        if (v !== confirm.value) {
            e.preventDefault();
            alert('Password confirmation does not match.');
            return;
        }
        var btn = document.getElementById('changePasswordBtn');
        btn.classList.add('loading');
        btn.disabled = true;
    });
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
