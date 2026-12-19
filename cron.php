<?php
/**
 * Token-protected web trigger for background jobs.
 *
 * Free shared hosting (e.g. InfinityFree) provides no cron and no SSH, so an
 * external scheduler can call:
 *
 *   https://example.com/cron.php?token=...            (both jobs)
 *   https://example.com/cron.php?token=...&task=mail  (email queue only)
 *   https://example.com/cron.php?token=...&task=cancel (unpaid cancellations)
 *
 * The token is read from CRON_TOKEN in .env. If it is empty the endpoint stays
 * closed, so a forgotten key fails safe.
 */

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/lib/cron_tasks.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

$expected = trim((string)env('CRON_TOKEN', ''));
if ($expected === '') {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'cron not configured']);
    exit;
}

$given = (string)($_GET['token'] ?? $_SERVER['HTTP_X_CRON_TOKEN'] ?? '');
if (!hash_equals($expected, $given)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden']);
    exit;
}

$task = (string)($_GET['task'] ?? 'all');
if (!in_array($task, ['all', 'mail', 'cancel'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'unknown task']);
    exit;
}

// Prevent overlapping runs (a slow SMTP send plus a second trigger). GET_LOCK
// is optional: if the host disables it we still run, just without the guard.
$lockName = 'gscron:' . substr(hash('sha256', $expected), 0, 12);
$lockHeld = false;
try {
    $lock = $conn->query('SELECT GET_LOCK("' . $conn->real_escape_string($lockName) . '", 0) AS got');
    if ($lock) {
        $got = $lock->fetch_assoc()['got'] ?? null;
        if ($got === null) {
            error_log('cron.php: GET_LOCK unavailable, running without lock');
        } elseif ((int)$got !== 1) {
            http_response_code(409);
            echo json_encode(['ok' => false, 'error' => 'another run is in progress']);
            exit;
        } else {
            $lockHeld = true;
        }
    }
} catch (Throwable $e) {
    error_log('cron.php: lock skipped: ' . $e->getMessage());
}

$started = microtime(true);
$result = ['ok' => true, 'task' => $task, 'ran_at' => gmdate('c')];

try {
    if ($task === 'all' || $task === 'mail') {
        $result['mail'] = cron_run_email_queue(50);
    }
    if ($task === 'all' || $task === 'cancel') {
        $result['cancel'] = cron_run_auto_cancel();
    }
} catch (Throwable $e) {
    error_log('cron.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'job failed']);
    if ($lockHeld) {
        $conn->query('SELECT RELEASE_LOCK("' . $conn->real_escape_string($lockName) . '")');
    }
    exit;
}

$result['duration_ms'] = (int)round((microtime(true) - $started) * 1000);
if ($lockHeld) {
    $conn->query('SELECT RELEASE_LOCK("' . $conn->real_escape_string($lockName) . '")');
}

error_log('cron.php ran task=' . $task . ' duration_ms=' . $result['duration_ms']);
echo json_encode($result);
