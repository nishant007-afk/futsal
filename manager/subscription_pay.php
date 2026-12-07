<?php
require_once __DIR__ . '/../config/db.php';
require_manager();

$managerId = (int)$_SESSION['user_id'];
$sub = manager_subscription($managerId);
$status = subscription_status($managerId);

[$subPayErrors, $subPayOld] = handle_subscription_payment_notification($managerId, $sub);

$page_title = 'Pay subscription';
require __DIR__ . '/../includes/header.php';

$isSetup = $sub && empty($sub['setup_paid_at']);
$dueAmount = $isSetup ? (float)$sub['setup_fee'] : (float)($sub['monthly_fee'] ?? 0);
?>

<div class="page-head dash-page-head">
    <a href="<?php echo base_url('manager/subscription'); ?>" class="page-back-arrow" data-back aria-label="Back to subscription"><i class="fa-solid fa-arrow-left"></i></a>
    <div class="dash-head-main">
        <div>
            <h1 class="page-title">Pay subscription</h1>
        </div>
    </div>
</div>

<?php if (!empty(get_flash())): render_inline(get_flash()); endif; ?>

<div class="subpay-wrap">
    <?php if (!$sub): ?>
        <div class="empty reveal">
            <span class="big"><i class="fa-solid fa-receipt"></i></span>
            <h3>No subscription to pay yet</h3>
            <p>Your account is registered as a manager. Please contact the platform administration to activate your partner tier.</p>
            <a href="<?php echo base_url('contact'); ?>" class="btn btn-primary btn-sm mt-12">Contact Platform Admin</a>
        </div>
    <?php else: ?>
        <div class="subpay-card">
            <div class="subpay-amount-row">
                <span class="subpay-amount-label"><?php echo $isSetup ? 'Setup fee due' : 'Monthly fee due'; ?></span>
                <span class="subpay-amount-val"><?php echo format_price($dueAmount); ?></span>
            </div>
            <p class="subpay-context">
                <?php if ($isSetup): ?>
                    One-time onboarding fee to activate your courts.
                <?php elseif (!empty($sub['period_end'])): ?>
                    Renews your venue partner tier for the next month. Current period ends <?php echo e(date('M j, Y', strtotime($sub['period_end']))); ?>.
                <?php else: ?>
                    Monthly venue partner tier fee.
                <?php endif; ?>
            </p>

            <h3 class="subpay-h">1. Pay GoalSpace</h3>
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
            </div>
            <p class="subpay-note">Mention your court or manager name in the remarks. Confirmation usually takes under 2 hours.</p>

            <h3 class="subpay-h">2. Confirm your payment</h3>
            <form method="post" action="" class="sep-form" novalidate>
                <?php echo csrf_field(); ?>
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
                            <input type="number" id="subPayAmount" name="amount_paid" step="0.01" min="0" value="<?php echo e(old_value($subPayOld, 'amount_paid', (string)$dueAmount)); ?>">
                            <?php field_error($subPayErrors, 'amount_paid'); ?>
                        </div>
                    </div>
                </div>
                <?php if ($isSetup): ?>
                    <button type="submit" name="request_setup_payment" value="1" class="btn btn-primary">
                        <i class="fa-solid fa-file-invoice-dollar"></i> Submit setup fee notification
                    </button>
                <?php else: ?>
                    <button type="submit" name="request_renew" value="1" class="btn btn-primary">
                        <i class="fa-solid fa-calendar-check"></i> Submit renewal notification
                    </button>
                <?php endif; ?>
            </form>
        </div>
    <?php endif; ?>
</div>

<style>
.page-title { font-size: 24px !important; }
.subpay-wrap { max-width: 640px; margin: 6px auto 36px; padding: 0 16px; }
.subpay-card { background: var(--bg); border: 1px solid var(--line); border-radius: var(--r-lg); box-shadow: var(--s1); padding: 22px 24px; }
.subpay-amount-row { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; padding-bottom: 12px; border-bottom: 1px solid var(--line); }
.subpay-amount-label { font-size: 14px; font-weight: 600; color: var(--ink-2); }
.subpay-amount-val { font-size: 26px; font-weight: 800; letter-spacing: -0.02em; color: var(--ink); font-variant-numeric: tabular-nums; }
.subpay-context { margin: 10px 0 0; font-size: 13px; color: var(--ink-3); }
.subpay-h { font-size: 15px; font-weight: 700; color: var(--ink); margin: 22px 0 10px; }
.subpay-note { font-size: 12.5px; color: var(--ink-3); margin: 10px 0 0; }
.payment-methods-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; }
.pay-method-card { background: var(--bg-soft); border: 1px solid var(--line); border-radius: var(--r-md); padding: 13px 15px; font-size: 0.85rem; }
.pm-head { margin-bottom: 6px; font-size: 0.95rem; color: var(--ink); display: flex; align-items: center; gap: 6px; }
.pm-data { margin: 0 0 4px 0; font-weight: 600; color: var(--ink); }
.pm-note { margin: 0; color: var(--ink-3); font-size: 0.8rem; }
.sub-copy-btn { margin-left: 6px; vertical-align: middle; }
.sub-pay-details { margin-bottom: 16px; max-width: 480px; }
.sub-pay-details .form-group { margin-bottom: 12px; }
.sub-pay-details label { display: block; font-size: 0.85rem; font-weight: 700; margin-bottom: 6px; color: var(--ink); }
.sub-pay-details input { width: 100%; height: 42px; box-sizing: border-box; border: 1px solid var(--line); border-radius: var(--r); padding: 0 12px; background: var(--bg); color: var(--ink); font: inherit; font-weight: 600; }
.sub-pay-details input:focus { border-color: var(--brand); outline: none; box-shadow: none; }
.sub-pay-row { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
@media (max-width: 480px) { .sub-pay-row { grid-template-columns: 1fr; } }
</style>

<script>
document.querySelectorAll('.sub-copy-btn[data-copy]').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var text = btn.getAttribute('data-copy') || '';
        var icon = btn.querySelector('i');
        function done(ok) {
            if (icon) { icon.className = ok ? 'fa-solid fa-check' : 'fa-solid fa-xmark'; }
            if (typeof showToast === 'function') {
                showToast({ message: ok ? 'Copied' : 'Press Ctrl+C to copy', type: ok ? 'success' : 'error' });
            }
            setTimeout(function () { if (icon) { icon.className = 'fa-solid fa-copy'; } }, 1600);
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
            } catch (e) { done(false); }
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () { done(true); }).catch(legacy);
        } else {
            legacy();
        }
    });
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
