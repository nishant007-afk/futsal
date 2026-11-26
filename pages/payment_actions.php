<?php
// POST handlers for pages/payment.php  -  promo apply/remove, pay-at-court, QR submit.
// Never marks a booking paid from the client path: QR only records method + intent.

// Defence in depth: this file is normally included from payment.php (which has
// already booted the app and guarded the role). If it is ever requested directly
// it must not run any handler on its own.
if (!defined('GOALSPACE_BOOTED')) {
    http_response_code(403);
    exit('Forbidden');
}
if (!function_exists('verify_csrf')) {
    http_response_code(403);
    exit('Forbidden');
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    return;
}
verify_csrf();

if (isset($_POST['apply_promo'])) {
    $code = strtoupper(trim($_POST['promo_code'] ?? ''));
    if (($booking['status'] ?? '') === 'cancelled' || ($booking['payment_status'] ?? '') === 'paid') {
        set_flash_error('This booking cannot be changed.');
        redirect('booking/' . $booking_id . '/payment');
    }
    if ($discount > 0) {
        set_flash('info', 'A promo is already applied to this booking.');
        redirect('booking/' . $booking_id . '/payment');
    }
    if ($code === '') {
        $_SESSION['promo_error'] = 'Empty promo code';
        $_SESSION['promo_entered'] = '';
        redirect('booking/' . $booking_id . '/payment');
    }
    $result = validate_promo_code($code, $total, $booking['ground_id'], (int)$_SESSION['user_id']);
    if (isset($result['error'])) {
        $_SESSION['promo_error'] = 'Wrong promo code';
        $_SESSION['promo_entered'] = $code;
        redirect('booking/' . $booking_id . '/payment');
    }
    unset($_SESSION['promo_error'], $_SESSION['promo_entered']);
    $discountAmt = $result['discount'];
    $promoId = (int)$result['promo']['id'];
    $stmt = $conn->prepare('UPDATE bookings SET discount = ?, promo_code = ?, promo_id = ? WHERE id = ? AND user_id = ? AND status != "cancelled" AND payment_status != "paid"');
    $stmt->bind_param('dsiii', $discountAmt, $code, $promoId, $booking_id, $_SESSION['user_id']);
    $stmt->execute();
    if ($stmt->affected_rows > 0) {
        increment_promo_usage($promoId);
        set_flash('success', 'Promo applied! You save Rs ' . number_format($discountAmt, 0));
    } else {
        set_flash_error('Could not apply promo to this booking.');
    }
    redirect('booking/' . $booking_id . '/payment');
}

if (isset($_POST['remove_promo'])) {
    if (($booking['status'] ?? '') === 'cancelled' || ($booking['payment_status'] ?? '') === 'paid') {
        set_flash_error('This booking cannot be changed.');
        redirect('booking/' . $booking_id . '/payment');
    }
    $prevStmt = $conn->prepare('SELECT promo_id FROM bookings WHERE id = ? AND user_id = ? AND promo_id IS NOT NULL AND status != "cancelled" AND payment_status != "paid"');
    $prevStmt->bind_param('ii', $booking_id, $_SESSION['user_id']);
    $prevStmt->execute();
    $prevRow = $prevStmt->get_result()->fetch_assoc();
    $prevPromoId = (int)($prevRow['promo_id'] ?? 0);
    $prevStmt->close();

    $stmt = $conn->prepare('UPDATE bookings SET discount = 0, promo_code = NULL, promo_id = NULL WHERE id = ? AND user_id = ? AND status != "cancelled" AND payment_status != "paid"');
    $stmt->bind_param('ii', $booking_id, $_SESSION['user_id']);
    $stmt->execute();
    if ($stmt->affected_rows > 0 && $prevPromoId > 0) {
        decrement_promo_usage($prevPromoId);
    }
    set_flash('info', 'Promo removed.');
    redirect('booking/' . $booking_id . '/payment');
}

$action = $_POST['payment_action'] ?? '';

if ($action === 'pay_court') {
    if ($isPartial) {
        set_flash_error('You already paid an advance online. Please pay the remaining balance via QR or at the counter.');
        redirect('booking/' . $booking_id . '/payment');
    }

    $stmt = $conn->prepare(
        'UPDATE bookings SET payment_method = "at_court", payment_type = "full", amount_paid = 0, payment_status = "unpaid"
         WHERE id = ? AND user_id = ? AND status = "confirmed"'
    );
    $stmt->bind_param('ii', $booking_id, $_SESSION['user_id']);
    $stmt->execute();
    $stmt->close();

    if ((int)$booking['manager_id'] > 0) {
        notify_user(
            (int)$booking['manager_id'],
            'New booking (Pay at court)',
            $booking['ground_name'] . ' · Rs ' . number_format($netTotal, 0) . ' due · ' . $booking['booking_ref'],
            'fa-store',
            'booking/' . $booking_id
        );
    }

    set_flash('success', 'Booking confirmed! Your slot is locked. Please arrive 15 minutes before kickoff and pay Rs ' . number_format($netTotal, 0) . ' at the counter.');
    redirect('thank-you?id=' . $booking_id);
}

if ($action === 'pay_qr') {
    $option = $_POST['split_choice'] ?? ($isPartial ? 'remaining' : 'full');
    $txRef = trim($_POST['transaction_ref'] ?? '');
    $txRef = mb_substr($txRef, 0, 60);

    if ($isPartial) {
        $payment_type = 'full';
        $amount_claimed = $remaining;
        $claimLabel = 'Remaining balance';
    } elseif ($option === 'advance') {
        $payment_type = 'advance';
        $amount_claimed = $advance;
        $claimLabel = '20% advance';
    } else {
        $payment_type = 'full';
        $amount_claimed = $netTotal;
        $claimLabel = 'Full payment';
    }

    // Keep payment_status as-is (unpaid/partial)  -  only record method + intent.
    $stmt = $conn->prepare(
        'UPDATE bookings SET payment_method = "qr", payment_type = ?
         WHERE id = ? AND user_id = ? AND status = "confirmed"'
    );
    $stmt->bind_param('sii', $payment_type, $booking_id, $_SESSION['user_id']);
    $stmt->execute();
    $stmt->close();

    $notifMsg = $booking['ground_name'] . ' · ' . $claimLabel . ' Rs ' . number_format($amount_claimed, 0)
        . ' awaiting verification · ' . $booking['booking_ref'];
    if ($txRef !== '') {
        $notifMsg .= ' (Tx: ' . htmlspecialchars($txRef, ENT_QUOTES) . ')';
    }
    if ((int)$booking['manager_id'] > 0) {
        notify_user(
            (int)$booking['manager_id'],
            'QR payment submitted  -  verify',
            $notifMsg,
            'fa-qrcode',
            'booking/' . $booking_id
        );
    }

    set_flash('success', 'Payment submitted. The court will verify it shortly.');
    redirect('thank-you?id=' . $booking_id . '&paid=1');
}
