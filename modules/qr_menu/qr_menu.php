<?php
require_once __DIR__ . '/../../config/session.php';
require_once __DIR__ . '/../../config/constants.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/customer_menu.php';
requireLogin();

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'list_qr_sessions') {
    header('Content-Type: application/json; charset=utf-8');
    $rows = qrAccessAdminListAll();
    $active = qrAccessAdminActiveCount();
    echo json_encode([
        'success' => true,
        'active' => $active,
        'sessions' => $rows,
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'revoke_qr_session') {
    if (!qrAccessUserIsAdmin()) {
        http_response_code(403);
        exit('Forbidden');
    }
    if (!hash_equals((string) ($_SESSION['qr_admin_csrf'] ?? ''), (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Invalid request.');
    }
    qrAccessAdminRevoke((int) ($_POST['session_id'] ?? 0));
    header('Location: ' . BASE_URL . '/modules/qr_menu/qr_menu.php?revoked=1');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_qr_session') {
    if (!qrAccessUserIsAdmin()) {
        http_response_code(403);
        exit('Forbidden');
    }
    if (!hash_equals((string) ($_SESSION['qr_admin_csrf'] ?? ''), (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Invalid request.');
    }
    $removed = qrAccessAdminDeleteSession((int) ($_POST['session_id'] ?? 0));
    $_SESSION['qr_admin_flash'] = $removed ? 'The selected session was deleted.' : 'The session could not be found.';
    header('Location: ' . BASE_URL . '/modules/qr_menu/qr_menu.php?deleted=1');
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_expired_qr_sessions') {
    if (!qrAccessUserIsAdmin()) {
        http_response_code(403);
        exit('Forbidden');
    }
    if (!hash_equals((string) ($_SESSION['qr_admin_csrf'] ?? ''), (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Invalid request.');
    }
    $deleted = qrAccessAdminDeleteExpired();
    $_SESSION['qr_admin_flash'] = $deleted > 0
        ? ('Deleted ' . $deleted . ' expired session' . ($deleted === 1 ? '' : 's') . '.')
        : 'There are no expired sessions to delete.';
    header('Location: ' . BASE_URL . '/modules/qr_menu/qr_menu.php?cleaned=1');
    exit;
}

if (empty($_SESSION['qr_admin_csrf'])) {
    $_SESSION['qr_admin_csrf'] = bin2hex(random_bytes(32));
}
$qrSessions = qrAccessAdminListAll();
$qrActiveCount = qrAccessAdminActiveCount();
$qrSessionsRevoked = isset($_GET['revoked']);

$page_title = 'QR Menu';
$menuUrl = customerMenuUrl();
$qrImageSource = 'data:image/svg+xml;base64,';
require_once __DIR__ . '/../../vendor/php-qrcode/qrcode.php';
$qrCode = new QRCode($menuUrl, [
    's' => 'qrh',
    'sf' => 12,
    'p' => 2,
    'bc' => '#FFFFFF',
    'fc' => '#2F2118',
]);
$svgData = $qrCode->render_svg();
if ($svgData === '') {
    throw new RuntimeException('The QR code image could not be generated.');
}
$qrImageSource .= base64_encode($svgData);
$availableCount = 0;

try {
    $availableCount = (int) $pdo->query("SELECT COUNT(*) FROM products WHERE status = 'available'")->fetchColumn();
} catch (Throwable $e) {
    $availableCount = 0;
}

$body_class = 'dashboard-page qr-menu-page';
$pageHeaderEyebrow = 'Administration';
$pageHeaderTitle = 'QR Menu';
$pageHeaderSubtitle = 'Share the Brew & Bean digital menu with a single scan.';
$pageHeaderActions = '<a class="btn btn-primary qr-header-action" href="' . htmlspecialchars($menuUrl, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">Open Public Menu</a>';
require_once __DIR__ . '/../../includes/dashboard_header.php';
?>

<style>
body.qr-menu-page .app-content.dashboard-content {
    background:
        radial-gradient(circle at 5% 0%, rgba(255, 255, 255, .74), transparent 27%),
        radial-gradient(circle at 98% 10%, rgba(169, 107, 67, .08), transparent 24%),
        var(--app-bg);
}

body.qr-menu-page .app-page-header .page-header-accent {
    background: linear-gradient(90deg, var(--app-accent), #d9a16c);
}

body.qr-menu-page .qr-header-action {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 42px;
    padding: 10px 17px;
    border: 0;
    border-radius: 12px;
    background: linear-gradient(135deg, var(--app-accent-strong), var(--app-accent));
    color: #fff;
    font-size: 12px;
    font-weight: 800;
    text-decoration: none;
    box-shadow: 0 10px 22px -14px rgba(82, 52, 31, .6);
}

body.qr-menu-page .qr-header-action:hover {
    color: #fff;
    box-shadow: 0 14px 26px -14px rgba(82, 52, 31, .7);
    transform: translateY(-1px);
}

body.qr-menu-page .qr-delete-btn {
    color: #b23b2e;
    border-color: rgba(178, 59, 46, .35);
}
body.qr-menu-page .qr-delete-btn:hover {
    background: #b23b2e;
    border-color: #b23b2e;
    color: #fff;
}

body.qr-menu-page .qr-layout {
    display: grid;
    grid-template-columns: minmax(0, 450px) minmax(0, 1fr);
    gap: 20px;
    align-items: start;
}

body.qr-menu-page .qr-preview-column,
body.qr-menu-page .qr-info-column {
    display: grid;
    gap: 20px;
    min-width: 0;
}

body.qr-menu-page .qr-preview-card {
    overflow: hidden;
    border: 1px solid var(--app-border);
    border-radius: 24px;
    background: var(--app-surface);
    box-shadow: 0 1px 2px rgba(55, 35, 22, .04), 0 24px 48px -32px rgba(55, 35, 22, .36);
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
}

body.qr-menu-page .qr-preview-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
    padding: 18px 20px;
    background:
        radial-gradient(circle at 90% 0%, rgba(217, 161, 108, .2), transparent 42%),
        linear-gradient(135deg, #2a1a11, #452b1b);
    color: #fff8ec;
}

body.qr-menu-page .qr-preview-brand {
    display: flex;
    align-items: center;
    gap: 11px;
    min-width: 0;
}

body.qr-menu-page .qr-preview-brand img {
    width: 42px;
    height: 42px;
    flex: 0 0 42px;
    padding: 2px;
    border-radius: 50%;
    background: rgba(255, 248, 236, .08);
}

body.qr-menu-page .qr-preview-brand div {
    display: flex;
    flex-direction: column;
    gap: 1px;
    min-width: 0;
}

body.qr-menu-page .qr-preview-brand strong {
    font-family: 'Outfit', sans-serif;
    font-size: 15px;
    font-weight: 800;
    letter-spacing: -.02em;
    line-height: 1.1;
}

body.qr-menu-page .qr-preview-brand span {
    color: rgba(255, 248, 236, .54);
    font-size: 7.5px;
    font-weight: 700;
    letter-spacing: .16em;
    text-transform: uppercase;
}

body.qr-menu-page .qr-live-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    flex: 0 0 auto;
    padding: 5px 8px;
    border: 1px solid rgba(188, 218, 166, .26);
    border-radius: 999px;
    background: rgba(104, 143, 78, .17);
    color: #d9efc9;
    font-size: 8px;
    font-weight: 800;
    letter-spacing: .07em;
    text-transform: uppercase;
}

body.qr-menu-page .qr-live-badge::before {
    content: '';
    width: 5px;
    height: 5px;
    border-radius: 50%;
    background: #b7dc9d;
}

body.qr-menu-page .qr-preview-body {
    padding: 24px 22px 20px;
    text-align: center;
}

body.qr-menu-page .qr-code-shell {
    width: min(100%, 310px);
    margin: 0 auto;
    padding: 14px;
    border: 1px solid var(--app-border);
    border-radius: 20px;
    background: #fff;
    box-shadow: 0 12px 30px -24px rgba(55, 35, 22, .44);
}

body.qr-menu-page .qr-code-shell img {
    display: block;
    width: 100%;
    height: auto;
    border-radius: 8px;
}

body.qr-menu-page .qr-preview-kicker {
    display: inline-block;
    margin-top: 18px;
    color: var(--app-accent-strong);
    font-size: 8.5px;
    font-weight: 800;
    letter-spacing: .16em;
    text-transform: uppercase;
}

body.qr-menu-page .qr-preview-body h2 {
    margin: 5px 0 0;
    color: var(--app-text);
    font-family: 'Outfit', sans-serif;
    font-size: 24px;
    font-weight: 800;
    letter-spacing: -.04em;
}

body.qr-menu-page .qr-preview-body p {
    max-width: 34ch;
    margin: 7px auto 0;
    color: var(--app-muted);
    font-size: 11px;
    line-height: 1.6;
}

body.qr-menu-page .qr-preview-url {
    margin: 16px auto 0;
    padding: 8px 11px;
    overflow-wrap: anywhere;
    border: 1px solid var(--app-border);
    border-radius: 9px;
    background: var(--app-surface-soft);
    color: var(--app-text-soft);
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 9.5px;
    font-weight: 600;
}

body.qr-menu-page .qr-preview-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 13px 21px;
    border-top: 1px solid var(--app-border);
    background: var(--app-surface-soft);
    color: var(--app-muted);
    font-size: 8.5px;
    font-weight: 700;
    letter-spacing: .06em;
    text-transform: uppercase;
}

body.qr-menu-page .qr-preview-footer span:last-child {
    color: var(--app-accent-strong);
}

body.qr-menu-page .qr-panel {
    overflow: hidden;
    border: 1px solid var(--app-border);
    border-radius: 20px;
    background: var(--app-surface);
    box-shadow: 0 16px 38px -34px rgba(55, 35, 22, .3);
}

body.qr-menu-page .qr-panel-head {
    display: flex;
    align-items: flex-start;
    gap: 13px;
    padding: 19px 21px;
    border-bottom: 1px solid var(--app-border);
}

body.qr-menu-page .qr-panel-icon {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 40px;
    height: 40px;
    flex: 0 0 40px;
    border-radius: 12px;
    background: var(--app-accent-soft);
    color: var(--app-accent-strong);
}

body.qr-menu-page .qr-panel-icon svg {
    width: 20px;
    height: 20px;
}

body.qr-menu-page .qr-panel-head h2 {
    margin: 1px 0 0;
    color: var(--app-text);
    font-family: 'Outfit', sans-serif;
    font-size: 16px;
    font-weight: 800;
    letter-spacing: -.025em;
}

body.qr-menu-page .qr-panel-head p {
    margin: 3px 0 0;
    color: var(--app-muted);
    font-size: 11px;
    line-height: 1.5;
}

body.qr-menu-page .qr-panel-body {
    padding: 20px 21px 21px;
}

body.qr-menu-page .qr-url-label {
    display: block;
    margin-bottom: 6px;
    color: var(--app-muted);
    font-size: 9px;
    font-weight: 800;
    letter-spacing: .08em;
    text-transform: uppercase;
}

body.qr-menu-page .qr-url-control {
    display: flex;
    gap: 8px;
}

body.qr-menu-page .qr-url-control input {
    width: 100%;
    min-width: 0;
    height: 42px;
    padding: 0 12px;
    border: 1px solid var(--app-border);
    border-radius: 10px;
    background: var(--app-surface-soft);
    color: var(--app-text-soft);
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 11.5px;
    outline: none;
}

body.qr-menu-page .qr-url-control input:focus {
    border-color: var(--app-accent);
    box-shadow: 0 0 0 3px rgba(169, 107, 67, .12);
}

body.qr-menu-page .qr-copy-btn {
    flex: 0 0 auto;
    min-width: 76px;
    height: 42px;
    padding: 0 13px;
    border: 1px solid var(--app-border-strong);
    border-radius: 10px;
    background: var(--app-surface);
    color: var(--app-text-soft);
    font-size: 11px;
    font-weight: 800;
    cursor: pointer;
    transition: border-color .18s ease, background .18s ease, color .18s ease;
}

body.qr-menu-page .qr-copy-btn:hover {
    border-color: var(--app-accent);
    background: var(--app-accent-soft);
    color: var(--app-accent-strong);
}

body.qr-menu-page .qr-actions {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 9px;
    margin-top: 17px;
}

body.qr-menu-page .qr-action {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    min-height: 42px;
    padding: 9px 12px;
    border: 1px solid transparent;
    border-radius: 10px;
    font-family: 'Plus Jakarta Sans', sans-serif;
    font-size: 11px;
    font-weight: 800;
    line-height: 1.2;
    text-align: center;
    text-decoration: none;
    cursor: pointer;
    transition: background .18s ease, border-color .18s ease, transform .18s ease;
}

body.qr-menu-page .qr-action svg {
    width: 15px;
    height: 15px;
    flex: 0 0 15px;
}

body.qr-menu-page .qr-action-primary {
    background: linear-gradient(135deg, var(--app-accent-strong), var(--app-accent));
    color: #fff;
    box-shadow: 0 10px 20px -15px rgba(82, 52, 31, .7);
}

body.qr-menu-page .qr-action-primary:hover {
    color: #fff;
    transform: translateY(-1px);
}

body.qr-menu-page .qr-action-outline {
    border-color: var(--app-border-strong);
    background: var(--app-surface);
    color: var(--app-text-soft);
}

body.qr-menu-page .qr-action-outline:hover {
    border-color: var(--app-accent);
    background: var(--app-surface-soft);
    color: var(--app-accent-strong);
}

body.qr-menu-page .qr-panel-note {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    margin: 16px 0 0;
    padding: 10px 11px;
    border: 1px solid var(--app-border);
    border-radius: 10px;
    background: var(--app-surface-soft);
    color: var(--app-muted);
    font-size: 10.5px;
    line-height: 1.55;
}

body.qr-menu-page .qr-panel-note::before {
    content: '';
    width: 6px;
    height: 6px;
    flex: 0 0 6px;
    margin-top: 4px;
    border-radius: 50%;
    background: #6f9654;
    box-shadow: 0 0 0 3px rgba(111, 150, 84, .14);
}

body.qr-menu-page .qr-steps {
    display: grid;
    gap: 12px;
    margin: 0;
    padding: 0;
    list-style: none;
    counter-reset: qr-step;
}

body.qr-menu-page .qr-steps li {
    display: flex;
    align-items: flex-start;
    gap: 11px;
    color: var(--app-text-soft);
    font-size: 11.5px;
    line-height: 1.55;
    counter-increment: qr-step;
}

body.qr-menu-page .qr-steps li::before {
    content: counter(qr-step, decimal-leading-zero);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 27px;
    height: 27px;
    flex: 0 0 27px;
    border-radius: 8px;
    background: var(--app-accent-soft);
    color: var(--app-accent-strong);
    font-family: 'Outfit', sans-serif;
    font-size: 9px;
    font-weight: 800;
}

body.qr-menu-page .qr-steps strong {
    display: block;
    margin-bottom: 1px;
    color: var(--app-text);
    font-size: 11.5px;
    font-weight: 800;
}

body.qr-menu-page .qr-copy-status {
    min-height: 16px;
    margin: 9px 0 0;
    color: #6f9654;
    font-size: 10px;
    font-weight: 700;
}

body.qr-menu-page .qr-copy-status.is-error {
    color: var(--app-danger, #b44b44);
}

@media (max-width: 980px) {
    body.qr-menu-page .qr-layout {
        grid-template-columns: 1fr;
    }

    body.qr-menu-page .qr-preview-card {
        width: 100%;
        max-width: 470px;
    }
}

@media (max-width: 560px) {
    body.qr-menu-page .qr-actions {
        grid-template-columns: 1fr;
    }

    body.qr-menu-page .qr-url-control {
        flex-wrap: wrap;
    }

    body.qr-menu-page .qr-url-control input,
    body.qr-menu-page .qr-copy-btn {
        width: 100%;
    }

    body.qr-menu-page .qr-preview-body {
        padding: 20px 16px 17px;
    }

    body.qr-menu-page .qr-preview-top,
    body.qr-menu-page .qr-preview-footer {
        padding-left: 16px;
        padding-right: 16px;
    }
}

@media print {
    @page {
        margin: 12mm;
    }

    body.qr-menu-page {
        background: #fff !important;
    }

    body.qr-menu-page .app-sidebar,
    body.qr-menu-page .app-topbar,
    body.qr-menu-page .app-footer,
    body.qr-menu-page .app-shell-overlay,
    body.qr-menu-page .page-header,
    body.qr-menu-page .qr-info-column,
    body.qr-menu-page .qr-header-action {
        display: none !important;
    }

    body.qr-menu-page .app-shell,
    body.qr-menu-page .app-shell-main,
    body.qr-menu-page .app-content.dashboard-content {
        display: block !important;
        min-height: 0 !important;
        margin: 0 !important;
        padding: 0 !important;
        background: #fff !important;
    }

    body.qr-menu-page .qr-layout,
    body.qr-menu-page .qr-preview-column {
        display: block !important;
        width: 100% !important;
        max-width: none !important;
    }

    body.qr-menu-page .qr-preview-card {
        width: 100% !important;
        max-width: 430px !important;
        margin: 0 auto !important;
        border: 1px solid #e5dbcf !important;
        box-shadow: none !important;
        break-inside: avoid;
        page-break-inside: avoid;
    }

    body.qr-menu-page .qr-preview-body,
    body.qr-menu-page .qr-preview-url,
    body.qr-menu-page .qr-preview-footer {
        background: #fff !important;
        color: #5d493a !important;
        border-color: #e5dbcf !important;
    }

    body.qr-menu-page .qr-preview-body h2 {
        color: #2f2118 !important;
    }

    body.qr-menu-page .qr-preview-body p,
    body.qr-menu-page .qr-preview-footer {
        color: #7c6858 !important;
    }
}
</style>

<?php require_once __DIR__ . '/../../includes/app_page_header.php'; ?>

<div class="qr-layout">
    <div class="qr-preview-column">
        <section class="qr-preview-card" id="qrPrintArea" aria-label="Printable Brew &amp; Bean menu QR code">
            <div class="qr-preview-top">
                <div class="qr-preview-brand">
                    <img src="<?= BASE_URL ?>/assets/images/brew-bean-logo.svg" alt="">
                    <div>
                        <strong><?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></strong>
                        <span><?= htmlspecialchars(APP_TAGLINE, ENT_QUOTES, 'UTF-8') ?></span>
                    </div>
                </div>
                <span class="qr-live-badge">Live menu</span>
            </div>

            <div class="qr-preview-body">
                <div class="qr-code-shell">
                    <img src="<?= htmlspecialchars($qrImageSource, ENT_QUOTES, 'UTF-8') ?>" alt="QR code linking to the Brew &amp; Bean digital menu" width="544" height="544">
                </div>
                <span class="qr-preview-kicker">Scan to view</span>
                <h2>Our digital menu</h2>
                <p>Point your smartphone camera at the QR code to explore our available drinks, pastries, and desserts.</p>
                <div class="qr-preview-url"><?= htmlspecialchars($menuUrl, ENT_QUOTES, 'UTF-8') ?></div>
            </div>

            <div class="qr-preview-footer">
                <span><?= number_format($availableCount) ?> available <?= $availableCount === 1 ? 'item' : 'items' ?></span>
                <span>Brew &amp; Bean</span>
            </div>
        </section>
    </div>

    <div class="qr-info-column">
        <section class="qr-panel">
            <div class="qr-panel-head">
                <span class="qr-panel-icon"><?= app_icon('qr') ?></span>
                <div>
                    <h2>Customer menu access</h2>
                    <p>Use this QR code anywhere your customers can scan it.</p>
                </div>
            </div>
            <div class="qr-panel-body">
                <label class="qr-url-label" for="menuUrlInput">Customer menu URL</label>
                <div class="qr-url-control">
                    <input type="text" id="menuUrlInput" value="<?= htmlspecialchars($menuUrl, ENT_QUOTES, 'UTF-8') ?>" readonly aria-label="Customer menu URL">
                    <button type="button" class="qr-copy-btn" id="copyMenuUrl">Copy URL</button>
                </div>

                <div class="qr-actions">
                    <button type="button" class="qr-action qr-action-primary" id="generateQr">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 2v6h-6"/><path d="M3 12a9 9 0 0 1 15-6.7L21 8"/><path d="M3 22v-6h6"/><path d="M21 12a9 9 0 0 1-15 6.7L3 16"/></svg>
                        Generate New QR Code
                    </button>
                    <a class="qr-action qr-action-outline" href="qr_image.php?download=1" download="brew-and-bean-menu-qr.svg">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                        Download QR
                    </a>
                    <button type="button" class="qr-action qr-action-outline" id="printQr">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                        Print QR
                    </button>
                    <a class="qr-action qr-action-outline" href="<?= htmlspecialchars($menuUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
                        Open Menu
                    </a>
                </div>

                <p class="qr-copy-status" id="copyStatus" aria-live="polite"></p>
                <p class="qr-panel-note"><span>Only products marked <strong>Available</strong> appear on the public customer menu. Product names, descriptions, prices, and images are read directly from your existing menu records.</span></p>
            </div>
        </section>

        <section class="qr-panel">
            <div class="qr-panel-head">
                <span class="qr-panel-icon"><?= app_icon('kitchen') ?></span>
                <div>
                    <h2>How to use it</h2>
                    <p>A simple setup that works with any smartphone camera.</p>
                </div>
            </div>
            <div class="qr-panel-body">
                <ol class="qr-steps">
                    <li>
                        <div>
                            <strong>Download or print</strong>
                            Save the QR image or print the branded QR sheet for your counter, table, or window.
                        </div>
                    </li>
                    <li>
                        <div>
                            <strong>Place it where customers can see it</strong>
                            No app is needed. Customers can scan using their regular camera.
                        </div>
                    </li>
                    <li>
                        <div>
                            <strong>Keep the menu current</strong>
                            Products marked available in your menu records appear automatically on the customer page.
                        </div>
                    </li>
                </ol>
            </div>
        </section>
    </div>
</div>

<?php if (hasRole('admin')): ?>
<section class="qr-panel qr-sessions-panel" style="margin-top:20px;">
    <div class="qr-panel-head">
        <span class="qr-panel-icon"><?= app_icon('users') ?></span>
        <div>
            <h2>Active QR Sessions</h2>
            <p>One-hour customer device sessions. Session tokens are never displayed.</p>
        </div>
        <div style="margin-left:auto;text-align:right;">
            <span class="badge badge-instock">Active devices</span>
            <strong id="qrActiveCount" style="margin-left:8px;font-size:20px;"><?= (int) $qrActiveCount ?></strong>
        </div>
    </div>
    <div class="qr-panel-body">
        <?php if ($qrSessionsRevoked): ?>
            <p class="qr-copy-status">The selected session was revoked.</p>
        <?php endif; ?>
        <?php if (!empty($_SESSION['qr_admin_flash'])): ?>
            <p class="qr-copy-status"><?= htmlspecialchars((string) $_SESSION['qr_admin_flash'], ENT_QUOTES, 'UTF-8') ?></p>
            <?php unset($_SESSION['qr_admin_flash']); ?>
        <?php endif; ?>
        <div style="display:flex;justify-content:flex-end;margin-bottom:12px;">
            <form method="post" action="<?= BASE_URL ?>/modules/qr_menu/qr_menu.php" onsubmit="return confirm('Delete all expired session records? Active and revoked sessions are kept.');">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars((string) $_SESSION['qr_admin_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="delete_expired_qr_sessions">
                <button type="submit" class="btn btn-outline btn-sm">Delete Expired Sessions</button>
            </form>
        </div>
        <?php if (empty($qrSessions)): ?>
            <p class="qr-panel-note">No customer sessions yet. Sessions appear here after a customer scans the QR code.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr><th>Session</th><th>Device / IP</th><th>Created</th><th>Expires</th><th>Status</th><th>Requests</th><th></th></tr>
                    </thead>
                    <tbody id="qrSessionsBody">
                        <?php foreach ($qrSessions as $session):
                            $sid = (int) $session['session_id'];
                            $masked = '••••' . substr(str_pad((string) $sid, 6, '0', STR_PAD_LEFT), -4);
                            $statusLabel = (string) ($session['status'] ?? 'Active');
                            $statusClass = $statusLabel === 'Active' ? 'badge-instock' : ($statusLabel === 'Expired' ? 'badge-outstock' : 'badge-inactive');
                            $fullIp = (string) ($session['last_ip'] ?: 'Unknown');
                            $maskedIp = qrAccessMaskIp($fullIp);
                            $canRevoke = $statusLabel === 'Active';
                        ?>
                            <tr>
                                <td><?= htmlspecialchars($masked) ?></td>
                                <td>
                                    <span class="qr-ip" data-full-ip="<?= htmlspecialchars($fullIp, ENT_QUOTES, 'UTF-8') ?>">
                                        <span class="qr-ip-masked"><?= htmlspecialchars($maskedIp) ?></span>
                                    </span>
                                    <?php if ($fullIp !== 'Unknown'): ?>
                                        <button type="button" class="btn btn-outline btn-sm qr-ip-toggle" aria-pressed="false">Reveal</button>
                                    <?php endif; ?>
                                </td>
                                <td><?= htmlspecialchars((string) ($session['created_display'] ?: '—')) ?></td>
                                <td><?= htmlspecialchars((string) ($session['expires_display'] ?: '—')) ?></td>
                                <td><span class="badge <?= $statusClass ?>"><?= htmlspecialchars($statusLabel) ?></span></td>
                                <td><?= (int) $session['access_count'] ?></td>
                                <td>
                                    <div style="display:flex;gap:6px;align-items:center;">
                                        <?php if ($canRevoke): ?>
                                        <form method="post" action="<?= BASE_URL ?>/modules/qr_menu/qr_menu.php" onsubmit="return confirm('Revoke this customer session?');">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars((string) $_SESSION['qr_admin_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="revoke_qr_session">
                                            <input type="hidden" name="session_id" value="<?= $sid ?>">
                                            <button type="submit" class="btn btn-outline btn-sm">Revoke</button>
                                        </form>
                                        <?php endif; ?>
                                        <form method="post" action="<?= BASE_URL ?>/modules/qr_menu/qr_menu.php" onsubmit="return confirm('Permanently delete this session record?');">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars((string) $_SESSION['qr_admin_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="delete_qr_session">
                                            <input type="hidden" name="session_id" value="<?= $sid ?>">
                                            <button type="submit" class="btn btn-outline btn-sm qr-delete-btn" title="Delete session" aria-label="Delete session">
                                                <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<script>
(function () {
    'use strict';

    var copyButton = document.getElementById('copyMenuUrl');
    var menuUrlInput = document.getElementById('menuUrlInput');
    var copyStatus = document.getElementById('copyStatus');
    var printButton = document.getElementById('printQr');
    var generateButton = document.getElementById('generateQr');
    var qrImage = document.querySelector('.qr-code-shell img');

    function showStatus(message, isError) {
        if (!copyStatus) return;
        copyStatus.textContent = message;
        copyStatus.classList.toggle('is-error', !!isError);
        window.setTimeout(function () {
            copyStatus.textContent = '';
            copyStatus.classList.remove('is-error');
        }, 3000);
    }

    function legacyCopy(value) {
        if (!menuUrlInput) return false;
        menuUrlInput.focus();
        menuUrlInput.select();
        menuUrlInput.setSelectionRange(0, value.length);
        try {
            return document.execCommand('copy');
        } catch (error) {
            return false;
        }
    }

    if (copyButton && menuUrlInput) {
        copyButton.addEventListener('click', function () {
            var value = menuUrlInput.value;
            if (!value) return;

            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(value).then(function () {
                    showStatus('Menu URL copied to clipboard.', false);
                }).catch(function () {
                    showStatus(legacyCopy(value) ? 'Menu URL copied to clipboard.' : 'Copy failed. Select the URL and copy it manually.', !legacyCopy(value));
                });
                return;
            }

            showStatus(legacyCopy(value) ? 'Menu URL copied to clipboard.' : 'Copy failed. Select the URL and copy it manually.', !legacyCopy(value));
        });
    }

    if (printButton) {
        printButton.addEventListener('click', function () {
            window.print();
        });
    }

    if (generateButton && qrImage) {
        generateButton.addEventListener('click', function () {
            var original = generateButton.innerHTML;
            generateButton.disabled = true;
            generateButton.textContent = 'Generating...';
            fetch('qr_image.php?action=generate', { cache: 'no-store' })
                .then(function (r) {
                    if (!r.ok) throw new Error('failed');
                    return r.json();
                })
                .then(function (data) {
                    if (!data || !data.svg) throw new Error('failed');
                    qrImage.src = 'data:image/svg+xml;base64,' + btoa(unescape(encodeURIComponent(data.svg)));
                    if (menuUrlInput && data.url) menuUrlInput.value = data.url;
                    var urlLabel = document.querySelector('.qr-preview-url');
                    if (urlLabel && data.url) urlLabel.textContent = data.url;
                    var openLink = document.querySelector('.qr-actions a[target="_blank"]');
                    if (openLink && data.url) openLink.href = data.url;
                    showStatus('New QR code generated. The previous QR code is now invalid.', false);
                })
                .catch(function () {
                    showStatus('Could not generate a new QR code. Please try again.', true);
                })
                .then(function () {
                    generateButton.disabled = false;
                    generateButton.innerHTML = original;
                });
        });
    }
})();
</script>

<script>
(function () {
    'use strict';
    var body = document.getElementById('qrSessionsBody');
    var countEl = document.getElementById('qrActiveCount');
    if (!body) return;

    var csrf = <?= json_encode((string) ($_SESSION['qr_admin_csrf'] ?? '')) ?>;
    var revokeUrl = <?= json_encode(BASE_URL . '/modules/qr_menu/qr_menu.php') ?>;
    var listUrl = <?= json_encode(BASE_URL . '/modules/qr_menu/qr_menu.php?action=list_qr_sessions') ?>;

    function esc(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function maskId(id) {
        var padded = String(id).padStart(6, '0');
        return '\u2022\u2022\u2022\u2022' + padded.slice(-4);
    }

    function fmt(value) {
        if (!value) return '\u2014';
        return String(value);
    }

    function maskIp(ip) {
        ip = String(ip == null ? '' : ip).trim();
        if (!ip || ip === 'Unknown') return 'Unknown';
        if (ip.indexOf(':') !== -1) {
            return ip.split(':').slice(0, 2).join(':') + ':\u2022\u2022\u2022\u2022';
        }
        var p = ip.split('.');
        if (p.length === 4) return p[0] + '.' + p[1] + '.\u2022\u2022\u2022.\u2022\u2022\u2022';
        return '\u2022\u2022\u2022\u2022';
    }

    function ipCell(s) {
        var full = s.last_ip || 'Unknown';
        if (full === 'Unknown') return '<td>Unknown</td>';
        return '<td><span class="qr-ip" data-full-ip="' + esc(full) + '">'
            + '<span class="qr-ip-masked">' + esc(maskIp(full)) + '</span></span>'
            + ' <button type="button" class="btn btn-outline btn-sm qr-ip-toggle" aria-pressed="false">Reveal</button></td>';
    }

    document.addEventListener('click', function (event) {
        var btn = event.target.closest ? event.target.closest('.qr-ip-toggle') : null;
        if (!btn) return;
        var holder = btn.parentNode.querySelector('.qr-ip');
        if (!holder) return;
        var masked = holder.querySelector('.qr-ip-masked');
        var revealed = btn.getAttribute('aria-pressed') === 'true';
        if (revealed) {
            masked.textContent = maskIp(holder.getAttribute('data-full-ip'));
            btn.textContent = 'Reveal';
            btn.setAttribute('aria-pressed', 'false');
        } else {
            masked.textContent = holder.getAttribute('data-full-ip');
            btn.textContent = 'Hide';
            btn.setAttribute('aria-pressed', 'true');
        }
    });

    function render(data) {
        if (countEl) countEl.textContent = data.active;
        if (!data.sessions || !data.sessions.length) {
            body.innerHTML = '<tr><td colspan="7"><p class="qr-panel-note">No customer sessions yet. Sessions appear here after a customer scans the QR code.</p></td></tr>';
            return;
        }
        var html = '';
        data.sessions.forEach(function (s) {
            var cls = s.status === 'Active' ? 'badge-instock' : (s.status === 'Expired' ? 'badge-outstock' : 'badge-inactive');
            var action = '';
            if (s.status === 'Active') {
                action += '<form method="post" action="' + esc(revokeUrl) + '" onsubmit="return confirm(\'Revoke this customer session?\');">'
                    + '<input type="hidden" name="csrf" value="' + esc(csrf) + '">'
                    + '<input type="hidden" name="action" value="revoke_qr_session">'
                    + '<input type="hidden" name="session_id" value="' + esc(s.session_id) + '">'
                    + '<button type="submit" class="btn btn-outline btn-sm">Revoke</button></form>';
            }
            action += '<form method="post" action="' + esc(revokeUrl) + '" onsubmit="return confirm(\'Permanently delete this session record?\');">'
                + '<input type="hidden" name="csrf" value="' + esc(csrf) + '">'
                + '<input type="hidden" name="action" value="delete_qr_session">'
                + '<input type="hidden" name="session_id" value="' + esc(s.session_id) + '">'
                + '<button type="submit" class="btn btn-outline btn-sm qr-delete-btn" title="Delete session" aria-label="Delete session">'
                + '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>'
                + '</button></form>';
            html += '<tr>'
                + '<td>' + esc(maskId(s.session_id)) + '</td>'
                + ipCell(s)
                + '<td>' + esc(fmt(s.created_display)) + '</td>'
                + '<td>' + esc(fmt(s.expires_display)) + '</td>'
                + '<td><span class="badge ' + cls + '">' + esc(s.status) + '</span></td>'
                + '<td>' + esc(s.access_count) + '</td>'
                + '<td><div style="display:flex;gap:6px;align-items:center;">' + action + '</div></td>'
                + '</tr>';
        });
        body.innerHTML = html;
    }

    function poll() {
        fetch(listUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { return r.json(); })
            .then(function (data) { if (data && data.success) render(data); })
            .catch(function () {});
    }

    poll();
    window.setInterval(poll, 5000);
})();
</script>

<?php require_once __DIR__ . '/../../includes/dashboard_footer.php'; ?>
