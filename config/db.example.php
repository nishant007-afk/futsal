<?php
$idleTimeout = 3600; // 1 hour
$rememberTimeout = 30 * 24 * 60 * 60; // 30 days
$remember = !empty($_POST['remember_me']) && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

ini_set('session.gc_maxlifetime', (string)$rememberTimeout);

session_set_cookie_params([
    'lifetime' => $remember ? $rememberTimeout : 0,
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    'path' => '/',
]);
session_start();

if (!empty($_SESSION['user_id'])) {
    if (empty($_SESSION['remember_me'])) {
        if (isset($_SESSION['last_activity']) && (time() - (int)$_SESSION['last_activity'] > $idleTimeout)) {
            unset($_SESSION['user_id'], $_SESSION['last_activity']);
            session_destroy();
            session_start();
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
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

define('DB_HOST', 'localhost');
define('DB_USER', 'your_db_user');
define('DB_PASS', 'your_db_password');
define('DB_NAME', 'futsal_booking');
define('DB_PORT', 3306);

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);

if ($conn->connect_error) {
    die('Database connection failed: ' . $conn->connect_error);
}

mysqli_set_charset($conn, 'utf8mb4');

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/email_check.php';

release_stale_bookings();
sync_subscription_grounds();
