<?php
require_once __DIR__ . '/../config/db.php';

$id = (int)($_GET['id'] ?? 0);

$stmt = $conn->prepare('SELECT g.*, u.name AS owner_name FROM grounds g LEFT JOIN users u ON u.id = g.manager_id WHERE g.id = ? AND g.is_active = 1');
$stmt->bind_param('i', $id);
$stmt->execute();
$ground = $stmt->get_result()->fetch_assoc();

if (!$ground) {
    http_error_page(404, 'Court not found', 'We couldn\'t find that court. It may have been removed or is no longer active.', 'Browse all courts', 'courts');
}

ground_seo_meta($ground);
$json_ld = ground_json_ld($ground);

$selected_date = $_GET['date'] ?? date('Y-m-d');
if (!valid_booking_date($selected_date)) {
    $selected_date = date('Y-m-d');
}
// Only today .. +60 days are bookable (same window book.php enforces). A past
// or far-future ?date= used to render a full slot grid that could never be
// booked; clamp it instead of showing dead slots.
$todayDate = date('Y-m-d');
$maxBookDate = date('Y-m-d', strtotime('+60 days'));
$dateClamped = false;
if ($selected_date < $todayDate) {
    $selected_date = $todayDate;
    $dateClamped = 'past';
} elseif ($selected_date > $maxBookDate) {
    $selected_date = $maxBookDate;
    $dateClamped = 'future';
}

$slotSettings = ground_slot_settings((int)$ground['id']);
$slotInterval = max(15, (int)$slotSettings['slot_interval']);

// Availability is range-based: a 18:00-20:00 booking must mark both 18:00 and
// 19:00 busy. $taken (exact starts) is only used for the waitlist list.
$busyRanges = [];
$taken = [];
$stmt = $conn->prepare('SELECT start_time, end_time FROM bookings WHERE ground_id = ? AND booking_date = ? AND status != "cancelled"');
$stmt->bind_param('is', $ground['id'], $selected_date);
$stmt->execute();
$rows = $stmt->get_result();
while ($row = $rows->fetch_assoc()) {
    $taken[] = $row['start_time'];
    $busyRanges[] = [substr($row['start_time'], 0, 5), substr($row['end_time'], 0, 5)];
}

cleanup_expired_slot_holds();
$curUid = (int)($_SESSION['user_id'] ?? 0);
try {
    $heldQuery = $conn->prepare('SELECT start_time FROM slot_holds WHERE ground_id = ? AND booking_date = ? AND user_id != ? AND expires_at > NOW()');
    if ($heldQuery) {
        $heldQuery->bind_param('isi', $ground['id'], $selected_date, $curUid);
        $heldQuery->execute();
        $hRows = $heldQuery->get_result();
        while ($hRow = $hRows->fetch_assoc()) {
            $taken[] = $hRow['start_time'];
            $hsM = (int)substr($hRow['start_time'], 0, 2) * 60 + (int)substr($hRow['start_time'], 3, 2);
            $busyRanges[] = [
                substr($hRow['start_time'], 0, 5),
                sprintf('%02d:%02d', intdiv($hsM + $slotInterval, 60) % 24, ($hsM + $slotInterval) % 60),
            ];
        }
        $heldQuery->close();
    }
} catch (Throwable $e) {
    error_log('heldQuery error: ' . $e->getMessage());
}

$slots = slots_for_day($selected_date, $ground['id']);
$slotBusy = function (array $slot) use ($busyRanges): bool {
    $s = substr($slot['start'], 0, 5);
    $e = substr($slot['end'], 0, 5);
    foreach ($busyRanges as $r) {
        if ($r[0] < $e && $r[1] > $s) {
            return true;
        }
    }
    return false;
};
$price = ground_price_for_date((int)$ground['id'], (float)$ground['price_per_hour'], $selected_date);
$photosList = ground_gallery((int)$ground['id']);
$photos = array_map(fn($img) => ['image' => $img], $photosList);
$reviews = ground_reviews((int)$ground['id']);
$rating = ground_rating((int)$ground['id']);
$my_review = user_rating_for((int)$ground['id']);
$canReview = is_logged_in() && is_player() && ($my_review || user_has_played((int)$ground['id']));
$groundFeatures = ground_card_features($ground);
$is_blocked = date_is_blocked((int)$ground['id'], $selected_date);

// Similar courts: same city first, then fill with any other active courts.
$similar = [];
$cityMatch = '';
foreach (['Kathmandu', 'Bhaktapur', 'Lalitpur'] as $cityName) {
    if (mb_stripos((string)$ground['location'], $cityName) !== false) {
        $cityMatch = $cityName;
        break;
    }
}
if ($cityMatch !== '') {
    $stmt = $conn->prepare('SELECT g.*, u.name AS owner_name FROM grounds g LEFT JOIN users u ON u.id = g.manager_id WHERE g.is_active = 1 AND g.id <> ? AND g.location LIKE ? ORDER BY g.id LIMIT 3');
    $cityLike = '%' . $cityMatch . '%';
    $stmt->bind_param('is', $ground['id'], $cityLike);
    $stmt->execute();
    $similar = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}
if (count($similar) < 3) {
    $exclude = [(int)$ground['id']];
    foreach ($similar as $s) { $exclude[] = (int)$s['id']; }
    $exclude = array_values(array_unique($exclude));
    $ph = implode(',', array_fill(0, count($exclude), '?'));
    $types = str_repeat('i', count($exclude));
    $fillLimit = 3 - count($similar);
    $stmt = $conn->prepare("SELECT g.*, u.name AS owner_name FROM grounds g LEFT JOIN users u ON u.id = g.manager_id WHERE g.is_active = 1 AND g.id NOT IN ($ph) ORDER BY RAND() LIMIT $fillLimit");
    $stmt->bind_param($types, ...$exclude);
    $stmt->execute();
    $similar = array_merge($similar, $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['review_submit'])) {
    verify_csrf();
    if (!is_logged_in()) {
        set_flash_error(
            'You need to be logged in to leave a review.',
            'Reviews are tied to your account so other players can trust them.',
            'Log in, then come back to post your review.',
            'login'
        );
        redirect('courts/' . (int)$ground['id']);
    }
    if (!is_player()) {
        set_flash_error(
            'Only player accounts can leave reviews.',
            'Manager and admin accounts don\'t play at the court.',
            'Sign in with a player account to share your experience.',
            'login'
        );
        redirect('courts/' . (int)$ground['id']);
    }
    // Reviews are verified stays only: a completed booking at this court is
    // required, so anyone cannot rate any venue.
    if (!user_has_played((int)$ground['id'])) {
        set_flash_error(
            'Only players who have played here can review this court.',
            'Reviews must be backed by a completed booking at this venue.',
            'Book a slot, play your match, then come back to share your experience.',
            'courts/' . (int)$ground['id']
        );
        redirect('courts/' . (int)$ground['id']);
    }
    // Rate limit: max 3 review submissions per user per 5 minutes
    if (rate_limit_exceeded('review:' . $_SESSION['user_id'], 3, 300)) {
        set_flash_error(
            'Slow down.',
            'You\'re submitting reviews too quickly.',
            'Wait a few minutes before trying again.',
            'courts/' . (int)$ground['id']
        );
        redirect('courts/' . (int)$ground['id']);
    }
    $rating_val = (int)($_POST['rating'] ?? 0);
    $comment = trim($_POST['comment'] ?? '');
    if (mb_strlen($comment) > 600) {
        $comment = mb_substr($comment, 0, 600);
    }
    if ($rating_val < 1 || $rating_val > 5) {
        $rating_val = 0;
    }
    if ($rating_val === 0) {
        set_flash_error(
            'No star rating was selected.',
            'A review needs a rating to be counted.',
            'Tap a star from 1 to 5, then submit again.',
            'courts/' . (int)$ground['id']
        );
    } else {
        if ($my_review) {
            $stmt = $conn->prepare('UPDATE reviews SET rating = ?, comment = ? WHERE id = ? AND user_id = ?');
            $stmt->bind_param('isii', $rating_val, $comment, $my_review['id'], $_SESSION['user_id']);
            $stmt->execute();
            set_flash('success', 'Review updated.');
        } else {
            $stmt = $conn->prepare('INSERT INTO reviews (ground_id, user_id, rating, comment) VALUES (?, ?, ?, ?)');
            $stmt->bind_param('iiis', $ground['id'], $_SESSION['user_id'], $rating_val, $comment);
            $stmt->execute();
            set_flash('success', 'Your review has been posted.');
        }
    }
    redirect('courts/' . (int)$ground['id']);
}

$page_title = $ground['name'];
$page_description = 'Check availability, pricing, and amenities at ' . $ground['name'] . '. Pick a free slot and book your futsal game online with GoalSpace.';
require __DIR__ . '/../includes/header.php';
?>
<?php echo $json_ld; // JSON-LD structured data ?>
<div class="page-head">
    <div class="title-back-row">
        <a href="<?php echo grounds_list_url(); ?>" class="page-back-arrow" data-back aria-label="Back to courts"><i class="fa-solid fa-arrow-left"></i></a>
        <nav class="breadcrumb">
            <a href="<?php echo base_url('/'); ?>">Home</a> &nbsp;/&nbsp;
            <a href="<?php echo grounds_list_url(); ?>">Courts</a> &nbsp;/&nbsp;
            <span><?php echo e($ground['name']); ?></span>
        </nav>
    </div>
</div>

<?php if (is_demo_ground($ground)): ?>
    <div class="notice">
        <i class="fa-solid fa-circle-info"></i>
        <span><strong>Practice court.</strong> This is a demo for trying GoalSpace. Feel free to book and pay with test data, nothing here is real.</span>
    </div>
<?php endif; ?>

<div class="ground-detail">
    <div class="gallery-wrap reveal" id="galleryWrap"<?php if ($photos): ?> data-images="<?php echo e(json_encode(array_map(function ($p) { return base_url('uploads/grounds/' . rawurlencode($p['image'])); }, $photos))); ?>"<?php endif; ?>>
            <?php if ($photos): ?>
                <div class="gallery-main">
                    <img id="galleryMain" src="<?php echo base_url('uploads/grounds/' . rawurlencode($photos[0]['image'])); ?>" alt="<?php echo e($ground['name']); ?>" decoding="async" data-fallback-src="<?php echo base_url('uploads/grounds/court_brastad_arena.webp'); ?>">
                    <span class="gallery-counter" aria-live="polite" aria-atomic="true"><span class="gallery-counter-current">1</span>&nbsp;/&nbsp;<span class="gallery-counter-total"><?php echo count($photos); ?></span></span>
                </div>
                <?php if (count($photos) > 1): ?>
                    <button type="button" class="gallery-nav gallery-prev" aria-label="Previous photo" hidden><i class="fa-solid fa-chevron-left"></i></button>
                    <button type="button" class="gallery-nav gallery-next" aria-label="Next photo"><i class="fa-solid fa-chevron-right"></i></button>
                <?php endif; ?>
                <button type="button" class="gallery-zoom" aria-label="View fullscreen" title="View fullscreen"><i class="fa-solid fa-expand"></i></button>
            <?php else: ?>
                <div class="gallery pitch"></div>
            <?php endif; ?>
            <?php if (is_logged_in()): ?>
                <button type="button"
                        class="fav-toggle card-fav gallery-fav"
                        data-ground-id="<?php echo (int)$ground['id']; ?>"
                        data-ground-name="<?php echo e($ground['name']); ?>"
                        data-url="<?php echo base_url('ajax/favorite.php'); ?>"
                        aria-label="<?php echo favorite_exists((int)$ground['id']) ? 'Remove from saved courts' : 'Save this court'; ?>"
                        aria-pressed="<?php echo favorite_exists((int)$ground['id']) ? 'true' : 'false'; ?>"
                        title="<?php echo favorite_exists((int)$ground['id']) ? 'Remove from saved courts' : 'Save this court'; ?>"
                        data-saved="<?php echo favorite_exists((int)$ground['id']) ? '1' : '0'; ?>">
                    <i class="fa-heart <?php echo favorite_exists((int)$ground['id']) ? 'fa-solid' : 'fa-regular'; ?>" aria-hidden="true"></i>
                    <span class="fav-text"><?php echo favorite_exists((int)$ground['id']) ? 'Saved' : 'Save'; ?></span>
                </button>
            <?php else: ?>
                <a href="<?php echo base_url('login?redirect=' . urlencode('courts/' . (int)$ground['id'])); ?>"
                   class="fav-toggle card-fav gallery-fav"
                   aria-label="Save this court"
                   title="Log in to save this court">
                    <i class="fa-regular fa-heart" aria-hidden="true"></i>
                </a>
            <?php endif; ?>
        </div>
    <div class="detail-box booking-panel" id="bookingPanel">
        <span class="book-eyebrow">Book this court</span>
        <?php
        $discPrice = $ground['discount_price'] ?? null;
        $isWeekendRate = (int)date('N', strtotime($selected_date)) >= 6 && !empty($ground['price_weekend']);
        $showDiscount = !$isWeekendRate && $discPrice !== null && (float)$discPrice > 0 && (float)$discPrice < (float)$ground['price_per_hour'];
        $showOff = $showDiscount ? (int)round((1 - (float)$discPrice / (float)$ground['price_per_hour']) * 100) : 0;
        ?>
        <p class="price-line">
            <?php if ($showDiscount): ?><span class="price-orig">Rs <?php echo number_format((float)$ground['price_per_hour'], 0); ?></span><?php endif; ?>
            <strong>Rs <?php echo number_format($price, 0); ?></strong> / hour<?php echo $isWeekendRate ? ' <span class="weekend-tag">weekend</span>' : ''; ?><?php if ($showOff > 0): ?> <span class="price-off">-<?php echo $showOff; ?>%</span><?php endif; ?>
        </p>

        <div class="bp-section">
            <div class="bp-label-row">
                <span class="bp-label">Pick a date</span>
            </div>
            <?php if (!empty($dateClamped)): ?>
                <p class="bp-date-note">
                    <i class="fa-regular fa-clock" aria-hidden="true"></i>
                    <?php echo $dateClamped === 'past'
                        ? 'That date has already passed, so we&rsquo;re showing today instead.'
                        : 'Bookings open up to 60 days ahead, so we&rsquo;re showing the latest available date.'; ?>
                </p>
            <?php endif; ?>
            <form method="get" action="" class="bp-date-form" id="bpDateField" hidden>
                <input type="hidden" name="id" value="<?php echo (int)$ground['id']; ?>">
                <label class="visually-hidden" for="bookingDate">Pick another date</label>
                <input type="date" id="bookingDate" name="date" value="<?php echo e($selected_date); ?>" min="<?php echo e(date('Y-m-d')); ?>" max="<?php echo e(date('Y-m-d', strtotime('+60 days'))); ?>">
            </form>
            <div class="date-chips" id="dateChips" role="tablist" aria-label="Select date">
                <?php
                // Quick picks: next 7 days with open-slot count (week view).
                $weekStart = date('Y-m-d');
                $weekEnd = date('Y-m-d', strtotime('+6 days'));
                $weekBlocked = [];
                $bsW = $conn->prepare('SELECT block_date FROM blocked_dates WHERE ground_id = ? AND block_date BETWEEN ? AND ?');
                $bsW->bind_param('iss', $ground['id'], $weekStart, $weekEnd);
                $bsW->execute();
                foreach ($bsW->get_result()->fetch_all(MYSQLI_ASSOC) as $br) { $weekBlocked[$br['block_date']] = true; }
                $weekBusy = [];
                $btW = $conn->prepare("SELECT booking_date, start_time, end_time FROM bookings WHERE ground_id = ? AND status != 'cancelled' AND booking_date BETWEEN ? AND ?");
                $btW->bind_param('iss', $ground['id'], $weekStart, $weekEnd);
                $btW->execute();
                foreach ($btW->get_result()->fetch_all(MYSQLI_ASSOC) as $br) {
                    $weekBusy[$br['booking_date']][] = [substr($br['start_time'],0,5), substr($br['end_time'],0,5)];
                }
                for ($d = 0; $d < 7; $d++):
                    $chipTs = strtotime("+$d day");
                    $chipDate = date('Y-m-d', $chipTs);
                    $chipActive = ($chipDate === $selected_date);
                    $daySlotsW = slots_for_day($chipDate, (int)$ground['id']);
                    $freeW = 0;
                    if (!isset($weekBlocked[$chipDate])) {
                        foreach ($daySlotsW as $ds) {
                            $ss = substr($ds['start'],0,5); $se = substr($ds['end'],0,5); $busy = false;
                            foreach (($weekBusy[$chipDate] ?? []) as $rg) { if ($rg[0] < $se && $rg[1] > $ss) { $busy = true; break; } }
                            if (!$busy) $freeW++;
                        }
                    }
                ?>
                    <a href="?id=<?php echo (int)$ground['id']; ?>&amp;date=<?php echo e($chipDate); ?>"
                       class="date-chip <?php echo $chipActive ? 'active' : ''; ?> <?php echo $freeW === 0 ? 'is-full' : ''; ?>"
                       role="tab"
                       aria-controls="slotGrid"
                       aria-selected="<?php echo $chipActive ? 'true' : 'false'; ?>">
                        <span class="chip-day"><?php echo e(date('D', $chipTs)); ?></span>
                        <span class="chip-num"><?php echo e(date('j', $chipTs)); ?></span>
                        <span class="chip-mon"><?php echo e($freeW === 0 ? 'Full' : $freeW . ' open'); ?></span>
                    </a>
                <?php endfor; ?>
                <?php if ($selected_date > date('Y-m-d', strtotime('+6 days'))): ?>
                    <a href="?id=<?php echo (int)$ground['id']; ?>&amp;date=<?php echo e($selected_date); ?>"
                       class="date-chip active"
                       role="tab"
                       aria-controls="slotGrid"
                       aria-selected="true">
                        <span class="chip-day"><?php echo e(date('D', strtotime($selected_date))); ?></span>
                        <span class="chip-num"><?php echo e(date('j', strtotime($selected_date))); ?></span>
                        <span class="chip-mon"><?php echo e(date('M', strtotime($selected_date))); ?></span>
                    </a>
                <?php endif; ?>
                <button type="button" class="date-chip date-chip-cal" id="calToggle" aria-expanded="false" aria-controls="bpDateField" title="Choose date">
                    <span>Choose date</span>
                </button>
            </div>
        </div>

        <?php if ($is_blocked): ?>
            <div class="role-lock">
                <i class="fa-solid fa-ban"></i>
                <span>Closed on <strong><?php echo e(date('D, M j', strtotime($selected_date))); ?></strong>  -  pick another day.</span>
            </div>
        <?php else: ?>
            <?php
            $slotSet = $slotSettings;
            $openHM = substr((string)$slotSet['open_time'], 0, 5);
            $closeHM = substr((string)$slotSet['close_time'], 0, 5);
            $openEndHM = $openHM;
            $closeStartHM = $closeHM;
            // Earliest end = open + interval; latest start = close − interval.
            $iv = $slotInterval;
            $openM = (int)substr($openHM, 0, 2) * 60 + (int)substr($openHM, 3, 2);
            $closeM = (int)substr($closeHM, 0, 2) * 60 + (int)substr($closeHM, 3, 2);
            $openEndHM = sprintf('%02d:%02d', intdiv($openM + $iv, 60) % 24, ($openM + $iv) % 60);
            $closeStartHM = sprintf('%02d:%02d', intdiv($closeM - $iv, 60), ($closeM - $iv) % 60);

            // Slot presentation: range-aware free-slot helpers + per-period counts.
            $freeSlots = array_values(array_filter($slots, fn($s) => !$slotBusy($s)));
            $periodFree = ['morning' => 0, 'afternoon' => 0, 'evening' => 0];
            foreach ($slots as $slotItem) {
                if ($slotBusy($slotItem)) continue;
                $slotHour = (int)substr($slotItem['start'], 0, 2);
                $periodFree[$slotHour < 12 ? 'morning' : ($slotHour < 17 ? 'afternoon' : 'evening')]++;
            }
            $nextOpenDate = '';
            if (!$freeSlots) {
                $rangeEnd = date('Y-m-d', strtotime('+14 day'));
                $futureBusy = [];
                try {
                    $fq = $conn->prepare('SELECT booking_date, start_time, end_time FROM bookings WHERE ground_id = ? AND booking_date > ? AND booking_date <= ? AND status != "cancelled"');
                    $fq->bind_param('iss', $ground['id'], $selected_date, $rangeEnd);
                    $fq->execute();
                    $fr = $fq->get_result();
                    while ($fRow = $fr->fetch_assoc()) {
                        $futureBusy[$fRow['booking_date']][] = [substr($fRow['start_time'], 0, 5), substr($fRow['end_time'], 0, 5)];
                    }
                    $fq->close();
                    $fh = $conn->prepare('SELECT booking_date, start_time FROM slot_holds WHERE ground_id = ? AND booking_date > ? AND booking_date <= ? AND expires_at > NOW()');
                    $fh->bind_param('iss', $ground['id'], $selected_date, $rangeEnd);
                    $fh->execute();
                    $hr2 = $fh->get_result();
                    while ($hRow2 = $hr2->fetch_assoc()) {
                        $hm = (int)substr($hRow2['start_time'], 0, 2) * 60 + (int)substr($hRow2['start_time'], 3, 2);
                        $futureBusy[$hRow2['booking_date']][] = [
                            substr($hRow2['start_time'], 0, 5),
                            sprintf('%02d:%02d', intdiv($hm + $slotInterval, 60) % 24, ($hm + $slotInterval) % 60),
                        ];
                    }
                    $fh->close();
                } catch (Throwable $e) {
                    error_log('nextOpenDate query error: ' . $e->getMessage());
                }
                for ($fd = 1; $fd <= 14 && $nextOpenDate === ''; $fd++) {
                    $checkDate = date('Y-m-d', strtotime($selected_date . ' +' . $fd . ' day'));
                    if (date_is_blocked((int)$ground['id'], $checkDate)) {
                        continue;
                    }
                    $dateBusy = $futureBusy[$checkDate] ?? [];
                    foreach (slots_for_day($checkDate, (int)$ground['id']) as $freeCheck) {
                        $freeStart = substr($freeCheck['start'], 0, 5);
                        $freeEnd = substr($freeCheck['end'], 0, 5);
                        $conflict = false;
                        foreach ($dateBusy as $range) {
                            if ($range[0] < $freeEnd && $range[1] > $freeStart) { $conflict = true; break; }
                        }
                        if (!$conflict) {
                            $nextOpenDate = $checkDate;
                            break;
                        }
                    }
                }
            }
            ?>
            <form method="post" action="<?php echo base_url('book'); ?>" class="bp-cta-form" novalidate>
                <?php echo csrf_field(); ?>
                <input type="hidden" name="ground_id" value="<?php echo (int)$ground['id']; ?>">
                <input type="hidden" name="booking_date" value="<?php echo e($selected_date); ?>">
                <input type="hidden" name="selected_slot" id="selectedSlot" value="">
                <div class="bp-section bp-time-section">
                    <div class="bp-label-row">
                        <span class="bp-label">Pick your time</span>
                        <?php
                        $nextOpenSlot = '';
                        foreach ($slots as $s) {
                            if (!$slotBusy($s)) { $nextOpenSlot = substr($s['start'], 0, 5) . ' - ' . substr($s['end'], 0, 5); break; }
                        }
                        ?>
                        <?php if ($nextOpenSlot !== '' && !$is_blocked): ?>
                            <span class="bp-next-open">Next open: <?php echo e($nextOpenSlot); ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if (!$freeSlots): ?>
                        <div class="slot-empty">
                            <i class="fa-solid fa-calendar-xmark"></i>
                            <span>No free slots this day<?php if ($nextOpenDate !== ''): ?> &middot; <a href="?id=<?php echo (int)$ground['id']; ?>&amp;date=<?php echo e($nextOpenDate); ?>">next open day: <strong><?php echo e(date('D, M j', strtotime($nextOpenDate))); ?></strong></a><?php endif; ?></span>
                        </div>
                    <?php endif; ?>
                    <div class="slot-tabs" role="tablist" aria-label="Filter slots by time of day">
                        <button type="button" class="slot-tab active" data-filter="all" role="tab" aria-selected="true">All</button>
                        <button type="button" class="slot-tab" data-filter="morning" role="tab" aria-selected="false">Morning <span class="st-count"><?php echo $periodFree['morning'] > 0 ? $periodFree['morning'] . ' free' : 'full'; ?></span></button>
                        <button type="button" class="slot-tab" data-filter="afternoon" role="tab" aria-selected="false">Afternoon <span class="st-count"><?php echo $periodFree['afternoon'] > 0 ? $periodFree['afternoon'] . ' free' : 'full'; ?></span></button>
                        <button type="button" class="slot-tab" data-filter="evening" role="tab" aria-selected="false">Evening <span class="st-count"><?php echo $periodFree['evening'] > 0 ? $periodFree['evening'] . ' free' : 'full'; ?></span></button>
                    </div>
                    <div class="slot-grid" id="slotGrid" role="tabpanel" aria-label="Available time slots" data-hourly="<?php echo (float)$price; ?>" data-date="<?php echo e($selected_date); ?>" data-ground="<?php echo (int)$ground['id']; ?>">
                        <?php foreach ($slots as $slot): ?>
                            <?php
                            $isTaken = $slotBusy($slot);
                            $slotHour = (int)substr($slot['start'], 0, 2);
                            $period = $slotHour < 12 ? 'morning' : ($slotHour < 17 ? 'afternoon' : 'evening');
                            $slotRange = substr($slot['start'], 0, 5) . ' - ' . substr($slot['end'], 0, 5);
                            ?>
                            <button type="button" class="slot <?php echo $isTaken ? 'taken' : ''; ?>"
                                 data-start="<?php echo e($slot['start']); ?>"
                                 data-end="<?php echo e($slot['end']); ?>"
                                 data-label="<?php echo e($slotRange); ?>"
                                 data-price="Rs <?php echo number_format($price, 0); ?>"
                                 data-period="<?php echo $period; ?>"
                                 aria-label="<?php echo e($slotRange); ?>, <?php echo $isTaken ? 'booked' : 'available'; ?>"
                                 <?php echo $isTaken ? 'disabled aria-disabled="true"' : 'aria-pressed="false"'; ?>>
                                <span class="slot-time"><?php echo e($slotRange); ?></span>
                                <?php if ($isTaken): ?><span class="slot-note">Booked</span><?php endif; ?>
                            </button>
                        <?php endforeach; ?>
                    </div>
                    <input type="hidden" id="startTime" name="start_time" value="">
                    <input type="hidden" id="endTime" name="end_time" value="">
                </div>
                <div class="bp-summary" id="bpSummary" hidden>
                    <div class="bp-sum-info">
                        <span class="bp-sum-when" id="sumWhen"></span>
                        <span class="bp-sum-note" id="sumNote"></span>
                    </div>
                    <div class="bp-sum-price" id="sumPrice"></div>
                </div>
                <?php if (!is_logged_in()): ?>
                    <?php
                    // Preserve this court/date so login returns here.
                    $returnTo = 'courts/' . (int)$ground['id'];
                    if (!empty($selected_date)) {
                        $returnTo .= '?date=' . rawurlencode((string)$selected_date);
                    }
                    $_SESSION['return_path'] = $returnTo;
                    ?>
                    <a href="<?php echo base_url('login'); ?>" class="btn btn-primary btn-block btn-lg">Log in to book</a>
                <?php else: ?>
                    <button type="submit" class="btn btn-primary btn-block btn-lg" id="bookBtn" disabled>Select a time first</button>
                    <?php if (!is_player()): ?>
                        <p class="bp-role-note">
                            <i class="fa-solid fa-circle-info"></i> Signed in as <?php echo e(ucfirst($site_user['role'])); ?>
                        </p>
                    <?php endif; ?>
                <?php endif; ?>
            </form>

            <?php
            $takenSlots = array_values(array_filter($slots, fn($s) => in_array($s['start'], $taken, true)));
            if ($takenSlots && (is_logged_in())) :
                ob_start(); ?>
                <div class="waitlist-list">
                    <?php foreach ($takenSlots as $ts): ?>
                        <?php $wcount = waitlist_count((int)$ground['id'], $selected_date, $ts['start']); ?>
                        <?php $joined = is_logged_in() && on_waitlist((int)$ground['id'], $selected_date, $ts['start'], (int)$site_user['id']); ?>
                        <form method="post" action="<?php echo base_url('book'); ?>" data-fullscreen-loader novalidate>
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="ground_id" value="<?php echo (int)$ground['id']; ?>">
                            <input type="hidden" name="booking_date" value="<?php echo e($selected_date); ?>">
                            <input type="hidden" name="selected_slot" value="<?php echo e($ts['start'] . '|' . $ts['end']); ?>">
                            <button type="submit" name="join_waitlist" value="1" class="waitlist-row <?php echo $joined ? 'joined' : ''; ?>" <?php echo $joined ? 'disabled' : ''; ?>>
                                <span class="wl-slot"><i class="fa-regular fa-clock"></i> <?php echo e(substr($ts['start'], 0, 5) . ' - ' . substr($ts['end'], 0, 5)); ?></span>
                                <span class="wl-info"><?php echo $joined ? 'In line' : ($wcount > 0 ? $wcount . ' waiting' : 'Be first'); ?></span>
                                <span class="wl-btn"><i class="fa-solid <?php echo $joined ? 'fa-check' : 'fa-plus'; ?>"></i></span>
                            </button>
                        </form>
                    <?php endforeach; ?>
                </div>
                <?php $wlList = ob_get_clean(); ?>
                <div class="waitlist-box">
                    <?php if (count($takenSlots) > 3): ?>
                        <details class="waitlist-details">
                            <summary class="waitlist-head"><i class="fa-solid fa-bell"></i> Full times &middot; join a waitlist</summary>
                            <?php echo $wlList; ?>
                        </details>
                    <?php else: ?>
                        <div class="waitlist-head"><i class="fa-solid fa-bell"></i> Full times &middot; join a waitlist</div>
                        <?php echo $wlList; ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <div class="detail-box ground-info ground-facts reveal">
        <div class="ground-title-row">
            <h1 class="ground-title"><?php echo e($ground['name']); ?></h1>
        </div>
        <div class="rating-summary">
            <?php if ($rating['count'] > 0): ?>
                <span class="rating-big"><?php echo number_format((float)$rating['avg'], 1); ?></span>
                <?php echo star_html($rating['avg']); ?>
                <span class="rating-meta"><?php echo $rating['count']; ?> review<?php echo $rating['count'] === 1 ? '' : 's'; ?></span>
            <?php else: ?>
                <span class="rating-meta">No reviews yet</span>
            <?php endif; ?>
        </div>
        <?php
        // Display the locality + city ("New Road, Kathmandu"). "Nepal" is
        // implied, and the postal code adds nothing to a court address line.
        // The map link still uses the full address when we have no coordinates.
        $courtLocation = !empty($ground['location']) ? $ground['location'] : $ground['address'];
        $mapAddress = !empty($ground['address']) ? $ground['address'] : $courtLocation;
        $hasCoords = $ground['latitude'] !== null && $ground['longitude'] !== null;
        $mapQuery = $hasCoords
            ? (float)$ground['latitude'] . ',' . (float)$ground['longitude']
            : $mapAddress;
        ?>
        <div class="info-row info-row-location">
            <div class="info-loc-text">
                <span class="info-lbl">Location:</span> <span><?php echo e($courtLocation); ?></span>
            </div>
            <a href="https://maps.google.com/?q=<?php echo e(rawurlencode($mapQuery)); ?>" target="_blank" rel="noopener" class="btn-view-location"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i> View location</a>
        </div>
        <div class="info-row"><span class="info-lbl">Hours:</span> <span>Open <?php echo e(substr($ground['open_time'], 0, 5)); ?> – <?php echo e(substr($ground['close_time'], 0, 5)); ?> &middot; <?php echo $ground['slot_interval'] == 60 ? 'Hourly' : (int)$ground['slot_interval'] . '-minute'; ?> slots</span></div>
        <div class="info-row"><span class="info-lbl">Capacity:</span> <span>Up to <?php echo (int)$ground['capacity']; ?> players</span></div>
        <div class="info-row"><span class="info-lbl">Court:</span> <span><?php echo e($groundFeatures['surface']); ?> &middot; <?php echo (int)$groundFeatures['sides']; ?>-a-side</span></div>
        <?php $ownerLabel = ground_owner_label($ground); if ($ownerLabel !== ''): ?>
            <div class="info-row"><span class="info-lbl">Managed by:</span> <span><?php echo e($ownerLabel); ?></span></div>
        <?php endif; ?>

        <div class="court-card-section">
            <h3 class="court-card-heading">Description</h3>
            <?php if (!empty($ground['description'])): ?>
                <p class="desc"><?php echo e($ground['description']); ?></p>
            <?php else: ?>
                <p class="desc muted">No description yet – check the photos, hours and reviews to get a feel for this court.</p>
            <?php endif; ?>
        </div>

        <?php if (!empty($groundFeatures['amenities'])): ?>
            <div class="court-card-section">
                <h4 class="court-card-subheading">Features</h4>
                <ul class="court-features-bullets">
                    <?php foreach ($groundFeatures['amenities'] as $am): ?>
                        <li><?php echo e($am['label']); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="reviews-wrap reveal" id="reviews">
    <div class="reviews-horizon-head">
        <div class="rh-left">
            <div class="rh-title-row">
                <h2 class="rh-title">Reviews &amp; ratings</h2>
                <?php if ($rating['count'] > 0): ?>
                    <span class="rh-score-pill">
                        <i class="fa-solid fa-star"></i> <?php echo number_format((float)$rating['avg'], 1); ?>
                    </span>
                    <span class="rh-count-meta"><?php echo $rating['count']; ?> match review<?php echo $rating['count'] === 1 ? '' : 's'; ?></span>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($canReview): ?>
            <button type="button" class="btn btn-outline btn-sm rh-write-btn" id="toggleReviewFormBtn" data-toggle-review-form>
                <i class="fa-solid fa-pen-to-square"></i> <?php echo $my_review ? 'Edit review' : 'Write a review'; ?>
            </button>
        <?php endif; ?>
    </div>

    <!-- Review Submission Card -->
    <?php if ($canReview): ?>
        <div class="review-form-card" id="reviewFormDrawer" style="<?php echo $my_review ? '' : 'display:none;'; ?>">
            <div class="rfc-head">
                <h4><?php echo $my_review ? 'Update your review' : 'Rate your match experience'; ?></h4>
                <p>Share turf condition, lighting, parking, or match atmosphere.</p>
            </div>
            <form method="post" action="" class="rfc-form" novalidate>
                <?php echo csrf_field(); ?>
                <input type="hidden" name="review_submit" value="1">
                <div class="rfc-rating-group">
                    <label id="ratingLabel">Your score</label>
                    <div class="star-input" role="radiogroup" aria-labelledby="ratingLabel">
                        <?php for ($i = 5; $i >= 1; $i--): ?>
                            <input type="radio" id="star<?php echo $i; ?>" name="rating" value="<?php echo $i; ?>" role="radio" aria-label="<?php echo $i; ?> star<?php echo $i === 1 ? '' : 's'; ?>" <?php echo ($my_review['rating'] ?? 0) == $i ? 'checked' : ''; ?>>
                            <label for="star<?php echo $i; ?>" title="<?php echo $i; ?> star<?php echo $i === 1 ? '' : 's'; ?>"><i class="fa-solid fa-star"></i></label>
                        <?php endfor; ?>
                    </div>
                </div>
                <div class="form-group mb-12">
                    <label for="reviewComment" class="form-label" style="display:block; font-weight:600; font-size:13.5px; margin-bottom:8px; color:var(--ink);">Your feedback <span class="muted font-normal">(optional)</span></label>
                    <textarea id="reviewComment" name="comment" rows="4" placeholder="Share turf condition, lighting, parking, or match atmosphere"><?php echo e($my_review['comment'] ?? ''); ?></textarea>
                </div>
                <div class="rfc-actions">
                    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check"></i> <?php echo $my_review ? 'Save changes' : 'Publish review'; ?></button>
                    <button type="button" class="btn btn-ghost" data-toggle-review-form>Cancel</button>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <?php if ($reviews): ?>
        <div class="review-list">
            <?php foreach ($reviews as $rv):
                $userVote = null;
                if (is_logged_in()) {
                    $hvStmt = $conn->prepare('SELECT vote_type FROM review_votes WHERE review_id = ? AND user_id = ?');
                    $hvStmt->bind_param('ii', $rv['id'], $_SESSION['user_id']);
                    $hvStmt->execute();
                    $vRow = $hvStmt->get_result()->fetch_assoc();
                    if ($vRow) {
                        $userVote = $vRow['vote_type'] ?? 'helpful';
                    }
                    $hvStmt->close();
                }
            ?>
                <div class="review-item">
                    <div class="review-top-bar">
                        <div class="review-author-wrap">
                            <span class="review-name"><?php echo e($rv['user_name']); ?></span>
                            <div class="review-stars-wrap">
                                <?php echo star_html($rv['rating']); ?>
                            </div>
                        </div>
                        <span class="review-date"><?php echo e(date('M j, Y', strtotime($rv['created_at']))); ?></span>
                    </div>
                    <?php if ($rv['comment'] !== ''): ?>
                        <p class="review-comment"><?php echo e($rv['comment']); ?></p>
                    <?php endif; ?>
                    <div class="review-helpful-actions" data-review="<?php echo (int)$rv['id']; ?>">
                        <button type="button" class="helpful-btn <?php echo $userVote === 'helpful' ? 'helped' : ''; ?>" data-vote="helpful" <?php echo $userVote !== null ? 'disabled' : ''; ?> aria-label="Mark as helpful">
                            <i class="fa-regular fa-thumbs-up"></i> <span>Helpful</span>
                            <strong class="helpful-count" <?php if ((int)($rv['helpful_count'] ?? 0) <= 0): ?>style="display:none;"<?php endif; ?>><?php echo (int)($rv['helpful_count'] ?? 0); ?></strong>
                        </button>
                        <button type="button" class="helpful-btn <?php echo $userVote === 'not_helpful' ? 'helped' : ''; ?>" data-vote="not_helpful" <?php echo $userVote !== null ? 'disabled' : ''; ?> aria-label="Mark as not helpful">
                            <i class="fa-regular fa-thumbs-down"></i> <span>Not helpful</span>
                            <strong class="helpful-count" <?php if ((int)($rv['not_helpful_count'] ?? 0) <= 0): ?>style="display:none;"<?php endif; ?>><?php echo (int)($rv['not_helpful_count'] ?? 0); ?></strong>
                        </button>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="reviews-empty-state" id="reviewsEmptyState" <?php echo $my_review ? 'style="display:none;"' : ''; ?>>
            <i class="fa-regular fa-star"></i>
            <p class="res-title">No reviews yet</p>
            <?php if (is_logged_in() && is_player()): ?>
                <button type="button" class="btn btn-outline btn-sm" data-toggle-review-form>
                    Write a review
                </button>
            <?php elseif (!is_logged_in()): ?>
                <a href="<?php echo base_url('login'); ?>" class="btn btn-outline btn-sm">
                    <i class="fa-solid fa-arrow-right-to-bracket" aria-hidden="true"></i>
                    <span>Sign in to review</span>
                </a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<script>
function toggleReviewForm() {
    var drawer = document.getElementById('reviewFormDrawer');
    var empty = document.getElementById('reviewsEmptyState');
    if (!drawer) return;
    var isOpen = drawer.style.display !== 'none' && drawer.style.display !== '';
    if (!isOpen) {
        drawer.style.display = 'block';
        if (empty) empty.style.display = 'none';
        drawer.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    } else {
        drawer.style.display = 'none';
        if (empty) empty.style.display = '';
    }
}
document.querySelectorAll('[data-toggle-review-form]').forEach(function (btn) {
    btn.addEventListener('click', toggleReviewForm);
});
</script>

<?php if ($similar): ?>
    <section class="section similar-courts section-top-compact">
        <div class="section-head section-head-row reveal" style="margin-bottom: 14px;">
            <h2 class="section-title">More courts<?php echo $cityMatch !== '' ? ' in ' . e($cityMatch) : ''; ?></h2>
            <a href="<?php echo grounds_list_url(); ?>" class="btn btn-outline btn-sm">View all</a>
        </div>
        <div class="grid grid-3 similar-grid">
            <?php foreach ($similar as $sg) { ground_card_html($sg); } ?>
        </div>
    </section>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
