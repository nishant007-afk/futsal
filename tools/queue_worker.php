<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}
/**
 * GoalSpace Email Queue Worker
 * Processes queued background emails asynchronously without blocking web requests.
 *
 * Usage:
 *   php tools/queue_worker.php              # Process pending queue items
 *   php tools/queue_worker.php --limit=100  # Process up to 100 items
 *
 * The work itself lives in includes/lib/cron_tasks.php so the web trigger
 * (cron.php) runs exactly the same code.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/lib/cron_tasks.php';

$limit = 50;
foreach ($argv as $arg) {
    if (strpos($arg, '--limit=') === 0) {
        $limit = max(1, min(500, (int)substr($arg, 8)));
    }
}

$r = cron_run_email_queue($limit);

if ($r['processed'] === 0) {
    echo "Email queue is empty. No pending items.\n";
} else {
    echo "Queue worker processed {$r['processed']} items ({$r['sent']} sent, {$r['failed']} failed).\n";
}
