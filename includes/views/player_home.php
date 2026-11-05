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
?>

<section class="welcome reveal">
    <div class="welcome-head">
        <div>
            <?php $greetName = preg_split('/\s+/', trim((string)$me['name']))[0]; ?>
            <h1><span id="greeting"><?php echo $greeting; ?></span>, <?php echo e($greetName); ?></h1>
        </div>
    </div>
</section>

<?php if ((int)$stats['unpaid'] > 0): ?>
    <div class="notice reveal">
        <i class="fa-solid fa-wallet"></i>
        <span><strong><?php echo (int)$stats['unpaid']; ?> booking<?php echo $stats['unpaid'] > 1 ? 's need' : ' needs'; ?> your payment</strong></span>
        <a href="<?php echo base_url('pages/my_bookings.php'); ?>" class="notice-action"><i class="fa-solid fa-wallet"></i> Pay now</a>
    </div>
<?php endif; ?>

<div class="stat-grid">
    <div class="stat">
        <h3>Total bookings</h3>
        <p><?php echo (int)$stats['total']; ?></p>
    </div>
    <div class="stat">
        <h3>Confirmed</h3>
        <p><?php echo (int)$stats['confirmed']; ?></p>
    </div>
    <div class="stat">
        <h3>Awaiting payment</h3>
        <p><?php echo (int)$stats['unpaid']; ?></p>
    </div>
    <div class="stat">
        <h3>Cancelled</h3>
        <p><?php echo (int)$stats['cancelled']; ?></p>
    </div>
</div>

<section class="section section-pad-top section-top-compact player-upcoming-section<?php echo empty($upcoming) ? ' player-upcoming-empty' : ''; ?>">
    <div class="section-head section-head-row reveal">
        <div>
            <h2 class="section-title">Upcoming bookings</h2>
            <?php if ($upcoming): ?>
                <p class="section-sub"><?php echo count($upcoming); ?> game<?php echo count($upcoming) === 1 ? '' : 's'; ?> on your schedule</p>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!$upcoming): ?>
        <?php empty_state('fa-regular fa-calendar-xmark', 'Nothing scheduled yet', '', grounds_list_url(), 'Browse courts', 'btn btn-primary btn-sm'); ?>
    <?php else: ?>
        <?php bookings_table_html($upcoming, ['show_player' => false, 'player_action' => true]); ?>
        <div class="section-foot reveal center">
            <a href="<?php echo base_url('pages/my_bookings.php'); ?>" class="btn btn-outline btn-lg"><i class="fa-solid fa-calendar-check"></i> View all bookings</a>
        </div>
    <?php endif; ?>
</section>

<section class="section section-courts" id="courts">
    <div class="section-head section-head-row reveal" style="margin-bottom: 20px;">
        <h2 class="section-title">Courts available near you</h2>
    </div>
    <?php if (!$grounds): ?>
        <?php empty_state('fa-solid fa-futbol', 'No grounds available right now', 'Check back soon &middot; courts open for booking will appear here.'); ?>
    <?php else: ?>
        <div class="grid grid-3">
            <?php foreach ($grounds as $ground) { ground_card_html($ground); } ?>
        </div>
        <div class="section-foot reveal center">
            <a href="<?php echo grounds_list_url(); ?>" class="btn btn-outline btn-lg"><i class="fa-solid fa-layer-group"></i> View all courts</a>
        </div>
    <?php endif; ?>
</section>
