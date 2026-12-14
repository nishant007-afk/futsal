<?php
/**
 * Production front controller for hosts without working .htaccess
 * rewrites (goalspace.free.nf does not persist .htaccess via FTP).
 *
 * index.php is the default document: it runs for '/' and, on hosts
 * configured with a fallback, for unknown paths. Delegation rules:
 *  - '/' and real files on disk run themselves (homepage handler in
 *    the $fcHome block below, copied from the original index.php).
 *  - Everything else is handed to router.php, which owns the clean
 *    route map. Router helpers carry unique names, so including it
 *    after the homepage handler can never redeclare anything.
 */
$fcDone = false;
$fcHome = function (): void {
    require_once __DIR__ . '/config/db.php';

    $view = 'landing';

    if (is_logged_in()) {
        $user = current_user();
        if ($user['role'] === 'manager') {
            redirect('manager/dashboard');
        }
        if ($user['role'] === 'admin') {
            redirect('admin/dashboard');
        }
        $view = 'player';
    }

    $page_title = $view === 'landing' ? 'Book Futsal Courts Online' : 'My Home';
    $page_description = $view === 'landing'
        ? 'Book futsal courts online in Kathmandu, Nepal. Find a free court near you, pick your slot, and pay securely on GoalSpace.'
        : 'Your GoalSpace dashboard - view your upcoming bookings, browse courts, and manage your schedule.';

    require __DIR__ . '/includes/header.php';
    require __DIR__ . '/includes/views/' . $view . '_home.php';
    require __DIR__ . '/includes/footer.php';
};

$fcUri = $_SERVER['REQUEST_URI'] ?? '/';
$fcPath = rawurldecode((string)(parse_url($fcUri, PHP_URL_PATH) ?? '/'));
$fcNorm = preg_replace('#/+#', '/', $fcPath);
if ($fcNorm !== '/' && substr($fcNorm, -1) === '/') $fcNorm = rtrim($fcNorm, '/');

if ($fcNorm === '/') {
    $fcHome();
    $fcDone = true;
} elseif (is_file(__DIR__ . $fcNorm)) {
    // Real file (assets, uploads, direct .php): include it ourselves.
    // (Apache only reaches this script for such paths when configured
    // to fall back here; direct hits normally bypass index.php.)
    $fcExt = strtolower(pathinfo($fcNorm, PATHINFO_EXTENSION));
    $fcStatic = in_array($fcExt, ['css','js','mjs','map','png','jpg','jpeg','gif','svg','webp','ico','woff','woff2','ttf','eot','mp3','wav','mp4','webm','json','txt','xml'], true);
    if ($fcStatic) {
        header('Content-Type: ' . (function_exists('mime_content_type') ? (mime_content_type(__DIR__ . $fcNorm) ?: 'application/octet-stream') : 'application/octet-stream'));
        readfile(__DIR__ . $fcNorm);
    } else {
        require __DIR__ . $fcNorm;
    }
    $fcDone = true;
}

if (!$fcDone) {
    require __DIR__ . '/router.php';
}
