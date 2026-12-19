<?php
require_once __DIR__ . '/../config/db.php';
require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['refund_id'])) {
    verify_csrf();
    $refundId = (int)$_POST['refund_id'];
    $status = (string)($_POST['refund_status'] ?? '');
    $note = trim((string)($_POST['note'] ?? ''));
    if (refund_status_update($refundId, $status, (int)$_SESSION['user_id'], $note)) {
        if ($status === 'paid' || $status === 'rejected') {
            $row = $conn->prepare(
                'SELECT r.user_id, r.amount, b.booking_ref FROM refunds r
                 JOIN bookings b ON b.id = r.booking_id WHERE r.id = ?'
            );
            $row->bind_param('i', $refundId);
            $row->execute();
            $info = $row->get_result()->fetch_assoc();
            $row->close();
            if ($info) {
                notify_user(
                    (int)$info['user_id'],
                    'Refund ' . ($status === 'paid' ? 'sent' : 'declined'),
                    $status === 'paid'
                        ? 'Rs ' . number_format((float)$info['amount'], 0) . ' refunded for booking ' . $info['booking_ref'] . '.'
                        : 'Your refund request for booking ' . $info['booking_ref'] . ' was declined. Contact support if you need help.',
                    'fa-rotate-left',
                    'my-bookings'
                );
            }
        }
        set_flash('success', 'Refund updated to ' . $status . '.');
    } else {
        set_flash_error('Could not update that refund.', 'It may already be paid.', 'Refresh the refunds list.', 'admin/refunds');
    }
    redirect_self();
}

$status = trim((string)($_GET['status'] ?? 'pending'));
if (!in_array($status, ['pending', 'approved', 'paid', 'rejected', 'all'], true)) {
    $status = 'pending';
}
$refunds = refunds_for_admin($status);

$page_title = 'Refunds';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head dash-page-head">
    <a href="<?php echo base_url('admin/dashboard'); ?>" class="page-back-arrow" data-back aria-label="Back to dashboard"><i class="fa-solid fa-arrow-left"></i></a>
    <div class="dash-head-main">
        <h1 class="page-title">Refund ledger</h1>
        <p class="muted">Every paid cancellation creates a pending refund. Approve it, mark it paid, or decline it here.</p>
    </div>
</div>

<nav class="subtabs" aria-label="Refund status">
    <?php foreach (['pending', 'approved', 'paid', 'rejected', 'all'] as $tab): ?>
        <a class="subtab <?php echo $status === $tab ? 'is-active' : ''; ?>" href="<?php echo base_url('admin/refunds?status=' . $tab); ?>">
            <?php echo e(ucfirst($tab)); ?>
        </a>
    <?php endforeach; ?>
</nav>

<?php if (!$refunds): ?>
    <?php empty_state('fa-solid fa-rotate-left', 'No refunds here', 'Paid cancellations will appear in this ledger.'); ?>
<?php else: ?>
    <div class="table-wrap reveal">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Booking</th>
                    <th>Player</th>
                    <th>Court</th>
                    <th>Match</th>
                    <th class="num">Amount</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($refunds as $r): ?>
                    <tr>
                        <td data-label="Booking"><strong><?php echo e($r['booking_ref']); ?></strong><span class="muted"><br><?php echo e($r['reason']); ?></span></td>
                        <td data-label="Player"><?php echo e($r['user_name']); ?><span class="muted"><br><?php echo e($r['user_email']); ?></span></td>
                        <td data-label="Court"><?php echo e($r['ground_name']); ?></td>
                        <td data-label="Match"><?php echo e(date('D, M j', strtotime($r['booking_date']))); ?><span class="muted"><br><?php echo e(substr($r['start_time'], 0, 5)); ?></span></td>
                        <td class="num strong" data-label="Amount">Rs <?php echo number_format((float)$r['amount'], 0); ?></td>
                        <td data-label="Status"><span class="status-badge"><?php echo e(ucfirst($r['status'])); ?></span></td>
                        <td data-label="">
                            <form method="post" action="" class="d-inline">
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="refund_id" value="<?php echo (int)$r['id']; ?>">
                                <input type="text" name="note" maxlength="255" placeholder="Note (optional)" aria-label="Refund note">
                                <?php if (in_array($r['status'], ['pending', 'approved'], true)): ?>
                                    <?php if ($r['status'] === 'pending'): ?>
                                        <button class="btn btn-outline btn-sm" name="refund_status" value="approved">Approve</button>
                                    <?php endif; ?>
                                    <button class="btn btn-primary btn-sm" name="refund_status" value="paid">Mark paid</button>
                                    <button class="btn btn-danger btn-sm" name="refund_status" value="rejected">Decline</button>
                                <?php else: ?>
                                    <span class="muted">No further actions</span>
                                <?php endif; ?>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
