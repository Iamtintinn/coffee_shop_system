<?php

function securityClientIp(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    return '0.0.0.0';
}

function securityUserAgent(): string
{
    $ua = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown'));
    $ua = preg_replace('/[\x00-\x1F\x7F]/', '', $ua) ?? 'Unknown';
    return substr($ua, 0, 255);
}

function parseUserAgentInfo(string $ua): array
{
    $uaLower = strtolower($ua);
    $browser = 'Unknown Browser';
    $os = 'Unknown OS';
    $device = 'Desktop';

    if (str_contains($uaLower, 'edg/')) $browser = 'Edge';
    elseif (str_contains($uaLower, 'opr/') || str_contains($uaLower, 'opera')) $browser = 'Opera';
    elseif (str_contains($uaLower, 'chrome/') && !str_contains($uaLower, 'edg/')) $browser = 'Chrome';
    elseif (str_contains($uaLower, 'firefox/')) $browser = 'Firefox';
    elseif (str_contains($uaLower, 'safari/') && !str_contains($uaLower, 'chrome/')) $browser = 'Safari';

    if (str_contains($uaLower, 'iphone')) { $os = 'iOS'; $device = 'iPhone'; }
    elseif (str_contains($uaLower, 'ipad')) { $os = 'iPadOS'; $device = 'iPad'; }
    elseif (str_contains($uaLower, 'android')) { $os = 'Android'; $device = str_contains($uaLower, 'mobile') ? 'Android Phone' : 'Android Tablet'; }
    elseif (str_contains($uaLower, 'windows')) { $os = 'Windows'; $device = 'Windows PC'; }
    elseif (str_contains($uaLower, 'mac os x') || str_contains($uaLower, 'macintosh')) { $os = 'macOS'; $device = 'Mac'; }
    elseif (str_contains($uaLower, 'linux')) { $os = 'Linux'; $device = 'Linux PC'; }

    return ['browser' => $browser, 'os' => $os, 'device' => $device];
}

function approximateLocationFromIp(string $ip): ?string
{
    if ($ip === '' || $ip === '0.0.0.0' || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        return 'Local network';
    }
    // Best-effort, short timeout; never block auth on failure.
    $ctx = stream_context_create(['http' => ['timeout' => 1.2, 'ignore_errors' => true]]);
    $raw = @file_get_contents('http://ip-api.com/json/' . rawurlencode($ip) . '?fields=status,country,regionName,city', false, $ctx);
    if (!$raw) return null;
    $data = json_decode($raw, true);
    if (!is_array($data) || ($data['status'] ?? '') !== 'success') return null;
    $parts = array_filter([(string) ($data['city'] ?? ''), (string) ($data['regionName'] ?? ''), (string) ($data['country'] ?? '')]);
    $loc = implode(', ', $parts);
    return $loc !== '' ? substr($loc, 0, 150) : null;
}

function logActivity(PDO $pdo, ?int $userId, string $action, string $description, string $status = 'success', ?string $ip = null, ?string $ua = null): void
{
    try {
        $ip = $ip ?? securityClientIp();
        $ua = $ua ?? securityUserAgent();
        $stmt = $pdo->prepare('INSERT INTO activity_logs (user_id, action, description, ip_address, user_agent, status) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$userId, substr($action, 0, 100), $description, $ip, $ua, $status === 'failed' ? 'failed' : 'success']);
    } catch (Throwable $e) {
        error_log('logActivity error: ' . $e->getMessage());
    }
}

function ensureSessionToken(): string
{
    if (empty($_SESSION['session_token']) || !is_string($_SESSION['session_token'])) {
        $_SESSION['session_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['session_token'];
}

function currentSessionId(): string
{
    return session_id();
}

function registerUserSession(PDO $pdo, int $userId): void
{
    try {
        $sid = currentSessionId();
        $token = ensureSessionToken();
        $ua = securityUserAgent();
        $info = parseUserAgentInfo($ua);
        $ip = securityClientIp();
        $loc = approximateLocationFromIp($ip);
        $hash = hash('sha256', $token);
        $stmt = $pdo->prepare('INSERT INTO user_sessions (user_id, session_id, session_token_hash, ip_address, user_agent, device_name, browser_name, os_name, location, last_active_at, is_current)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), 1)
            ON DUPLICATE KEY UPDATE user_id=VALUES(user_id), session_token_hash=VALUES(session_token_hash), ip_address=VALUES(ip_address), user_agent=VALUES(user_agent), device_name=VALUES(device_name), browser_name=VALUES(browser_name), os_name=VALUES(os_name), location=COALESCE(VALUES(location), location), last_active_at=NOW(), revoked_at=NULL, revoked_by_session_id=NULL');
        $stmt->execute([$userId, $sid, $hash, $ip, $ua, $info['device'], $info['browser'], $info['os'], $loc]);
    } catch (Throwable $e) {
        error_log('registerUserSession error: ' . $e->getMessage());
    }
}

function touchUserSession(PDO $pdo): void
{
    if (!isLoggedIn()) return;
    $sid = currentSessionId();
    $uid = (int) $_SESSION['user_id'];
    $token = ensureSessionToken();
    $hash = hash('sha256', $token);
    try {
        // Validate session is not revoked; if revoked, force logout.
        $stmt = $pdo->prepare('SELECT id, revoked_at, session_token_hash FROM user_sessions WHERE session_id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([$sid, $uid]);
        $row = $stmt->fetch();
        if ($row) {
            if (!empty($row['revoked_at']) || !hash_equals((string) $row['session_token_hash'], $hash)) {
                forceLocalLogout(false);
                return;
            }
            $upd = $pdo->prepare('UPDATE user_sessions SET last_active_at = NOW(), ip_address = ?, user_agent = ? WHERE id = ?');
            $upd->execute([securityClientIp(), securityUserAgent(), $row['id']]);
        } else {
            // Session exists in PHP but not tracked (legacy login); register it.
            registerUserSession($pdo, $uid);
        }
    } catch (Throwable $e) {
        error_log('touchUserSession error: ' . $e->getMessage());
    }
}

function forceLocalLogout(bool $redirect = true): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    if ($redirect) {
        header('Location: ' . BASE_URL . '/modules/authentication/login.php');
        exit;
    }
}

function revokeUserSession(PDO $pdo, int $userId, string $sessionId, string $revokedBy): bool
{
    try {
        $stmt = $pdo->prepare('UPDATE user_sessions SET revoked_at = NOW(), revoked_by_session_id = ? WHERE user_id = ? AND session_id = ? AND revoked_at IS NULL');
        $stmt->execute([$revokedBy, $userId, $sessionId]);
        return $stmt->rowCount() > 0;
    } catch (Throwable $e) {
        error_log('revokeUserSession error: ' . $e->getMessage());
        return false;
    }
}

function revokeOtherUserSessions(PDO $pdo, int $userId, string $currentSessionId): int
{
    try {
        $stmt = $pdo->prepare('UPDATE user_sessions SET revoked_at = NOW(), revoked_by_session_id = ? WHERE user_id = ? AND session_id <> ? AND revoked_at IS NULL');
        $stmt->execute([$currentSessionId, $userId, $currentSessionId]);
        return $stmt->rowCount();
    } catch (Throwable $e) {
        error_log('revokeOtherUserSessions error: ' . $e->getMessage());
        return 0;
    }
}
