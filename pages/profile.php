<?php
require_once __DIR__ . '/../config/db.php';

require_login();

$user = current_user();
$errors = [];
$uid = (int)$_SESSION['user_id'];
$userRole = $user['role'] ?? 'user';
$today = date('Y-m-d');

$backUrl = '/';
if ($userRole === 'admin') {
    $backUrl = 'admin/dashboard';
} elseif ($userRole === 'manager') {
    $backUrl = 'manager/dashboard';
}

$maxBytes = 2 * 1024 * 1024;
$avatarDir = __DIR__ . '/../uploads/avatars/';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'upload_avatar') {
    verify_csrf();
    if (rate_limit_exceeded('avatar:' . $_SESSION['user_id'], 5, 3600)) {
        set_flash_error(
            'Upload limit reached.',
            'You\'ve uploaded too many photos in the last hour.',
            'Wait a while and try again.',
            'profile'
        );
        redirect('profile');
    }
    if (!isset($_FILES['avatar']) || $_FILES['avatar']['error'] === UPLOAD_ERR_NO_FILE) {
        $errors['avatar'] = 'Choose a photo to upload first.';
    } elseif ($_FILES['avatar']['error'] !== UPLOAD_ERR_OK) {
        $errors['avatar'] = 'The upload failed. Please try again.';
    } else {
        $file = $_FILES['avatar'];
        $size = $file['size'];
        $tmp = $file['tmp_name'];
        $detected = getimagesize($tmp);
        $allowed = ['image/jpeg' => true, 'image/png' => true, 'image/webp' => true, 'image/gif' => true];
        if (!$detected || !isset($allowed[$detected['mime']])) {
            $errors['avatar'] = 'That file isn\'t a supported image. Use JPG, PNG, WebP or GIF.';
        } elseif (($detected[0] * $detected[1]) > 16000000 || $detected[0] > 6000 || $detected[1] > 6000) {
            $errors['avatar'] = 'Those image dimensions are too large. Use a smaller photo.';
        } elseif ($size > $maxBytes) {
            $errors['avatar'] = 'That photo is too big. It must be 2MB or smaller.';
        } else {
            $filename = 'user_' . (int)$_SESSION['user_id'] . '_' . bin2hex(random_bytes(8)) . '.webp';
            $dest = $avatarDir . $filename;
            if (convert_image_to_webp($tmp, $dest, 85, 512)) {
                if (!empty($user['avatar'])) {
                    $old = $avatarDir . basename($user['avatar']);
                    if (is_file($old)) unlink($old);
                }
                $stmt = $conn->prepare('UPDATE users SET avatar = ? WHERE id = ?');
                $stmt->bind_param('si', $filename, $_SESSION['user_id']);
                if ($stmt->execute()) { set_flash('success', 'Profile photo updated.'); redirect('profile'); }
                else { unlink($dest); $errors['avatar'] = 'Could not save the photo.'; }
            } else { $errors['avatar'] = 'Could not save the upload.'; }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'remove_avatar') {
    verify_csrf();
    if (!empty($user['avatar'])) {
        $old = $avatarDir . basename($user['avatar']);
        if (is_file($old)) unlink($old);
        $stmt = $conn->prepare('UPDATE users SET avatar = ? WHERE id = ?');
        $empty = '';
        $stmt->bind_param('si', $empty, $_SESSION['user_id']);
        if ($stmt->execute()) { set_flash('success', 'Profile photo removed.'); redirect('profile'); }
    }
    redirect('profile');
}

// Role-tailored data fetching
if ($userRole === 'manager') {
    $stmt = $conn->prepare('SELECT COUNT(*) c FROM grounds WHERE manager_id = ?');
    $stmt->bind_param('i', $uid);
    $stmt->execute();
    $groundCount = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0);
    $stmt->close();

    $stmt = $conn->prepare("SELECT COUNT(*) c FROM bookings b JOIN grounds g ON g.id = b.ground_id WHERE g.manager_id = ? AND b.booking_date = ? AND b.status != 'cancelled'");
    $stmt->bind_param('is', $uid, $today);
    $stmt->execute();
    $todayBookings = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0);
    $stmt->close();

    $mgrSub = subscription_status($uid);
} elseif ($userRole === 'admin') {
    $platformGrounds = (int)($conn->query('SELECT COUNT(*) c FROM grounds')->fetch_assoc()['c'] ?? 0);
    $platformManagers = (int)($conn->query('SELECT COUNT(*) c FROM users WHERE role = "manager"')->fetch_assoc()['c'] ?? 0);

    $stmt = $conn->prepare("SELECT COUNT(*) c FROM bookings WHERE booking_date = ? AND status != 'cancelled'");
    $stmt->bind_param('s', $today);
    $stmt->execute();
    $todayPlatform = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0);
    $stmt->close();
} else {
    $statStmt = $conn->prepare("SELECT COUNT(*) c FROM bookings WHERE user_id = ? AND status != 'cancelled'");
    $statStmt->bind_param('i', $uid);
    $statStmt->execute();
    $totalBookings = (int)$statStmt->get_result()->fetch_assoc()['c'];
    $statStmt->close();

    $statStmt = $conn->prepare("SELECT COUNT(*) c FROM bookings WHERE user_id = ? AND status != 'cancelled' AND booking_date >= CURDATE()");
    $statStmt->bind_param('i', $uid);
    $statStmt->execute();
    $upcomingBookings = (int)$statStmt->get_result()->fetch_assoc()['c'];
    $statStmt->close();

    $statStmt = $conn->prepare("SELECT COUNT(*) c FROM favorites WHERE user_id = ?");
    $statStmt->bind_param('i', $uid);
    $statStmt->execute();
    $favoriteCount = (int)$statStmt->get_result()->fetch_assoc()['c'];
    $statStmt->close();

    $upStmt = $conn->prepare(
        'SELECT b.id, b.booking_date, b.start_time, b.end_time, b.status, g.name AS ground_name, g.location
         FROM bookings b JOIN grounds g ON g.id = b.ground_id
         WHERE b.user_id = ? AND b.booking_date >= ? AND b.status != \'cancelled\'
         ORDER BY b.booking_date ASC, b.start_time ASC LIMIT 18'
    );
    $upStmt->bind_param('is', $_SESSION['user_id'], $today);
    $upStmt->execute();
    $upcoming = $upStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $upStmt->close();

    $pastStmt = $conn->prepare(
        'SELECT b.id, b.booking_date, b.start_time, b.end_time, b.status, g.name AS ground_name, g.location
         FROM bookings b JOIN grounds g ON g.id = b.ground_id
         WHERE b.user_id = ? AND b.booking_date < ? AND b.status != \'cancelled\'
         ORDER BY b.booking_date DESC, b.start_time DESC LIMIT 18'
    );
    $pastStmt->bind_param('is', $_SESSION['user_id'], $today);
    $pastStmt->execute();
    $past = $pastStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $pastStmt->close();
}

$page_title = 'Profile';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head reveal">
    <div class="title-back-row">
        <a href="<?php echo base_url($backUrl); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
        <h1 class="page-title">Profile</h1>
    </div>
</div>

<div class="pfl">
    <!-- Header card -->
    <div class="pfl-card pfl-header">
        <div class="pfl-avatar-wrap">
            <label for="avatar" class="pfl-avatar" aria-label="Change profile photo">
                <?php if (!empty($user['avatar'])): ?>
                    <img src="<?php echo base_url('uploads/avatars/' . rawurlencode($user['avatar'])); ?>" alt="<?php echo e($user['name']); ?>" loading="lazy" decoding="async">
                <?php else: ?>
                    <span class="pfl-avatar-letter"><?php echo e(strtoupper(substr($user['name'], 0, 1))); ?></span>
                <?php endif; ?>
                <span class="pfl-avatar-edit"><i class="fa-solid fa-camera"></i></span>
            </label>
            <?php if (!empty($user['avatar'])): ?>
                <button type="submit" form="removeAvatarForm" class="pfl-avatar-remove"
                        data-confirm="Remove your profile photo?" data-confirm-title="Remove photo"
                        data-confirm-ok="Yes, remove"><i class="fa-solid fa-trash-can"></i> Remove photo</button>
            <?php endif; ?>
        </div>
        <h2 class="pfl-name"><?php echo e($user['name']); ?></h2>
        <p class="pfl-meta"><?php echo e($user['email']); ?></p>
        <?php
        $roleLabel = 'Player';
        if ($userRole === 'manager') {
            $roleLabel = 'Venue partner';
        } elseif ($userRole === 'admin') {
            $roleLabel = 'Platform administrator';
        }
        ?>
        <span class="pfl-role-badge"><?php echo e($roleLabel); ?></span>

        <div class="pfl-stats">
            <?php if ($userRole === 'manager'): ?>
                <div class="pfl-stat">
                    <span class="pfl-stat-num"><?php echo (int)$groundCount; ?></span>
                    <span class="pfl-stat-label">Courts</span>
                </div>
                <div class="pfl-stat-divider"></div>
                <div class="pfl-stat">
                    <span class="pfl-stat-num"><?php echo (int)$todayBookings; ?></span>
                    <span class="pfl-stat-label">Today</span>
                </div>
                <div class="pfl-stat-divider"></div>
                <div class="pfl-stat">
                    <span class="pfl-stat-num" style="font-size:15px; font-weight:600; color:<?php echo $mgrSub['active'] ? 'var(--brand-700)' : 'var(--warn)'; ?>;"><?php echo e($mgrSub['label']); ?></span>
                    <span class="pfl-stat-label">Subscription</span>
                </div>
            <?php elseif ($userRole === 'admin'): ?>
                <div class="pfl-stat">
                    <span class="pfl-stat-num"><?php echo (int)$platformGrounds; ?></span>
                    <span class="pfl-stat-label">Courts</span>
                </div>
                <div class="pfl-stat-divider"></div>
                <div class="pfl-stat">
                    <span class="pfl-stat-num"><?php echo (int)$platformManagers; ?></span>
                    <span class="pfl-stat-label">Managers</span>
                </div>
                <div class="pfl-stat-divider"></div>
                <div class="pfl-stat">
                    <span class="pfl-stat-num"><?php echo (int)$todayPlatform; ?></span>
                    <span class="pfl-stat-label">Matches today</span>
                </div>
            <?php else: ?>
                <div class="pfl-stat">
                    <span class="pfl-stat-num"><?php echo (int)$totalBookings; ?></span>
                    <span class="pfl-stat-label">Bookings</span>
                </div>
                <div class="pfl-stat-divider"></div>
                <div class="pfl-stat">
                    <span class="pfl-stat-num"><?php echo (int)$upcomingBookings; ?></span>
                    <span class="pfl-stat-label">Upcoming</span>
                </div>
                <div class="pfl-stat-divider"></div>
                <div class="pfl-stat">
                    <span class="pfl-stat-num"><?php echo (int)$favoriteCount; ?></span>
                    <span class="pfl-stat-label">Saved</span>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <form method="post" action="" enctype="multipart/form-data" class="sr-only" id="avatarForm" novalidate>
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="upload_avatar">
        <input type="file" id="avatar" name="avatar" accept="image/jpeg,image/png,image/webp,image/gif">
    </form>

    <?php if (!empty($user['avatar'])): ?>
    <form method="post" action="" class="sr-only" id="removeAvatarForm" novalidate>
        <?php echo csrf_field(); ?>
        <input type="hidden" name="action" value="remove_avatar">
    </form>
    <?php endif; ?>

    <!-- Quick links -->
    <div class="pfl-card pfl-links">
        <a href="<?php echo base_url('settings/account'); ?>" class="pfl-link">
            <span class="pfl-link-icon"><i class="fa-solid fa-user-pen"></i></span>
            <span class="pfl-link-text">Edit profile</span>
            <i class="fa-solid fa-chevron-right pfl-link-chevr"></i>
        </a>
        <?php if ($userRole === 'manager'): ?>
            <a href="<?php echo base_url('manager/grounds'); ?>" class="pfl-link">
                <span class="pfl-link-icon"><i class="fa-solid fa-store"></i></span>
                <span class="pfl-link-text">My courts</span>
                <i class="fa-solid fa-chevron-right pfl-link-chevr"></i>
            </a>
            <a href="<?php echo base_url('manager/bookings'); ?>" class="pfl-link">
                <span class="pfl-link-icon"><i class="fa-solid fa-list-check"></i></span>
                <span class="pfl-link-text">Bookings console</span>
                <i class="fa-solid fa-chevron-right pfl-link-chevr"></i>
            </a>
            <a href="<?php echo base_url('manager/subscription'); ?>" class="pfl-link">
                <span class="pfl-link-icon"><i class="fa-solid fa-credit-card"></i></span>
                <span class="pfl-link-text">Subscription &amp; billing</span>
                <i class="fa-solid fa-chevron-right pfl-link-chevr"></i>
            </a>
        <?php elseif ($userRole === 'admin'): ?>
            <a href="<?php echo base_url('admin/dashboard'); ?>" class="pfl-link">
                <span class="pfl-link-icon"><i class="fa-solid fa-chart-line"></i></span>
                <span class="pfl-link-text">Admin dashboard</span>
                <i class="fa-solid fa-chevron-right pfl-link-chevr"></i>
            </a>
            <a href="<?php echo base_url('admin/grounds'); ?>" class="pfl-link">
                <span class="pfl-link-icon"><i class="fa-solid fa-store"></i></span>
                <span class="pfl-link-text">Platform courts</span>
                <i class="fa-solid fa-chevron-right pfl-link-chevr"></i>
            </a>
            <a href="<?php echo base_url('admin/settlements'); ?>" class="pfl-link">
                <span class="pfl-link-icon"><i class="fa-solid fa-hand-holding-dollar"></i></span>
                <span class="pfl-link-text">Billing &amp; settlements</span>
                <i class="fa-solid fa-chevron-right pfl-link-chevr"></i>
            </a>
        <?php else: ?>
            <a href="<?php echo base_url('my-bookings'); ?>" class="pfl-link">
                <span class="pfl-link-icon"><i class="fa-solid fa-calendar-check"></i></span>
                <span class="pfl-link-text">My bookings</span>
                <i class="fa-solid fa-chevron-right pfl-link-chevr"></i>
            </a>
            <a href="<?php echo base_url('favorites'); ?>" class="pfl-link">
                <span class="pfl-link-icon"><i class="fa-solid fa-heart"></i></span>
                <span class="pfl-link-text">Saved courts</span>
                <i class="fa-solid fa-chevron-right pfl-link-chevr"></i>
            </a>
        <?php endif; ?>
        <a href="<?php echo base_url('settings'); ?>" class="pfl-link">
            <span class="pfl-link-icon"><i class="fa-solid fa-gear"></i></span>
            <span class="pfl-link-text">Settings</span>
            <i class="fa-solid fa-chevron-right pfl-link-chevr"></i>
        </a>
    </div>

    <!-- Role-specific lower card -->
    <?php if ($userRole === 'manager'): ?>
        <div class="pfl-card pfl-role-panel">
            <div class="pfl-panel-head">
                <h3>Venue overview</h3>
                <a href="<?php echo base_url('manager/dashboard'); ?>" class="btn btn-outline btn-sm">Manager dashboard <i class="fa-solid fa-arrow-right"></i></a>
            </div>
            <p class="muted text-sm" style="margin:0 0 16px;">Manage your venue listings, schedules, walk-ins, and direct player settlements.</p>
            <div class="pfl-mini-actions">
                <a href="<?php echo base_url('manager/walkin'); ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i> Walk-in booking</a>
                <a href="<?php echo base_url('manager/grounds?add=1'); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-store"></i> Add court</a>
            </div>
        </div>
    <?php elseif ($userRole === 'admin'): ?>
        <div class="pfl-card pfl-role-panel">
            <div class="pfl-panel-head">
                <h3>Platform administration</h3>
                <a href="<?php echo base_url('admin/dashboard'); ?>" class="btn btn-outline btn-sm">Admin console <i class="fa-solid fa-arrow-right"></i></a>
            </div>
            <p class="muted text-sm" style="margin:0 0 16px;">Full platform privileges: verify venues, reconcile manager fees, and publish system broadcasts.</p>
            <div class="pfl-mini-actions">
                <a href="<?php echo base_url('admin/announce'); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-bullhorn"></i> New broadcast</a>
                <a href="<?php echo base_url('admin/settlements'); ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-hand-holding-dollar"></i> Review settlements</a>
            </div>
        </div>
    <?php else: ?>
        <!-- Booking history for players -->
        <div class="pfl-card">
            <div class="pfl-tabs" role="tablist" aria-label="Booking history">
                <button type="button" class="pfl-tab active" data-tab="upcoming" role="tab" aria-selected="true" aria-controls="pane-upcoming">
                    Upcoming
                </button>
                <button type="button" class="pfl-tab" data-tab="past" role="tab" aria-selected="false" aria-controls="pane-past">
                    Past
                </button>
            </div>

            <div class="pfl-tab-pane active" id="pane-upcoming" role="tabpanel">
                <?php if (!empty($upcoming)): ?>
                    <div class="pfl-booking-list">
                        <?php foreach ($upcoming as $b): ?>
                            <a href="<?php echo base_url('booking/' . (int)$b['id']); ?>" class="pfl-booking-item">
                                <div class="pfl-booking-date">
                                    <span class="pfl-booking-day"><?php echo (int)date('d', strtotime($b['booking_date'])); ?></span>
                                    <span class="pfl-booking-month"><?php echo e(date('M', strtotime($b['booking_date']))); ?></span>
                                </div>
                                <div class="pfl-booking-info">
                                    <span class="pfl-booking-name"><?php echo e($b['ground_name']); ?></span>
                                    <span class="pfl-booking-time"><?php echo e(substr($b['start_time'], 0, 5) . ' - ' . substr($b['end_time'], 0, 5)); ?></span>
                                </div>
                                <i class="fa-solid fa-chevron-right pfl-booking-chevr"></i>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="pfl-empty">
                        <i class="fa-regular fa-calendar-xmark"></i>
                        <p>No upcoming bookings</p>
                        <a href="<?php echo base_url('courts'); ?>" class="btn btn-primary btn-sm">Find a court</a>
                    </div>
                <?php endif; ?>
            </div>

            <div class="pfl-tab-pane" id="pane-past" role="tabpanel">
                <?php if (!empty($past)): ?>
                    <div class="pfl-booking-list">
                        <?php foreach ($past as $b): ?>
                            <a href="<?php echo base_url('booking/' . (int)$b['id']); ?>" class="pfl-booking-item">
                                <div class="pfl-booking-date">
                                    <span class="pfl-booking-day"><?php echo (int)date('d', strtotime($b['booking_date'])); ?></span>
                                    <span class="pfl-booking-month"><?php echo e(date('M', strtotime($b['booking_date']))); ?></span>
                                </div>
                                <div class="pfl-booking-info">
                                    <span class="pfl-booking-name"><?php echo e($b['ground_name']); ?></span>
                                    <span class="pfl-booking-time"><?php echo e(substr($b['start_time'], 0, 5) . ' - ' . substr($b['end_time'], 0, 5)); ?></span>
                                </div>
                                <i class="fa-solid fa-chevron-right pfl-booking-chevr"></i>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="pfl-empty">
                        <i class="fa-regular fa-clock"></i>
                        <p>No past bookings yet</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
document.querySelectorAll('.pfl-tab').forEach(function(btn){
    btn.addEventListener('click', function(){
        document.querySelectorAll('.pfl-tab').forEach(function(t){
            t.classList.remove('active');
            t.setAttribute('aria-selected', 'false');
        });
        document.querySelectorAll('.pfl-tab-pane').forEach(function(p){ p.classList.remove('active'); });
        btn.classList.add('active');
        btn.setAttribute('aria-selected', 'true');
        var pane = document.getElementById('pane-' + btn.dataset.tab);
        if (pane) { pane.classList.add('active'); }
    });
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
