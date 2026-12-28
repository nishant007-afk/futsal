<?php
require_once __DIR__ . '/../config/db.php';
require_manager();

$days = (int)($_GET['days'] ?? 7);
if (!in_array($days, [7, 14, 30], true)) {
    $days = 7;
}

$myGrounds = $conn->query(
    'SELECT id, name FROM grounds WHERE manager_id = ' . (int)$_SESSION['user_id']
)->fetch_all(MYSQLI_ASSOC);

$ids = array_values(array_map(fn($g) => (int)$g['id'], $myGrounds));
if (!$ids) {
    $ids = [0];
}
$idPlaceholders = implode(',', array_fill(0, count($ids), '?'));
$idTypes = str_repeat('i', count($ids));

$bindIds = static function (mysqli_stmt $stmt, string $types, array $params): void {
    $refs = [];
    $refs[] = $types;
    foreach ($params as $k => $v) {
        $refs[] = &$params[$k];
    }
    call_user_func_array([$stmt, 'bind_param'], $refs);
};

$totalGrounds = count($myGrounds);

$stmt = $conn->prepare("SELECT COUNT(*) c FROM bookings WHERE ground_id IN ($idPlaceholders) AND booking_date = CURDATE() AND status != 'cancelled'");
$bindIds($stmt, $idTypes, $ids);
$stmt->execute();
$todayBookings = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0);
$stmt->close();

// Match the paid count to the bookings shown for today.
$stmt = $conn->prepare("SELECT COUNT(*) c FROM bookings WHERE ground_id IN ($idPlaceholders) AND booking_date = CURDATE() AND payment_status = 'paid' AND status != 'cancelled'");
$bindIds($stmt, $idTypes, $ids);
$stmt->execute();
$paidCount = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0);
$stmt->close();

$stmt = $conn->prepare("SELECT COALESCE(SUM(total_price - COALESCE(discount, 0)), 0) s FROM bookings WHERE ground_id IN ($idPlaceholders) AND status != 'cancelled'");
$bindIds($stmt, $idTypes, $ids);
$stmt->execute();
$revenue = $stmt->get_result()->fetch_assoc()['s'] ?? 0;
$stmt->close();

$chart = manager_chart_data((int)$_SESSION['user_id'], $days);
$weekDays = $chart['points'];
$weekMax = (int)$chart['max'];
$weekRevenue = (float)$chart['total_rev'];
$subStatus = subscription_status((int)$_SESSION['user_id']);
$setupFee = manager_setup_fee();
$monthlyFee = manager_monthly_fee();

// Keep the preview to six rows and link to the full list when needed.
$stmt = $conn->prepare(
    "SELECT b.id, b.booking_date, b.start_time, b.end_time, b.total_price, b.discount, b.status,
            b.payment_status, b.amount_paid, b.payment_method, b.created_at,
            g.name AS ground_name, u.name AS user_name
     FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     JOIN users u ON u.id = b.user_id
     WHERE b.ground_id IN ($idPlaceholders) AND b.booking_date = CURDATE() AND b.status != 'cancelled'
     ORDER BY b.start_time ASC"
);
$bindIds($stmt, $idTypes, $ids);
$stmt->execute();
$todayAll = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();
$todayList = array_slice($todayAll, 0, 6);
$todayHidden = max(0, count($todayAll) - count($todayList));

// Needs-attention: upcoming unpaid bookings. The strip prints the REAL total
// (separate COUNT) while the list below stays capped at 5 names, so the copy
// can never under-report ("max 5" used to be presented as the whole problem).
$stmt = $conn->prepare(
    "SELECT COUNT(*) c
     FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     WHERE b.ground_id IN ($idPlaceholders) AND b.status = 'confirmed' AND b.payment_status = 'unpaid'
           AND b.booking_date >= CURDATE()"
);
$bindIds($stmt, $idTypes, $ids);
$stmt->execute();
$attentionTotal = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0);
$stmt->close();

$stmt = $conn->prepare(
    "SELECT b.id, b.booking_ref, b.booking_date, b.start_time, g.name AS ground_name, u.name AS user_name
     FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     JOIN users u ON u.id = b.user_id
     WHERE b.ground_id IN ($idPlaceholders) AND b.status = 'confirmed' AND b.payment_status = 'unpaid'
           AND b.booking_date >= CURDATE()
     ORDER BY b.booking_date ASC, b.start_time ASC
     LIMIT 5"
);
$bindIds($stmt, $idTypes, $ids);
$stmt->execute();
$attentionUnpaid = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$page_title = 'Manager dashboard';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head dash-page-head">
    <div>
        <h1 class="page-title">Manager dashboard</h1>
    </div>
    <div class="actions">
        <a href="<?php echo base_url('manager/walkin'); ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i> Walk-in booking</a>
        <a href="<?php echo base_url('manager/grounds?add=1'); ?>" class="btn btn-outline btn-sm">+ Add court</a>
        <a href="<?php echo base_url('manager/promos'); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-tags"></i> Promo codes</a>
    </div>
</div>

<?php if (!$subStatus['active']): ?>
    <div class="notice-alert reveal" role="status">
        <i class="fa-solid fa-triangle-exclamation notice-alert-icon" aria-hidden="true"></i>
        <div class="notice-alert-body">
            <?php if ($subStatus['key'] === 'setup_pending'): ?>
                <strong>Setup fee pending:</strong> Courts are hidden until your setup fee is paid.
            <?php elseif ($subStatus['key'] === 'overdue'): ?>
                <strong>Subscription overdue:</strong> Courts are hidden until your plan is renewed.
            <?php else: ?>
                <strong>Subscription inactive:</strong> Courts are hidden until your plan is active.
            <?php endif; ?>
        </div>
        <a href="<?php echo base_url('manager/subscription'); ?>" class="btn btn-primary btn-sm notice-alert-cta">Pay subscription</a>
    </div>
<?php endif; ?>

<?php if ($attentionUnpaid): ?>
    <div class="attention-strip reveal">
        <a href="<?php echo base_url('manager/bookings?payment=unpaid&status=confirmed'); ?>" class="attention-item">
            <i class="fa-solid fa-wallet"></i>
            <span><strong><?php echo $attentionTotal; ?> booking<?php echo $attentionTotal === 1 ? ' needs' : 's need'; ?> payment:</strong> <em>Latest: <?php echo e($attentionUnpaid[0]['user_name']); ?> &middot; <?php echo e($attentionUnpaid[0]['ground_name']); ?></em><?php if ($attentionTotal > count($attentionUnpaid)): ?> <em>(showing <?php echo count($attentionUnpaid); ?> of <?php echo $attentionTotal; ?>)</em><?php endif; ?></span>
            <i class="fa-solid fa-arrow-right attention-go"></i>
        </a>
    </div>
<?php endif; ?>

<div class="stat-grid">
    <a class="stat reveal dash-stat-link" href="<?php echo base_url('manager/grounds'); ?>">
        <h3>My courts</h3>
        <p><?php echo $totalGrounds; ?></p>
    </a>
    <a class="stat reveal dash-stat-link" href="<?php echo base_url('manager/bookings?quick=today'); ?>">
        <h3>Bookings today</h3>
        <p><?php echo $todayBookings; ?></p>
        <?php if ($paidCount > 0 || $todayBookings > 0): ?>
            <span class="dash-stat-sub"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> <?php echo (int)$paidCount; ?> paid</span>
        <?php endif; ?>
    </a>
    <a class="stat reveal dash-stat-link" href="<?php echo base_url('manager/bookings'); ?>">
        <h3>Net revenue</h3>
        <p class="stat-amount"><?php echo format_price($revenue); ?></p>
        <span class="dash-stat-sub">All-time, across your courts</span>
    </a>
    <a class="stat reveal dash-stat-link" href="<?php echo base_url('manager/bookings'); ?>">
        <h3>Avg bookings/day</h3>
        <p class="stat-amount"><?php echo number_format($weekCount / max(1, $days), 1); ?></p>
        <span class="dash-stat-sub"><?php echo $days; ?>-day average</span>
    </a>
    <a class="stat reveal dash-stat-link" href="<?php echo base_url('manager/bookings'); ?>">
        <h3>Rev per day</h3>
        <p class="stat-amount"><?php echo format_price($weekRevenue / max(1, $days)); ?></p>
        <span class="dash-stat-sub"><?php echo $days; ?>-day average</span>
    </a>
    <a class="stat reveal dash-stat-link" href="<?php echo base_url('manager/grounds'); ?>">
        <h3>Reviews</h3>
        <p class="stat-amount"><?php
            $revCount = 0;
            $groundIds = array_column($myGrounds, 'id');
            if (!empty($groundIds)) {
                $placeholders = implode(',', array_map('intval', $groundIds));
                $revQ = $conn->query("SELECT COUNT(*) as c FROM reviews WHERE ground_id IN ($placeholders)");
                if ($revQ) {
                    $r = $revQ->fetch_assoc();
                    $revCount = (int)($r['c'] ?? 0);
                }
            }
            echo $revCount;
        ?></p>
        <span class="dash-stat-sub">Total review count</span>
    </a>
    <a class="stat reveal dash-stat-link" href="<?php echo base_url('manager/subscription'); ?>">
        <h3>Subscription</h3>
        <p class="stat-amount"><?php echo e($subStatus['label']); ?></p>
        <span class="dash-stat-sub"><?php if ($subStatus['sub'] && !empty($subStatus['sub']['period_end'])): ?>Valid until <?php echo date('M j, Y', strtotime($subStatus['sub']['period_end'])); ?><?php else: ?>Plan details &amp; renewal<?php endif; ?></span>
    </a>
</div>

<style>
/* Clickable stat cards: keep the .stat layout, only add link affordances. */
a.dash-stat-link { text-decoration: none; color: inherit; display: block; transition: border-color .15s ease, box-shadow .15s ease; }
a.dash-stat-link:hover { border-color: var(--line-2); box-shadow: var(--s2); }
a.dash-stat-link:hover h3 { color: var(--brand-700); }
.dash-stat-sub { display: block; margin-top: 4px; font-size: 11.5px; font-weight: 500; color: var(--muted); }
/* Dashboard spacing: keep the stats area breathable */
.stat-grid { gap: 18px !important; margin: 22px 0 30px !important; }
.stat { padding: 18px 20px !important; }
</style>

<div class="<?php echo empty($todayList) ? 'dash-bookings-empty' : ''; ?>">
    <div style="display:flex; justify-content:space-between; align-items:center; margin: <?php echo empty($todayList) ? '18px 0 8px;' : '24px 0 14px;'; ?>">
        <h3 class="dash-section" style="margin:0;">Today's bookings</h3>
        <?php if (!empty($todayList)): ?>
            <a href="<?php echo base_url('manager/bookings?quick=today'); ?>" class="btn btn-outline btn-sm">View in bookings<?php echo $todayHidden > 0 ? ' (' . (int)$todayBookings . ')' : ''; ?></a>
        <?php endif; ?>
    </div>
    <?php bookings_table_html($todayList, [
        'show_player' => true,
        'show_ref' => true,
        'manager_action' => true,
        'empty_icon' => 'fa-regular fa-calendar-check',
        'empty_title' => 'Nothing booked today',
        'empty_sub' => "Today's bookings on your courts will appear here.",
    ]); ?>
    <?php if ($todayHidden > 0): ?>
        <p style="margin: 10px 0 0; text-align: center; font-size: 13px;">
            <a href="<?php echo base_url('manager/bookings?quick=today'); ?>" class="strong">&hellip;and <?php echo $todayHidden; ?> more today <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
        </p>
    <?php endif; ?>
</div>



<h3 class="reveal dash-section">Booking activity &amp; revenue</h3>
<div class="chart-wrap reveal" id="dashChart"
     data-endpoint="<?php echo base_url('manager/dashboard-chart'); ?>">
    <div class="chart-legend">
        <span id="dashChartRangeLabel">Last <?php echo $days; ?> days</span>
        <span class="strong" id="dashChartTotals"><?php echo format_price($weekRevenue); ?> net &middot; <?php $weekCount = (int)array_sum(array_column($weekDays, 'count')); echo $weekCount . ($weekCount === 1 ? ' booking' : ' bookings'); ?></span>
    </div>
    <div class="chart-range" role="group" aria-label="Chart date range">
        <?php foreach ([7 => '7 days', 14 => '14 days', 30 => '30 days'] as $rangeDays => $rangeLabel): ?>
            <button type="button"
                    class="cr-link<?php echo $days === $rangeDays ? ' active' : ''; ?>"
                    data-chart-days="<?php echo $rangeDays; ?>"
                    data-chart-href="<?php echo base_url('manager/dashboard?days=' . $rangeDays); ?>"
                    aria-pressed="<?php echo $days === $rangeDays ? 'true' : 'false'; ?>"><?php echo $rangeLabel; ?></button>
        <?php endforeach; ?>
    </div>

    <div class="bar-chart-frame">
        <div class="bar-axis" id="dashChartAxis" aria-hidden="true">
            <?php foreach (array_reverse(manager_chart_axis($weekMax)) as $tick): ?>
                <span class="bar-axis-tick"><?php echo (int)$tick; ?></span>
            <?php endforeach; ?>
        </div>
        <div class="bar-chart" id="dashChartBars" role="img"
             data-days="<?php echo $days; ?>"
             aria-label="Bookings per day for the last <?php echo $days; ?> days">
            <?php foreach ($weekDays as $wd): ?>
                <?php
                    $pct = $weekMax > 0 ? (int)round(($wd['count'] / $weekMax) * 100) : 0;
                    $fillPct = $wd['count'] > 0 ? max($pct, 8) : 0;
                ?>
                <div class="bar-group<?php echo (int)$wd['count'] === 0 ? ' is-zero' : ''; ?>"
                     tabindex="0"
                     data-date="<?php echo e($wd['date']); ?>"
                     data-label="<?php echo e($wd['dow'] . ', ' . $wd['short']); ?>"
                     data-count="<?php echo (int)$wd['count']; ?>"
                     data-rev="<?php echo e(number_format($wd['rev'], 2, '.', '')); ?>"
                     aria-label="<?php echo e($wd['dow'] . ', ' . $wd['short'] . ': ' . (int)$wd['count'] . ((int)$wd['count'] === 1 ? ' booking, ' : ' bookings, ') . format_price($wd['rev']) . ' net revenue'); ?>">
                    <div class="bar-value<?php echo $wd['count'] === 0 ? ' is-zero' : ''; ?>"><?php echo (int)$wd['count']; ?></div>
                    <div class="bar-track"><div class="bar-fill" style="height:<?php echo $fillPct; ?>%;"></div></div>
                    <div class="bar-label"><?php echo e($wd['short']); ?></div>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="bar-tip" id="dashChartTip" role="status" aria-live="polite" hidden></div>
    </div>
</div>

<script>
/* Chart range toggle: fetch JSON, re-render bars + axis + legend totals, no reload. */
(function () {
    var root = document.getElementById('dashChart');
    if (!root) return;

    var barsEl = document.getElementById('dashChartBars');
    var axisEl = document.getElementById('dashChartAxis');
    var tipEl = document.getElementById('dashChartTip');
    var rangeLabel = document.getElementById('dashChartRangeLabel');
    var totalsEl = document.getElementById('dashChartTotals');
    var buttons = Array.prototype.slice.call(root.querySelectorAll('[data-chart-days]'));
    var busy = false;

    function money(n) {
        n = Number(n) || 0;
        return 'Rs ' + n.toLocaleString('en-NP', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function renderAxis(axis) {
        axisEl.innerHTML = '';
        axis.slice().reverse().forEach(function (tick) {
            var s = document.createElement('span');
            s.className = 'bar-axis-tick';
            s.textContent = tick;
            axisEl.appendChild(s);
        });
    }

    function renderBars(data) {
        barsEl.innerHTML = '';
        barsEl.setAttribute('data-days', data.days);
        data.points.forEach(function (p) {
            var pct = data.max > 0 ? Math.round((p.count / data.max) * 100) : 0;
            var fillPct = (p.count > 0) ? Math.max(pct, 8) : 0;

            var group = document.createElement('div');
            group.className = 'bar-group' + (p.count === 0 ? ' is-zero' : '');
            group.tabIndex = 0;
            group.setAttribute('data-label', p.label);
            group.setAttribute('data-count', p.count);
            group.setAttribute('data-rev', Number(p.rev).toFixed(2));
            group.setAttribute('aria-label',
                p.label + ': ' + p.count + (p.count === 1 ? ' booking, ' : ' bookings, ') + money(p.rev) + ' net revenue');

            var value = document.createElement('div');
            value.className = 'bar-value' + (p.count === 0 ? ' is-zero' : '');
            value.textContent = p.count;

            var track = document.createElement('div');
            track.className = 'bar-track';
            var fill = document.createElement('div');
            fill.className = 'bar-fill';
            fill.style.height = fillPct + '%';
            track.appendChild(fill);

            var label = document.createElement('div');
            label.className = 'bar-label';
            label.textContent = p.short;

            group.appendChild(value);
            group.appendChild(track);
            group.appendChild(label);
            barsEl.appendChild(group);
        });
    }

    function load(days, btn) {
        if (busy) return;
        busy = true;
        root.classList.add('is-loading');
        buttons.forEach(function (b) { b.disabled = true; });

        fetch(root.dataset.endpoint + '?days=' + encodeURIComponent(days), {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        })
            .then(function (res) {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                return res.json();
            })
            .then(function (data) {
                if (!data || data.ok !== true || !data.points) throw new Error('bad payload');

                renderAxis(data.axis);
                renderBars(data);

                rangeLabel.textContent = 'Last ' + data.days + ' days';
                totalsEl.textContent = money(data.total_rev) + ' net · ' + data.total_count + (data.total_count === 1 ? ' booking' : ' bookings');

                buttons.forEach(function (b) {
                    var on = b === btn;
                    b.classList.toggle('active', on);
                    b.setAttribute('aria-pressed', on ? 'true' : 'false');
                });

                if (btn && btn.dataset.chartHref) {
                    history.replaceState(null, '', btn.dataset.chartHref);
                }
            })
            .catch(function () {
                // Fall back to a normal navigation so the range still changes.
                if (btn && btn.dataset.chartHref) {
                    window.location.href = btn.dataset.chartHref;
                }
            })
            .then(function () {
                busy = false;
                root.classList.remove('is-loading');
                buttons.forEach(function (b) { b.disabled = false; });
            });
    }

    buttons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            load(btn.dataset.chartDays, btn);
        });
    });

    /* Tooltip shows the date, booking count, and net revenue. */
    function showTip(group) {
        tipEl.innerHTML =
            '<strong>' + group.dataset.label + '</strong>' +
            '<span>' + group.dataset.count + (group.dataset.count === '1' ? ' booking' : ' bookings') + '</span>' +
            '<span>' + money(group.dataset.rev) + ' net revenue</span>';
        tipEl.hidden = false;
        var host = group.getBoundingClientRect();
        var wrap = root.querySelector('.bar-chart-frame').getBoundingClientRect();
        tipEl.style.left = (host.left - wrap.left + host.width / 2) + 'px';
        tipEl.style.top = (host.top - wrap.top - 8) + 'px';
    }

    barsEl.addEventListener('mouseover', function (ev) {
        var g = ev.target.closest('.bar-group');
        if (g) showTip(g);
    });
    barsEl.addEventListener('focusin', function (ev) {
        var g = ev.target.closest('.bar-group');
        if (g) showTip(g);
    });
    barsEl.addEventListener('mouseleave', function () { tipEl.hidden = true; });
    barsEl.addEventListener('focusout', function () { tipEl.hidden = true; });
})();
</script>



<?php require __DIR__ . '/../includes/footer.php'; ?>
