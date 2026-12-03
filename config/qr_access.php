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

function qrAccessTimezone(): DateTimeZone
{
    static $tz = null;
    if ($tz === null) {
        $tz = new DateTimeZone(defined('APP_TIMEZONE') ? APP_TIMEZONE : 'Asia/Manila');
    }
    return $tz;
}

function qrAccessEnsureTimezone(): void
{
    static $done = false;
    if ($done) {
        return;
    }

    global $pdo;
    if (!isset($pdo)) {
        return;
    }
    $done = true;
    try {
        $pdo->exec("SET time_zone = '+08:00'");
    } catch (Throwable $e) {
        error_log('QR timezone set failed: ' . $e->getMessage());
    }
}

function qrAccessUserIsAdmin(): bool
{
    $role = isset($_SESSION['role']) && is_string($_SESSION['role']) ? $_SESSION['role'] : '';
    return $role === 'admin' || $role === 'manager';
}

function qrAccessFormatDateTime(?string $value, string $format = 'Y-m-d h:i A'): string
{
    if ($value === null || trim($value) === '') {
        return '—';
    }

    try {
        $dt = new DateTimeImmutable($value, qrAccessTimezone());
        return $dt->format($format);
    } catch (Throwable $e) {
        return '—';
    }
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

    if ($expiresAt <= $now || ($issuedAt !== 0 && $issuedAt > $now + 60)) {
        return null;
    }

    if (!hash_equals(qrAccessCurrentToken(), $token)) {
        return null;
    }

    return $payload;
}

function qrAccessTokenFile(): string
{
    return __DIR__ . '/qr_menu_token.key';
}

function qrAccessBuildToken(string $nonce): string
{
    $payload = [
        'v' => QR_ACCESS_VERSION,
        'iat' => 0,
        'exp' => 4102444800,
        'n' => $nonce,
    ];

    $body = qrAccessBase64UrlEncode((string) json_encode($payload, JSON_UNESCAPED_SLASHES));
    $signature = hash_hmac('sha256', $body, qrAccessSecret(), true);

    return $body . '.' . qrAccessBase64UrlEncode($signature);
}

function qrAccessCurrentToken(): string
{
    global $qrAccessTokenCache;
    if (is_string($qrAccessTokenCache) && $qrAccessTokenCache !== '') {
        return $qrAccessTokenCache;
    }

    $file = qrAccessTokenFile();
    if (is_file($file) && is_readable($file)) {
        $stored = @file_get_contents($file);
        if (is_string($stored)) {
            $stored = trim($stored);
            if ($stored !== '' && strpos($stored, '.') !== false) {
                $qrAccessTokenCache = $stored;
                return $stored;
            }
        }
    }

    $token = qrAccessBuildToken(bin2hex(random_bytes(16)));
    @file_put_contents($file, $token, LOCK_EX);
    @chmod($file, 0600);
    $qrAccessTokenCache = $token;
    return $token;
}

function qrAccessIssueMenuToken(): string
{
    global $qrAccessTokenCache;

    $token = qrAccessBuildToken(bin2hex(random_bytes(16)));
    $file = qrAccessTokenFile();
    @file_put_contents($file, $token, LOCK_EX);
    @chmod($file, 0600);
    $qrAccessTokenCache = $token;

    return $token;
}

function qrAccessPermanentToken(): string
{
    return qrAccessCurrentToken();
}

function qrAccessMenuUrl(int $ttl = QR_ACCESS_TTL): string
{
    return qrAccessBaseUrl() . '?t=' . qrAccessPermanentToken();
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

if (!defined('QR_SESSION_COOKIE')) {
    define('QR_SESSION_COOKIE', 'bb_qr_session');
}

if (!defined('QR_SESSION_TTL')) {
    define('QR_SESSION_TTL', 3600);
}

function qrAccessIsHttps(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    return strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function qrAccessClientIp(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return is_string($ip) ? substr($ip, 0, 45) : '';
}

function qrAccessCookiePath(): string
{
    $path = parse_url(BASE_URL, PHP_URL_PATH);
    if (!is_string($path)) {
        $path = '';
    }
    return rtrim($path, '/') . '/order';
}

function qrAccessCleanupExpired(): void
{
    global $pdo;
    if (!isset($pdo)) {
        return;
    }
    try {
        $pdo->prepare('DELETE FROM qr_sessions WHERE expires_at < (NOW() - INTERVAL 1 DAY)')->execute();
    } catch (Throwable $e) {
    }
}

function qrAccessEnsureSchema(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    global $pdo;
    if (!isset($pdo)) {
        return;
    }
    qrAccessEnsureTimezone();
    try {
        $pdo->exec(
            "CREATE TABLE IF NOT EXISTS qr_sessions (
                session_id INT AUTO_INCREMENT PRIMARY KEY,
                token_hash CHAR(64) NOT NULL UNIQUE,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                expires_at TIMESTAMP NOT NULL,
                revoked_at TIMESTAMP NULL DEFAULT NULL,
                last_ip VARCHAR(45) DEFAULT NULL,
                access_count INT NOT NULL DEFAULT 0,
                last_seen_at TIMESTAMP NULL DEFAULT NULL,
                KEY idx_qr_sessions_expires (expires_at),
                KEY idx_qr_sessions_revoked (revoked_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    } catch (Throwable $e) {
        error_log('QR schema ensure failed: ' . $e->getMessage());
    }
}

function qrAccessCreateSession(): void
{
    global $pdo;
    if (!isset($pdo)) {
        return;
    }

    qrAccessEnsureSchema();

    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $ttl = QR_SESSION_TTL;
    $ip = qrAccessClientIp();

    try {
        $stmt = $pdo->prepare('INSERT INTO qr_sessions (token_hash, expires_at, last_ip, last_seen_at, access_count) VALUES (?, (NOW() + INTERVAL ? SECOND), ?, NOW(), 1)');
        $stmt->execute([$hash, $ttl, $ip]);
    } catch (Throwable $e) {
        error_log('QR session create failed: ' . $e->getMessage());
    }

    setcookie(QR_SESSION_COOKIE, $token, [
        'expires' => time() + $ttl,
        'path' => qrAccessCookiePath(),
        'secure' => qrAccessIsHttps(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    qrAccessCleanupExpired();
}

function qrAccessReadCookieToken(): ?string
{
    $token = $_COOKIE[QR_SESSION_COOKIE] ?? '';
    return (is_string($token) && preg_match('/^[a-f0-9]{64}$/', $token)) ? $token : null;
}

function qrAccessValidateSession(): ?array
{
    $token = qrAccessReadCookieToken();
    if ($token === null) {
        return null;
    }

    global $pdo;
    if (!isset($pdo)) {
        return null;
    }

    qrAccessEnsureSchema();

    try {
        $stmt = $pdo->prepare('SELECT session_id, token_hash, created_at, expires_at, revoked_at, last_ip, access_count FROM qr_sessions WHERE token_hash = ? AND revoked_at IS NULL AND expires_at > NOW() LIMIT 1');
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch();

        if (!$row) {
            return null;
        }

        try {
            $pdo->prepare('UPDATE qr_sessions SET last_seen_at = NOW(), last_ip = ?, access_count = access_count + 1 WHERE session_id = ?')
                ->execute([qrAccessClientIp(), (int) $row['session_id']]);
        } catch (Throwable $e) {
        }

        return $row;
    } catch (Throwable $e) {
        error_log('QR session validate failed: ' . $e->getMessage());
        return null;
    }
}

function qrAccessSessionValid(): bool
{
    return qrAccessValidateSession() !== null;
}

function qrAccessRevokeCurrent(): void
{
    $token = qrAccessReadCookieToken();
    if ($token !== null) {
        global $pdo;
        if (isset($pdo)) {
            try {
                $pdo->prepare('UPDATE qr_sessions SET revoked_at = NOW() WHERE token_hash = ? AND revoked_at IS NULL')
                    ->execute([hash('sha256', $token)]);
            } catch (Throwable $e) {
            }
        }
    }

    setcookie(QR_SESSION_COOKIE, '', [
        'expires' => time() - 3600,
        'path' => qrAccessCookiePath(),
        'secure' => qrAccessIsHttps(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function qrAccessRateLimit(string $bucket, int $max, int $window): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return true;
    }

    $key = 'qr_rl_' . $bucket;
    $now = time();
    $attempts = $_SESSION[$key] ?? [];
    if (!is_array($attempts)) {
        $attempts = [];
    }
    $attempts = array_values(array_filter($attempts, static fn ($t) => ($now - (int) $t) < $window));

    if (count($attempts) >= $max) {
        $_SESSION[$key] = $attempts;
        return false;
    }

    $attempts[] = $now;
    $_SESSION[$key] = $attempts;
    return true;
}

function qrAccessAdminListActive(): array
{
    global $pdo;
    if (!isset($pdo)) {
        return [];
    }
    try {
        $rows = $pdo->query("SELECT session_id, created_at, expires_at, revoked_at, last_ip, access_count, last_seen_at FROM qr_sessions WHERE revoked_at IS NULL AND expires_at > NOW() ORDER BY created_at DESC LIMIT 100")->fetchAll();
        return is_array($rows) ? $rows : [];
    } catch (Throwable $e) {
        return [];
    }
}

function qrAccessAdminRevoke(int $sessionId): bool
{
    global $pdo;
    if (!isset($pdo) || $sessionId <= 0) {
        return false;
    }
    qrAccessEnsureTimezone();
    try {
        $stmt = $pdo->prepare('UPDATE qr_sessions SET revoked_at = NOW() WHERE session_id = ? AND revoked_at IS NULL');
        $stmt->execute([$sessionId]);
        return $stmt->rowCount() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

function qrAccessAdminListAll(): array
{
    global $pdo;
    if (!isset($pdo)) {
        return [];
    }
    qrAccessEnsureTimezone();
    try {
        $rows = $pdo->query(
            "SELECT session_id,
                    DATE_FORMAT(created_at, '%Y-%m-%d %h:%i %p') AS created_display,
                    DATE_FORMAT(expires_at, '%Y-%m-%d %h:%i %p') AS expires_display,
                    DATE_FORMAT(last_seen_at, '%Y-%m-%d %h:%i %p') AS last_seen_display,
                    last_ip,
                    access_count,
                    (revoked_at IS NOT NULL) AS is_revoked,
                    (revoked_at IS NULL AND expires_at <= NOW()) AS is_expired
             FROM qr_sessions
             ORDER BY created_at DESC
             LIMIT 200"
        )->fetchAll();

        if (!is_array($rows)) {
            return [];
        }

        foreach ($rows as &$row) {
            $revoked = (int) ($row['is_revoked'] ?? 0) === 1;
            $expired = (int) ($row['is_expired'] ?? 0) === 1;
            $row['status'] = $revoked ? 'Revoked' : ($expired ? 'Expired' : 'Active');
            $row['created_display'] = $row['created_display'] ?: '—';
            $row['expires_display'] = $row['expires_display'] ?: '—';
            $row['last_seen_display'] = $row['last_seen_display'] ?: '—';
        }
        unset($row);

        return $rows;
    } catch (Throwable $e) {
        error_log('QR admin list failed: ' . $e->getMessage());
        return [];
    }
}

function qrAccessMaskIp(?string $ip): string
{
    $ip = trim((string) $ip);
    if ($ip === '' || $ip === 'Unknown') {
        return 'Unknown';
    }

    if (strpos($ip, ':') !== false) {
        $parts = explode(':', $ip);
        $keep = array_slice($parts, 0, 2);
        return implode(':', $keep) . ':••••';
    }

    $parts = explode('.', $ip);
    if (count($parts) === 4) {
        return $parts[0] . '.' . $parts[1] . '.•••.•••';
    }

    return '••••';
}

function qrAccessAdminActiveCount(): int
{
    global $pdo;
    if (!isset($pdo)) {
        return 0;
    }
    qrAccessEnsureTimezone();
    try {
        return (int) $pdo->query("SELECT COUNT(*) FROM qr_sessions WHERE revoked_at IS NULL AND expires_at > NOW()")->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

function qrAccessAdminDeleteExpired(): int
{
    global $pdo;
    if (!isset($pdo)) {
        return 0;
    }
    qrAccessEnsureTimezone();
    try {
        $stmt = $pdo->prepare('DELETE FROM qr_sessions WHERE expires_at < NOW() AND revoked_at IS NULL');
        $stmt->execute();
        return (int) $stmt->rowCount();
    } catch (Throwable $e) {
        error_log('QR delete expired failed: ' . $e->getMessage());
        return 0;
    }
}

function qrAccessAdminDeleteSession(int $sessionId): bool
{
    global $pdo;
    if (!isset($pdo) || $sessionId <= 0) {
        return false;
    }
    qrAccessEnsureTimezone();
    try {
        $stmt = $pdo->prepare('DELETE FROM qr_sessions WHERE session_id = ?');
        $stmt->execute([$sessionId]);
        return $stmt->rowCount() > 0;
    } catch (Throwable $e) {
        error_log('QR delete session failed: ' . $e->getMessage());
        return false;
    }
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