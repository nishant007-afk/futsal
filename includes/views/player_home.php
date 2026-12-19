<?php
$me = current_user();
$today = date('Y-m-d');
$hour = (int)date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');

$stats = $conn->query(
    'SELECT COUNT(*) AS total,
            SUM(status = "confirmed") AS confirmed,
            SUM(status = "cancelled") AS cancelled,
            SUM(payment_status = "unpaid" AND status != "cancelled") AS unpaid
     FROM bookings WHERE user_id = ' . (int)$_SESSION['user_id']
)->fetch_assoc();

$upcoming = $conn->query(
    'SELECT b.id, b.booking_date, b.start_time, b.end_time, b.status, b.total_price, b.discount, b.promo_code, b.payment_status, b.payment_method, b.amount_paid, g.name AS ground_name, g.location
     FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     WHERE b.user_id = ' . (int)$_SESSION['user_id'] . " AND b.booking_date >= '$today' AND b.status != 'cancelled'
     ORDER BY b.booking_date ASC, b.start_time ASC LIMIT 3"
)->fetch_all(MYSQLI_ASSOC);

$grounds = $conn->query('SELECT g.*, u.name AS owner_name FROM grounds g LEFT JOIN users u ON u.id = g.manager_id WHERE g.is_active = 1 ORDER BY g.id LIMIT 6')->fetch_all(MYSQLI_ASSOC);
if (!empty($grounds)) {
    preload_ground_cards(array_column($grounds, 'id'));
}

// Counted separately: $upcoming is capped at 3 for the list below, so counting
// that array made "Upcoming games" stop at 3 no matter how many a player had.
$upcomingTotal = (int)$conn->query(
    'SELECT COUNT(*) AS c FROM bookings WHERE user_id = ' . (int)$_SESSION['user_id'] .
    " AND booking_date >= '$today' AND status != 'cancelled'"
)->fetch_assoc()['c'];
?>

<section class="welcome reveal">
    <div class="welcome-head">
        <div>
            <?php $greetName = preg_split('/\s+/', trim((string)($me['name'] ?? 'there')))[0]; ?>
            <h1><span id="greeting"><?php echo $greeting; ?></span>, <?php echo e($greetName); ?></h1>
        </div>
    </div>
</section>

<?php if ((int)$stats['unpaid'] > 0): ?>
    <div class="notice reveal">
        <i class="fa-solid fa-wallet"></i>
        <span><strong><?php echo (int)$stats['unpaid']; ?> booking<?php echo $stats['unpaid'] > 1 ? 's need' : ' needs'; ?> payment</strong></span>
        <a href="<?php echo base_url('my-bookings?view=unpaid'); ?>" class="notice-action"><i class="fa-solid fa-wallet"></i> Pay now</a>
    </div>
<?php endif; ?>

<div class="stat-grid player-stats">
    <a class="stat stat-link reveal" href="<?php echo base_url('my-bookings?view=upcoming'); ?>">
        <h3>Upcoming games</h3>
        <p><?php echo $upcomingTotal; ?></p>
    </a>
    <a class="stat stat-link reveal" href="<?php echo base_url('my-bookings'); ?>">
        <h3>Confirmed</h3>
        <p><?php echo (int)$stats['confirmed']; ?></p>
    </a>
    <a class="stat stat-link reveal" href="<?php echo base_url('my-bookings?view=unpaid'); ?>">
        <h3>Awaiting payment</h3>
        <p class="<?php echo (int)$stats['unpaid'] > 0 ? 'stat-unpaid' : 'stat-clear'; ?>"><?php echo (int)$stats['unpaid']; ?></p>
    </a>
</div>

<section class="section section-pad-top section-top-compact player-upcoming-section<?php echo empty($upcoming) ? ' player-upcoming-empty' : ''; ?>">
    <div class="section-head section-head-row reveal">
        <div>
            <h2 class="section-title">Upcoming bookings</h2>
            <?php if ($upcoming): ?>
                <p class="section-sub"><?php echo $upcomingTotal; ?> upcoming booking<?php echo $upcomingTotal === 1 ? '' : 's'; ?><?php echo $upcomingTotal > 3 ? ', showing the next 3' : ''; ?></p>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$upcoming): ?>
        <?php empty_state('fa-regular fa-calendar-xmark', 'Nothing scheduled yet', '', grounds_list_url(), 'Browse courts', 'btn btn-primary btn-sm'); ?>
    <?php else: ?>
        <?php bookings_table_html($upcoming, ['show_player' => false, 'player_action' => true]); ?>
        <div class="section-foot reveal center">
            <a href="<?php echo base_url('my-bookings'); ?>" class="btn btn-outline btn-lg"><i class="fa-solid fa-calendar-check"></i> View all bookings</a>
        </div>
    <?php endif; ?>
</section>

<section class="section section-courts" id="courts">
    <div class="section-head section-head-row reveal" style="margin-bottom: 20px;">
        <div>
            <h2 class="section-title">Courts on GoalSpace</h2>
        </div>
    </div>
    <?php if (!$grounds): ?>
        <?php empty_state('fa-solid fa-futbol', 'No courts available right now', 'Check back soon &middot; courts open for booking will appear here.'); ?>
    <?php else: ?>
        <div class="grid grid-3">
            <?php foreach ($grounds as $ground) { ground_card_html($ground); } ?>
        </div>
        <div class="section-foot reveal center">
            <a href="<?php echo grounds_list_url(); ?>" class="btn btn-outline btn-lg"><i class="fa-solid fa-layer-group"></i> View all courts</a>
        </div>
    <?php endif; ?>
</section>
