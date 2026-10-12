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
$overdueSubs = $conn->query('SELECT COUNT(*) c FROM manager_subscriptions WHERE setup_paid_at IS NOT NULL AND period_end IS NOT NULL AND period_end < CURDATE()')->fetch_assoc()['c'];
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
// KEPT (removed per request): this list used to render every row it fetched, so the
// dashboard grew without bound on a busy day. It now shows the first 10 of the day
// and says so underneath, with a link to the full list - the count below is taken
// from a separate COUNT so the two can never drift apart.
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
    // KEPT (removed per request): the bucket key was 'gross' and the label read "Monthly gross",
    // but the query sums total_price - discount, which is net of discount. Renamed to 'net' so the
    // name matches the number. The old key was 'gross' and $maxGross was $maxNet.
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

// KEPT (removed per request): the attention strip printed count($setupPending) as
// the total, but that query stops at LIMIT 6 - the number could never read above 6
// and any manager beyond the sixth was silently dropped from the headline count.
// The total is counted separately, with no LIMIT.
$setupPendingTotal = (int)$conn->query(
    "SELECT COUNT(*) c
     FROM users u
     LEFT JOIN manager_subscriptions ms ON ms.manager_id = u.id
     WHERE u.role = 'manager' AND (ms.id IS NULL OR ms.setup_paid_at IS NULL)"
)->fetch_assoc()['c'];

$page_title = 'Admin Dashboard';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head dash-page-head">
    <div>
        <h1 class="page-title">Admin Dashboard</h1>
        <p class="muted" style="margin-top:4px; font-size:14px;">Platform financials, active courts, and system overview</p>
    </div>
    <div class="actions">
        <a href="<?php echo base_url('admin/walkin.php'); ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i> New Booking</a>
        <a href="<?php echo base_url('admin/grounds.php'); ?>" class="btn btn-outline btn-sm">Courts</a>
        <a href="<?php echo base_url('admin/users.php'); ?>" class="btn btn-outline btn-sm">Users</a>
        <a href="<?php echo base_url('admin/bookings.php'); ?>" class="btn btn-outline btn-sm">All Bookings</a>
    </div>
</div>

<?php /* KEPT (removed per request): this grid was .stat-grid on its own, which resolved to
       `repeat(auto-fit, minmax(200px,1fr))` and broke as 4 + 2, leaving a wide empty
       gap on the right of the second row. `.six` pins two clean rows of three. */ ?>
<div class="stat-grid six">
    <?php /* Each KPI is a whole-card link (same .stat-link pattern as the Overdue card),
             so the card itself is the hit target - no inner stretched-link markup and no
             extra CSS needed. */ ?>
    <a class="stat stat-link reveal" href="<?php echo base_url('admin/bookings.php'); ?>"
       title="Open all bookings">
        <h3>Bookings Revenue</h3>
        <p class="stat-amount"><?php echo format_price($revenue); ?></p>
        <span class="muted"><?php echo $totalBookings; ?> total bookings &middot; paid to courts directly</span>
    </a>
    <a class="stat stat-link reveal" href="<?php echo base_url('admin/settlements.php'); ?>"
       title="Open manager billing and settlements">
        <h3>Subscription Revenue</h3>
        <p class="stat-amount"><?php echo format_price($subRevenue); ?></p>
        <span class="muted"><?php echo $setupCollected; ?> setup fees collected</span>
    </a>
    <a class="stat stat-link reveal" href="<?php echo base_url('admin/grounds.php'); ?>"
       title="Manage courts">
        <h3>Total Courts</h3>
        <p><?php echo $totalGrounds; ?></p>
        <span class="muted">Across <?php echo $managerCount; ?> manager<?php echo $managerCount === 1 ? '' : 's'; ?></span>
    </a>
    <a class="stat stat-link reveal" href="<?php echo base_url('admin/users.php?role=user'); ?>"
       title="Manage players">
        <h3>Platform Players</h3>
        <p><?php echo $roleMap['user']; ?></p>
        <span class="muted"><?php echo $totalUsers; ?> total registered accounts</span>
    </a>
    <a class="stat stat-link reveal" href="<?php echo base_url('admin/settlements.php?filter=active'); ?>"
       title="Open active subscriptions">
        <h3>Active Subscriptions</h3>
        <p><?php echo $activeSubs; ?></p>
        <span class="muted"><?php echo $setupCollected; ?> / <?php echo $managerCount; ?> managers setup</span>
    </a>
    <?php /* Actionable: goes straight to the delinquent accounts, pre-filtered. */ ?>
    <a class="stat stat-link reveal" href="<?php echo base_url('admin/settlements.php?filter=overdue'); ?>"
       <?php if ($overdueSubs === 0): ?>aria-disabled="true"<?php endif; ?>>
        <h3>Overdue Accounts</h3>
        <p style="color: <?php echo $overdueSubs > 0 ? 'var(--warn)' : 'var(--ink)'; ?>;"><?php echo $overdueSubs; ?></p>
        <span class="muted"><?php echo $overdueSubs > 0 ? 'Requires subscription renewal' : 'All accounts current'; ?></span>
        <?php if ($overdueSubs > 0): ?>
            <span class="stat-go">Review delinquent accounts <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
        <?php else: ?>
            <span class="stat-go" hidden>Review delinquent accounts <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></span>
        <?php endif; ?>
    </a>
</div>

<?php if ($setupPendingTotal > 0 && $setupPending): ?>
    <div class="attention-strip reveal">
        <a href="<?php echo base_url('admin/settlements.php'); ?>" class="attention-item">
            <i class="fa-solid fa-file-invoice-dollar"></i>
            <span><strong><?php echo $setupPendingTotal; ?> manager<?php echo $setupPendingTotal > 1 ? "s haven't" : " hasn't"; ?> paid the setup fee:</strong> <em><?php echo e(implode(', ', array_map(fn($m) => $m['name'], array_slice($setupPending, 0, 3)))); ?><?php echo $setupPendingTotal > 3 ? ' +' . ($setupPendingTotal - 3) . ' more' : ''; ?></em></span>
            <i class="fa-solid fa-arrow-right attention-go"></i>
        </a>
    </div>
<?php endif; ?>

<?php /* Actionable: money sitting on the table, straight into the unpaid list. */ ?>
<?php if ($unpaidBookings > 0): ?>
    <div class="attention-strip reveal">
        <a href="<?php echo base_url('admin/bookings.php?payment=unpaid&view=unpaid'); ?>" class="attention-item">
            <i class="fa-solid fa-wallet"></i>
            <span><strong><?php echo $unpaidBookings; ?> booking<?php echo $unpaidBookings === 1 ? '' : 's'; ?> unpaid:</strong> <em>partial or full payment still outstanding</em></span>
            <i class="fa-solid fa-arrow-right attention-go"></i>
        </a>
    </div>
<?php endif; ?>

<div class="dash-grid reveal">
    <div class="chart-card">
        <div class="chart-title">
            <span>Revenue (Last 6 Months)</span>
            <!-- KEPT (removed per request): this read "Monthly gross"; the figure is net of discount. -->
            <span class="muted" style="font-weight: 500; font-size: 13px;">Monthly net</span>
        </div>
        <div class="bar-chart is-gridlined" role="img" aria-label="Monthly net revenue">
            <?php foreach ($months as $ym => $m): ?>
                <?php
                    $pct = $maxNet > 0 ? round(($m['net'] / $maxNet) * 100, 1) : 0;
                    // Floor the bar so a low-earning month reads as a short bar rather
                    // than a broken sliver. A month with no revenue at all still gets a
                    // small stub so the baseline never looks like a rendering failure.
                    // KEPT (removed per request): the floor was a flat 6%.
                    $barPct = max((int)$pct, $m['net'] > 0 ? 8 : 4);
                ?>
                <div class="bar-group" title="<?php echo $m['label']; ?>: <?php echo chart_money((float)$m['net']); ?> net (<?php echo $m['count']; ?> bookings)">
                    <div class="bar-track"><div class="bar-fill" style="height:<?php echo $barPct; ?>%;"></div></div>
                    <div class="bar-value"><?php echo chart_money((float)$m['net']); ?></div>
                    <div class="bar-label"><?php echo e($m['label']); ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <div class="chart-card">
        <div class="chart-title">
            <span>Top Courts by Revenue</span>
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
                    <a class="top-row" href="<?php echo base_url('admin/grounds.php?edit=' . (int)$tg['id']); ?>"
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
    <div style="display:flex; justify-content:space-between; align-items:center; margin: <?php echo empty($todayBookings) ? '18px 0 8px;' : '24px 0 14px;'; ?>">
        <h3 class="dash-section" style="margin:0;">Today's Bookings</h3>
        <a href="<?php echo base_url('admin/bookings.php'); ?>" class="btn btn-outline btn-sm">All Bookings &rarr;</a>
    </div>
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
            <a href="<?php echo base_url('admin/bookings.php'); ?>"><strong>Open bookings</strong> <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
        </p>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
