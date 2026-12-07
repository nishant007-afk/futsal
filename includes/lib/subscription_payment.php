<?php
// Shared "I have paid" notification handling for manager subscription
// payments (setup fee + renewal). Used by the inline panel on
// manager/subscription.php (active subscriptions renewing early) and by
// the standalone payment page manager/subscription_pay.php (opened in a
// new tab for setup-pending / overdue managers).
//
// record_subscription_payment() in includes/lib/settings_fees.php is the
// ADMIN confirmation step (admin/settlements.php re-derives the channel
// and the period), so a manager self-report cannot call it directly. The
// reference, date and amount therefore ride along in BOTH the admin
// announcement and the manager's own receipt notification, and the admin
// re-enters them when confirming in Settlements.
//
// Returns [errors, oldInput]: on success it flashes + redirects to the
// subscription page (never returns); on validation errors the caller
// re-renders its own form with the returned values.
function handle_subscription_payment_notification(int $managerId, ?array $sub): array
{
    $errors = [];
    $old = [];
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return [$errors, $old];
    }
    verify_csrf();
    $setupReport = isset($_POST['request_setup_payment']) && $sub && $sub['setup_paid_at'] === null;
    $renewReport = isset($_POST['request_renew']) && $sub && !$setupReport;
    if ($setupReport || $renewReport) {
        $payRef = trim((string)($_POST['txn_ref'] ?? ''));
        $payDate = trim((string)($_POST['payment_date'] ?? ''));
        $payAmountRaw = trim((string)($_POST['amount_paid'] ?? ''));
        $old = ['txn_ref' => $payRef, 'payment_date' => $payDate, 'amount_paid' => $payAmountRaw];

        if ($payRef === '') {
            $errors['txn_ref'] = 'Enter the transaction reference from your payment receipt.';
        } elseif (mb_strlen($payRef) > 80) {
            $errors['txn_ref'] = 'Transaction reference is too long (max 80 characters).';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $payDate)
            || DateTime::createFromFormat('Y-m-d', $payDate)->format('Y-m-d') !== $payDate) {
            $errors['payment_date'] = 'Pick the date you made the payment.';
        } elseif ($payDate > date('Y-m-d')) {
            $errors['payment_date'] = 'The payment date can\'t be in the future.';
        }
        if ($payAmountRaw === '' || !is_numeric($payAmountRaw) || (float)$payAmountRaw <= 0) {
            $errors['amount_paid'] = 'Enter the amount you paid (greater than zero).';
        }

        if (!$errors) {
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
        // Errors: fall through; the caller re-renders with inline errors.
    } else {
        set_flash('info', 'No action taken.');
        redirect('manager/subscription');
    }
    return [$errors, $old];
}
