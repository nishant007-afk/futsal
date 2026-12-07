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

<div class="subpay-wrap">
    <a href="<?php echo base_url('manager/subscription'); ?>" class="subpay-back"><i class="fa-solid fa-arrow-left"></i> Back to subscription</a>
    <h1 class="page-title">Pay subscription</h1>

    <?php if (!empty(get_flash())): render_inline(get_flash()); endif; ?>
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
                <?php elseif (!empty($sub['period_end']) && $sub['period_end'] < date('Y-m-d')): ?>
                    Renews your venue partner tier for 30 days. Previous period ended <?php echo e(date('M j, Y', strtotime($sub['period_end']))); ?>.
                <?php elseif (!empty($sub['period_end'])): ?>
                    Renews your venue partner tier for 30 days. Current period ends <?php echo e(date('M j, Y', strtotime($sub['period_end']))); ?>.
                <?php else: ?>
                    Renews your venue partner tier for 30 days.
                <?php endif; ?>
            </p>

            <h3 class="subpay-h">1. Pay GoalSpace</h3>
            <div class="payment-methods-grid">
                <div class="pay-method-card">
                    <div class="pm-head"><i class="fa-solid fa-mobile-screen-button text-green"></i> <strong>eSewa / Khalti</strong></div>
                    <div class="pm-row"><span>ID: <code>9800000000</code></span>
                        <button type="button" class="btn btn-outline btn-xs sub-copy-btn" data-copy="9800000000" aria-label="Copy eSewa / Khalti ID"><i class="fa-solid fa-copy"></i> Copy</button>
                    </div>
                    <p class="pm-note">Name: GoalSpace Sports Pvt. Ltd.</p>
                </div>
                <div class="pay-method-card">
                    <div class="pm-head"><i class="fa-solid fa-building-columns text-emerald"></i> <strong>Bank transfer</strong></div>
                    <p class="pm-data">Global IME Bank &middot; Current A/C</p>
                    <div class="pm-row"><span>A/C: <code>01201010009988</code></span>
                        <button type="button" class="btn btn-outline btn-xs sub-copy-btn" data-copy="01201010009988" aria-label="Copy bank account number"><i class="fa-solid fa-copy"></i> Copy</button>
                    </div>
                    <p class="pm-note">Kathmandu Branch</p>
                </div>
            </div>
            <p class="subpay-note">Mention your court or manager name in the remarks. Confirmation usually takes under 2 hours.</p>

            <h3 class="subpay-h subpay-h--step2">2. Confirm your payment</h3>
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
                    <button type="submit" name="request_setup_payment" value="1" class="btn btn-primary subpay-submit">
                        <i class="fa-solid fa-check"></i> Submit setup fee notification
                    </button>
                <?php else: ?>
                    <button type="submit" name="request_renew" value="1" class="btn btn-primary subpay-submit">
                        <i class="fa-solid fa-check"></i> Submit renewal notification
                    </button>
                <?php endif; ?>
            </form>
        </div>
    <?php endif; ?>
</div>

<style>
.page-title { font-size: 24px !important; }
.subpay-wrap { max-width: 640px; margin: 2.5rem auto 5rem; padding: 0 1.25rem; }
.subpay-back { color: #4b5563; font-size: 0.875rem; margin-bottom: 0.75rem; display: inline-flex; align-items: center; gap: 0.375rem; text-decoration: none; font-weight: 600; }
.subpay-back:hover { color: var(--brand-700); text-decoration: underline; }
html[data-theme="dark"] .subpay-back { color: var(--ink-3); }
.subpay-card { background: var(--bg); border: 1px solid var(--line); border-radius: var(--r-lg); box-shadow: var(--s1); padding: 22px 24px; }
.subpay-amount-row { display: flex; align-items: baseline; justify-content: space-between; gap: 12px; padding-bottom: 1.25rem; border-bottom: 1px solid #f1f5f9; }
html[data-theme="dark"] .subpay-amount-row { border-bottom-color: var(--line); }
.subpay-amount-label { font-size: 14px; font-weight: 600; color: var(--ink-2); }
.subpay-amount-val { font-size: 26px; font-weight: 800; letter-spacing: -0.02em; color: var(--ink); font-variant-numeric: tabular-nums; }
.subpay-context { margin: 10px 0 0; font-size: 13px; color: var(--ink-3); }
.subpay-h { font-size: 15px; font-weight: 700; color: var(--ink); margin: 22px 0 10px; }
.subpay-h--step2 { border-top: 1px solid #f1f5f9; margin-top: 1.75rem; padding-top: 1.75rem; }
html[data-theme="dark"] .subpay-h--step2 { border-top-color: var(--line); }
.subpay-note { font-size: 0.8125rem; color: var(--ink-3); margin: 10px 0 0; }
.payment-methods-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; }
.pay-method-card { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 1.25rem; font-size: 0.85rem; }
html[data-theme="dark"] .pay-method-card { background: var(--bg-soft); border-color: var(--line); }
.pm-head { margin-bottom: 6px; font-size: 0.95rem; color: var(--ink); display: flex; align-items: center; justify-content: flex-start; gap: 0.5rem; }
.pm-data { margin: 0 0 4px 0; font-weight: 600; color: var(--ink); }
.pm-row { display: flex; justify-content: space-between; align-items: center; gap: 0.5rem; margin: 0 0 4px 0; font-weight: 600; color: var(--ink); }
.pm-note { margin: 0; color: var(--ink-3); font-size: 0.8rem; }
.sub-copy-btn { padding: 0.35rem 0.65rem; font-size: 0.8rem; }
.sub-pay-details { margin-bottom: 16px; }
.sub-pay-details .form-group { margin-bottom: 12px; }
.sub-pay-details label { display: block; font-size: 0.85rem; font-weight: 700; margin-bottom: 6px; color: var(--ink); }
.sub-pay-details input { width: 100%; height: 42px; box-sizing: border-box; border: 1px solid var(--line); border-radius: var(--r); padding: 0 12px; background: var(--bg); color: var(--ink); font: inherit; font-weight: 600; }
.sub-pay-details input:focus { border-color: var(--brand); outline: none; box-shadow: none; }
.sub-pay-row { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; }
.subpay-submit { width: 100%; justify-content: center; padding: 0.85rem 1.25rem; margin-top: 1.5rem; }
@media (max-width: 600px) {
    .payment-methods-grid { grid-template-columns: 1fr; }
    .sub-pay-row { grid-template-columns: 1fr; }
    .pm-row code { font-size: 0.78rem; }
    .pm-row span { min-width: 0; }
}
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
