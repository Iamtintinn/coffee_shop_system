<?php
require_once __DIR__ . '/constants.php';

if (!defined('QR_ACCESS_VERSION')) {
    define('QR_ACCESS_VERSION', 1);
}

if (!defined('QR_ACCESS_TTL')) {
    define('QR_ACCESS_TTL', 2592000);
}

if (!defined('QR_ACCESS_FALLBACK_SECRET')) {
    define('QR_ACCESS_FALLBACK_SECRET', '9f4c1a7e5b2d8406c3f19e7a4b6d2058e1c9a3f7b5d204e8c6a1f3b7d9e2c4a5806b3d1e5f9a2c6408d7b1e3f5a9c2d4');
}

function qrAccessBase64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function qrAccessBase64UrlDecode(string $data): string|false
{
    $remainder = strlen($data) % 4;
    if ($remainder > 0) {
        $data .= str_repeat('=', 4 - $remainder);
    }
    return base64_decode(strtr($data, '-_', '+/'), true);
}

function qrAccessSecret(): string
{
    static $secret = null;
    if ($secret !== null) {
        return $secret;
    }

    $envPath = dirname(__DIR__) . '/.env';
    if (is_file($envPath) && is_readable($envPath)) {
        $values = parse_ini_file($envPath, false, INI_SCANNER_RAW);
        if (is_array($values) && !empty($values['APP_ENCRYPTION_KEY'])) {
            $configured = trim((string) $values['APP_ENCRYPTION_KEY']);
            $decoded = base64_decode($configured, true);
            if ($decoded !== false && strlen($decoded) >= 32) {
                $secret = $decoded;
                return $secret;
            }
            $secret = hash('sha256', $configured, true);
            return $secret;
        }
    }

    $keyFile = __DIR__ . '/qr_secret.key';
    if (is_file($keyFile) && is_readable($keyFile)) {
        $stored = @file_get_contents($keyFile);
        if (is_string($stored) && strlen($stored) >= 32) {
            $secret = $stored;
            return $secret;
        }
    }

    $generated = random_bytes(32);
    if (@file_put_contents($keyFile, $generated, LOCK_EX) !== false) {
        @chmod($keyFile, 0600);
        $secret = $generated;
        return $secret;
    }

    $secret = QR_ACCESS_FALLBACK_SECRET;
    return $secret;
}

function qrAccessIssueToken(int $ttl = QR_ACCESS_TTL): string
{
    $now = time();
    $payload = [
        'v' => QR_ACCESS_VERSION,
        'iat' => $now,
        'exp' => $now + max(60, $ttl),
        'n' => bin2hex(random_bytes(16)),
    ];

    $body = qrAccessBase64UrlEncode((string) json_encode($payload, JSON_UNESCAPED_SLASHES));
    $signature = hash_hmac('sha256', $body, qrAccessSecret(), true);

    return $body . '.' . qrAccessBase64UrlEncode($signature);
}

function qrAccessValidateToken(string $token): ?array
{
    if ($token === '' || strlen($token) > 4096) {
        return null;
    }

    $parts = explode('.', $token);
    if (count($parts) !== 2) {
        return null;
    }

    [$body, $signaturePart] = $parts;
    if ($body === '' || $signaturePart === '') {
        return null;
    }

    $expectedSignature = hash_hmac('sha256', $body, qrAccessSecret(), true);
    $providedSignature = qrAccessBase64UrlDecode($signaturePart);
    if ($providedSignature === false || !hash_equals($expectedSignature, $providedSignature)) {
        return null;
    }

    $decoded = qrAccessBase64UrlDecode($body);
    if ($decoded === false) {
        return null;
    }

    $payload = json_decode($decoded, true);
    if (!is_array($payload)) {
        return null;
    }

    if ((int) ($payload['v'] ?? 0) !== QR_ACCESS_VERSION) {
        return null;
    }

    $issuedAt = (int) ($payload['iat'] ?? 0);
    $expiresAt = (int) ($payload['exp'] ?? 0);
    $now = time();

    if ($expiresAt <= $now || $issuedAt > $now + 60) {
        return null;
    }

    return $payload;
}

function qrAccessMenuUrl(int $ttl = QR_ACCESS_TTL): string
{
    return qrAccessBaseUrl() . '?t=' . qrAccessIssueToken($ttl);
}

function qrAccessBaseUrl(): string
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host);

    if (in_array($host, ['brewandbean.site.je', 'www.brewandbean.site.je'], true)) {
        return 'https://brewandbean.site.je/order/';
    }

    return rtrim(BASE_URL, '/') . '/order/';
}

function qrAccessGrantSession(array $payload): void
{
    if (session_status() === PHP_SESSION_NONE) {
        return;
    }

    $_SESSION['customer_menu_access'] = [
        'v' => QR_ACCESS_VERSION,
        'exp' => (int) ($payload['exp'] ?? 0),
    ];
}

function qrAccessSessionValid(): bool
{
    if (session_status() === PHP_SESSION_NONE) {
        return false;
    }

    $access = $_SESSION['customer_menu_access'] ?? null;
    if (!is_array($access)) {
        return false;
    }

    return (int) ($access['exp'] ?? 0) > time();
}

function qrAccessDeny(string $message = 'Please scan the official Brew & Bean QR code at the café to open the menu.'): void
{
    if (session_status() === PHP_SESSION_NONE) {
        require_once __DIR__ . '/session.php';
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
        . '<span class="kicker">Brew &amp; Bean</span>'
        . '<h1>Access denied</h1>'
        . '<p>' . $safeMessage . '</p>'
        . '<div class="actions">'
        . '<a class="btn btn-primary" href="' . $baseUrl . '/index.php">Back to home</a>'
        . '<a class="btn btn-ghost" href="' . $baseUrl . '/modules/authentication/login.php">Staff login</a>'
        . '</div>'
        . '<footer>&copy; ' . $year . ' ' . $brand . '</footer>'
        . '</main></body></html>';

    exit;
}

function qrAccessRequire(string $message = 'Your menu session has expired. Please scan the official Brew & Bean QR code to continue.'): void
{
    if (!qrAccessSessionValid()) {
        qrAccessDeny($message);
    }
}