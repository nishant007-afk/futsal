<?php
require_once __DIR__ . '/../config/db.php';
require_manager();

$subStatus = subscription_status((int)$_SESSION['user_id']);

// Load manager's grounds
$myGrounds = $conn->query(
    'SELECT id, name, location, price_per_hour, discount_price, price_weekend, open_time, close_time, slot_interval 
     FROM grounds 
     WHERE manager_id = ' . (int)$_SESSION['user_id'] . ' AND is_active = 1
     ORDER BY name'
)->fetch_all(MYSQLI_ASSOC);

if (empty($myGrounds)) {
    $myGrounds = $conn->query(
        'SELECT id, name, location, price_per_hour, discount_price, price_weekend, open_time, close_time, slot_interval 
         FROM grounds 
         WHERE manager_id = ' . (int)$_SESSION['user_id'] . '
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
    foreach ($myGrounds as $mg) {
        if ((int)$mg['id'] === $gId) {
            $validGround = $mg;
            break;
        }
    }
    if (!$validGround && !empty($myGrounds)) {
        $validGround = $myGrounds[0];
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

// -------------------------------------------------------------
// AJAX Endpoint: existing-player lookup by phone or name (JSON)
// Lets the manager pick a returning customer instead of creating
// a fresh guest account on every walk-in.
// -------------------------------------------------------------
if (isset($_GET['ajax_customer'])) {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q) > 60) { $q = mb_substr($q, 0, 60); }
    if ($q === '') {
        echo json_encode(['ok' => true, 'results' => []]);
        exit;
    }
    $like = '%' . $q . '%';
    $cStmt = $conn->prepare(
        'SELECT id, name, email, phone FROM users
         WHERE role = "user" AND (phone LIKE ? OR name LIKE ?)
         ORDER BY name ASC LIMIT 5'
    );
    $cStmt->bind_param('ss', $like, $like);
    $cStmt->execute();
    $matches = $cStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    foreach ($matches as $i => $m) {
        $matches[$i] = [
            'id' => (int)$m['id'],
            'name' => $m['name'],
            'email' => $m['email'],
            'phone' => (string)($m['phone'] ?? ''),
        ];
    }
    echo json_encode(['ok' => true, 'results' => $matches]);
    exit;
}

// -------------------------------------------------------------
// AJAX Endpoint: validate one of THIS manager's promo codes for
// the live summary (the POST handler re-validates authoritatively).
// validate_promo_code() already scopes the code to the court's
// manager, so only the manager's own codes can ever match here.
// -------------------------------------------------------------
if (isset($_GET['ajax_promo'])) {
    header('Content-Type: application/json; charset=utf-8');
    $pgGround = (int)($_GET['ground_id'] ?? 0);
    $pgCode = strtoupper(trim((string)($_GET['code'] ?? '')));
    $pgTotal = (float)($_GET['total'] ?? 0);
    $pgOwned = false;
    foreach ($myGrounds as $mg) {
        if ((int)$mg['id'] === $pgGround) { $pgOwned = true; break; }
    }
    if ($pgCode === '' || !$pgOwned || $pgTotal <= 0) {
        echo json_encode(['ok' => false, 'error' => 'Enter a promo code, then pick a court and time first.']);
        exit;
    }
    $pgRes = validate_promo_code($pgCode, $pgTotal, $pgGround, null);
    if (isset($pgRes['error'])) {
        echo json_encode(['ok' => false, 'error' => $pgRes['error']]);
        exit;
    }
    echo json_encode([
        'ok' => true,
        'code' => (string)$pgRes['promo']['code'],
        'discount_type' => (string)$pgRes['promo']['discount_type'],
        'discount_value' => (float)$pgRes['promo']['discount_value'],
        'discount' => (float)$pgRes['discount'],
    ]);
    exit;
}

$errors = [];
$old = $_POST;

// -------------------------------------------------------------
// POST Handler: Create Walk-in / Hold Reservation
// -------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_walkin'])) {
    verify_csrf();

    if (!$subStatus['active']) {
        set_flash_error(
            'Cannot create walk-in bookings.',
            'Your monthly subscription is ' . strtolower($subStatus['label']) . '.',
            'Renew your subscription first to create reservations and manage your courts.',
            'manager/subscription'
        );
        redirect('manager/subscription');
    }

    $ground_id = (int)($_POST['ground_id'] ?? 0);
    $booking_date = trim($_POST['booking_date'] ?? '');
    $start_time = trim($_POST['start_time'] ?? '');
    $end_time = trim($_POST['end_time'] ?? '');
    $booking_type = trim($_POST['booking_type'] ?? 'walkin');
    $is_maintenance = ($booking_type === 'maintenance');
    $maintenance_reason = trim($_POST['maintenance_reason'] ?? 'Court Maintenance / Reserved');
    $customer_name = trim($_POST['customer_name'] ?? '');
    $customer_phone = trim($_POST['customer_phone'] ?? '');
    $customer_email = trim($_POST['customer_email'] ?? '');
    $payment_status = trim($_POST['payment_status'] ?? 'paid');
    $payment_method = trim($_POST['payment_method'] ?? 'at_court');
    $amount_paid_input = trim($_POST['amount_paid'] ?? '');
    $promo_input = strtoupper(trim((string)($_POST['promo_code'] ?? '')));
    if (mb_strlen($promo_input) > 40) { $promo_input = mb_substr($promo_input, 0, 40); }
    $promo_discount = 0.00;
    $promo_stored_code = null;
    $promo_stored_id = null;

    if (!in_array($payment_status, ['paid', 'unpaid', 'partial'], true)) {
        $payment_status = 'paid';
    }
    if (!in_array($payment_method, ['at_court', 'qr'], true)) {
        $payment_method = 'at_court';
    }

    // Format times HH:MM -> HH:MM:00
    if (preg_match('/^\d{2}:\d{2}$/', $start_time)) { $start_time .= ':00'; }
    if (preg_match('/^\d{2}:\d{2}$/', $end_time)) { $end_time .= ':00'; }

    // Ownership check
    $chkGround = $conn->prepare('SELECT id, name, price_per_hour, open_time, close_time, slot_interval FROM grounds WHERE id = ? AND manager_id = ?');
    $chkGround->bind_param('ii', $ground_id, $_SESSION['user_id']);
    $chkGround->execute();
    $groundRow = $chkGround->get_result()->fetch_assoc();

    if (!$groundRow) {
        $errors['ground_id'] = 'Please select a valid court.';
    }
    if (!valid_booking_date($booking_date)) {
        $errors['booking_date'] = 'Please select a valid booking date.';
    } elseif ($booking_date < date('Y-m-d')) {
        $errors['booking_date'] = 'Booking date cannot be in the past.';
    }

    if (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $start_time)) {
        $errors['start_time'] = 'Please specify a valid start time.';
    }
    if (!preg_match('/^\d{2}:\d{2}:\d{2}$/', $end_time)) {
        $errors['end_time'] = 'Please specify a valid end time.';
    }
    if (!isset($errors['start_time']) && !isset($errors['end_time'])) {
        if ($end_time <= $start_time) {
            $errors['end_time'] = 'End time must be after start time.';
        }
    }

    if (!$is_maintenance) {
        if ($customer_name === '') {
            $errors['customer_name'] = 'Customer or team name is required for walk-in bookings.';
        } elseif (mb_strlen($customer_name) > 100) {
            $errors['customer_name'] = 'Customer name must be 100 characters or fewer.';
        }
        if (mb_strlen($customer_phone) > 20) {
            $errors['customer_phone'] = 'Phone number must be 20 characters or fewer.';
        }
        if (mb_strlen($customer_email) > 150) {
            $errors['customer_email'] = 'Email address must be 150 characters or fewer.';
        }
        if ($customer_email !== '' && !filter_var($customer_email, FILTER_VALIDATE_EMAIL)) {
            $errors['customer_email'] = 'Enter a valid email address or leave it blank.';
        }
    }

    // Serialize this court/day with player bookings and other desk entries.
    // The overlap SELECT and the INSERT below must not run concurrently for
    // the same court, otherwise two different start times can both land.
    if (empty($errors)) {
        if (!acquire_booking_lock((int)$ground_id, (string)$booking_date)) {
            $errors['general'] = 'That slot is busy right now. Please try again in a moment.';
        }
    }

    // Check slot collision
    if (empty($errors)) {
        $colCheck = $conn->prepare(
            'SELECT id, booking_ref, start_time, end_time 
             FROM bookings 
             WHERE ground_id = ? AND booking_date = ? AND status != "cancelled" 
               AND start_time < ? AND end_time > ?'
        );
        $colCheck->bind_param('isss', $ground_id, $booking_date, $end_time, $start_time);
        $colCheck->execute();
        $collision = $colCheck->get_result()->fetch_assoc();
        if ($collision) {
            $cStart = substr($collision['start_time'], 0, 5);
            $cEnd = substr($collision['end_time'], 0, 5);
            $errors['general'] = "Time slot overlaps with existing booking ({$collision['booking_ref']}: {$cStart} - {$cEnd}). Please pick a different time.";
        }
    }

    if (empty($errors)) {
        // Calculate price
        $total_price = 0.00;
        if (!$is_maintenance) {
            $hourly = ground_price_for_date($ground_id, (float)$groundRow['price_per_hour'], $booking_date);
            $durHrs = max(0.25, (strtotime($end_time) - strtotime($start_time)) / 3600);
            $total_price = round($hourly * $durHrs, 2);

            // Promo: same rules as the player-side flow (validate_promo_code()
            // only accepts THIS manager's own codes for this court). The discount
            // is stored separately so total_price remains the gross amount.
            if ($promo_input !== '') {
                $promoRes = validate_promo_code($promo_input, $total_price, $ground_id, null);
                if (isset($promoRes['error'])) {
                    $errors['promo_code'] = $promoRes['error'];
                } else {
                    $promo_discount = min(round((float)$promoRes['discount'], 2), $total_price);
                    $promo_stored_code = (string)$promoRes['promo']['code'];
                    $promo_stored_id = (int)$promoRes['promo']['id'];
                    // Reserve the redemption before the booking row exists. If the
                    // insert fails it is released again below.
                    if (!increment_promo_usage($promo_stored_id)) {
                        // Lost the race for the last redemption: record the walk-in
                        // without the discount rather than failing the whole booking.
                        $promo_discount = 0.00;
                        $promo_stored_code = null;
                        $promo_stored_id = null;
                    }
                }
            }
        }

        $net_total = round(max(0, $total_price - $promo_discount), 2);

        if ($is_maintenance) {
            $amount_paid = 0.00;
            $payment_type = null;
            $payment_status = 'unpaid';
            $payMethod = 'online';
            $paidAt = null;
        } else {
            $payMethod = $payment_method;
            if ($payment_status === 'paid') {
                $amount_paid = $net_total;
                $payment_type = 'full';
                $paidAt = date('Y-m-d H:i:s');
            } elseif ($payment_status === 'unpaid') {
                $amount_paid = 0.00;
                $payment_type = null;
                $paidAt = null;
            } else {
                $amount_paid = is_numeric($amount_paid_input) ? round((float)$amount_paid_input, 2) : 0.00;
                $amount_paid = max(0.00, min($amount_paid, $net_total));
                $payment_type = 'advance';
                $paidAt = ($amount_paid > 0) ? date('Y-m-d H:i:s') : null;
            }
        }

        // Player resolution / guest creation
        $target_user_id = (int)$_SESSION['user_id'];
        $emailRecipient = null;
        if (!$is_maintenance) {
            if ($customer_email !== '') {
                $uStmt = $conn->prepare('SELECT id, name, email FROM users WHERE email = ?');
                $uStmt->bind_param('s', $customer_email);
                $uStmt->execute();
                $found = $uStmt->get_result()->fetch_assoc();
                if ($found) {
                    $target_user_id = (int)$found['id'];
                    $emailRecipient = $found;
                }
            }

            if ($target_user_id === (int)$_SESSION['user_id'] && $customer_email === '' && $customer_phone !== '') {
                // Returning walk-in with no email typed: an EXACT phone match reuses
                // that player's account instead of creating a duplicate guest per visit.
                $phFind = $conn->prepare('SELECT id, name, email FROM users WHERE phone = ? AND role = "user" LIMIT 1');
                $phFind->bind_param('s', $customer_phone);
                $phFind->execute();
                $phoneMatch = $phFind->get_result()->fetch_assoc();
                if ($phoneMatch) {
                    $target_user_id = (int)$phoneMatch['id'];
                    $emailRecipient = $phoneMatch;
                }
            }

            if ($target_user_id === (int)$_SESSION['user_id']) {
                $phoneClean = preg_replace('/[^0-9]/', '', $customer_phone);
                $guestEmail = ($customer_email !== '') ? $customer_email : ('walkin_' . ($phoneClean !== '' ? $phoneClean : bin2hex(random_bytes(3))) . '@atcourt.local');
                $userFind = $conn->prepare('SELECT id, name, email FROM users WHERE email = ?');
                $userFind->bind_param('s', $guestEmail);
                $userFind->execute();
                $foundUser = $userFind->get_result()->fetch_assoc();
                if ($foundUser) {
                    $target_user_id = (int)$foundUser['id'];
                    $emailRecipient = $foundUser;
                } else {
                    $guestPass = password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
                    // users.role is enum('admin','manager','user') — 'player' would be
                    // rejected under STRICT_TRANS_TABLES and fail the whole booking.
                    // users has no is_active column (only grounds do), so it must not
                    // appear in the column list or prepare() fails and the booking 500s.
                    $rolePlayer = 'user';
                    $insU = $conn->prepare('INSERT INTO users (name, email, password, phone, role, email_verified, created_at) VALUES (?, ?, ?, ?, ?, 1, NOW())');
                    $insU->bind_param('sssss', $customer_name, $guestEmail, $guestPass, $customer_phone, $rolePlayer);
                    if ($insU->execute()) {
                        $target_user_id = (int)$conn->insert_id;
                        $emailRecipient = ['id' => $target_user_id, 'name' => $customer_name, 'email' => $guestEmail];
                    }
                }
            }
        }

        $refPrefix = $is_maintenance ? 'MAINT-' : 'WALK-';
        $booking_ref = $refPrefix . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        $public_token = bin2hex(random_bytes(16));

        $insB = $conn->prepare(
            'INSERT INTO bookings (booking_ref, public_token, user_id, ground_id, booking_date, start_time, end_time, total_price, discount, promo_code, promo_id, amount_paid, payment_status, payment_type, payment_method, paid_at, status, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "confirmed", NOW())'
        );
        // booking_ref s, public_token s, user i, ground i, date s, start s, end s,
        // total d, discount d, promo_code s, promo_id i, amount d, pay_status s,
        // pay_type s, pay_method s, paid_at s — exactly 16 for 16 variables.
        $insB->bind_param('ssiisssddsidssss', $booking_ref, $public_token, $target_user_id, $ground_id, $booking_date, $start_time, $end_time, $total_price, $promo_discount, $promo_stored_code, $promo_stored_id, $amount_paid, $payment_status, $payment_type, $payMethod, $paidAt);

        if ($insB->execute()) {
            if ($emailRecipient && !str_ends_with($emailRecipient['email'], '@atcourt.local')) {
                send_booking_email(
                    $emailRecipient['email'],
                    'Walk-in booking confirmed at ' . $groundRow['name'],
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
                : "Walk-in booking {$booking_ref} confirmed successfully.";
            if ($promo_stored_code !== null) {
                $successMsg .= ' Promo ' . $promo_stored_code . ' applied (-Rs ' . number_format($promo_discount, 2) . ').';
            }
            set_flash('success', $successMsg);
            release_booking_lock((int)$ground_id, (string)$booking_date);
            redirect('manager/bookings');
        } else {
            if ($promo_stored_id !== null && (int)$promo_stored_id > 0) {
                decrement_promo_usage((int)$promo_stored_id);
            }
            release_booking_lock((int)$ground_id, (string)$booking_date);
            $errors['general'] = 'Failed to create booking. A database error occurred.';
        }
    }
}

// Initial values
$selectedGroundId = (int)($old['ground_id'] ?? ($_GET['ground_id'] ?? ($myGrounds[0]['id'] ?? 0)));
$selectedDate = trim($old['booking_date'] ?? ($_GET['date'] ?? date('Y-m-d')));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date('Y-m-d');
}

$initialGround = null;
foreach ($myGrounds as $mg) {
    if ((int)$mg['id'] === $selectedGroundId) {
        $initialGround = $mg;
        break;
    }
}
if (!$initialGround && !empty($myGrounds)) {
    $initialGround = $myGrounds[0];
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

// Recent Walk-in / Maintenance bookings for manager
$recentWalkins = $conn->query(
    'SELECT b.id, b.booking_ref, b.booking_date, b.start_time, b.end_time, b.total_price, b.amount_paid, b.payment_status, b.status,
            g.name AS ground_name, u.name AS user_name, u.phone AS user_phone
     FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     JOIN users u ON u.id = b.user_id
     WHERE g.manager_id = ' . (int)$_SESSION['user_id'] . ' 
       AND (b.booking_ref LIKE "WALK-%" OR b.booking_ref LIKE "MAINT-%")
       AND b.booking_date >= CURDATE()
     ORDER BY b.booking_date ASC, b.start_time ASC
     LIMIT 8'
)->fetch_all(MYSQLI_ASSOC);

$page_title = 'New walk-in booking';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head dash-page-head">
    <div class="title-back-row">
        <a href="<?php echo base_url('manager/bookings'); ?>" class="page-back-arrow" data-back aria-label="Back to bookings"><i class="fa-solid fa-arrow-left"></i></a>
        <h1 class="page-title">New walk-in booking</h1>
    </div>
    <div class="actions">
        <a href="<?php echo base_url('manager/bookings'); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-calendar-check"></i> View bookings</a>
    </div>
</div>

<?php if (!$subStatus['active']): ?>
    <div class="notice-alert reveal" role="status" style="margin-bottom: 20px;">
        <i class="fa-solid fa-triangle-exclamation notice-alert-icon" aria-hidden="true"></i>
        <div class="notice-alert-body">
            <strong>Subscription required:</strong> Courts and walk-in bookings are paused until activated.
        </div>
        <a href="<?php echo base_url('manager/subscription'); ?>" class="btn btn-primary btn-sm notice-alert-cta">Pay subscription</a>
    </div>
<?php endif; ?>

<?php if (!empty($errors['general'])): ?>
    <div class="toast toast-danger toast-inline reveal" style="margin-bottom: 20px;" role="alert">
        <div class="toast-content">
            <div class="toast-msg"><i class="fa-solid fa-circle-exclamation" style="margin-right:8px;"></i><?php echo e($errors['general']); ?></div>
        </div>
    </div>
<?php endif; ?>

<?php if (empty($myGrounds)): ?>
    <div class="empty reveal" style="margin-top: 8px;">
        <span class="big"><i class="fa-solid fa-store"></i></span>
        <h3>Add a court first</h3>
        <p>You need at least one court before you can create walk-in bookings or holds.</p>
        <a href="<?php echo base_url('manager/grounds?add=1'); ?>" class="btn btn-primary btn-sm" style="margin-top:12px;"><i class="fa-solid fa-plus"></i> Add a court</a>
    </div>
<?php else: ?>
<div class="walkin-layout">
    <!-- Main Booking Form Card -->
    <div class="form-card md flat" style="max-width:none; padding:26px; border:1px solid var(--line); border-radius:var(--r-lg); background:var(--bg);">
        <form method="post" action="<?php echo base_url('manager/walkin'); ?>" id="walkinForm" novalidate>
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
                        <?php foreach ($myGrounds as $mg): ?>
                            <option value="<?php echo (int)$mg['id']; ?>" <?php echo $selectedGroundId === (int)$mg['id'] ? 'selected' : ''; ?> data-price="<?php echo (float)$mg['price_per_hour']; ?>" data-name="<?php echo e($mg['name']); ?>">
                                <?php echo e($mg['name']); ?> (Rs <?php echo number_format((float)$mg['price_per_hour'], 0); ?>/hr)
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
                <div class="walkin-slot-grid" id="slotsContainer" data-open="<?php echo e(substr($initialGround['open_time'] ?? '06:00', 0, 5)); ?>" data-close="<?php echo e(substr($initialGround['close_time'] ?? '23:00', 0, 5)); ?>">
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
                            ?>
                            <button type="button" 
                                    class="walkin-slot-btn <?php echo $isTaken ? 'is-taken' : ''; ?>"
                                    data-start="<?php echo substr($isl['start'], 0, 5); ?>"
                                    data-end="<?php echo substr($isl['end'], 0, 5); ?>"
                                    <?php echo $isTaken ? 'disabled' : ''; ?>
                                    title="<?php echo $isTaken ? 'Booked (' . $takenRef . ')' : 'Click to select ' . $isl['label']; ?>"
                                    onclick="selectSlot('<?php echo substr($isl['start'], 0, 5); ?>', '<?php echo substr($isl['end'], 0, 5); ?>', this);">
                                <span class="walkin-slot-time"><?php echo substr($isl['start'], 0, 5); ?></span>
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

                    <div class="form-group<?php echo isset($errors['customer_phone']) ? ' has-error' : ''; ?>">
                        <div class="input-group floating">
                            <input type="tel" id="wCustPhone" name="customer_phone" value="<?php echo e($old['customer_phone'] ?? ''); ?>" placeholder=" " autocomplete="off">
                            <label for="wCustPhone">Phone Number</label>
                        </div>
                        <?php if (isset($errors['customer_phone'])): ?><p class="field-error"><?php echo e($errors['customer_phone']); ?></p><?php endif; ?>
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

                <div class="form-group<?php echo isset($errors['promo_code']) ? ' has-error' : ''; ?>" style="margin-bottom:14px;">
                    <label for="wPromoCode" style="font-size:0.85rem; font-weight:700; margin-bottom:6px; display:block;">Promo Code <span class="muted" style="font-weight:400;">(optional &mdash; your own codes)</span></label>
                    <div style="display:flex; gap:8px;">
                        <input type="text" id="wPromoCode" name="promo_code" value="<?php echo e($old['promo_code'] ?? ''); ?>" placeholder="e.g. DASH10" maxlength="40" autocomplete="off" autocapitalize="characters" spellcheck="false" class="input" style="flex:1; min-width:0; height:44px; border-radius:var(--r); border:1px solid var(--line); padding:0 12px; background:var(--bg-soft); font-weight:700; text-transform:uppercase;">
                        <button type="button" class="btn btn-outline" id="wPromoApply" style="height:44px;"><i class="fa-solid fa-tags"></i> Apply</button>
                    </div>
                    <p class="field-error" id="wPromoError" role="alert"<?php echo isset($errors['promo_code']) ? '' : ' hidden'; ?> style="margin:6px 0 0;"><i class="fa-solid fa-circle-exclamation"></i><span><?php echo e($errors['promo_code'] ?? ''); ?></span></p>
                </div>
            </div>

            <!-- SECTION Maintenance Note -->
            <div id="sectionMaintenance" style="display:none;">
                <div class="walkin-section-title" style="margin:0 0 10px;">
                    <i class="fa-solid fa-wrench" style="color:var(--brand);"></i> 2. Hold Purpose & Maintenance Note
                </div>
                <div class="form-group" style="margin-bottom:14px;">
                    <div class="input-group floating">
                        <input type="text" id="wMaintReason" name="maintenance_reason" value="<?php echo e($old['maintenance_reason'] ?? 'Court Maintenance / Turf Upkeep'); ?>" placeholder=" " autocomplete="off">
                        <label for="wMaintReason">Reason for Hold / Block</label>
                    </div>
                </div>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:12px; margin-top:14px;">
                <a href="<?php echo base_url('manager/bookings'); ?>" class="btn btn-outline">Cancel</a>
                <button type="submit" id="walkinSubmitBtn" class="btn btn-primary" style="padding:10px 24px;"
                        data-confirm="Create this walk-in booking? The player gets a confirmation email."
                        data-confirm-title="Create walk-in booking?"><i class="fa-solid fa-check"></i> Confirm Reservation</button>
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

            <div class="walkin-summary-row" id="sumDiscountRow" hidden>
                <span class="muted">Promo <span id="sumPromoCode"></span></span>
                <span id="sumDiscount" style="font-weight:700; color:var(--brand-700);">&minus; Rs 0</span>
            </div>

            <div class="walkin-summary-row total-row">
                <span>Total Amount</span>
                <span id="sumTotal" style="color:var(--brand);">Rs 0</span>
            </div>

            <div class="walkin-summary-row">
                <span class="muted">Paid Now</span>
                <span id="sumPaid" style="font-weight:700; color:var(--ink);">Rs 0</span>
            </div>

            <div class="walkin-summary-row" id="sumBalanceRow">
                <span class="muted">Balance Due</span>
                <strong id="sumBalance">Rs 0</strong>
            </div>

            <div style="margin-top:20px;">
                <!-- Routes through the main submit button so the same confirmation
                     prompt and the same submit lock apply to both entry points. -->
                <button type="button" class="btn btn-primary btn-block" onclick="document.getElementById('walkinSubmitBtn').click();" style="width:100%; height:46px; font-weight:700;">
                    <i class="fa-solid fa-check"></i> Complete Reservation
                </button>
            </div>
        </div>

        <!-- Quick Help Card -->
        <div style="margin-top:20px; padding:18px; background:var(--bg-soft); border:1px solid var(--line); border-radius:var(--r); font-size:0.82rem; color:var(--muted); line-height:1.6;">
            <strong style="color:var(--ink); display:block; margin-bottom:6px;"><i class="fa-solid fa-circle-info" style="color:var(--brand); margin-right:4px;"></i> Walk-in Guidelines</strong>
            Walk-in bookings instantly hold the court and lock the schedule across GoalSpace to avoid duplicate reservations. Walk-ins generate a <strong>WALK-</strong> receipt code and appear on your daily register.
        </div>
    </div>
</div>
<?php endif; ?>

<?php if (!empty($myGrounds)): ?>
<!-- Recent Walk-ins and Reserved Slots on Manager Grounds -->
<div class="walkin-recent-card reveal">
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
        <h3 style="margin:0; font-size:1.05rem; font-weight:700;"><i class="fa-solid fa-list-check" style="color:var(--brand); margin-right:8px;"></i>Upcoming Walk-ins &amp; Blocked Slots</h3>
        <a href="<?php echo base_url('manager/bookings'); ?>" class="btn btn-ghost btn-sm">View all <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
    </div>
    <?php if (empty($recentWalkins)): ?>
        <?php empty_state(
            'fa-regular fa-calendar-check',
            'No upcoming walk-ins or holds',
            'Walk-in bookings and maintenance holds you create appear here for today and the days ahead.'
        ); ?>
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
                                    <a href="<?php echo base_url('manager/bookings?search=' . urlencode($rw['booking_ref'])); ?>" class="btn btn-outline btn-sm mbt-detail-btn" title="View details"><span class="mbt-detail-text">View details</span> <i class="fa-solid fa-arrow-right"></i></a>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<style>
/* Walk-in form controls: clear focus states and consistent feel */
#walkinForm .input:focus,
#walkinForm select.input:focus,
#walkinForm input[type="date"].input:focus,
#walkinForm input[type="time"].input:focus,
#walkinForm input[type="number"].input:focus,
#walkinForm input[type="text"].input:focus {
    border-color: var(--brand) !important;
    outline: none;
    box-shadow: 0 0 0 3px color-mix(in srgb, var(--brand) 16%, transparent);
}
#walkinForm .walkin-section-title {
    font-size: 0.9375rem;
    font-weight: 600;
    color: var(--ink);
    margin: 20px 0 12px;
    display: flex;
    align-items: center;
    gap: 8px;
}
#walkinForm .walkin-section-title i { color: var(--ink-3); font-size: 0.875em; }
/* Returning-player suggestions rendered under the phone field */
.walkin-matches {
    grid-column: 1 / -1;
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin: 4px 0 10px;
    padding: 8px;
    border: 1px solid var(--line);
    border-radius: var(--r);
    background: var(--bg);
}
.walkin-matches[hidden] {
    display: none;
}
.walkin-match {
    display: flex;
    align-items: center;
    gap: 8px;
    text-align: left;
    padding: 8px 10px;
    border: 1px solid var(--line);
    border-radius: var(--r-sm);
    background: var(--bg-soft);
    font: inherit;
    font-size: 0.85rem;
    color: var(--ink);
    cursor: pointer;
}
.walkin-match:hover {
    border-color: var(--brand);
    color: var(--brand-700);
}
html[data-theme="dark"] .walkin-match {
    background: var(--bg-soft);
    border-color: rgba(255, 255, 255, 0.1);
    color: #f0fdf4;
}
html[data-theme="dark"] .walkin-match:hover {
    background: var(--bg-tint);
    border-color: #10b981;
    color: #34d399;
}
html[data-theme="dark"] .walkin-match strong {
    color: #f0fdf4;
}
html[data-theme="dark"] .walkin-match .muted {
    color: #94a3b8;
}
</style>

<script>
var currentHourly = <?php echo (float)$initialHourly; ?>;
var isMaintenanceMode = <?php echo ($old['booking_type'] ?? 'walkin') === 'maintenance' ? 'true' : 'false'; ?>;
var appliedPromo = null; // { code, discount_type, discount_value } once Apply succeeds

// --- Shared time/money helpers (mirror the PHP exactly) ------------------
function timeToMin(hhmm) {
    var p = (hhmm || '').split(':');
    if (p.length < 2 || isNaN(parseInt(p[0], 10))) return null;
    return parseInt(p[0], 10) * 60 + parseInt(p[1], 10);
}
function fmtMoney(n) {
    return 'Rs ' + Number(n).toLocaleString('en-US', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
}
// PHP: round($hourly * max(0.25, hours), 2); zero when no times picked or maintenance.
function calcGrossTotal() {
    if (isMaintenanceMode) return 0;
    var sMin = timeToMin(document.getElementById('wStartTime').value);
    var eMin = timeToMin(document.getElementById('wEndTime').value);
    if (sMin === null || eMin === null || eMin <= sMin) return 0;
    var durHours = Math.max(0.25, (eMin - sMin) / 60);
    return Math.round(currentHourly * durHours * 100) / 100;
}
// Mirrors validate_promo_code()'s discount maths for the live preview.
function promoDiscountFor(gross) {
    if (!appliedPromo || gross <= 0) return 0;
    var d = appliedPromo.discount_type === 'percent'
        ? gross * appliedPromo.discount_value / 100
        : Math.min(appliedPromo.discount_value, gross);
    return Math.round(Math.min(d, gross) * 100) / 100;
}
function calcNetTotal() {
    return Math.max(0, Math.round((calcGrossTotal() - promoDiscountFor(calcGrossTotal())) * 100) / 100);
}

function updateBookingType(type) {
    isMaintenanceMode = (type === 'maintenance');
    document.getElementById('cardTypeWalkin').classList.toggle('is-active', !isMaintenanceMode);
    document.getElementById('cardTypeMaint').classList.toggle('is-active', isMaintenanceMode);
    document.getElementById('sectionCustomer').style.display = isMaintenanceMode ? 'none' : 'block';
    document.getElementById('sectionMaintenance').style.display = isMaintenanceMode ? 'block' : 'none';
    // The confirm copy must match the mode: only walk-ins email the player.
    var submitBtn = document.getElementById('walkinSubmitBtn');
    if (submitBtn) {
        submitBtn.setAttribute('data-confirm', isMaintenanceMode
            ? 'Reserve this slot for maintenance? Players cannot book it, and no confirmation email is sent.'
            : 'Create this walk-in booking? The player gets a confirmation email.');
    }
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

function renderDiscountRow(gross) {
    var row = document.getElementById('sumDiscountRow');
    if (!row) return;
    var discount = promoDiscountFor(gross);
    if (appliedPromo && discount > 0 && !isMaintenanceMode) {
        row.hidden = false;
        document.getElementById('sumPromoCode').textContent = '(' + appliedPromo.code + ')';
        document.getElementById('sumDiscount').textContent = '- ' + fmtMoney(discount);
    } else {
        row.hidden = true;
    }
}

function recalculatePrice() {
    clearTimeError();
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
        document.getElementById('sumTotal').textContent = fmtMoney(0);
        renderDiscountRow(0);
        updateBalanceDue();
        return;
    }

    document.getElementById('sumTimeSlot').textContent = start + ' - ' + end;

    var sMin = timeToMin(start);
    var eMin = timeToMin(end);
    var durHours = (sMin !== null && eMin !== null) ? Math.max(0, (eMin - sMin) / 60) : 0;
    document.getElementById('sumDuration').textContent = durHours.toFixed(1) + ' hrs';

    var gross = calcGrossTotal();
    renderDiscountRow(gross);
    var total = Math.max(0, Math.round((gross - promoDiscountFor(gross)) * 100) / 100);
    document.getElementById('sumTotal').textContent = fmtMoney(total);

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
    var total = calcNetTotal();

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
    var total = calcNetTotal();

    var paid = parseFloat(document.getElementById('wAmountPaid').value) || 0;
    var balance = Math.max(0, total - paid);

    document.getElementById('sumPaid').textContent = fmtMoney(paid);
    var balEl = document.getElementById('sumBalance');
    balEl.textContent = fmtMoney(balance);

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

    fetch('<?php echo base_url("manager/walkin"); ?>?ajax_slots=1&ground_id=' + encodeURIComponent(gId) + '&date=' + encodeURIComponent(dateVal))
        .then(function(res) { return res.json(); })
        .then(function(data) {
            container.style.opacity = '1';
            if (!data || !data.ok) return;

            currentHourly = data.hourly_price;
            document.getElementById('sumHourlyRate').textContent = 'Rs ' + Math.round(currentHourly).toLocaleString() + '/hr';

            // Keep the client-side close-time rule in sync with the selected court.
            var slotsGrid = document.getElementById('slotsContainer');
            if (data.open_time) { slotsGrid.setAttribute('data-open', data.open_time); }
            if (data.close_time) { slotsGrid.setAttribute('data-close', data.close_time); }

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

// --- Client-side time rules: end > start, end <= court close, >= 15 min ---
function showTimeError(msg) {
    var input = document.getElementById('wEndTime');
    if (!input) return;
    var group = input.closest('.form-group');
    if (!group) return;
    group.classList.add('has-error');
    var existing = group.querySelector('p.field-error');
    if (!existing) {
        existing = document.createElement('p');
        existing.className = 'field-error';
        group.appendChild(existing);
    }
    existing.innerHTML = '<i class="fa-solid fa-circle-exclamation"></i> ' + msg;
}
function clearTimeError() {
    var input = document.getElementById('wEndTime');
    if (!input) return;
    var group = input.closest('.form-group');
    if (group) {
        group.classList.remove('has-error');
        var existing = group.querySelector('p.field-error');
        if (existing) { existing.remove(); }
    }
}
function validateTimes() {
    clearTimeError();
    var start = document.getElementById('wStartTime').value;
    var end = document.getElementById('wEndTime').value;
    if (!start || !end) { return true; } // server-side "required" checks still apply
    var sMin = timeToMin(start);
    var eMin = timeToMin(end);
    if (sMin === null || eMin === null) { return true; }
    if (eMin <= sMin) {
        showTimeError('End time must be after start time.');
        return false;
    }
    var closeMin = timeToMin(document.getElementById('slotsContainer').getAttribute('data-close'));
    if (closeMin !== null && eMin > closeMin) {
        showTimeError('End time must be within this court\'s closing time (' + (document.getElementById('slotsContainer').getAttribute('data-close') || '') + ').');
        return false;
    }
    if ((eMin - sMin) / 60 < 0.25) {
        showTimeError('A booking must be at least 15 minutes (0.25 hours) long.');
        return false;
    }
    return true;
}

// --- Submit lock: every submit button disables right after the first one ---
(function () {
    var form = document.getElementById('walkinForm');
    if (!form) return;

    function lockSubmitButtons() {
        Array.prototype.forEach.call(form.querySelectorAll('button[type="submit"], input[type="submit"]'), function (b) {
            b.disabled = true;
        });
    }

    form.addEventListener('submit', function (e) {
        if (!validateTimes()) {
            e.preventDefault();
            return;
        }
        // setTimeout 0: the clicked button stays live through the whole event turn
        // (first click always works), and everything locks immediately after.
        setTimeout(lockSubmitButtons, 0);
    });

    // The shared data-confirm handler confirms via form.submit() — the native API
    // fires NO submit event, so route it through one: validation and the button
    // lock then apply on that path too, and cancelling the prompt changes nothing.
    var nativeSubmit = form.submit.bind(form);
    form.submit = function () {
        var ev = new Event('submit', { cancelable: true });
        if (form.dispatchEvent(ev)) { nativeSubmit(); }
    };
})();

// --- Promo: Apply validates against THIS manager's codes and updates the summary ---
function setPromoError(msg) {
    var el = document.getElementById('wPromoError');
    if (!el) return;
    el.querySelector('span').textContent = msg || '';
    el.hidden = !msg;
}
function applyPromo() {
    var input = document.getElementById('wPromoCode');
    var code = (input.value || '').trim();
    if (!code) {
        appliedPromo = null;
        setPromoError('');
        recalculatePrice();
        return;
    }
    var gross = calcGrossTotal();
    if (gross <= 0) {
        setPromoError('Pick a court, date and time before applying a promo code.');
        return;
    }
    var gId = document.getElementById('wGroundSelect').value;
    fetch('<?php echo base_url("manager/walkin"); ?>?ajax_promo=1&ground_id=' + encodeURIComponent(gId)
            + '&code=' + encodeURIComponent(code) + '&total=' + encodeURIComponent(gross),
        { credentials: 'same-origin' })
        .then(function (res) { return res.json(); })
        .then(function (data) {
            if (!data || data.ok !== true) {
                appliedPromo = null;
                setPromoError((data && data.error) || 'That promo code can\'t be applied.');
            } else {
                appliedPromo = {
                    code: data.code,
                    discount_type: data.discount_type,
                    discount_value: Number(data.discount_value) || 0
                };
                setPromoError('');
                if (typeof showToast === 'function') {
                    showToast({ message: 'Promo ' + data.code + ' applied', type: 'success' });
                }
            }
            recalculatePrice();
        })
        .catch(function () {
            setPromoError('Could not check that code. Please try again.');
        });
}
document.getElementById('wPromoApply').addEventListener('click', applyPromo);
document.getElementById('wPromoCode').addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.isComposing && e.keyCode !== 229) { e.preventDefault(); applyPromo(); }
});
document.getElementById('wPromoCode').addEventListener('input', function () {
    // Editing the code invalidates the applied one until Apply is pressed again.
    if (appliedPromo) { appliedPromo = null; recalculatePrice(); }
});

// --- Returning-player lookup by phone (or name typed into the phone box) ---
(function () {
    var phoneInput = document.getElementById('wCustPhone');
    var nameInput = document.getElementById('wCustName');
    var emailInput = document.getElementById('wCustEmail');
    if (!phoneInput) return;

    var box = document.createElement('div');
    box.className = 'walkin-matches';
    box.id = 'wCustomerMatches';
    box.hidden = true;
    var group = phoneInput.closest('.form-group');
    if (group && group.parentNode) {
        group.parentNode.insertBefore(box, group.nextSibling);
    }

    var timer = null;

    function hideBox() { box.hidden = true; box.innerHTML = ''; }

    function pick(m) {
        if (nameInput) nameInput.value = m.name || '';
        if (emailInput) emailInput.value = m.email || '';
        phoneInput.value = m.phone || '';
        hideBox();
        if (typeof showToast === 'function') {
            showToast({ message: 'Existing player selected', type: 'success' });
        }
    }

    function render(list) {
        box.innerHTML = '';
        if (!list || !list.length) { hideBox(); return; }
        list.forEach(function (m) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'walkin-match';
            var icon = document.createElement('i');
            icon.className = 'fa-solid fa-user';
            var strong = document.createElement('strong');
            strong.textContent = ' ' + (m.name || '') + ' ';
            var sub = document.createElement('span');
            sub.className = 'muted';
            sub.textContent = m.phone || m.email || '';
            b.appendChild(icon);
            b.appendChild(strong);
            b.appendChild(sub);
            b.addEventListener('click', function () { pick(m); });
            box.appendChild(b);
        });
        box.hidden = false;
    }

    phoneInput.addEventListener('input', function () {
        clearTimeout(timer);
        var q = phoneInput.value.trim();
        if (q.length < 2) { hideBox(); return; }
        timer = setTimeout(function () {
            fetch('<?php echo base_url("manager/walkin"); ?>?ajax_customer=1&q=' + encodeURIComponent(q), { credentials: 'same-origin' })
                .then(function (res) { return res.json(); })
                .then(function (data) { render(data && data.results ? data.results : []); })
                .catch(hideBox);
        }, 300);
    });
})();

document.addEventListener('DOMContentLoaded', function() {
    // Set the initial section visibility AND the matching confirm copy.
    updateBookingType(isMaintenanceMode ? 'maintenance' : 'walkin');
    recalculatePrice();
});
</script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
