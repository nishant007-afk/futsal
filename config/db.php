<?php
// Suppress error display in production; keep errors logged only
ini_set('display_errors', '0');
error_reporting(E_ERROR | E_WARNING | E_PARSE);
date_default_timezone_set('Asia/Kathmandu');

require_once __DIR__ . '/env.php';

// Detect the real request scheme. Honour X-Forwarded-Proto only when APP_SCHEME
// is explicitly set (avoids spoofing on shared hosts without trusted proxies).
$__fwd  = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
$__appScheme = env('APP_SCHEME');
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
if ($__appScheme === 'https') {
    $isHttps = true;
    if (!($__fwd === 'https' || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'))) {
        header('Location: https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
        exit;
    }
} elseif ($__fwd === 'https' && in_array(($_SERVER['REMOTE_ADDR'] ?? ''), ['127.0.0.1', '::1'], true)) {
    // Local reverse-proxy case only; do not trust X-Forwarded-Proto from the internet.
    $isHttps = true;
}

// Session lifetime configuration:
// - Standard sessions (without "Remember Me"): 1 hour (3600s) idle inactivity timeout.
// - Remember-me sessions: 30 days (2,592,000s) persistent lifetime.
$idleTimeout = 3600; // 1 hour
$rememberTimeout = 30 * 24 * 60 * 60; // 30 days

$__script = basename($_SERVER['SCRIPT_NAME'] ?? '');
$remember = ($__script === 'login.php' || (($_POST['auth_action'] ?? '') === 'login'))
    && !empty($_POST['remember_me'])
    && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.gc_maxlifetime', (string)$rememberTimeout);

    session_set_cookie_params([
        'lifetime' => $remember ? $rememberTimeout : 0,
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => $isHttps,
        'path'     => '/',
    ]);
    session_start();
}

// Enforce 1-hour idle timeout for active logins without "Remember Me"
if (!empty($_SESSION['user_id'])) {
    if (empty($_SESSION['remember_me'])) {
        if (isset($_SESSION['last_activity']) && (time() - (int)$_SESSION['last_activity'] > $idleTimeout)) {
            // Inactive for more than 1 hour: terminate session
            unset($_SESSION['user_id'], $_SESSION['last_activity'], $GLOBALS['__current_user']);
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_destroy();
            }
            if (session_status() === PHP_SESSION_NONE) {
                session_set_cookie_params([
                    'lifetime' => 0,
                    'httponly' => true,
                    'samesite' => 'Lax',
                    'secure'   => $isHttps,
                    'path'     => '/',
                ]);
                session_start();
            }
        } else {
            $_SESSION['last_activity'] = time();
        }
    } else {
        unset($_SESSION['last_activity']);
    }
}

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');

// CSP Level 3: inline <script>/<style> blocks carry a per-request nonce.
// Compatibility tradeoff: inline attributes (onclick, style="") are still
// allowed via *-src-attr because legacy templates/JS rely on them. Removing
// these requires a dedicated refactor of inline handlers/styles across the app;
// keep nonce enforcement on script/style blocks to block injected tags.
$cspNonce = base64_encode(random_bytes(18));
define('CSP_NONCE', $cspNonce);
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-$cspNonce' https://www.googletagmanager.com https://www.google-analytics.com; script-src-attr 'unsafe-inline'; style-src 'self' 'nonce-$cspNonce' https://fonts.googleapis.com https://cdnjs.cloudflare.com; style-src-attr 'unsafe-inline'; font-src 'self' https://fonts.gstatic.com https://cdnjs.cloudflare.com; img-src 'self' data: blob: https://*.googleusercontent.com https://maps.googleapis.com https://maps.gstatic.com https://tile.openstreetmap.org https://*.tile.openstreetmap.org https://*.basemaps.cartocdn.com https://server.arcgisonline.com https://*.arcgisonline.com https://www.google-analytics.com https://*.google-analytics.com; frame-src https://maps.googleapis.com https://www.google.com https://maps.google.com https://accounts.google.com https://oauth2.googleapis.com; connect-src 'self' https://nominatim.openstreetmap.org https://photon.komoot.io https://www.google-analytics.com https://region1.google-analytics.com https://*.google-analytics.com; base-uri 'self'; frame-ancestors 'self'; object-src 'none';");
if ($isHttps) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// Add the nonce to every inline template block automatically. Responses that
// declare a non-HTML content type (PDF, CSV, ICS, JSON) are left byte-for-byte
// untouched.
if (PHP_SAPI !== 'cli') {
    ob_start(function (string $buffer) use ($cspNonce): string {
        if ($buffer === '') {
            return $buffer;
        }
        $contentType = '';
        foreach (headers_list() as $headerLine) {
            if (stripos($headerLine, 'Content-Type:') === 0) {
                $contentType = $headerLine;
                break;
            }
        }
        if ($contentType !== '' && stripos($contentType, 'text/html') === false) {
            return $buffer;
        }
        $buffer = preg_replace_callback(
            '/<script(?![^>]*\b(?:src|nonce)\s*=)([^>]*)>/i',
            fn(array $m): string => '<script nonce="' . $cspNonce . '"' . $m[1] . '>',
            $buffer
        );
        $buffer = preg_replace_callback(
            '/<style(?![^>]*\bnonce\s*=)([^>]*)>/i',
            fn(array $m): string => '<style nonce="' . $cspNonce . '"' . $m[1] . '>',
            $buffer
        );
        return $buffer;
    });
}
header('Permissions-Policy: geolocation=(self), microphone=(), camera=()');

$__reqUri = $_SERVER['REQUEST_URI'] ?? '';
$__reqScript = $_SERVER['SCRIPT_NAME'] ?? '';
if (preg_match('#(^|/)(admin|manager)(/|$)#i', $__reqUri) || preg_match('#(^|/)(admin|manager)(/|$)#i', $__reqScript)) {
    header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet');
}

define('GOALSPACE_BOOTED', true);
define('DB_HOST', env('DB_HOST', 'localhost'));
define('DB_USER', env('DB_USER', 'root'));
define('DB_PASS', (string)env('DB_PASS', ''));
define('DB_NAME', env('DB_NAME', 'futsal_booking'));
define('DB_PORT', (int)env('DB_PORT', '3306'));

try {
    mysqli_report(MYSQLI_REPORT_OFF);
    $conn = @new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
    if ($conn->connect_error) {
        throw new Exception($conn->connect_error, $conn->connect_errno);
    }
} catch (Throwable $e) {
    error_log('DB connect failed: ' . $e->getMessage() . ' [Host: ' . DB_HOST . ', User: ' . DB_USER . ']');
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');

    $isDev = (strtolower((string)env('APP_ENV')) === 'development') || (strtolower((string)env('APP_DEBUG')) === 'true');
    if (!$isDev) {
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>GoalSpace - Service Temporarily Unavailable</title>';
        echo '<style>body{font-family:system-ui,-apple-system,sans-serif;background:#0a120e;color:#f0f4f1;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:20px;text-align:center}.c{max-width:520px;background:#14221b;border:1px solid #233b2e;padding:32px;border-radius:12px;box-shadow:0 10px 30px rgba(0,0,0,0.5)}h1{font-size:22px;margin:0 0 12px;color:#34d399}p{color:#94a3b8;line-height:1.6;margin:0 0 16px;text-align:center;font-size:14px}a{display:inline-flex;min-height:44px;align-items:center;padding:10px 20px;background:#16a34a;color:#fff;border-radius:8px;font-weight:700;text-decoration:none}</style>';
        echo '</head><body><div class="c"><h1>Service Temporarily Unavailable</h1>';
        echo '<p>GoalSpace is currently unable to connect to the database. Please try refreshing in a few moments.</p>';
        echo '<a href="./">Retry Connection</a></div></body></html>';
        exit;
    }

    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>GoalSpace - Database Configuration</title>';
    echo '<style>body{font-family:system-ui,-apple-system,sans-serif;background:#0a120e;color:#f0f4f1;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:20px;text-align:center}.c{max-width:520px;background:#14221b;border:1px solid #233b2e;padding:32px;border-radius:12px;box-shadow:0 10px 30px rgba(0,0,0,0.5)}h1{font-size:22px;margin:0 0 12px;color:#34d399}p{color:#94a3b8;line-height:1.6;margin:0 0 16px;text-align:left;font-size:14px}.box{background:#0d1813;border:1px solid #1f372a;padding:14px;border-radius:8px;font-family:monospace;font-size:13px;color:#fbbf24;margin-bottom:16px;text-align:left;word-break:break-all;line-height:1.5}a{display:inline-flex;min-height:44px;align-items:center;padding:10px 20px;background:#16a34a;color:#fff;border-radius:8px;font-weight:700;text-decoration:none}</style>';
    echo '</head><body><div class="c"><h1>Database Configuration Needed</h1>';
    echo '<p>GoalSpace cannot connect to the MySQL database. On live hosting (like InfinityFree), <code>localhost</code> is not allowed: you must use your hosting provider\'s remote MySQL hostname.</p>';
    echo '<div class="box"><strong>Error:</strong> ' . htmlspecialchars($e->getMessage()) . '<br><strong>Host:</strong> ' . htmlspecialchars(DB_HOST) . '<br><strong>User:</strong> ' . htmlspecialchars(DB_USER) . '<br><strong>Database:</strong> ' . htmlspecialchars(DB_NAME) . '</div>';
    echo '<p>Please open <code>.env</code> in your hosting Control Panel File Manager and fill in your real database credentials:<br>&bull; <code>DB_HOST=sqlXXX.infinityfree.com</code><br>&bull; <code>DB_USER=if0_...</code><br>&bull; <code>DB_PASS=...</code><br>&bull; <code>DB_NAME=if0_..._goalspace</code></p>';
    echo '<a href="./">Retry Connection</a></div></body></html>';
    exit;
}

mysqli_set_charset($conn, 'utf8mb4');

// Keep MySQL's clock on the same timezone as PHP (Asia/Kathmandu, UTC+05:45).
// Shared hosts often run MySQL in UTC, which made NOW()/CURDATE() disagree
// with the app's local dates: holds expired early, unpaid bookings were
// cancelled hours late and "today" rolled over at the wrong time.
try {
    $__tzOffset = date('P'); // e.g. +05:45
    if ($__tzOffset !== '') {
        $conn->query("SET time_zone = '" . $__tzOffset . "'");
    }
} catch (Throwable $e) {
    error_log('db time_zone sync failed: ' . $e->getMessage());
}

$tableCheck = $conn->query("SHOW TABLES LIKE 'grounds'");
if (!$tableCheck || $tableCheck->num_rows === 0) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>GoalSpace - Database Setup Needed</title>';
    echo '<style>body{font-family:system-ui,-apple-system,sans-serif;background:#0a120e;color:#f0f4f1;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:20px;text-align:center}.c{max-width:540px;background:#14221b;border:1px solid #233b2e;padding:32px;border-radius:12px;box-shadow:0 10px 30px rgba(0,0,0,0.5)}h1{font-size:22px;margin:0 0 12px;color:#34d399}p{color:#94a3b8;line-height:1.6;margin:0 0 16px;text-align:left;font-size:14px}.box{background:#0d1813;border:1px solid #1f372a;padding:14px;border-radius:8px;font-family:monospace;font-size:13px;color:#fbbf24;margin-bottom:16px;text-align:left;word-break:break-all;line-height:1.5}a{display:inline-flex;min-height:44px;align-items:center;padding:10px 20px;background:#16a34a;color:#fff;border-radius:8px;font-weight:700;text-decoration:none}</style>';
    echo '</head><body><div class="c"><h1>Database Connected: Schema Import Needed</h1>';
    echo '<p>Connected successfully to MySQL, but the database tables have not been imported into <code>' . htmlspecialchars(DB_NAME) . '</code> yet.</p>';
    echo '<div class="box">Database: ' . htmlspecialchars(DB_NAME) . '<br>Status: 0 tables found<br>File to import: deploy/database_infinityfree.sql</div>';
    echo '<p><strong>How to complete setup:</strong><br>1. In your InfinityFree Control Panel, click <strong>phpMyAdmin</strong>.<br>2. Select <code>' . htmlspecialchars(DB_NAME) . '</code> in the left sidebar.<br>3. Click the <strong>Import</strong> tab &rarr; Choose <code>database_infinityfree.sql</code> (or <code>database.sql</code>) &rarr; Click <strong>Go</strong>.</p>';
    echo '<a href="./">Refresh Page After Import</a></div></body></html>';
    exit;
}

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/email_check.php';

// Block known exploit tools and malicious bots on every POST request.
// Legitimate search crawlers are never blocked (they never POST).
block_bots();

