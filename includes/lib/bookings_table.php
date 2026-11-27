<?php
// Shared renderer for the "bookings" data-table used by every role
// (player My Bookings, manager bookings/dashboard, admin bookings).
// Keeps the status/payment badge logic and the money maths in ONE place so the
// player, manager and admin tables can never drift apart again.

/**
 * @param array $rows   Booking rows (must include total_price, discount, amount_paid, status, payment_status).
 * @param array $opts   show_player: bool   show_ground_meta: bool   show_ref: bool
 *                      manager_action: bool  detail_link: bool  drawer: bool  empty_icon/title/sub
 *                      cancel_action: string URL to POST cancel_booking to (admin/manager lists)
 *
 * drawer: opt into the slide-over booking viewer. The link keeps its real href either way,
 *         so it still works with JS off, on middle-click, and for the roles that navigate.
 */
function bookings_table_html(array $rows, array $opts = []): void
{
    $showPlayer = (bool)($opts['show_player'] ?? false);
    $showRef = (bool)($opts['show_ref'] ?? false);
    $managerAction = (bool)($opts['manager_action'] ?? false);
    $playerAction = (bool)($opts['player_action'] ?? (!is_manager() && !is_admin()));
    $detailLink = !array_key_exists('detail_link', $opts) || (bool)$opts['detail_link'];
    $drawer = (bool)($opts['drawer'] ?? false);
    $cancelAction = (string)($opts['cancel_action'] ?? '');
    $bulk = (bool)($opts['bulk'] ?? false);

    if (!$rows) {
        $icon = $opts['empty_icon'] ?? 'fa-regular fa-calendar-xmark';
        $title = $opts['empty_title'] ?? 'Nothing here yet';
        $sub = $opts['empty_sub'] ?? '';
        $url = $opts['empty_url'] ?? '';
        $label = $opts['empty_label'] ?? '';
        $cls = $opts['empty_class'] ?? 'btn btn-primary btn-sm';
        if ($url !== '' && $label !== '') {
            empty_state($icon, $title, $sub, $url, $label, $cls);
        } else {
            empty_state($icon, $title, $sub);
        }
        return;
    }
    ?>
    <div class="table-wrap bookings-table-wrap reveal">
        <table class="data-table">
            <thead>
                <tr>
                    <?php if ($bulk): ?><th class="bulk-col"><input type="checkbox" class="bulk-all" aria-label="Select all bookings"></th><?php endif; ?>
                    <th>Court</th>
                    <?php if ($showPlayer): ?><th>Player</th><?php endif; ?>
                    <th class="col-date">Date</th>
                    <th>Time</th>
                    <th>Status</th>
                    <th class="num">Total</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $b): ?>
                    <?php
                    $netDue = max(0, (float)$b['total_price'] - (float)($b['discount'] ?? 0));
                    $payDue = max(0, $netDue - (float)($b['amount_paid']));
                    $cancelled = $b['status'] === 'cancelled';
                    $canMarkPaid = $managerAction && $b['status'] === 'confirmed'
                        && in_array($b['payment_status'], ['unpaid', 'partial'], true);
                    // Cancel stays hidden for games that already started or are
                    // already cancelled (server re-checks on POST anyway).
                    $canCancel = $cancelAction !== '' && !$cancelled
                        && strtotime($b['booking_date'] . ' ' . $b['start_time']) >= time();
                    $canPay = $playerAction && !$cancelled && $b['status'] === 'confirmed'
                        && in_array($b['payment_status'], ['unpaid', 'partial'], true);

                    // Shared, payment-aware status so My Bookings matches the
                    // homepage and manager/admin lists for the same booking.
                    $st = booking_status_info($b);
                    $statusText = $st['text'];
                    $statusIcon = $st['icon'];
                    $statusClass = booking_status_class($st['key']);

                    // Payment shown once, as the amount still owed under Total
                    // (the pill already names the payment state).
                    if ($cancelled || $payDue <= 0) {
                        $payClass = '';
                        $payText = '';
                    } else {
                        $payClass = $b['payment_status'] === 'partial' ? 'partial' : 'unpaid';
                        $payText = 'Due Rs' . "\u{00A0}" . number_format($payDue, 0);
                    }
                    ?>
                    <tr>
                        <?php if ($bulk): ?>
                            <td class="bulk-col"><input type="checkbox" class="bulk-check" name="ids[]" value="<?php echo (int)$b['id']; ?>" aria-label="Select booking <?php echo e($b['booking_ref'] ?? (string)$b['id']); ?>"></td>
                        <?php endif; ?>
                        <td data-label="Court">
                            <div class="mbt-court">
                                <strong><?php echo e($b['ground_name']); ?></strong>
                                <?php if (!empty($b['location'])): ?>
                                    <span class="muted"><i class="fa-solid fa-location-dot"></i> <?php echo e($b['location']); ?></span>
                                <?php elseif ($showRef && !empty($b['booking_ref'])): ?>
                                    <span class="muted"><?php echo e($b['booking_ref']); ?></span>
                                <?php endif; ?>
                            </div>
                        </td>
                        <?php if ($showPlayer): ?>
                            <td data-label="Player">
                                <div class="mbt-court">
                                    <strong><?php echo e($b['user_name'] ?? ''); ?></strong>
                                    <span class="muted">
                                        <?php if ($showRef && !empty($b['booking_ref'])): ?><?php echo e($b['booking_ref']); ?><?php endif; ?>
                                        <?php if (!empty($b['manager_name'])): ?>
                                            <?php echo $showRef && !empty($b['booking_ref']) ? ' &middot; ' : ''; ?><?php echo e($b['manager_name']); ?>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            </td>
                        <?php endif; ?>
                        <td class="mbt-date" data-label="Date"><?php echo e(date('D, M j', strtotime($b['booking_date']))); ?></td>
                        <td class="mbt-time" data-label="Time"><?php echo e(substr($b['start_time'], 0, 5)); ?> &ndash; <?php echo e(substr($b['end_time'], 0, 5)); ?></td>
                        <td data-label="Status">
                            <span class="status-badge <?php echo $statusClass; ?>"><i class="fa-solid <?php echo $statusIcon; ?>"></i> <?php echo e($statusText); ?></span>
                            <?php /* KEPT (removed per request): the payment flag used to sit in the Status
                                     cell, so payment state was mixed in with booking state. It is now a
                                     sub-label under the Total instead:
                                     <?php if ($payClass !== ''): ?><span class="badge <?php echo $payClass; ?> mb-pay-pill"><?php echo e($payText); ?></span><?php endif; ?>
                            */ ?>
                        </td>
                        <td class="num strong cell-total" data-label="Total">
                            <span class="total-amount">Rs&nbsp;<?php echo number_format($netDue, 0); ?></span>
                            <?php if ((float)($b['discount'] ?? 0) > 0): ?>
                                <span class="muted total-orig" style="font-size:12px;text-decoration:line-through;">Rs&nbsp;<?php echo number_format((float)$b['total_price'], 0); ?></span>
                            <?php endif; ?>
                            <?php if ($payClass !== ''): ?><span class="mb-pay-sub mb-pay-sub--<?php echo e($payClass); ?>">Due&nbsp;Rs&nbsp;<?php echo number_format($payDue, 0); ?></span><?php endif; ?>
                            <?php /* QR proof: the reference the player entered when scanning. */ ?>
                            <?php if (($b['payment_method'] ?? '') === 'qr' && !empty($b['transaction_ref'])): ?>
                                <span class="muted mb-pay-sub mb-pay-sub--qr">QR ref <?php echo e($b['transaction_ref']); ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="mbt-actions" data-label="">
                            <div class="mbt-actions-row">
                                <?php if ($canPay): ?>
                                    <a href="<?php echo base_url('booking/' . (int)$b['id'] . '/payment'); ?>" class="mb-cta mb-cta-pay"><i class="fa-solid fa-wallet"></i> Pay now</a>
                                <?php endif; ?>
                                <?php if ($canMarkPaid): ?>
                                    <?php echo post_action_form(
                                        base_url('manager/bookings'),
                                        'mark_paid',
                                        (string)(int)$b['id'],
                                        '<i class="fa-solid fa-coins"></i> Mark paid',
                                        'mb-cta mb-cta-mark',
                                        'Mark this booking as paid at court?',
                                        'Mark paid',
                                        [],
                                        'Mark as paid?'
                                    ); ?>
                                <?php endif; ?>
                                <?php if ($canCancel): ?>
                                    <?php echo post_action_form(
                                        base_url($cancelAction),
                                        'cancel_booking',
                                        (string)(int)$b['id'],
                                        '<i class="fa-solid fa-ban"></i> Cancel',
                                        'mb-cta mb-cta-cancel',
                                        'Cancel this booking? The player will be notified and any advance refunded.',
                                        'Cancel booking',
                                        [],
                                        'Cancel this booking?'
                                    ); ?>
                                <?php endif; ?>
                                <?php if ($detailLink): ?>
                                    <a href="<?php echo base_url('booking/' . (int)$b['id']); ?>" class="btn btn-outline btn-sm mbt-detail-btn" title="View details"<?php echo $drawer ? ' data-booking-drawer="' . (int)$b['id'] . '"' : ''; ?>><span class="mbt-detail-text">View details</span> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i><span class="sr-only">Details</span></a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}
