<?php

/**
 * Slot Hold / Concurrency Protection (5-minute lease)
 */
function cleanup_expired_slot_holds(): void
{
    global $conn;
    try {
        $conn->query('DELETE FROM slot_holds WHERE expires_at <= NOW()');
    } catch (Throwable $e) {
        error_log('cleanup_expired_slot_holds notice: ' . $e->getMessage());
    }
}

function is_slot_held(int $ground_id, string $booking_date, string $start_time, ?int $ignore_user_id = null): bool
{
    global $conn;
    try {
        cleanup_expired_slot_holds();
        if ($ignore_user_id !== null) {
            $stmt = $conn->prepare('SELECT id FROM slot_holds WHERE ground_id = ? AND booking_date = ? AND start_time = ? AND user_id != ? AND expires_at > NOW()');
            $stmt->bind_param('issi', $ground_id, $booking_date, $start_time, $ignore_user_id);
        } else {
            $stmt = $conn->prepare('SELECT id FROM slot_holds WHERE ground_id = ? AND booking_date = ? AND start_time = ? AND expires_at > NOW()');
            $stmt->bind_param('iss', $ground_id, $booking_date, $start_time);
        }
        $stmt->execute();
        return $stmt->get_result()->num_rows > 0;
    } catch (Throwable $e) {
        error_log('is_slot_held error: ' . $e->getMessage());
        return false;
    }
}

function acquire_slot_hold(int $ground_id, string $booking_date, string $start_time, int $user_id, int $hold_seconds = 300): array
{
    global $conn;
    try {
        cleanup_expired_slot_holds();

        if (slot_is_taken($ground_id, $booking_date, $start_time)) {
            return ['ok' => false, 'error' => 'That time slot is already booked.'];
        }

        if (is_slot_held($ground_id, $booking_date, $start_time, $user_id)) {
            return ['ok' => false, 'error' => 'Someone is currently checking out this slot. Try again in a couple of minutes.'];
        }

        $token = bin2hex(random_bytes(24));

        $stmt = $conn->prepare(
            'INSERT INTO slot_holds (ground_id, booking_date, start_time, user_id, hold_token, expires_at)
             VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))
             ON DUPLICATE KEY UPDATE
                user_id = IF(expires_at <= NOW() OR user_id = VALUES(user_id), VALUES(user_id), user_id),
                hold_token = IF(expires_at <= NOW() OR user_id = VALUES(user_id), VALUES(hold_token), hold_token),
                expires_at = IF(expires_at <= NOW() OR user_id = VALUES(user_id), VALUES(expires_at), expires_at)'
        );
        $stmt->bind_param('issisi', $ground_id, $booking_date, $start_time, $user_id, $token, $hold_seconds);
        if ($stmt->execute()) {
            $stmt->close();
            // Verify this user successfully claimed or refreshed the hold
            $vStmt = $conn->prepare('SELECT user_id, hold_token FROM slot_holds WHERE ground_id = ? AND booking_date = ? AND start_time = ?');
            $vStmt->bind_param('iss', $ground_id, $booking_date, $start_time);
            $vStmt->execute();
            $curHold = $vStmt->get_result()->fetch_assoc();
            $vStmt->close();
            if ($curHold && (int)$curHold['user_id'] === $user_id && $curHold['hold_token'] === $token) {
                return ['ok' => true, 'token' => $token, 'expires_at' => $curHold['expires_at'] ?? null];
            }
        }
    } catch (Throwable $e) {
        error_log('acquire_slot_hold error: ' . $e->getMessage());
    }
    return ['ok' => false, 'error' => 'Someone is currently checking out this slot. Try again in a couple of minutes.'];
}

function release_slot_hold(int $ground_id, string $booking_date, string $start_time, int $user_id): void
{
    global $conn;
    try {
        $stmt = $conn->prepare('DELETE FROM slot_holds WHERE ground_id = ? AND booking_date = ? AND start_time = ? AND user_id = ?');
        $stmt->bind_param('issi', $ground_id, $booking_date, $start_time, $user_id);
        $stmt->execute();
    } catch (Throwable $e) {
        error_log('release_slot_hold error: ' . $e->getMessage());
    }
}

/**
 * Serialize booking writes for one court + day.
 *
 * The overlap check ("start_time < ? AND end_time > ?") and the INSERT are two
 * statements. Without a lock two requests for 18:00-19:00 and 18:30-19:30 both
 * see an empty table and both insert; the generated slot_key differs because it
 * is keyed on start_time, so the UNIQUE index never fires. A named MySQL lock
 * held across check + insert + commit closes that window (book.php,
 * reschedule.php and the walk-in forms all use the same name).
 *
 * GET_LOCK is session-scoped and is released automatically when the request's
 * DB connection closes, so a redirect/exit can never leak it.
 */
function acquire_booking_lock(int $ground_id, string $booking_date, int $timeout = 8): bool
{
    global $conn;
    try {
        $name = 'gsbook:' . $ground_id . ':' . $booking_date;
        $stmt = $conn->prepare('SELECT GET_LOCK(?, ?) AS got');
        $stmt->bind_param('si', $name, $timeout);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return (int)($row['got'] ?? 0) === 1;
    } catch (Throwable $e) {
        error_log('acquire_booking_lock error: ' . $e->getMessage());
        return false;
    }
}

function release_booking_lock(int $ground_id, string $booking_date): void
{
    global $conn;
    try {
        $name = 'gsbook:' . $ground_id . ':' . $booking_date;
        $stmt = $conn->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->bind_param('s', $name);
        $stmt->execute();
        $stmt->close();
    } catch (Throwable $e) {
        error_log('release_booking_lock error: ' . $e->getMessage());
    }
}

/**
 * Add minutes to an "HH:MM" time and return "HH:MM".
 */
function slot_hm_add(string $hm, int $minutes): string
{
    $h = (int)substr($hm, 0, 2);
    $m = (int)substr($hm, 3, 2);
    $total = ($h * 60 + $m + $minutes) % (24 * 60);
    return sprintf('%02d:%02d', intdiv($total, 60), $total % 60);
}

/**
 * True when another player's live checkout hold overlaps [start_time, end_time).
 *
 * A hold only stores its start time; the slot it blocks runs for the court's
 * slot interval. Comparing start times alone would miss a hold that starts
 * before the requested window but still runs into it (17:30 hold vs an
 * 18:00-19:00 request).
 */
function slot_hold_overlaps(int $ground_id, string $booking_date, string $start_time, string $end_time, ?int $ignore_user_id = null, int $interval = 60): bool
{
    global $conn;
    try {
        cleanup_expired_slot_holds();
        if ($ignore_user_id !== null) {
            $stmt = $conn->prepare('SELECT start_time FROM slot_holds WHERE ground_id = ? AND booking_date = ? AND user_id != ? AND expires_at > NOW()');
            $stmt->bind_param('isi', $ground_id, $booking_date, $ignore_user_id);
        } else {
            $stmt = $conn->prepare('SELECT start_time FROM slot_holds WHERE ground_id = ? AND booking_date = ? AND expires_at > NOW()');
            $stmt->bind_param('is', $ground_id, $booking_date);
        }
        $stmt->execute();
        $rows = $stmt->get_result();
        while ($row = $rows->fetch_assoc()) {
            $holdStart = substr((string)$row['start_time'], 0, 5);
            $holdEnd = slot_hm_add($holdStart, max(15, $interval));
            if ($holdStart < $end_time && $holdEnd > $start_time) {
                return true;
            }
        }
        return false;
    } catch (Throwable $e) {
        error_log('slot_hold_overlaps error: ' . $e->getMessage());
        return false;
    }
}

/**
 * Asynchronous Background Email Queue
 */
function queue_email(string $recipient, string $subject, string $body_html): bool
{
    global $conn;
    $recipient = strtolower(trim($recipient));
    if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    try {
        $stmt = $conn->prepare('INSERT INTO email_queue (recipient, subject, body_html, status) VALUES (?, ?, ?, "pending")');
        $stmt->bind_param('sss', $recipient, $subject, $body_html);
        return $stmt->execute();
    } catch (Throwable $e) {
        error_log('queue_email error: ' . $e->getMessage());
        return false;
    }
}
