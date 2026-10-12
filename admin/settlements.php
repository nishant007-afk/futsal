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

$page_title = $showHistory ? 'Payment History' : 'Manager Billing';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
    <div class="title-back-row">
        <a href="<?php echo base_url('admin/dashboard.php'); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
        <h1 class="page-title"><?php echo $showHistory ? 'Payment history' : 'Manager Billing'; ?></h1>
    </div>
    <div class="actions">
        <?php if ($showHistory): ?>
            <span class="courts-count-pill"><?php echo $historyTotal; ?> invoice<?php echo $historyTotal === 1 ? '' : 's'; ?></span>
            <a href="<?php echo e(qs_url('admin/settlements.php', ['history' => '', 'page' => ''])); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i> Back to billing</a>
        <?php else: ?>
            <a href="<?php echo e(qs_url('admin/settlements.php', ['history' => '1', 'page' => ''])); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-clock-rotate-left"></i> Payment history</a>
            <button type="button" class="btn btn-primary btn-sm" onclick="document.getElementById('feeConfigModal').style.display='flex'"><i class="fa-solid fa-gear"></i> Edit Fees</button>
            <a href="<?php echo e($exportUrl(['export_excel' => 1])); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-file-excel"></i> Export Excel</a>
            <a href="<?php echo e($exportUrl(['export' => 1])); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
        <?php endif; ?>
    </div>
</div>

<div id="feeConfigModal" class="modal-wrap" style="display:none;" onclick="if(event.target===this)this.style.display='none'">
    <div class="modal" role="dialog" aria-labelledby="feeModalTitle" style="max-width:440px;">
        <div class="modal-head">
            <h2 id="feeModalTitle"><i class="fa-solid fa-sliders"></i> Platform Subscription Fees</h2>
            <button type="button" class="modal-close" onclick="document.getElementById('feeConfigModal').style.display='none'" aria-label="Close">&times;</button>
        </div>
        <form method="post" action="<?php echo base_url('admin/settlements.php'); ?>">
            <?php echo csrf_field(); ?>
            <div class="modal-body" style="padding:16px 20px;">
                <p class="muted" style="margin-bottom:14px; font-size:13px;">Configure the default setup and monthly subscription fees charged to managers.</p>
                <div class="form-group">
                    <label for="setupFeeInput" style="display:block; font-weight:600; margin-bottom:4px; font-size:13px;">Setup Fee (Rs)</label>
                    <input type="number" id="setupFeeInput" name="setup_fee" value="<?php echo e($setupFee); ?>" min="0" step="50" required class="input" style="width:100%;">
                </div>
                <div class="form-group" style="margin-top:14px;">
                    <label for="monthlyFeeInput" style="display:block; font-weight:600; margin-bottom:4px; font-size:13px;">Monthly Subscription Fee (Rs)</label>
                    <input type="number" id="monthlyFeeInput" name="monthly_fee" value="<?php echo e($monthlyFee); ?>" min="0" step="50" required class="input" style="width:100%;">
                </div>
            </div>
            <div class="modal-foot" style="padding:12px 20px; display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" class="btn btn-outline btn-sm" onclick="document.getElementById('feeConfigModal').style.display='none'">Cancel</button>
                <button type="submit" name="update_fees" value="1" class="btn btn-primary btn-sm"><i class="fa-solid fa-check"></i> Save Pricing</button>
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

<div class="court-location-pills" role="tablist" aria-label="Filter accounts" style="margin-bottom: 20px;">
    <a class="loc-pill<?php echo $billingFilter === '' ? ' active' : ''; ?>" href="<?php echo $billingFilterUrl(''); ?>"
       data-filter="" role="tab" <?php echo $billingFilter === '' ? 'aria-selected="true" aria-current="page"' : 'aria-selected="false"'; ?>>
        <span>All</span>
        <span class="loc-pill-count"><?php echo count($managerRows); ?></span>
    </a>
    <a class="loc-pill<?php echo $billingFilter === 'overdue' ? ' active' : ''; ?>" href="<?php echo $billingFilterUrl('overdue'); ?>"
       data-filter="overdue" role="tab" <?php echo $billingFilter === 'overdue' ? 'aria-selected="true" aria-current="page"' : 'aria-selected="false"'; ?>>
        <span>Overdue</span>
        <span class="loc-pill-count"><?php echo $overdueTotal; ?></span>
    </a>
    <a class="loc-pill<?php echo $billingFilter === 'setup_pending' ? ' active' : ''; ?>" href="<?php echo $billingFilterUrl('setup_pending'); ?>"
       data-filter="setup_pending" role="tab" <?php echo $billingFilter === 'setup_pending' ? 'aria-selected="true" aria-current="page"' : 'aria-selected="false"'; ?>>
        <span>Setup unpaid</span>
        <span class="loc-pill-count"><?php echo $pendingTotal; ?></span>
    </a>
    <a class="loc-pill<?php echo $billingFilter === 'active' ? ' active' : ''; ?>" href="<?php echo $billingFilterUrl('active'); ?>"
       data-filter="active" role="tab" <?php echo $billingFilter === 'active' ? 'aria-selected="true" aria-current="page"' : 'aria-selected="false"'; ?>>
        <span>Active</span>
        <span class="loc-pill-count"><?php echo $activeTotal; ?></span>
    </a>
</div>

<div class="courts-toolbar reveal">
    <form method="get" action="<?php echo e(base_url('admin/settlements.php')); ?>" class="courts-search">
        <div class="toolbar-flex-main">
            <div class="search-field sf-grow">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="text" id="mSearch" name="search" placeholder="Search manager name or email..." value="<?php echo e($search); ?>" autocomplete="off" aria-label="Search manager name or email">
            </div>
            <?php if ($billingFilter !== ''): ?>
                <input type="hidden" name="filter" value="<?php echo e($billingFilter); ?>">
            <?php endif; ?>
            <div class="toolbar-actions">
                <span class="courts-count-pill" id="shownCount" data-total="<?php echo count($managerRows); ?>">
                    <?php if (count($filteredRows) < count($managerRows)): ?>
                        Showing <?php echo count($filteredRows); ?> of <?php echo count($managerRows); ?> manager<?php echo count($managerRows) === 1 ? '' : 's'; ?>
                    <?php else: ?>
                        <?php echo count($managerRows); ?> manager<?php echo count($managerRows) === 1 ? '' : 's'; ?>
                    <?php endif; ?>
                </span>
                <?php if ($search !== ''): ?>
                    <a href="<?php echo e(qs_url('admin/settlements.php', ['search' => ''])); ?>" class="btn btn-outline btn-sm">Clear</a>
                <?php endif; ?>
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
            </div>
        </div>
    </form>
</div>

<div class="table-wrap reveal">
    <table>
        <thead>
            <tr>
                <th>Manager</th>
                <th class="num">Grounds</th>
                <th class="num">Setup fee</th>
                <th class="num">Monthly charge</th>
                <th>Period</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <tr id="settlementsEmptyRow" style="<?php echo empty($filteredRows) ? '' : 'display:none;'; ?>">
                <td colspan="7" class="muted table-empty" id="settlementsEmptyMsg">
                    <?php echo $search !== ''
                        ? 'No managers match your search.'
                        : ($billingFilter === 'overdue'
                            ? 'No overdue accounts - every subscription is current.'
                            : ($billingFilter === 'setup_pending'
                                ? 'No managers are awaiting a setup fee.'
                                : ($billingFilter === 'active' ? 'No active subscriptions.' : 'No managers yet.'))); ?>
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
                <tr class="settlement-row" data-billing-status="<?php echo e($status); ?>" style="<?php echo $isRowHidden ? 'display:none;' : ''; ?>">
                        <td class="strong" data-label="Manager"><?php echo e($m['name']); ?><br><span class="muted"><?php echo e($m['email']); ?></span></td>
                        <td class="num" data-label="Grounds"><?php echo (int)$m['ground_count']; ?></td>
                        <td class="num" data-label="Setup fee">
                            Rs <?php echo number_format((float)$m['setup_fee'], 0); ?>
                            <?php if ($m['setup_paid_at']): ?><span class="badge badge-confirmed ml-4">Paid <?php echo e(date('M j', strtotime($m['setup_paid_at']))); ?></span><?php endif; ?>
                        </td>
                        <td class="num" data-label="Monthly charge">Rs <?php echo number_format((float)$m['monthly_fee'], 0); ?>/mo</td>
                        <td data-label="Period">
                            <?php if (!empty($m['period_end']) && !empty($m['period_start'])): ?>
                                <?php echo e(date('M j', strtotime($m['period_start']))); ?> &rarr; <?php echo e(date('M j, Y', strtotime($m['period_end']))); ?>
                            <?php else: ?>
                                -
                            <?php endif; ?>
                        </td>
                        <td data-label="Status">
                            <?php if ($status === 'active'): ?>
                                <span class="badge badge-confirmed">Active</span>
                            <?php elseif ($status === 'overdue'): ?>
                                <span class="badge badge-cancelled">Overdue &middot; grounds hidden</span>
                            <?php elseif ($status === 'setup_pending'): ?>
                                <span class="badge badge-pending">Setup fee due</span>
                            <?php else: ?>
                                <span class="badge badge-pending">No subscription</span>
                            <?php endif; ?>
                        </td>
                        <td data-label="">
                            <div class="row-actions">
                                <?php /* Nudge only where money is actually owed. */ ?>
                                <?php if ($status === 'overdue' || $status === 'setup_pending'): ?>
                                    <?php echo post_action_form('', 'send_reminder', (string)$m['id'], '<i class="fa-solid fa-bell"></i> Send reminder', 'btn btn-outline btn-xs'); ?>
                                <?php endif; ?>
                                <!-- KEPT (removed per request): both actions were bare submit buttons,
                                     so confirming a payment recorded no channel and no transaction
                                     reference and no invoice could ever be produced. The fields are now
                                     captured inline before the subscription is updated.
                                <?php if ($status === 'setup_pending'): ?>
                                    <form method="post" action="" novalidate>
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="manager_id" value="<?php echo (int)$m['id']; ?>">
                                        <button type="submit" name="mark_setup" value="1" class="btn btn-primary btn-xs"><i class="fa-solid fa-file-invoice-dollar"></i> Mark setup paid</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($status !== 'setup_pending' && $m['setup_paid_at']): ?>
                                    <form method="post" action="" novalidate>
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="manager_id" value="<?php echo (int)$m['id']; ?>">
                                        <button type="submit" name="renew" value="1" class="btn btn-outline btn-xs"><i class="fa-solid fa-calendar-plus"></i> Record monthly charge</button>
                                    </form>
                                <?php endif; ?>
                                -->

                                <?php if ($status === 'setup_pending'): ?>
                                    <details class="pay-capture">
                                        <summary class="btn btn-primary btn-xs"><i class="fa-solid fa-file-invoice-dollar"></i> Mark setup paid</summary>
                                        <form method="post" action="" class="pay-capture-form" novalidate>
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="manager_id" value="<?php echo (int)$m['id']; ?>">

                                            <label class="pay-capture-label" for="ch-<?php echo (int)$m['id']; ?>">Channel</label>
                                            <select class="gs-select" name="pay_channel" id="ch-<?php echo (int)$m['id']; ?>" required>
                                                <option value="">Select…</option>
                                                <?php foreach (subscription_payment_channels() as $ch): ?>
                                                    <option value="<?php echo e($ch); ?>"><?php echo e(subscription_channel_label($ch)); ?></option>
                                                <?php endforeach; ?>
                                            </select>

                                            <label class="pay-capture-label" for="tx-<?php echo (int)$m['id']; ?>">Transaction reference</label>
                                            <input class="gs-input" type="text" name="pay_txn_ref" id="tx-<?php echo (int)$m['id']; ?>"
                                                   maxlength="80" required placeholder="e.g. 240310001234">

                                            <p class="pay-capture-hint">Amount: <?php echo format_price((float)$m['setup_fee']); ?></p>
                                            <button type="submit" name="mark_setup" value="1" class="btn btn-primary btn-xs"
                                                    data-confirm="Record this payment and issue an invoice to <?php echo e($m['name']); ?>? This notifies the manager.">
                                                <i class="fa-solid fa-check"></i> Confirm &amp; issue invoice
                                            </button>
                                        </form>
                                    </details>
                                <?php endif; ?>

                                <?php if ($status !== 'setup_pending' && $m['setup_paid_at']): ?>
                                    <details class="pay-capture">
                                        <summary class="btn btn-outline btn-xs"><i class="fa-solid fa-calendar-plus"></i> Record monthly charge</summary>
                                        <form method="post" action="" class="pay-capture-form" novalidate>
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="manager_id" value="<?php echo (int)$m['id']; ?>">

                                            <label class="pay-capture-label" for="rch-<?php echo (int)$m['id']; ?>">Channel</label>
                                            <select class="gs-select" name="pay_channel" id="rch-<?php echo (int)$m['id']; ?>" required>
                                                <option value="">Select…</option>
                                                <?php foreach (subscription_payment_channels() as $ch): ?>
                                                    <option value="<?php echo e($ch); ?>"><?php echo e(subscription_channel_label($ch)); ?></option>
                                                <?php endforeach; ?>
                                            </select>

                                            <label class="pay-capture-label" for="rtx-<?php echo (int)$m['id']; ?>">Transaction reference</label>
                                            <input class="gs-input" type="text" name="pay_txn_ref" id="rtx-<?php echo (int)$m['id']; ?>"
                                                   maxlength="80" required placeholder="e.g. 240310001234">

                                            <p class="pay-capture-hint">Amount: <?php echo format_price((float)$m['monthly_fee']); ?>/mo</p>
                                            <button type="submit" name="renew" value="1" class="btn btn-outline btn-xs"
                                                    data-confirm="Record this payment and issue an invoice to <?php echo e($m['name']); ?>? This notifies the manager.">
                                                <i class="fa-solid fa-check"></i> Confirm &amp; issue invoice
                                            </button>
                                        </form>
                                    </details>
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
    var filterPills = document.querySelectorAll('.court-location-pills .loc-pill[data-filter]');
    var rows = document.querySelectorAll('.settlement-row');
    var emptyRow = document.getElementById('settlementsEmptyRow');
    var emptyMsg = document.getElementById('settlementsEmptyMsg');
    var searchActive = <?php echo $search !== '' ? 'true' : 'false'; ?>;

    var emptyMessages = {
        '': 'No managers yet.',
        'overdue': 'No overdue accounts - every subscription is current.',
        'setup_pending': 'No managers are awaiting a setup fee.',
        'active': 'No active subscriptions.'
    };

    function applyFilter(filter, updateHistory) {
        filterPills.forEach(function (p) {
            var pFilter = p.getAttribute('data-filter') || '';
            var isCurrent = (pFilter === filter);
            p.classList.toggle('active', isCurrent);
            p.setAttribute('aria-selected', isCurrent ? 'true' : 'false');
            if (isCurrent) {
                p.setAttribute('aria-current', 'page');
            } else {
                p.removeAttribute('aria-current');
            }
        });

        var visibleCount = 0;
        rows.forEach(function (row) {
            var status = row.getAttribute('data-billing-status');
            if (!filter || status === filter) {
                row.style.display = '';
                visibleCount++;
            } else {
                row.style.display = 'none';
            }
        });

        if (emptyRow && emptyMsg) {
            if (visibleCount === 0) {
                emptyMsg.textContent = searchActive
                    ? 'No managers match your search.'
                    : (emptyMessages[filter] || 'No accounts found.');
                emptyRow.style.display = '';
            } else {
                emptyRow.style.display = 'none';
            }
        }

        // Keep the "shown" pill honest when a pill is toggled without a reload.
        var shownPill = document.getElementById('shownCount');
        if (shownPill) {
            var total = parseInt(shownPill.getAttribute('data-total'), 10) || 0;
            shownPill.textContent = (visibleCount < total)
                ? 'Showing ' + visibleCount + ' of ' + total + ' managers'
                : total + ' managers';
        }

        if (updateHistory) {
            var url = new URL(window.location.href);
            if (filter) {
                url.searchParams.set('filter', filter);
            } else {
                url.searchParams.delete('filter');
            }
            window.history.replaceState({}, '', url.toString());
        }
    }

    filterPills.forEach(function (pill) {
        pill.addEventListener('click', function (e) {
            e.preventDefault();
            var filter = this.getAttribute('data-filter') || '';
            applyFilter(filter, true);
        });
    });

    window.addEventListener('popstate', function () {
        var params = new URLSearchParams(window.location.search);
        var filter = params.get('filter') || '';
        applyFilter(filter, false);
    });
});
</script>
<?php else: /* ---- Payment history view ---- */ ?>

<?php echo date_range_toolbar(function (array $over): string {
    return qs_url('admin/settlements.php', $over);
}, $drFrom, $drTo, $drRange); ?>

<div class="table-wrap reveal">
    <table>
        <thead>
            <tr>
                <th>Invoice</th>
                <th>Manager</th>
                <th>Type</th>
                <th class="num">Amount</th>
                <th>Channel</th>
                <th>Period</th>
                <th>Paid on</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!$historyRows): ?>
                <tr>
                    <td colspan="7" class="muted table-empty">
                        <?php echo ($drFrom !== '' || $drTo !== '')
                            ? 'No payments recorded in this date range.'
                            : 'No payments recorded yet - open a manager\'s "Mark setup paid" or "Record monthly charge" action on the billing tab to issue one.'; ?>
                    </td>
                </tr>
            <?php endif; ?>
            <?php foreach ($historyRows as $p): ?>
                <tr>
                    <td data-label="Invoice" class="strong">
                        <?php echo e($p['receipt_no']); ?><br>
                        <span class="muted">Txn <?php echo e($p['txn_ref']); ?></span>
                    </td>
                    <td data-label="Manager">
                        <?php echo e($p['manager_name']); ?><br>
                        <span class="muted"><?php echo e($p['manager_email']); ?></span>
                    </td>
                    <td data-label="Type"><?php echo e(subscription_kind_label($p['kind'])); ?></td>
                    <td class="num" data-label="Amount"><?php echo format_price((float)$p['amount']); ?></td>
                    <td data-label="Channel"><?php echo e(subscription_channel_label($p['channel'])); ?></td>
                    <td data-label="Period">
                        <?php if ($p['period_start']): ?>
                            <?php echo e(date('M j', strtotime($p['period_start']))); ?> &rarr; <?php echo e(date('M j, Y', strtotime($p['period_end']))); ?>
                        <?php else: ?>
                            -
                        <?php endif; ?>
                    </td>
                    <td data-label="Paid on"><?php echo e(date('M j, Y', strtotime($p['paid_at']))); ?></td>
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

<?php require __DIR__ . '/../includes/footer.php'; ?>
