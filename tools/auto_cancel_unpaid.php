<?php
/**
 * Auto-cancel unpaid bookings older than configured timeout.
 * Run via cron every 15 minutes.
 */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

// CLI/cron only – never via web.
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: cron/CLI only.');
}

$timeoutMinutes = (int)(setting('unpaid_cancel_timeout_minutes') ?? '60');

// Find stale bookings:
// 1. Online checkouts that were abandoned unpaid for longer than the timeout
// 2. Any unpaid/partial booking where the match time has passed by the timeout
$stmt = $conn->prepare(
    "SELECT id, ground_id, booking_date, start_time, promo_id, user_id, booking_ref
     FROM bookings
     WHERE status = 'confirmed'
       AND (
           (payment_method = 'online' AND payment_status = 'unpaid' AND created_at < DATE_SUB(NOW(), INTERVAL ? MINUTE))
           OR
           (payment_status IN ('unpaid', 'partial') AND TIMESTAMP(booking_date, start_time) < DATE_SUB(NOW(), INTERVAL ? MINUTE))
       )"
);
$stmt->bind_param('ii', $timeoutMinutes, $timeoutMinutes);
$stmt->execute();
$staleBookings = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$affected = 0;
foreach ($staleBookings as $bk) {
    $cancelStmt = $conn->prepare("UPDATE bookings SET status = 'cancelled' WHERE id = ? AND status = 'confirmed'");
    $cancelStmt->bind_param('i', $bk['id']);
    if ($cancelStmt->execute() && $cancelStmt->affected_rows > 0) {
        $affected++;
        if (!empty($bk['promo_id'])) {
            decrement_promo_usage((int)$bk['promo_id']);
        }
        notify_waitlist_freed((int)$bk['ground_id'], $bk['booking_date'], $bk['start_time']);
        notify_user(
            (int)$bk['user_id'],
            'Booking cancelled (unpaid timeout)',
            'Your reservation (' . $bk['booking_ref'] . ') was cancelled because payment was not completed in time.',
            'fa-clock-rotate-left',
            'booking/' . (int)$bk['id']
        );
    }
    $cancelStmt->close();
}

if ($affected > 0) {
    echo "Cancelled $affected unpaid booking(s) older than $timeoutMinutes minutes.\n";
} else {
    echo "No stale unpaid bookings to cancel.\n";
}

// Deactivate grounds whose manager subscriptions have expired
$conn->query(
    'UPDATE grounds g
     JOIN manager_subscriptions s ON s.manager_id = g.manager_id
     SET g.is_active = 0
     WHERE g.is_active = 1
       AND NOT (s.setup_paid_at IS NOT NULL AND (s.period_end IS NULL OR s.period_end >= CURDATE()))'
);
$syncAffected = $conn->affected_rows;
if ($syncAffected > 0) {
    echo "Deactivated $syncAffected ground(s) with expired subscriptions.\n";
} else {
    echo "No grounds needed deactivation.\n";
}