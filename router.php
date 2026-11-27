<?php
/**
 * GoalSpace local development router (php -S 0.0.0.0:8080 router.php).
 *
 * - Protects sensitive paths (mirrors production .htaccess).
 * - Maps clean/professional URLs to the existing PHP handlers.
 * - 301-redirects legacy .php / /pages/... URLs to their clean forms.
 */

$rawUri = $_SERVER['REQUEST_URI'] ?? '/';
$parsed = parse_url($rawUri);
$path   = rawurldecode($parsed['path'] ?? '/');
$query  = $parsed['query'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// 1. Block access to dotfiles (.env, .git, .htaccess, etc.)
if (preg_match('#(^|/)\.#', $path)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "403 Forbidden: Direct access to hidden files is prohibited.\n";
    exit;
}

// 2. Block access to sensitive server-side directories and files
if (preg_match('#^/(config|deploy|tools|database|vendor)(/|$)#i', $path) ||
    preg_match('#(^|/)(composer\.(json|lock)|.*\.sql|.*\.log|.*\.docx?|prompt\.txt)$#i', $path)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "403 Forbidden: Access to restricted resources is denied.\n";
    exit;
}

function router_serve(string $file): void {
    if (!is_file($file)) { http_response_code(404); echo "404 Not Found\n"; exit; }
    // Ensure app vars (set by config/db.php and pages) land in global scope so
    // libraries that use `global $conn` work when routed from inside this function.
    global $conn, $config, $db, $mysqli, $pdo, $current_user, $baseUrl, $settings;
    $_SERVER['SCRIPT_FILENAME'] = $file;
    $_SERVER['SCRIPT_NAME'] = '/' . ltrim(str_replace(str_replace('\\','/',__DIR__).'/','',str_replace('\\','/',$file)),'/');
    require $file;
    exit;
}

function router_redirect(string $target, int $code = 301): void {
    // preserve query string if target has none and original did
    global $query;
    if ($query !== '' && strpos($target, '?') === false) $target .= '?' . $query;
    header('Location: ' . $target, true, $code);
    exit;
}

function router_merge_query(array $params): void {
    foreach ($params as $k => $v) { $_GET[$k] = $v; $_REQUEST[$k] = $v; }
    // rebuild QUERY_STRING for scripts that read it
    $_SERVER['QUERY_STRING'] = http_build_query($_GET);
}

// normalize: collapse duplicate slashes, strip trailing slash (except root)
$norm = preg_replace('#/+#', '/', $path);
if ($norm !== '/' && substr($norm, -1) === '/') $norm = rtrim($norm, '/');

// 3. Legacy URL handling: 301 for GET (preserve bookmarks), internal serve for POST (keep form bodies)
$legacyToClean = [
    '/index.php' => '/', '/pages/login.php' => '/login', '/pages/register.php' => '/register',
    '/pages/logout.php' => '/logout', '/pages/forgot_password.php' => '/forgot-password',
    '/pages/reset_password.php' => '/reset-password', '/pages/verify.php' => '/verify',
    '/pages/otp_verify.php' => '/otp-verify', '/pages/change_email_otp.php' => '/change-email-otp',
    '/pages/change_password_otp.php' => '/change-password-otp', '/pages/delete_account_otp.php' => '/delete-account-otp',
    '/pages/my_bookings.php' => '/my-bookings', '/pages/faq.php' => '/faq', '/pages/favorites.php' => '/favorites',
    '/pages/notifications.php' => '/notifications', '/pages/notification_details.php' => '/notification',
    '/pages/profile.php' => '/profile', '/pages/settings.php' => '/settings',
    '/pages/settings_account.php' => '/settings/account', '/pages/settings_notifications.php' => '/settings/notifications',
    '/pages/settings_preferences.php' => '/settings/preferences', '/pages/security.php' => '/security',
    '/pages/courts.php' => '/courts', '/pages/ground.php' => '/court', '/pages/book.php' => '/book',
    '/pages/booking_details.php' => '/booking/details', '/pages/payment.php' => '/payment',
    '/pages/payment_actions.php' => '/payment/actions', '/pages/receipt.php' => '/receipt',
    '/pages/receipt_pdf.php' => '/receipt-pdf', '/booking/ics' => '/booking/ics',
    '/pages/reschedule.php' => '/reschedule', '/pages/thank_you.php' => '/thank-you',
    '/match' => '/match', '/pages/contact_submit.php' => '/contact/submit',
    '/pages/login_google.php' => '/login/google', '/pages/google_setup.php' => '/google/setup',
    '/pages/403.php' => '/403', '/pages/404.php' => '/404', '/pages/500.php' => '/500',
    '/pages/terms.php' => '/terms', '/terms.php' => '/terms', '/pages/page.php' => '/page',
];
$legacyToFile = [];
foreach ($legacyToClean as $lp => $cu) {
    $rel = ($lp === '/index.php') ? '/index.php' : $lp;
    $legacyToFile[$lp] = __DIR__ . $rel;
}
if (isset($legacyToClean[$norm])) {
    $t = $legacyToClean[$norm];
    $specialT = $t;
    if ($norm === '/pages/ground.php' && isset($_GET['id'])) $specialT = '/courts/' . (int)$_GET['id'];
    if (in_array($norm, ['/pages/payment.php','/pages/receipt.php','/pages/receipt_pdf.php','/pages/reschedule.php'], true) && isset($_GET['booking_id'])) {
        $bid = (int)$_GET['booking_id'];
        $map = ['/pages/payment.php'=>'/booking/'.$bid.'/payment','/pages/receipt.php'=>'/booking/'.$bid.'/receipt','/pages/receipt_pdf.php'=>'/booking/'.$bid.'/receipt-pdf','/pages/reschedule.php'=>'/booking/'.$bid.'/reschedule'];
        $specialT = $map[$norm];
    }
    if ($norm === '/pages/booking_details.php' && isset($_GET['id'])) $specialT = '/booking/' . (int)$_GET['id'];
    if ($norm === '/pages/notification_details.php' && isset($_GET['id'])) $specialT = '/notification/' . (int)$_GET['id'];
    if ($norm === '/pages/register.php' && (($_GET['role'] ?? '') === 'manager')) $specialT = '/register/manager';
    if ($norm === '/pages/page.php' && isset($_GET['slug'])) $specialT = '/' . preg_replace('/[^a-z0-9\-]/','', strtolower((string)$_GET['slug']));

    if ($method === 'POST') {
        if (is_file($legacyToFile[$norm])) router_serve($legacyToFile[$norm]);
    } else {
        // redirect; preserve query params that aren't consumed by the clean path shape
        $keep = $_GET;
        if ($norm === '/pages/ground.php') unset($keep['id']);
        if (in_array($norm, ['/pages/payment.php','/pages/receipt.php','/pages/receipt_pdf.php','/pages/reschedule.php'], true)) unset($keep['booking_id']);
        if (in_array($norm, ['/pages/booking_details.php','/pages/notification_details.php'], true)) unset($keep['id']);
        if ($norm === '/pages/register.php') unset($keep['role']);
        if ($norm === '/pages/page.php') unset($keep['slug']);
        $query = http_build_query($keep);
        router_redirect($specialT);
    }
}
// legacy root-level admin/manager .php
if (preg_match('#^/(admin|manager)/(.+)\.php$#', $norm, $m)) {
    $clean = '/' . $m[1] . '/' . str_replace('_','-',$m[2]);
    $file = __DIR__ . '/' . $m[1] . '/' . $m[2] . '.php';
    if ($method === 'POST' && is_file($file)) router_serve($file);
    router_redirect($clean);
}
if ($norm === '/admin') { /* allow */ }
if ($norm === '/manager') { /* allow */ }

// 4. Sitemap (kept)
if ($norm === '/sitemap.xml') {
    router_serve(__DIR__ . '/pages/sitemap.xml.php');
}

// 5. Static files / existing PHP pass-through (assets, uploads, direct .php not redirected above?)
// If a real non-PHP static file exists, let built-in server handle it.
$filePath = __DIR__ . $norm;
if ($norm !== '/' && is_file($filePath)) {
    $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    $allowed = ['css','js','mjs','map','png','jpg','jpeg','gif','svg','webp','ico','woff','woff2','ttf','eot','mp3','wav','mp4','webm','json','txt','xml','webmanifest'];
    if (in_array($ext, $allowed, true)) return false; // let built-in server serve
    // direct .php file that wasn't redirected (e.g. ajax/, or missed): serve it to avoid breakage
    if ($ext === 'php') return false;
}
if ($norm !== '/' && is_dir($filePath)) {
    $idx = $filePath . '/index.php';
    if (is_file($idx)) { router_serve($idx); }
}

// 6. Clean route map -> PHP handlers
$routes = [
    '/' => __DIR__ . '/index.php',
    '/login' => __DIR__ . '/pages/login.php',
    '/register' => __DIR__ . '/pages/register.php',
    '/register/manager' => __DIR__ . '/pages/register.php',
    '/logout' => __DIR__ . '/pages/logout.php',
    '/forgot-password' => __DIR__ . '/pages/forgot_password.php',
    '/reset-password' => __DIR__ . '/pages/reset_password.php',
    '/verify' => __DIR__ . '/pages/verify.php',
    '/otp-verify' => __DIR__ . '/pages/otp_verify.php',
    '/change-email-otp' => __DIR__ . '/pages/change_email_otp.php',
    '/change-password-otp' => __DIR__ . '/pages/change_password_otp.php',
    '/delete-account-otp' => __DIR__ . '/pages/delete_account_otp.php',
    '/my-bookings' => __DIR__ . '/pages/my_bookings.php',
    '/faq' => __DIR__ . '/pages/faq.php',
    '/favorites' => __DIR__ . '/pages/favorites.php',
    '/notifications' => __DIR__ . '/pages/notifications.php',
    '/profile' => __DIR__ . '/pages/profile.php',
    '/settings' => __DIR__ . '/pages/settings.php',
    '/settings/account' => __DIR__ . '/pages/settings_account.php',
    '/settings/notifications' => __DIR__ . '/pages/settings_notifications.php',
    '/settings/preferences' => __DIR__ . '/pages/settings_preferences.php',
    '/security' => __DIR__ . '/pages/security.php',
    '/courts' => __DIR__ . '/pages/courts.php',
    '/book' => __DIR__ . '/pages/book.php',
    '/payment' => __DIR__ . '/pages/payment.php',
    '/payment/actions' => __DIR__ . '/pages/payment_actions.php',
    '/receipt' => __DIR__ . '/pages/receipt.php',
    '/receipt-pdf' => __DIR__ . '/pages/receipt_pdf.php',
    '/reschedule' => __DIR__ . '/pages/reschedule.php',
    '/thank-you' => __DIR__ . '/pages/thank_you.php',
    '/match' => __DIR__ . '/match',
    '/booking/ics' => __DIR__ . '/booking/ics',
    '/contact/submit' => __DIR__ . '/pages/contact_submit.php',
    '/login/google' => __DIR__ . '/pages/login_google.php',
    '/google/setup' => __DIR__ . '/pages/google_setup.php',
    '/auth/google_callback' => __DIR__ . '/auth/google_callback.php',
    '/auth/google-callback' => __DIR__ . '/auth/google_callback.php',
    '/403' => __DIR__ . '/pages/403.php',
    '/404' => __DIR__ . '/pages/404.php',
    '/500' => __DIR__ . '/pages/500.php',
    // slug pages
    '/about' => __DIR__ . '/pages/page.php',
    '/contact' => __DIR__ . '/pages/page.php',
    '/terms' => __DIR__ . '/pages/page.php',
    '/privacy' => __DIR__ . '/pages/page.php',
    '/help' => __DIR__ . '/pages/page.php',
    // admin/manager roots
    '/admin' => __DIR__ . '/admin/dashboard.php',
    '/manager' => __DIR__ . '/manager/dashboard.php',
];
if ($norm === '/register/manager') router_merge_query(['role' => 'manager']);
if (in_array($norm, ['/about','/contact','/terms','/privacy','/help'], true)) router_merge_query(['slug' => ltrim($norm,'/')]);

if (isset($routes[$norm])) router_serve($routes[$norm]);

// dynamic: /courts/{id}  and /courts/{id}/book
if (preg_match('#^/courts/(\d+)$#', $norm, $m)) { router_merge_query(['id' => (int)$m[1]]); router_serve(__DIR__ . '/pages/ground.php'); }
if (preg_match('#^/courts/(\d+)/book$#', $norm, $m)) { router_merge_query(['id' => (int)$m[1]]); router_serve(__DIR__ . '/pages/ground.php'); }

// dynamic: /booking/{id}[/payment|/receipt|/receipt-pdf|/reschedule|/ics]
if (preg_match('#^/booking/(\d+)$#', $norm, $m)) { router_merge_query(['id' => (int)$m[1]]); router_serve(__DIR__ . '/pages/booking_details.php'); }
if (preg_match('#^/booking/(\d+)/payment$#', $norm, $m)) { router_merge_query(['booking_id' => (int)$m[1]]); router_serve(__DIR__ . '/pages/payment.php'); }
if (preg_match('#^/booking/(\d+)/receipt$#', $norm, $m)) { router_merge_query(['booking_id' => (int)$m[1]]); router_serve(__DIR__ . '/pages/receipt.php'); }
if (preg_match('#^/booking/(\d+)/receipt-pdf$#', $norm, $m)) { router_merge_query(['booking_id' => (int)$m[1]]); router_serve(__DIR__ . '/pages/receipt_pdf.php'); }
if (preg_match('#^/booking/(\d+)/reschedule$#', $norm, $m)) { router_merge_query(['booking_id' => (int)$m[1]]); router_serve(__DIR__ . '/pages/reschedule.php'); }

// dynamic: /notification/{id}
if (preg_match('#^/notification/(\d+)$#', $norm, $m)) { router_merge_query(['id' => (int)$m[1]]); router_serve(__DIR__ . '/pages/notification_details.php'); }

// admin/manager clean paths: /admin/foo-bar -> admin/foo_bar.php (fallback foo-bar.php)
if (preg_match('#^/(admin|manager)/([a-z0-9][a-z0-9\-/]*)$#', $norm, $m)) {
    $area = $m[1]; $rest = $m[2];
    $candidates = [
        __DIR__ . '/' . $area . '/' . $rest . '.php',
        __DIR__ . '/' . $area . '/' . str_replace('-', '_', $rest) . '.php',
    ];
    foreach ($candidates as $c) if (is_file($c)) router_serve($c);
}

// 7. Fallback: if a real file exists let built-in server try; else 404 page
if ($norm !== '/' && file_exists(__DIR__ . $norm)) return false;

http_response_code(404);
if (is_file(__DIR__ . '/pages/404.php')) { router_serve(__DIR__ . '/pages/404.php'); }
echo "404 Not Found\n";
