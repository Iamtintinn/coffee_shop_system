<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/functions.php';

if (isLoggedIn()) {
    redirect(BASE_URL . '/modules/dashboard/dashboard.php');
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = sanitize($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if (empty($username) || empty($password)) {
        $error = 'Please enter both username and password';
    } else {
        $result = login($username, $password);
        if ($result['success']) {
            if (!empty($result['must_change_password'])) {
                redirect(BASE_URL . '/modules/authentication/change_password.php');
            }
            redirect(BASE_URL . '/modules/dashboard/dashboard.php');
        } else {
            $error = $result['message'];
        }
    }
}

$page_title = 'Login';
$body_class = 'login-split-body';
require_once __DIR__ . '/../../includes/header.php';
?>

<div class="login-split-page">
    <div class="login-split-card">
        <div class="login-brand-panel">
            <div class="login-brand-logo">
                <div class="login-brand-mark">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M18 8h1a4 4 0 0 1 0 8h-1"/>
                        <path d="M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8z"/>
                        <line x1="6" y1="1" x2="6" y2="4"/>
                        <line x1="10" y1="1" x2="10" y2="4"/>
                        <line x1="14" y1="1" x2="14" y2="4"/>
                    </svg>
                </div>
                <div>
                    <h1><?= APP_NAME ?></h1>
                    <p><?= APP_TAGLINE ?></p>
                </div>
            </div>

            <div class="login-brand-message">
                <h2>Where great coffee<br>meets great service.</h2>
                <p>Your all-in-one workspace for better brewing, smoother orders, and happier customers.</p>
                <div class="login-social-proof">
                    <div class="login-avatars">
                        <span>AM</span>
                        <span>JS</span>
                        <span>RC</span>
                    </div>
                    <span>Trusted by coffee teams<br>everywhere</span>
                </div>
            </div>
        </div>

        <div class="login-form-panel">
            <div class="login-form-inner">
                <h2>Welcome back</h2>
                <p class="login-subtitle">Sign in to your Coffee Shop workspace.</p>

                <?php if ($error): ?>
                    <div class="flash-message error">
                        <span class="msg-icon">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="10"/>
                                <line x1="15" y1="9" x2="9" y2="15"/>
                                <line x1="9" y1="9" x2="15" y2="15"/>
                            </svg>
                        </span>
                        <span><?= htmlspecialchars($error) ?></span>
                    </div>
                    
                <?php endif; ?>

                <form method="POST" action="" id="loginForm" novalidate>
                    <div class="form-group">
                        <label for="username">Email or Username</label>
                        <div class="input-wrapper">
                            <input type="text" id="username" name="username" placeholder="Enter your email or username" required autofocus>
                            <span class="input-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="2" y="4" width="20" height="16" rx="2"/>
                                    <path d="M2 7l10 7 10-7"/>
                                </svg>
                            </span>
                        </div>
                    </div>

                    <div class="form-group">
                        <div class="login-label-row">
                            <label for="password">Password</label>
                            <a href="<?= BASE_URL ?>/modules/authentication/forgot_password.php">Forgot password?</a>
                        </div>
                        <div class="input-wrapper">
                            <input type="password" id="password" name="password" placeholder="Enter your password" required>
                            <span class="input-icon">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                                    <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                                    <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                                </svg>
                            </span>
                            <button type="button" class="toggle-password" id="togglePassword" aria-label="Toggle password visibility">
                                <svg class="eye-open" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round">
                                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                                    <circle cx="12" cy="12" r="3"/>
                                </svg>
                                <svg class="eye-closed" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" style="display:none;">
                                    <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94"/>
                                    <path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19"/>
                                    <line x1="1" y1="1" x2="23" y2="23"/>
                                </svg>
                            </button>
                        </div>
                    </div>

                    <label class="login-remember">
                        <input type="checkbox" name="remember"> Remember me
                    </label>

                    <button type="submit" class="btn-primary" id="loginBtn">
                        <span class="btn-text">Sign in</span>
                        <div class="spinner"></div>
                    </button>
                </form>

                <p class="login-signup">
                    Don't have an account? <a href="<?= BASE_URL ?>/modules/authentication/register.php">Create an account</a>
                </p>
                <p class="login-copyright">&copy; <?= date('Y') ?> <?= APP_NAME ?></p>
            </div>
        </div>
    </div>
</div>

<script>
document.getElementById('loginForm')?.addEventListener('submit', function () {
    var btn = document.getElementById('loginBtn');
    btn.classList.add('loading');
    btn.disabled = true;
});

var toggleBtn = document.getElementById('togglePassword');
var passwordInput = document.getElementById('password');
if (toggleBtn && passwordInput) {
    toggleBtn.addEventListener('click', function () {
        var type = passwordInput.getAttribute('type') === 'password' ? 'text' : 'password';
        passwordInput.setAttribute('type', type);
        this.querySelector('.eye-open').style.display = type === 'password' ? '' : 'none';
        this.querySelector('.eye-closed').style.display = type === 'text' ? '' : 'none';
    });
}
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
