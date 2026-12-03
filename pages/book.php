<?php
require_once __DIR__ . '/../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/');
}

require_player();

verify_csrf();

// Rate limit: 5 booking attempts per user per minute (blocks automated flooding)
if (rate_limit_exceeded('book:' . ($_SESSION['user_id'] ?? client_ip()), 5, 60)) {
    set_flash_error(
        'Slow down.',
        'You\'re placing bookings too quickly.',
        'Wait a minute and try again.',
        'courts'
    );
    redirect('courts');
}

$ground_id = (int)($_POST['ground_id'] ?? 0);
$booking_date = $_POST['booking_date'] ?? '';

// Free-form pickers (start_time/end_time) or legacy selected_slot "HH:MM:SS|HH:MM:SS".
$start_time = trim((string)($_POST['start_time'] ?? ''));
$end_time = trim((string)($_POST['end_time'] ?? ''));
if ($start_time === '' || $end_time === '') {
    $parts = explode('|', (string)($_POST['selected_slot'] ?? ''));
    if (count($parts) === 2) {
        $start_time = $parts[0];
        $end_time = $parts[1];
    }
}
// Accept HH:MM from <input type="time"> as well as HH:MM:SS.
if (preg_match('/^\d{2}:\d{2}$/', $start_time)) {
    $start_time .= ':00';
}
if (preg_match('/^\d{2}:\d{2}$/', $end_time)) {
    $end_time .= ':00';
}

$errors = [];

if (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $start_time) || !preg_match('/^\d{2}:\d{2}:\d{2}$/', $end_time)) {
    $errors[] = ['what' => 'Please choose a start and end time.'];
}
if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $start_time) && preg_match('/^\d{2}:\d{2}:\d{2}$/', $end_time)) {
    if ($end_time <= $start_time) {
        $errors[] = ['what' => 'End time must be after start time.'];
    }
}
if (!valid_booking_date($booking_date)) {
    $errors[] = ['what' => 'Please pick a valid date.'];
} elseif ($booking_date < date('Y-m-d')) {
    $errors[] = ['what' => 'Please pick today or a future date.'];
} elseif ($booking_date > date('Y-m-d', strtotime('+60 days'))) {
    // Max 60 days ahead – prevents far-future abuse and keeps schedule sane.
    $errors[] = ['what' => 'Bookings open up to 60 days ahead. Pick an earlier date.'];
}
// Past time today is not bookable (30-min buffer).
if ($booking_date === date('Y-m-d') && preg_match('/^\d{2}:\d{2}:\d{2}$/', $start_time)) {
    if (strtotime($booking_date . ' ' . $start_time) < time() + 1800) {
        $errors[] = ['what' => 'That slot already started. Pick a later time today.'];
    }
}

$stmt = $conn->prepare('SELECT id, name, price_per_hour, manager_id FROM grounds WHERE id = ? AND is_active = 1');
$stmt->bind_param('i', $ground_id);
$stmt->execute();
$ground = $stmt->get_result()->fetch_assoc();

if (!$ground) {
    $errors[] = [
        'what' => 'We couldn\'t find that court.',
        'how_url' => 'courts',
    ];
}

// One account cannot sit on the whole schedule with unpaid checkouts. Pay-at-
// court and older bookings are excluded from this short-window cap.
if (!$errors && active_unpaid_booking_count((int)$_SESSION['user_id']) >= 3) {
    $errors[] = ['what' => 'You already have 3 unpaid checkouts in progress. Complete or cancel one before booking another.'];
}

if (isset($_POST['join_waitlist']) && !$errors) {
    if (!slot_is_taken($ground_id, $booking_date, $start_time)) {
        set_flash('info', 'That slot is free now. You can book it right away.');
        redirect('courts/' . $ground_id . '?date=' . $booking_date);
    }
    $stmt = $conn->prepare('INSERT INTO waitlist (ground_id, booking_date, start_time, user_id) VALUES (?, ?, ?, ?)');
    $stmt->bind_param('issi', $ground_id, $booking_date, $start_time, $_SESSION['user_id']);
    if ($stmt->execute()) {
        $pos = waitlist_position($ground_id, $booking_date, $start_time, (int)$_SESSION['user_id']);
        $user = current_user();
        $groundName = '';
        if ($ground_id > 0) {
            $gn = $conn->prepare('SELECT name FROM grounds WHERE id = ?');
            $gn->bind_param('i', $ground_id);
            $gn->execute();
            $groundName = $gn->get_result()->fetch_assoc()['name'] ?? 'the court';
        }
        if ($user && $pos !== null) {
            send_booking_email(
                $user['email'],
                'You are in line at ' . $groundName,
                'You are on the waitlist at ' . $groundName,
                [
                    'Court'   => $groundName,
                    'Date'    => date('D, M j, Y', strtotime($booking_date)),
                    'Time'    => substr($start_time, 0, 5),
                    'Position' => (int)$pos,
                ],
                'We will notify you immediately if this slot becomes available.',
                $user['name'] ?? ''
            );
        }
        set_flash('success', 'You\'re on the waitlist. We\'ll ping you the moment this slot frees up.');
    } else {
        set_flash('info', 'You\'re already on the waitlist for this slot.');
    }
    redirect('courts/' . $ground_id . '?date=' . $booking_date);
}

// Validate free-form window against court hours + interval (prevents 00:00/23:59 POST forgery).
if (!$errors) {
    $ss = ground_slot_settings($ground_id);
    $openT = $ss['open_time'];
    $closeT = $ss['close_time'];
    if (strlen($openT) === 5) {
        $openT .= ':00';
    }
    if (strlen($closeT) === 5) {
        $closeT .= ':00';
    }
    $interval = max(15, (int)$ss['slot_interval']);
    $durMin = (strtotime($booking_date . ' ' . $end_time) - strtotime($booking_date . ' ' . $start_time)) / 60;
    if ($start_time < $openT || $end_time > $closeT) {
        $errors[] = ['what' => 'That time is outside this court\'s opening hours.'];
    } elseif ($durMin < $interval) {
        $errors[] = ['what' => 'Minimum booking is ' . $interval . ' minutes.'];
    } elseif ($durMin > 480) {
        $errors[] = ['what' => 'Maximum booking length is 8 hours.'];
    }
}

if (!$errors && date_is_blocked($ground_id, $booking_date)) {
    $errors[] = ['what' => 'This court is closed on that day.'];
}

// Weekly repeats are checked inside the same transaction, so take one lock per
// court/day up front (sorted, to avoid deadlocks) before any overlap check.
$repeat_weeks = isset($_POST['repeat_booking']) ? (int)($_POST['repeat_weeks'] ?? 1) : 1;
if ($repeat_weeks < 1 || $repeat_weeks > 8) {
    $repeat_weeks = 1;
}
$bookingLocks = [];
$releaseBookingLocks = function () use (&$bookingLocks, $ground_id): void {
    foreach ($bookingLocks as $lockDate) {
        release_booking_lock($ground_id, $lockDate);
    }
    $bookingLocks = [];
};

if (!$errors) {
    $lockDates = [];
    for ($w = 0; $w < $repeat_weeks; $w++) {
        $lockDates[] = date('Y-m-d', strtotime($booking_date . " +{$w} week"));
    }
    $lockDates = array_values(array_unique($lockDates));
    sort($lockDates);
    foreach ($lockDates as $lockDate) {
        if (!acquire_booking_lock($ground_id, $lockDate)) {
            $errors[] = ['what' => 'That slot is busy right now. Please try again in a moment.'];
            break;
        }
        $bookingLocks[] = $lockDate;
    }
    if ($errors) {
        $releaseBookingLocks();
    }
}

// Range conflict: any non-cancelled booking that overlaps [start, end).
if (!$errors) {
    $ov = $conn->prepare(
        'SELECT id FROM bookings
         WHERE ground_id = ? AND booking_date = ? AND status != "cancelled"
           AND start_time < ? AND end_time > ?'
    );
    $ov->bind_param('isss', $ground_id, $booking_date, $end_time, $start_time);
    $ov->execute();
    if ($ov->get_result()->num_rows > 0) {
        $errors[] = ['what' => 'That time overlaps an existing booking.'];
    }
}
// Live hold that overlaps the requested window (other user).
if (!$errors) {
    $holdUid = (int)($_SESSION['user_id'] ?? 0);
    $holdInterval = 60;
    $ssHold = ground_slot_settings($ground_id);
    if (isset($ssHold['slot_interval'])) {
        $holdInterval = max(15, (int)$ssHold['slot_interval']);
    }
    if (slot_hold_overlaps($ground_id, $booking_date, substr($start_time, 0, 5), substr($end_time, 0, 5), $holdUid, $holdInterval)) {
        $errors[] = ['what' => 'Another player is currently checking out this time. Try again in a couple of minutes.'];
    }
}

if ($errors) {
    foreach ($errors as $err) {
        set_flash_error(
            $err['what'],
            null,
            null,
            $err['how_url'] ?? null
        );
    }
    redirect('courts/' . $ground_id . '?date=' . $booking_date);
}

$hold = acquire_slot_hold($ground_id, $booking_date, $start_time, (int)$_SESSION['user_id'], 300);
if (!$hold['ok']) {
    set_flash_error($hold['error'] ?? 'That slot is currently held. Please try another one.', null, null, 'courts/' . $ground_id . '?date=' . $booking_date);
    redirect('courts/' . $ground_id . '?date=' . $booking_date);
}

$conn->begin_transaction();

$createdCount = 0;
$skipped = [];
$first_id = 0;
$first_ref = '';
$first_week_price = 0.0;

for ($w = 0; $w < $repeat_weeks; $w++) {
    $week_date = date('Y-m-d', strtotime($booking_date . " +{$w} week"));
    if ($week_date < date('Y-m-d') || date_is_blocked($ground_id, $week_date)) {
        continue;
    }
    $wOv = $conn->prepare(
        'SELECT id FROM bookings
         WHERE ground_id = ? AND booking_date = ? AND status != "cancelled"
           AND start_time < ? AND end_time > ?'
    );
    $wOv->bind_param('isss', $ground_id, $week_date, $end_time, $start_time);
    $wOv->execute();
    if ($wOv->get_result()->num_rows > 0) {
        if ($createdCount === 0) {
            $conn->rollback();
            release_slot_hold($ground_id, $booking_date, $start_time, (int)$_SESSION['user_id']);
            set_flash_error(
                'That time slot is already booked.',
                'The selected slot has been reserved by another player.',
                'Please pick another time or date.',
                'courts/' . $ground_id . '?date=' . $booking_date
            );
            redirect('courts/' . $ground_id . '?date=' . $booking_date);
        }
        $skipped[] = date('M j', strtotime($week_date));
        continue;
    }
    // For repeats, also check for holds by others on this week (best-effort race reduction)
    if ($repeat_weeks > 1) {
        cleanup_expired_slot_holds();
        $wHv = $conn->prepare(
            'SELECT id FROM slot_holds
             WHERE ground_id = ? AND booking_date = ? AND user_id != ? AND expires_at > NOW()
               AND start_time = ?'
        );
        $holdUidW = (int)($_SESSION['user_id'] ?? 0);
        $wHv->bind_param('isis', $ground_id, $week_date, $holdUidW, $start_time);
        $wHv->execute();
        if ($wHv->get_result()->num_rows > 0) {
            if ($createdCount === 0) {
                $conn->rollback();
                release_slot_hold($ground_id, $booking_date, $start_time, (int)$_SESSION['user_id']);
                set_flash_error(
                    'That time slot is currently being held.',
                    'Another player is checking out this slot right now.',
                    'Please wait a few minutes or choose another slot.',
                    'courts/' . $ground_id . '?date=' . $booking_date
                );
                redirect('courts/' . $ground_id . '?date=' . $booking_date);
            }
            $skipped[] = date('M j', strtotime($week_date)) . ' (held)';
            continue;
        }
    }
    $hourly = ground_price_for_date($ground_id, (float)$ground['price_per_hour'], $week_date);
    $durHrs = max(0.25, (strtotime($end_time) - strtotime($start_time)) / 3600);
    $week_price = round($hourly * $durHrs, 2);
    $booking_ref = 'GS-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    $public_token = bin2hex(random_bytes(16));
    $repeat_of_val = ($createdCount === 0) ? 0 : $first_id;
    $stmt = $conn->prepare(
        'INSERT INTO bookings (booking_ref, public_token, user_id, ground_id, booking_date, start_time, end_time, total_price, status, repeat_of, repeat_weeks)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, "confirmed", ?, ?)'
    );
    $stmt->bind_param(
        'ssiisssdii',
        $booking_ref,
        $public_token,
        $_SESSION['user_id'],
        $ground_id,
        $week_date,
        $start_time,
        $end_time,
        $week_price,
        $repeat_of_val,
        $repeat_weeks
    );
    if (!$stmt->execute()) {
        if ((int)$stmt->errno === 1062) {
            if ($createdCount === 0) {
                $conn->rollback();
                release_slot_hold($ground_id, $booking_date, $start_time, (int)$_SESSION['user_id']);
                set_flash_error(
                    'That time slot was just taken.',
                    'Someone else booked the primary slot while you were completing checkout.',
                    'Please choose a different time or date.',
                    'courts/' . $ground_id . '?date=' . $booking_date
                );
                redirect('courts/' . $ground_id . '?date=' . $booking_date);
            }
            $skipped[] = date('M j', strtotime($week_date));
            continue;
        }
        $conn->rollback();
        release_slot_hold($ground_id, $booking_date, $start_time, (int)$_SESSION['user_id']);
        set_flash_error(
            'That time slot was just taken.',
            null,
            null,
            'courts/' . $ground_id . '?date=' . $booking_date
        );
        redirect('courts/' . $ground_id . '?date=' . $booking_date);
    }
    if ($createdCount === 0) {
        $first_id = (int)$stmt->insert_id;
        $first_ref = $booking_ref;
        $first_week_price = $week_price;
    }
    $createdCount++;
}

if ($createdCount === 0) {
    $conn->rollback();
    release_slot_hold($ground_id, $booking_date, $start_time, (int)$_SESSION['user_id']);
    set_flash_error(
        'None of those slots could be booked.',
        null,
        null,
        'courts/' . $ground_id . '?date=' . $booking_date
    );
    redirect('courts/' . $ground_id . '?date=' . $booking_date);
}

$conn->commit();
release_slot_hold($ground_id, $booking_date, $start_time, (int)$_SESSION['user_id']);
$releaseBookingLocks();
$booking_id = $first_id;

notify_user(
    (int)$_SESSION['user_id'],
    $createdCount > 1 ? $createdCount . ' bookings confirmed' : 'Booking confirmed',
    $ground['name'] . ' on ' . date('D, M j', strtotime($booking_date)) . ' at ' . substr($start_time, 0, 5),
    'fa-calendar-check',
    'booking/' . $booking_id
);
if ((int)$ground['manager_id'] > 0) {
    notify_user(
        (int)$ground['manager_id'],
        $createdCount > 1 ? $createdCount . ' new bookings on your court' : 'New booking on your court',
        $ground['name'] . ' · ' . date('M j', strtotime($booking_date)) . ' at ' . substr($start_time, 0, 5),
        'fa-store',
        'booking/' . $booking_id
    );
}

$user = current_user();
if ($user) {
    send_booking_email(
        $user['email'],
        $createdCount > 1 ? 'Your weekly bookings are confirmed' : 'Your booking is confirmed',
        $createdCount > 1 ? $createdCount . ' bookings confirmed at ' . $ground['name'] : 'Booking confirmed at ' . $ground['name'],
        [
            'Booking ref' => $first_ref,
            'Court' => $ground['name'],
            'Date' => date('D, M j, Y', strtotime($booking_date)),
            'Time' => substr($start_time, 0, 5) . ' - ' . substr($end_time, 0, 5),
            'Price' => format_price($first_week_price) . ($createdCount > 1 ? ' (first slot; other weeks may vary)' : ''),
        ],
        $createdCount > 1
            ? 'This is a weekly repeat for the same slot. You can view all upcoming sessions and prices under My bookings.'
            : 'Pay advance online to confirm immediately, or pay the remaining balance at the ground desk on arrival.',
        $user['name'] ?? ''
    );
}
if ((int)$ground['manager_id'] > 0) {
    $mgrLookup = $conn->prepare('SELECT email, name FROM users WHERE id = ?');
    $mgrLookup->bind_param('i', $ground['manager_id']);
    $mgrLookup->execute();
    $mgrRow = $mgrLookup->get_result()->fetch_assoc();
    if ($mgrRow) {
        send_booking_email(
            $mgrRow['email'],
            'A new booking came in at ' . $ground['name'],
            $createdCount > 1 ? $createdCount . ' new bookings on your court' : 'You have a new booking',
            [
                'Court' => $ground['name'],
                'Date' => date('D, M j, Y', strtotime($booking_date)),
                'Time' => substr($start_time, 0, 5) . ' - ' . substr($end_time, 0, 5),
            ],
            'Log in to your manager dashboard to view player details and manage the schedule.',
            $mgrRow['name'] ?? ''
        );
    }
}

if ($createdCount > 1) {
    $msg = 'You booked ' . $createdCount . ' weekly slots at ' . $ground['name'] . '.';
    if ($skipped) {
        $msg .= ' Skipped ' . implode(', ', $skipped) . ' (already taken or closed).';
    }
    set_flash('success', $msg);
} else {
    set_flash('success', 'Your slot at ' . $ground['name'] . ' is locked in');
}
redirect('booking/' . $booking_id . '/payment');
