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

    if ($action === 'update_username') {
        $username = trim((string) ($_POST['username'] ?? ''));
        $errors = [];
        if ($username === '') {
            $errors[] = 'Username is required.';
        } elseif (strlen($username) > 50) {
            $errors[] = 'Username must not exceed 50 characters.';
        } elseif (!preg_match('/^[A-Za-z0-9._-]+$/', $username)) {
            $errors[] = 'Username may only contain letters, numbers, dots, underscores, and hyphens.';
        } else {
            $stmt = $pdo->prepare('SELECT user_id FROM users WHERE username = ? AND user_id <> ? LIMIT 1');
            $stmt->execute([$username, $userId]);
            if ($stmt->fetch()) {
                $errors[] = 'A user with this username already exists.';
            }
        }

        if (empty($errors)) {
            $stmt = $pdo->prepare('UPDATE users SET username = ? WHERE user_id = ?');
            $stmt->execute([$username, $userId]);
            $_SESSION['username'] = $username;
            logActivity($pdo, $userId, 'profile_update', 'Username updated.');
            setProfileNotice('Your username was updated successfully.');
        } else {
            setProfileNotice(implode(' ', $errors), 'error');
        }
        redirect(BASE_URL . '/modules/users/profile.php');
    } elseif ($action === 'update_profile') {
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

}

$stmt = $pdo->prepare('SELECT * FROM users WHERE user_id = ? LIMIT 1');
$stmt->execute([$userId]);
$user = $stmt->fetch();
$notice = pullProfileNotice();

$fullName = trim(implode(' ', array_filter([$user['first_name'] ?? '', $user['middle_name'] ?? '', $user['last_name'] ?? ''])));
if ($fullName === '') $fullName = trim((string) ($user['full_name'] ?? ''));
$displayName = $fullName !== '' ? $fullName : (string) ($user['username'] ?? '');
$initial = strtoupper(substr($displayName !== '' ? $displayName : $user['username'], 0, 1));
$profileImageUrl = '';
if (!empty($user['profile_image'])) {
    $profileImageUrl = BASE_URL . '/' . ltrim($user['profile_image'], '/');
}
$createdAt = !empty($user['created_at']) ? new DateTimeImmutable((string) $user['created_at']) : null;
$membershipDays = $createdAt ? max(0, (int) $createdAt->diff(new DateTimeImmutable('today'))->format('%r%a')) : null;
$lastProfileUpdateStmt = $pdo->prepare("SELECT created_at FROM activity_logs WHERE user_id = ? AND action = 'profile_update' ORDER BY created_at DESC, log_id DESC LIMIT 1");
$lastProfileUpdateStmt->execute([$userId]);
$lastProfileUpdate = $lastProfileUpdateStmt->fetchColumn() ?: null;
$activityStmt = $pdo->prepare('SELECT action, description, created_at FROM activity_logs WHERE user_id = ? ORDER BY created_at DESC, log_id DESC LIMIT 5');
$activityStmt->execute([$userId]);
$recentActivity = $activityStmt->fetchAll();

$page_title = 'My Profile';
require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<div class="profile-page">
    <div class="page-header profile-page-header">
        <div class="page-header-left">
            <h1>My Profile</h1>
            <p>Your account overview, personal details, and recent activity</p>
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

    <section class="card account-profile-hero" aria-label="Profile overview">
        <div class="account-profile-main">
            <div class="account-profile-avatar">
                <?php if ($profileImageUrl): ?>
                    <img src="<?= htmlspecialchars($profileImageUrl) ?>" alt="Profile picture">
                <?php else: ?>
                    <span><?= htmlspecialchars($initial) ?></span>
                <?php endif; ?>
            </div>
            <div class="account-profile-copy">
                <span class="account-eyebrow">BREW &amp; BEAN ACCOUNT</span>
                <h2><?= htmlspecialchars($displayName) ?></h2>
                <p>@<?= htmlspecialchars($user['username'] ?: 'Not provided') ?></p>
                <p><?= htmlspecialchars($user['email'] ?: 'Not provided') ?></p>
            </div>
        </div>
        <div class="account-profile-meta">
            <div class="account-profile-badges">
                <span class="account-role-badge"><?= htmlspecialchars(ucfirst((string) ($user['role'] ?? 'Unknown'))) ?></span>
                <span class="account-status-badge <?= ($user['status'] ?? '') === 'active' ? 'is-active' : 'is-inactive' ?>">
                    <span class="account-status-dot"></span>
                    <?= htmlspecialchars(ucfirst((string) ($user['status'] ?? 'Unknown'))) ?>
                </span>
            </div>
            <div class="account-created-note">
                <span class="account-meta-label">Member since</span>
                <strong><?= $createdAt ? htmlspecialchars($createdAt->format('M j, Y')) : 'Not provided' ?></strong>
            </div>
        </div>
    </section>

    <section class="card account-username-editor">
        <details>
            <summary>Edit your username</summary>
            <form method="post" class="account-username-form">
                <?= profileCsrfField() ?>
                <input type="hidden" name="action" value="update_username">
                <label>
                    <span>Username</span>
                    <input type="text" name="username" maxlength="50" pattern="[A-Za-z0-9._-]+" value="<?= htmlspecialchars((string) ($user['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" required>
                </label>
                <div class="account-username-form-actions">
                    <button type="submit" class="btn btn-primary">Save Username</button>
                </div>
            </form>
        </details>
    </section>

    <section class="account-summary-grid" aria-label="Account summary">
        <article class="card account-summary-card">
            <span class="account-summary-label">Account Type</span>
            <strong><?= htmlspecialchars(ucfirst((string) ($user['role'] ?? 'Unknown'))) ?></strong>
            <span class="account-summary-footnote">Assigned access role</span>
        </article>
        <article class="card account-summary-card account-summary-status">
            <span class="account-summary-label">Account Status</span>
            <strong><?= htmlspecialchars(ucfirst((string) ($user['status'] ?? 'Unknown'))) ?></strong>
            <span class="account-summary-footnote">Current account standing</span>
        </article>
        <article class="card account-summary-card">
            <span class="account-summary-label">User ID</span>
            <strong>#<?= (int) $user['user_id'] ?></strong>
            <span class="account-summary-footnote">System account reference</span>
        </article>
        <article class="card account-summary-card account-summary-membership">
            <span class="account-summary-label">Membership</span>
            <strong><?= $membershipDays !== null && $membershipDays >= 0 ? number_format($membershipDays) . ' days' : 'Not provided' ?></strong>
            <span class="account-summary-footnote">Since account registration</span>
        </article>
    </section>

    <div class="account-profile-content">
        <section class="card account-information-card">
            <div class="card-header">
                <div>
                    <h2>Personal Information</h2>
                    <p class="account-section-subtitle">Your profile and account details</p>
                </div>
            </div>
            <div class="card-body">
                <div class="account-information-grid">
                    <div class="account-information-item"><span>Full Name</span><strong><?= htmlspecialchars($fullName ?: 'Not provided') ?></strong></div>
                    <div class="account-information-item"><span>Email Address</span><strong><?= htmlspecialchars($user['email'] ?: 'Not provided') ?></strong></div>
                    <div class="account-information-item"><span>Contact Number</span><strong><?= htmlspecialchars($user['phone'] ?: 'Not provided') ?></strong></div>
                    <div class="account-information-item"><span>Username</span><strong><?= htmlspecialchars($user['username'] ?: 'Not provided') ?></strong></div>
                    <div class="account-information-item"><span>User ID</span><strong>#<?= (int) $user['user_id'] ?></strong></div>
                    <div class="account-information-item"><span>Account Role</span><strong><?= htmlspecialchars(ucfirst((string) ($user['role'] ?? 'Unknown'))) ?></strong></div>
                    <div class="account-information-item"><span>Account Status</span><strong><?= htmlspecialchars(ucfirst((string) ($user['status'] ?? 'Unknown'))) ?></strong></div>
                    <div class="account-information-item"><span>Account Created</span><strong><?= $createdAt ? htmlspecialchars($createdAt->format('M j, Y')) : 'Not provided' ?></strong></div>
                    <div class="account-information-item"><span>Last Login</span><strong><?= !empty($user['last_login']) ? htmlspecialchars(date('M j, Y g:i A', strtotime($user['last_login']))) : 'Not provided' ?></strong></div>
                </div>
            </div>
        </section>

        <section class="card account-activity-card">
            <div class="card-header">
                <div>
                    <h2>Account Activity</h2>
                    <p class="account-section-subtitle">Recent activity recorded for your account</p>
                </div>
            </div>
            <div class="account-activity-summary">
                <div><span>Last Login</span><strong><?= !empty($user['last_login']) ? htmlspecialchars(date('M j, Y g:i A', strtotime($user['last_login']))) : 'Not provided' ?></strong></div>
                <div><span>Last Profile Update</span><strong><?= $lastProfileUpdate ? htmlspecialchars(date('M j, Y g:i A', strtotime((string) $lastProfileUpdate))) : 'Not recorded' ?></strong></div>
                <div><span>Account Created</span><strong><?= $createdAt ? htmlspecialchars($createdAt->format('M j, Y')) : 'Not provided' ?></strong></div>
            </div>
            <div class="account-recent-activity">
                <h3>Recent Activity</h3>
                <?php if ($recentActivity): ?>
                    <ul>
                        <?php foreach ($recentActivity as $activity): ?>
                            <li>
                                <span class="account-activity-marker"></span>
                                <div>
                                    <strong><?= htmlspecialchars((string) ($activity['description'] ?: ucwords(str_replace('_', ' ', (string) $activity['action'])))) ?></strong>
                                    <time datetime="<?= htmlspecialchars((string) $activity['created_at']) ?>"><?= htmlspecialchars(date('M j, Y g:i A', strtotime((string) $activity['created_at']))) ?></time>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="account-activity-empty">No account activity has been recorded yet.</p>
                <?php endif; ?>
            </div>
        </section>
    </div>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
