<?php
require_once __DIR__ . '/../config/db.php';
require_admin();

// -------------------------------------------------------------
// AJAX Endpoint: look up an existing player by phone or name
// -------------------------------------------------------------
if (isset($_GET['ajax_customer'])) {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim($_GET['q'] ?? '');
    if (mb_strlen($q) < 2) {
        echo json_encode([]);
        exit;
    }
    $like = '%' . $q . '%';
    $custStmt = $conn->prepare(
        "SELECT id, name, email, phone
         FROM users
         WHERE (phone LIKE ? OR name LIKE ?) AND role = 'user'
         ORDER BY name ASC
         LIMIT 5"
    );
    $custStmt->bind_param('ss', $like, $like);
    $custStmt->execute();
    echo json_encode($custStmt->get_result()->fetch_all(MYSQLI_ASSOC));
    exit;
}

// Load all active grounds across the platform
$allGrounds = $conn->query(
    'SELECT id, name, location, price_per_hour, discount_price, price_weekend, open_time, close_time, slot_interval 
     FROM grounds 
     WHERE is_active = 1
     ORDER BY name'
)->fetch_all(MYSQLI_ASSOC);

if (empty($allGrounds)) {
    $allGrounds = $conn->query(
        'SELECT id, name, location, price_per_hour, discount_price, price_weekend, open_time, close_time, slot_interval 
         FROM grounds 
         ORDER BY name'
    )->fetch_all(MYSQLI_ASSOC);
}

// -------------------------------------------------------------
// AJAX Endpoint: return court slots, operating hours & busy slots
// -------------------------------------------------------------
if (isset($_GET['ajax_slots'])) {
    header('Content-Type: application/json; charset=utf-8');
    $gId = (int)($_GET['ground_id'] ?? 0);
    $bDate = trim($_GET['date'] ?? date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $bDate)) {
        $bDate = date('Y-m-d');
    }

    $validGround = null;
    foreach ($allGrounds as $ag) {
        if ((int)$ag['id'] === $gId) {
            $validGround = $ag;
            break;
        }
    }
    if (!$validGround && !empty($allGrounds)) {
        $validGround = $allGrounds[0];
        $gId = (int)$validGround['id'];
    }

    if (!$validGround) {
        echo json_encode(['ok' => false, 'error' => 'No court found.']);
        exit;
    }

    $slots = slots_for_day($bDate, $gId, false);
    $price = ground_price_for_date($gId, (float)$validGround['price_per_hour'], $bDate);

    $bkStmt = $conn->prepare(
        'SELECT id, booking_ref, start_time, end_time, status, payment_status 
         FROM bookings 
         WHERE ground_id = ? AND booking_date = ? AND status != "cancelled" 
         ORDER BY start_time ASC'
    );
    $bkStmt->bind_param('is', $gId, $bDate);
    $bkStmt->execute();
    $busyList = $bkStmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $slotResults = [];
    foreach ($slots as $sl) {
        $sStart = $sl['start'];
        $sEnd = $sl['end'];
        $taken = false;
        $ref = '';
        foreach ($busyList as $b) {
            if ($b['start_time'] < $sEnd && $b['end_time'] > $sStart) {
                $taken = true;
                $ref = $b['booking_ref'];
                break;
            }
        }
        $slotResults[] = [
            'start' => substr($sStart, 0, 5),
            'end' => substr($sEnd, 0, 5),
            'label' => $sl['label'],
            'is_taken' => $taken,
            'ref' => $ref,
        ];
    }

    echo json_encode([
        'ok' => true,
        'ground_id' => $gId,
        'ground_name' => $validGround['name'],
        'date' => $bDate,
        'hourly_price' => $price,
        'open_time' => substr($validGround['open_time'] ?? '06:00', 0, 5),
        'close_time' => substr($validGround['close_time'] ?? '23:00', 0, 5),
        'slot_interval' => (int)($validGround['slot_interval'] ?? 60),
        'slots' => $slotResults,
        'busy' => $busyList,
    ]);
    exit;
}

$errors = [];
$old = $_POST;

// -------------------------------------------------------------
// POST Handler: Create Manual / Walk-in Booking
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['create_walkin']) || isset($_POST['create_booking']))) {
    verify_csrf();

    $ground_id = (int)($_POST['ground_id'] ?? 0);
    $booking_date = trim($_POST['booking_date'] ?? '');
    $start_time = trim($_POST['start_time'] ?? '');
    $end_time = trim($_POST['end_time'] ?? '');
    $booking_type = trim($_POST['booking_type'] ?? 'walkin');
    $is_maintenance = ($booking_type === 'maintenance' || (isset($_POST['is_maintenance']) && $_POST['is_maintenance'] === '1'));
    $maintenance_reason = trim($_POST['maintenance_reason'] ?? 'Court Maintenance / Platform Block');
    $customer_name = trim($_POST['customer_name'] ?? '');
    $customer_phone = trim($_POST['customer_phone'] ?? '');
    $customer_email = trim($_POST['customer_email'] ?? '');
    $payment_status = trim($_POST['payment_status'] ?? 'paid');
    $payment_method = trim($_POST['payment_method'] ?? 'at_court');
    $amount_paid_input = trim($_POST['amount_paid'] ?? '');

    if (!in_array($payment_status, ['paid', 'unpaid', 'partial'], true)) {
        $payment_status = 'paid';
    }
    if (!in_array($payment_method, ['at_court', 'qr'], true)) {
        $payment_method = 'at_court';
    }

    // Format times HH:MM -> HH:MM:00
    if (preg_match('/^\d{2}:\d{2}$/', $start_time)) { $start_time .= ':00'; }
    if (preg_match('/^\d{2}:\d{2}$/', $end_time)) { $end_time .= ':00'; }

    // Check Ground
    $chkGround = $conn->prepare('SELECT id, name, price_per_hour, open_time, close_time, slot_interval FROM grounds WHERE id = ?');
    $chkGround->bind_param('i', $ground_id);
    $chkGround->execute();
    $groundRow = $chkGround->get_result()->fetch_assoc();

    if (!$groundRow) {
        $errors['ground_id'] = 'Please select a valid court.';
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $booking_date)) {
        $errors['booking_date'] = 'Please select a valid booking date.';
    } elseif ($booking_date < date('Y-m-d')) {
        $errors['booking_date'] = 'Booking date cannot be in the past.';
    }

    if (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $start_time) || !preg_match('/^\d{2}:\d{2}:\d{2}$/', $end_time)) {
        $errors['start_time'] = 'Please select valid start and end times.';
    } elseif ($end_time <= $start_time) {
        $errors['end_time'] = 'End time must be strictly after start time.';
    } else {
        $durMins = (strtotime($end_time) - strtotime($start_time)) / 60;
        if ($durMins < 30) {
            $errors['end_time'] = 'Reservation must be at least 30 minutes.';
        } elseif ($durMins > 480) {
            $errors['end_time'] = 'Reservation cannot exceed 8 continuous hours.';
        }
    }

    if (!$is_maintenance) {
        if ($customer_name === '') {
            $errors['customer_name'] = 'Please enter the player or team name.';
        } elseif (mb_strlen($customer_name) < 2) {
            $errors['customer_name'] = 'Name must be at least 2 characters.';
        }

        if ($customer_email !== '' && !filter_var($customer_email, FILTER_VALIDATE_EMAIL)) {
            $errors['customer_email'] = 'Please enter a valid email address.';
        }

        if ($customer_phone !== '' && !preg_match('/^[0-9+\s\-()]{7,15}$/', $customer_phone)) {
            $errors['customer_phone'] = 'Please enter a valid phone number.';
        }
    }

    // Serialize this court/day with player bookings and other desk entries.
    if (empty($errors)) {
        if (!acquire_booking_lock((int)$ground_id, (string)$booking_date)) {
            $errors['general'] = 'That slot is busy right now. Please try again in a moment.';
        }
    }

    // Overlap collision check against confirmed / pending bookings
    if (empty($errors)) {
        $colCheck = $conn->prepare(
            'SELECT id, booking_ref, start_time, end_time 
             FROM bookings 
             WHERE ground_id = ? 
               AND booking_date = ? 
               AND status != "cancelled" 
               AND start_time < ? 
               AND end_time > ? 
             LIMIT 1'
        );
        $colCheck->bind_param('isss', $ground_id, $booking_date, $end_time, $start_time);
        $colCheck->execute();
        $collision = $colCheck->get_result()->fetch_assoc();
        if ($collision) {
            $errors['start_time'] = 'This slot conflicts with booking #' . $collision['booking_ref'] . ' (' . substr($collision['start_time'], 0, 5) . ' - ' . substr($collision['end_time'], 0, 5) . ').';
        }
    }

    if (empty($errors)) {
        // Same quarter-hour floor the JS preview uses: round(hourly * max(0.25, hours), 2).
        $durationHours = max(0.25, (strtotime($end_time) - strtotime($start_time)) / 3600);
        $hourlyRate = ground_price_for_date($ground_id, (float)$groundRow['price_per_hour'], $booking_date);

        if ($is_maintenance) {
            $total_price = 0.00;
            $amount_paid = 0.00;
            $payment_status = 'paid';
            $payment_type = 'full';
            // bookings.payment_method is ENUM('online','at_court','qr') — there is
            // no 'none' member, so anything else makes this INSERT fail silently.
            // A hold moves no money; 'at_court' is the neutral schema-valid value.
            $payMethod = 'at_court';
            $paidAt = date('Y-m-d H:i:s');
        } else {
            $total_price = round($hourlyRate * $durationHours, 2);

            if ($payment_status === 'paid') {
                $amount_paid = $total_price;
                $payment_type = 'full';
                $paidAt = date('Y-m-d H:i:s');
            } elseif ($payment_status === 'unpaid') {
                $amount_paid = 0.00;
                $payment_type = 'full';
                $paidAt = null;
            } else { // partial
                $parsedPaid = is_numeric($amount_paid_input) ? (float)$amount_paid_input : 0.0;
                if ($parsedPaid <= 0) {
                    $amount_paid = round($total_price / 2, 2);
                } elseif ($parsedPaid >= $total_price) {
                    $amount_paid = $total_price;
                    $payment_status = 'paid';
                } else {
                    $amount_paid = round($parsedPaid, 2);
                }
                $payment_type = 'advance';
                $paidAt = date('Y-m-d H:i:s');
            }
            $payMethod = $payment_method;
        }

        // Resolve user record
        $target_user_id = (int)$_SESSION['user_id'];
        $emailRecipient = null;
        $matchedExisting = null;

        if (!$is_maintenance) {
            if ($customer_email !== '') {
                $userFind = $conn->prepare('SELECT id, name, email FROM users WHERE email = ?');
                $userFind->bind_param('s', $customer_email);
                $userFind->execute();
                $foundUser = $userFind->get_result()->fetch_assoc();
                if ($foundUser) {
                    $target_user_id = (int)$foundUser['id'];
                    $emailRecipient = $foundUser;
                }
            }

            if ($emailRecipient === null) {
                // Exact phone match: reuse the existing player account instead of
                // creating a duplicate guest for the same person.
                $matchedName = null;
                if ($customer_phone !== '') {
                    $phoneFind = $conn->prepare("SELECT id, name, email FROM users WHERE phone = ? AND role = 'user' LIMIT 1");
                    $phoneFind->bind_param('s', $customer_phone);
                    $phoneFind->execute();
                    $foundByPhone = $phoneFind->get_result()->fetch_assoc();
                    if ($foundByPhone) {
                        $target_user_id = (int)$foundByPhone['id'];
                        $emailRecipient = $foundByPhone;
                        $matchedName = $foundByPhone['name'];
                    }
                }

                $phoneClean = preg_replace('/[^0-9]/', '', $customer_phone);
                $guestEmail = ($customer_email !== '') ? $customer_email : ('walkin_' . ($phoneClean !== '' ? $phoneClean : bin2hex(random_bytes(3))) . '@atcourt.local');
                $userFind = $conn->prepare('SELECT id, name, email FROM users WHERE email = ?');
                $userFind->bind_param('s', $guestEmail);
                $userFind->execute();
                $foundUser = $userFind->get_result()->fetch_assoc();
                if ($foundUser) {
                    $target_user_id = (int)$foundUser['id'];
                    $emailRecipient = $foundUser;
                    if ($matchedName === null) { $matchedName = $foundUser['name']; }
                } elseif ($emailRecipient === null) {
                    $guestPass = password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
                    // role must be one of the schema ENUM values ('user' = player).
                    $rolePlayer = 'user';
                    $insU = $conn->prepare('INSERT INTO users (name, email, password, phone, role, email_verified, created_at) VALUES (?, ?, ?, ?, ?, 1, NOW())');
                    $insU->bind_param('sssss', $customer_name, $guestEmail, $guestPass, $customer_phone, $rolePlayer);
                    if ($insU->execute()) {
                        $target_user_id = (int)$conn->insert_id;
                        $emailRecipient = ['id' => $target_user_id, 'name' => $customer_name, 'email' => $guestEmail];
                    }
                }
                if ($matchedName !== null) {
                    $matchedExisting = $matchedName;
                }
            }
        }

        $refPrefix = $is_maintenance ? 'MAINT-' : 'ADM-';
        $booking_ref = $refPrefix . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));

        $insB = $conn->prepare(
            'INSERT INTO bookings (booking_ref, user_id, ground_id, booking_date, start_time, end_time, total_price, amount_paid, payment_status, payment_type, payment_method, paid_at, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "confirmed", NOW())'
        );
        $insB->bind_param('siisssddssss', $booking_ref, $target_user_id, $ground_id, $booking_date, $start_time, $end_time, $total_price, $amount_paid, $payment_status, $payment_type, $payMethod, $paidAt);

        if ($insB->execute()) {
            if ($emailRecipient && !str_ends_with($emailRecipient['email'], '@atcourt.local')) {
                send_booking_email(
                    $emailRecipient['email'],
                    'Booking confirmed at ' . $groundRow['name'],
                    'Your court reservation is confirmed',
                    [
                        'Booking ref' => $booking_ref,
                        'Court' => $groundRow['name'],
                        'Date' => date('D, M j, Y', strtotime($booking_date)),
                        'Time' => substr($start_time, 0, 5) . ' - ' . substr($end_time, 0, 5),
                        'Total Price' => 'Rs ' . number_format($total_price, 2),
                        'Amount Paid' => 'Rs ' . number_format($amount_paid, 2),
                        'Status' => ucfirst($payment_status),
                    ],
                    'Your court reservation has been recorded at the ground desk.',
                    $customer_name
                );
            }

            $successMsg = $is_maintenance 
                ? "Court slot {$booking_ref} reserved for maintenance." 
                : "Booking {$booking_ref} created successfully.";
            if ($matchedExisting !== null) {
                $successMsg .= ' Matched existing player ' . $matchedExisting . '.';
            }
            set_flash('success', $successMsg);
            release_booking_lock((int)$ground_id, (string)$booking_date);
            redirect('admin/bookings');
        } else {
            release_booking_lock((int)$ground_id, (string)$booking_date);
            $errors['general'] = 'Failed to create booking. A database error occurred.';
        }
    }
}

// Initial values
$selectedGroundId = (int)($old['ground_id'] ?? ($_GET['ground_id'] ?? ($allGrounds[0]['id'] ?? 0)));
$selectedDate = trim($old['booking_date'] ?? ($_GET['date'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date('Y-m-d');
}

$initialGround = null;
foreach ($allGrounds as $ag) {
    if ((int)$ag['id'] === $selectedGroundId) {
        $initialGround = $ag;
        break;
    }
}
if (!$initialGround && !empty($allGrounds)) {
    $initialGround = $allGrounds[0];
    $selectedGroundId = (int)$initialGround['id'];
}

$initialSlots = $selectedGroundId > 0 ? slots_for_day($selectedDate, $selectedGroundId, false) : [];
$initialHourly = $selectedGroundId > 0 ? ground_price_for_date($selectedGroundId, (float)$initialGround['price_per_hour'], $selectedDate) : 0.00;

// Existing bookings for current ground & date
$initBusy = [];
if ($selectedGroundId > 0) {
    $bStmt = $conn->prepare('SELECT id, booking_ref, start_time, end_time, status, payment_status FROM bookings WHERE ground_id = ? AND booking_date = ? AND status != "cancelled" ORDER BY start_time ASC');
    $bStmt->bind_param('is', $selectedGroundId, $selectedDate);
    $bStmt->execute();
    $initBusy = $bStmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Upcoming manual walk-in / admin / maintenance bookings (LIMIT 8).
// The WHERE already restricts to booking_date >= CURDATE(), so this is
// genuinely "upcoming" and the heading below can say so accurately.
$recentWalkins = $conn->query(
    'SELECT b.id, b.booking_ref, b.booking_date, b.start_time, b.end_time, b.total_price, b.amount_paid, b.payment_status, b.status,
            g.name AS ground_name, u.name AS user_name, u.phone AS user_phone
     FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     JOIN users u ON u.id = b.user_id
     WHERE (b.booking_ref LIKE "WALK-%" OR b.booking_ref LIKE "ADM-%" OR b.booking_ref LIKE "MAINT-%")
       AND b.booking_date >= CURDATE()
     ORDER BY b.booking_date ASC, b.start_time ASC
     LIMIT 8'
)->fetch_all(MYSQLI_ASSOC);

$page_title = 'New manual booking';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head dash-page-head">
    <div class="title-back-row">
        <a href="<?php echo base_url('admin/bookings'); ?>" class="page-back-arrow" data-back aria-label="Back to bookings"><i class="fa-solid fa-arrow-left"></i></a>
        <h1 class="page-title">New manual booking</h1>
    </div>
    <div class="actions">
        <a href="<?php echo base_url('admin/bookings'); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-calendar-check"></i> View bookings</a>
    </div>
</div>

<?php if (!empty($errors['general'])): ?>
    <div class="toast toast-danger toast-inline reveal" style="margin-bottom: 20px;" role="alert">
        <div class="toast-content">
            <div class="toast-msg"><i class="fa-solid fa-circle-exclamation" style="margin-right:8px;"></i><?php echo e($errors['general']); ?></div>
        </div>
    </div>
<?php endif; ?>

<?php if (empty($allGrounds)): ?>
    <div class="empty reveal" style="margin-top: 8px;">
        <span class="big"><i class="fa-solid fa-store"></i></span>
        <h3>No courts available</h3>
        <p>Add a court before creating manual bookings or holds.</p>
        <a href="<?php echo base_url('admin/grounds?new=1'); ?>" class="btn btn-primary btn-sm" style="margin-top:12px;"><i class="fa-solid fa-plus"></i> Add a court</a>
    </div>
<?php else: ?>
<div class="walkin-layout">
    <!-- Main Booking Form Card -->
    <div class="form-card md flat" style="max-width:none; padding:26px; border:1px solid var(--line); border-radius:var(--r-lg); background:var(--bg);">
        <form method="post" action="<?php echo base_url('admin/walkin'); ?>" id="walkinForm" novalidate>
            <?php echo csrf_field(); ?>
            <input type="hidden" name="create_walkin" value="1">

            <!-- Booking Mode Selector -->
            <div class="walkin-type-selector">
                <label class="walkin-type-card <?php echo ($old['booking_type'] ?? 'walkin') === 'walkin' ? 'is-active' : ''; ?>" id="cardTypeWalkin">
                    <input type="radio" name="booking_type" value="walkin" <?php echo ($old['booking_type'] ?? 'walkin') === 'walkin' ? 'checked' : ''; ?> style="display:none;" onchange="updateBookingType('walkin');">
                    <div class="walkin-type-icon"><i class="fa-solid fa-user-group"></i></div>
                    <div>
                        <div class="walkin-type-label">Walk-in Player / Team</div>
                        <div class="walkin-type-desc">On-site or phone customer booking with payment</div>
                    </div>
                </label>
                <label class="walkin-type-card <?php echo ($old['booking_type'] ?? '') === 'maintenance' ? 'is-active' : ''; ?>" id="cardTypeMaint">
                    <input type="radio" name="booking_type" value="maintenance" <?php echo ($old['booking_type'] ?? '') === 'maintenance' ? 'checked' : ''; ?> style="display:none;" onchange="updateBookingType('maintenance');">
                    <div class="walkin-type-icon"><i class="fa-solid fa-wrench"></i></div>
                    <div>
                        <div class="walkin-type-label">Court Hold / Maintenance</div>
                        <div class="walkin-type-desc">Reserve slot for turf upkeep, training, or lights</div>
                    </div>
                </label>
            </div>

            <!-- SECTION 1: Court & Schedule Selection -->
            <div class="walkin-section-title">
                <i class="fa-solid fa-calendar-day" style="color:var(--brand);"></i> 1. Court & Schedule
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:16px;">
                <div class="form-group<?php echo isset($errors['ground_id']) ? ' has-error' : ''; ?>">
                    <label for="wGroundSelect" style="font-size:0.85rem; font-weight:700; margin-bottom:6px; display:block;">Select Court <span class="req">*</span></label>
                    <select id="wGroundSelect" name="ground_id" required class="input" style="width:100%; height:44px; border-radius:var(--r); border:1px solid var(--line); padding:0 12px; background:var(--bg-soft); font-weight:600;">
                        <?php foreach ($allGrounds as $ag): ?>
                            <option value="<?php echo (int)$ag['id']; ?>" <?php echo $selectedGroundId === (int)$ag['id'] ? 'selected' : ''; ?> data-price="<?php echo (float)$ag['price_per_hour']; ?>" data-name="<?php echo e($ag['name']); ?>">
                                <?php echo e($ag['name']); ?> (Rs <?php echo number_format((float)$ag['price_per_hour'], 0); ?>/hr)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (isset($errors['ground_id'])): ?><p class="field-error"><?php echo e($errors['ground_id']); ?></p><?php endif; ?>
                </div>

                <div class="form-group<?php echo isset($errors['booking_date']) ? ' has-error' : ''; ?>">
                    <label for="wBookingDate" style="font-size:0.85rem; font-weight:700; margin-bottom:6px; display:block;">Booking Date <span class="req">*</span></label>
                    <input type="date" id="wBookingDate" name="booking_date" value="<?php echo e($selectedDate); ?>" min="<?php echo date('Y-m-d'); ?>" max="<?php echo date('Y-m-d', strtotime('+60 days')); ?>" required class="input" style="width:100%; height:44px; border-radius:var(--r); border:1px solid var(--line); padding:0 12px; background:var(--bg-soft); font-weight:600;">
                    <?php if (isset($errors['booking_date'])): ?><p class="field-error"><?php echo e($errors['booking_date']); ?></p><?php endif; ?>
                </div>
            </div>

            <!-- Interactive Slot Grid -->
            <div style="background:var(--bg-soft); border:1px solid var(--line); border-radius:var(--r); padding:16px; margin-bottom:20px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <span style="font-size:0.88rem; font-weight:700;"><i class="fa-solid fa-clock" style="color:var(--brand); margin-right:6px;"></i>Court Availability Schedule</span>
                    <span id="slotHelperBadge" class="badge badge-neutral" style="font-size:0.75rem;">Click an open slot to auto-fill times</span>
                </div>
                <div class="walkin-slot-grid" id="slotsContainer">
                    <?php if (empty($initialSlots)): ?>
                        <div style="grid-column:1/-1; text-align:center; padding:16px; color:var(--muted); font-size:0.85rem;">No configured slots found for this court.</div>
                    <?php else: ?>
                        <?php foreach ($initialSlots as $isl): ?>
                            <?php
                            $isTaken = false;
                            $takenRef = '';
                            foreach ($initBusy as $ib) {
                                if ($ib['start_time'] < $isl['end'] && $ib['end_time'] > $isl['start']) {
                                    $isTaken = true;
                                    $takenRef = $ib['booking_ref'];
                                    break;
                                }
                            }
                            $startVal = substr($isl['start'], 0, 5);
                            $endVal = substr($isl['end'], 0, 5);
                            ?>
                            <button type="button" 
                                class="walkin-slot-btn <?php echo $isTaken ? 'is-taken' : ''; ?>" 
                                data-start="<?php echo $startVal; ?>" 
                                data-end="<?php echo $endVal; ?>"
                                <?php if ($isTaken): ?>disabled title="Booked (<?php echo e($takenRef); ?>)"<?php else: ?>onclick="selectSlot('<?php echo $startVal; ?>', '<?php echo $endVal; ?>', this);" title="Click to select <?php echo e($isl['label']); ?>"<?php endif; ?>>
                                <span class="walkin-slot-time"><?php echo $startVal; ?></span>
                                <span class="walkin-slot-status"><?php echo $isTaken ? 'Booked' : 'Available'; ?></span>
                            </button>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Time Pickers & Quick Duration -->
            <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:12px;">
                <div class="form-group<?php echo isset($errors['start_time']) ? ' has-error' : ''; ?>">
                    <label for="wStartTime" style="font-size:0.85rem; font-weight:700; margin-bottom:6px; display:block;">Start Time <span class="req">*</span></label>
                    <input type="time" id="wStartTime" name="start_time" value="<?php echo e(substr($old['start_time'] ?? '', 0, 5)); ?>" required class="input" style="width:100%; height:44px; border-radius:var(--r); border:1px solid var(--line); padding:0 12px; background:var(--bg-soft); font-weight:700; font-size:1rem;" onchange="recalculatePrice();">
                    <?php if (isset($errors['start_time'])): ?><p class="field-error"><?php echo e($errors['start_time']); ?></p><?php endif; ?>
                </div>

                <div class="form-group<?php echo isset($errors['end_time']) ? ' has-error' : ''; ?>">
                    <label for="wEndTime" style="font-size:0.85rem; font-weight:700; margin-bottom:6px; display:block;">End Time <span class="req">*</span></label>
                    <input type="time" id="wEndTime" name="end_time" value="<?php echo e(substr($old['end_time'] ?? '', 0, 5)); ?>" required class="input" style="width:100%; height:44px; border-radius:var(--r); border:1px solid var(--line); padding:0 12px; background:var(--bg-soft); font-weight:700; font-size:1rem;" onchange="recalculatePrice();">
                    <?php if (isset($errors['end_time'])): ?><p class="field-error"><?php echo e($errors['end_time']); ?></p><?php endif; ?>
                </div>
            </div>

            <div style="margin-bottom:16px;">
                <span style="font-size:0.8rem; font-weight:600; color:var(--muted); margin-right:8px;">Quick Duration:</span>
                <div class="walkin-duration-chips" style="display:inline-flex;">
                    <button type="button" class="walkin-chip" onclick="setDuration(1);">1 Hour</button>
                    <button type="button" class="walkin-chip" onclick="setDuration(1.5);">1.5 Hours</button>
                    <button type="button" class="walkin-chip" onclick="setDuration(2);">2 Hours</button>
                    <button type="button" class="walkin-chip" onclick="setDuration(3);">3 Hours</button>
                </div>
            </div>

            <!-- SECTION 2: Customer Info OR Maintenance Notes -->
            <div id="sectionCustomer">
                <div class="walkin-section-title" style="margin:0 0 10px;">
                    <i class="fa-solid fa-user" style="color:var(--brand);"></i> 2. Customer & Team Details
                </div>

                <div style="display:grid; grid-template-columns:1fr 1fr; gap:16px; margin-bottom:10px;">
                    <div class="form-group<?php echo isset($errors['customer_name']) ? ' has-error' : ''; ?>">
                        <div class="input-group floating">
                            <input type="text" id="wCustName" name="customer_name" value="<?php echo e($old['customer_name'] ?? ''); ?>" placeholder=" " autocomplete="off">
                            <label for="wCustName">Player / Team Name <span class="req">*</span></label>
                        </div>
                        <?php if (isset($errors['customer_name'])): ?><p class="field-error"><?php echo e($errors['customer_name']); ?></p><?php endif; ?>
                    </div>

                    <div class="form-group<?php echo isset($errors['customer_phone']) ? ' has-error' : ''; ?>" style="position:relative;">
                        <div class="input-group floating">
                            <input type="tel" id="wCustPhone" name="customer_phone" value="<?php echo e($old['customer_phone'] ?? ''); ?>" placeholder=" " autocomplete="off">
                            <label for="wCustPhone">Phone Number</label>
                        </div>
                        <?php if (isset($errors['customer_phone'])): ?><p class="field-error"><?php echo e($errors['customer_phone']); ?></p><?php endif; ?>
                        <div id="custLookupList" class="cust-lookup-list" hidden></div>
                    </div>
                </div>

                <div class="form-group<?php echo isset($errors['customer_email']) ? ' has-error' : ''; ?>" style="margin-bottom:14px;">
                    <div class="input-group floating">
                        <input type="email" id="wCustEmail" name="customer_email" value="<?php echo e($old['customer_email'] ?? ''); ?>" placeholder=" " autocomplete="off">
                        <label for="wCustEmail">Player Email <span style="font-weight:400; color:var(--muted);">(Optional &mdash; sends receipt and links player account)</span></label>
                    </div>
                    <?php if (isset($errors['customer_email'])): ?><p class="field-error"><?php echo e($errors['customer_email']); ?></p><?php endif; ?>
                </div>

                <!-- SECTION 3: Payment Settlement -->
                <div class="walkin-section-title" style="margin:0 0 10px;">
                    <i class="fa-solid fa-sack-dollar" style="color:var(--brand);"></i> 3. Payment Settlement
                </div>

                <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:16px; margin-bottom:10px;">
                    <div class="form-group">
                        <label for="wPayStatus" style="font-size:0.85rem; font-weight:700; margin-bottom:6px; display:block;">Payment Status</label>
                        <select id="wPayStatus" name="payment_status" class="input" style="width:100%; height:44px; border-radius:var(--r); border:1px solid var(--line); padding:0 12px; background:var(--bg-soft); font-weight:600;" onchange="onPaymentStatusChange();">
                            <option value="paid" <?php echo ($old['payment_status'] ?? 'paid') === 'paid' ? 'selected' : ''; ?>>Paid in Full (At Court)</option>
                            <option value="unpaid" <?php echo ($old['payment_status'] ?? '') === 'unpaid' ? 'selected' : ''; ?>>Unpaid (Pay after game)</option>
                            <option value="partial" <?php echo ($old['payment_status'] ?? '') === 'partial' ? 'selected' : ''; ?>>Partial / Advance Paid</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="wPayMethod" style="font-size:0.85rem; font-weight:700; margin-bottom:6px; display:block;">Payment Method</label>
                        <select id="wPayMethod" name="payment_method" class="input" style="width:100%; height:44px; border-radius:var(--r); border:1px solid var(--line); padding:0 12px; background:var(--bg-soft); font-weight:600;">
                            <option value="at_court" <?php echo ($old['payment_method'] ?? 'at_court') === 'at_court' ? 'selected' : ''; ?>>Cash at Court</option>
                            <option value="qr" <?php echo ($old['payment_method'] ?? '') === 'qr' ? 'selected' : ''; ?>>Fonepay / QR Code</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="wAmountPaid" style="font-size:0.85rem; font-weight:700; margin-bottom:6px; display:block;">Amount Collected (Rs)</label>
                        <input type="number" id="wAmountPaid" name="amount_paid" step="10" min="0" value="<?php echo e($old['amount_paid'] ?? ''); ?>" placeholder="0" class="input" style="width:100%; height:44px; border-radius:var(--r); border:1px solid var(--line); padding:0 12px; background:var(--bg-soft); font-weight:700;" oninput="updateBalanceDue();">
                    </div>
                </div>
            </div>

            <!-- SECTION Maintenance Note -->
            <div id="sectionMaintenance" style="display:none;">
                <div class="walkin-section-title" style="margin:0 0 10px;">
                    <i class="fa-solid fa-wrench" style="color:var(--brand);"></i> 2. Hold Purpose & Maintenance Note
                </div>
                <div class="form-group" style="margin-bottom:14px;">
                    <div class="input-group floating">
                        <input type="text" id="wMaintReason" name="maintenance_reason" value="<?php echo e($old['maintenance_reason'] ?? 'Court Maintenance / Platform Block'); ?>" placeholder=" " autocomplete="off">
                        <label for="wMaintReason">Reason for Hold / Block</label>
                    </div>
                </div>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:12px; margin-top:14px;">
                <a href="<?php echo base_url('admin/bookings'); ?>" class="btn btn-outline">Cancel</a>
                <button type="submit" id="walkinSubmitBtn" class="btn btn-primary" style="padding:10px 24px;" data-confirm="Create this booking?" data-confirm-title="Create booking"><i class="fa-solid fa-check"></i> Confirm Reservation</button>
            </div>
        </form>
    </div>

    <!-- Live Sidebar Summary -->
    <div>
        <div class="walkin-summary-card">
            <h3 style="margin:0 0 16px; font-size:1.15rem; font-weight:800; display:flex; align-items:center; gap:8px;">
                <i class="fa-solid fa-receipt" style="color:var(--brand);"></i> Booking Summary
            </h3>

            <div class="walkin-summary-row">
                <span class="muted">Court</span>
                <strong id="sumCourtName"><?php echo e($initialGround['name'] ?? 'Court'); ?></strong>
            </div>

            <div class="walkin-summary-row">
                <span class="muted">Date</span>
                <strong id="sumDate"><?php echo date('D, M j, Y', strtotime($selectedDate)); ?></strong>
            </div>

            <div class="walkin-summary-row">
                <span class="muted">Time Slot</span>
                <strong id="sumTimeSlot">&ndash;</strong>
            </div>

            <div class="walkin-summary-row">
                <span class="muted">Duration</span>
                <span id="sumDuration">0.0 hrs</span>
            </div>

            <div class="walkin-summary-row">
                <span class="muted">Hourly Rate</span>
                <span id="sumHourlyRate">Rs <?php echo number_format($initialHourly, 0); ?>/hr</span>
            </div>

            <div class="walkin-summary-row total-row">
                <span>Total Amount</span>
                <span id="sumTotal" style="color:var(--brand);">Rs 0</span>
            </div>

            <div class="walkin-summary-row" id="sumPaidRow">
                <span class="muted">Paid Now</span>
                <span id="sumPaid" style="font-weight:700; color:var(--ink);">Rs 0</span>
            </div>

            <div class="walkin-summary-row" id="sumBalanceRow">
                <span class="muted">Balance Due</span>
                <strong id="sumBalance">Rs 0</strong>
            </div>

            <div style="margin-top:20px;">
                <button type="button" class="btn btn-primary btn-block" onclick="document.getElementById('walkinSubmitBtn').click();" style="width:100%; height:46px; font-weight:700;">
                    <i class="fa-solid fa-check"></i> Complete Reservation
                </button>
            </div>
        </div>

        <!-- Quick Help Card -->
        <div style="margin-top:20px; padding:18px; background:var(--bg-soft); border:1px solid var(--line); border-radius:var(--r); font-size:0.82rem; color:var(--muted); line-height:1.6;">
            <strong style="color:var(--ink); display:block; margin-bottom:6px;"><i class="fa-solid fa-circle-info" style="color:var(--brand); margin-right:4px;"></i> Admin Booking Guidelines</strong>
            Admin bookings reserve court slots platform-wide across GoalSpace to prevent duplicate reservations. Bookings generate an <strong>ADM-</strong> or <strong>MAINT-</strong> reference code and appear in the system registry.
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Upcoming manual walk-in & maintenance bookings across the platform -->
<div class="walkin-recent-card reveal">
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
        <h3 style="margin:0; font-size:1.05rem; font-weight:700;"><i class="fa-solid fa-list-check" style="color:var(--brand); margin-right:8px;"></i>Upcoming Walk-ins &amp; Blocked Slots</h3>
        <a href="<?php echo base_url('admin/bookings'); ?>" class="btn btn-ghost btn-sm">View all <i class="fa-solid fa-arrow-right"></i></a>
    </div>
    <?php if (empty($recentWalkins)): ?>
        <?php empty_state('fa-regular fa-calendar', 'No upcoming walk-ins', 'Manual bookings and court holds you create will appear here.'); ?>
    <?php else: ?>
        <div class="table-wrap bookings-table-wrap walkin-table-wrap reveal">
            <table class="table data-table">
                <thead>
                    <tr>
                        <th>Ref</th>
                        <th>Court</th>
                        <th>Date &amp; Time</th>
                        <th>Player / Type</th>
                        <th>Amount</th>
                        <th>Payment</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentWalkins as $rw): ?>
                        <tr>
                            <td data-label="Ref"><span class="badge badge-neutral" style="font-family:monospace;"><?php echo e($rw['booking_ref']); ?></span></td>
                            <td data-label="Court">
                                <div class="mbt-court">
                                    <strong><?php echo e($rw['ground_name']); ?></strong>
                                    <span class="muted"><i class="fa-solid fa-receipt"></i> <?php echo e($rw['booking_ref']); ?></span>
                                </div>
                            </td>
                            <td data-label="Date &amp; Time"><?php echo date('M j', strtotime($rw['booking_date'])); ?> &middot; <?php echo substr($rw['start_time'], 0, 5); ?> - <?php echo substr($rw['end_time'], 0, 5); ?></td>
                            <td data-label="Player">
                                <?php if (str_starts_with($rw['booking_ref'], 'MAINT-')): ?>
                                    <span class="badge badge-warning"><i class="fa-solid fa-wrench"></i> Maintenance Hold</span>
                                <?php else: ?>
                                    <strong><?php echo e($rw['user_name']); ?></strong>
                                    <?php if (!empty($rw['user_phone'])): ?><span class="muted" style="display:block; font-size:0.75rem;"><?php echo e($rw['user_phone']); ?></span><?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td class="num strong cell-total" data-label="Total">Rs&nbsp;<?php echo number_format((float)$rw['total_price'], 0); ?></td>
                            <td data-label="Status">
                                <?php if ($rw['payment_status'] === 'paid'): ?>
                                    <span class="status-badge status-confirmed"><i class="fa-solid fa-circle-check"></i> Paid</span>
                                <?php elseif ($rw['payment_status'] === 'partial'): ?>
                                    <span class="status-badge status-pending"><i class="fa-solid fa-circle-half-stroke"></i> Partial&nbsp;(Rs&nbsp;<?php echo number_format((float)$rw['amount_paid'], 0); ?>)</span>
                                <?php else: ?>
                                    <span class="status-badge status-cancelled"><i class="fa-solid fa-circle-xmark"></i> Unpaid</span>
                                <?php endif; ?>
                            </td>
                            <td class="mbt-actions" data-label="">
                                <div class="mbt-actions-row">
                                    <a href="<?php echo base_url('admin/bookings?search=' . urlencode($rw['booking_ref'])); ?>" class="btn btn-outline btn-sm mbt-detail-btn" title="View details"><span class="mbt-detail-text">View details</span> <i class="fa-solid fa-arrow-right"></i></a>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php if (!empty($allGrounds)): ?>
<style>
/* Page-local: .field-error/.form-group styles already exist globally, but the
   phone-lookup dropdown below is unique to this page. */
.cust-lookup-list {
    position: absolute;
    z-index: 40;
    left: 0;
    right: 0;
    top: 100%;
    margin-top: 4px;
    background: var(--bg);
    border: 1px solid var(--line);
    border-radius: var(--r);
    box-shadow: var(--s3);
    overflow: hidden;
}
.cust-lookup-item {
    display: block;
    width: 100%;
    text-align: left;
    padding: 10px 12px;
    background: none;
    border: 0;
    border-bottom: 1px solid var(--line);
    cursor: pointer;
    font-size: 0.85rem;
    color: var(--ink);
}
.cust-lookup-item:last-child { border-bottom: 0; }
.cust-lookup-item:hover,
.cust-lookup-item:focus { background: var(--bg-soft); }
.cust-lookup-item strong { display: block; color: var(--ink); }
.cust-lookup-item span { color: var(--muted); font-size: 0.78rem; }
html[data-theme="dark"] .cust-lookup-list {
    background: var(--bg);
    border-color: rgba(255, 255, 255, 0.14);
    box-shadow: 0 10px 25px rgba(0, 0, 0, 0.5);
}
html[data-theme="dark"] .cust-lookup-item {
    border-bottom-color: rgba(255, 255, 255, 0.08);
    color: #f0fdf4;
}
html[data-theme="dark"] .cust-lookup-item:hover,
html[data-theme="dark"] .cust-lookup-item:focus {
    background: var(--bg-soft);
}
html[data-theme="dark"] .cust-lookup-item strong {
    color: #f0fdf4;
}
html[data-theme="dark"] .cust-lookup-item span {
    color: #94a3b8;
}
</style>
<script>
var currentHourly = <?php echo (float)$initialHourly; ?>;
var isMaintenanceMode = <?php echo ($old['booking_type'] ?? 'walkin') === 'maintenance' ? 'true' : 'false'; ?>;
// Court operating hours, refreshed from the ajax slot response on every
// ground/date change. Used for the end-time validation before submit.
var currentOpen = <?php echo json_encode(substr((string)($initialGround['open_time'] ?? '08:00:00'), 0, 5)); ?>;
var currentClose = <?php echo json_encode(substr((string)($initialGround['close_time'] ?? '22:00:00'), 0, 5)); ?>;

// Same formatting as the PHP side: 'Rs ' . number_format($total, 2)
function fmtRs(n) {
    return 'Rs ' + Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function calcDurationHours() {
    var start = document.getElementById('wStartTime').value;
    var end = document.getElementById('wEndTime').value;
    if (!start || !end) { return 0; }
    var sParts = start.split(':');
    var eParts = end.split(':');
    var sMin = parseInt(sParts[0], 10) * 60 + parseInt(sParts[1], 10);
    var eMin = parseInt(eParts[0], 10) * 60 + parseInt(eParts[1], 10);
    return Math.max(0, (eMin - sMin) / 60);
}

// PHP charges round(hourly * max(0.25, hours), 2) — mirror that so a sub-hour
// slot never previews as Rs 0 while the server bills a quarter hour. With no
// times picked yet the total must stay Rs 0 (as on the manager walk-in page),
// not a phantom quarter-hour balance due.
function calcTotal() {
    if (isMaintenanceMode) { return 0; }
    if (!document.getElementById('wStartTime').value || !document.getElementById('wEndTime').value || calcDurationHours() <= 0) { return 0; }
    return +(Math.max(0.25, calcDurationHours()) * currentHourly).toFixed(2);
}

function updateBookingType(type) {
    isMaintenanceMode = (type === 'maintenance');
    document.getElementById('cardTypeWalkin').classList.toggle('is-active', !isMaintenanceMode);
    document.getElementById('cardTypeMaint').classList.toggle('is-active', isMaintenanceMode);
    document.getElementById('sectionCustomer').style.display = isMaintenanceMode ? 'none' : 'block';
    document.getElementById('sectionMaintenance').style.display = isMaintenanceMode ? 'block' : 'none';
    // Money rows are meaningless for a court hold — hide them in maintenance mode.
    document.getElementById('sumPaidRow').style.display = isMaintenanceMode ? 'none' : '';
    document.getElementById('sumBalanceRow').style.display = isMaintenanceMode ? 'none' : '';
    recalculatePrice();
}

function selectSlot(start, end, btn) {
    document.getElementById('wStartTime').value = start;
    document.getElementById('wEndTime').value = end;

    document.querySelectorAll('.walkin-slot-btn').forEach(function(b) {
        b.classList.remove('is-selected');
    });
    if (btn) {
        btn.classList.add('is-selected');
    }
    recalculatePrice();
}

function setDuration(hours) {
    var startVal = document.getElementById('wStartTime').value;
    if (!startVal) {
        startVal = '09:00';
        document.getElementById('wStartTime').value = startVal;
    }
    var parts = startVal.split(':');
    var startMins = parseInt(parts[0], 10) * 60 + parseInt(parts[1], 10);
    var endMins = Math.round(startMins + hours * 60);

    var endH = Math.floor(endMins / 60) % 24;
    var endM = endMins % 60;
    var endStr = (endH < 10 ? '0' : '') + endH + ':' + (endM < 10 ? '0' : '') + endM;
    document.getElementById('wEndTime').value = endStr;

    document.querySelectorAll('.walkin-chip').forEach(function(chip) {
        chip.classList.toggle('is-active', parseFloat(chip.textContent) === hours);
    });

    recalculatePrice();
}

function recalculatePrice() {
    // Times changed: clear any stale inline validation errors.
    setWalkinFieldError('wStartTime', null);
    setWalkinFieldError('wEndTime', null);

    var groundSelect = document.getElementById('wGroundSelect');
    var groundName = groundSelect.options[groundSelect.selectedIndex] ? groundSelect.options[groundSelect.selectedIndex].getAttribute('data-name') : 'Court';
    document.getElementById('sumCourtName').textContent = groundName;

    var dateVal = document.getElementById('wBookingDate').value;
    if (dateVal) {
        var d = new Date(dateVal + 'T00:00:00');
        var dateFormatted = d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
        document.getElementById('sumDate').textContent = dateFormatted;
    }

    var start = document.getElementById('wStartTime').value;
    var end = document.getElementById('wEndTime').value;

    if (!start || !end) {
        document.getElementById('sumTimeSlot').textContent = '–';
        document.getElementById('sumDuration').textContent = '0.0 hrs';
        document.getElementById('sumTotal').textContent = fmtRs(0);
        updateBalanceDue();
        return;
    }

    document.getElementById('sumTimeSlot').textContent = start + ' - ' + end;

    var durHours = calcDurationHours();
    document.getElementById('sumDuration').textContent = durHours.toFixed(1) + ' hrs';

    var total = calcTotal();

    document.getElementById('sumTotal').textContent = fmtRs(total);

    var payStatus = document.getElementById('wPayStatus').value;
    var amountPaidInput = document.getElementById('wAmountPaid');

    if (payStatus === 'paid') {
        amountPaidInput.value = total;
    } else if (payStatus === 'unpaid') {
        amountPaidInput.value = 0;
    }

    updateBalanceDue();
}

function onPaymentStatusChange() {
    var status = document.getElementById('wPayStatus').value;
    var total = calcTotal();

    var amountInput = document.getElementById('wAmountPaid');
    if (status === 'paid') {
        amountInput.value = total;
        amountInput.readOnly = false;
    } else if (status === 'unpaid') {
        amountInput.value = 0;
        amountInput.readOnly = true;
    } else {
        amountInput.readOnly = false;
        if (!amountInput.value || parseFloat(amountInput.value) === 0) {
            amountInput.value = Math.round(total / 2);
        }
    }
    updateBalanceDue();
}

function updateBalanceDue() {
    var total = calcTotal();

    var paid = parseFloat(document.getElementById('wAmountPaid').value) || 0;
    var balance = Math.max(0, total - paid);

    document.getElementById('sumPaid').textContent = fmtRs(paid);
    var balEl = document.getElementById('sumBalance');
    balEl.textContent = fmtRs(balance);

    if (balance === 0) {
        balEl.style.color = 'var(--brand)';
    } else {
        balEl.style.color = 'var(--danger, #ef4444)';
    }
}

// Fetch slots whenever Ground or Date changes
function loadGroundSlots() {
    var gId = document.getElementById('wGroundSelect').value;
    var dateVal = document.getElementById('wBookingDate').value;
    if (!gId || !dateVal) return;

    var container = document.getElementById('slotsContainer');
    container.style.opacity = '0.5';

    fetch('<?php echo base_url("admin/walkin"); ?>?ajax_slots=1&ground_id=' + encodeURIComponent(gId) + '&date=' + encodeURIComponent(dateVal))
        .then(function(res) { return res.json(); })
        .then(function(data) {
            container.style.opacity = '1';
            if (!data || !data.ok) return;

            currentHourly = data.hourly_price;
            currentOpen = data.open_time || currentOpen;
            currentClose = data.close_time || currentClose;
            document.getElementById('sumHourlyRate').textContent = 'Rs ' + Math.round(currentHourly).toLocaleString() + '/hr';

            container.innerHTML = '';
            if (!data.slots || data.slots.length === 0) {
                container.innerHTML = '<div style="grid-column:1/-1; text-align:center; padding:16px; color:var(--muted); font-size:0.85rem;">No configured slots for this court.</div>';
                return;
            }

            data.slots.forEach(function(s) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'walkin-slot-btn' + (s.is_taken ? ' is-taken' : '');
                btn.setAttribute('data-start', s.start);
                btn.setAttribute('data-end', s.end);
                if (s.is_taken) {
                    btn.disabled = true;
                    btn.title = 'Booked (' + s.ref + ')';
                } else {
                    btn.title = 'Click to select ' + s.label;
                    btn.onclick = function() { selectSlot(s.start, s.end, btn); };
                }
                btn.innerHTML = '<span class="walkin-slot-time">' + s.start + '</span>' +
                                '<span class="walkin-slot-status">' + (s.is_taken ? 'Booked' : 'Available') + '</span>';
                container.appendChild(btn);
            });

            recalculatePrice();
        })
        .catch(function() {
            container.style.opacity = '1';
        });
}

document.getElementById('wGroundSelect').addEventListener('change', loadGroundSlots);
document.getElementById('wBookingDate').addEventListener('change', loadGroundSlots);

// ----- Inline validation + double-submit protection ------------------------
// Same message style as the server-rendered .field-error paragraphs.
function setWalkinFieldError(inputId, msg) {
    var input = document.getElementById(inputId);
    if (!input) { return; }
    var group = input.closest('.form-group');
    if (!group) { return; }
    var existing = group.querySelector('p.field-error');
    if (msg) {
        group.classList.add('has-error');
        if (!existing) {
            existing = document.createElement('p');
            existing.className = 'field-error';
            group.appendChild(existing);
        }
        existing.textContent = msg;
    } else {
        group.classList.remove('has-error');
        if (existing) { existing.remove(); }
    }
}

// Client-side mirror of the server rules: end > start, at least 15 minutes,
// and end within the court's closing time (open/close come from the same data
// the slot grid renders).
function validateWalkinTimes() {
    var startEl = document.getElementById('wStartTime');
    var endEl = document.getElementById('wEndTime');
    var start = startEl.value;
    var end = endEl.value;
    var firstBad = null;

    setWalkinFieldError('wStartTime', null);
    setWalkinFieldError('wEndTime', null);

    if (!start || !end) {
        var missingEl = start ? endEl : startEl;
        setWalkinFieldError(missingEl.id, 'Please select valid start and end times.');
        firstBad = missingEl;
    } else if (end <= start) {
        setWalkinFieldError('wEndTime', 'End time must be strictly after start time.');
        firstBad = endEl;
    } else if (calcDurationHours() < 0.25) {
        setWalkinFieldError('wEndTime', 'Reservation must be at least 15 minutes.');
        firstBad = endEl;
    } else if (currentClose && end > currentClose) {
        setWalkinFieldError('wEndTime', 'End time must be within court hours (closes at ' + currentClose + ').');
        firstBad = endEl;
    }

    if (firstBad) {
        firstBad.focus();
        return false;
    }
    return true;
}

var walkinForm = document.getElementById('walkinForm');
walkinForm.addEventListener('submit', function (e) {
    if (!validateWalkinTimes()) {
        e.preventDefault();
        return;
    }
    // Never cancel the submission — just switch off every submitter so a
    // double click (or the sidebar button racing the main one) cannot post
    // the same booking twice.
    var form = this;
    setTimeout(function () {
        form.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = true; });
    }, 0);
});

// The main submit button carries data-confirm, and the confirm modal submits
// the form natively (no submit event fires) — validate at click time instead.
document.addEventListener('click', function (e) {
    var btn = e.target.closest ? e.target.closest('#walkinForm button[type="submit"][data-confirm]') : null;
    if (btn && !validateWalkinTimes()) {
        e.preventDefault();
        e.stopPropagation();
    }
}, true);

// After the confirm modal accepts, harden the in-flight submission: flip the
// double-submit flag core.js checks and lock every submitter. Cancelling the
// modal must leave the form untouched, so this only reacts to the OK button.
document.addEventListener('click', function (e) {
    if (e.target.closest && e.target.closest('[data-modal-ok]')) {
        setTimeout(function () {
            walkinForm.dataset.busy = '1';
            walkinForm.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = true; });
        }, 0);
    }
}, true);

// ----- Existing-player lookup (phone or name) ------------------------------
var custLookupList = document.getElementById('custLookupList');
var custLookupTimer = null;

function hideCustLookup() {
    if (custLookupList) {
        custLookupList.hidden = true;
        custLookupList.innerHTML = '';
    }
}

function onCustLookupInput() {
    var q = this.value.trim();
    clearTimeout(custLookupTimer);
    if (q.length < 4 || isMaintenanceMode) {
        hideCustLookup();
        return;
    }
    custLookupTimer = setTimeout(function () {
        fetch('<?php echo base_url('admin/walkin'); ?>?ajax_customer=1&q=' + encodeURIComponent(q))
            .then(function (res) { return res.json(); })
            .then(function (rows) {
                if (!custLookupList) { return; }
                custLookupList.innerHTML = '';
                if (!rows || !rows.length) {
                    custLookupList.hidden = true;
                    return;
                }
                rows.forEach(function (r) {
                    var btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'cust-lookup-item';
                    var strong = document.createElement('strong');
                    strong.textContent = r.name || '';
                    var meta = document.createElement('span');
                    meta.textContent = (r.phone || '') + (r.email ? ' \u00b7 ' + r.email : '');
                    btn.appendChild(strong);
                    btn.appendChild(meta);
                    btn.addEventListener('mousedown', function (ev) {
                        // mousedown (not click) so a blur that hides the list
                        // can never eat the selection.
                        ev.preventDefault();
                        document.getElementById('wCustName').value = r.name || '';
                        document.getElementById('wCustPhone').value = r.phone || '';
                        document.getElementById('wCustEmail').value = r.email || '';
                        hideCustLookup();
                    });
                    custLookupList.appendChild(btn);
                });
                custLookupList.hidden = false;
            })
            .catch(function () { hideCustLookup(); });
    }, 300);
}

document.getElementById('wCustPhone').addEventListener('input', onCustLookupInput);
document.getElementById('wCustName').addEventListener('input', onCustLookupInput);

document.addEventListener('DOMContentLoaded', function() {
    // Apply the booking type the page rendered with, not just on radio change:
    // after a failed maintenance POST the sections/money rows must match the
    // checked card right away.
    updateBookingType(isMaintenanceMode ? 'maintenance' : 'walkin');
    updateBalanceDue();
});
</script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
