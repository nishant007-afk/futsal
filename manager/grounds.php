<?php
require_once __DIR__ . '/../config/db.php';
require_manager();

$subStatus = subscription_status((int)$_SESSION['user_id']);

$editing = null;
if (isset($_GET['edit'])) {
    $id = (int)$_GET['edit'];
    $stmt = $conn->prepare('SELECT * FROM grounds WHERE id = ? AND manager_id = ?');
    $stmt->bind_param('ii', $id, $_SESSION['user_id']);
    $stmt->execute();
    $editing = $stmt->get_result()->fetch_assoc();
    if (!$editing) {
        set_flash_error(
            'We couldn\'t find that court.',
            'It may have been removed, or it isn\'t linked to your account.',
            'Refresh your courts list to see what you can manage.',
            'manager/grounds'
        );
        redirect('manager/grounds');
    }
}

$errors = [];
require __DIR__ . '/grounds_actions.php';

$grounds = $conn->query(
    'SELECT * FROM grounds WHERE manager_id = ' . (int)$_SESSION['user_id'] . ' ORDER BY id'
)->fetch_all(MYSQLI_ASSOC);

$isAdding = isset($_GET['add']) || (isset($_GET['action']) && $_GET['action'] === 'add');
$isEditing = $editing !== null;
$showEditor = $isAdding || $isEditing || !empty($errors);

$photos = [];

$previewImages = [];
if ($editing) {
    $photos = ground_images((int)$editing['id']);
    $gallery = ground_gallery((int)$editing['id']);
    foreach ($gallery as $gimg) {
        $previewImages[] = base_url('uploads/grounds/' . rawurlencode($gimg));
    }
}

// Upcoming blocked dates for the editor's calendar. Past dates are never listed
// (they can't be booked anyway), so the panel only ever shows actionable days.
$blockedList = [];
if ($editing) {
    $blockToday = date('Y-m-d');
    $blockStmt = $conn->prepare('SELECT block_date FROM blocked_dates WHERE ground_id = ? AND block_date >= ? ORDER BY block_date');
    $blockStmt->bind_param('is', $editing['id'], $blockToday);
    $blockStmt->execute();
    foreach ($blockStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $blockRow) {
        $blockedList[] = $blockRow['block_date'];
    }
}
if (empty($previewImages)) {
    $previewImages = [
        base_url('uploads/grounds/court_brastad_arena.jpg'),
        base_url('uploads/grounds/court_night_floodlights.jpg'),
        base_url('uploads/grounds/court_match_action.jpg')
    ];
}
$firstImage = $previewImages[0];

// Determine default active tab based on any errors or context
$defaultTab = 'details';
if (!empty($_GET['tab']) && in_array($_GET['tab'], ['details', 'location', 'pricing', 'media', 'blocked'], true)) {
    $defaultTab = $_GET['tab'];
} elseif (!empty($errors['price_per_hour']) || !empty($errors['discount_price']) || !empty($errors['open_time']) || !empty($errors['close_time']) || !empty($errors['price_weekend'])) {
    $defaultTab = 'pricing';
} elseif (!empty($errors['latitude']) || !empty($errors['longitude'])) {
    $defaultTab = 'location';
}

$page_title = $showEditor ? ($editing ? 'Edit Court: ' . $editing['name'] : 'Add New Court') : 'My Courts';
require __DIR__ . '/../includes/header.php';
?>

<?php if (!$showEditor): ?>
<!-- ======================= DEFAULT VIEW: MY COURTS ======================= -->
<div class="page-head dash-page-head">
    <a href="<?php echo base_url('manager/dashboard'); ?>" class="page-back-arrow" data-back aria-label="Back to dashboard"><i class="fa-solid fa-arrow-left"></i></a>
    <div class="dash-head-main">
        <div>
            <h1 class="page-title">My courts</h1>
        </div>
        <div class="actions">
            <a href="<?php echo base_url('manager/promos'); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-tags"></i> Promo codes</a>
            <a href="<?php echo base_url('manager/grounds?add=1'); ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i> Add court</a>
        </div>
    </div>
</div>

<?php if (!$subStatus['active']): ?>
    <div class="toast toast-warning toast-inline reveal" role="status" style="margin-bottom: 24px;">
        <div class="toast-icon"><i class="fa-solid fa-circle-exclamation"></i></div>
        <div class="toast-content">
            <div class="toast-msg"><strong><?php echo e($subStatus['label']); ?>:</strong> Courts are hidden from players until your subscription is active. <a href="<?php echo base_url('manager/subscription'); ?>" style="text-decoration: underline; font-weight: 700;">Pay subscription</a></div>
        </div>
    </div>
<?php endif; ?>

<?php
$totalCourts = count($grounds);
$activeCourts = 0;
foreach ($grounds as $g) {
    if (!empty($g['is_active'])) $activeCourts++;
}
$inactiveCourts = $totalCourts - $activeCourts;

// Delete-impact counts, shown in each card's delete confirm: bookings and reviews
// both FK-cascade on ground delete, so say what goes with the court up front.
$futureBookingCounts = [];
$reviewCounts = [];
if ($grounds) {
    $gidList = implode(',', array_map(static function ($g) {
        return (int)$g['id'];
    }, $grounds));
    foreach ($conn->query(
        "SELECT ground_id, COUNT(*) AS c FROM bookings
         WHERE ground_id IN ($gidList) AND status <> 'cancelled' AND booking_date >= CURDATE()
         GROUP BY ground_id"
    )->fetch_all(MYSQLI_ASSOC) as $row) {
        $futureBookingCounts[(int)$row['ground_id']] = (int)$row['c'];
    }
    foreach ($conn->query(
        "SELECT ground_id, COUNT(*) AS c FROM reviews WHERE ground_id IN ($gidList) GROUP BY ground_id"
    )->fetch_all(MYSQLI_ASSOC) as $row) {
        $reviewCounts[(int)$row['ground_id']] = (int)$row['c'];
    }
}
?>

<!-- Quick Overview Stats Bar -->
<div class="courts-stat-strip reveal">
    <div class="cs-stat-item">
        <span class="cs-stat-val"><?php echo $totalCourts; ?></span>
        <span class="cs-stat-lbl"><i class="fa-solid fa-store"></i> Total courts</span>
    </div>
    <div class="cs-stat-item">
        <span class="cs-stat-val cs-stat-active"><?php echo $activeCourts; ?></span>
        <span class="cs-stat-lbl"><i class="fa-solid fa-circle-check"></i> Active &amp; live</span>
    </div>
    <div class="cs-stat-item">
        <span class="cs-stat-val"><?php echo $inactiveCourts; ?></span>
        <span class="cs-stat-lbl"><i class="fa-solid fa-circle-pause"></i> Inactive</span>
    </div>
</div>

<!-- Manager Courts Cards Grid -->
<?php if ($grounds): ?>
    <div class="mc-grid reveal">
        <?php foreach ($grounds as $g): ?>
            <?php
            $gcover = ground_cover((int)$g['id']);
            $coverUrl = $gcover ? base_url('uploads/grounds/' . rawurlencode($gcover)) : base_url('uploads/grounds/court_brastad_arena.jpg');
            $galleryCount = count(ground_images((int)$g['id']));

            // Delete confirm: name the court and what cascades with it.
            $gFuture = $futureBookingCounts[(int)$g['id']] ?? 0;
            $gReviews = $reviewCounts[(int)$g['id']] ?? 0;
            $cascadeParts = [];
            if ($gFuture > 0) {
                $cascadeParts[] = $gFuture . ' upcoming booking' . ($gFuture === 1 ? '' : 's');
            }
            if ($gReviews > 0) {
                $cascadeParts[] = $gReviews . ' review' . ($gReviews === 1 ? '' : 's');
            }
            $deleteConfirm = 'Delete "' . $g['name'] . '" permanently?'
                . ($cascadeParts
                    ? ' This also removes ' . implode(' and ', $cascadeParts) . ', which cannot be undone.'
                    : ' This cannot be undone.');
            $toggleLabel = $g['is_active']
                ? '<i class="fa-solid fa-eye-slash"></i> Hide'
                : '<i class="fa-solid fa-eye"></i> Show';
            $toggleConfirm = $g['is_active']
                ? 'Hide "' . $g['name'] . '" from players? It disappears from search and can\'t be booked until you show it again.'
                : 'Show "' . $g['name'] . '" to players? It becomes visible and bookable again.';
            ?>
            <div class="mc-card">
                <div class="mc-card-media">
                    <img src="<?php echo $coverUrl; ?>" alt="<?php echo e($g['name']); ?> cover" class="mc-card-cover" loading="lazy" decoding="async">
                    <div class="mc-card-badges">
                        <?php if ($g['is_active']): ?>
                            <span class="badge badge-confirmed"><i class="fa-solid fa-circle-check"></i> Active</span>
                        <?php else: ?>
                            <span class="badge badge-cancelled"><i class="fa-solid fa-circle-pause"></i> Inactive</span>
                        <?php endif; ?>

                        <?php if (!empty($g['court_number'])): ?>
                            <span class="mc-badge-pill"><?php echo e($g['court_number']); ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($galleryCount > 0): ?>
                        <div class="mc-photo-pill"><i class="fa-solid fa-camera"></i> <?php echo $galleryCount; ?></div>
                    <?php endif; ?>
                </div>

                <div class="mc-card-content">
                    <div class="mc-card-head-row">
                        <h3 class="mc-card-title">
                            <a href="<?php echo base_url('manager/grounds?edit=' . (int)$g['id']); ?>"><?php echo e($g['name']); ?></a>
                        </h3>
                        <?php $gRating = ground_rating((int)$g['id']); ?>
                        <?php if ($gRating['count'] > 0): ?>
                            <a href="<?php echo base_url('courts/' . (int)$g['id'] . '#reviews'); ?>" target="_blank" rel="noopener" class="badge badge-warning" title="<?php echo $gRating['count']; ?> review(s)" style="display:inline-flex; align-items:center; gap:4px; text-decoration:none;">
                                <i class="fa-solid fa-star" style="color:#f59e0b; font-size:0.75rem;"></i> <?php echo number_format($gRating['avg'], 1); ?> (<?php echo $gRating['count']; ?>)
                            </a>
                        <?php endif; ?>
                    </div>

                    <div class="mc-card-loc">
                        <i class="fa-solid fa-location-dot"></i>
                        <span><?php echo e($g['location']); ?></span>
                    </div>

                    <div class="mc-card-features">
                        <span class="mc-feat-item"><i class="fa-solid fa-users"></i> <?php echo (int)$g['capacity'] === 10 ? '5A-Side' : ((int)$g['capacity'] . ' Players'); ?></span>
                        <span class="mc-feat-item"><i class="fa-solid fa-clock"></i> <?php echo e(substr($g['open_time'], 0, 5)); ?> – <?php echo e(substr($g['close_time'], 0, 5)); ?></span>
                        <span class="mc-feat-item"><i class="fa-solid fa-stopwatch"></i> <?php echo (int)$g['slot_interval']; ?>m slots</span>
                    </div>

                    <div class="mc-card-price-row">
                        <div class="mc-price-group">
                            <strong class="mc-price-val"><?php echo format_price((float)$g['price_per_hour']); ?></strong>
                            <span class="mc-price-unit">/ hour</span>
                        </div>
                        <?php if ($g['discount_price']): ?>
                            <span class="badge badge-confirmed">Promo: <?php echo format_price((float)$g['discount_price']); ?>/hr</span>
                        <?php endif; ?>
                    </div>

                    <div class="mc-card-actions">
                        <a href="<?php echo base_url('manager/grounds?edit=' . (int)$g['id']); ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-pen"></i> Edit</a>
                        <a href="<?php echo base_url('courts/' . (int)$g['id']); ?>" target="_blank" rel="noopener" class="btn btn-outline btn-sm" title="View Public Listing"><i class="fa-solid fa-arrow-up-right-from-square"></i> View</a>
                        <?php echo post_action_form(base_url('manager/grounds'), 'duplicate_ground', (string)(int)$g['id'], '<i class="fa-solid fa-copy"></i>', 'btn btn-outline btn-sm', 'Duplicate this court?', 'Duplicate court', ['title' => 'Duplicate court'], 'Duplicate court?'); ?>
                        <?php echo post_action_form(base_url('manager/grounds'), 'toggle_active', (string)(int)$g['id'], $toggleLabel, 'btn btn-outline btn-sm', $toggleConfirm, ($g['is_active'] ? 'Hide ' : 'Show ') . $g['name'] . ' from players', ['title' => 'Change visibility'], 'Change visibility?'); ?>
                        <?php echo post_action_form(base_url('manager/grounds'), 'delete_ground', (string)(int)$g['id'], '<i class="fa-solid fa-trash"></i>', 'btn btn-danger btn-sm', $deleteConfirm, 'Delete ' . $g['name'], ['title' => 'Delete court'], 'Delete court?'); ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php else: ?>
    <div class="empty reveal" style="padding: 40px 20px; text-align: center; margin-top: 14px;">
        <span class="big" style="margin-bottom: 14px; display: inline-flex;"><i class="fa-solid fa-store"></i></span>
        <h3 style="margin: 0 0 8px 0; font-size: 1.3rem;">No courts added yet</h3>
        <p class="muted" style="max-width: 460px; margin: 0 auto 24px; font-size: 0.95rem;">You haven't listed any futsal courts yet. Add your court details, set prices, and upload photos to start receiving player bookings.</p>
        <a href="<?php echo base_url('manager/grounds?add=1'); ?>" class="btn btn-primary"><i class="fa-solid fa-plus"></i> Add your first court</a>
    </div>
<?php endif; ?>

<?php else: ?>
<!-- ======================= COURT EDITOR VIEW (ADD / EDIT) ======================= -->
<div class="page-head dash-page-head">
    <a href="<?php echo base_url('manager/grounds'); ?>" class="page-back-arrow" aria-label="Back to courts"><i class="fa-solid fa-arrow-left"></i></a>
    <div class="dash-head-main">
        <h1 class="page-title"><?php echo $editing ? 'Edit court: ' . e($editing['name']) : 'Add new court'; ?></h1>
        <div class="actions">
            <a href="<?php echo base_url('manager/grounds'); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i> Back to my courts</a>
            <?php if ($editing): ?>
                <a href="<?php echo base_url('manager/grounds?add=1'); ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i> Add new court</a>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if (!$subStatus['active']): ?>
    <div class="toast toast-warning toast-inline reveal" role="status" style="margin-bottom: 20px;">
        <div class="toast-icon"><i class="fa-solid fa-circle-exclamation"></i></div>
        <div class="toast-content">
            <div class="toast-msg"><strong><?php echo e($subStatus['label']); ?>:</strong> Your courts are currently hidden from players. Renew your subscription to go live again.</div>
        </div>
    </div>
<?php endif; ?>

<div class="court-editor-container">
    <div class="editor-main-pane">
        <div class="editor-card-unified">
            <!-- Tab Navigation Header (clean, without pills)
                 REVERTED to the plain tab labels on request: the numbered steps with completion
                 ticks were not wanted, so the chips, the "n of 4 complete" readout and the divider
                 are all retired. They are kept below, commented out, in case they are wanted again.
            <div class="editor-tabs-bar" role="tablist" aria-label="Court Configuration Steps">
                <button type="button" class="editor-tab-btn active" data-tab="details" role="tab" aria-selected="true" aria-controls="panel-details">
                    <span class="step-chip" aria-hidden="true"><span class="step-num">1</span><i class="fa-solid fa-check step-done"></i></span>
                    <i class="fa-solid fa-circle-info step-icon"></i> Details
                </button>
                <button type="button" class="editor-tab-btn" data-tab="pricing" role="tab" aria-selected="false" aria-controls="panel-pricing">
                    <span class="step-chip" aria-hidden="true"><span class="step-num">2</span><i class="fa-solid fa-check step-done"></i></span>
                    <i class="fa-solid fa-tag step-icon"></i> Pricing &amp; Hours
                </button>
                <button type="button" class="editor-tab-btn" data-tab="location" role="tab" aria-selected="false" aria-controls="panel-location">
                    <span class="step-chip" aria-hidden="true"><span class="step-num">3</span><i class="fa-solid fa-check step-done"></i></span>
                    <i class="fa-solid fa-map-location-dot step-icon"></i> Location &amp; Pin
                </button>
                <button type="button" class="editor-tab-btn" data-tab="media" role="tab" aria-selected="false" aria-controls="panel-media">
                    <span class="step-chip" aria-hidden="true"><span class="step-num">4</span><i class="fa-solid fa-check step-done"></i></span>
                    <i class="fa-solid fa-images step-icon"></i> Media &amp; QR
                </button>
                <span class="editor-tabs-divider" aria-hidden="true"></span>
                <a href="<?php echo base_url('manager/promos'); ?>" class="editor-tab-btn editor-tab-link" target="_blank" rel="noopener">
                    <i class="fa-solid fa-tags"></i> Promo Codes
                </a>
            </div>
            <p class="editor-steps-progress" id="editorStepsProgress" role="status" aria-live="polite"></p>
            -->

            <div class="editor-tabs-bar" role="tablist" aria-label="Court configuration sections">
                <button type="button" class="editor-tab-btn active" data-tab="details" role="tab" aria-selected="true" aria-controls="panel-details">
                    <i class="fa-solid fa-circle-info"></i> Details
                </button>
                <button type="button" class="editor-tab-btn" data-tab="pricing" role="tab" aria-selected="false" aria-controls="panel-pricing">
                    <i class="fa-solid fa-tag"></i> Pricing &amp; hours
                </button>
                <button type="button" class="editor-tab-btn" data-tab="location" role="tab" aria-selected="false" aria-controls="panel-location">
                    <i class="fa-solid fa-map-location-dot"></i> Location &amp; pin
                </button>
                <button type="button" class="editor-tab-btn" data-tab="media" role="tab" aria-selected="false" aria-controls="panel-media">
                    <i class="fa-solid fa-images"></i> Media &amp; QR
                </button>
                <?php if ($editing): ?>
                <button type="button" class="editor-tab-btn" data-tab="blocked" role="tab" aria-selected="false" aria-controls="panel-blocked">
                    <i class="fa-solid fa-calendar-xmark"></i> Blocked dates
                </button>
                <?php else: ?>
                <!-- New court: not in the Next/Back chain (no data-tab), but clickable so it opens a clear "save first" message. -->
                <button type="button" class="editor-tab-btn editor-tab-locked" id="blockedTabLocked" aria-controls="panel-blocked" title="Save the court first, then block dates">
                    <i class="fa-solid fa-lock"></i> Blocked dates
                </button>
                <?php endif; ?>
                <a href="<?php echo base_url('manager/promos'); ?>" class="editor-tab-btn editor-tab-link" target="_blank" rel="noopener" title="Manage promo codes (opens in a new tab)">
                    <i class="fa-solid fa-tags"></i> Promo codes
                </a>

            </div>

            <?php if (!empty($errors['general'])): render_inline($errors['general']); endif; ?>

            <!-- Primary Form for Ground Core Data -->
            <form method="post" action="" id="groundForm" enctype="multipart/form-data" novalidate>
                <?php echo csrf_field(); ?>
                <input type="hidden" name="save_ground_core" value="1">
                <input type="hidden" name="id" value="<?php echo $editing ? (int)$editing['id'] : 0; ?>">

                <!-- TAB 1: BASIC DETAILS -->
                <div class="editor-panel-card" id="panel-details" role="tabpanel">
                    <div class="panel-intro">
                        <h3>Court details</h3>
                    </div>
                    <div class="grid grid-2">
                        <div class="form-group<?php echo has_error($errors, 'name'); ?>">
                            <div class="input-group floating">
                                <input type="text" id="name" name="name" value="<?php echo e($editing['name'] ?? ($name ?? '')); ?>" maxlength="100" placeholder=" " required>
                                <label for="name">Court name <span class="req">*</span></label>
                            </div>
                            <?php field_error($errors, 'name'); ?>
                        </div>
                        <div class="form-group">
                            <div class="input-group floating">
                                <input type="text" id="court_number" name="court_number" value="<?php echo e($editing['court_number'] ?? ($court_number ?? '')); ?>" maxlength="20" placeholder=" ">
                                <label for="court_number">Court number or label <span class="muted">(optional)</span></label>
                            </div>
                        </div>
                        <div class="form-group<?php echo has_error($errors, 'location'); ?>">
                            <div class="input-group floating">
                                <input type="text" id="location" name="location" value="<?php echo e($editing['location'] ?? ($location ?? '')); ?>" maxlength="255" placeholder=" " required>
                                <label for="location">Area or neighborhood <span class="req">*</span></label>
                            </div>
                            <?php field_error($errors, 'location'); ?>
                        </div>
                        <div class="form-group<?php echo has_error($errors, 'capacity'); ?>">
                            <div class="input-group floating">
                                <input type="number" min="1" id="capacity" name="capacity" value="<?php echo e($editing['capacity'] ?? ($capacity ?? 10)); ?>" placeholder=" " required>
                                <label for="capacity">Capacity (players) <span class="req">*</span></label>
                            </div>
                            <?php field_error($errors, 'capacity'); ?>
                        </div>
                        <div class="form-group span-full">
                            <div class="input-group floating">
                                <input type="text" id="address" name="address" value="<?php echo e($editing['address'] ?? ($address ?? '')); ?>" maxlength="255" placeholder=" ">
                                <label for="address">Street address</label>
                            </div>
                        </div>
                    </div>
                    <div class="form-group">
                        <!-- KEPT (removed per request): visible label not wanted; placeholder and aria-label describe the field. -->
                        <textarea id="description" name="description" rows="3" aria-label="Court overview" placeholder="Describe the turf, lighting, parking, changing rooms, and amenities"><?php echo e($editing['description'] ?? ($description ?? '')); ?></textarea>
                    </div>
                    <div class="form-group" style="margin-top: 14px;">
                        <label class="check-line" for="is_active">
                            <input type="checkbox" id="is_active" name="is_active" aria-label="Visible to players and open for booking" <?php echo !isset($editing) || $editing['is_active'] ? 'checked' : ''; ?>>
                            <span class="check-box"><i class="fa-solid fa-check"></i></span>
                            <span>Visible to players and open for booking</span>
                        </label>
                    </div>
                </div>

                <!-- TAB 2: PRICING & HOURS -->
                <div class="editor-panel-card" id="panel-pricing" role="tabpanel" hidden>
                    <div class="panel-intro">
                        <h3>Pricing &amp; hours</h3>
                    </div>
                    <div class="grid grid-2">
                        <div class="form-group<?php echo has_error($errors, 'price_per_hour'); ?>">
                            <div class="input-group floating">
                                <input type="number" step="0.01" min="0" id="price_per_hour" name="price_per_hour" value="<?php echo e($editing['price_per_hour'] ?? ($price ?? '')); ?>" placeholder=" " required>
                                <label for="price_per_hour">Standard rate per hour (Rs) <span class="req">*</span></label>
                            </div>
                            <?php field_error($errors, 'price_per_hour'); ?>
                        </div>
                        <div class="form-group<?php echo has_error($errors, 'discount_price'); ?>">
                            <div class="input-group floating">
                                <input type="number" step="0.01" min="0" id="discount_price" name="discount_price" value="<?php echo e($editing['discount_price'] ?? ''); ?>" placeholder=" ">
                                <label for="discount_price">Promotional rate per hour (Rs, optional)</label>
                            </div>
                            <?php field_error($errors, 'discount_price'); ?>
                        </div>
                        <div class="form-group<?php echo has_error($errors, 'price_weekend'); ?>">
                            <div class="input-group floating">
                                <input type="number" step="0.01" min="0" id="price_weekend" name="price_weekend" value="<?php echo e($editing['price_weekend'] ?? ''); ?>" placeholder=" ">
                                <label for="price_weekend">Weekend rate per hour (Rs, optional)</label>
                            </div>
                            <?php field_error($errors, 'price_weekend'); ?>
                        </div>
                        <div class="form-group">
                            <label for="slot_interval">Slot length</label>
                            <select id="slot_interval" name="slot_interval">
                                <option value="60" <?php echo (int)($editing['slot_interval'] ?? 60) === 60 ? 'selected' : ''; ?>>60 minutes</option>
                                <option value="30" <?php echo (int)($editing['slot_interval'] ?? 60) === 30 ? 'selected' : ''; ?>>30 minutes</option>
                            </select>
                        </div>
                        <div class="form-group<?php echo has_error($errors, 'open_time'); ?>">
                            <div class="input-group floating">
                                <input type="time" id="open_time" name="open_time" value="<?php echo e($editing['open_time'] ?? '08:00'); ?>">
                                <label for="open_time">Opens</label>
                            </div>
                            <?php field_error($errors, 'open_time'); ?>
                        </div>
                        <div class="form-group<?php echo has_error($errors, 'close_time'); ?>">
                            <div class="input-group floating">
                                <input type="time" id="close_time" name="close_time" value="<?php echo e($editing['close_time'] ?? '22:00'); ?>">
                                <label for="close_time">Closes</label>
                            </div>
                            <?php field_error($errors, 'close_time'); ?>
                        </div>
                    </div>
                </div>

                <!-- TAB 3: LOCATION & PIN -->
                <div class="editor-panel-card" id="panel-location" role="tabpanel" hidden>
                    <div class="panel-intro">
                        <h3>Location &amp; pin</h3>
                    </div>
                    <?php include __DIR__ . '/../includes/views/ground_location_picker.php'; ?>
                </div>

                <?php if (!$editing): ?>
                    <!-- NEW COURT: MEDIA TAB (inside the main form) -->
                    <div class="editor-panel-card" id="panel-media" role="tabpanel" hidden>
                        <div class="panel-intro">
                            <h3>Photos &amp; payment QR</h3>
                        </div>
                        <div class="media-block">
                            <h4><i class="fa-solid fa-camera"></i> Photos</h4>
                            <div class="form-group file-pick">
                                <div class="dropzone" id="photoDropzone" data-for="photoInput">
                                    <input type="file" id="photoInput" name="photos[]" accept="image/*" multiple>
                                    <div class="dropzone-inner">
                                        <i class="fa-solid fa-cloud-arrow-up dropzone-icon"></i>
                                        <strong>Drag photos here</strong>
                                        <span class="muted">or</span>
                                        <label class="file-btn" for="photoInput"><i class="fa-solid fa-upload"></i> Choose photos</label>
                                        <span class="file-name" id="fileNames">No photos selected</span>
                                    </div>
                                </div>
                            </div>
                            <div class="photo-preview-grid" id="photoPreviewGrid"></div>
                        </div>

                        <div class="media-block">
                            <h4><i class="fa-solid fa-qrcode"></i> Payment QR</h4>
                            <div class="form-group file-pick">
                                <div class="dropzone" id="qrDropzone" data-for="qrInput">
                                    <input type="file" id="qrInput" name="payment_qr" accept="image/*">
                                    <div class="dropzone-inner">
                                        <i class="fa-solid fa-cloud-arrow-up dropzone-icon"></i>
                                        <strong>Drag a QR image here</strong>
                                        <span class="muted">or</span>
                                        <label class="file-btn" for="qrInput"><i class="fa-solid fa-upload"></i> Choose QR image</label>
                                        <span class="file-name" id="qrFileName">No file selected</span>
                                    </div>
                                </div>
                            </div>
                            <div class="photo-preview-grid" id="qrPreviewGrid"></div>
                        </div>
                    </div>
                <?php endif; ?>
            </form>

            <?php if ($editing): ?>
                <!-- TAB 4: MEDIA & QR (existing court) -->
                <div class="editor-panel-card" id="panel-media" role="tabpanel" hidden>
                    <div class="panel-intro">
                        <h3>Photos &amp; payment QR</h3>
                    </div>

                    <div class="media-block">
                        <div class="media-section-head">
                            <div>
                                <h4><i class="fa-solid fa-camera"></i> Photos</h4>
                            </div>
                            <span class="media-count-tag"><?php echo count($photos); ?> photo<?php echo count($photos) === 1 ? '' : 's'; ?></span>
                        </div>

                        <div class="photo-grid mb">
                            <?php foreach ($photos as $ph): ?>
                                <div class="photo-item">
                                    <img src="<?php echo base_url('uploads/grounds/' . rawurlencode($ph['image'])); ?>" alt="<?php echo e($editing['name']); ?> photo" loading="lazy" decoding="async">
                                    <form method="post" action="" style="display:inline;" novalidate>
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="delete_photo" value="<?php echo (int)$ph['id']; ?>">
                                        <input type="hidden" name="ground_id" value="<?php echo (int)$editing['id']; ?>">
                                        <button type="submit" class="photo-remove" data-confirm="Remove this photo from your court?" data-confirm-title="Remove photo" title="Remove" aria-label="Remove photo"><i class="fa-solid fa-xmark"></i></button>
                                    </form>
                                </div>
                            <?php endforeach; ?>
                            <?php if (!$photos): ?>
                                <div class="empty-media-msg"><i class="fa-solid fa-image"></i> No photos yet.</div>
                            <?php endif; ?>
                        </div>

                        <form method="post" action="" enctype="multipart/form-data" id="photoUploadForm" novalidate>
                            <?php echo csrf_field(); ?>
                            <input type="hidden" name="upload_photos" value="1">
                            <!-- KEPT (removed per request): same plain file input as the add form,
                                 replaced here by the drag-and-drop zone for consistency.
                            <div class="form-group file-pick">
                                <label class="file-btn" for="photoInput"><i class="fa-solid fa-cloud-arrow-up"></i> Select New Photos</label>
                                <input type="file" id="photoInput" name="photos[]" accept="image/*" multiple>
                                <span class="file-name" id="fileNames">No files selected</span>
                            </div>
                            -->
                            <div class="form-group file-pick">
                                <div class="dropzone" id="photoDropzone" data-for="photoInput">
                                    <input type="file" id="photoInput" name="photos[]" accept="image/*" multiple>
                                    <div class="dropzone-inner">
                                        <i class="fa-solid fa-cloud-arrow-up dropzone-icon"></i>
                                        <strong>Drag photos here</strong>
                                        <span class="muted">or</span>
                                        <label class="file-btn" for="photoInput"><i class="fa-solid fa-upload"></i> Choose photos</label>
                                        <span class="file-name" id="fileNames">No photos selected</span>
                                    </div>
                                </div>
                            </div>
                            <div class="photo-preview-grid" id="photoPreviewGrid"></div>
                            <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-upload"></i> Upload photos</button>
                        </form>
                    </div>

                    <div class="media-block">
                        <div class="media-section-head">
                            <div>
                                <h4><i class="fa-solid fa-qrcode"></i> Payment QR</h4>
                            </div>
                        </div>

                        <?php $groundQr = ground_qr((int)$editing['id']); ?>
                        <?php if ($groundQr !== ''): ?>
                            <div class="qr-preview-box mb">
                                <div class="photo-item qr-item">
                                    <img src="<?php echo base_url('uploads/grounds/' . rawurlencode($groundQr)); ?>" alt="Payment QR code for <?php echo e($editing['name']); ?>" loading="lazy" decoding="async">
                                    <form method="post" action="" style="display:inline;" novalidate>
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="delete_qr_ground" value="<?php echo (int)$editing['id']; ?>">
                                        <button type="submit" class="photo-remove" data-confirm="Remove this payment QR code?" data-confirm-title="Remove QR code" title="Remove" aria-label="Remove QR code"><i class="fa-solid fa-xmark"></i></button>
                                    </form>
                                </div>
                                <div class="qr-info-note">
                                    <span class="badge badge-confirmed"><i class="fa-solid fa-check"></i> Active QR</span>
                                </div>
                            </div>
                            <form method="post" action="" enctype="multipart/form-data" id="qrUploadForm" novalidate>
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="upload_qr" value="1">
                                <div class="form-group file-pick">
                                    <div class="dropzone" id="qrDropzone" data-for="qrInputEdit">
                                        <input type="file" id="qrInputEdit" name="payment_qr" accept="image/*">
                                        <div class="dropzone-inner">
                                            <i class="fa-solid fa-cloud-arrow-up dropzone-icon"></i>
                                            <strong>Drag a new QR image here</strong>
                                            <span class="muted">or</span>
                                            <label class="file-btn" for="qrInputEdit"><i class="fa-solid fa-upload"></i> Replace QR image</label>
                                            <span class="file-name" id="qrFileNameEdit">No file selected</span>
                                        </div>
                                    </div>
                                </div>
                                <div class="photo-preview-grid" id="qrPreviewGrid"></div>
                                <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-upload"></i> Save QR image</button>
                            </form>
                        <?php else: ?>
                            <p class="muted" style="font-size: 0.88rem;">No payment QR set yet.</p>
                            <form method="post" action="" enctype="multipart/form-data" id="qrUploadForm" novalidate>
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="upload_qr" value="1">
                                <div class="form-group file-pick">
                                    <div class="dropzone" id="qrDropzone" data-for="qrInput">
                                        <input type="file" id="qrInput" name="payment_qr" accept="image/*">
                                        <div class="dropzone-inner">
                                            <i class="fa-solid fa-cloud-arrow-up dropzone-icon"></i>
                                            <strong>Drag QR image here</strong>
                                            <span class="muted">or</span>
                                            <label class="file-btn" for="qrInput"><i class="fa-solid fa-upload"></i> Choose QR image</label>
                                            <span class="file-name" id="qrFileName">No file selected</span>
                                        </div>
                                    </div>
                                </div>
                                <div class="photo-preview-grid" id="qrPreviewGrid"></div>
                                <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-upload"></i> Upload QR image</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($editing): ?>
                <!-- TAB: BLOCKED DATES (whole-day closures) -->
                <div class="editor-panel-card" id="panel-blocked" role="tabpanel" hidden>
                    <div class="panel-intro">
                        <h3>Blocked dates</h3>
                        <p>Close whole days on this court. Players won’t see slots on a blocked day. Existing bookings aren’t cancelled.</p>
                    </div>

                    <div class="block-cal-bar">
                        <button type="button" class="btn btn-outline btn-sm" id="blockPrevMonth"><i class="fa-solid fa-chevron-left"></i> Previous</button>
                        <span class="block-cal-range" id="blockCalRange" aria-live="polite"></span>
                        <button type="button" class="btn btn-outline btn-sm" id="blockNextMonth">Next <i class="fa-solid fa-chevron-right"></i></button>
                    </div>

                    <div class="block-cal" id="blockCal"
                         data-ground-id="<?php echo (int)$editing['id']; ?>"
                         data-csrf="<?php echo e(csrf_token()); ?>"
                         data-today="<?php echo date('Y-m-d'); ?>"
                         data-max="<?php echo date('Y-m-d', strtotime('+6 months')); ?>"
                         data-blocked="<?php echo e(json_encode($blockedList)); ?>"
                         data-action="<?php echo e(base_url('manager/grounds')); ?>">
                        <div class="block-cal-month" id="blockMonthA"></div>
                        <div class="block-cal-month" id="blockMonthB"></div>
                    </div>

                    <p class="field-error block-cal-error" id="blockCalError" role="alert" hidden><i class="fa-solid fa-circle-exclamation"></i><span></span></p>

                    <!-- Plain fallback: works without JS (and if the calendar script fails). -->
                    <form method="post" action="" id="blockDateFallback" class="block-fallback">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="toggle_block" value="1">
                        <input type="hidden" name="ground_id" value="<?php echo (int)$editing['id']; ?>">
                        <label for="blockDateInput">Block a specific date</label>
                        <input type="date" id="blockDateInput" name="block_date" min="<?php echo date('Y-m-d'); ?>" max="<?php echo date('Y-m-d', strtotime('+6 months')); ?>" required>
                        <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-calendar-xmark"></i> Block this date</button>
                    </form>

                    <div class="block-upcoming">
                        <h4 class="block-upcoming-title">Upcoming blocked dates</h4>
                        <span class="block-upcoming-count" id="blockUpcomingCount"><?php echo count($blockedList); ?> blocked</span>
                    </div>
                    <ul class="block-upcoming-list" id="blockUpcomingList">
                        <?php foreach ($blockedList as $bd): ?>
                            <li data-date="<?php echo e($bd); ?>">
                                <span class="block-upcoming-date"><i class="fa-solid fa-calendar-xmark"></i> <?php echo e(date('D, M j, Y', strtotime($bd))); ?></span>
                                <form method="post" action="" class="d-inline">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="toggle_block" value="1">
                                    <input type="hidden" name="ground_id" value="<?php echo (int)$editing['id']; ?>">
                                    <input type="hidden" name="block_date" value="<?php echo e($bd); ?>">
                                    <button type="submit" class="btn btn-outline btn-sm" aria-label="Unblock <?php echo e(date('D, M j, Y', strtotime($bd))); ?>">Unblock</button>
                                </form>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <p class="muted block-upcoming-empty" id="blockUpcomingEmpty"<?php echo $blockedList ? ' hidden' : ''; ?>>No upcoming blocked dates. This court is open every day.</p>
                </div>
            <?php else: ?>
                <!-- New court: placeholder so the "Blocked dates" tab can open and explain what's needed. -->
                <div class="editor-panel-card" id="panel-blocked" role="tabpanel" hidden>
                    <div class="panel-intro">
                        <h3>Blocked dates</h3>
                        <p>Available after you save this court.</p>
                    </div>
                    <div class="editor-locked-hint" role="note">
                        <span class="editor-locked-icon" aria-hidden="true"><i class="fa-solid fa-lock"></i></span>
                        <div>
                            <strong>Save this court to block dates</strong>
                            <p>Once the court is created, you can close specific days here so players can’t book them.</p>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Card Bottom Action Bar (Next link on right side beside Create Ground / Save Changes) -->
            <div class="editor-card-footer">
                <div class="action-footer-left">
                    <button type="button" class="btn btn-outline btn-sm" id="prevTabBtn" style="display: none;"><i class="fa-solid fa-arrow-left"></i> Back</button>
                    <a href="<?php echo base_url('manager/grounds'); ?>" class="btn btn-ghost btn-sm">Cancel</a>
                </div>
                <div class="action-footer-right">
                    <button type="button" class="btn btn-outline btn-sm" id="nextTabBtn">Next: Pricing &amp; hours <i class="fa-solid fa-arrow-right"></i></button>
                    <button type="submit" form="groundForm" class="btn btn-primary" id="saveGroundBtn"><i class="fa-solid fa-floppy-disk"></i> <?php echo $editing ? 'Save changes' : 'Create court'; ?></button>
                </div>
            </div>
        </div><!-- /.editor-card-unified -->
    </div><!-- /.editor-main-pane -->

    <!-- Right Side Column: Sticky Live Card Preview Only (No Tip, Authentic Card With Slider) -->
    <div class="editor-side-pane">
        <div class="preview-sticky-card">
            <div class="preview-card-header">
                <span><i class="fa-solid fa-eye"></i> Live Card Preview</span>
            </div>
            <div class="card ground-preview-card" data-href="#">
                <div class="card-img">
                    <img src="<?php echo $firstImage; ?>" id="previewCoverImg" alt="Preview cover" class="card-cover" loading="lazy" decoding="async" draggable="false">
                    <div class="card-gallery" id="previewGallery" role="group" aria-label="Photos" data-images="<?php echo e(json_encode($previewImages)); ?>">
                        <button type="button" class="card-gnav card-gprev" aria-label="Previous photo" title="Previous photo" <?php echo count($previewImages) <= 1 ? 'hidden' : ''; ?>><i class="fa-solid fa-chevron-left" aria-hidden="true"></i></button>
                        <button type="button" class="card-gnav card-gnext" aria-label="Next photo" title="Next photo" <?php echo count($previewImages) <= 1 ? 'hidden' : ''; ?>><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></button>
                        <span class="gallery-counter"><span class="gallery-counter-current">1</span>&nbsp;/&nbsp;<span class="gallery-counter-total" id="previewTotalCount"><?php echo max(1, count($previewImages)); ?></span></span>
                    </div>
                </div>
                <div class="card-body">
                    <h3 class="card-title">
                        <span id="previewName"><?php echo e($editing['name'] ?? 'Your Court Name'); ?></span>
                    </h3>
                    <p class="card-sub">
                        <span class="cs-loc"><i class="fa-solid fa-location-dot"></i> <span id="previewLoc"><?php echo e($editing['location'] ?? 'Kathmandu, Nepal'); ?></span></span>
                        <span class="cs-dot" aria-hidden="true">•</span>
                        <span class="cs-surface"><span id="previewCapacity"><?php echo (int)($editing['capacity'] ?? 10) === 10 ? '5A-Side' : ((int)($editing['capacity'] ?? 10) . ' Players'); ?></span></span>
                        <span class="cs-dot" aria-hidden="true">•</span>
                        <span class="cs-slots cs-free"><i class="fa-solid fa-circle-check"></i> Available</span>
                    </p>
                    <div class="card-meta">
                        <div class="price-block">
                            <div class="price-main-row">
                                <strong class="price-current">Rs <span id="previewPrice"><?php echo number_format((float)($editing['price_per_hour'] ?? 1500), 0); ?></span></strong>
                                <span class="price-unit">/ hr</span>
                            </div>
                        </div>
                        <?php if ($editing): ?>
                            <a href="<?php echo base_url('courts/' . (int)$editing['id']); ?>" class="btn btn-outline btn-sm" target="_blank" rel="noopener"><i class="fa-solid fa-arrow-up-right-from-square"></i> View</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<style>
/* Blocked dates panel (court editor) — the day grid itself uses .block-cal* from style.css */
.block-cal-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 10px;
    flex-wrap: wrap;
}
.block-cal-range {
    font-size: 0.9rem;
    font-weight: 700;
    color: var(--ink);
}
.block-cal-error[hidden] {
    display: none;
}
.block-cal-day.is-busy {
    opacity: 0.55;
    pointer-events: none;
}
/* style.css marks blocked days as non-interactive; here they toggle back open. */
.block-cal-day.blocked {
    cursor: pointer;
}
.editor-panel-card input.js-invalid,
.editor-panel-card textarea.js-invalid,
.editor-panel-card select.js-invalid {
    border-color: var(--danger);
}
.block-fallback {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 14px;
    padding: 12px 14px;
    border: 1px dashed var(--line-2);
    border-radius: var(--r-md);
}
.block-fallback label {
    font-size: 0.85rem;
    font-weight: 700;
    color: var(--ink-3);
    margin: 0;
}
.block-fallback input[type="date"] {
    min-height: 36px;
    padding: 6px 10px;
    border: 1px solid var(--line);
    border-radius: var(--r-sm);
    background: var(--bg);
    color: var(--ink);
    font: inherit;
}
.block-fallback[hidden] {
    display: none;
}
.block-upcoming {
    display: flex;
    align-items: center;
    gap: 10px;
    margin: 20px 0 8px;
}
.block-upcoming-title {
    margin: 0;
    font-size: 0.95rem;
    font-weight: 800;
    color: var(--ink);
}
.block-upcoming-count {
    font-size: 0.8125rem;
    font-weight: 500;
    color: var(--muted);
    text-transform: none;
    letter-spacing: 0;
}
.block-upcoming-list {
    list-style: none;
    margin: 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.block-upcoming-list li {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
    padding: 9px 12px;
    border: 1px solid var(--line);
    border-radius: var(--r-md);
    background: var(--bg);
}
.block-upcoming-date {
    font-size: 0.9rem;
    font-weight: 600;
    color: var(--ink);
    display: inline-flex;
    align-items: center;
    gap: 7px;
}
.block-upcoming-date i {
    color: var(--danger);
}
.block-upcoming-empty {
    font-size: 0.9rem;
    margin: 0;
}
.block-upcoming-empty[hidden] {
    display: none;
}

/* Stats bar in My Courts */
.courts-stat-strip {
    display: flex;
    gap: 16px;
    margin-bottom: 24px;
    flex-wrap: wrap;
}
.cs-stat-item {
    background: var(--bg);
    border: 1px solid var(--line);
    border-radius: var(--r-md);
    padding: 14px 20px;
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 140px;
    flex: 1;
}
.cs-stat-val {
    font-size: 1.5rem;
    font-weight: 600;
    color: var(--ink);
    letter-spacing: -0.015em;
    line-height: 1.1;
    font-variant-numeric: tabular-nums;
}
.cs-stat-active {
    color: var(--brand-700);
}
.cs-stat-lbl {
    font-size: 12.5px;
    font-weight: 500;
    color: var(--ink-2);
    display: flex;
    align-items: center;
    gap: 6px;
    text-transform: none;
    letter-spacing: 0;
}

/* My Courts Responsive Grid */
.mc-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
    gap: 22px;
    margin-bottom: 40px;
}
.mc-card {
    background: var(--bg);
    border: 1px solid var(--line);
    border-radius: var(--r-lg);
    overflow: hidden;
    display: flex;
    flex-direction: column;
    box-shadow: var(--s1);
    transition: border-color 0.2s ease, box-shadow 0.2s ease;
}
.mc-card:hover {
    border-color: var(--line-2);
    box-shadow: 0 10px 24px -4px rgba(10, 24, 16, 0.08);
}
.mc-card-media {
    position: relative;
    width: 100%;
    aspect-ratio: 16 / 10;
    background: #092617;
    overflow: hidden;
}
.mc-card-cover {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}
.mc-card:hover .mc-card-cover {
    transform: none;
}
.mc-card-badges {
    position: absolute;
    top: 12px;
    left: 12px;
    display: flex;
    gap: 6px;
    z-index: 2;
    align-items: center;
}
.mc-badge-pill {
    background: rgba(10, 24, 16, 0.78);
    backdrop-filter: blur(4px);
    color: #ffffff;
    font-size: 0.75rem;
    font-weight: 700;
    padding: 3px 8px;
    border-radius: var(--r-sm);
    letter-spacing: 0.02em;
}
.mc-photo-pill {
    position: absolute;
    bottom: 10px;
    right: 12px;
    z-index: 2;
    background: rgba(0, 0, 0, 0.65);
    backdrop-filter: blur(4px);
    color: #ffffff;
    font-size: 0.74rem;
    font-weight: 600;
    padding: 3px 8px;
    border-radius: var(--r-sm);
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.mc-card-content {
    padding: 18px 20px 20px;
    display: flex;
    flex-direction: column;
    flex: 1;
}
.mc-card-head-row {
    margin-bottom: 6px;
}
.mc-card-title {
    font-size: 1.15rem;
    font-weight: 800;
    margin: 0;
    line-height: 1.3;
}
.mc-card-title a {
    color: var(--ink);
    text-decoration: none;
    transition: color 0.15s ease;
}
.mc-card-title a:hover {
    color: var(--brand-700);
}
.mc-card-loc {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 0.85rem;
    color: var(--ink-3);
    margin-bottom: 12px;
}
.mc-card-features {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-bottom: 14px;
}
.mc-feat-item {
    font-size: 0.78rem;
    font-weight: 600;
    color: var(--ink-2);
    background: var(--bg-soft);
    border: 1px solid var(--line);
    padding: 4px 9px;
    border-radius: 6px;
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.mc-card-price-row {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px;
    padding: 10px 0;
    border-top: 1px solid var(--line);
    margin-top: auto;
    margin-bottom: 14px;
}
.mc-price-group {
    display: inline-flex;
    align-items: baseline;
    gap: 4px;
}
.mc-price-val {
    font-size: 1.15rem;
    font-weight: 800;
    color: var(--ink);
}
.mc-price-unit {
    font-size: 0.8rem;
    color: var(--ink-3);
}
.mc-card-actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
}
.mc-card-actions .btn {
    white-space: nowrap;
}
.mc-card-actions .btn-primary {
    flex: 1;
    justify-content: center;
}

/* Court Editor Layout */
.court-editor-container {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 400px;
    gap: 24px;
    align-items: start;
    margin-top: 14px;
    margin-bottom: 40px;
    min-width: 0;
    max-width: 100%;
}
.editor-main-pane {
    min-width: 0;
    max-width: 100%;
}
.editor-card-unified {
    background: var(--bg);
    border: 1px solid var(--line);
    border-radius: var(--r-lg);
    box-shadow: var(--s1);
    overflow: hidden;
}
.editor-card-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 16px;
    padding: 20px 24px;
    border-bottom: 1px solid var(--line);
    background: var(--bg);
}
.ech-title-wrap {
    min-width: 0;
}
.ech-title {
    margin: 0 0 4px 0;
    font-size: 1.25rem;
    font-weight: 800;
    letter-spacing: -0.02em;
    color: var(--ink);
}
.ech-sub {
    margin: 0;
    font-size: 0.84rem;
    color: var(--ink-3);
}
.ech-actions {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}
.editor-tabs-bar {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    padding: 14px 24px;
    border-bottom: 1px solid var(--line);
    background: var(--bg-soft);
    max-width: 100%;
    overflow-x: visible;
}
.editor-tab-btn {
    background: var(--bg);
    border: 1px solid var(--line);
    padding: 7px 14px;
    border-radius: var(--r-md);
    font-size: 0.85rem;
    font-weight: 600;
    color: var(--ink-2);
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    white-space: nowrap;
    position: relative;
    transition: all 0.15s ease;
}
.editor-tab-btn:hover {
    color: var(--ink);
    background: var(--bg-soft);
    border-color: var(--line-2);
}
.editor-tab-btn.active {
    color: var(--brand-700);
    background: var(--brand-soft);
    border-color: var(--brand);
    font-weight: 700;
}
.editor-tab-btn.editor-tab-link {
    color: var(--ink-2);
    text-decoration: none !important;
}
.editor-tab-btn.editor-tab-link:hover {
    color: var(--brand-700);
    border-color: var(--brand);
    background: var(--brand-soft);
}
.editor-panel-card {
    background: transparent;
    border: none;
    border-radius: 0;
    padding: 24px 24px 28px;
    animation: fadeInTab 0.18s ease;
    box-sizing: border-box;
}
.editor-panel-card .grid-2 {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px 20px;
}
.editor-panel-card .form-group {
    margin-bottom: 18px;
    min-width: 0;
}
.editor-panel-card .span-full {
    grid-column: 1 / -1;
}
.editor-panel-card .form-group label:not(.file-btn) {
    display: block;
    font-size: 13.5px;
    font-weight: 600;
    margin-bottom: 8px;
    color: var(--ink);
    letter-spacing: -0.01em;
}
.editor-panel-card input:not([type="checkbox"]):not([type="radio"]):not([type="file"]),
.editor-panel-card select,
.editor-panel-card textarea {
    width: 100% !important;
    max-width: 100% !important;
    min-height: 44px;
    padding: 10px 14px !important;
    font-size: 14.5px !important;
    font-family: inherit;
    color: var(--ink) !important;
    background: var(--bg) !important;
    border: 1px solid var(--line-2) !important;
    border-radius: 8px !important;
    box-sizing: border-box !important;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.editor-panel-card input:focus,
.editor-panel-card select:focus,
.editor-panel-card textarea:focus {
    border-color: var(--brand) !important;
    box-shadow: 0 0 0 3px var(--brand-soft) !important;
    background: #ffffff !important;
    outline: none !important;
}
.editor-panel-card textarea {
    min-height: 96px;
    line-height: 1.5;
}

@keyframes fadeInTab {
    from { opacity: 0; transform: translateY(3px); }
    to { opacity: 1; transform: translateY(0); }
}
.panel-intro {
    margin-bottom: 18px;
    border-bottom: 1px solid var(--line);
    padding-bottom: 10px;
}
.panel-intro h3 {
    margin: 0 0 4px 0;
    font-size: 1.1rem;
    color: var(--ink);
}
.panel-intro p {
    margin: 0;
    font-size: 0.85rem;
    color: var(--ink-3);
}
.editor-card-footer {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    padding: 16px 24px;
    border-top: 1px solid var(--line);
    background: var(--bg-soft);
}
.action-footer-left {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.action-footer-right {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    margin-left: auto;
}
.editor-side-pane {
    position: sticky;
    top: 24px;
    /* KEPT (removed per request): a tall preview (long gallery, long description)
       made the sticky pane taller than the viewport, so it scrolled away instead of
       staying put. It now scrolls internally and never exceeds the viewport.
       Previous values were simply `position: sticky; top: 24px;` with no cap. */
    max-height: calc(100vh - 48px);
    overflow-y: auto;
    overscroll-behavior: contain;
    /* Room for the scrollbar so it does not sit on top of the card. */
    padding-right: 4px;
}
.preview-sticky-card {
    display: flex;
    flex-direction: column;
    gap: 12px;
}
.preview-card-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 0.8125rem;
    font-weight: 500;
    color: var(--muted);
    text-transform: none;
    letter-spacing: 0;
    padding: 0 2px;
}

/* Ground Preview Card - No zoom, clean */
.ground-preview-card {
    width: 100%;
    margin: 0;
    box-shadow: var(--s2);
    border-radius: var(--r-lg);
    overflow: hidden;
}
.ground-preview-card:hover {
    transform: none;
    box-shadow: var(--s2);
}
.ground-preview-card .card-img {
    position: relative;
    width: 100%;
    aspect-ratio: 16 / 10;
    background: var(--dark-2, #18221c);
    overflow: hidden;
}
.ground-preview-card .card-cover {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}
.ground-preview-card:hover .card-cover {
    transform: none;
}

.media-section-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 14px;
}
.media-count-tag {
    font-size: 0.82rem;
    color: var(--ink-3);
    background: var(--bg-soft);
    padding: 3px 8px;
    border-radius: var(--r-sm);
}
.empty-media-msg {
    padding: 24px;
    text-align: center;
    color: var(--ink-3);
    font-size: 0.9rem;
    border: 1px dashed var(--line-2);
    border-radius: var(--r-md);
    margin-bottom: 14px;
}
.qr-preview-box {
    display: flex;
    align-items: center;
    gap: 18px;
    background: var(--bg-soft);
    border: 1px solid var(--line);
    border-radius: var(--r-md);
    padding: 12px;
}
.qr-preview-box .qr-item {
    margin-bottom: 0;
}

@media (max-width: 1180px) {
    .court-editor-container {
        grid-template-columns: minmax(0, 1fr);
    }
    .editor-main-pane {
        min-width: 0;
        max-width: 100%;
    }
    .editor-side-pane {
        position: static;
        order: 2;
        min-width: 0;
        max-width: 100%;
    }
}
@media (max-width: 768px) {
    .editor-panel-card .grid-2 {
        grid-template-columns: 1fr;
        gap: 14px;
    }
    .editor-panel-card {
        padding: 18px 16px;
    }
    .mc-grid {
        grid-template-columns: 1fr;
    }
}
@media (max-width: 600px) {
    /* Mobile keeps the desktop arrangement: Back/Cancel left, Next/Create Ground right */
    .editor-card-footer {
        flex-direction: row;
        flex-wrap: nowrap;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 10px 12px;
    }
    .action-footer-left,
    .action-footer-right {
        width: auto;
        flex: 0 1 auto;
        min-width: 0;
        display: flex;
        flex-wrap: nowrap;
        gap: 6px;
        margin-left: 0;
        overflow: hidden;
    }
    .action-footer-right {
        margin-left: auto;
        flex: 0 0 auto;
        overflow: visible;
    }
    .action-footer-left .btn,
    .action-footer-right .btn {
        flex: 0 1 auto;
        min-width: 0;
        text-align: center;
        justify-content: center;
        white-space: nowrap;
        overflow: hidden;
    }
}

/* ============================================================
   ADD / EDIT COURT: floating label clearance + tighter field spacing
   Added after review of this page. Two real problems were measured here.

   1. THE LABEL OVERLAPPED THE TEXT. The rule above at "line 934" sets
      `padding: 10px 14px !important` on every panel input, which overrode the
      global floating-label padding (`padding: 31px 14px 3px 16px !important`
      in assets/css/style.css). The floated label sits at top 4px with an 11px
      font and line-height 1, so it occupies 4px-15px, while the text started at
      10px: a -5px gap, i.e. the label was drawn on top of the typed value.
      Scoped to `.input-group.floating input` so the plain labelled controls in
      these panels - the "Court Overview" textarea and the Active status checkbox -
      keep their normal 10px padding.
      30px of top padding puts the text 15px below the label; min-height rises to
      60px so the 14.5px text still gets its full 20px line box (was 44px tall).

   2. THE FIELD SPACING WAS DOUBLE-COUNTED AND TOO LOOSE. `.grid-2` had an 18px
      row gap *and* every `.form-group` added another 18px margin-bottom, so
      stacked rows were really 36px apart, with a 20px column gutter.

   Previous values, kept for reference:
     .editor-panel-card input/select/textarea   padding: 10px 14px; min-height: 44px
     .editor-panel-card .grid-2                gap: 18px 20px   (14px on <=768px)
     .editor-panel-card .form-group            margin-bottom: 18px
   ============================================================ */

/* 1. Restore room for the floated label (floating inputs only).
      KEPT (removed per request): min-height: 60px; padding: 30px 14px 8px;
      and on mobile min-height: 56px; padding: 27px 13px 7px.  */
.editor-panel-card .input-group.floating input:not([type="checkbox"]):not([type="radio"]):not([type="file"]) {
    min-height: 46px;
    padding: 21px 16px 2px 16px !important;
}

/* 2. Tighter, single-source spacing: the grid gap owns the rhythm, the
      form-group margin no longer doubles it up. */
.editor-panel-card .grid-2 {
    gap: 10px 12px;
    /* Zeroing the grid children's margin-bottom (below) removed the only space
       that used to sit between the grid and whatever followed it. In the Details
       panel that collapsed the gap between "Full Street Address" and the Court
       Overview textarea to 0. The grid carries its own trailing space instead,
       matching its 10px row gap. */
    margin-bottom: 10px;
}
.editor-panel-card .grid-2 > .form-group {
    margin-bottom: 0;
}
.editor-panel-card > .form-group,
.editor-panel-card .form-card > .form-group {
    margin-bottom: 12px;
}

@media (max-width: 768px) {
    .editor-panel-card .grid-2 {
        gap: 10px;
    }
    .editor-panel-card .input-group.floating input:not([type="checkbox"]):not([type="radio"]):not([type="file"]) {
        min-height: 46px;
        padding: 21px 13px 2px !important;
    }
}
</style>

<?php require __DIR__ . '/../includes/footer.php'; ?>

<?php if ($showEditor): ?>
<script src="<?php echo base_url('assets/js/leaflet/leaflet.js'); ?>"></script>
<script src="<?php echo base_url('assets/js/map-picker.js'); ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    // 1. Tab switching system
    var tabs = Array.prototype.slice.call(document.querySelectorAll('.editor-tab-btn[data-tab]'));
    var panels = Array.prototype.slice.call(document.querySelectorAll('.editor-panel-card'));
    var prevBtn = document.getElementById('prevTabBtn');
    var nextBtn = document.getElementById('nextTabBtn');
    var saveBtn = document.getElementById('saveGroundBtn');
    var isEditing = <?php echo $editing ? 'true' : 'false'; ?>;

    var tabKeys = tabs.map(function (b) { return b.getAttribute('data-tab'); });
    var tabLabels = {
        'details': 'Details',
        'pricing': 'Pricing & hours',
        'location': 'Location & pin',
        'media': 'Media & QR',
        'blocked': 'Blocked dates'
    };

    function switchTab(targetKey) {
        var idx = tabKeys.indexOf(targetKey);
        if (idx === -1) {
            targetKey = 'details';
            idx = 0;
        }

        tabs.forEach(function (b) {
            var isCurrent = b.getAttribute('data-tab') === targetKey;
            b.classList.toggle('active', isCurrent);
            b.setAttribute('aria-selected', isCurrent ? 'true' : 'false');
        });

        panels.forEach(function (p) {
            var match = p.id === 'panel-' + targetKey;
            if (match) {
                p.removeAttribute('hidden');
                p.style.display = 'block';
            } else {
                p.setAttribute('hidden', '');
                p.style.display = 'none';
            }
        });

        if (history.replaceState) {
            history.replaceState(null, null, '#' + targetKey);
        }

        /* RETIRED on request: per-step completion tracking (green ticks + the "n of 4 complete"
           readout). The tabs are plain labels again, so this no longer runs. Kept for reference:
        var stepDone = {
            details: function (p) {
                return p.querySelector('[name="name"]') &&
                       p.querySelector('[name="name"]').value.trim() !== '';
            },
            pricing: function (p) {
                var price = p.querySelector('[name="price_per_hour"]');
                return price && parseFloat(price.value) > 0;
            },
            location: function (p) {
                var loc = p.querySelector('[name="location"]');
                return loc && loc.value.trim() !== '';
            },
            media: function () { return true; }
        };

        tabs.forEach(function (b) {
            var key = b.getAttribute('data-tab');
            var panel = document.getElementById('panel-' + key);
            var done = !!(stepDone[key] && panel && stepDone[key](panel));
            b.classList.toggle('is-complete', done);
            b.setAttribute('data-step-state', done ? 'complete' : 'todo');
        });

        var progress = document.getElementById('editorStepsProgress');
        if (progress) {
            var completeCount = tabs.filter(function (b) { return b.classList.contains('is-complete'); }).length;
            progress.textContent = completeCount + ' of ' + tabs.length + ' steps complete';
        }
        */

        // Navigation footer state: Back on left, Next on right beside Create Ground
        if (prevBtn && nextBtn) {
            if (idx === 0) {
                prevBtn.style.display = 'none';
            } else {
                prevBtn.style.display = 'inline-flex';
                var prevKey = tabKeys[idx - 1];
                prevBtn.innerHTML = '<i class="fa-solid fa-arrow-left"></i> ' + (tabLabels[prevKey] || 'Back');
                prevBtn.setAttribute('data-target', prevKey);
            }

            if (idx === tabKeys.length - 1) {
                nextBtn.style.display = 'none';
            } else {
                nextBtn.style.display = 'inline-flex';
                var nextKey = tabKeys[idx + 1];
                nextBtn.innerHTML = (tabLabels[nextKey] || 'Next') + ' <i class="fa-solid fa-arrow-right"></i>';
                nextBtn.setAttribute('data-target', nextKey);
            }
        }

        // Create Ground button visibility: do not show until user reaches the last part
        if (saveBtn) {
            if (!isEditing) {
                saveBtn.style.display = (idx === tabKeys.length - 1) ? 'inline-flex' : 'none';
            } else {
                saveBtn.style.display = 'inline-flex';
            }
        }

        // Leaflet map refresh when location tab is opened
        if (targetKey === 'location') {
            setTimeout(function () {
                if (window.groundMap && typeof window.groundMap.invalidateSize === 'function') {
                    window.groundMap.invalidateSize();
                }
                window.dispatchEvent(new Event('resize'));
            }, 100);
        }
    }

    tabs.forEach(function (b) {
        b.addEventListener('click', function () {
            switchTab(this.getAttribute('data-tab'));
        });
    });

    // Create mode: "Blocked dates" is locked (not in the tab/nav chain) but should still open with a clear message.
    var blockedLockedBtn = document.getElementById('blockedTabLocked');
    if (blockedLockedBtn) {
        blockedLockedBtn.addEventListener('click', function () {
            tabs.forEach(function (b) {
                b.classList.remove('active');
                b.setAttribute('aria-selected', 'false');
            });
            blockedLockedBtn.classList.add('active');
            panels.forEach(function (p) {
                var match = p.id === 'panel-blocked';
                if (match) {
                    p.removeAttribute('hidden');
                    p.style.display = 'block';
                } else {
                    p.setAttribute('hidden', '');
                    p.style.display = 'none';
                }
            });
            if (history.replaceState) { history.replaceState(null, null, '#blocked'); }
        });
    }

    if (prevBtn) {
        prevBtn.addEventListener('click', function () {
            var target = this.getAttribute('data-target');
            if (target) { switchTab(target); }
        });
    }

    // Inline client-side check for the required Details fields. Messages match the
    // server-side ones, and each error is printed under its own field (the old
    // version used alert() and read `target` before it was assigned, so the whole
    // block ran on every Next click with no way to see which field was wrong).
    function clearClientErrors() {
        Array.prototype.forEach.call(document.querySelectorAll('.js-client-error'), function (el) {
            el.parentNode.removeChild(el);
        });
        Array.prototype.forEach.call(document.querySelectorAll('.js-invalid'), function (el) {
            el.classList.remove('js-invalid');
        });
    }

    function setClientError(fieldId, message) {
        var input = document.getElementById(fieldId);
        if (!input) { return; }
        var group = input.closest('.form-group') || input.parentNode;
        var p = document.createElement('p');
        p.className = 'field-error js-client-error';
        p.setAttribute('role', 'alert');
        var icon = document.createElement('i');
        icon.className = 'fa-solid fa-circle-exclamation';
        p.appendChild(icon);
        p.appendChild(document.createTextNode(message));
        group.appendChild(p);
        input.classList.add('js-invalid');
    }

    function validateDetails() {
        clearClientErrors();
        var nameVal = (document.getElementById('name') || {}).value || '';
        var locVal = (document.getElementById('location') || {}).value || '';
        var capVal = (document.getElementById('capacity') || {}).value || '';
        var failed = [];
        if (!nameVal.trim()) { setClientError('name', 'Enter a name for this court.'); failed.push('name'); }
        if (!locVal.trim()) { setClientError('location', 'Enter where this court is located.'); failed.push('location'); }
        if (!capVal || parseInt(capVal, 10) < 1) { setClientError('capacity', 'Capacity must be at least 1 player.'); failed.push('capacity'); }
        if (failed.length > 0) {
            var first = document.getElementById(failed[0]);
            if (first) { first.focus(); }
            return false;
        }
        return true;
    }

    function validatePricing() {
        clearClientErrors();
        var priceVal = (document.getElementById('price_per_hour') || {}).value || '';
        if (!priceVal || isNaN(parseFloat(priceVal)) || parseFloat(priceVal) <= 0) {
            setClientError('price_per_hour', 'Price must be greater than zero.');
            var first = document.getElementById('price_per_hour');
            if (first) { first.focus(); }
            return false;
        }
        return true;
    }

    if (nextBtn) {
        nextBtn.addEventListener('click', function () {
            var target = this.getAttribute('data-target');
            var currentTarget = document.querySelector('.editor-tab-btn.active');
            var currentTab = currentTarget ? currentTarget.getAttribute('data-tab') : null;

            // Validate the tab you're leaving (so errors show in the right place).
            if (currentTab === 'details' && !validateDetails()) { return; }
            if (currentTab === 'pricing' && !validatePricing()) { return; }

            if (target) { switchTab(target); }
        });
    }

    // Initial tab setup: hash check -> error check -> default
    var initialTab = '<?php echo $defaultTab; ?>';
    var hash = window.location.hash.replace('#', '');
    if (hash && tabKeys.indexOf(hash) !== -1) {
        initialTab = hash;
    }
    switchTab(initialTab);

    // 2. Real-time Live Preview synchronizer
    var nameInput = document.getElementById('name');
    var locInput = document.getElementById('location');
    var priceInput = document.getElementById('price_per_hour');
    var capacityInput = document.getElementById('capacity');

    var prevName = document.getElementById('previewName');
    var prevLoc = document.getElementById('previewLoc');
    var prevPrice = document.getElementById('previewPrice');
    var prevCapacity = document.getElementById('previewCapacity');

    function syncPreview() {
        if (nameInput && prevName) {
            prevName.textContent = nameInput.value.trim() || 'Your Court Name';
        }
        if (locInput && prevLoc) {
            prevLoc.textContent = locInput.value.trim() || 'Kathmandu, Nepal';
        }
        if (priceInput && prevPrice) {
            var val = parseFloat(priceInput.value);
            prevPrice.textContent = isNaN(val) ? '0' : val.toLocaleString();
        }
        if (capacityInput && prevCapacity) {
            var cap = parseInt(capacityInput.value, 10);
            prevCapacity.textContent = cap === 10 ? '5A-Side' : (cap ? cap + ' Players' : '5A-Side');
        }
    }

    if (nameInput) { nameInput.addEventListener('input', syncPreview); }
    if (locInput) { locInput.addEventListener('input', syncPreview); }
    if (priceInput) { priceInput.addEventListener('input', syncPreview); }
    if (capacityInput) { capacityInput.addEventListener('input', syncPreview); }

    // 3. Client file names preview & live gallery update for photo uploads
    //    KEPT (removed per request): this was bound only to the <input>'s change event, so the
    //    preview could not be produced any other way. The body below is unchanged apart from
    //    being extracted into handlePhotoFiles() so the drop zone can reuse it verbatim.
    var photoInput = document.getElementById('photoInput');
    var fileNames = document.getElementById('fileNames');
    var photoGrid = document.getElementById('photoPreviewGrid');

    function handlePhotoFiles(files) {
        if (!files || files.length === 0) {
            if (fileNames) { fileNames.textContent = 'No files selected'; }
            if (photoGrid) { photoGrid.innerHTML = ''; }
            return;
        }
        if (fileNames) {
            fileNames.textContent = files.length === 1 ? files[0].name : files.length + ' files selected';
        }

        var newUrls = [];
        if (photoGrid) { photoGrid.innerHTML = ''; }
        Array.prototype.slice.call(files).forEach(function (f) {
            if (!f.type.match('image.*')) { return; }
            var url = URL.createObjectURL(f);
            newUrls.push(url);
            if (photoGrid) {
                var wrap = document.createElement('div');
                wrap.className = 'photo-preview-item';
                var img = document.createElement('img');
                img.src = url;
                img.alt = f.name;
                wrap.appendChild(img);
                photoGrid.appendChild(wrap);
            }
        });

        // Update live card preview gallery in right pane
        if (newUrls.length > 0) {
            var gal = document.getElementById('previewGallery');
            var cover = document.getElementById('previewCoverImg');
            var tot = document.getElementById('previewTotalCount');
            var cur = gal ? gal.querySelector('.gallery-counter-current') : null;
            var prevBtnEl = gal ? gal.querySelector('.card-gprev') : null;
            var nextBtnEl = gal ? gal.querySelector('.card-gnext') : null;
            if (gal) {
                gal.setAttribute('data-images', JSON.stringify(newUrls));
                gal._imgs = newUrls;
                gal._idx = 0;
                if (cur) cur.textContent = '1';
                if (tot) tot.textContent = String(newUrls.length);
                if (prevBtnEl) prevBtnEl.hidden = true;
                if (nextBtnEl) nextBtnEl.hidden = newUrls.length <= 1;
            }
            if (cover) {
                cover.src = newUrls[0];
            }
        }
    }

    if (photoInput) {
        photoInput.addEventListener('change', function () {
            handlePhotoFiles(this.files);
        });
    }

    // 3b. Drag-and-drop onto a drop zone. The real <input> still receives the
    //     files (via DataTransfer) so the normal multipart upload is untouched.
    function wireDropzone(zone, input, onFiles) {
        if (!zone || !input || !window.DataTransfer) { return; }
        var dzInput = zone.querySelector('input[type="file"]') || input;
        var dzDepth = 0;

        ['dragenter', 'dragover'].forEach(function (evt) {
            zone.addEventListener(evt, function (e) {
                e.preventDefault();
                e.stopPropagation();
                if (evt === 'dragenter') { dzDepth++; }
                zone.classList.add('is-dragover');
            });
        });

        zone.addEventListener('dragleave', function (e) {
            e.preventDefault();
            e.stopPropagation();
            dzDepth = Math.max(0, dzDepth - 1);
            if (dzDepth === 0) { zone.classList.remove('is-dragover'); }
        });

        zone.addEventListener('drop', function (e) {
            e.preventDefault();
            e.stopPropagation();
            dzDepth = 0;
            zone.classList.remove('is-dragover');

            var dt = e.dataTransfer;
            if (!dt || !dt.files || dt.files.length === 0) { return; }

            // Only images are accepted, matching accept="image/*" on the input.
            var images = [];
            Array.prototype.slice.call(dt.files).forEach(function (f) {
                if (f.type && f.type.match('image.*')) { images.push(f); }
            });
            if (images.length === 0) { return; }

            try {
                var transfer = new DataTransfer();
                images.forEach(function (f) { transfer.items.add(f); });
                dzInput.files = transfer.files;
            } catch (err) {
                // Older browsers refuse assignment to input.files; the preview still works.
                if (window.console) { console.warn('Could not attach dropped files to the input', err); }
            }

            onFiles(images);
        });
    }

    wireDropzone(document.getElementById('photoDropzone'), photoInput, handlePhotoFiles);

    // QR: filename preview + thumbnail, wired through the same drop zone helper
    var qrInput = document.getElementById('qrInput') || document.getElementById('qrInputEdit');
    var qrFileName = document.getElementById('qrFileName') || document.getElementById('qrFileNameEdit');
    var qrGrid = document.getElementById('qrPreviewGrid');

    function handleQrFile(files) {
        if (qrFileName) {
            qrFileName.textContent = (files && files.length > 0) ? files[0].name : 'No file selected';
        }
        if (!qrGrid) { return; }
        qrGrid.innerHTML = '';
        if (!files || files.length === 0 || !files[0].type.match('image.*')) { return; }
        var wrap = document.createElement('div');
        wrap.className = 'photo-preview-item';
        var img = document.createElement('img');
        img.src = URL.createObjectURL(files[0]);
        img.alt = files[0].name;
        wrap.appendChild(img);
        qrGrid.appendChild(wrap);
    }

    if (qrInput) {
        qrInput.addEventListener('change', function () {
            handleQrFile(this.files);
        });
    }
    wireDropzone(document.getElementById('qrDropzone'), qrInput, handleQrFile);

    // 4. Blocked dates: two side-by-side month calendars (this month + next),
    //    day buttons toggle through grounds_actions.php's toggle_block handler.
    var blockCal = document.getElementById('blockCal');
    if (blockCal) {
        var blockedSet = new Set();
        try {
            (JSON.parse(blockCal.getAttribute('data-blocked') || '[]') || []).forEach(function (d) {
                if (typeof d === 'string') { blockedSet.add(d); }
            });
        } catch (parseErr) {
            blockedSet = new Set();
        }

        var blockAction = blockCal.getAttribute('data-action') || '';
        var blockGroundId = blockCal.getAttribute('data-ground-id') || '';
        var blockCsrf = blockCal.getAttribute('data-csrf') || '';
        var blockTodayStr = blockCal.getAttribute('data-today') || '';
        var blockMaxStr = blockCal.getAttribute('data-max') || '';

        var blockMonthA = document.getElementById('blockMonthA');
        var blockMonthB = document.getElementById('blockMonthB');
        var blockRange = document.getElementById('blockCalRange');
        var blockPrevBtn = document.getElementById('blockPrevMonth');
        var blockNextBtn = document.getElementById('blockNextMonth');
        var blockError = document.getElementById('blockCalError');
        var blockUpcomingList = document.getElementById('blockUpcomingList');
        var blockUpcomingCount = document.getElementById('blockUpcomingCount');
        var blockUpcomingEmpty = document.getElementById('blockUpcomingEmpty');
        var blockFallback = document.getElementById('blockDateFallback');

        var MONTH_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        var MONTH_LONG = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

        function blockYmd(d) {
            return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        }
        function blockParse(ymd) {
            var p = ymd.split('-');
            return new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10));
        }
        function blockPretty(ymd) {
            var d = blockParse(ymd);
            return d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
        }

        // Window: today .. +6 months, matching the server-side guard.
        var blockMinMonth = (function () { var d = blockParse(blockTodayStr); return new Date(d.getFullYear(), d.getMonth(), 1); }());
        var blockMaxMonth = (function () { var d = blockParse(blockMaxStr); return new Date(d.getFullYear(), d.getMonth(), 1); }());
        var blockCursor = new Date(blockMinMonth);

        function renderMonth(container, year, month) {
            container.innerHTML = '';

            var head = document.createElement('div');
            head.className = 'block-cal-head';
            head.textContent = MONTH_LONG[month] + ' ' + year;
            container.appendChild(head);

            var dow = document.createElement('div');
            dow.className = 'block-cal-dow';
            ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'].forEach(function (label) {
                var s = document.createElement('span');
                s.textContent = label;
                dow.appendChild(s);
            });
            container.appendChild(dow);

            var grid = document.createElement('div');
            grid.className = 'block-cal-grid';

            var first = new Date(year, month, 1);
            var offset = (first.getDay() + 6) % 7; // weeks start Monday
            var daysInMonth = new Date(year, month + 1, 0).getDate();
            var i;
            for (i = 0; i < offset; i++) {
                var blank = document.createElement('div');
                blank.className = 'block-cal-empty';
                grid.appendChild(blank);
            }
            for (i = 1; i <= daysInMonth; i++) {
                var ymd = blockYmd(new Date(year, month, i));
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'block-cal-day';
                btn.textContent = String(i);
                btn.setAttribute('data-date', ymd);
                if (ymd < blockTodayStr || ymd > blockMaxStr) {
                    btn.classList.add('past');
                    btn.disabled = true;
                    btn.title = (ymd < blockTodayStr) ? 'Past date' : 'You can only block dates up to 6 months ahead';
                } else {
                    btn.setAttribute('aria-pressed', blockedSet.has(ymd) ? 'true' : 'false');
                    if (blockedSet.has(ymd)) {
                        btn.classList.add('blocked');
                        btn.title = 'Blocked — click to unblock';
                    } else {
                        btn.title = 'Click to block this day';
                    }
                }
                grid.appendChild(btn);
            }
            container.appendChild(grid);
        }

        function renderCalendars() {
            var nextMonth = new Date(blockCursor.getFullYear(), blockCursor.getMonth() + 1, 1);
            renderMonth(blockMonthA, blockCursor.getFullYear(), blockCursor.getMonth());
            renderMonth(blockMonthB, nextMonth.getFullYear(), nextMonth.getMonth());

            if (blockRange) {
                blockRange.textContent = MONTH_SHORT[blockCursor.getMonth()] + ' ' + blockCursor.getFullYear()
                    + ' – ' + MONTH_SHORT[nextMonth.getMonth()] + ' ' + nextMonth.getFullYear();
            }
            if (blockPrevBtn) { blockPrevBtn.disabled = blockCursor.getTime() <= blockMinMonth.getTime(); }
            if (blockNextBtn) {
                var after = new Date(blockCursor.getFullYear(), blockCursor.getMonth() + 2, 1);
                blockNextBtn.disabled = after.getTime() > blockMaxMonth.getTime();
            }
        }

        function showBlockError(msg) {
            if (!blockError) { return; }
            blockError.querySelector('span').textContent = msg;
            blockError.hidden = false;
        }
        function hideBlockError() {
            if (blockError) { blockError.hidden = true; }
        }

        function buildUpcomingItem(ymd) {
            var li = document.createElement('li');
            li.setAttribute('data-date', ymd);

            var span = document.createElement('span');
            span.className = 'block-upcoming-date';
            var icon = document.createElement('i');
            icon.className = 'fa-solid fa-calendar-xmark';
            span.appendChild(icon);
            span.appendChild(document.createTextNode(' ' + blockPretty(ymd)));
            li.appendChild(span);

            var form = document.createElement('form');
            form.method = 'post';
            form.className = 'd-inline';
            [['csrf_token', blockCsrf], ['toggle_block', '1'], ['ground_id', blockGroundId], ['block_date', ymd]].forEach(function (pair) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = pair[0];
                input.value = pair[1];
                form.appendChild(input);
            });
            var btn = document.createElement('button');
            btn.type = 'submit';
            btn.className = 'btn btn-outline btn-sm';
            btn.textContent = 'Unblock';
            btn.setAttribute('aria-label', 'Unblock ' + blockPretty(ymd));
            form.appendChild(btn);
            li.appendChild(form);
            return li;
        }

        function renderUpcoming() {
            if (!blockUpcomingList) { return; }
            var dates = Array.from(blockedSet).sort();
            blockUpcomingList.innerHTML = '';
            dates.forEach(function (d) { blockUpcomingList.appendChild(buildUpcomingItem(d)); });
            if (blockUpcomingCount) { blockUpcomingCount.textContent = dates.length + ' blocked'; }
            if (blockUpcomingEmpty) { blockUpcomingEmpty.hidden = dates.length > 0; }
        }

        function applyDayState(ymd) {
            var isBlocked = blockedSet.has(ymd);
            Array.prototype.forEach.call(blockCal.querySelectorAll('.block-cal-day[data-date="' + ymd + '"]'), function (b) {
                b.classList.toggle('blocked', isBlocked);
                b.setAttribute('aria-pressed', isBlocked ? 'true' : 'false');
                b.title = isBlocked ? 'Blocked — click to unblock' : 'Click to block this day';
                b.classList.remove('is-busy');
            });
        }

        function toggleBlockDate(ymd, btn) {
            if (!btn || btn.classList.contains('is-busy')) { return; }
            if (ymd < blockTodayStr || ymd > blockMaxStr) { return; }

            var willBlock = !blockedSet.has(ymd);
            btn.classList.add('is-busy');
            hideBlockError();

            // Optimistic: flip the day and the list now, roll back if the POST fails.
            if (willBlock) { blockedSet.add(ymd); } else { blockedSet.delete(ymd); }
            applyDayState(ymd);
            renderUpcoming();

            var body = new URLSearchParams();
            body.append('toggle_block', '1');
            body.append('ground_id', blockGroundId);
            body.append('block_date', ymd);
            body.append('csrf_token', blockCsrf);

            fetch(blockAction, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-Requested-With': 'xmlhttprequest',
                    'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
                },
                body: body.toString()
            }).then(function (res) {
                return res.json();
            }).then(function (data) {
                if (!data || data.ok !== true) {
                    throw new Error((data && data.error) || 'Could not save that date.');
                }
                // Server state wins (it validated the date and the uniqueness guard).
                if (data.blocked) { blockedSet.add(data.date); } else { blockedSet.delete(data.date); }
                applyDayState(data.date);
                renderUpcoming();
            }).catch(function (err) {
                if (willBlock) { blockedSet.delete(ymd); } else { blockedSet.add(ymd); }
                applyDayState(ymd);
                renderUpcoming();

                var msg = (err && err.message) ? err.message : 'Could not save that date.';
                showBlockError(msg);
                if (typeof showToast === 'function') {
                    showToast({ message: msg, type: 'error' });
                }
            });
        }

        blockCal.addEventListener('click', function (e) {
            var btn = e.target.closest('.block-cal-day');
            if (!btn || btn.disabled) { return; }
            toggleBlockDate(btn.getAttribute('data-date'), btn);
        });

        if (blockPrevBtn) {
            blockPrevBtn.addEventListener('click', function () {
                if (blockCursor.getTime() <= blockMinMonth.getTime()) { return; }
                blockCursor = new Date(blockCursor.getFullYear(), blockCursor.getMonth() - 1, 1);
                renderCalendars();
            });
        }
        if (blockNextBtn) {
            blockNextBtn.addEventListener('click', function () {
                var after = new Date(blockCursor.getFullYear(), blockCursor.getMonth() + 2, 1);
                if (after.getTime() > blockMaxMonth.getTime()) { return; }
                blockCursor = new Date(blockCursor.getFullYear(), blockCursor.getMonth() + 1, 1);
                renderCalendars();
            });
        }

        renderCalendars();
        renderUpcoming();
        // The calendar is live, so the no-JS date form would only duplicate it.
        if (blockFallback) { blockFallback.hidden = true; }
    }
});
</script>
<?php endif; ?>
