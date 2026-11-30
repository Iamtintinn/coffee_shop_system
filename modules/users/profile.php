<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/auth.php';
requireLogin();

function profileCsrfToken(): string
{
    if (empty($_SESSION['profile_csrf_token'])) {
        $_SESSION['profile_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['profile_csrf_token'];
}

function profileCsrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(profileCsrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyProfileCsrf(string $token): bool
{
    return !empty($_SESSION['profile_csrf_token']) && hash_equals($_SESSION['profile_csrf_token'], $token);
}

function setProfileNotice(string $message, string $type = 'success'): void
{
    $_SESSION['profile_notice'] = ['message' => $message, 'type' => $type];
}

function pullProfileNotice(): ?array
{
    if (!isset($_SESSION['profile_notice'])) {
        return null;
    }
    $notice = $_SESSION['profile_notice'];
    unset($_SESSION['profile_notice']);
    return is_array($notice) ? $notice : ['message' => (string) $notice, 'type' => 'success'];
}

function profilePasswordRequirements(string $password): array
{
    return [
        'length' => strlen($password) >= 8,
        'upper' => (bool) preg_match('/[A-Z]/', $password),
        'lower' => (bool) preg_match('/[a-z]/', $password),
        'number' => (bool) preg_match('/[0-9]/', $password),
        'special' => (bool) preg_match('/[^A-Za-z0-9]/', $password),
    ];
}

function profilePasswordMeetsRequirements(string $password): bool
{
    foreach (profilePasswordRequirements($password) as $met) {
        if (!$met) return false;
    }
    return true;
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
$stmt = $pdo->prepare('SELECT * FROM users WHERE user_id = ? LIMIT 1');
$stmt->execute([$userId]);
$user = $stmt->fetch();
if (!$user) {
    logout();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $csrf = (string) ($_POST['csrf_token'] ?? '');
    if (!verifyProfileCsrf($csrf)) {
        setProfileNotice('Your session expired. Please try again.', 'error');
        redirect(BASE_URL . '/modules/users/profile.php');
    }

    if ($action === 'update_profile') {
        $firstName = trim((string) ($_POST['first_name'] ?? ''));
        $middleName = trim((string) ($_POST['middle_name'] ?? ''));
        $lastName = trim((string) ($_POST['last_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $phone = trim((string) ($_POST['contact_number'] ?? ''));

        $errors = [];
        if ($firstName === '') $errors[] = 'First name is required.';
        if ($lastName === '') $errors[] = 'Last name is required.';
        if (strlen($firstName) > 50 || strlen($middleName) > 50 || strlen($lastName) > 50) $errors[] = 'Name fields must not exceed 50 characters.';
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'A valid email address is required.';
        if (strlen($email) > 100) $errors[] = 'Email address must not exceed 100 characters.';
        if ($phone !== '' && strlen($phone) > 20) $errors[] = 'Contact number must not exceed 20 characters.';

        if (empty($errors)) {
            $stmt = $pdo->prepare('SELECT user_id FROM users WHERE email = ? AND user_id <> ? LIMIT 1');
            $stmt->execute([$email, $userId]);
            if ($stmt->fetch()) {
                $errors[] = 'Email address is already in use by another account.';
            }
        }

        $profileImage = $user['profile_image'];
        if (empty($errors) && isset($_FILES['profile_image']) && $_FILES['profile_image']['error'] !== UPLOAD_ERR_NO_FILE) {
            $file = $_FILES['profile_image'];
            if ($file['error'] !== UPLOAD_ERR_OK) {
                $errors[] = 'Failed to upload profile image.';
            } else {
                $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime = $finfo ? finfo_file($finfo, $file['tmp_name']) : mime_content_type($file['tmp_name']);
                if ($finfo) finfo_close($finfo);
                if (!isset($allowed[$mime])) {
                    $errors[] = 'Profile image must be a JPG, PNG, or WEBP file.';
                } elseif ($file['size'] > 2 * 1024 * 1024) {
                    $errors[] = 'Profile image must be 2MB or smaller.';
                } else {
                    $ext = $allowed[$mime];
                    $filename = 'profile_' . $userId . '_' . time() . '.' . $ext;
                    $destDir = __DIR__ . '/../../uploads/profiles';
                    if (!is_dir($destDir)) mkdir($destDir, 0755, true);
                    $dest = $destDir . '/' . $filename;
                    if (move_uploaded_file($file['tmp_name'], $dest)) {
                        if (!empty($profileImage)) {
                            $oldPath = __DIR__ . '/../../' . ltrim($profileImage, '/');
                            if (is_file($oldPath)) @unlink($oldPath);
                        }
                        $profileImage = 'uploads/profiles/' . $filename;
                    } else {
                        $errors[] = 'Failed to save profile image.';
                    }
                }
            }
        }

        if (empty($errors)) {
            $fullName = trim(implode(' ', array_filter([$firstName, $middleName, $lastName])));
            $stmt = $pdo->prepare('UPDATE users SET first_name=?, middle_name=?, last_name=?, full_name=?, email=?, phone=?, profile_image=? WHERE user_id=?');
            $stmt->execute([
                $firstName,
                $middleName !== '' ? $middleName : null,
                $lastName,
                $fullName,
                $email,
                $phone !== '' ? $phone : null,
                $profileImage,
                $userId,
            ]);
            $_SESSION['full_name'] = $fullName;
            $_SESSION['username'] = $user['username'];
            $_SESSION['profile_image'] = $profileImage;
            logActivity($pdo, $userId, 'profile_update', 'Profile information updated.');
            setProfileNotice('Profile updated successfully.');
        } else {
            setProfileNotice(implode(' ', $errors), 'error');
        }
        redirect(BASE_URL . '/modules/users/profile.php');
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
        } elseif (!profilePasswordMeetsRequirements($new)) {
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
            logActivity($pdo, $userId, 'password_change', 'Password changed from profile page.');
            setProfileNotice('Password changed successfully.');
        } else {
            setProfileNotice(implode(' ', $errors), 'error');
        }
        redirect(BASE_URL . '/modules/users/profile.php');
    }
}

$stmt = $pdo->prepare('SELECT * FROM users WHERE user_id = ? LIMIT 1');
$stmt->execute([$userId]);
$user = $stmt->fetch();
$notice = pullProfileNotice();

$displayName = trim(implode(' ', array_filter([$user['first_name'] ?? '', $user['middle_name'] ?? '', $user['last_name'] ?? ''])));
if ($displayName === '') $displayName = $user['full_name'] ?: $user['username'];
$initial = strtoupper(substr($displayName !== '' ? $displayName : $user['username'], 0, 1));
$profileImageUrl = '';
if (!empty($user['profile_image'])) {
    $profileImageUrl = BASE_URL . '/' . ltrim($user['profile_image'], '/');
}

$page_title = 'My Profile';
require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<div class="page-header">
    <div class="page-header-left">
        <h1>My Profile</h1>
        <p>Manage your personal account information and password</p>
        <div class="page-header-accent"></div>
    </div>
</div>

<?php if ($notice): ?>
    <div class="flash-message <?= ($notice['type'] ?? 'success') === 'error' ? 'error' : 'success' ?>">
        <span class="msg-icon">
            <?php if (($notice['type'] ?? 'success') === 'error'): ?>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
            <?php else: ?>
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
            <?php endif; ?>
        </span>
        <?= htmlspecialchars($notice['message'] ?? '') ?>
    </div>
<?php endif; ?>

<div class="profile-grid">
    <div class="card profile-overview-card">
        <div class="card-body" style="text-align:center;padding:28px 24px;">
            <div class="profile-avatar-wrap">
                <?php if ($profileImageUrl): ?>
                    <img src="<?= htmlspecialchars($profileImageUrl) ?>" alt="Profile picture" class="profile-avatar-img">
                <?php else: ?>
                    <div class="profile-avatar-fallback"><?= htmlspecialchars($initial) ?></div>
                <?php endif; ?>
            </div>
            <h2 style="margin:14px 0 4px;font-size:22px;"><?= htmlspecialchars($displayName) ?></h2>
            <p class="supplier-meta" style="margin-bottom:10px;">@<?= htmlspecialchars($user['username']) ?></p>
            <div style="display:flex;gap:8px;justify-content:center;flex-wrap:wrap;margin-bottom:14px;">
                <span class="badge <?= $user['role'] === 'admin' ? 'badge-admin' : ($user['role'] === 'manager' ? 'badge-pending' : 'badge-instock') ?>"><?= htmlspecialchars(ucfirst($user['role'])) ?></span>
                <span class="badge <?= $user['status'] === 'active' ? 'badge-instock' : 'badge-inactive' ?>"><?= htmlspecialchars(ucfirst($user['status'])) ?></span>
            </div>
            <p class="supplier-meta" style="margin-bottom:16px;"><?= htmlspecialchars($user['email']) ?></p>
            <button type="button" class="btn-primary" id="toggleEditProfileBtn" style="width:auto;">Edit Profile</button>
        </div>
    </div>

    <div class="card profile-details-card">
        <div class="card-header"><div class="card-header-left"><h2>Account Information</h2></div></div>
        <div class="card-body">
            <div class="profile-info-grid">
                <div class="profile-info-item"><span class="profile-info-label">User ID</span><span class="profile-info-value">#<?= (int) $user['user_id'] ?></span></div>
                <div class="profile-info-item"><span class="profile-info-label">Username</span><span class="profile-info-value"><?= htmlspecialchars($user['username']) ?></span></div>
                <div class="profile-info-item"><span class="profile-info-label">Assigned Role</span><span class="profile-info-value"><?= htmlspecialchars(ucfirst($user['role'])) ?></span></div>
                <div class="profile-info-item"><span class="profile-info-label">Account Status</span><span class="profile-info-value"><?= htmlspecialchars(ucfirst($user['status'])) ?></span></div>
                <div class="profile-info-item"><span class="profile-info-label">Account Created</span><span class="profile-info-value"><?= $user['created_at'] ? date('M j, Y g:i A', strtotime($user['created_at'])) : '—' ?></span></div>
                <div class="profile-info-item"><span class="profile-info-label">Last Login</span><span class="profile-info-value"><?= !empty($user['last_login']) ? date('M j, Y g:i A', strtotime($user['last_login'])) : 'Not tracked yet' ?></span></div>
            </div>
            <p class="supplier-meta" style="margin-top:14px;">Role and permissions are managed by administrators and cannot be changed here.</p>
        </div>
    </div>
</div>

<div class="card card-full" id="editProfileCard" style="display:none;margin-bottom:24px;">
    <div class="card-header"><div class="card-header-left"><h2>Personal Information</h2></div></div>
    <div class="card-body">
        <form method="post" action="<?= BASE_URL ?>/modules/users/profile.php" enctype="multipart/form-data" class="modal-form" style="padding:0;">
            <?= profileCsrfField() ?>
            <input type="hidden" name="action" value="update_profile">
            <div class="form-grid">
                <div class="form-group"><label for="first_name">First Name</label><input type="text" id="first_name" name="first_name" maxlength="50" value="<?= htmlspecialchars($user['first_name'] ?? '') ?>" required></div>
                <div class="form-group"><label for="middle_name">Middle Name <span class="supplier-meta">(optional)</span></label><input type="text" id="middle_name" name="middle_name" maxlength="50" value="<?= htmlspecialchars($user['middle_name'] ?? '') ?>"></div>
                <div class="form-group"><label for="last_name">Last Name</label><input type="text" id="last_name" name="last_name" maxlength="50" value="<?= htmlspecialchars($user['last_name'] ?? '') ?>" required></div>
                <div class="form-group"><label for="email">Email Address</label><input type="email" id="email" name="email" maxlength="100" value="<?= htmlspecialchars($user['email'] ?? '') ?>" required></div>
                <div class="form-group"><label for="contact_number">Contact Number</label><input type="text" id="contact_number" name="contact_number" maxlength="20" value="<?= htmlspecialchars($user['phone'] ?? '') ?>"></div>
                <div class="form-group"><label for="profile_image">Profile Picture</label><input type="file" id="profile_image" name="profile_image" accept="image/jpeg,image/png,image/webp"><span class="supplier-meta">JPG, PNG, or WEBP. Max 2MB.</span></div>
            </div>
            <div style="display:flex;gap:10px;justify-content:flex-end;margin-top:16px;">
                <button type="button" class="btn-outline" id="cancelEditProfileBtn" style="width:auto;">Cancel</button>
                <button type="submit" class="btn-primary" style="width:auto;">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<div class="card card-full">
    <div class="card-header"><div class="card-header-left"><h2>Change Password</h2></div></div>
    <div class="card-body">
        <form method="post" action="<?= BASE_URL ?>/modules/users/profile.php" id="profilePasswordForm" class="modal-form" style="padding:0;max-width:720px;">
            <?= profileCsrfField() ?>
            <input type="hidden" name="action" value="change_password">
            <div class="form-grid">
                <div class="form-group full">
                    <label for="current_password">Current Password</label>
                    <div class="input-wrapper"><input type="password" id="current_password" name="current_password" required autocomplete="current-password"><button type="button" class="toggle-password" data-toggle-password="current_password" aria-label="Show or hide password"><svg class="eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg><svg class="eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg></button></div>
                </div>
                <div class="form-group">
                    <label for="new_password">New Password</label>
                    <div class="input-wrapper"><input type="password" id="new_password" name="new_password" required minlength="8" autocomplete="new-password"><button type="button" class="toggle-password" data-toggle-password="new_password" aria-label="Show or hide password"><svg class="eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg><svg class="eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg></button></div>
                </div>
                <div class="form-group">
                    <label for="confirm_password">Confirm New Password</label>
                    <div class="input-wrapper"><input type="password" id="confirm_password" name="confirm_password" required minlength="8" autocomplete="new-password"><button type="button" class="toggle-password" data-toggle-password="confirm_password" aria-label="Show or hide password"><svg class="eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg><svg class="eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="display:none;"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/><path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/><line x1="1" y1="1" x2="23" y2="23"/></svg></button></div>
                </div>
            </div>
            <div class="password-strength-card" aria-live="polite" style="margin-top:14px;">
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
            <div style="display:flex;justify-content:flex-end;margin-top:16px;"><button type="submit" class="btn-primary" style="width:auto;">Update Password</button></div>
        </form>
    </div>
</div>

<style>
.profile-grid{display:grid;grid-template-columns:320px minmax(0,1fr);gap:20px;margin-bottom:24px}
.profile-avatar-wrap{width:112px;height:112px;margin:0 auto;border-radius:50%;overflow:hidden;background:linear-gradient(135deg,#5a3825,#8b5a2b);display:flex;align-items:center;justify-content:center;box-shadow:0 8px 24px rgba(74,44,24,.18)}
.profile-avatar-img{width:100%;height:100%;object-fit:cover}
.profile-avatar-fallback{color:#fff7ef;font-size:42px;font-weight:700}
.profile-info-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.profile-info-item{padding:14px;border:1px solid var(--border-light,#eadfce);border-radius:12px;background:#fffaf5}
.profile-info-label{display:block;font-size:12px;color:#7a6555;margin-bottom:4px;text-transform:uppercase;letter-spacing:.04em}
.profile-info-value{font-weight:600;color:#3b2416;word-break:break-word}
.password-strength-card{margin:0 0 8px;padding:14px;border:1px solid var(--border-light,#eadfce);border-radius:12px;background:#fffaf5}
.password-strength-header{display:flex;justify-content:space-between;font-size:13px;font-weight:600;color:var(--coffee-dark,#3b2416);margin-bottom:8px}
.password-strength-bar{height:8px;background:#efe3d3;border-radius:999px;overflow:hidden;margin-bottom:10px}
#passwordStrengthFill{height:100%;width:0%;background:#c0392b;transition:width .2s ease,background .2s ease}
.password-requirements{list-style:none;padding:0;margin:0;display:grid;gap:6px;font-size:13px}
.password-requirements li{color:#b04a4a;display:flex;gap:8px;align-items:center}
.password-requirements li.met{color:#2e7d32}
.password-requirements .req-icon{width:16px;display:inline-flex;justify-content:center;font-weight:700}
@media (max-width: 900px){.profile-grid{grid-template-columns:1fr}.profile-info-grid{grid-template-columns:1fr 1fr}}
@media (max-width: 640px){.profile-info-grid{grid-template-columns:1fr}}
</style>
<script>
(function () {
    var editBtn = document.getElementById('toggleEditProfileBtn');
    var cancelBtn = document.getElementById('cancelEditProfileBtn');
    var editCard = document.getElementById('editProfileCard');
    function openEdit() { if (editCard) { editCard.style.display = ''; editCard.scrollIntoView({behavior:'smooth', block:'start'}); } }
    function closeEdit() { if (editCard) { editCard.style.display = 'none'; } }
    if (editBtn) editBtn.addEventListener('click', openEdit);
    if (cancelBtn) cancelBtn.addEventListener('click', closeEdit);

    document.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.getAttribute('data-toggle-password'));
            if (!input) return;
            var type = input.getAttribute('type') === 'password' ? 'text' : 'password';
            input.setAttribute('type', type);
            var open = btn.querySelector('.eye-open');
            var closed = btn.querySelector('.eye-closed');
            if (open) open.style.display = type === 'password' ? '' : 'none';
            if (closed) closed.style.display = type === 'text' ? '' : 'none';
        });
    });

    var password = document.getElementById('new_password');
    var confirm = document.getElementById('confirm_password');
    var form = document.getElementById('profilePasswordForm');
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
        if (!password) return;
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
        if (fill) { fill.style.width = pct + '%'; fill.style.background = met <= 2 ? '#c0392b' : (met <= 4 ? '#d97706' : '#2e7d32'); }
        if (label) { label.textContent = met <= 2 ? 'Weak' : (met <= 4 ? 'Good' : 'Strong'); label.style.color = fill ? fill.style.background : ''; }
    }
    if (password) { password.addEventListener('input', updateStrength); updateStrength(); }
    if (form) {
        form.addEventListener('submit', function (e) {
            var v = password.value || '';
            var allMet = Object.keys(reqs).every(function (k) { return reqs[k](v); });
            if (!allMet) { e.preventDefault(); alert('Please meet all password requirements.'); return; }
            if (v !== confirm.value) { e.preventDefault(); alert('Password confirmation does not match.'); }
        });
    }
})();
</script>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
