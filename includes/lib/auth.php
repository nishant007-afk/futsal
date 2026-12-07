<?php

function is_logged_in(): bool
{
    return isset($_SESSION['user_id']);
}

function current_user(): ?array
{
    if (!is_logged_in()) {
        return null;
    }
    // Cache per request to avoid N+1 queries
    if (isset($GLOBALS['__current_user'])) {
        return $GLOBALS['__current_user'];
    }
    global $conn;
    $stmt = $conn->prepare('SELECT id, name, email, phone, avatar, role, email_verified, created_at, notify_bookings, notify_promo, notify_expiry, notify_sms, password FROM users WHERE id = ?');
    $stmt->bind_param('i', $_SESSION['user_id']);
    $stmt->execute();
    $result = $stmt->get_result();
    $user = $result->fetch_assoc();
    if (!$user) {
        unset($_SESSION['user_id'], $_SESSION['auth_fingerprint'], $GLOBALS['__current_user']);
        return null;
    }
    // Password changes invalidate other sessions without a session table: the
    // stored hash is the version marker.
    $fingerprint = hash('sha256', (string)$user['password']);
    if (!empty($_SESSION['auth_fingerprint']) && !hash_equals($_SESSION['auth_fingerprint'], $fingerprint)) {
        unset($_SESSION['user_id'], $_SESSION['auth_fingerprint'], $GLOBALS['__current_user']);
        return null;
    }
    if (empty($_SESSION['auth_fingerprint'])) {
        $_SESSION['auth_fingerprint'] = $fingerprint;
    }
    unset($user['password']);
    $GLOBALS['__current_user'] = $user;
    return $GLOBALS['__current_user'];
}

function is_admin(): bool
{
    return is_role('admin');
}

function is_manager(): bool
{
    return is_role('manager');
}

function is_player(): bool
{
    return is_role('user');
}

function is_role(string $role): bool
{
    $user = current_user();
    return $user !== null && $user['role'] === $role;
}

function user_owns_ground(int $ground_id): bool
{
    if (is_admin()) {
        return true;
    }
    if (!is_manager()) {
        return false;
    }
    global $conn;
    $stmt = $conn->prepare('SELECT id FROM grounds WHERE id = ? AND manager_id = ?');
    $stmt->bind_param('ii', $ground_id, $_SESSION['user_id']);
    $stmt->execute();
    return $stmt->get_result()->num_rows > 0;
}

function remember_return_path(): void
{
    if (is_logged_in()) {
        return;
    }
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    if ($uri === '' || isset($_SESSION['return_path'])) {
        return;
    }
    $path = parse_url($uri, PHP_URL_PATH);
    $query = parse_url($uri, PHP_URL_QUERY);
    if (!is_string($path) || $path === '') {
        return;
    }
    $script = basename($path);
    // Never bounce back to auth entry points (avoids loops).
    if (in_array($script, ['login.php', 'register.php', 'logout.php', 'forgot_password.php', 'otp_verify.php', 'verify.php'], true)) {
        return;
    }
    $rel = $path;
    $base = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
    if ($base !== '' && str_starts_with($path, $base)) {
        $rel = substr($path, strlen($base)) ?: '/';
    }
    if ($rel === '' || $rel[0] !== '/') {
        $rel = '/' . ltrim($rel, '/');
    }
    $_SESSION['return_path'] = $rel . ($query ? '?' . $query : '');
}

function require_login(): void
{
    if (!is_logged_in()) {
        remember_return_path();
        header('Location: ' . base_url('login'));
        exit;
    }
}

function require_admin(): void
{
    header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet', true);
    if (!is_admin()) {
        header('Location: ' . base_url('/'));
        exit;
    }

    $configured = trim((string)env('ADMIN_IPS', ''));
    if ($configured !== '') {
        $allowed = array_filter(array_map('trim', explode(',', $configured)));
        $current = $_SERVER['REMOTE_ADDR'] ?? '';
        $isLocal = in_array($current, ['127.0.0.1', '::1'], true) && (in_array('127.0.0.1', $allowed, true) || in_array('::1', $allowed, true));
        if (!$isLocal && !in_array($current, $allowed, true)) {
            header('Location: ' . base_url('/'));
            exit;
        }
    }
}

function require_manager(): void
{
    header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet', true);
    if (!is_manager() && !is_admin()) {
        header('Location: ' . base_url('/'));
        exit;
    }

    $configured = trim((string)env('MANAGER_IPS', ''));
    if ($configured !== '') {
        $allowed = array_filter(array_map('trim', explode(',', $configured)));
        $current = $_SERVER['REMOTE_ADDR'] ?? '';
        $isLocal = in_array($current, ['127.0.0.1', '::1'], true) && (in_array('127.0.0.1', $allowed, true) || in_array('::1', $allowed, true));
        if (!$isLocal && !in_array($current, $allowed, true)) {
            header('Location: ' . base_url('/'));
            exit;
        }
    }
}

/**
 * Player-only guard. Unlike require_login() this also enforces the role, so a
 * logged-in manager/admin cannot book, pay, reschedule or generate receipts.
 */
function require_player(): void
{
    if (!is_logged_in()) {
        remember_return_path();
        header('Location: ' . base_url('login'));
        exit;
    }
    if (!is_player()) {
        header('Location: ' . base_url('/'));
        exit;
    }
}

/* ---- Trusted device (skips the periodic login OTP) ----
   Issued only after a successful password login — and, on the OTP path,
   only after the code verified — with "Remember this device" ticked.
   The cookie is HMAC-signed with a key derived from the stored password
   hash (plus the optional DEVICE_TRUST_KEY env secret), so changing the
   password invalidates every outstanding trusted-device cookie. It never
   logs anyone in by itself: login.php only consults it after the
   password has verified, to skip the every-6th-login OTP. */
function trusted_device_key(string $passwordHash): string
{
    $secret = function_exists('env') ? (string)env('DEVICE_TRUST_KEY', '') : '';
    return hash('sha256', $secret . '|' . $passwordHash);
}

function trusted_device_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (function_exists('env') && env('APP_SCHEME') === 'https');
}

function issue_trusted_device_cookie(int $userId, string $passwordHash): void
{
    $expires = time() + 30 * 24 * 60 * 60;
    $sig = hash_hmac('sha256', $userId . '.' . $expires, trusted_device_key($passwordHash));
    setcookie('gs_trusted_device', $userId . '.' . $expires . '.' . $sig, [
        'expires' => $expires,
        'path' => '/',
        'secure' => trusted_device_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function has_trusted_device_cookie(int $userId, string $passwordHash): bool
{
    $raw = (string)($_COOKIE['gs_trusted_device'] ?? '');
    if ($raw === '') {
        return false;
    }
    $parts = explode('.', $raw);
    if (count($parts) !== 3) {
        return false;
    }
    [$cookieUserId, $cookieExpires, $cookieSig] = $parts;
    if ((int)$cookieUserId !== $userId || (int)$cookieExpires < time()) {
        return false;
    }
    $expected = hash_hmac('sha256', $cookieUserId . '.' . $cookieExpires, trusted_device_key($passwordHash));
    return hash_equals($expected, $cookieSig);
}

function clear_trusted_device_cookie(): void
{
    setcookie('gs_trusted_device', '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => trusted_device_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
