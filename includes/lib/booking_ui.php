<?php

/**
 * Canonical status for a booking, shared by every list (player home, My
 * Bookings, manager/admin tables, mini cards) so the same booking never reads
 * differently in two places. Payment state is folded in, so a confirmed court
 * with money still owed reads "Payment pending"/"Partially paid", not "Confirmed".
 *
 * Returns ['text' => string, 'icon' => string, 'tone' => ok|warn|danger, 'key' => canonical].
 * key: cancelled | pending | paid | confirmed | partial | unpaid | verifying
 */
function booking_status_info(array $b): array
{
    $status = (string)($b['status'] ?? '');
    $pay    = (string)($b['payment_status'] ?? '');
    $method = (string)($b['payment_method'] ?? '');
    $netDue = max(0, (float)($b['total_price'] ?? 0) - (float)($b['discount'] ?? 0));
    $paid   = (float)($b['amount_paid'] ?? 0);

    if ($status === 'cancelled') {
        return ['text' => 'Cancelled',       'icon' => 'fa-circle-xmark',        'tone' => 'danger', 'key' => 'cancelled'];
    }
    if ($status === 'pending') {
        return ['text' => 'Pending',         'icon' => 'fa-clock',               'tone' => 'warn',   'key' => 'pending'];
    }
    if ($pay === 'paid') {
        return ['text' => 'Paid',            'icon' => 'fa-circle-check',        'tone' => 'ok',     'key' => 'paid'];
    }
    if ($netDue <= 0.0001 && $paid <= 0.0001) {
        return ['text' => 'Confirmed',       'icon' => 'fa-circle-check',        'tone' => 'ok',     'key' => 'confirmed'];
    }
    if ($pay === 'partial') {
        if ($method === 'qr') {
            return ['text' => 'Partial (QR submitted)', 'icon' => 'fa-circle-half-stroke', 'tone' => 'warn', 'key' => 'partial'];
        }
        return ['text' => 'Partial',         'icon' => 'fa-circle-half-stroke',  'tone' => 'warn',   'key' => 'partial'];
    }
    if ($method === 'qr') {
        return ['text' => 'Awaiting verification', 'icon' => 'fa-qrcode',          'tone' => 'warn',   'key' => 'verifying'];
    }
    if ($method === 'at_court') {
        return ['text' => 'Pay at court',    'icon' => 'fa-store',               'tone' => 'warn',   'key' => 'unpaid'];
    }
    return     ['text' => 'Unpaid',          'icon' => 'fa-clock',               'tone' => 'warn',   'key' => 'unpaid'];
}

/** Map a canonical status key to the table `.status-*` class. */
function booking_status_class(string $key): string
{
    if ($key === 'cancelled') { return 'status-cancelled'; }
    if ($key === 'paid' || $key === 'confirmed') { return 'status-confirmed'; }
    return 'status-pending';
}

/**
 * Badge showing how a booking was paid (QR / at court / online).
 * Returns '' when there is nothing meaningful to show.
 */
function booking_payment_method_html(array $b): string
{
    $method = (string)($b['payment_method'] ?? '');
    $status = (string)($b['payment_status'] ?? '');
    if ($method === '') {
        return '';
    }
    if ($status === 'paid') {
        $map = [
            'qr'       => ['Paid via QR', 'fa-qrcode', 'pm-qr'],
            'at_court' => ['Paid at court', 'fa-coins', 'pm-court'],
            'online'   => ['Paid online', 'fa-credit-card', 'pm-online'],
        ];
        if (!isset($map[$method])) {
            return '';
        }
        [$label, $icon, $class] = $map[$method];
        return '<span class="mb-paymethod ' . $class . '"><i class="fa-solid ' . $icon . '"></i> ' . $label . '</span>';
    }
    if ($method === 'qr') {
        if ($status === 'partial') {
            return '<span class="mb-paymethod pm-qr"><i class="fa-solid fa-qrcode"></i> Partially paid via QR</span>';
        }
        return '<span class="mb-paymethod pm-qr"><i class="fa-solid fa-qrcode"></i> QR submitted, awaiting verification</span>';
    }
    if ($method === 'at_court' && $status !== 'paid') {
        return '<span class="mb-paymethod pm-court"><i class="fa-solid fa-store"></i> Pay at court</span>';
    }
    return '';
}

/**
 * True when a booking is still in a state where the player can change or
 * record a payment (confirmed and not already paid). Used after an UPDATE so
 * a no-op update (0 affected rows) is not mistaken for a failure.
 */
function booking_row_is_payable(mysqli $conn, int $booking_id, int $user_id): bool
{
    try {
        $stmt = $conn->prepare('SELECT id FROM bookings WHERE id = ? AND user_id = ? AND status = "confirmed" AND payment_status != "paid"');
        $stmt->bind_param('ii', $booking_id, $user_id);
        $stmt->execute();
        $ok = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $ok;
    } catch (Throwable $e) {
        error_log('booking_row_is_payable error: ' . $e->getMessage());
        return false;
    }
}

function booking_refund_policy(string $booking_date, string $start_time, float $amount_paid): array
{
    $slot = strtotime($booking_date . ' ' . $start_time);
    $hoursLeft = ($slot - time()) / 3600;

    if ($hoursLeft >= 24) {
        return [
            'allowed' => true,
            'refund' => $amount_paid,
            'fee' => 0.0,
            'label' => 'Free cancellation with full refund.',
        ];
    }
    if ($hoursLeft > 0) {
        $fee = round($amount_paid * 0.5, 2);
        return [
            'allowed' => true,
            'refund' => round($amount_paid - $fee, 2),
            'fee' => $fee,
            'label' => 'Less than 24 hours before your game. A 50% cancellation fee applies.',
        ];
    }
    return [
        'allowed' => false,
        'refund' => 0.0,
        'fee' => 0.0,
        'label' => 'This booking has already started and can no longer be cancelled online.',
    ];
}
