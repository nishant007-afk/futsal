<?php
/**
 * Auto-cancel unpaid bookings older than configured timeout.
 * Run via cron every 15 minutes (CLI, or the token-protected cron.php trigger).
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/lib/cron_tasks.php';

// CLI/cron only – never via the web directly.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: cron/CLI only.');
}

$r = cron_run_auto_cancel();

$timeoutMinutes = (int)setting('unpaid_cancel_timeout_minutes', '30');
if ($timeoutMinutes <= 0) { $timeoutMinutes = 30; }
if ($r['cancelled'] > 0) {
    echo "Cancelled {$r['cancelled']} unpaid booking(s) older than $timeoutMinutes minutes.\n";
} else {
    echo "No stale unpaid bookings to cancel.\n";
}

if ($r['deactivated'] > 0) {
    echo "Deactivated {$r['deactivated']} ground(s) with expired subscriptions.\n";
} else {
    echo "No grounds needed deactivation.\n";
}
