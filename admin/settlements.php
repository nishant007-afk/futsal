<?php
require_once __DIR__ . '/../config/db.php';
require_admin();

$setupFee = manager_setup_fee();
$monthlyFee = manager_monthly_fee();

// Reminder nudge for a manager whose setup fee or renewal is unpaid. Only ever
// offered for those two statuses (the row action is not rendered otherwise) and
// re-checked here so a crafted POST cannot nag a manager with a current account.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_reminder'])) {
    verify_csrf();
    $manager_id = (int)$_POST['send_reminder'];
    $remindStmt = $conn->prepare('SELECT name FROM users WHERE id = ? AND role = "manager"');
    $remindStmt->bind_param('i', $manager_id);
    $remindStmt->execute();
    $remindRow = $remindStmt->get_result()->fetch_assoc();
    // Mirror exactly the status the row shows: no subscription row or an unpaid
    // setup fee reads as "Setup fee due", a past period_end reads as "Overdue".
    $remindSub = $manager_id > 0 ? manager_subscription($manager_id) : null;
    $reminderDue = $remindRow && ($remindSub === null
        || $remindSub['setup_paid_at'] === null
        || ($remindSub['period_end'] !== null && $remindSub['period_end'] < date('Y-m-d')));
    if (!$remindRow) {
        set_flash_error(
            'Manager not found.',
            'That account no longer exists.',
            'Refresh the billing list and try again.',
            'admin/settlements.php'
        );
    } elseif (!$reminderDue) {
        set_flash_error(
            'No reminder needed.',
            $remindRow['name'] . ' has no outstanding subscription payment.',
            'Only overdue or setup-fee-due accounts can be reminded.',
            'admin/settlements.php'
        );
    } else {
        notify_user(
            $manager_id,
            'Subscription payment reminder',
            'Your subscription is overdue — your courts are hidden until payment. Renew from your Subscription page.',
            'fa-bell',
            'manager/subscription.php'
        );
        set_flash('success', 'Payment reminder sent to ' . $remindRow['name'] . '.');
    }
    redirect_self();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_month_paid'])) {
    verify_csrf();
    $target_manager_id = (int)($_POST['manager_id'] ?? 0);
    $admin_message = trim((string)($_POST['message'] ?? ''));
    $channel = trim((string)($_POST['pay_channel'] ?? 'bank'));
    if (!in_array($channel, subscription_payment_channels(), true)) {
        $channel = 'bank';
    }
    $txnRef = trim((string)($_POST['pay_txn_ref'] ?? ''));
    if ($txnRef === '') {
        $txnRef = 'ADMIN-GRANT-' . date('YmdHis');
    }

    $mStmt = $conn->prepare('SELECT id, name, email FROM users WHERE id = ? AND role = "manager"');
    $mStmt->bind_param('i', $target_manager_id);
    $mStmt->execute();
    $mgrInfo = $mStmt->get_result()->fetch_assoc();
    $mStmt->close();

    if (!$mgrInfo) {
        set_flash_error('Manager not found.', 'Could not find that manager account.', 'Please refresh and try again.', 'admin/settlements.php');
        redirect('admin/settlements.php');
    }

    $sub = manager_subscription($target_manager_id);
    $mFee = isset($_POST['amount']) && (float)$_POST['amount'] > 0
        ? round((float)$_POST['amount'], 2)
        : ($sub ? (float)$sub['monthly_fee'] : manager_monthly_fee());

    if ($admin_message === '') {
        $admin_message = 'Congratulations! Admin has confirmed 1 month of your GoalSpace subscription (' . format_price($mFee) . '). Thank you for your partnership.';
    }

    $curEnd = $sub ? $sub['period_end'] : null;
    $newPeriodStart = ($curEnd && $curEnd >= date('Y-m-d')) ? $curEnd : date('Y-m-d');
    $newPeriodEnd = date('Y-m-d', strtotime($newPeriodStart . ' +1 month'));

    if (!$sub) {
        $setupFee = manager_setup_fee();
        $initStmt = $conn->prepare('INSERT INTO manager_subscriptions (manager_id, setup_fee, monthly_fee, period_start, period_end, setup_paid_at, last_paid_at) VALUES (?, ?, ?, ?, ?, CURDATE(), CURDATE())');
        $initStmt->bind_param('iddss', $target_manager_id, $setupFee, $mFee, $newPeriodStart, $newPeriodEnd);
        $initStmt->execute();
        $initStmt->close();
    } else {
        $upStmt = $conn->prepare('UPDATE manager_subscriptions SET period_start = ?, period_end = ?, setup_paid_at = COALESCE(setup_paid_at, CURDATE()), last_paid_at = CURDATE() WHERE manager_id = ?');
        $upStmt->bind_param('ssi', $newPeriodStart, $newPeriodEnd, $target_manager_id);
        $upStmt->execute();
        $upStmt->close();
    }

    $invoice = record_subscription_payment($target_manager_id, 'renewal', $mFee, $channel, $txnRef, $newPeriodStart, $newPeriodEnd);

    notify_user(
        $target_manager_id,
        'Subscription payment confirmed',
        $admin_message,
        'fa-calendar-check',
        'manager/subscription.php'
    );

    $receiptMsg = $invoice['ok'] ? ' (Invoice ' . $invoice['receipt_no'] . ' issued)' : '';
    set_flash('success', 'Marked 1 month subscription as paid for ' . $mgrInfo['name'] . ' (' . format_price($mFee) . ', valid through ' . date('M j, Y', strtotime($newPeriodEnd)) . ')' . $receiptMsg . '.');
    redirect_self();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_setup'])) {
    verify_csrf();
    $manager_id = (int)$_POST['manager_id'];
    $channel = trim((string)($_POST['pay_channel'] ?? ''));
    $txn_ref = trim((string)($_POST['pay_txn_ref'] ?? ''));
    $sub = manager_subscription($manager_id);
    if (!$sub) {
        set_flash_error(
            'No subscription record found.',
            'This manager has no subscription row to update.',
            'Create the subscription record first, then mark the setup fee paid.',
            'admin/settlements.php'
        );
    } elseif ($sub['setup_paid_at'] !== null) {
        set_flash('info', 'That setup fee was already marked as paid.');
    } elseif (!in_array($channel, subscription_payment_channels(), true)) {
        set_flash_error(
            'Payment channel is required.',
            'Choose how the manager paid (eSewa, Khalti or bank transfer) so an invoice can be issued.',
            'Pick a channel and enter the transaction reference, then save again.',
            'admin/settlements.php'
        );
    } elseif ($txn_ref === '') {
        set_flash_error(
            'Transaction reference is required.',
            'The reference from the payment receipt is printed on the manager\'s invoice.',
            'Enter the transaction ID from the receipt, then save again.',
            'admin/settlements.php'
        );
    } else {
        // Period is computed in PHP (not with CURDATE()/DATE_ADD in SQL) so the
        // invoice row and the subscription row are guaranteed to describe the
        // same period.
        $period_start = date('Y-m-d');
        $period_end = date('Y-m-d', strtotime($period_start . ' +1 month'));
        // KEPT (removed per request): the period was set with SQL date functions,
        // so the values were unavailable for the invoice record.
        // $stmt = $conn->prepare('UPDATE manager_subscriptions SET setup_paid_at = CURDATE(), period_start = CURDATE(), period_end = DATE_ADD(CURDATE(), INTERVAL 1 MONTH) WHERE manager_id = ?');
        $stmt = $conn->prepare('UPDATE manager_subscriptions SET setup_paid_at = ?, period_start = ?, period_end = ? WHERE manager_id = ?');
        $stmt->bind_param('sssi', $period_start, $period_start, $period_end, $manager_id);
        if ($stmt->execute()) {
            $invoice = record_subscription_payment($manager_id, 'setup', $setupFee, $channel, $txn_ref, $period_start, $period_end);
            notify_user($manager_id, 'Setup fee received', 'Welcome aboard! Your Rs ' . number_format($setupFee, 0) . ' setup fee is confirmed and your courts are now live.', 'fa-store', 'manager/dashboard.php');
            if ($invoice['ok']) {
                set_flash('success', 'Setup fee marked as paid. Invoice ' . $invoice['receipt_no'] . ' issued.');
            } else {
                set_flash('success', 'Setup fee marked as paid, but the invoice could not be saved: ' . $invoice['error']);
            }
        }
    }
    // PRG back to the exact URL (filter + search + page survive the action).
    redirect_self();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['renew'])) {
    verify_csrf();
    $manager_id = (int)$_POST['manager_id'];
    $channel = trim((string)($_POST['pay_channel'] ?? ''));
    $txn_ref = trim((string)($_POST['pay_txn_ref'] ?? ''));
    $sub = manager_subscription($manager_id);
    if ($sub && $sub['setup_paid_at'] === null) {
        set_flash_error(
            'Setup fee still due.',
            'Record the setup fee before the first monthly charge.',
            'Use "Mark setup paid" first, then record the monthly charge.',
            'admin/settlements.php'
        );
    } elseif (!$sub) {
        set_flash_error(
            'No subscription record found.',
            'This manager has no subscription row to renew.',
            'Create the subscription record first, then record the monthly charge.',
            'admin/settlements.php'
        );
    } elseif (!in_array($channel, subscription_payment_channels(), true)) {
        set_flash_error(
            'Payment channel is required.',
            'Choose how the manager paid so an invoice can be issued.',
            'Pick a channel and enter the transaction reference, then save again.',
            'admin/settlements.php'
        );
    } elseif ($txn_ref === '') {
        set_flash_error(
            'Transaction reference is required.',
            'The reference from the payment receipt is printed on the manager\'s invoice.',
            'Enter the transaction ID from the receipt, then save again.',
            'admin/settlements.php'
        );
    } else {
        $period_start = $sub['period_end'] && $sub['period_end'] >= date('Y-m-d') ? $sub['period_end'] : date('Y-m-d');
        $period_end = date('Y-m-d', strtotime($period_start . ' +30 days'));
        $stmt = $conn->prepare('UPDATE manager_subscriptions SET period_start = ?, period_end = ?, last_paid_at = CURDATE() WHERE manager_id = ?');
        $stmt->bind_param('ssi', $period_start, $period_end, $manager_id);
        if ($stmt->execute()) {
            $invoice = record_subscription_payment($manager_id, 'renewal', $monthlyFee, $channel, $txn_ref, $period_start, $period_end);
            notify_user($manager_id, 'Monthly charge paid', 'Thanks! Your subscription is active until ' . date('M j, Y', strtotime($period_end)) . '.', 'fa-calendar-check', 'manager/dashboard.php');
            if ($invoice['ok']) {
                set_flash('success', 'Monthly charge recorded. Invoice ' . $invoice['receipt_no'] . ' issued.');
            } else {
                set_flash('success', 'Monthly charge recorded, but the invoice could not be saved: ' . $invoice['error']);
            }
        }
    }
    // PRG back to the exact URL (filter + search + page survive the action).
    redirect_self();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_fees'])) {
    verify_csrf();
    $newSetup = max(0, (float)($_POST['setup_fee'] ?? 0));
    $newMonthly = max(0, (float)($_POST['monthly_fee'] ?? 0));
    save_setting('manager_setup_fee', (string)$newSetup);
    save_setting('manager_monthly_fee', (string)$newMonthly);
    set_flash('success', 'Platform subscription pricing updated (Setup: Rs ' . number_format($newSetup, 0) . ', Monthly: Rs ' . number_format($newMonthly, 0) . ').');
    redirect('admin/settlements.php');
}

$managerRows = $conn->query(
    'SELECT u.id, u.name, u.email,
            s.setup_fee, s.setup_paid_at, s.monthly_fee, s.period_start, s.period_end, s.last_paid_at,
            (SELECT COUNT(*) FROM grounds g WHERE g.manager_id = u.id) AS ground_count
     FROM users u
     LEFT JOIN manager_subscriptions s ON s.manager_id = u.id
     WHERE u.role = "manager"
     ORDER BY s.setup_paid_at IS NULL DESC, u.name ASC'
)->fetch_all(MYSQLI_ASSOC);

$today = date('Y-m-d');
$totalSetupCollected = 0;
$totalMonthlyCollected = 0;
foreach ($managerRows as $m) {
    if ($m['setup_paid_at']) {
        $totalSetupCollected += (float)$m['setup_fee'];
    }
    if ($m['last_paid_at'] && $m['last_paid_at'] >= date('Y-m-d', strtotime('-30 days'))) {
        $totalMonthlyCollected += (float)$m['monthly_fee'];
    }
}

// Filter for the admin dashboard's "Overdue Accounts" card, which links straight
// here as admin/settlements.php?filter=overdue. Overdue means the setup fee was
// paid but the paid-through date has already passed.
$billingFilter = in_array($_GET['filter'] ?? '', ['overdue', 'setup_pending', 'active'], true) ? $_GET['filter'] : '';
$isOverdue = function (array $m): bool {
    return $m['setup_paid_at'] !== null && $m['period_end'] !== null && $m['period_end'] < date('Y-m-d');
};
$isSetupPending = function (array $m): bool {
    return $m['setup_paid_at'] === null;
};
$isActive = function (array $m) use ($isOverdue, $isSetupPending): bool {
    return !$isOverdue($m) && !$isSetupPending($m);
};

// Case-insensitive search over manager name/email (GET param `search`). The pill
// counts, the table and the CSV/Excel export all read from the searched set.
$search = trim((string)($_GET['search'] ?? ''));
if (mb_strlen($search) > 80) {
    $search = mb_substr($search, 0, 80);
}
$searchRows = $managerRows;
if ($search !== '') {
    $searchRows = array_values(array_filter($managerRows, function (array $m) use ($search): bool {
        return stripos((string)$m['name'], $search) !== false
            || stripos((string)$m['email'], $search) !== false;
    }));
}

$filteredRows = $searchRows;
if ($billingFilter === 'overdue') {
    $filteredRows = array_values(array_filter($searchRows, $isOverdue));
} elseif ($billingFilter === 'setup_pending') {
    $filteredRows = array_values(array_filter($searchRows, $isSetupPending));
} elseif ($billingFilter === 'active') {
    $filteredRows = array_values(array_filter($searchRows, $isActive));
}
$overdueTotal = count(array_filter($searchRows, $isOverdue));
$pendingTotal = count(array_filter($searchRows, $isSetupPending));
$activeTotal = count(array_filter($searchRows, $isActive));

// qs_url keeps the active search (and every other param) when the pill changes.
$billingFilterUrl = function (string $key): string {
    return qs_url('admin/settlements.php', ['filter' => $key]);
};

// Export links keep the active filter + search (unlike qs_url, which strips the
// export params itself, so they are merged in by hand here).
$exportUrl = function (array $over): string {
    $q = array_merge($_GET, $over);
    unset($q['history'], $q['page']);
    foreach ($q as $k => $v) {
        if ($v === '' || $v === null) {
            unset($q[$k]);
        }
    }
    return base_url('admin/settlements.php' . ($q ? '?' . http_build_query($q) : ''));
};

// KEPT (removed per request): the export iterated $managerRows, so the CSV and
// Excel files always contained every manager no matter which pill (All / Overdue /
// Setup unpaid / Active) was active - and no matter what the search box matched.
if (isset($_GET['export']) || isset($_GET['export_excel'])) {
    $rows = [['Manager', 'Email', 'Grounds', 'Setup Fee (Rs)', 'Setup Paid At', 'Monthly Fee (Rs)', 'Period Start', 'Period End', 'Last Paid At']];
    foreach ($filteredRows as $m) {
        $rows[] = [$m['name'], $m['email'], $m['ground_count'], $m['setup_fee'] ?? '', $m['setup_paid_at'] ?? '', $m['monthly_fee'] ?? '', $m['period_start'] ?? '', $m['period_end'] ?? '', $m['last_paid_at'] ?? ''];
    }
    if (isset($_GET['export_excel'])) {
        export_excel($rows, 'manager-billing.xlsx');
    }
    export_csv($rows, 'manager-billing.csv');
}

/* ---------------------------------------------------------------
   Payment history (?history=1): every confirmed setup fee and
   renewal across all managers, straight from subscription_payments.
   --------------------------------------------------------------- */
$showHistory = isset($_GET['history']) && $_GET['history'] !== '';
$historyRows = [];
$historyTotal = 0;
$historyPage = 1;
$historyTotalPages = 1;
$drFrom = '';
$drTo = '';
$drRange = '';
if ($showHistory) {
    [$drFrom, $drTo, $drRange] = resolve_date_range();

    $hWhere = ['1=1'];
    $hParams = [];
    $hTypes = '';
    if ($drFrom !== '') {
        $hWhere[] = 'p.paid_at >= ?';
        $hParams[] = $drFrom;
        $hTypes .= 's';
    }
    if ($drTo !== '') {
        $hWhere[] = 'p.paid_at <= ?';
        $hParams[] = $drTo;
        $hTypes .= 's';
    }
    $hWhereSql = implode(' AND ', $hWhere);

    $hCount = $conn->prepare('SELECT COUNT(*) c FROM subscription_payments p WHERE ' . $hWhereSql);
    if ($hTypes !== '') {
        $hCount->bind_param($hTypes, ...$hParams);
    }
    $hCount->execute();
    $historyTotal = (int)($hCount->get_result()->fetch_assoc()['c'] ?? 0);

    $perPage = 20;
    $historyTotalPages = max(1, (int)ceil($historyTotal / $perPage));
    $historyPage = max(1, min($historyTotalPages, (int)($_GET['page'] ?? 1)));
    $offset = ($historyPage - 1) * $perPage;

    $hSel = $conn->prepare(
        'SELECT p.kind, p.amount, p.channel, p.txn_ref, p.receipt_no, p.period_start, p.period_end, p.paid_at,
                u.name AS manager_name, u.email AS manager_email
         FROM subscription_payments p
         JOIN users u ON u.id = p.manager_id
         WHERE ' . $hWhereSql . '
         ORDER BY p.paid_at DESC, p.id DESC
         LIMIT ? OFFSET ?'
    );
    $hSel->bind_param($hTypes . 'ii', ...array_merge($hParams, [$perPage, $offset]));
    $hSel->execute();
    $historyRows = $hSel->get_result()->fetch_all(MYSQLI_ASSOC);
}

$page_title = $showHistory ? 'Payment history' : 'Manager billing';
require __DIR__ . '/../includes/header.php';
?>

<style>
/* Clean, robust settlements table styling with strict zero word-wrapping */
.table-wrap.settlements-table-wrap {
    overflow-x: auto !important;
    max-width: 100% !important;
    border: 1px solid var(--line) !important;
    border-radius: var(--r-md) !important;
    background: var(--bg) !important;
    -webkit-overflow-scrolling: touch;
    box-shadow: none !important;
    margin-bottom: 24px;
}
.settlements-table {
    width: 100%;
    min-width: 960px;
    border-collapse: collapse;
    font-size: 13.5px;
    table-layout: auto;
}
.settlements-table thead {
    background: var(--bg-soft);
    display: table-header-group !important;
}
.settlements-table tbody {
    display: table-row-group !important;
}
.settlements-table tr {
    display: table-row;
}
.settlements-table tr.is-hidden,
.settlements-table tr[hidden],
#settlementsEmptyRow.is-hidden,
#settlementsEmptyRow[hidden] {
    display: none !important;
}
.settlements-table th,
.settlements-table td {
    display: table-cell !important;
    padding: 13px 18px !important;
    border-bottom: 1px solid var(--line) !important;
    vertical-align: middle !important;
    white-space: nowrap !important;
    word-break: keep-all !important;
    overflow-wrap: normal !important;
    text-align: left;
}
.settlements-table th {
    font-size: 12px;
    font-weight: 600;
    color: var(--muted);
    text-transform: none;
    letter-spacing: 0;
    background: var(--bg-soft);
}
.settlements-table th.num,
.settlements-table td.num {
    text-align: right;
}
.settlements-table tr:last-child td {
    border-bottom: none !important;
}
.settlements-table tr:hover td {
    background: var(--bg-soft) !important;
}

.sm-manager-cell {
    display: flex;
    flex-direction: column;
    gap: 2px;
    white-space: nowrap !important;
}
.sm-manager-name {
    font-weight: 600;
    color: var(--ink);
    line-height: 1.3;
    white-space: nowrap !important;
}
.sm-manager-email {
    font-size: 12px;
    color: var(--muted);
    line-height: 1.3;
    white-space: nowrap !important;
}

.sm-count-badge {
    display: inline-flex;
    align-items: center;
    gap: 7.5px !important;
    font-size: 12px;
    font-weight: 500;
    color: var(--ink-2);
    background: var(--bg-soft);
    border: 1px solid var(--line);
    border-radius: var(--r-sm);
    padding: 3.5px 9px;
    white-space: nowrap !important;
}
.sm-count-badge i {
    font-size: 11.5px;
    color: var(--muted);
    flex-shrink: 0;
    margin-right: 0 !important;
}

.sm-fee-cell {
    display: flex;
    flex-direction: column;
    gap: 2px;
    white-space: nowrap !important;
}
.sm-fee-val {
    font-weight: 600;
    color: var(--ink);
    font-variant-numeric: tabular-nums;
    white-space: nowrap !important;
}
.sm-fee-status {
    font-size: 11.5px;
    display: inline-flex;
    align-items: center;
    gap: 6.5px !important;
    line-height: 1.2;
    white-space: nowrap !important;
}
.sm-fee-status i {
    font-size: 11px;
    flex-shrink: 0;
    margin-right: 0 !important;
}
.sm-fee-status--paid {
    color: #10b981;
}
.sm-fee-status--due {
    color: #f59e0b;
}
.sm-fee-status--muted {
    color: var(--muted);
}

.sm-period-cell {
    display: flex;
    flex-direction: column;
    gap: 2px;
    white-space: nowrap !important;
}
.sm-period-range {
    font-size: 13px;
    font-weight: 500;
    color: var(--ink);
    font-variant-numeric: tabular-nums;
    white-space: nowrap !important;
}
.sm-period-note {
    font-size: 11.5px;
    line-height: 1.2;
    white-space: nowrap !important;
}
.sm-period-note--overdue {
    color: #ef4444;
    font-weight: 500;
}
.sm-period-note--active {
    color: var(--muted);
}

.sm-row-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: nowrap !important;
    justify-content: flex-end;
    white-space: nowrap !important;
}
.sm-row-actions .btn {
    white-space: nowrap !important;
}
.badge {
    display: inline-flex !important;
    align-items: center !important;
    gap: 7.5px !important;
    white-space: nowrap !important;
}
.badge i, .badge svg {
    font-size: 11px !important;
    flex-shrink: 0 !important;
    margin-right: 0 !important;
}

/* History table items */
.sm-invoice-cell {
    display: flex;
    flex-direction: column;
    gap: 2px;
    white-space: nowrap !important;
}
.sm-invoice-no {
    font-size: 13px;
    color: var(--ink);
    white-space: nowrap !important;
}
.sm-invoice-txn {
    font-size: 11.5px;
    white-space: nowrap !important;
}
.sm-channel-tag {
    display: inline-flex;
    align-items: center;
    gap: 7.5px !important;
    font-size: 12.5px;
    color: var(--ink-2);
    white-space: nowrap !important;
}
.sm-channel-tag i {
    font-size: 11.5px;
    color: var(--muted);
    flex-shrink: 0;
    margin-right: 0 !important;
}

/* Override any mobile grid disruptions specifically for settlements table */
@media (max-width: 720px) {
    .table-wrap.settlements-table-wrap {
        overflow-x: auto !important;
        display: block !important;
        border: 1px solid var(--line) !important;
        background: var(--bg) !important;
        border-radius: var(--r-md) !important;
    }
    .settlements-table {
        min-width: 920px !important;
        width: 100% !important;
    }
    .settlements-table thead {
        display: table-header-group !important;
    }
    .settlements-table tbody tr:not(.is-hidden):not([hidden]) {
        display: table-row !important;
        grid-template-columns: none !important;
        gap: 0 !important;
        padding: 0 !important;
        border: none !important;
        background: transparent !important;
    }
    .settlements-table tbody tr.is-hidden,
    .settlements-table tbody tr[hidden] {
        display: none !important;
    }
    .settlements-table td {
        display: table-cell !important;
        padding: 12px 16px !important;
        border-bottom: 1px solid var(--line) !important;
        white-space: nowrap !important;
        word-break: keep-all !important;
        overflow-wrap: normal !important;
    }
    .settlements-table td::before {
        display: none !important;
    }
}
</style>

<div class="page-head">
    <div class="title-back-row">
        <a href="<?php echo base_url('admin/dashboard.php'); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
        <h1 class="page-title"><?php echo $showHistory ? 'Payment history' : 'Manager billing'; ?></h1>
    </div>
    <div class="actions">
        <?php if ($showHistory): ?>
            <span class="courts-count-pill"><?php echo $historyTotal; ?> invoice<?php echo $historyTotal === 1 ? '' : 's'; ?></span>
            <a href="<?php echo e(qs_url('admin/settlements.php', ['history' => '', 'page' => ''])); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i> Back to billing</a>
        <?php else: ?>
            <a href="<?php echo e(qs_url('admin/settlements.php', ['history' => '1', 'page' => ''])); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-clock-rotate-left"></i> Payment history</a>
            <button type="button" class="btn btn-primary btn-sm" onclick="document.getElementById('feeConfigModal').style.display='flex'"><i class="fa-solid fa-gear"></i> Edit fees</button>
            <a href="<?php echo e($exportUrl(['export_excel' => 1])); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-file-excel"></i> Export Excel</a>
            <a href="<?php echo e($exportUrl(['export' => 1])); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
        <?php endif; ?>
    </div>
</div>

<div id="feeConfigModal" class="modal-wrap" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
    <div class="modal" role="dialog" aria-labelledby="feeModalTitle" style="max-width:440px;">
        <div class="modal-head">
            <h2 id="feeModalTitle"><i class="fa-solid fa-sliders"></i> Platform subscription fees</h2>
            <button type="button" class="modal-close" onclick="document.getElementById('feeConfigModal').style.display='none'" aria-label="Close">&times;</button>
        </div>
        <form method="post" action="<?php echo base_url('admin/settlements.php'); ?>">
            <?php echo csrf_field(); ?>
            <div class="modal-body" style="padding:16px 20px;">
                <p class="muted" style="margin-bottom:14px; font-size:13px;">Configure the default setup and monthly subscription fees charged to managers.</p>
                <div class="form-group">
                    <label for="setupFeeInput" style="display:block; font-weight:600; margin-bottom:4px; font-size:13px;">Setup fee (Rs)</label>
                    <input type="number" id="setupFeeInput" name="setup_fee" value="<?php echo e($setupFee); ?>" min="0" step="50" required class="input" style="width:100%;">
                </div>
                <div class="form-group" style="margin-top:14px;">
                    <label for="monthlyFeeInput" style="display:block; font-weight:600; margin-bottom:4px; font-size:13px;">Monthly subscription fee (Rs)</label>
                    <input type="number" id="monthlyFeeInput" name="monthly_fee" value="<?php echo e($monthlyFee); ?>" min="0" step="50" required class="input" style="width:100%;">
                </div>
            </div>
            <div class="modal-foot" style="padding:12px 20px; display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('feeConfigModal').style.display='none'">Cancel</button>
                <button type="submit" name="update_fees" value="1" class="btn btn-primary btn-sm"><i class="fa-solid fa-check"></i> Save pricing</button>
            </div>
        </form>
    </div>
</div>

<?php if (!$showHistory): ?>
<div class="stat-grid tight">
    <div class="stat reveal">
        <div class="stat-icon"><i class="fa-solid fa-file-invoice-dollar"></i></div>
        <h3>Setup fee</h3>
        <p class="stat-amount">Rs <?php echo number_format($setupFee, 0); ?></p>
        <span class="muted"><?php echo format_price($totalSetupCollected); ?> collected</span>
    </div>
    <div class="stat reveal">
        <div class="stat-icon"><i class="fa-solid fa-calendar-week"></i></div>
        <h3>Monthly charge</h3>
        <p class="stat-amount">Rs <?php echo number_format($monthlyFee, 0); ?></p>
        <span class="muted"><?php echo format_price($totalMonthlyCollected); ?> last 30 days</span>
    </div>
</div>

<div class="courts-toolbar reveal" style="margin-top: 18px; margin-bottom: 20px;">
    <form method="get" action="<?php echo e(base_url('admin/settlements.php')); ?>" class="courts-search">
        <div class="toolbar-flex-main">
            <div class="search-field sf-grow">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="text" id="mSearch" name="search" placeholder="Search manager name or email" value="<?php echo e($search); ?>" autocomplete="off" aria-label="Search manager name or email">
            </div>
            <div class="search-field">
                <i class="fa-solid fa-filter" aria-hidden="true"></i>
                <select id="billingFilterSelect" name="filter" aria-label="Filter accounts by status">
                    <option value="">All statuses (<?php echo count($managerRows); ?>)</option>
                    <option value="active" <?php echo $billingFilter === 'active' ? 'selected' : ''; ?>>Active (<?php echo $activeTotal; ?>)</option>
                    <option value="overdue" <?php echo $billingFilter === 'overdue' ? 'selected' : ''; ?>>Overdue (<?php echo $overdueTotal; ?>)</option>
                    <option value="setup_pending" <?php echo $billingFilter === 'setup_pending' ? 'selected' : ''; ?>>Setup unpaid (<?php echo $pendingTotal; ?>)</option>
                </select>
            </div>
            <div class="toolbar-actions">
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
                <?php if ($search !== '' || $billingFilter !== ''): ?>
                    <a href="<?php echo e(base_url('admin/settlements.php')); ?>" class="btn btn-outline btn-sm">Clear</a>
                <?php endif; ?>
            </div>
        </div>
    </form>
</div>

<div class="table-wrap settlements-table-wrap reveal">
    <table class="settlements-table">
        <thead>
            <tr>
                <th style="min-width: 190px;">Manager</th>
                <th style="min-width: 90px;">Courts</th>
                <th style="min-width: 130px;">Setup fee</th>
                <th style="min-width: 130px;">Monthly fee</th>
                <th style="min-width: 170px;">Billing period</th>
                <th style="min-width: 110px;">Status</th>
                <th style="min-width: 160px; text-align: right;">Actions</th>
            </tr>
        </thead>
        <tbody>
            <tr id="settlementsEmptyRow" class="<?php echo empty($filteredRows) ? '' : 'is-hidden'; ?>" <?php echo empty($filteredRows) ? '' : 'hidden'; ?> style="<?php echo empty($filteredRows) ? '' : 'display:none !important;'; ?>">
                <td colspan="7" class="muted table-empty" id="settlementsEmptyMsg" style="text-align:center; padding:32px 16px;">
                    <?php echo $search !== ''
                        ? 'No managers match your search.'
                        : ($billingFilter === 'overdue'
                            ? 'No overdue accounts — all subscriptions are current.'
                            : ($billingFilter === 'setup_pending'
                                ? 'No managers are awaiting a setup fee.'
                                : ($billingFilter === 'active' ? 'No active subscriptions found.' : 'No managers yet.'))); ?>
                </td>
            </tr>
            <?php foreach ($searchRows as $m): ?>
                <?php
                $status = 'no_sub';
                if ($m['setup_paid_at'] === null) {
                    $status = 'setup_pending';
                } elseif ($m['period_end'] && $m['period_end'] < $today) {
                    $status = 'overdue';
                } else {
                    $status = 'active';
                }
                $isRowHidden = ($billingFilter !== '' && $status !== $billingFilter);
                ?>
                <tr class="settlement-row<?php echo $isRowHidden ? ' is-hidden' : ''; ?>" data-billing-status="<?php echo e($status); ?>" <?php echo $isRowHidden ? 'hidden' : ''; ?> style="<?php echo $isRowHidden ? 'display:none !important;' : ''; ?>">
                    <td data-label="Manager">
                        <div class="sm-manager-cell">
                            <span class="sm-manager-name"><?php echo e($m['name']); ?></span>
                            <span class="sm-manager-email"><?php echo e($m['email']); ?></span>
                        </div>
                    </td>
                    <td data-label="Courts">
                        <span class="sm-count-badge">
                            <i class="fa-solid fa-store" aria-hidden="true"></i>
                            <span><?php echo (int)$m['ground_count']; ?> <?php echo (int)$m['ground_count'] === 1 ? 'court' : 'courts'; ?></span>
                        </span>
                    </td>
                    <td data-label="Setup fee">
                        <div class="sm-fee-cell">
                            <span class="sm-fee-val">Rs <?php echo number_format((float)$m['setup_fee'], 0); ?></span>
                            <?php if ($m['setup_paid_at']): ?>
                                <span class="sm-fee-status sm-fee-status--paid"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Paid <?php echo e(date('M j, Y', strtotime($m['setup_paid_at']))); ?></span>
                            <?php else: ?>
                                <span class="sm-fee-status sm-fee-status--due"><i class="fa-solid fa-clock" aria-hidden="true"></i> Unpaid</span>
                            <?php endif; ?>
                        </div>
                    </td>
                    <td data-label="Monthly fee">
                        <div class="sm-fee-cell">
                            <span class="sm-fee-val">Rs <?php echo number_format((float)$m['monthly_fee'], 0); ?></span>
                            <span class="sm-fee-status sm-fee-status--muted">per month</span>
                        </div>
                    </td>
                    <td data-label="Billing period">
                        <?php if (!empty($m['period_end']) && !empty($m['period_start'])): ?>
                            <div class="sm-period-cell">
                                <span class="sm-period-range"><?php echo e(date('M j', strtotime($m['period_start']))); ?> &ndash; <?php echo e(date('M j, Y', strtotime($m['period_end']))); ?></span>
                                <?php if ($status === 'overdue'): ?>
                                    <span class="sm-period-note sm-period-note--overdue"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i> Overdue since <?php echo e(date('M j', strtotime($m['period_end']))); ?></span>
                                <?php else: ?>
                                    <span class="sm-period-note sm-period-note--active">Valid thru <?php echo e(date('M j, Y', strtotime($m['period_end']))); ?></span>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <span class="muted">&mdash;</span>
                        <?php endif; ?>
                    </td>
                    <td data-label="Status">
                        <?php if ($status === 'active'): ?>
                            <span class="badge badge-confirmed"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Active</span>
                        <?php elseif ($status === 'overdue'): ?>
                            <span class="badge badge-cancelled"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i> Overdue</span>
                        <?php elseif ($status === 'setup_pending'): ?>
                            <span class="badge badge-pending"><i class="fa-solid fa-clock" aria-hidden="true"></i> Setup due</span>
                        <?php else: ?>
                            <span class="badge badge-pending"><i class="fa-solid fa-circle-question" aria-hidden="true"></i> No sub</span>
                        <?php endif; ?>
                    </td>
                    <td data-label="Actions" class="sm-actions-col">
                        <div class="row-actions sm-row-actions">
                            <?php if ($status === 'setup_pending' || !$m['setup_paid_at']): ?>
                                <button type="button" class="btn btn-primary btn-xs"
                                        onclick="openSetupPaidModal(<?php echo (int)$m['id']; ?>, '<?php echo e(addslashes($m['name'])); ?>', <?php echo (float)$m['setup_fee']; ?>)"
                                        title="Record setup fee payment and issue invoice">
                                    <i class="fa-solid fa-receipt" aria-hidden="true"></i> Mark setup paid
                                </button>
                            <?php else: ?>
                                <button type="button" class="btn btn-outline btn-xs"
                                        onclick="openMarkPaidModal(<?php echo (int)$m['id']; ?>, '<?php echo e(addslashes($m['name'])); ?>', <?php echo (float)$m['monthly_fee']; ?>)"
                                        title="Record monthly subscription payment and issue invoice">
                                    <i class="fa-solid fa-credit-card" aria-hidden="true"></i> Record payment
                                </button>
                            <?php endif; ?>

                            <?php if ($status === 'overdue' || $status === 'setup_pending'): ?>
                                <?php echo post_action_form('', 'send_reminder', (string)$m['id'], '<i class="fa-solid fa-bell" aria-hidden="true"></i> Remind', 'btn btn-outline btn-xs'); ?>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var filterSelect = document.getElementById('billingFilterSelect');
    var searchInput = document.getElementById('mSearch');
    var rows = document.querySelectorAll('.settlement-row');
    var emptyRow = document.getElementById('settlementsEmptyRow');
    var emptyMsg = document.getElementById('settlementsEmptyMsg');

    var emptyMessages = {
        '': 'No managers found.',
        'overdue': 'No overdue accounts — all subscriptions are current.',
        'setup_pending': 'No managers are awaiting a setup fee.',
        'active': 'No active subscriptions found.'
    };

    function applyFilters(updateHistory) {
        var filter = filterSelect ? filterSelect.value : '';
        var query = searchInput ? searchInput.value.trim().toLowerCase() : '';
        var visibleCount = 0;

        rows.forEach(function (row) {
            var status = row.getAttribute('data-billing-status');
            var text = row.textContent.toLowerCase();
            var matchesStatus = !filter || status === filter;
            var matchesSearch = !query || text.indexOf(query) !== -1;

            if (matchesStatus && matchesSearch) {
                row.classList.remove('is-hidden');
                row.hidden = false;
                row.style.setProperty('display', '', '');
                visibleCount++;
            } else {
                row.classList.add('is-hidden');
                row.hidden = true;
                row.style.setProperty('display', 'none', 'important');
            }
        });

        if (emptyRow && emptyMsg) {
            if (visibleCount === 0) {
                emptyMsg.textContent = query !== ''
                    ? 'No managers match "' + query + '".'
                    : (emptyMessages[filter] || 'No accounts found.');
                emptyRow.classList.remove('is-hidden');
                emptyRow.hidden = false;
                emptyRow.style.setProperty('display', '', '');
            } else {
                emptyRow.classList.add('is-hidden');
                emptyRow.hidden = true;
                emptyRow.style.setProperty('display', 'none', 'important');
            }
        }

        if (updateHistory) {
            var url = new URL(window.location.href);
            if (filter) {
                url.searchParams.set('filter', filter);
            } else {
                url.searchParams.delete('filter');
            }
            if (query) {
                url.searchParams.set('search', query);
            } else {
                url.searchParams.delete('search');
            }
            window.history.replaceState({}, '', url.toString());
        }
    }

    if (filterSelect) {
        filterSelect.addEventListener('change', function () {
            applyFilters(true);
        });
    }

    if (searchInput) {
        searchInput.addEventListener('input', function () {
            applyFilters(true);
        });
    }

    window.addEventListener('popstate', function () {
        var params = new URLSearchParams(window.location.search);
        if (filterSelect) {
            filterSelect.value = params.get('filter') || '';
        }
        if (searchInput) {
            searchInput.value = params.get('search') || '';
        }
        applyFilters(false);
    });
});
</script>
<?php else: /* ---- Payment history view ---- */ ?>

<?php echo date_range_toolbar(function (array $over): string {
    return qs_url('admin/settlements.php', $over);
}, $drFrom, $drTo, $drRange); ?>

<div class="table-wrap settlements-table-wrap reveal">
    <table class="settlements-table">
        <thead>
            <tr>
                <th style="min-width: 140px;">Invoice</th>
                <th style="min-width: 180px;">Manager</th>
                <th style="min-width: 100px;">Kind</th>
                <th style="min-width: 110px;" class="num">Amount</th>
                <th style="min-width: 120px;">Channel</th>
                <th style="min-width: 170px;">Billing period</th>
                <th style="min-width: 120px;">Date paid</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!$historyRows): ?>
                <tr>
                    <td colspan="7" class="muted table-empty" style="text-align:center; padding:32px 16px;">
                        <i class="fa-solid fa-file-invoice muted" style="font-size:28px; display:block; margin-bottom:8px;"></i>
                        <?php echo ($drFrom !== '' || $drTo !== '')
                            ? 'No payments recorded in this date range.'
                            : 'No payments recorded yet.'; ?>
                    </td>
                </tr>
            <?php endif; ?>
            <?php foreach ($historyRows as $p): ?>
                <tr>
                    <td data-label="Invoice">
                        <div class="sm-invoice-cell">
                            <span class="sm-invoice-no font-mono strong"><?php echo e($p['receipt_no']); ?></span>
                            <span class="sm-invoice-txn muted">Ref <?php echo e($p['txn_ref']); ?></span>
                        </div>
                    </td>
                    <td data-label="Manager">
                        <div class="sm-manager-cell">
                            <span class="sm-manager-name"><?php echo e($p['manager_name']); ?></span>
                            <span class="sm-manager-email muted"><?php echo e($p['manager_email']); ?></span>
                        </div>
                    </td>
                    <td data-label="Kind">
                        <span class="badge <?php echo $p['kind'] === 'setup' ? 'badge-info' : 'badge-confirmed'; ?>">
                            <?php echo e(subscription_kind_label($p['kind'])); ?>
                        </span>
                    </td>
                    <td class="num font-mono strong" data-label="Amount"><?php echo format_price((float)$p['amount']); ?></td>
                    <td data-label="Channel">
                        <span class="sm-channel-tag"><i class="fa-solid fa-building-columns"></i> <?php echo e(subscription_channel_label($p['channel'])); ?></span>
                    </td>
                    <td data-label="Billing period">
                        <?php if ($p['period_start']): ?>
                            <span class="sm-period-range"><?php echo e(date('M j', strtotime($p['period_start']))); ?> &ndash; <?php echo e(date('M j, Y', strtotime($p['period_end']))); ?></span>
                        <?php else: ?>
                            <span class="muted">&mdash;</span>
                        <?php endif; ?>
                    </td>
                    <td data-label="Date paid"><?php echo e(date('M j, Y', strtotime($p['paid_at']))); ?></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>

<div style="display:flex; justify-content:center; margin-top:18px;">
    <?php echo pagination_html(
        fn(int $p): string => qs_url('admin/settlements.php', ['page' => $p]),
        $historyPage,
        $historyTotalPages,
        'Payment history pages'
    ); ?>
</div>
<?php endif; ?>

<!-- Modal: Mark Setup Fee Paid -->
<div id="markSetupModal" class="modal-wrap" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
    <div class="modal" role="dialog" aria-labelledby="markSetupTitle" style="max-width:500px;">
        <div class="modal-head">
            <h2 id="markSetupTitle"><i class="fa-solid fa-receipt"></i> Mark setup fee paid</h2>
            <button type="button" class="modal-close" onclick="document.getElementById('markSetupModal').style.display='none'" aria-label="Close">&times;</button>
        </div>
        <form method="post" action="<?php echo base_url('admin/settlements.php'); ?>">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="manager_id" id="setupManagerId" value="">
            <div class="modal-body" style="padding:20px 24px; display:flex; flex-direction:column; gap:16px;">
                <p style="font-size:13px; color:var(--ink-2); margin:0;">
                    Record setup fee payment for <strong id="setupManagerName" style="color:var(--ink);"></strong>. Once recorded, an invoice will be issued and their courts will go live immediately.
                </p>
                <div class="form-row" style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                    <div class="form-group">
                        <label style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Setup fee</label>
                        <div class="input" style="width:100%; font-weight:600; font-variant-numeric:tabular-nums; background:var(--bg-soft); display:flex; align-items:center;" id="setupFeeDisplay">
                            Rs <?php echo number_format($setupFee, 0); ?>
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="setupPayChannel" style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Payment channel</label>
                        <select id="setupPayChannel" name="pay_channel" class="input" style="width:100%;" required>
                            <?php foreach (subscription_payment_channels() as $ch): ?>
                                <option value="<?php echo e($ch); ?>"><?php echo e(subscription_channel_label($ch)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label for="setupTxnRef" style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Transaction reference</label>
                    <input type="text" id="setupTxnRef" name="pay_txn_ref" class="input" style="width:100%;" placeholder="e.g. 240310001234 or bank slip #" required>
                </div>
            </div>
            <div class="modal-foot" style="padding:16px 24px; display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('markSetupModal').style.display='none'">Cancel</button>
                <button type="submit" name="mark_setup" value="1" class="btn btn-primary btn-sm"><i class="fa-solid fa-check"></i> Confirm &amp; issue invoice</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Mark 1-Month Subscription Paid + Write Message -->
<div id="markPaidModal" class="modal-wrap" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
    <div class="modal" role="dialog" aria-labelledby="markPaidTitle" style="max-width:520px;">
        <div class="modal-head">
            <h2 id="markPaidTitle"><i class="fa-solid fa-gift"></i> Mark 1-month subscription paid</h2>
            <button type="button" class="modal-close" onclick="document.getElementById('markPaidModal').style.display='none'" aria-label="Close">&times;</button>
        </div>
        <form method="post" action="<?php echo base_url('admin/settlements.php'); ?>">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="manager_id" id="paidManagerId" value="">
            <div class="modal-body" style="padding:20px 24px; display:flex; flex-direction:column; gap:16px;">
                <p style="font-size:13px; color:var(--ink-2); margin:0;">
                    Record 1 month of subscription payment for <strong id="paidManagerName" style="color:var(--ink);"></strong>. An invoice will be generated and a notification sent to the manager.
                </p>
                <div class="form-row" style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                    <div class="form-group">
                        <label for="paidAmount" style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Amount (Rs)</label>
                        <input type="number" step="1" min="1" id="paidAmount" name="amount" class="input" style="width:100%; font-variant-numeric:tabular-nums;" required>
                    </div>
                    <div class="form-group">
                        <label for="paidChannel" style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Payment channel</label>
                        <select id="paidChannel" name="pay_channel" class="input" style="width:100%;">
                            <?php foreach (subscription_payment_channels() as $ch): ?>
                                <option value="<?php echo e($ch); ?>"><?php echo e(subscription_channel_label($ch)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label for="paidTxnRef" style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Transaction reference</label>
                    <input type="text" id="paidTxnRef" name="pay_txn_ref" class="input" style="width:100%;" placeholder="Leave blank to generate an admin reference">
                </div>
                <div class="form-group">
                    <label for="adminPaidMsg" style="display:block; font-weight:600; font-size:13px; margin-bottom:6px;">Message to manager</label>
                    <textarea id="adminPaidMsg" name="message" rows="3" class="input" style="width:100%; font-family:inherit; font-size:13px; line-height:1.5;" required placeholder="Write a note to the manager..."></textarea>
                    <span class="muted" style="font-size:12px;">The manager will see this notification in their portal and receive the invoice.</span>
                </div>
            </div>
            <div class="modal-foot" style="padding:16px 24px; display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('markPaidModal').style.display='none'">Cancel</button>
                <button type="submit" name="mark_month_paid" value="1" class="btn btn-primary btn-sm"><i class="fa-solid fa-check"></i> Confirm &amp; issue invoice</button>
            </div>
        </form>
    </div>
</div>

<script>
function openSetupPaidModal(id, name, fee) {
    document.getElementById('setupManagerId').value = id;
    document.getElementById('setupManagerName').textContent = name;
    document.getElementById('setupFeeDisplay').textContent = 'Rs ' + Number(fee || <?php echo (float)$setupFee; ?>).toLocaleString();
    document.getElementById('setupTxnRef').value = '';
    document.getElementById('markSetupModal').style.display = 'flex';
}
function openMarkPaidModal(id, name, fee) {
    document.getElementById('paidManagerId').value = id;
    document.getElementById('paidManagerName').textContent = name;
    document.getElementById('paidAmount').value = fee || <?php echo (float)$monthlyFee; ?>;
    document.getElementById('paidTxnRef').value = '';
    document.getElementById('adminPaidMsg').value = 'We have marked 1 month of your GoalSpace subscription as paid. Thank you for your partnership.';
    document.getElementById('markPaidModal').style.display = 'flex';
}
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
