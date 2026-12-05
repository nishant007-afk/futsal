<?php
require_once __DIR__ . '/../config/db.php';

require_player();

$booking_id = (int)($_GET['booking_id'] ?? 0);

$stmt = $conn->prepare(
    'SELECT b.id, b.booking_ref, b.ground_id, b.booking_date, b.start_time, b.end_time, b.total_price, b.status, b.payment_status, b.amount_paid, b.payment_type,
            b.payment_method, b.transaction_ref, b.discount, b.promo_code, b.promo_id,
            g.name AS ground_name, g.location, g.price_per_hour, g.manager_id, g.image, g.payment_qr
     FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     WHERE b.id = ? AND b.user_id = ?'
);
$stmt->bind_param('ii', $booking_id, $_SESSION['user_id']);
$stmt->execute();
$booking = $stmt->get_result()->fetch_assoc();

if (!$booking || $booking['status'] === 'cancelled') {
    set_flash_error(
        'We couldn\'t find that booking.',
        'It may have been cancelled, or the link may be out of date.',
        'Open the booking from My bookings to see its current status.',
        'my-bookings'
    );
    redirect('my-bookings');
}

if ($booking['payment_status'] === 'paid') {
    set_flash('success', 'This booking is already fully paid.');
    redirect('booking/' . $booking_id);
}

$total = (float)$booking['total_price'];
$alreadyPaid = (float)$booking['amount_paid'];
$discount = (float)$booking['discount'];
$promoId = (int)$booking['promo_id'];
$netTotal = round($total - $discount, 2);
$remaining = round($netTotal - $alreadyPaid, 2);
$advance = round($netTotal * 0.2, 2);
$balance = round($netTotal - $advance, 2);
$isPartial = $booking['payment_status'] === 'partial';

// Calculate duration
$startTs = strtotime($booking['start_time']);
$endTs = strtotime($booking['end_time']);
$durationHours = max(1, round(($endTs - $startTs) / 3600, 1));

// Active slot hold for this booking's slot, if one is still running.
$holdExpiresAt = '';
$holdStmt = $conn->prepare('SELECT expires_at FROM slot_holds WHERE user_id = ? AND ground_id = ? AND booking_date = ? AND start_time = ? AND expires_at > NOW() ORDER BY expires_at DESC LIMIT 1');
if ($holdStmt) {
    $holdStmt->bind_param('iiss', $_SESSION['user_id'], $booking['ground_id'], $booking['booking_date'], $booking['start_time']);
    $holdStmt->execute();
    $holdRow = $holdStmt->get_result()->fetch_assoc();
    $holdStmt->close();
    if ($holdRow) {
        $holdExpiresAt = (string)$holdRow['expires_at'];
    }
}

require __DIR__ . '/payment_actions.php';

$promoError = $_SESSION['promo_error'] ?? '';
$promoEntered = $_SESSION['promo_entered'] ?? '';
unset($_SESSION['promo_error'], $_SESSION['promo_entered']);

$page_title = 'Checkout & payment';
$page_description = 'Securely confirm and pay for your futsal booking on GoalSpace.';
$minimal_footer = true;
require __DIR__ . '/../includes/header.php';

$qrFile = ground_qr((int)$booking['ground_id']);
?>

<div class="checkout-wrap reveal">
    <div class="title-back-row">
        <a href="<?php echo base_url('booking/' . $booking_id); ?>" class="page-back-arrow" data-back aria-label="Back to booking"><i class="fa-solid fa-arrow-left"></i></a>
        <h1 class="page-title"><?php echo $isPartial ? 'Pay remaining balance' : 'Complete your booking'; ?></h1>
    </div>
    <?php if (($booking['payment_method'] ?? '') === 'qr'): ?>
        <div class="notice-alert reveal" role="status" style="margin-top:12px;">
            <i class="fa-solid fa-qrcode notice-alert-icon" aria-hidden="true"></i>
            <div class="notice-alert-body">
                <strong>QR payment submitted.</strong> The court will verify it shortly. If you still need to pay, you can scan and submit again below.
            </div>
        </div>
    <?php endif; ?>

    <div class="checkout-grid">
        <div class="checkout-main">
            <div class="pay-methods-list">
                <?php if (!$isPartial): ?>
                <h2 class="pay-section-title">Payment method</h2>
                <div class="pay-method-switch" role="radiogroup" aria-label="Payment method">
                    <div class="pm-head" role="radio" tabindex="0" aria-checked="true" aria-controls="cardMethodQr" data-method="qr">
                        <i class="fa-solid fa-qrcode pm-icon" aria-hidden="true"></i>
                        <span class="pm-opt-label">Pay with QR</span>
                    </div>
                    <div class="pm-head" role="radio" tabindex="0" aria-checked="false" aria-controls="cardMethodCourt" data-method="court">
                        <i class="fa-solid fa-store pm-icon" aria-hidden="true"></i>
                        <span class="pm-opt-label">Pay at the court</span>
                    </div>
                </div>
                <?php endif; ?>
                <!-- QR payment panel -->
                <div class="pay-method-card active" id="cardMethodQr">
                    <form method="post" action="" id="qrPayForm" novalidate>
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="payment_action" value="pay_qr">
                        <input type="hidden" name="split_choice" id="splitChoiceInput" value="<?php echo $isPartial ? 'remaining' : 'advance'; ?>">

                        <div class="qr-payment-box">
                            <?php if (!$isPartial): ?>
                                <div class="pay-section-label" id="splitPillsLabel">Amount to pay now</div>
                                <div class="split-pills" role="radiogroup" aria-labelledby="splitPillsLabel">
                                    <button type="button" class="split-pill active" id="pillAdvance" role="radio" aria-checked="true" data-split="advance" data-amount="<?php echo $advance; ?>">
                                        <span class="sp-texts">
                                            <span class="sp-tag">20% advance</span>
                                            <span class="sp-sub">Rs <?php echo number_format($balance, 0); ?> at court</span>
                                        </span>
                                        <span class="sp-amount">Rs <?php echo number_format($advance, 0); ?></span>
                                    </button>
                                    <button type="button" class="split-pill" id="pillFull" role="radio" aria-checked="false" data-split="full" data-amount="<?php echo $netTotal; ?>">
                                        <span class="sp-texts">
                                            <span class="sp-tag sp-tag--full">Full payment</span>
                                        </span>
                                        <span class="sp-amount">Rs <?php echo number_format($netTotal, 0); ?></span>
                                    </button>
                                </div>
                            <?php endif; ?>

                            <div class="pay-section-label">Scan &amp; pay</div>
                            <div class="qr-showcase">
                                <div class="qr-side">
                                    <div class="qr-frame">
                                        <?php if ($qrFile !== ''): ?>
                                            <img src="<?php echo base_url('uploads/grounds/' . rawurlencode($qrFile)); ?>" alt="Payment QR for <?php echo e($booking['ground_name']); ?>" loading="lazy" decoding="async">
                                        <?php else: ?>
                                            <div class="qr-placeholder">
                                                <i class="fa-solid fa-qrcode"></i>
                                                <strong><?php echo e($booking['ground_name']); ?></strong>
                                                <span>No QR code uploaded for this court yet</span>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($qrFile !== ''): ?>
                                        <a class="qr-download" href="<?php echo base_url('uploads/grounds/' . rawurlencode($qrFile)); ?>" download>Download QR</a>
                                    <?php endif; ?>
                                </div>

                                <div class="qr-meta-side">
                                    <div class="tx-input-wrap">
                                        <label for="txRefInput">Transaction ID <span class="muted font-normal">(optional)</span></label>
                                        <input type="text" id="txRefInput" name="transaction_ref" placeholder="Enter after you pay" maxlength="60" autocomplete="off">
                                        <p class="tx-helper" id="txHelper">Optional — helps the court verify your payment faster.</p>
                                    </div>

                                    <button type="submit" class="btn btn-primary btn-block btn-lg" id="btnSubmitQr">
                                        <i class="fa-solid fa-check"></i> <span id="btnSubmitQrLabel">I paid &ndash; Rs <?php echo number_format($isPartial ? $remaining : $advance, 0); ?></span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </form>
                </div>

                <!-- Pay at court panel -->
                <?php if (!$isPartial): ?>
                    <div class="pay-method-card" id="cardMethodCourt">
                        <div id="courtPayBox" style="display:none;" class="court-pay-reveal">
                            <div class="court-pay-notice">
                                <i class="fa-solid fa-circle-info"></i>
                                <span>Pay <strong>Rs <?php echo number_format($netTotal, 0); ?></strong> at the desk before kickoff. Your slot is held as soon as you reserve.</span>
                            </div>
                            <form method="post" action="" novalidate>
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="payment_action" value="pay_court">
                                <button type="submit" class="btn btn-primary btn-block court-pay-btn" id="btnPayAtCourt">
                                    <i class="fa-solid fa-check"></i> <span>Confirm booking &ndash; Pay Rs <?php echo number_format($netTotal, 0); ?> at court</span>
                                </button>
                            </form>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="checkout-sidebar">
            <div class="order-summary-card">
                <div class="osc-head">
                    <h3 class="osc-title">Booking summary</h3>
                    <span class="osc-head-right">
                        <span class="osc-ref"><?php echo e($booking['booking_ref']); ?></span>
                        <?php if ($holdExpiresAt !== ''): ?>
                            <?php $holdSecs = max(0, strtotime($holdExpiresAt) - time()); ?>
                            <span class="hold-pill" id="holdTimer" data-expires="<?php echo e(str_replace(' ', 'T', $holdExpiresAt)); ?>">Slot held &middot; <?php echo sprintf('%02d:%02d', intdiv($holdSecs, 60), $holdSecs % 60); ?></span>
                        <?php endif; ?>
                    </span>
                </div>

                <div class="osc-venue">
                    <h4><?php echo e($booking['ground_name']); ?></h4>
                    <p class="osc-loc"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> <?php echo e($booking['location']); ?></p>
                    <p class="osc-time"><i class="fa-regular fa-clock" aria-hidden="true"></i> <?php echo e(date('M j, Y', strtotime($booking['booking_date']))); ?> &middot; <?php echo substr($booking['start_time'], 0, 5); ?>&ndash;<?php echo substr($booking['end_time'], 0, 5); ?> (<?php echo $durationHours; ?> hr)</p>
                </div>

                <div class="osc-lines">
                    <?php if ($discount > 0): ?>
                        <div class="osc-row">
                            <span>Pitch fee</span>
                            <strong>Rs <?php echo number_format($total, 0); ?></strong>
                        </div>
                        <div class="osc-row discount">
                            <span>Promo (<strong><?php echo e($booking['promo_code']); ?></strong>)</span>
                            <strong>&minus; Rs <?php echo number_format($discount, 0); ?></strong>
                        </div>
                    <?php endif; ?>
                    <?php if ($isPartial): ?>
                        <div class="osc-row">
                            <span>Already paid</span>
                            <strong class="text-brand">Rs <?php echo number_format($alreadyPaid, 0); ?></strong>
                        </div>
                        <div class="osc-row total">
                            <span>Remaining</span>
                            <strong>Rs <?php echo number_format($remaining, 0); ?></strong>
                        </div>
                    <?php else: ?>
                        <div class="osc-row total">
                            <span>Total</span>
                            <strong>Rs <?php echo number_format($netTotal, 0); ?></strong>
                        </div>
                        <div class="osc-row split-row" id="rowDueNow">
                            <span>Due now</span>
                            <strong id="dueNowAmt" data-advance="<?php echo $advance; ?>" data-full="<?php echo $netTotal; ?>">Rs <?php echo number_format($advance, 0); ?></strong>
                        </div>
                        <div class="osc-row split-row" id="rowDueCourt">
                            <span>Pay at court</span>
                            <strong id="dueCourtAmt" data-balance="<?php echo $balance; ?>" data-total="<?php echo $netTotal; ?>">Rs <?php echo number_format($balance, 0); ?></strong>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($discount > 0): ?>
                    <div class="promo-applied mb-14">
                        <span><i class="fa-solid fa-tag"></i> Coupon <strong><?php echo e($booking['promo_code']); ?></strong> applied</span>
                        <form method="post" action="" novalidate>
                            <?php echo csrf_field(); ?>
                            <button type="submit" name="remove_promo" value="1" class="promo-remove" aria-label="Remove promo"><i class="fa-solid fa-xmark"></i></button>
                        </form>
                    </div>
                <?php else: ?>
                    <form method="post" action="" class="promo-form" id="promoForm" novalidate data-booking-id="<?php echo (int)$booking_id; ?>">
                        <?php echo csrf_field(); ?>
                        <label class="promo-label" for="promo_code">Promo code</label>
                        <div class="promo-input-group<?php echo $promoError !== '' ? ' has-error' : ''; ?>" id="promoInputGroup">
                            <div class="promo-input">
                                <div class="promo-field-wrap">
                                    <input type="text" id="promo_code" name="promo_code" aria-label="Promo code" placeholder="Promo code" maxlength="40" autocomplete="off" value="<?php echo e($promoEntered); ?>"<?php echo $promoError !== '' ? ' aria-invalid="true"' : ''; ?>>
                                    <span class="field-status<?php echo $promoError !== '' ? ' bad' : ''; ?>" id="promoStatus" aria-hidden="true"><?php echo $promoError !== '' ? '<i class="fa-solid fa-xmark"></i>' : ''; ?></span>
                                </div>
                                <button type="submit" name="apply_promo" value="1" class="btn btn-outline btn-sm" id="btnApplyPromo">Apply</button>
                            </div>
                            <div class="field-error" id="promoError" role="alert"<?php echo $promoError === '' ? ' style="display:none;"' : ''; ?>>
                                <i class="fa-solid fa-circle-exclamation"></i>
                                <span id="promoErrorText"><?php echo e($promoError !== '' ? $promoError : 'Wrong promo code'); ?></span>
                            </div>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
