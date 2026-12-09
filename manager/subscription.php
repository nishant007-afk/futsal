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

// Venue checkout QR codes are managed per court in the court editor's
// Media & QR tab (manager/grounds.php) — they don't belong on this billing page.

// "I Have Paid" notification handling lives in
// includes/lib/subscription_payment.php, shared with the standalone
// payment page (manager/subscription_pay.php).
[$subPayErrors, $subPayOld] = handle_subscription_payment_notification($managerId, $sub);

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
        <?php if ($status['active']): ?>
        <div class="actions actions-compact">
            <button type="button" class="btn btn-primary btn-sm" id="btnToggleRenew"><i class="fa-solid fa-arrows-rotate"></i> Extend / renew subscription</button>
        </div>
        <?php endif; ?>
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
    <div class="notice-alert reveal sub-expiry-nudge" role="status">
        <i class="fa-solid fa-hourglass-half notice-alert-icon" aria-hidden="true"></i>
        <div class="notice-alert-body"><strong>Renew soon:</strong> Your subscription <?php echo $nudgeWhen; ?> (<?php echo e(date('M j, Y', strtotime($sub['period_end']))); ?>). Renew now to keep your courts live and bookable for players.</div>
        <button type="button" class="btn btn-primary btn-sm notice-alert-cta" id="btnNudgeRenew"><i class="fa-solid fa-arrows-rotate" aria-hidden="true"></i> Renew</button>
    </div>
<?php endif; ?>

<?php if ($status['key'] === 'setup_pending'): ?>
    <div class="notice-alert reveal" role="status" style="margin-bottom: 16px;">
        <i class="fa-solid fa-circle-exclamation notice-alert-icon" aria-hidden="true"></i>
        <div class="notice-alert-body"><strong>Setup fee required:</strong> Pay the one-time onboarding fee of <?php echo format_price((float)$sub['setup_fee']); ?> to activate court bookings.</div>
        <a href="<?php echo base_url('manager/subscription-pay'); ?>" target="_blank" rel="noopener" class="btn btn-primary btn-sm notice-alert-cta"><i class="fa-solid fa-wallet"></i> Pay setup fee &amp; activate</a>
    </div>
<?php elseif ($status['key'] === 'overdue'): ?>
    <div class="notice-alert reveal" role="status" style="margin-bottom: 16px;">
        <i class="fa-solid fa-triangle-exclamation notice-alert-icon" aria-hidden="true"></i>
        <div class="notice-alert-body"><strong>Subscription overdue:</strong> Courts are hidden from search results. Pay the monthly fee of <?php echo format_price((float)$sub['monthly_fee']); ?> to resume live bookings.</div>
        <a href="<?php echo base_url('manager/subscription-pay'); ?>" target="_blank" rel="noopener" class="btn btn-primary btn-sm notice-alert-cta"><i class="fa-solid fa-wallet"></i> Pay &amp; reactivate account</a>
    </div>
<?php endif; ?>

    <?php if ($sub): ?>
        <div class="stat-grid reveal" style="margin-bottom: 18px;">
            <div class="stat">
                <h3>Plan tier</h3>
                <p class="stat-amount">Venue partner</p>
                <span class="muted"><?php echo format_price((float)$sub['monthly_fee']); ?> / month</span>
            </div>
            <div class="stat">
                <h3>Setup fee</h3>
                <p class="stat-amount"><?php echo $sub['setup_paid_at'] ? '<span class="text-green"><i class="fa-solid fa-check"></i> Paid</span>' : '<span class="text-red">Unpaid</span>'; ?></p>
                <span class="muted"><?php echo $sub['setup_paid_at'] ? date('M j, Y', strtotime($sub['setup_paid_at'])) : format_price((float)$sub['setup_fee']) . ' one-time'; ?></span>
            </div>
            <div class="stat">
                <h3>Billing period</h3>
                <p class="stat-amount"><?php echo $sub['period_start'] ? date('M j', strtotime($sub['period_start'])) : '-'; ?> &ndash; <?php echo $sub['period_end'] ? date('M j, Y', strtotime($sub['period_end'])) : '-'; ?></p>
                <span class="muted"><?php echo $status['active'] ? 'Active billing cycle' : 'Last billing cycle'; ?></span>
            </div>
            <div class="stat">
                <h3>Subscription</h3>
                <p class="stat-amount" style="color: <?php echo $status['active'] ? 'var(--brand)' : ($status['key'] === 'setup_pending' ? 'var(--warn)' : '#dc2626'); ?>"><?php echo e($status['label']); ?></p>
                <span class="muted"><?php if ($status['active'] && !empty($sub['period_end'])): ?>Valid until <?php echo date('M j, Y', strtotime($sub['period_end'])); ?><?php elseif ($status['key'] === 'setup_pending'): ?>Payment required<?php elseif ($status['key'] === 'overdue'): ?>Renewal required<?php else: ?>Inactive<?php endif; ?></span>
            </div>
        </div>

            <?php if ($status['active']): ?>
            <!-- Collapsible: early-renewal notification form (the standalone
                 payment page handles setup/overdue payments) -->
            <div class="sub-expand-panel" id="panelRenew" <?php echo $subPayErrors ? '' : 'hidden'; ?>>
                <div class="sep-header">
                    <h4><i class="fa-solid fa-receipt"></i> Submit payment notification</h4>
                    <p>Transfer the fee via eSewa, Khalti, or Bank, then confirm below for admin verification.</p>
                    <button type="button" class="btn btn-outline btn-sm mb-14" data-open-dialog="dlgPayInfo">
                        <i class="fa-solid fa-building-columns"></i> Platform payment details
                    </button>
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
                            <input type="text" value="<?php echo format_price((float)$sub['monthly_fee']); ?> (1 Month Extension)" disabled aria-label="Extension amount">
                        </div>
                        <button type="submit" name="request_renew" value="1" class="btn btn-primary">
                            <i class="fa-solid fa-calendar-check"></i> Submit renewal notification
                        </button>
                    <?php endif; ?>
                </form>
            </div>
            <?php endif; ?>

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

            <?php if (!$invoices): ?>
                <div class="sub-empty">
                    <span class="sub-empty-badge"><i class="fa-solid fa-receipt" aria-hidden="true"></i></span>
                    <h4 class="sub-empty-title">No invoices yet</h4>
                    <p class="sub-empty-text">An invoice is issued automatically when an admin confirms your setup fee or a renewal.</p>
                </div>
            <?php else: ?>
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
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

    <?php else: ?>
        <div class="empty reveal">
            <span class="big"><i class="fa-solid fa-receipt"></i></span>
            <h3>No Active Subscription Record</h3>
            <p>Your account is registered as a manager. Please contact the platform administration to activate your partner tier.</p>
            <a href="<?php echo base_url('contact'); ?>" class="btn btn-primary btn-sm mt-12">Contact Platform Admin</a>
        </div>
    <?php endif; ?>

<style>
/* This page rides the standard container + stat-grid rhythm (same as
   Bookings); only the invoices section needs local separation. */
main:has(.sub-invoices-section) .section-title {
    font-size: 19px !important;
    margin-bottom: 8px;
}
.sub-invoices-section {
    border-top: 1px solid var(--line);
    padding-top: 18px;
    margin-top: 4px;
}


.sub-expand-panel {
    background: var(--bg-soft);
    border: 1px solid var(--line);
    border-radius: var(--r-md);
    padding: 16px;
    margin-top: 14px;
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
    box-shadow: none;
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
.sub-empty {
    padding: 2.5rem 1.5rem;
    text-align: center;
}
.sub-empty-badge {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 52px;
    height: 52px;
    border-radius: 50%;
    background: #ecfdf5;
    color: var(--brand-700);
    font-size: 22px;
    margin-bottom: 14px;
}
html[data-theme="dark"] .sub-empty-badge {
    background: rgba(16, 185, 129, 0.14);
}
.sub-empty-title {
    font-size: 16px;
    font-weight: 700;
    color: var(--ink);
    margin: 0 0 6px;
}
.sub-empty-text {
    font-size: 13.5px;
    color: var(--ink-3);
    margin: 0 auto;
    max-width: 420px;
    line-height: 1.55;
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
@media (max-width: 768px) {
    .plan-metrics {
        grid-template-columns: 1fr;
        gap: 14px;
        padding: 1.25rem 0;
    }
    .plan-metrics .sub-metric-box + .sub-metric-box {
        border-top: 1px solid var(--line);
        padding-top: 12px;
    }
    .plan-footer {
        flex-direction: column;
        align-items: stretch;
    }
    .plan-footer .btn {
        width: 100%;
        justify-content: center;
    }
}
@media (max-width: 600px) {
    .stat-grid {
        grid-template-columns: 1fr !important;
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
    .sub-expiry-nudge .notice-alert-cta {
        width: 100%;
        justify-content: center;
    }
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var btnRenew = document.getElementById('btnToggleRenew');
    var panelRenew = document.getElementById('panelRenew');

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

<?php require __DIR__ . '/../includes/footer.php'; ?>
