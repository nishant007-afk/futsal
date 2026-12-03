<?php

/**
 * Create a pending refund row for a cancelled booking.
 *
 * Cancellation used to email a promise with no record anywhere. Every paid
 * cancellation now leaves a row the admin finance screen can approve and mark
 * paid, so the liability is queryable.
 */
function create_booking_refund(int $booking_id, float $amount, string $reason = ''): bool
{
    global $conn;
    $amount = round(max(0, $amount), 2);
    if ($booking_id <= 0 || $amount <= 0) {
        return false;
    }

    $stmt = $conn->prepare('SELECT user_id, ground_id FROM bookings WHERE id = ? LIMIT 1');
    $stmt->bind_param('i', $booking_id);
    $stmt->execute();
    $booking = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$booking) {
        return false;
    }

    $reason = mb_substr(trim($reason), 0, 255);
    $ins = $conn->prepare(
        'INSERT INTO refunds (booking_id, user_id, ground_id, amount, reason, status)
         VALUES (?, ?, ?, ?, ?, "pending")
         ON DUPLICATE KEY UPDATE amount = VALUES(amount), reason = VALUES(reason)'
    );
    if (!$ins) {
        error_log('create_booking_refund: refunds table missing; run tools/migrate_v3.php');
        return false;
    }
    $userId = (int)$booking['user_id'];
    $groundId = (int)$booking['ground_id'];
    $ins->bind_param('iiids', $booking_id, $userId, $groundId, $amount, $reason);
    $ok = $ins->execute();
    $ins->close();
    return (bool)$ok;
}

/**
 * @return array<int,array<string,mixed>>
 */
function refunds_for_admin(string $status = 'pending', int $limit = 200): array
{
    global $conn;
    $allowed = ['pending', 'approved', 'paid', 'rejected', 'all'];
    if (!in_array($status, $allowed, true)) {
        $status = 'pending';
    }
    $sql = 'SELECT r.*, b.booking_ref, b.booking_date, b.start_time, g.name AS ground_name,
                   u.name AS user_name, u.email AS user_email
            FROM refunds r
            JOIN bookings b ON b.id = r.booking_id
            JOIN grounds g ON g.id = r.ground_id
            JOIN users u ON u.id = r.user_id';
    if ($status !== 'all') {
        $sql .= ' WHERE r.status = ?';
    }
    $sql .= ' ORDER BY r.created_at ASC LIMIT ?';
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return [];
    }
    if ($status !== 'all') {
        $stmt->bind_param('si', $status, $limit);
    } else {
        $stmt->bind_param('i', $limit);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return $rows;
}

function refund_status_update(int $refund_id, string $status, int $admin_id, string $note = ''): bool
{
    global $conn;
    if (!in_array($status, ['approved', 'paid', 'rejected'], true) || $refund_id <= 0) {
        return false;
    }
    $note = mb_substr(trim($note), 0, 255);
    $final = in_array($status, ['paid', 'rejected'], true);
    $stmt = $conn->prepare(
        'UPDATE refunds SET status = ?, note = ?, processed_by = ?,
                processed_at = ' . ($final ? 'NOW()' : 'processed_at') . '
         WHERE id = ? AND status != "paid"'
    );
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('ssii', $status, $note, $admin_id, $refund_id);
    $ok = $stmt->execute() && $stmt->affected_rows > 0;
    $stmt->close();
    return $ok;
}
