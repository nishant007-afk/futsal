<?php
require_once __DIR__ . '/../config/db.php';
require_manager();

$managerId = (int)$_SESSION['user_id'];
$sub = manager_subscription($managerId);
$status = subscription_status($managerId);

// Invoice history + lifetime totals for the Recent Invoices table.
// The helper's $limit param caps the table; the summary count powers the
// "Showing X of Y" line so a long history can't look like a short one.
$invoiceListLimit = 12;
$invoices = manager_subscription_payments($managerId, $invoiceListLimit);
$invoiceSummary = manager_subscription_payment_summary($managerId);

// Venue checkout QR codes, one per court, for the QR dialog.
$qrGrounds = $conn->query(
    'SELECT id, name, payment_qr FROM grounds
     WHERE manager_id = ' . $managerId . ' AND payment_qr IS NOT NULL AND payment_qr <> \'\'
     ORDER BY name ASC'
)->fetch_all(MYSQLI_ASSOC);

$firstGround = $conn->query('SELECT id FROM grounds WHERE manager_id = ' . $managerId . ' ORDER BY id ASC LIMIT 1')->fetch_assoc();
$editQrUrl = $firstGround ? base_url('manager/grounds?edit=' . (int)$firstGround['id'] . '&tab=media') : base_url('manager/grounds?add=1&tab=media');

// "I Have Paid" details (setup + renewal reports). record_subscription_payment()
// in includes/lib/settings_fees.php is the ADMIN confirmation step (admin/settlements.php
// re-derives the channel and the period and stamps CURDATE), so a manager self-report
// cannot call it directly. The reference, date and amount therefore ride along in BOTH
// the admin announcement and the manager's own receipt notification, and the admin
// re-enters them when confirming in Settlements.
$subPayErrors = [];
$subPayOld = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $setupReport = isset($_POST['request_setup_payment']) && $sub && $sub['setup_paid_at'] === null;
    $renewReport = isset($_POST['request_renew']) && $sub && !$setupReport;
    if ($setupReport || $renewReport) {
        $payRef = trim((string)($_POST['txn_ref'] ?? ''));
        $payDate = trim((string)($_POST['payment_date'] ?? ''));
        $payAmountRaw = trim((string)($_POST['amount_paid'] ?? ''));
        $subPayOld = ['txn_ref' => $payRef, 'payment_date' => $payDate, 'amount_paid' => $payAmountRaw];

        if ($payRef === '') {
            $subPayErrors['txn_ref'] = 'Enter the transaction reference from your payment receipt.';
        } elseif (mb_strlen($payRef) > 80) {
            $subPayErrors['txn_ref'] = 'Transaction reference is too long (max 80 characters).';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $payDate)
            || DateTime::createFromFormat('Y-m-d', $payDate)->format('Y-m-d') !== $payDate) {
            $subPayErrors['payment_date'] = 'Pick the date you made the payment.';
        } elseif ($payDate > date('Y-m-d')) {
            $subPayErrors['payment_date'] = 'The payment date can\'t be in the future.';
        }
        if ($payAmountRaw === '' || !is_numeric($payAmountRaw) || (float)$payAmountRaw <= 0) {
            $subPayErrors['amount_paid'] = 'Enter the amount you paid (greater than zero).';
        }

        if (!$subPayErrors) {
            $payAmount = round((float)$payAmountRaw, 2);
            $payDatePretty = date('M j, Y', strtotime($payDate));
            $payLine = 'Paid Rs ' . number_format($payAmount, 2) . ' on ' . $payDatePretty . ' (ref ' . $payRef . ').';
            if ($setupReport) {
                notify_announcement(
                    'Setup fee payment request',
                    'Manager #' . $managerId . ' paid the setup fee of ' . format_price((float)$sub['setup_fee']) . ' and requests activation. ' . $payLine . ' Review in Settlements.',
                    'admins',
                    false
                );
                notify_user($managerId, 'Setup payment recorded', 'We received your setup fee request: ' . $payLine . ' An admin will activate your courts shortly.', 'fa-circle-check', 'manager/subscription');
                set_flash('success', 'Payment request sent (ref ' . $payRef . '). Your courts will go live once the admin confirms the setup fee.');
            } else {
                notify_announcement(
                    'Subscription renewal request',
                    'Manager #' . $managerId . ' paid the monthly fee of ' . format_price((float)$sub['monthly_fee']) . ' and requests renewal. ' . $payLine . ' Review in Settlements.',
                    'admins',
                    false
                );
                notify_user($managerId, 'Renewal payment recorded', 'We received your renewal request: ' . $payLine . ' An admin will review and extend your subscription period shortly.', 'fa-calendar-check', 'manager/subscription');
                set_flash('success', 'Renewal request sent (ref ' . $payRef . '). Courts remain active while an admin confirms your payment.');
            }
            redirect('manager/subscription');
        }
        // Errors: fall through and re-render with inline errors + the entered values.
    } else {
        set_flash('info', 'No action taken.');
        redirect('manager/subscription');
    }
}

$page_title = 'Subscription & billing';
require __DIR__ . '/../includes/header.php';

// Calculate days remaining in period if active
$daysRemaining = 0;
if ($sub && !empty($sub['period_end'])) {
    $now = new DateTime();
    $end = new DateTime($sub['period_end']);
    $diff = $now->diff($end);
    $daysRemaining = $now < $end ? (int)$diff->format('%a') : 0;
}
?>

<div class="page-head dash-page-head">
    <a href="<?php echo base_url('manager/dashboard'); ?>" class="page-back-arrow" data-back aria-label="Back to dashboard"><i class="fa-solid fa-arrow-left"></i></a>
    <div class="dash-head-main">
        <div>
            <h1 class="page-title">Subscription &amp; billing</h1>
        </div>
        <div class="actions">
            <a href="<?php echo base_url('manager/grounds'); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-store"></i> My courts</a>
            <a href="<?php echo base_url('manager/bookings'); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-list-check"></i> Bookings</a>
        </div>
    </div>
</div>

<?php if (!empty(get_flash())): render_inline(get_flash()); endif; ?>

<?php
// Expiry nudge: with a week or less left, surface the renewal before the manager
// has to hunt for it. The Renew button reveals the (normally hidden) renewal panel.
$subNudgeDays = ($sub && $status['active'] && !empty($sub['period_end']) && $daysRemaining <= 7) ? $daysRemaining : -1;
if ($subNudgeDays >= 0):
    $nudgeWhen = $subNudgeDays === 0
        ? 'expires today'
        : 'expires in ' . $subNudgeDays . ' day' . ($subNudgeDays === 1 ? '' : 's');
?>
    <div class="notice notice-warning reveal sub-expiry-nudge" role="status">
        <i class="fa-solid fa-hourglass-half" aria-hidden="true"></i>
        <span><strong>Renew soon:</strong> Your subscription <?php echo $nudgeWhen; ?> (<?php echo e(date('M j, Y', strtotime($sub['period_end']))); ?>). Renew now to keep your courts live and bookable for players.</span>
        <span class="notice-action">
            <button type="button" class="btn btn-primary btn-sm" id="btnNudgeRenew"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i> Renew</button>
        </span>
    </div>
<?php endif; ?>

<div class="sub-layout">
    <?php if ($sub): ?>
        <!-- Hero Subscription Card -->
        <div class="sub-hero-card">
            <div class="shc-header">
                <div class="shc-badge-group">
                    <span class="shc-plan-name"><i class="fa-solid fa-crown text-amber"></i> Venue partner tier</span>
                    <span class="badge <?php echo $status['active'] ? 'badge-confirmed' : 'badge-cancelled'; ?>">
                        <i class="fa-solid <?php echo $status['active'] ? 'fa-circle-check' : 'fa-circle-exclamation'; ?>"></i>
                        <?php echo e($status['label']); ?>
                    </span>
                </div>
                <div class="shc-pricing">
                    <span class="shc-price-val"><?php echo format_price((float)$sub['monthly_fee']); ?></span>
                    <span class="shc-price-period">/ month</span>
                </div>
            </div>

            <!-- Key Subscription Metrics -->
            <div class="sub-metrics-grid">
                <div class="sub-metric-box">
                    <span class="smb-label">Monthly rate</span>
                    <strong class="smb-value"><?php echo format_price((float)$sub['monthly_fee']); ?></strong>
                    <span class="smb-hint">Flat subscription fee</span>
                </div>
                <div class="sub-metric-box">
                    <span class="smb-label">Setup fee</span>
                    <strong class="smb-value"><?php echo $sub['setup_paid_at'] ? '<span class="text-green"><i class="fa-solid fa-check"></i> Paid</span>' : '<span class="text-red">Unpaid</span>'; ?></strong>
                    <span class="smb-hint"><?php echo $sub['setup_paid_at'] ? date('M j, Y', strtotime($sub['setup_paid_at'])) : format_price((float)$sub['setup_fee']) . ' one-time'; ?></span>
                </div>
                <div class="sub-metric-box">
                    <span class="smb-label">Current period</span>
                    <strong class="smb-value"><?php echo $sub['period_start'] ? date('M j', strtotime($sub['period_start'])) : '-'; ?> &ndash; <?php echo $sub['period_end'] ? date('M j, Y', strtotime($sub['period_end'])) : '-'; ?></strong>
                    <span class="smb-hint">Active billing cycle</span>
                </div>
                <div class="sub-metric-box">
                    <span class="smb-label">Status &amp; expiry</span>
                    <strong class="smb-value <?php echo $status['active'] ? 'text-green' : 'text-red'; ?>">
                        <?php if ($status['active']): ?>
                            <?php echo $daysRemaining > 0 ? $daysRemaining . ' days left' : 'Renews today'; ?>
                        <?php else: ?>
                            Expired
                        <?php endif; ?>
                    </strong>
                    <span class="smb-hint"><?php echo $status['active'] ? 'Renews ' . ($sub['period_end'] ? date('M j, Y', strtotime($sub['period_end'])) : 'soon') : 'Renew to reactivate'; ?></span>
                </div>
            </div>

            <?php if ($status['key'] === 'setup_pending'): ?>
                <div class="notice notice-warning mt-14 mb-14">
                    <i class="fa-solid fa-circle-exclamation"></i>
                    <span><strong>Setup fee required:</strong> Pay the one-time onboarding fee of <?php echo format_price((float)$sub['setup_fee']); ?> to activate court bookings.</span>
                </div>
            <?php elseif ($status['key'] === 'overdue'): ?>
                <div class="notice notice-error mt-14 mb-14">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                    <span><strong>Subscription overdue:</strong> Courts are hidden from search results. Pay the monthly fee of <?php echo format_price((float)$sub['monthly_fee']); ?> to resume live bookings.</span>
                </div>
            <?php endif; ?>

            <!-- Action Buttons Toolbar
                 KEPT (removed per request): "Platform Payment Details" toggled an inline panel and
                 "Venue Checkout QR" navigated away to manager/grounds.php#panel-media, losing the
                 billing context. Both are now in-page <dialog> overlays; only Renew stays inline
                 because it is a real form submission.
            <div class="sub-actions-bar">
                <button type="button" class="btn btn-primary" id="btnToggleRenew">
                    <i class="fa-solid fa-arrows-rotate"></i> <?php echo $status['active'] ? 'Extend / Renew Subscription' : 'Pay & Reactivate Account'; ?>
                </button>
                <button type="button" class="btn btn-outline" id="btnTogglePayInfo">
                    <i class="fa-solid fa-building-columns"></i> Platform Payment Details
                </button>
                <a href="<?php echo base_url('manager/grounds.php#panel-media'); ?>" class="btn btn-outline">
                    <i class="fa-solid fa-qrcode"></i> Venue Checkout QR
                </a>
                <a href="<?php echo base_url('faq'); ?>" class="btn btn-ghost">
                    <i class="fa-solid fa-circle-question"></i> Billing FAQ
                </a>
            </div>
            -->
            <div class="sub-actions-bar">
                <button type="button" class="btn btn-primary" id="btnToggleRenew">
                    <i class="fa-solid fa-arrows-rotate"></i> <?php echo $status['active'] ? 'Extend / renew subscription' : 'Pay & reactivate account'; ?>
                </button>
                <button type="button" class="btn btn-outline" data-open-dialog="dlgPayInfo">
                    <i class="fa-solid fa-building-columns"></i> Platform payment details
                </button>
                <button type="button" class="btn btn-outline" data-open-dialog="dlgQr">
                    <i class="fa-solid fa-qrcode"></i> Venue checkout QR
                </button>
                <a href="<?php echo base_url('faq#cat-subscription'); ?>" class="btn btn-ghost">
                    <i class="fa-solid fa-circle-question"></i> Billing FAQ
                </a>
            </div>

            <!-- Collapsible: Renewal & Payment Request Form -->
            <div class="sub-expand-panel" id="panelRenew" <?php echo ($status['key'] === 'overdue' || $status['key'] === 'setup_pending' || $subPayErrors) ? '' : 'hidden'; ?>>
                <div class="sep-header">
                    <h4><i class="fa-solid fa-receipt"></i> Submit payment notification</h4>
                    <p>Transfer the fee via eSewa, Khalti, or Bank, then confirm below for admin verification.</p>
                </div>
                <form method="post" action="" class="sep-form" novalidate>
                    <?php echo csrf_field(); ?>
                    <!-- Payment details the admin verifies in Settlements. Shared by the
                         setup and renewal variants below (only the due amount differs). -->
                    <div class="sub-pay-details">
                        <div class="form-group<?php echo has_error($subPayErrors, 'txn_ref'); ?>">
                            <label for="subTxnRef">Transaction reference <span class="req">*</span></label>
                            <input type="text" id="subTxnRef" name="txn_ref" maxlength="80" value="<?php echo e(old_value($subPayOld, 'txn_ref')); ?>" placeholder="e.g. eSewa/Khalti serial no." autocomplete="off">
                            <?php field_error($subPayErrors, 'txn_ref'); ?>
                        </div>
                        <div class="sub-pay-row">
                            <div class="form-group<?php echo has_error($subPayErrors, 'payment_date'); ?>">
                                <label for="subPayDate">Payment date <span class="req">*</span></label>
                                <input type="date" id="subPayDate" name="payment_date" max="<?php echo date('Y-m-d'); ?>" value="<?php echo e(old_value($subPayOld, 'payment_date', date('Y-m-d'))); ?>">
                                <?php field_error($subPayErrors, 'payment_date'); ?>
                            </div>
                            <div class="form-group<?php echo has_error($subPayErrors, 'amount_paid'); ?>">
                                <label for="subPayAmount">Amount paid (Rs) <span class="req">*</span></label>
                                <input type="number" id="subPayAmount" name="amount_paid" step="0.01" min="0" value="<?php echo e(old_value($subPayOld, 'amount_paid', $status['key'] === 'setup_pending' ? (string)$sub['setup_fee'] : (string)$sub['monthly_fee'])); ?>">
                                <?php field_error($subPayErrors, 'amount_paid'); ?>
                            </div>
                        </div>
                    </div>
                    <?php if ($status['key'] === 'setup_pending'): ?>
                        <div class="form-group mb-12">
                            <label>Amount to pay</label>
                            <input type="text" value="<?php echo format_price((float)$sub['setup_fee']); ?> (One-time Setup Fee)" disabled>
                        </div>
                        <button type="submit" name="request_setup_payment" value="1" class="btn btn-primary">
                            <i class="fa-solid fa-file-invoice-dollar"></i> Submit setup fee notification
                        </button>
                    <?php else: ?>
                        <div class="form-group mb-12">
                            <label>Amount to pay</label>
                            <input type="text" value="<?php echo format_price((float)$sub['monthly_fee']); ?> (1 Month Extension)" disabled>
                        </div>
                        <button type="submit" name="request_renew" value="1" class="btn btn-primary">
                            <i class="fa-solid fa-calendar-check"></i> Submit renewal notification
                        </button>
                    <?php endif; ?>
                </form>
            </div>

            <!-- Collapsible: Official Platform Bank / Digital Wallet Credentials
                 KEPT (removed per request): this was an inline expanding panel toggled by
                 #btnTogglePayInfo. The same markup now lives in the <dialog id="dlgPayInfo">
                 at the end of the page, so nothing is fetched or lost when it opens.
            <div class="sub-expand-panel" id="panelPayInfo" hidden>
                <div class="sep-header">
                    <h4><i class="fa-solid fa-wallet"></i> GoalSpace Platform Accounts for Subscription Settlement</h4>
                    <p>Use any of the official methods below and mention your court or manager name in the remarks.</p>
                </div>
                <div class="payment-methods-grid">
                    <div class="pay-method-card">
                        <div class="pm-head"><i class="fa-solid fa-mobile-screen-button text-green"></i> <strong>eSewa / Khalti</strong></div>
                        <p class="pm-data">ID: <code>9800000000</code></p>
                        <p class="pm-note">Name: GoalSpace Sports Pvt. Ltd.</p>
                    </div>
                    <div class="pay-method-card">
                        <div class="pm-head"><i class="fa-solid fa-building-columns text-emerald"></i> <strong>Bank Transfer</strong></div>
                        <p class="pm-data">Global IME Bank &middot; Current A/C</p>
                        <p class="pm-note">A/C: <code>01201010009988</code> &middot; Kathmandu Branch</p>
                    </div>
                    <div class="pay-method-card">
                        <div class="pm-head"><i class="fa-solid fa-clock text-amber"></i> <strong>Verification Timeline</strong></div>
                        <p class="pm-data">Confirmed within 2 hours</p>
                        <p class="pm-note">Need instant help? Contact admin via <a href="<?php echo base_url('contact'); ?>">Support</a></p>
                    </div>
                </div>
            </div>
            -->
        </div>

        <!-- Recent Invoices / Payment History
             KEPT (removed per request): the four marketing cards below ("Included in Your
             Partner Tier") were static sales copy sitting on the billing page, where managers
             come to reconcile payments. They are kept here in full and can be restored.
        <div class="sub-features-section">
            <h3 class="section-title">Included in Your Partner Tier</h3>
            <div class="sub-features-grid">
                <div class="sub-feature-card">
                    <div class="sfc-icon"><i class="fa-solid fa-layer-group"></i></div>
                    <h4>Unlimited Court Management</h4>
                    <p>List and organize all pitches, indoor turfs, and court variants under a unified manager dashboard.</p>
                </div>
                <div class="sub-feature-card">
                    <div class="sfc-icon"><i class="fa-solid fa-percent"></i></div>
                    <h4>0% Booking Commission</h4>
                    <p>Keep 100% of player payments. Direct on-site cash and your own custom QR collections incur zero fees.</p>
                </div>
                <div class="sub-feature-card">
                    <div class="sfc-icon"><i class="fa-solid fa-bolt"></i></div>
                    <h4>Real-time Slot Engine</h4>
                    <p>Automatic collision prevention prevents double-bookings, with customizable interval durations and blackout dates.</p>
                </div>
                <div class="sub-feature-card">
                    <div class="sfc-icon"><i class="fa-solid fa-chart-line"></i></div>
                    <h4>Revenue & Analytics</h4>
                    <p>Track occupancy rates, popular game hours, customer contact lists, and export comprehensive booking records.</p>
                </div>
            </div>
        </div>
        -->
        <div class="sub-invoices-section">
            <div class="sub-invoices-head">
                <h3 class="section-title">Recent invoices</h3>
                <div class="sub-invoices-meta">
                    <span class="muted"><?php echo (int)$invoiceSummary['count']; ?> invoice<?php echo $invoiceSummary['count'] === 1 ? '' : 's'; ?></span>
                    <span class="strong"><?php echo format_price($invoiceSummary['total']); ?> paid</span>
                    <?php if (count($invoices) < (int)$invoiceSummary['count']): ?>
                        <span class="muted sub-invoices-showing">Showing the <?php echo count($invoices); ?> most recent of <?php echo (int)$invoiceSummary['count']; ?></span>
                    <?php endif; ?>
                </div>
            </div>

            <div class="table-wrap">
                <table class="invoice-table">
                    <thead>
                        <tr>
                            <th>Invoice</th>
                            <th>Date</th>
                            <th>Coverage period</th>
                            <th>Payment method</th>
                            <th class="num">Amount</th>
                            <th style="text-align:right;">Receipt</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!$invoices): ?>
                            <tr>
                                <td colspan="6" class="muted table-empty">
                                    <i class="fa-solid fa-receipt"></i>
                                    No invoices yet. An invoice is issued automatically when an admin
                                    confirms your setup fee or a renewal.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($invoices as $inv): ?>
                                <tr>
                                    <td data-label="Invoice">
                                        <div class="inv-col-main">
                                            <div class="inv-title-line">
                                                <code class="inv-code"><?php echo e($inv['receipt_no']); ?></code>
                                                <span class="badge <?php echo $inv['kind'] === 'setup' ? 'badge-pending' : 'badge-confirmed'; ?>">
                                                    <?php echo e(subscription_kind_label($inv['kind'])); ?>
                                                </span>
                                            </div>
                                            <?php if (!empty($inv['txn_ref'])): ?>
                                                <span class="inv-sub-ref" title="Transaction reference">
                                                    <i class="fa-solid fa-hashtag" aria-hidden="true"></i> <?php echo e($inv['txn_ref']); ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td data-label="Date">
                                        <span class="inv-date"><?php echo e(date('M j, Y', strtotime($inv['paid_at']))); ?></span>
                                    </td>
                                    <td data-label="Coverage Period">
                                        <?php if (!empty($inv['period_start']) && !empty($inv['period_end'])): ?>
                                            <span class="inv-period">
                                                <i class="fa-regular fa-calendar" aria-hidden="true"></i>
                                                <?php echo e(date('M j', strtotime($inv['period_start']))); ?> &ndash; <?php echo e(date('M j, Y', strtotime($inv['period_end']))); ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="muted">&mdash;</span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Payment Method">
                                        <span class="inv-channel">
                                            <i class="fa-solid fa-wallet" aria-hidden="true"></i>
                                            <?php echo e(subscription_channel_label($inv['channel'])); ?>
                                        </span>
                                    </td>
                                    <td class="num" data-label="Amount">
                                        <span class="inv-amount"><?php echo format_price((float)$inv['amount']); ?></span>
                                    </td>
                                    <td data-label="Receipt" style="text-align:right;">
                                        <a class="btn btn-outline btn-xs inv-pdf-btn"
                                           href="<?php echo base_url('manager/invoice-pdf?no=' . rawurlencode($inv['receipt_no'])); ?>"
                                           target="_blank" rel="noopener">
                                            <i class="fa-solid fa-file-pdf"></i> Download PDF
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php else: ?>
        <div class="empty reveal">
            <span class="big"><i class="fa-solid fa-receipt"></i></span>
            <h3>No Active Subscription Record</h3>
            <p>Your account is registered as a manager. Please contact the platform administration to activate your partner tier.</p>
            <a href="<?php echo base_url('contact'); ?>" class="btn btn-primary btn-sm mt-12">Contact Platform Admin</a>
        </div>
    <?php endif; ?>
</div>

<style>
.sub-layout {
    display: flex;
    flex-direction: column;
    gap: 32px;
    margin-top: 14px;
    margin-bottom: 40px;
}
.sub-hero-card {
    background: var(--bg);
    border: 1px solid var(--line);
    border-radius: var(--r-lg);
    padding: 28px;
    box-shadow: var(--s1);
}
.shc-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 16px;
    padding-bottom: 20px;
    border-bottom: 1px solid var(--line);
}
.shc-badge-group {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}
.shc-plan-name {
    font-size: 1.125rem;
    font-weight: 600;
    color: var(--ink);
    letter-spacing: -0.01em;
    display: inline-flex;
    align-items: center;
    gap: 8px;
}
.shc-pricing {
    display: flex;
    align-items: baseline;
    gap: 4px;
}
.shc-price-val {
    font-size: 1.75rem;
    font-weight: 600;
    color: var(--ink);
    letter-spacing: -0.02em;
    font-variant-numeric: tabular-nums;
}
.shc-price-period {
    font-size: 0.88rem;
    color: var(--ink-3);
    font-weight: 500;
}
.sub-metrics-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 12px;
    margin-top: 20px;
    margin-bottom: 20px;
}
.sub-metric-box {
    background: var(--bg-soft);
    border: 1px solid var(--line);
    border-radius: var(--r-md);
    padding: 16px;
    display: flex;
    flex-direction: column;
    gap: 4px;
}
.smb-label {
    font-size: 0.8125rem;
    font-weight: 500;
    text-transform: none;
    letter-spacing: 0;
    color: var(--muted);
}
.smb-value {
    font-size: 1.125rem;
    font-weight: 600;
    color: var(--ink);
    font-variant-numeric: tabular-nums;
}
.smb-hint {
    font-size: 0.76rem;
    color: var(--ink-3);
}
.sub-actions-bar {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    padding-top: 18px;
    border-top: 1px solid var(--line);
}
.sub-expand-panel {
    background: var(--bg-soft);
    border: 1px solid var(--line);
    border-radius: var(--r-md);
    padding: 22px;
    margin-top: 20px;
    animation: fadeInTab 0.18s ease;
}
/* "I Have Paid" details: reference / date / amount shared by both form variants */
.sub-pay-details {
    margin-bottom: 16px;
}
.sub-pay-details .form-group {
    margin-bottom: 12px;
}
.sub-pay-details label {
    display: block;
    font-size: 0.85rem;
    font-weight: 700;
    margin-bottom: 6px;
    color: var(--ink);
}
.sub-pay-details input {
    width: 100%;
    height: 44px;
    box-sizing: border-box;
    border: 1px solid var(--line);
    border-radius: var(--r);
    padding: 0 12px;
    background: var(--bg);
    color: var(--ink);
    font: inherit;
    font-weight: 600;
}
.sub-pay-details input:focus {
    border-color: var(--brand);
    outline: none;
    box-shadow: 0 0 0 3px color-mix(in srgb, var(--brand) 16%, transparent);
}
.sub-pay-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 12px;
}
@media (max-width: 480px) {
    .sub-pay-row {
        grid-template-columns: 1fr;
    }
}
/* Copy buttons next to the platform account numbers */
.sub-copy-btn {
    margin-left: 6px;
    vertical-align: middle;
}
/* Expiry nudge: keep the Renew button pinned to the right edge of the notice */
.sub-expiry-nudge {
    margin: 0 0 16px;
}
.sub-invoices-showing {
    font-size: 0.78rem;
}
.sep-header h4 {
    margin: 0 0 4px 0;
    font-size: 1.05rem;
    color: var(--ink);
}
.sep-header p {
    margin: 0 0 16px 0;
    font-size: 0.85rem;
    color: var(--ink-3);
}
.sep-form {
    max-width: 440px;
}
.payment-methods-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 14px;
}
.pay-method-card {
    background: var(--bg);
    border: 1px solid var(--line);
    border-radius: var(--r-md);
    padding: 14px 16px;
    font-size: 0.85rem;
}
.pm-head {
    margin-bottom: 6px;
    font-size: 0.95rem;
    color: var(--ink);
    display: flex;
    align-items: center;
    gap: 6px;
}
.pm-data {
    margin: 0 0 4px 0;
    font-weight: 600;
    color: var(--ink);
}
.pm-note {
    margin: 0;
    color: var(--ink-3);
    font-size: 0.8rem;
}
.sub-features-section {
    margin-top: 10px;
}
.section-title {
    font-size: 1.125rem;
    font-weight: 600;
    color: var(--ink);
    margin: 0 0 12px;
    letter-spacing: -0.01em;
}
.sub-features-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
    gap: 18px;
}
.sub-feature-card {
    background: var(--bg);
    border: 1px solid var(--line);
    border-radius: var(--r-lg);
    padding: 20px;
    display: flex;
    flex-direction: column;
    gap: 8px;
    box-shadow: var(--s1);
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.sub-feature-card:hover {
    border-color: var(--line-2);
    box-shadow: var(--s2);
}
.sfc-icon {
    width: 38px;
    height: 38px;
    border-radius: 8px;
    background: var(--brand-soft);
    color: var(--brand-700);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 1.1rem;
    margin-bottom: 4px;
}
.sub-feature-card h4 {
    margin: 0;
    font-size: 0.98rem;
    font-weight: 700;
    color: var(--ink);
}
.sub-feature-card p {
    margin: 0;
    font-size: 0.84rem;
    color: var(--ink-3);
    line-height: 1.5;
}
@media (max-width: 600px) {
    .sub-layout {
        gap: 20px;
        margin-top: 10px;
        margin-bottom: 28px;
    }
    .sub-hero-card {
        padding: 18px 14px;
        border-radius: var(--r-lg);
    }
    .shc-header {
        flex-direction: column;
        align-items: flex-start;
        gap: 10px;
        padding-bottom: 14px;
    }
    .shc-badge-group {
        display: flex;
        align-items: center;
        justify-content: space-between;
        width: 100%;
        gap: 8px;
        flex-wrap: wrap;
    }
    .shc-plan-name {
        font-size: 1.15rem;
    }
    .shc-pricing {
        display: flex;
        align-items: baseline;
        gap: 4px;
    }
    .shc-price-val {
        font-size: 1.6rem;
    }
    .sub-metrics-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
        gap: 10px !important;
        margin-top: 14px !important;
        margin-bottom: 14px !important;
    }
    .sub-metric-box {
        padding: 12px 10px !important;
        gap: 2px !important;
        min-width: 0 !important;
    }
    .smb-label {
        font-size: 0.75rem !important;
    }
    .smb-value {
        font-size: 0.95rem !important;
        line-height: 1.3 !important;
        word-break: break-word !important;
        white-space: normal !important;
    }
    .smb-hint {
        font-size: 0.72rem !important;
        line-height: 1.25 !important;
    }
    .sub-actions-bar {
        display: flex;
        flex-direction: column;
        gap: 8px;
        padding-top: 14px;
    }
    .sub-actions-bar .btn {
        width: 100% !important;
        text-align: center !important;
        justify-content: center !important;
        padding: 10px 14px !important;
        font-size: 13.5px !important;
        min-height: 42px !important;
        box-sizing: border-box !important;
    }
    .sub-expand-panel {
        padding: 16px 14px !important;
        margin-top: 14px !important;
    }
    .sep-header h4 {
        font-size: 0.98rem !important;
    }
    .sep-header p {
        font-size: 0.8rem !important;
        margin-bottom: 12px !important;
    }
    .sep-form {
        max-width: 100% !important;
    }
    .sep-form .btn {
        width: 100% !important;
        white-space: normal !important;
        text-align: center !important;
        line-height: 1.35 !important;
        padding: 12px 14px !important;
        min-height: 44px !important;
        box-sizing: border-box !important;
    }
    .sub-invoices-head {
        flex-direction: column;
        align-items: flex-start;
        gap: 6px;
        margin-bottom: 12px;
    }
    .sub-invoices-meta {
        flex-wrap: wrap;
        gap: 8px;
        font-size: 0.82rem;
    }
    .sub-expiry-nudge {
        flex-direction: column;
        align-items: flex-start;
        gap: 10px;
    }
    .sub-expiry-nudge .notice-action {
        width: 100%;
    }
    .sub-expiry-nudge .notice-action .btn {
        width: 100%;
        justify-content: center;
    }
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var btnRenew = document.getElementById('btnToggleRenew');
    var panelRenew = document.getElementById('panelRenew');

    // KEPT (removed per request): payment details used to toggle #panelPayInfo inline, and
    // the checkout QR used to be a link to manager/grounds.php#panel-media. Both are now
    // native <dialog> overlays opened by [data-open-dialog].
    // var btnPayInfo = document.getElementById('btnTogglePayInfo');
    // var panelPayInfo = document.getElementById('panelPayInfo');
    // if (btnPayInfo && panelPayInfo) {
    //     btnPayInfo.addEventListener('click', function () {
    //         panelPayInfo.hidden = !panelPayInfo.hidden;
    //         if (!panelPayInfo.hidden) {
    //             panelPayInfo.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    //         }
    //     });
    // }

    if (btnRenew && panelRenew) {
        btnRenew.addEventListener('click', function () {
            panelRenew.hidden = !panelRenew.hidden;
            if (!panelRenew.hidden) {
                panelRenew.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            }
        });
    }

    // Expiry nudge banner: reveal the renewal panel (it is hidden while the
    // subscription is healthy) and bring it into view.
    var btnNudge = document.getElementById('btnNudgeRenew');
    if (btnNudge && panelRenew) {
        btnNudge.addEventListener('click', function () {
            panelRenew.hidden = false;
            panelRenew.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            var firstField = document.getElementById('subTxnRef');
            if (firstField) { firstField.focus({ preventScroll: true }); }
        });
    }

    // Copy-to-clipboard on the platform account numbers in the payment dialog.
    // Same fallback chain as the promo codes page (clipboard API needs a secure
    // context; the hidden-textarea path keeps plain http:// working).
    document.querySelectorAll('.sub-copy-btn[data-copy]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var text = btn.getAttribute('data-copy') || '';
            var icon = btn.querySelector('i');

            function done(ok) {
                if (icon) { icon.className = ok ? 'fa-solid fa-check' : 'fa-solid fa-xmark'; }
                if (typeof showToast === 'function') {
                    showToast({ message: ok ? 'Copied' : 'Press Ctrl+C to copy', type: ok ? 'success' : 'error' });
                }
                setTimeout(function () {
                    if (icon) { icon.className = 'fa-solid fa-copy'; }
                }, 1600);
            }

            function legacy() {
                try {
                    var ta = document.createElement('textarea');
                    ta.value = text;
                    ta.setAttribute('readonly', '');
                    ta.style.position = 'fixed';
                    ta.style.opacity = '0';
                    document.body.appendChild(ta);
                    ta.select();
                    var ok = document.execCommand('copy');
                    document.body.removeChild(ta);
                    done(ok);
                } catch (err) {
                    done(false);
                }
            }

            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(function () { done(true); }, legacy);
            } else {
                legacy();
            }
        });
    });

    // Native <dialog> overlays. Esc and the backdrop close them for free; we only
    // wire the explicit open buttons and the [data-close-dialog] controls.
    document.querySelectorAll('[data-open-dialog]').forEach(function (trigger) {
        trigger.addEventListener('click', function () {
            var dlg = document.getElementById(trigger.dataset.openDialog);
            if (!dlg) return;
            if (typeof dlg.showModal === 'function') {
                dlg.showModal();
            } else {
                dlg.setAttribute('open', '');
            }
        });
    });

    document.querySelectorAll('[data-close-dialog]').forEach(function (trigger) {
        trigger.addEventListener('click', function () {
            var dlg = trigger.closest('dialog');
            if (!dlg) return;
            if (typeof dlg.close === 'function') {
                dlg.close();
            } else {
                dlg.removeAttribute('open');
            }
        });
    });

    // Click on the backdrop (outside the dialog box) closes it (progressive fallback when closedby is not supported).
    if (!('closedBy' in HTMLDialogElement.prototype)) {
        document.querySelectorAll('dialog.gs-dialog[closedby="any"]').forEach(function (dlg) {
            dlg.addEventListener('click', function (ev) {
                if (ev.target === dlg) {
                    dlg.close();
                }
            });
        });
    }
});
</script>

<?php /* ---------- Modal: Platform Payment Details ---------- */ ?>
<dialog class="gs-dialog gs-dialog--compact" id="dlgPayInfo" aria-labelledby="dlgPayInfoTitle" closedby="any">
    <div class="gs-dialog-head">
        <h3 id="dlgPayInfoTitle"><i class="fa-solid fa-wallet"></i> Platform payment details</h3>
    </div>
    <div class="gs-dialog-body">
        <p class="sep-header-p" style="margin-bottom:12px;">Use any of the official methods below and mention your court or manager name in the remarks.</p>
        <div class="payment-methods-grid">
            <div class="pay-method-card">
                <div class="pm-head"><i class="fa-solid fa-mobile-screen-button text-green"></i> <strong>eSewa / Khalti</strong></div>
                <p class="pm-data">ID: <code>9800000000</code>
                    <button type="button" class="btn btn-outline btn-xs sub-copy-btn" data-copy="9800000000" aria-label="Copy eSewa / Khalti ID"><i class="fa-solid fa-copy"></i> Copy</button>
                </p>
                <p class="pm-note">Name: GoalSpace Sports Pvt. Ltd.</p>
            </div>
            <div class="pay-method-card">
                <div class="pm-head"><i class="fa-solid fa-building-columns text-emerald"></i> <strong>Bank transfer</strong></div>
                <p class="pm-data">Global IME Bank &middot; Current A/C</p>
                <p class="pm-note">A/C: <code>01201010009988</code>
                    <button type="button" class="btn btn-outline btn-xs sub-copy-btn" data-copy="01201010009988" aria-label="Copy bank account number"><i class="fa-solid fa-copy"></i> Copy</button>
 &middot; Kathmandu Branch</p>
            </div>
            <div class="pay-method-card">
                <div class="pm-head"><i class="fa-solid fa-clock text-amber"></i> <strong>Verification timeline</strong></div>
                <p class="pm-data">Confirmed within 2 hours</p>
                <p class="pm-note">Need instant help? Contact admin via <a href="<?php echo base_url('contact'); ?>">Support</a></p>
            </div>
        </div>
    </div>
    <div class="gs-dialog-foot">
        <button type="button" class="btn btn-primary" data-close-dialog>Close</button>
    </div>
</dialog>

<?php /* ---------- Modal: Venue Checkout QR ---------- */ ?>
<dialog class="gs-dialog gs-dialog--compact" id="dlgQr" aria-labelledby="dlgQrTitle" closedby="any">
    <div class="gs-dialog-head">
        <h3 id="dlgQrTitle"><i class="fa-solid fa-qrcode"></i> Venue checkout QR</h3>
    </div>
    <div class="gs-dialog-body" style="text-align:center;">
        <?php if (!$qrGrounds): ?>
            <div class="empty" style="padding:24px 16px;">
                <span class="big"><i class="fa-solid fa-qrcode"></i></span>
                <h3>No checkout QR uploaded</h3>
                <p>Upload the payment QR players should scan for each of your courts.</p>
                <a href="<?php echo e($editQrUrl); ?>" class="btn btn-primary btn-sm mt-12">Upload court QR code</a>
            </div>
        <?php else: ?>
            <p class="sep-header-p" style="margin-bottom:14px;">Players scan the code for the court they are booking.</p>
            <div class="qr-grid qr-grid--center">
                <?php foreach ($qrGrounds as $qg): ?>
                    <div class="qr-item">
                        <div class="qr-frame">
                            <img src="<?php echo base_url('uploads/grounds/' . rawurlencode($qg['payment_qr'])); ?>"
                                 alt="Checkout QR for <?php echo e($qg['name']); ?>"
                                 loading="lazy" decoding="async">
                        </div>
                        <span class="qr-name"><?php echo e($qg['name']); ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <div class="gs-dialog-foot">
        <a href="<?php echo e($editQrUrl); ?>" class="btn btn-outline">
            <i class="fa-solid fa-sliders"></i> Edit QR codes
        </a>
        <button type="button" class="btn btn-primary" data-close-dialog>Close</button>
    </div>
</dialog>

<?php require __DIR__ . '/../includes/footer.php'; ?>
