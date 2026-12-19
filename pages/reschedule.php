<?php
require_once __DIR__ . '/../config/db.php';

require_player();

$booking_id = (int)($_GET['booking_id'] ?? 0);

$stmt = $conn->prepare(
'SELECT b.id, b.booking_date, b.start_time, b.end_time, b.total_price, b.discount, b.status,
      b.payment_status, b.amount_paid,
            g.id AS ground_id, g.name AS ground_name, g.price_per_hour, g.location
     FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     WHERE b.id = ? AND b.user_id = ?'
);
$stmt->bind_param('ii', $booking_id, $_SESSION['user_id']);
$stmt->execute();
$booking = $stmt->get_result()->fetch_assoc();

if (!$booking || $booking['status'] !== 'confirmed') {
    set_flash_error(
        'We couldn\'t find that booking.',
        'It may have been cancelled, or the link may be out of date.',
        'Open the booking from My bookings to see its current status.',
        'my-bookings'
    );
    redirect('my-bookings');
}
// Block reschedule if the booking has already started (mirrors the refund
// policy / manager + admin cancellation clock, which all use start_time).
if (strtotime($booking['booking_date'] . ' ' . $booking['start_time']) <= time()) {
    set_flash_error(
        'This booking cannot be rescheduled.',
        'The scheduled time has already started.',
        'You can view it in My bookings.',
        'my-bookings'
    );
    redirect('my-bookings');
}

$selected_date = $_GET['date'] ?? $booking['booking_date'];
if (!valid_booking_date($selected_date)) {
    $selected_date = $booking['booking_date'];
}

// Keep the original match length when moving it. A 2-hour booking must stay
// 2 hours, not silently become one slot.
$origStartTs = strtotime($booking['booking_date'] . ' ' . $booking['start_time']);
$origEndTs = strtotime($booking['booking_date'] . ' ' . $booking['end_time']);
if ($origEndTs <= $origStartTs) {
    $origEndTs += 86400;
}
$durationMinutes = max(15, (int)round(($origEndTs - $origStartTs) / 60));
$durationLabel = $durationMinutes >= 60
    ? rtrim(rtrim(number_format($durationMinutes / 60, 1), '0'), '.') . ' hr'
    : $durationMinutes . ' min';
$is_blocked = date_is_blocked((int)$booking['ground_id'], $selected_date);

$slotSettings = ground_slot_settings((int)$booking['ground_id']);
$slotInterval = max(15, (int)$slotSettings['slot_interval']);

// Availability is range-based: a 18:00-20:00 booking also blocks 19:00. The
// booking being moved is excluded so its own slot renders as "current".
$busyRanges = [];
$stmt = $conn->prepare('SELECT start_time, end_time FROM bookings WHERE ground_id = ? AND booking_date = ? AND status != "cancelled" AND id != ?');
$stmt->bind_param('isi', $booking['ground_id'], $selected_date, $booking_id);
$stmt->execute();
$rows = $stmt->get_result();
while ($row = $rows->fetch_assoc()) {
    $busyRanges[] = [substr($row['start_time'], 0, 5), substr($row['end_time'], 0, 5)];
}
cleanup_expired_slot_holds();
try {
    $hs = $conn->prepare('SELECT start_time FROM slot_holds WHERE ground_id = ? AND booking_date = ? AND user_id != ? AND expires_at > NOW()');
    if ($hs) {
        $hs->bind_param('isi', $booking['ground_id'], $selected_date, $_SESSION['user_id']);
        $hs->execute();
        $hr = $hs->get_result();
        while ($row = $hr->fetch_assoc()) {
            $hsM = (int)substr($row['start_time'], 0, 2) * 60 + (int)substr($row['start_time'], 3, 2);
            $busyRanges[] = [
                substr($row['start_time'], 0, 5),
                sprintf('%02d:%02d', intdiv($hsM + $slotInterval, 60) % 24, ($hsM + $slotInterval) % 60),
            ];
        }
        $hs->close();
    }
} catch (Throwable $e) {
    error_log('reschedule holds error: ' . $e->getMessage());
}

$slots = slots_for_day($selected_date, $booking['ground_id']);
$slotBusy = function (array $slot) use ($busyRanges): bool {
    $s = substr($slot['start'], 0, 5);
    $e = substr($slot['end'], 0, 5);
    foreach ($busyRanges as $r) {
        if ($r[0] < $e && $r[1] > $s) {
            return true;
        }
    }
    return false;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $new_date = $_POST['booking_date'] ?? '';
    $slot = $_POST['selected_slot'] ?? '';
    $parts = explode('|', $slot);
    $start_time = $parts[0] ?? '';
    // The UI sends one slot; the server preserves the booking's real length.
    $end_time = preg_match('/^\d{2}:\d{2}:\d{2}$/', $start_time)
        ? date('H:i:s', strtotime($start_time) + $durationMinutes * 60)
        : '';

    $errors = [];
    if (!valid_booking_date($new_date)) {
        $errors[] = [
            'what' => 'That date doesn\'t look valid.',
            'why' => 'We need a real calendar date to check the court\'s schedule.',
            'how' => 'Pick a date from the calendar and try again.',
        ];
    }
    if (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $start_time) || !preg_match('/^\d{2}:\d{2}:\d{2}$/', $end_time)) {
        $errors[] = [
            'what' => 'No time slot was selected.',
            'why' => 'We need to know which hour you want before rescheduling.',
            'how' => 'Tap an available time slot, then save your changes.',
        ];
    }
    if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $start_time) && preg_match('/^\d{2}:\d{2}:\d{2}$/', $end_time)) {
        if ($end_time <= $start_time) {
            $errors[] = [
                'what' => 'End time must be after start time.',
                'why' => 'The booking end time must be later than the start time.',
                'how' => 'Select a slot where the end time comes after the start time.',
            ];
        }
    }
    if ($new_date < date('Y-m-d')) {
        $errors[] = [
            'what' => 'That date is in the past.',
            'why' => 'Slots can only be moved to today or a future date.',
            'how' => 'Choose today or a later date.',
        ];
    }
    if ($new_date > date('Y-m-d', strtotime('+60 days'))) {
        $errors[] = [
            'what' => 'Bookings open up to 60 days ahead.',
            'why' => 'The schedule does not extend that far.',
            'how' => 'Pick a date within the next 60 days.',
        ];
    }
    if ($new_date === date('Y-m-d') && preg_match('/^\d{2}:\d{2}:\d{2}$/', $start_time)) {
        if (strtotime($new_date . ' ' . $start_time) < time() + 1800) {
            $errors[] = [
                'what' => 'That slot already started.',
                'why' => 'Past times today cannot be booked.',
                'how' => 'Pick a later time today.',
            ];
        }
    }
    // Slot must exist in court hours (prevents forged 00:00/23:59).
    if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $start_time) && preg_match('/^\d{2}:\d{2}:\d{2}$/', $end_time)) {
        $validSlots = slots_for_day($new_date, (int)$booking['ground_id']);
        $slotOk = false;
        $settingsNow = ground_slot_settings((int)$booking['ground_id']);
        $closeTime = strlen((string)$settingsNow['close_time']) === 5 ? $settingsNow['close_time'] . ':00' : (string)$settingsNow['close_time'];
        foreach ($validSlots as $vs) {
            if ($vs['start'] === $start_time) { $slotOk = true; break; }
        }
        if ($slotOk && $end_time > $closeTime) {
            $slotOk = false;
        }
        if (!$slotOk) {
            $errors[] = [
                'what' => 'That time is outside opening hours.',
                'why' => 'Each court has fixed open/close times.',
                'how' => 'Choose a highlighted free slot.',
            ];
        }
    }
    if (date_is_blocked((int)$booking['ground_id'], $new_date)) {
        $errors[] = [
            'what' => 'This court is closed on that day.',
            'why' => 'The manager has blocked this date.',
            'how' => 'Pick another date to see open slots.',
        ];
    }
    if ($new_date === $booking['booking_date'] && $start_time === $booking['start_time']) {
        $errors[] = [
            'what' => 'That\'s your current slot.',
            'why' => 'Rescheduling needs a different day or time.',
            'how' => 'Pick a different slot, or press Back if you changed your mind.',
        ];
    }

    $rescheduleLocked = false;
    if (!$errors) {
        // Serialize check + update per court/day (same named lock as book.php),
        // otherwise two moves can both pass the overlap SELECT and both commit.
        if (!acquire_booking_lock((int)$booking['ground_id'], $new_date)) {
            $errors[] = [
                'what' => 'That slot is busy right now.',
                'why' => 'Another booking is being saved for this court and day.',
                'how' => 'Wait a moment and try again.',
            ];
        } else {
            $rescheduleLocked = true;
            // Range conflict: any other non-cancelled booking that overlaps [start, end).
            // Exact start_time matching is not enough - it would allow a booking to be
            // moved into the middle of a longer booking on the same court.
            $ov = $conn->prepare(
                'SELECT id FROM bookings
                 WHERE ground_id = ? AND booking_date = ? AND id != ? AND status != "cancelled"
                 AND start_time < ? AND end_time > ?'
            );
            $ov->bind_param('isiss', $booking['ground_id'], $new_date, $booking_id, $end_time, $start_time);
            $ov->execute();
            if ($ov->get_result()->num_rows > 0) {
                $errors[] = [
                    'what' => 'That time slot was just taken.',
                    'why' => 'Someone else booked it while you were choosing.',
                    'how' => 'Pick a different time - there are usually plenty of open slots.',
                ];
            }
            // A live checkout hold inside the window belongs to another player.
            if (!$errors) {
                if (slot_hold_overlaps(
                    (int)$booking['ground_id'],
                    $new_date,
                    substr($start_time, 0, 5),
                    substr($end_time, 0, 5),
                    (int)$_SESSION['user_id'],
                    $slotInterval
                )) {
                    $errors[] = [
                        'what' => 'Another player is checking out this time.',
                        'why' => 'Their checkout hold is still active for a few minutes.',
                        'how' => 'Pick another slot or try again shortly.',
                    ];
                }
            }
        }
    }

    if ($errors) {
        if ($rescheduleLocked) {
            release_booking_lock((int)$booking['ground_id'], $new_date);
        }
        foreach ($errors as $err) {
            set_flash_error(
                $err['what'],
                $err['why'] ?? null,
                $err['how'] ?? null,
                $err['how_url'] ?? null
            );
        }
        redirect('booking/' . $booking_id . '/reschedule?date=' . urlencode($new_date));
    }

    $conn->begin_transaction();
    $old_date = $booking['booking_date'];
    $old_start = $booking['start_time'];
    $old_ground_id = (int)$booking['ground_id'];

    $hourly = ground_price_for_date($booking['ground_id'], (float)$booking['price_per_hour'], $new_date);
    $durHrs = max(0.25, (strtotime($end_time) - strtotime($start_time)) / 3600);
    $new_price = round($hourly * $durHrs, 2);

    // Recalculate payment status if the court price changed (e.g. weekday to weekend).
    // Compare against the NET price (total minus any discount already on the booking),
    // otherwise a fully-paid promo booking would be flipped back to "partial".
    $amount_paid = (float)$booking['amount_paid'];
    $discount = (float)($booking['discount'] ?? 0);
    $oldNet = max(0, round((float)$booking['total_price'] - $discount, 2));
    $netAfterMove = max(0, round($new_price - $discount, 2));
    $balanceDue = max(0, round($netAfterMove - $amount_paid, 2));
    $creditDue = max(0, round($amount_paid - $netAfterMove, 2));
    $payment_status = $booking['payment_status'];
    if ($netAfterMove > 0 && $amount_paid >= $netAfterMove) {
        $payment_status = 'paid';
    } elseif ($amount_paid > 0) {
        $payment_status = 'partial';
    } else {
        $payment_status = 'unpaid';
    }

    $stmt = $conn->prepare(
        'UPDATE bookings SET booking_date = ?, start_time = ?, end_time = ?, total_price = ?, payment_status = ?
         WHERE id = ? AND user_id = ? AND status = "confirmed"'
    );
    $stmt->bind_param('sssdsii', $new_date, $start_time, $end_time, $new_price, $payment_status, $booking_id, $_SESSION['user_id']);
    if ($stmt->execute() && $stmt->affected_rows > 0) {
        $conn->commit();
        release_booking_lock((int)$booking['ground_id'], $new_date);
        // Notify players on waitlist that the vacated slot is now open
        notify_waitlist_freed($old_ground_id, $old_date, $old_start);

        $reschedUser = current_user();
        if ($reschedUser) {
            send_booking_email(
                $reschedUser['email'],
                'Your booking has a new time',
                'Rescheduled booking confirmed',
                [
                    'Court' => $booking['ground_name'],
                    'New date' => date('D, M j, Y', strtotime($new_date)),
                    'New time' => substr($start_time, 0, 5) . ' - ' . substr($end_time, 0, 5),
                    'New price' => 'Rs ' . number_format($new_price, 0),
                    'Previous price' => 'Rs ' . number_format($oldNet, 0),
                    'Payment' => $payment_status === 'paid' ? 'Paid in full' : ($payment_status === 'partial' ? 'Partially paid (Rs ' . number_format($amount_paid, 0) . ' paid)' : 'Unpaid'),
                    'Balance due' => $balanceDue > 0.01 ? 'Rs ' . number_format($balanceDue, 0) : 'None',
                ],
                $balanceDue > 0.01 && $amount_paid > 0
                    ? 'Your advance carried over but the new slot costs more. Please settle the remaining Rs ' . number_format($balanceDue, 0) . ' to keep it confirmed.'
                    : ($creditDue > 0.01
                        ? 'You have paid Rs ' . number_format($creditDue, 0) . ' more than the new slot costs. The venue will refund or credit the difference.'
                        : 'Your payment and reservation carry straight over to the new slot. Please arrive 10 minutes before kickoff.'),
                $reschedUser['name'] ?? ''
            );
        }

        // Notify the court manager so the schedule change is visible to staff.
        $mgrStmt = $conn->prepare(
            'SELECT g.manager_id FROM bookings b JOIN grounds g ON g.id = b.ground_id WHERE b.id = ?'
        );
        $mgrStmt->bind_param('i', $booking_id);
        $mgrStmt->execute();
        $mgrRow = $mgrStmt->get_result()->fetch_assoc();
        if ($mgrRow && (int)$mgrRow['manager_id'] > 0) {
            notify_user(
                (int)$mgrRow['manager_id'],
                'Booking rescheduled by player',
                $booking['ground_name'] . ' · ' . date('D, M j', strtotime($new_date)) . ' ' . substr($start_time, 0, 5)
                    . ' (was ' . date('D, M j', strtotime($old_date)) . ' ' . substr($old_start, 0, 5) . ')',
                'fa-arrows-rotate',
                'booking/' . $booking_id
            );
        }

        if ($balanceDue > 0.01 && $amount_paid > 0) {
            set_flash('info', 'Booking moved. A balance of Rs ' . number_format($balanceDue, 0) . ' is still due on the new slot.');
            redirect('booking/' . $booking_id . '/payment');
        }
        set_flash('success', 'Your booking was rescheduled. The court has been notified of the new time.');
        redirect('my-bookings');
    } else {
        $conn->rollback();
        release_booking_lock((int)$booking['ground_id'], $new_date);
        set_flash_error(
            'That time slot was just taken.',
            'Someone else booked it while you were saving your changes.',
            'Pick a different time and try again.',
            'booking/' . $booking_id . '/reschedule?date=' . urlencode($new_date)
        );
        redirect('booking/' . $booking_id . '/reschedule?date=' . urlencode($new_date));
    }
}

$page_title = 'Reschedule Booking · ' . $booking['ground_name'];
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head settings-page-head">
    <div class="ps-head-row">
        <a href="<?php echo base_url('my-bookings'); ?>" class="page-back-arrow" data-back aria-label="Back to my bookings"><i class="fa-solid fa-arrow-left"></i></a>
        <h2>Reschedule</h2>
    </div>
</div>
<p class="muted mb-8">Pick a new day and hour for <strong><?php echo e($booking['ground_name']); ?></strong>. Your payment is carried over.</p>

<div class="ground-detail">
    <div class="detail-box booking-panel reveal">
        <h1><?php echo e($booking['ground_name']); ?></h1>
        <p class="price-line"><strong>Rs <?php echo number_format((float)$booking['total_price'], 0); ?></strong> total</p>
        <p class="muted text-sm mb-16">
            Currently booked for <strong><?php echo e(date('D, M j', strtotime($booking['booking_date']))); ?> at <?php echo e(substr($booking['start_time'], 0, 5)); ?></strong>.
        </p>

        <form method="get" action="">
            <div class="form-group">
                <label for="bookingDate">Pick a new day</label>
                <input type="date" id="bookingDate" name="date" value="<?php echo e($selected_date); ?>" min="<?php echo e(date('Y-m-d')); ?>" max="<?php echo e(date('Y-m-d', strtotime('+60 days'))); ?>">
            </div>
        </form>

        <p class="slot-hint" id="priceHint">Choose a start time. This booking keeps its <?php echo e($durationLabel); ?> length.</p>
        <?php if ($is_blocked): ?>
            <div class="role-lock">
                <i class="fa-solid fa-ban"></i>
                <span>The court is closed on <strong><?php echo e(date('D, M j', strtotime($selected_date))); ?></strong>. Pick another day.</span>
            </div>
        <?php else: ?>
        <div class="slot-grid" id="slotGrid">
            <?php foreach ($slots as $slotItem): ?>
                <?php $isTaken = $slotBusy($slotItem); ?>
                <?php $isCurrent = $selected_date === $booking['booking_date'] && $slotItem['start'] === $booking['start_time']; ?>
                <button type="button" class="slot <?php echo $isTaken ? 'taken' : ''; ?> <?php echo $isCurrent ? 'current' : ''; ?>"
                     data-start="<?php echo e($slotItem['start']); ?>"
                     data-end="<?php echo e($slotItem['end']); ?>"
                     data-label="<?php echo e($slotItem['label']); ?>" <?php echo $isTaken ? 'disabled' : ''; ?>>
                    <span class="slot-time"><?php echo e($slotItem['label']); ?></span>
                </button>
            <?php endforeach; ?>
        </div>

        <form method="post" action="" novalidate>
            <?php echo csrf_field(); ?>
            <input type="hidden" name="booking_date" value="<?php echo e($selected_date); ?>">
            <input type="hidden" name="selected_slot" id="selectedSlot" value="">
            <button type="submit" class="btn btn-primary btn-block btn-lg" id="bookBtn" disabled><i class="fa-solid fa-arrows-rotate"></i> Confirm new slot</button>
        </form>
        <?php endif; ?>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
