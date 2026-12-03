<?php
require_once __DIR__ . '/../config/db.php';

require_player();

$booking_id = (int)($_GET['id'] ?? ($_GET['booking_id'] ?? 0));
if ($booking_id <= 0) {
    redirect('my-bookings');
}

$stmt = $conn->prepare(
    'SELECT b.*, g.name AS ground_name, g.location, g.address, g.court_number, g.capacity, g.image, g.manager_id,
            u.name AS user_name, u.email AS user_email, u.phone AS user_phone
     FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     JOIN users u ON u.id = b.user_id
     WHERE b.id = ?'
);
$stmt->bind_param('i', $booking_id);
$stmt->execute();
$b = $stmt->get_result()->fetch_assoc();

if (!$b) {
    http_error_page(404, 'Booking not found', 'We could not find the booking confirmation you were looking for.', 'View Bookings', 'my-bookings');
}

// Ownership / authorization verification
$isOwner = (int)$b['user_id'] === (int)$_SESSION['user_id'];
$isAdmin = ($_SESSION['role'] ?? '') === 'admin';
// A manager only sees confirmations for their own courts, not every booking.
$isManager = ($_SESSION['role'] ?? '') === 'manager'
    && (int)($b['manager_id'] ?? 0) === (int)$_SESSION['user_id'];

if (!$isOwner && !$isAdmin && !$isManager) {
    http_error_page(403, 'Access denied', 'You do not have permission to view this booking confirmation.');
}

$netTotal = round((float)$b['total_price'] - (float)$b['discount'], 2);
$isPaid = ($b['payment_status'] === 'paid');
$isPartial = ($b['payment_status'] === 'partial');
$isAtCourt = ($b['payment_method'] === 'at_court');
$isQr = ($b['payment_method'] === 'qr');

$refCode = !empty($b['booking_ref']) ? $b['booking_ref'] : ('GS-' . str_pad($b['id'], 6, '0', STR_PAD_LEFT));
$courtName = !empty($b['court_number']) ? $b['court_number'] : 'Pitch 1';
$durationHours = max(1, round((strtotime($b['end_time']) - strtotime($b['start_time'])) / 3600, 1));
$matchUrl = absolute_url('match?token=' . urlencode(booking_public_token((int)$b['id'])));

$page_title = 'Booking Confirmed · ' . $b['ground_name'];
$page_description = 'Your futsal booking at ' . $b['ground_name'] . ' is confirmed. Review your match details and match pass on GoalSpace.';
require __DIR__ . '/../includes/header.php';
?>

<div class="container ty-container reveal">
    <div class="ty-card">
        <div class="ty-check-wrap" aria-hidden="true">
            <svg class="ty-check-svg" viewBox="0 0 52 52">
                <circle class="ty-check-circle" cx="26" cy="26" r="23" fill="none" />
                <path class="ty-check-path" fill="none" d="M15 27l8 8 14-14" />
            </svg>
        </div>

        <h1 class="ty-title">Booking confirmed</h1>
        <p class="ty-booking-id">Booking ID: <strong class="ty-id-code"><?php echo e($refCode); ?></strong></p>

        <div class="ty-details-flow">
            <div class="ty-grid">
                <div class="ty-grid-item">
                    <span class="ty-label">Date &amp; time</span>
                    <span class="ty-val"><strong><?php echo date('D, M j, Y', strtotime($b['booking_date'])); ?></strong></span>
                    <span class="ty-sub"><?php echo substr($b['start_time'], 0, 5); ?> &ndash; <?php echo substr($b['end_time'], 0, 5); ?> (<?php echo $durationHours; ?> hr)</span>
                </div>

                <div class="ty-grid-item">
                    <span class="ty-label">Pitch &amp; reference</span>
                    <span class="ty-val"><strong><?php echo e($courtName); ?></strong></span>
                    <span class="ty-sub ty-ref-sub">ID: <strong><?php echo e($refCode); ?></strong></span>
                </div>

                <div class="ty-grid-item">
                    <span class="ty-label">Venue location</span>
                    <span class="ty-val"><strong><?php echo e($b['ground_name']); ?></strong></span>
                    <span class="ty-sub"><?php echo e($b['location']); ?></span>
                </div>

                <div class="ty-grid-item">
                    <span class="ty-label">Total amount</span>
                    <span class="ty-val ty-price">Rs <?php echo number_format($netTotal, 0); ?></span>
                    <span class="ty-sub">
                        <?php if ($isPaid): ?>
                            Paid in full
                        <?php elseif ($isPartial): ?>
                            20% advance paid
                        <?php elseif ($isQr): ?>
                            Verification pending
                        <?php else: ?>
                            Pay at counter
                        <?php endif; ?>
                    </span>
                </div>
            </div>
        </div>

        <div class="ty-actions">
            <button type="button" class="btn btn-outline ty-btn-share" id="tyShareMatchBtn" data-url="<?php echo e($matchUrl); ?>">
                <i class="fa-solid fa-share-nodes"></i> Share with team
            </button>
            <a href="<?php echo base_url('booking/' . (int)$b['id']); ?>" class="btn btn-primary ty-btn-primary">
                <i class="fa-regular fa-file-lines"></i> View booking details
            </a>
        </div>

        <div class="ty-foot">
            <a href="<?php echo base_url('courts'); ?>" class="ty-foot-link">
                <i class="fa-solid fa-arrow-left"></i> Book another court
            </a>
            <a href="<?php echo base_url('my-bookings'); ?>" class="ty-foot-link">
                My bookings <i class="fa-solid fa-arrow-right"></i>
            </a>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var shareBtn = document.getElementById('tyShareMatchBtn');
    if (shareBtn) {
        shareBtn.addEventListener('click', function() {
            var url = this.getAttribute('data-url');
            if (navigator.share) {
                navigator.share({
                    title: 'Futsal match at <?php echo e(addslashes($b['ground_name'])); ?>',
                    text: 'Join our futsal match at <?php echo e(addslashes($b['ground_name'])); ?> on <?php echo date('M j', strtotime($b['booking_date'])); ?>!',
                    url: url
                }).catch(function() {});
            } else if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(function() {
                    shareBtn.innerHTML = '<i class="fa-solid fa-check"></i> <span>Link copied</span>';
                    setTimeout(function() {
                        shareBtn.innerHTML = '<i class="fa-solid fa-share-nodes"></i> <span>Share with team</span>';
                    }, 2000);
                });
            }
        });
    }
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
