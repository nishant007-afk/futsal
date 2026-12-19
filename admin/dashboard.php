<?php
require_once __DIR__ . '/../config/db.php';
require_admin();

$totalGrounds = (int)$conn->query('SELECT COUNT(*) c FROM grounds')->fetch_assoc()['c'];
$totalUsers = (int)$conn->query('SELECT COUNT(*) c FROM users')->fetch_assoc()['c'];
$totalBookings = (int)$conn->query('SELECT COUNT(*) c FROM bookings')->fetch_assoc()['c'];
$revenue = $conn->query('SELECT COALESCE(SUM(total_price - COALESCE(discount, 0)), 0) s FROM bookings WHERE status != "cancelled"')->fetch_assoc()['s'];
$monthlyFee = manager_monthly_fee();
$managerCount = (int)$conn->query('SELECT COUNT(*) c FROM users WHERE role = "manager"')->fetch_assoc()['c'];
$setupCollected = $conn->query('SELECT COUNT(*) c FROM manager_subscriptions WHERE setup_paid_at IS NOT NULL')->fetch_assoc()['c'];
$activeSubs = $conn->query('SELECT COUNT(*) c FROM manager_subscriptions WHERE setup_paid_at IS NOT NULL AND (period_end IS NULL OR period_end >= CURDATE())')->fetch_assoc()['c'];
$overdueSubs = (int)$conn->query('SELECT COUNT(*) c FROM manager_subscriptions WHERE setup_paid_at IS NOT NULL AND period_end IS NOT NULL AND period_end < CURDATE()')->fetch_assoc()['c'];
$setupTotal = $conn->query('SELECT COALESCE(SUM(setup_fee), 0) s FROM manager_subscriptions WHERE setup_paid_at IS NOT NULL')->fetch_assoc()['s'];
$lastPayments = $conn->query('SELECT COUNT(*) c FROM manager_subscriptions WHERE last_paid_at >= DATE_SUB(CURDATE(), INTERVAL 1 MONTH)')->fetch_assoc()['c'];
$subRevenue = round((float)$setupTotal + (int)$lastPayments * $monthlyFee, 2);

$roleCounts = $conn->query('SELECT role, COUNT(*) c FROM users GROUP BY role')->fetch_all(MYSQLI_ASSOC);
$roleMap = ['admin' => 0, 'manager' => 0, 'user' => 0];
foreach ($roleCounts as $r) {
    $roleMap[$r['role']] = (int)$r['c'];
}

// Money still owed to the platform/courts on live bookings.
$unpaidBookings = (int)$conn->query(
    "SELECT COUNT(*) c FROM bookings WHERE payment_status IN ('unpaid','partial') AND status != 'cancelled'"
)->fetch_assoc()['c'];

$today = date('Y-m-d');
// Keep the preview short; the separate count powers the link to all of today's bookings.
$todayShown = 10;
$todayBookingsTotal = (int)$conn->query(
    "SELECT COUNT(*) c FROM bookings b WHERE b.booking_date = '$today' AND b.status != 'cancelled'"
)->fetch_assoc()['c'];
$todayBookings = $conn->query(
    "SELECT b.id, b.booking_ref, b.booking_date, b.start_time, b.end_time, b.total_price, b.discount, b.status,
            b.payment_status, b.amount_paid, b.payment_method, b.created_at,
            g.name AS ground_name, u.name AS user_name, u.email AS user_email,
            m.name AS manager_name
     FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     JOIN users u ON u.id = b.user_id
     LEFT JOIN users m ON m.id = g.manager_id
     WHERE b.booking_date = '$today' AND b.status != 'cancelled'
     ORDER BY b.start_time ASC
     LIMIT $todayShown"
)->fetch_all(MYSQLI_ASSOC);

$months = [];
for ($i = 5; $i >= 0; $i--) {
    $months[date('Y-m', strtotime("-$i months"))] = ['net' => 0, 'count' => 0, 'label' => date('M', strtotime("-$i months"))];
}
$monthRows = $conn->query(
    'SELECT DATE_FORMAT(booking_date, "%Y-%m") ym, SUM(total_price - COALESCE(discount, 0)) s, COUNT(*) c
     FROM bookings WHERE status != "cancelled" GROUP BY ym'
);
while ($row = $monthRows->fetch_assoc()) {
    if (isset($months[$row['ym']])) {
        $months[$row['ym']]['net'] = (float)$row['s'];
        $months[$row['ym']]['count'] = (int)$row['c'];
    }
}
$maxNet = max(1, max(array_column($months, 'net')));

$topGrounds = $conn->query(
    'SELECT g.id, g.name, COUNT(*) bookings, COALESCE(SUM(b.total_price - COALESCE(b.discount, 0)),0) revenue
     FROM bookings b JOIN grounds g ON g.id = b.ground_id
     WHERE b.status != "cancelled"
     GROUP BY g.id ORDER BY revenue DESC LIMIT 5'
)->fetch_all(MYSQLI_ASSOC);
$maxTop = max(1, max(array_map(fn($t) => (float)$t['revenue'], $topGrounds) ?: [1]));

// One currency format for every figure on this page. The charts previously mixed
// an abbreviated "Rs 12k" on the revenue bars with a full "Rs 12,450" beside the
// top-courts bars, so the two panels could not be read against each other.
function chart_money(float $amount): string
{
    $amount = max(0.0, $amount);
    if ($amount >= 100000) {
        return 'Rs ' . rtrim(rtrim(number_format($amount / 100000, 1), '0'), '.') . 'L';
    }
    if ($amount >= 1000) {
        return 'Rs ' . rtrim(rtrim(number_format($amount / 1000, 1), '0'), '.') . 'k';
    }
    return 'Rs ' . number_format($amount, 0);
}

// Managers who haven't paid the setup fee yet
$setupPending = $conn->query(
    "SELECT u.id, u.name, u.email, g.ground_count
     FROM users u
     LEFT JOIN (
         SELECT manager_id, COUNT(*) ground_count FROM grounds GROUP BY manager_id
     ) g ON g.manager_id = u.id
     LEFT JOIN manager_subscriptions ms ON ms.manager_id = u.id
     WHERE u.role = 'manager' AND (ms.id IS NULL OR ms.setup_paid_at IS NULL)
     ORDER BY u.name
     LIMIT 6"
)->fetch_all(MYSQLI_ASSOC);

// Count all unpaid setup fees; $setupPending is only a six-manager preview.
$setupPendingTotal = (int)$conn->query(
    "SELECT COUNT(*) c
     FROM users u
     LEFT JOIN manager_subscriptions ms ON ms.manager_id = u.id
     WHERE u.role = 'manager' AND (ms.id IS NULL OR ms.setup_paid_at IS NULL)"
)->fetch_assoc()['c'];

$page_title = 'Admin dashboard';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head dash-page-head">
    <div>
        <h1 class="page-title">Admin dashboard</h1>
    </div>
    <div class="actions">
        <a href="<?php echo base_url('admin/walkin'); ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i> New booking</a>
        <a href="<?php echo base_url('admin/bookings'); ?>" class="btn btn-outline btn-sm">All bookings</a>
    </div>
</div>

<div class="dash-kpis reveal">
    <?php /* One divided KPI card instead of six floating stat cards; each
             cell is a whole-cell link to its list, dividers are the grid gap. */ ?>
    <a class="dash-kpi" href="<?php echo base_url('admin/bookings'); ?>" title="Open all bookings">
        <span class="dash-kpi-label">Bookings revenue</span>
        <span class="dash-kpi-val"><?php echo format_price($revenue); ?></span>
        <span class="dash-kpi-sub"><?php echo $totalBookings; ?> total bookings &middot; paid to courts directly</span>
    </a>
    <a class="dash-kpi" href="<?php echo base_url('admin/settlements'); ?>" title="Open manager billing and settlements">
        <span class="dash-kpi-label">Subscription revenue</span>
        <span class="dash-kpi-val"><?php echo format_price($subRevenue); ?></span>
        <span class="dash-kpi-sub"><?php echo $setupCollected; ?> setup fees collected</span>
    </a>
    <a class="dash-kpi" href="<?php echo base_url('admin/grounds'); ?>" title="Manage courts">
        <span class="dash-kpi-label">Total courts</span>
        <span class="dash-kpi-val"><?php echo $totalGrounds; ?></span>
        <span class="dash-kpi-sub">Across <?php echo $managerCount; ?> manager<?php echo $managerCount === 1 ? '' : 's'; ?></span>
    </a>
    <a class="dash-kpi" href="<?php echo base_url('admin/users?role=user'); ?>" title="Manage players">
        <span class="dash-kpi-label">Platform players</span>
        <span class="dash-kpi-val"><?php echo $roleMap['user']; ?></span>
        <span class="dash-kpi-sub"><?php echo $totalUsers; ?> total registered accounts</span>
    </a>
    <a class="dash-kpi" href="<?php echo base_url('admin/settlements?filter=active'); ?>" title="Open active subscriptions">
        <span class="dash-kpi-label">Active subscriptions</span>
        <span class="dash-kpi-val"><?php echo $activeSubs; ?></span>
        <span class="dash-kpi-sub"><?php echo $setupCollected; ?> / <?php echo $managerCount; ?> managers setup</span>
    </a>
    <a class="dash-kpi" href="<?php echo base_url('admin/settlements?filter=overdue'); ?>" title="Open overdue accounts">
        <span class="dash-kpi-label">Overdue accounts</span>
        <span class="dash-kpi-val<?php echo $overdueSubs > 0 ? ' is-warn' : ''; ?>"><?php echo $overdueSubs; ?></span>
        <span class="dash-kpi-sub"><?php echo $overdueSubs > 0 ? 'Requires subscription renewal' : 'All accounts current'; ?></span>
    </a>
</div>

<?php /* All actionable issues in one quiet list card (the overdue count
         also lives in the KPI strip; its row here is the direct link). */ ?>
<?php if (($setupPendingTotal > 0 && $setupPending) || $unpaidBookings > 0 || $overdueSubs > 0): ?>
    <div class="attention-card reveal">
        <h3 class="attention-title">Needs attention</h3>
        <?php if ($setupPendingTotal > 0 && $setupPending): ?>
            <a href="<?php echo base_url('admin/settlements'); ?>" class="attention-row">
                <i class="fa-solid fa-file-invoice-dollar" aria-hidden="true"></i>
                <span><strong><?php echo $setupPendingTotal; ?> manager<?php echo $setupPendingTotal > 1 ? "s haven't" : " hasn't"; ?> paid the setup fee:</strong> <em><?php echo e(implode(', ', array_map(fn($m) => $m['name'], array_slice($setupPending, 0, 3)))); ?><?php echo $setupPendingTotal > 3 ? ' +' . ($setupPendingTotal - 3) . ' more' : ''; ?></em></span>
                <i class="fa-solid fa-arrow-right attention-go" aria-hidden="true"></i>
            </a>
        <?php endif; ?>
        <?php if ($unpaidBookings > 0): ?>
            <a href="<?php echo base_url('admin/bookings?payment=unpaid&view=unpaid'); ?>" class="attention-row">
                <i class="fa-solid fa-wallet" aria-hidden="true"></i>
                <span><strong><?php echo $unpaidBookings; ?> booking<?php echo $unpaidBookings === 1 ? '' : 's'; ?> unpaid:</strong> <em>partial or full payment still outstanding</em></span>
                <i class="fa-solid fa-arrow-right attention-go" aria-hidden="true"></i>
            </a>
        <?php endif; ?>
        <?php if ($overdueSubs > 0): ?>
            <a href="<?php echo base_url('admin/settlements?filter=overdue'); ?>" class="attention-row is-warn">
                <i class="fa-solid fa-clock" aria-hidden="true"></i>
                <span><strong><?php echo $overdueSubs; ?> overdue account<?php echo $overdueSubs === 1 ? '' : 's'; ?>:</strong> <em>subscription renewal needed</em></span>
                <i class="fa-solid fa-arrow-right attention-go" aria-hidden="true"></i>
            </a>
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="dash-grid reveal">
    <div class="chart-card">
        <div class="chart-title">
            <span>Revenue (last 6 months)</span>
            <span class="muted" style="font-weight: 500; font-size: 13px;">Monthly net</span>
        </div>
        <div class="bar-chart is-gridlined" role="img" aria-label="Monthly net revenue">
            <?php foreach ($months as $ym => $m): ?>
                <?php
                    $pct = $maxNet > 0 ? round(($m['net'] / $maxNet) * 100, 1) : 0;
                    $barPct = $m['net'] > 0 ? max((int)$pct, 8) : 0;
                ?>
                <div class="bar-group" tabindex="0" title="<?php echo $m['label']; ?>: <?php echo chart_money((float)$m['net']); ?> net (<?php echo $m['count']; ?> booking<?php echo $m['count'] == 1 ? '' : 's'; ?>)">
                    <div class="bar-value<?php echo $m['net'] <= 0 ? ' is-zero' : ''; ?>"><?php echo chart_money((float)$m['net']); ?></div>
                    <div class="bar-track"><div class="bar-fill" style="height:<?php echo $barPct; ?>%;"></div></div>
                    <div class="bar-label"><?php echo e($m['label']); ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="chart-card">
        <div class="chart-title">
            <span>Top courts by revenue</span>
            <span class="muted" style="font-weight: 500; font-size: 13px;">Confirmed total</span>
        </div>
        <?php if (!$topGrounds): ?>
            <p class="muted" style="padding:10px 0;">No revenue recorded yet.</p>
        <?php else: ?>
            <div class="top-grounds">
                <?php foreach ($topGrounds as $i => $tg): ?>
                    <?php /* Bars stay measured against the top earner; the 4% floor keeps a
                             very low earner visible instead of collapsing to a dot. */ ?>
                    <?php $topPct = max(4, round((float)$tg['revenue'] / $maxTop * 100, 1)); ?>
                    <a class="top-row" href="<?php echo base_url('admin/grounds?edit=' . (int)$tg['id']); ?>"
                       title="Manage <?php echo e($tg['name']); ?>">
                        <span class="top-rank"><?php echo $i + 1; ?></span>
                        <div class="top-main">
                            <span class="top-name"><?php echo e($tg['name']); ?></span>
                            <div class="top-track"><div class="top-fill" style="width: <?php echo $topPct; ?>%;"></div></div>
                        </div>
                        <span class="top-val"><?php echo chart_money((float)$tg['revenue']); ?></span>
                        <i class="fa-solid fa-arrow-right top-go" aria-hidden="true"></i>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="<?php echo empty($todayBookings) ? 'dash-bookings-empty' : ''; ?>">
    <h3 class="dash-section">Today's bookings</h3>
    <?php bookings_table_html($todayBookings, [
        'show_player' => true,
        'show_ref' => true,
        'empty_icon' => 'fa-regular fa-calendar-check',
        'empty_title' => 'Nothing booked today',
        'empty_sub' => 'Platform bookings scheduled for today will appear here.',
    ]); ?>
    <?php if ($todayBookingsTotal > count($todayBookings)): ?>
        <p class="muted" style="text-align:center; margin:14px 0 0; font-size:13px;">
            Showing <?php echo count($todayBookings); ?> of <?php echo $todayBookingsTotal; ?> of today's bookings &middot;
            <a href="<?php echo base_url('admin/bookings'); ?>"><strong>Open bookings</strong> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
        </p>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
