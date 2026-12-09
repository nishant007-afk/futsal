<?php
require_once __DIR__ . '/../config/db.php';

if (!is_logged_in()) {
    redirect('login');
}

$me = current_user();
$booking_id = (int)($_GET['id'] ?? 0);

$stmt = $conn->prepare(
    'SELECT b.id, b.ground_id, b.user_id, b.booking_ref, b.booking_date, b.start_time, b.end_time, b.total_price, b.status,
            b.payment_status, b.payment_type, b.amount_paid, b.payment_method, b.discount, b.promo_code, b.created_at, b.repeat_weeks, b.public_token,
            g.name AS ground_name, g.location, g.address, g.court_number, g.manager_id, g.capacity,
            g.price_per_hour, g.discount_price, g.price_weekend,
            u.name AS user_name, u.email AS user_email, u.phone AS user_phone,
            m.name AS manager_name, m.phone AS manager_phone
     FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     JOIN users u ON u.id = b.user_id
     LEFT JOIN users m ON m.id = g.manager_id
     WHERE b.id = ?'
);
$stmt->bind_param('i', $booking_id);
$stmt->execute();
$b = $stmt->get_result()->fetch_assoc();

$allowed = false;
if ($b) {
    if ($me['role'] === 'admin') {
        $allowed = true;
    } elseif ($me['role'] === 'manager') {
        $allowed = (int)$b['manager_id'] === (int)$me['id'];
    } else {
        $allowed = (int)$b['user_id'] === (int)$me['id'];
    }
}

/* Where "back" goes for this viewer. */
$backUrl = $me['role'] === 'admin' ? 'admin/bookings'
    : ($me['role'] === 'manager' ? 'manager/bookings' : 'my-bookings');
$backLabel = $me['role'] === 'user' ? 'Back to my bookings' : 'Back to bookings';

if (!$b || !$allowed) {
    http_error_page(404, 'Booking not found', 'We couldn\'t find that booking. It may have been cancelled, or you may not have access to it.', 'Back to bookings', $backUrl);
}

$netDue = (float)$b['total_price'] - (float)$b['discount'];
$paidSoFar = (float)$b['amount_paid'];
if (($b['payment_status'] ?? '') === 'paid' && $paidSoFar <= 0 && $netDue > 0) {
    $paidSoFar = $netDue; // derive for fully-paid records missing amount_paid
}
$paidSoFar = min($paidSoFar, $netDue);
$balance = max(0, $netDue - $paidSoFar);
$policy = booking_refund_policy($b['booking_date'], $b['start_time'], $paidSoFar);

// A match that has already kicked off can neither be cancelled nor
// rescheduled — every handler on those paths re-checks this same start
// clock and rejects — so don't offer either action on finished bookings
// (the bookings tables already gate Cancel this way).
$hasStarted = strtotime($b['booking_date'] . ' ' . $b['start_time']) <= time();
$canChangeBooking = in_array($b['status'], ['confirmed', 'pending'], true) && !$hasStarted;

// Duration calculation
$startTs = strtotime($b['start_time']);
$endTs = strtotime($b['end_time']);
if ($endTs <= $startTs) {
    $endTs += 86400; // Midnight crossing
}
$durationHours = max(1, round(($endTs - $startTs) / 3600, 1));

// Futsal specific attributes
$courtName = !empty($b['court_number']) ? $b['court_number'] : 'Pitch 1';
$capacity = (int)($b['capacity'] ?? 10);
$courtFormat = ($capacity >= 14) ? '7-a-side' : (($capacity >= 12) ? '6-a-side' : '5-a-side');

$isPaid = ($b['payment_status'] === 'paid');
$isPartial = ($b['payment_status'] === 'partial');
$isUnpaid = ($b['payment_status'] === 'unpaid');

// Single Non-Contradictory Status Badge
if ($b['status'] === 'cancelled') {
    $singleStatusClass = 'status-cancelled';
    $singleStatusLabel = 'Cancelled';
} elseif ($isPaid) {
    $singleStatusClass = 'status-paid';
    $singleStatusLabel = 'Paid in full';
} elseif ($isPartial) {
    $singleStatusClass = 'status-held';
    $singleStatusLabel = (($b['payment_method'] ?? '') === 'qr') ? 'Partial (QR submitted)' : 'Awaiting balance';
} elseif (($b['payment_method'] ?? '') === 'qr') {
    $singleStatusClass = 'status-unpaid';
    $singleStatusLabel = 'QR submitted, awaiting verification';
} elseif (($b['payment_method'] ?? '') === 'at_court') {
    $singleStatusClass = 'status-unpaid';
    $singleStatusLabel = 'Pay at court';
} else {
    $singleStatusClass = 'status-unpaid';
    $singleStatusLabel = 'Awaiting payment';
}

// URLs and clean zero-emoji sharing text
$bookingRefCode = !empty($b['booking_ref']) ? $b['booking_ref'] : ('GS-' . str_pad($b['id'], 6, '0', STR_PAD_LEFT));
$matchUrl = absolute_url('match?token=' . urlencode(booking_public_token((int)$b['id'])));
$destQuery = !empty($b['address']) ? ($b['ground_name'] . ', ' . $b['address']) : ($b['ground_name'] . ', ' . $b['location']);
$mapsDirUrl = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($destQuery);

$page_title = 'Booking details · ' . $b['ground_name'];
$page_description = 'Review full match schedule, pitch details, and payment summary for your booking at ' . $b['ground_name'] . '.';
require __DIR__ . '/../includes/header.php';
?>

<div class="bd-wrap reveal">

    <!-- 2. PAGE HEADER — title + status, meta, ghost utilities -->
    <header class="bd-ticket-header">
        <div class="bd-title-row">
            <a href="<?php echo base_url($backUrl); ?>" class="page-back-arrow" data-back aria-label="<?php echo e($backLabel); ?>"><i class="fa-solid fa-arrow-left"></i></a>
            <div class="bd-title-main">
                <div class="bd-title-head">
                    <h1 class="bd-venue-title"><?php echo e($b['ground_name']); ?></h1>
                    <span class="bd-status-badge <?php echo $singleStatusClass; ?>">
                        <span><?php echo $singleStatusLabel; ?></span>
                    </span>
                </div>

                <p class="bd-venue-subtitle">
                    <span class="bd-venue-loc"><?php echo e($b['address'] ?: $b['location']); ?></span>
                </p>
            </div>
        </div>

        <?php if ($me['role'] === 'user'): ?>
        <div class="bd-venue-actions">
            <a href="<?php echo e($mapsDirUrl); ?>" target="_blank" rel="noopener" class="btn btn-outline btn-sm">
                <svg class="bd-icon" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l19-9-9 19-2-8-8-2z"/></svg>
                <span>Get directions</span>
            </a>
            <?php if (!empty($b['manager_phone'])): ?>
                <a href="tel:<?php echo e($b['manager_phone']); ?>" class="btn btn-outline btn-sm">
                    <svg class="bd-icon" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
                    <span>Call venue</span>
                </a>
            <?php else: ?>
                <a href="<?php echo base_url('courts/' . (int)$b['ground_id']); ?>" class="btn btn-outline btn-sm">
                    <svg class="bd-icon" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    <span>Venue info</span>
                </a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </header>

    <!-- MAIN TWO-COLUMN CONTAINER -->
    <div class="bd-main-grid">

        <!-- 3. LEFT COLUMN (Match Info & Team) -->
        <div class="bd-col-left">

            <!-- Match details -->
            <section class="bd-card bd-card-schedule">
                <h2 class="bd-card-title">Match details</h2>
                <div class="bd-subgrid">
                    <div class="bd-subbox">
                        <span class="bd-subbox-label">Date</span>
                        <span class="bd-subbox-value"><?php echo e(date('D, M j, Y', strtotime($b['booking_date']))); ?></span>
                    </div>
                    <div class="bd-subbox">
                        <span class="bd-subbox-label">Assigned court</span>
                        <span class="bd-subbox-value"><?php echo e($courtName); ?> &bull; <?php echo e($courtFormat); ?></span>
                    </div>
                    <div class="bd-subbox">
                        <span class="bd-subbox-label">Time and duration</span>
                        <span class="bd-subbox-value"><?php echo e(substr($b['start_time'], 0, 5)); ?> &ndash; <?php echo e(substr($b['end_time'], 0, 5)); ?> (<?php echo $durationHours; ?>h)</span>
                    </div>
                    <div class="bd-subbox">
                        <span class="bd-subbox-label">Booking reference</span>
                        <span class="bd-subbox-value font-mono"><?php echo e($bookingRefCode); ?></span>
                    </div>
                </div>

                <?php if ($b['status'] !== 'cancelled' && $me['role'] === 'user'): ?>
                    <div class="bd-card-divider"></div>
                    <h3 class="bd-card-title">Invite teammates</h3>
                    <div class="bd-link-copy-row">
                        <input type="text" readonly value="<?php echo e($matchUrl); ?>" id="bdInviteInput" class="bd-copy-field" aria-label="Invite link">
                        <button type="button" class="bd-copy-btn" id="bdCopyBtn">
                            <span id="bdCopyLabel">Copy link</span>
                        </button>
                    </div>
                <?php endif; ?>
            </section>

            <!-- Manager / Admin View -->
            <?php if ($me['role'] !== 'user'): ?>
                <section class="bd-card bd-card-admin">
                    <h2 class="bd-card-title">Customer details</h2>
                    <div class="bd-subgrid">
                        <div class="bd-subbox">
                            <span class="bd-subbox-label">Player</span>
                            <span class="bd-subbox-value"><?php echo e($b['user_name']); ?></span>
                        </div>
                        <div class="bd-subbox">
                            <span class="bd-subbox-label">Phone</span>
                            <span class="bd-subbox-value"><?php echo e($b['user_phone'] ?: 'N/A'); ?></span>
                        </div>
                    </div>
                    <?php if ($me['role'] === 'manager' && $b['status'] !== 'cancelled' && $b['payment_status'] !== 'paid'): ?>
                        <div style="margin-top:12px;">
                            <?php echo post_action_form(base_url('manager/bookings'), 'mark_paid', (string)(int)$b['id'], 'Mark paid at venue', 'btn btn-outline btn-sm', 'Mark this booking as paid (cash/QR verified at court)?', 'Mark paid', [], 'Mark as paid?'); ?>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

        </div>

        <!-- 4. RIGHT COLUMN (Payment Sidebar - Sticky) -->
        <aside class="bd-col-right" id="paymentCard">
            <div class="bd-card bd-card-payment">
                <h2 class="bd-card-title">Payment summary</h2>

                <?php if ($b['status'] === 'cancelled'): ?>
                    <p class="bd-pay-helper danger">This booking has been cancelled and is no longer active.</p>
                <?php endif; ?>

                <div class="bd-price-breakdown">
                    <div class="bd-price-row">
                        <span>Court fee (<?php echo $durationHours; ?> hr<?php echo $durationHours > 1 ? 's' : ''; ?>)</span>
                        <strong>Rs <?php echo number_format((float)$b['total_price'], 0); ?></strong>
                    </div>
                    <?php if ((float)$b['discount'] > 0): ?>
                        <div class="bd-price-row is-discount">
                            <span>Promo (<?php echo e($b['promo_code']); ?>)</span>
                            <strong>&minus; Rs <?php echo number_format((float)$b['discount'], 0); ?></strong>
                        </div>
                    <?php endif; ?>
                    <div class="bd-price-row">
                        <span>Paid so far</span>
                        <strong>Rs <?php echo number_format($paidSoFar, 0); ?></strong>
                    </div>

                    <div class="bd-price-divider"></div>

                    <div class="bd-total-due-row">
                        <span class="bd-total-due-label">Total due</span>
                        <span class="bd-total-due-amount">Rs <?php echo number_format($balance, 0); ?></span>
                    </div>
                </div>

                <?php if ($b['status'] !== 'cancelled'): ?>
                    <?php if ($me['role'] === 'user' && $balance > 0): ?>
                        <?php if ($isPartial): ?>
                            <p class="bd-pay-helper">Advance paid (Rs <?php echo number_format($paidSoFar, 0); ?>). Remaining balance is due prior to kickoff.</p>
                        <?php endif; ?>
                        <a href="<?php echo base_url('booking/' . (int)$b['id'] . '/payment'); ?>" class="btn btn-primary" style="width:100%;justify-content:center;margin-top:14px;">
                            Continue to payment
                        </a>
                    <?php elseif ($balance == 0): ?>
                        <div class="bd-paid-full-callout">
                            <svg class="bd-icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                            <span>Paid in full &mdash; zero balance due</span>
                        </div>
                        <p class="bd-pay-helper">Show your booking reference <strong><?php echo e($bookingRefCode); ?></strong> upon arrival.</p>
                    <?php endif; ?>
                <?php endif; ?>

                <div class="bd-card-actions">
                    <?php if ($canChangeBooking && $me['role'] === 'user'): ?>
                        <a href="<?php echo base_url('booking/' . (int)$b['id'] . '/reschedule'); ?>" class="btn btn-outline">
                            Reschedule booking
                        </a>
                    <?php endif; ?>

                    <a href="<?php echo base_url('booking/' . (int)$b['id'] . ($isPaid ? '/receipt-pdf' : '/receipt')); ?>" class="btn btn-outline">
                        <?php echo $isPaid ? 'Download receipt' : 'View receipt'; ?>
                    </a>

                    <?php if ($canChangeBooking): ?>
                        <?php if ($me['role'] === 'user'): ?>
                            <?php if ((int)$b['repeat_weeks'] > 1): ?>
                                <?php echo post_action_form(base_url('my-bookings'), 'cancel_booking', (string)(int)$b['id'], 'Cancel booking', 'btn btn-danger', 'Cancel the weekly series at ' . e($b['ground_name']) . ' (' . (int)$b['repeat_weeks'] . ' bookings)?', 'Cancel booking', ['cancel_series' => '1'], 'Cancel booking?'); ?>
                            <?php else: ?>
                                <?php echo post_action_form(base_url('my-bookings'), 'cancel_booking', (string)(int)$b['id'], 'Cancel booking', 'btn btn-danger', 'Cancel this booking at ' . e($b['ground_name']) . '?', 'Cancel booking', [], 'Cancel booking?'); ?>
                            <?php endif; ?>
                        <?php elseif ($me['role'] === 'manager'): ?>
                            <?php echo post_action_form(base_url('manager/bookings'), 'cancel_booking', (string)(int)$b['id'], 'Cancel booking', 'btn btn-danger', 'Cancel this booking at ' . e($b['ground_name']) . '?', 'Cancel booking', [], 'Cancel booking?'); ?>
                        <?php elseif ($me['role'] === 'admin'): ?>
                            <?php echo post_action_form(base_url('admin/bookings'), 'cancel_booking', (string)(int)$b['id'], 'Cancel booking', 'btn btn-danger', 'Cancel this booking at ' . e($b['ground_name']) . '?', 'Cancel booking', [], 'Cancel booking?'); ?>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </aside>

    </div>

</div>

<script>
(function () {
    function copyInviteLink() {
        var input = document.getElementById('bdInviteInput');
        if (!input) return;
        input.select();
        input.setSelectionRange(0, 99999);
        var text = input.value;
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(onCopied).catch(fallback);
        } else {
            fallback();
        }
        function fallback() {
            try {
                document.execCommand('copy');
                onCopied();
            } catch (e) {}
        }
        function onCopied() {
            var label = document.getElementById('bdCopyLabel');
            if (label) label.textContent = 'Copied';
            setTimeout(function () {
                if (label) label.textContent = 'Copy link';
            }, 2200);
        }
    }

    var input = document.getElementById('bdInviteInput');
    var btn = document.getElementById('bdCopyBtn');
    if (input) input.addEventListener('click', function () { input.select(); });
    if (btn) btn.addEventListener('click', copyInviteLink);
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
