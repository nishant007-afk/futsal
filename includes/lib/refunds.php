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
    if (!$stmt) {
        error_log('create_booking_refund: booking lookup failed');
        return false;
    }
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

function refund_status_transition_allowed(string $current, string $next): bool
{
    $allowed = [
        'pending' => ['approved', 'paid', 'rejected'],
        'approved' => ['paid', 'rejected'],
    ];
    return in_array($next, $allowed[$current] ?? [], true);
}

function run_refund_transaction(callable $operation): bool
{
    global $conn;
    if (!$conn->begin_transaction()) {
        return false;
    }
    try {
        if (!$operation()) {
            $conn->rollback();
            return false;
        }
        if (!$conn->commit()) {
            $conn->rollback();
            return false;
        }
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('refund transaction failed: ' . $e->getMessage());
        return false;
    }
}

function cancel_booking_with_refund(int $booking_id, float $amount, string $reason, callable $cancel): bool
{
    return run_refund_transaction(static function () use ($booking_id, $amount, $reason, $cancel): bool {
        if (!$cancel()) {
            return false;
        }
        return $amount <= 0 || create_booking_refund($booking_id, $amount, $reason);
    });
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
    if (!$conn->begin_transaction()) {
        return false;
    }
    try {
        $currentStmt = $conn->prepare('SELECT status FROM refunds WHERE id = ? FOR UPDATE');
        if (!$currentStmt) {
            $conn->rollback();
            return false;
        }
        $currentStmt->bind_param('i', $refund_id);
        $currentStmt->execute();
        $current = $currentStmt->get_result()->fetch_assoc();
        $currentStmt->close();
        if (!$current || !refund_status_transition_allowed((string)$current['status'], $status)) {
            $conn->rollback();
            return false;
        }

        $stmt = $conn->prepare(
            'UPDATE refunds SET status = ?, note = ?, processed_by = ?,
                    processed_at = ' . ($final ? 'NOW()' : 'processed_at') . '
             WHERE id = ? AND status = ?'
        );
        if (!$stmt) {
            $conn->rollback();
            return false;
        }
        $currentStatus = (string)$current['status'];
        $stmt->bind_param('ssiis', $status, $note, $admin_id, $refund_id, $currentStatus);
        $ok = $stmt->execute() && $stmt->affected_rows > 0;
        $stmt->close();
        if (!$ok) {
            $conn->rollback();
            return false;
        }
        if (!$conn->commit()) {
            $conn->rollback();
            return false;
        }
        return true;
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('refund status update failed: ' . $e->getMessage());
        return false;
    }
}
