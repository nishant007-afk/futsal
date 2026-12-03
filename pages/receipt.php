<?php
require_once __DIR__ . '/../config/db.php';

require_player();

$booking_id = (int)($_GET['booking_id'] ?? 0);

$stmt = $conn->prepare(
    'SELECT b.id, b.user_id, b.booking_ref, b.booking_date, b.start_time, b.end_time, b.total_price, b.status,
            b.payment_status, b.payment_type, b.payment_method, b.amount_paid, b.paid_at, b.discount, b.promo_code, b.created_at,
            b.ground_id,
            g.name AS ground_name, g.location, g.address, g.price_per_hour, g.slug AS slug, u.name AS owner_name
     FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     LEFT JOIN users u ON u.id = g.manager_id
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

$page_title = 'Payment Receipt · ' . (!empty($booking['booking_ref']) ? $booking['booking_ref'] : ('#' . $booking['id']));
require __DIR__ . '/../includes/header.php';
?>

<div class="receipt-wrap reveal">
    <div class="receipt-card">

        <div class="match-pass-top">
            <span class="match-pass-kicker"><i class="fa-solid fa-futbol"></i> Receipt</span>
            <h1><?php echo e($booking['ground_name']); ?></h1>
            <p class="match-pass-ref">Reference: <strong><?php echo e($booking['booking_ref']); ?></strong></p>
            <p class="match-pass-ref"><i class="fa-solid fa-location-dot"></i> <?php echo e($booking['location']); ?></p>
        </div>

        <div class="receipt-details">
            <div class="receipt-row">
                <span>Match date</span>
                <strong><?php echo e(date('l, M j, Y', strtotime($booking['booking_date']))); ?></strong>
            </div>
            <div class="receipt-row">
                <span>Kickoff time</span>
                <strong><?php echo e(substr($booking['start_time'], 0, 5)); ?> &ndash; <?php echo e(substr($booking['end_time'], 0, 5)); ?></strong>
            </div>
            <?php $ownerLabel = ground_owner_label($booking); if ($ownerLabel !== ''): ?>
                <div class="receipt-row">
                    <span>Managed by</span>
                    <strong><?php echo e($ownerLabel); ?></strong>
                </div>
            <?php endif; ?>
            <div class="receipt-row">
                <span>Booking total</span>
                <strong>Rs <?php echo number_format((float)$booking['total_price'], 2); ?></strong>
            </div>
            <?php if ((float)$booking['discount'] > 0): ?>
                <div class="receipt-row">
                    <span>Promo applied (<?php echo e($booking['promo_code']); ?>)</span>
                    <strong class="ok-text">&minus; Rs <?php echo number_format((float)$booking['discount'], 2); ?></strong>
                </div>
            <?php endif; ?>
            <div class="receipt-row receipt-grand">
                <span><?php echo $booking['payment_status'] === 'paid' ? 'Total settled' : 'Balance due'; ?></span>
                <strong class="text-brand"><?php echo $booking['payment_status'] === 'paid'
                    ? 'Rs ' . number_format(max(0, (float)$booking['total_price'] - (float)$booking['discount']), 2)
                    : 'Rs ' . number_format(max(0, (float)$booking['total_price'] - (float)$booking['discount'] - (float)$booking['amount_paid']), 2); ?></strong>
            </div>
            <div class="receipt-row">
                <span>Payment status</span>
                <strong>
                    <?php if ($booking['payment_status'] === 'paid'): ?>
                        <span class="status-pill status-pill--paid"><i class="fa-solid fa-circle-check"></i> Paid in full</span>
                    <?php elseif ($booking['payment_status'] === 'partial'): ?>
                        <span class="status-pill status-pill--partial"><i class="fa-solid fa-coins"></i> 20% advance paid</span>
                    <?php elseif (($booking['payment_method'] ?? '') === 'qr'): ?>
                        <span class="status-pill status-pill--partial"><i class="fa-solid fa-qrcode"></i> QR submitted, awaiting verification</span>
                    <?php elseif (($booking['payment_method'] ?? '') === 'at_court'): ?>
                        <span class="status-pill status-pill--unpaid"><i class="fa-solid fa-store"></i> Pay at court</span>
                    <?php else: ?>
                        <span class="status-pill status-pill--unpaid"><i class="fa-solid fa-clock"></i> Payment pending</span>
                    <?php endif; ?>
                </strong>
            </div>
            <?php if ($booking['paid_at']): ?>
                <div class="receipt-row receipt-subtle">
                    <span>Payment time</span>
                    <small><?php echo e(date('M j, Y \a\t g:i A', strtotime($booking['paid_at']))); ?></small>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($booking['status'] !== 'cancelled'):
            $matchUrl = absolute_url('match?token=' . urlencode(booking_public_token((int)$booking['id'])));
        ?>
        <div class="receipt-share-box">
            <h4><i class="fa-solid fa-users"></i> Invite teammates</h4>
            <div class="bd-link-copy-row">
                <input type="text" readonly value="<?php echo e($matchUrl); ?>" id="receiptInviteInput" class="bd-copy-field">
                <button type="button" class="bd-copy-btn" id="receiptCopyBtn">
                    <span id="receiptCopyLabel">Copy link</span>
                </button>
            </div>
        </div>
        <?php endif; ?>

        <div class="receipt-actions">
            <a href="<?php echo base_url('booking/' . (int)$booking['id'] . '/receipt-pdf'); ?>" class="btn btn-primary"><i class="fa-solid fa-file-pdf"></i> Download receipt (PDF)</a>
            <a href="<?php echo base_url('my-bookings'); ?>" class="btn btn-ghost">My bookings</a>
            <?php if ((int)$booking['user_id'] === (int)$_SESSION['user_id']
                && $booking['status'] === 'confirmed'
                && strtotime($booking['booking_date'] . ' ' . $booking['start_time']) < time()): ?>
                <a href="<?php echo base_url('courts/' . $booking['ground_id']); ?>" class="btn btn-success"><i class="fa-solid fa-star"></i> Rate this court</a>
            <?php endif; ?>
        </div>

    </div>
</div>

<script>
(function () {
    function copyReceiptInviteLink() {
        var input = document.getElementById('receiptInviteInput');
        if (!input) return;
        var text = input.value;
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(onCopied).catch(function () { fallback(); });
        } else {
            fallback();
        }
        function fallback() {
            try { input.select(); document.execCommand('copy'); onCopied(); } catch (e) {}
        }
        function onCopied() {
            var label = document.getElementById('receiptCopyLabel');
            if (label) label.textContent = 'Copied';
            setTimeout(function () {
                if (label) label.textContent = 'Copy link';
            }, 2200);
        }
    }

    var input = document.getElementById('receiptInviteInput');
    var btn = document.getElementById('receiptCopyBtn');
    if (input) input.addEventListener('click', function () { input.select(); });
    if (btn) btn.addEventListener('click', copyReceiptInviteLink);
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
