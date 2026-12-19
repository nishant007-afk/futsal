<?php

/**
 * Background job bodies shared by the CLI workers (tools/*.php) and the
 * token-protected web trigger (cron.php).
 *
 * Free shared hosting often has no cron and no SSH, so the same work has to be
 * callable over HTTP. Keeping the logic here means the two entry points can
 * never drift apart.
 */

/**
 * Process pending transactional emails.
 *
 * @return array{processed:int,sent:int,failed:int}
 */
function cron_run_email_queue(int $limit = 50): array
{
    global $conn;

    $limit = max(1, min(500, $limit));
    $processed = 0;
    $success = 0;
    $failed = 0;

    // Clean up old sent emails older than 30 days.
    $conn->query("DELETE FROM email_queue WHERE status = 'sent' AND sent_at < NOW() - INTERVAL 30 DAY");

    $stmt = $conn->prepare(
        'SELECT id, recipient, subject, body_html, attempts, max_attempts
         FROM email_queue
         WHERE status = "pending" AND attempts < max_attempts
         ORDER BY created_at ASC
         LIMIT ?'
    );
    if (!$stmt) {
        return ['processed' => 0, 'sent' => 0, 'failed' => 0, 'error' => 'email_queue query failed'];
    }
    $stmt->bind_param('i', $limit);
    $stmt->execute();
    $items = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    foreach ($items as $item) {
        $id = (int)$item['id'];
        $attempts = (int)$item['attempts'] + 1;

        // Claim the row so a concurrent worker cannot send it twice.
        $lockStmt = $conn->prepare('UPDATE email_queue SET status = "processing", attempts = ? WHERE id = ? AND status = "pending"');
        $lockStmt->bind_param('ii', $attempts, $id);
        $lockStmt->execute();
        $claimed = $lockStmt->affected_rows > 0;
        $lockStmt->close();
        if (!$claimed) {
            continue;
        }

        $ok = @send_mail($item['recipient'], $item['subject'], $item['body_html'], true);
        $processed++;

        if ($ok) {
            $success++;
            $doneStmt = $conn->prepare('UPDATE email_queue SET status = "sent", sent_at = NOW(), last_error = NULL WHERE id = ?');
            $doneStmt->bind_param('i', $id);
            $doneStmt->execute();
            $doneStmt->close();
        } else {
            $failed++;
            $newStatus = ($attempts >= (int)$item['max_attempts']) ? 'failed' : 'pending';
            $err = 'SMTP transport failure';
            $failStmt = $conn->prepare('UPDATE email_queue SET status = ?, last_error = ? WHERE id = ?');
            $failStmt->bind_param('ssi', $newStatus, $err, $id);
            $failStmt->execute();
            $failStmt->close();
        }
    }

    return ['processed' => $processed, 'sent' => $success, 'failed' => $failed];
}

/**
 * Cancel stale unpaid bookings and deactivate grounds with expired plans.
 *
 * @return array{cancelled:int,deactivated:int}
 */
function cron_run_auto_cancel(): array
{
    global $conn;

    // setting() returns '' (not null) for a missing key, so ?? never fires;
    // treat empty/non-positive as the safe defaults instead of 0 minutes.
    $timeoutMinutes = (int)setting('unpaid_cancel_timeout_minutes', '30');
    if ($timeoutMinutes <= 0) { $timeoutMinutes = 30; }
    $qrTimeoutMinutes = (int)setting('qr_verify_timeout_minutes', '120');
    if ($qrTimeoutMinutes <= 0) { $qrTimeoutMinutes = 120; }

    // 1. Online checkouts abandoned unpaid past the timeout.
    // 2. QR claims the venue never verified within the window.
    // 3. Any unpaid/partial booking whose match time has passed.
    $stmt = $conn->prepare(
        "SELECT id, ground_id, booking_date, start_time, promo_id, user_id, booking_ref, amount_paid
         FROM bookings
         WHERE status = 'confirmed'
           AND (
               (payment_method = 'online' AND payment_status = 'unpaid' AND created_at < DATE_SUB(NOW(), INTERVAL ? MINUTE))
               OR
               (payment_method = 'qr' AND payment_status = 'unpaid' AND created_at < DATE_SUB(NOW(), INTERVAL ? MINUTE))
               OR
               (payment_status IN ('unpaid', 'partial') AND TIMESTAMP(booking_date, start_time) < DATE_SUB(NOW(), INTERVAL ? MINUTE))
           )"
    );
    if (!$stmt) {
        return ['cancelled' => 0, 'deactivated' => 0, 'error' => 'bookings query failed'];
    }
    $stmt->bind_param('iii', $timeoutMinutes, $qrTimeoutMinutes, $timeoutMinutes);
    $stmt->execute();
    $staleBookings = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $affected = 0;
    foreach ($staleBookings as $bk) {
        $bookingId = (int)$bk['id'];
        $cancelled = cancel_booking_with_refund(
            $bookingId,
            (float)($bk['amount_paid'] ?? 0),
            'Unpaid balance timeout',
            static function () use ($conn, $bk, $bookingId): bool {
                $cancelStmt = $conn->prepare("UPDATE bookings SET status = 'cancelled' WHERE id = ? AND status = 'confirmed'");
                if (!$cancelStmt) {
                    return false;
                }
                $cancelStmt->bind_param('i', $bookingId);
                $ok = $cancelStmt->execute() && $cancelStmt->affected_rows > 0;
                $cancelStmt->close();
                if (!$ok) {
                    return false;
                }
                if (!empty($bk['promo_id']) && !decrement_promo_usage((int)$bk['promo_id'])) {
                    return false;
                }
                return true;
            }
        );
        if ($cancelled) {
            $affected++;
            notify_waitlist_freed(
                (int)$bk['ground_id'],
                (string)$bk['booking_date'],
                (string)$bk['start_time']
            );
            notify_user(
                (int)$bk['user_id'],
                'Booking cancelled (unpaid timeout)',
                'Your reservation (' . $bk['booking_ref'] . ') was cancelled because payment was not completed in time.',
                'fa-clock-rotate-left',
                'booking/' . (int)$bk['id']
            );
        }
    }

    // Deactivate grounds whose manager subscriptions have expired.
    $conn->query(
        'UPDATE grounds g
         JOIN manager_subscriptions s ON s.manager_id = g.manager_id
         SET g.is_active = 0
         WHERE g.is_active = 1
           AND NOT (s.setup_paid_at IS NOT NULL AND (s.period_end IS NULL OR s.period_end >= CURDATE()))'
    );
    $deactivated = $conn->affected_rows;

    return ['cancelled' => $affected, 'deactivated' => $deactivated];
}
