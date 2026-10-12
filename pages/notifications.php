<?php
require_once __DIR__ . '/../config/db.php';

require_login();

$userId = (int)$_SESSION['user_id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (isset($_POST['mark_read'])) {
        mark_notifications_read($userId);
        set_flash('success', 'All notifications marked as read.');
        redirect('pages/notifications.php');
    }
    if (isset($_POST['delete_all'])) {
        $stmt = $conn->prepare('DELETE FROM notifications WHERE user_id = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        set_flash('success', 'All notifications cleared.');
        redirect('pages/notifications.php');
    }
    if (isset($_POST['delete_notification'])) {
        $nid = (int)$_POST['delete_notification'];
        $stmt = $conn->prepare('DELETE FROM notifications WHERE id = ? AND user_id = ?');
        $stmt->bind_param('ii', $nid, $userId);
        $stmt->execute();
        set_flash('success', 'Notification deleted.');
        redirect('pages/notifications.php');
    }
}

// Counts for all, unread, and read
$countStmt = $conn->prepare('SELECT COUNT(*) AS total, SUM(CASE WHEN is_read = 0 THEN 1 ELSE 0 END) AS unread_count, SUM(CASE WHEN is_read = 1 THEN 1 ELSE 0 END) AS read_count FROM notifications WHERE user_id = ?');
$countStmt->bind_param('i', $userId);
$countStmt->execute();
$counts = $countStmt->get_result()->fetch_assoc();
$totalAll = (int)($counts['total'] ?? 0);
$unreadTotal = (int)($counts['unread_count'] ?? 0);
$readTotal = (int)($counts['read_count'] ?? 0);
$countStmt->close();

$filter = $_GET['filter'] ?? 'all';
if (!in_array($filter, ['all', 'unread', 'read'], true)) {
    $filter = 'all';
}

$totalFiltered = $totalAll;
if ($filter === 'unread') {
    $totalFiltered = $unreadTotal;
} elseif ($filter === 'read') {
    $totalFiltered = $readTotal;
}

// Pagination: 10 notifications per page
$perPage = 10;
$totalPages = max(1, (int)ceil($totalFiltered / $perPage));
$page = max(1, (int)($_GET['page'] ?? 1));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$query = 'SELECT * FROM notifications WHERE user_id = ?';
if ($filter === 'unread') {
    $query .= ' AND is_read = 0';
} elseif ($filter === 'read') {
    $query .= ' AND is_read = 1';
}
$query .= ' ORDER BY created_at DESC LIMIT ? OFFSET ?';

$stmt = $conn->prepare($query);
$stmt->bind_param('iii', $userId, $perPage, $offset);
$stmt->execute();
$pageNotifications = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

$showFrom = $totalFiltered > 0 ? ($page - 1) * $perPage + 1 : 0;
$showTo = min($totalFiltered, $page * $perPage);

function notif_url(array $params = []): string
{
    $current = [
        'filter' => $_GET['filter'] ?? 'all',
        'page' => 1,
    ];
    $merged = array_merge($current, $params);
    $q = [];
    if (!empty($merged['filter']) && $merged['filter'] !== 'all') {
        $q['filter'] = $merged['filter'];
    }
    if (!empty($merged['page']) && (int)$merged['page'] > 1) {
        $q['page'] = (int)$merged['page'];
    }
    return base_url('pages/notifications.php' . ($q ? '?' . http_build_query($q) : ''));
}



// Group current page notifications by recency
$todayStart = strtotime(date('Y-m-d'));
$yesterdayStart = strtotime('-1 day', $todayStart);
$groups = ['today' => [], 'yesterday' => [], 'earlier' => []];
foreach ($pageNotifications as $n) {
    $ts = strtotime((string)$n['created_at']);
    if ($ts >= $todayStart) {
        $groups['today'][] = $n;
    } elseif ($ts >= $yesterdayStart) {
        $groups['yesterday'][] = $n;
    } else {
        $groups['earlier'][] = $n;
    }
}

$page_title = 'Notifications';
require __DIR__ . '/../includes/header.php';
?>

<div class="notif-page-head reveal" style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
    <div class="title-back-row">
        <a href="<?php echo base_url('index.php'); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
        <h1>Notifications</h1>
    </div>
</div>

<div id="notificationsResults">
    <?php if ($totalAll === 0): ?>
        <?php empty_state('fa-regular fa-bell', "You're all caught up", 'When something happens with your bookings, updates land here.', grounds_list_url(), 'Browse courts'); ?>
    <?php else: ?>
        <div class="notif-toolbar reveal" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:16px;">
            <div class="notif-tabs" id="notifFilterTabs" style="margin-top:0; margin-bottom:0;" data-ajax-link="notificationsResults">
                <a href="<?php echo notif_url(['filter' => 'all', 'page' => 1]); ?>" class="notif-tab <?php echo $filter === 'all' ? 'active' : ''; ?>" data-ajax-link="notificationsResults">All (<?php echo $totalAll; ?>)</a>
                <a href="<?php echo notif_url(['filter' => 'unread', 'page' => 1]); ?>" class="notif-tab <?php echo $filter === 'unread' ? 'active' : ''; ?>" data-ajax-link="notificationsResults">Unread <?php echo $unreadTotal > 0 ? '<span class="notif-tab-count">' . $unreadTotal . '</span>' : ''; ?></a>
                <a href="<?php echo notif_url(['filter' => 'read', 'page' => 1]); ?>" class="notif-tab <?php echo $filter === 'read' ? 'active' : ''; ?>" data-ajax-link="notificationsResults">Read (<?php echo $readTotal; ?>)</a>
            </div>
            <div class="notif-actions" style="display:flex; gap:8px; align-items:center; margin-left:auto;">
                <?php if ($unreadTotal > 0): ?>
                    <form method="post" action="" novalidate style="margin:0;">
                        <?php echo csrf_field(); ?>
                        <button type="submit" name="mark_read" value="1" class="btn btn-outline btn-sm"><i class="fa-solid fa-check-double"></i> Mark all read</button>
                    </form>
                <?php endif; ?>
                <form method="post" action="" novalidate style="margin:0;">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="delete_all" value="1">
                    <button type="submit" class="btn btn-danger btn-sm" data-confirm="Delete all notifications?" data-confirm-title="Clear notifications"><i class="fa-solid fa-trash-can"></i> Clear all</button>
                </form>
            </div>
        </div>

        <?php if ($totalFiltered === 0): ?>
            <?php if ($filter === 'unread'): ?>
                <?php empty_state('fa-regular fa-circle-check', 'No unread notifications', 'You have caught up with all your updates.', notif_url(['filter' => 'all', 'page' => 1]), 'View all notifications'); ?>
            <?php else: ?>
                <?php empty_state('fa-regular fa-bell', 'No read notifications', 'Notifications you have already viewed will appear here.', notif_url(['filter' => 'all', 'page' => 1]), 'View all notifications'); ?>
            <?php endif; ?>
        <?php else: ?>
            <div class="notif-list reveal" id="notifListContainer">
                <?php foreach ($groups as $groupKey => $groupItems): ?>
                    <?php if (!$groupItems) continue; ?>
                    <div class="notif-group" data-group="<?php echo $groupKey; ?>">
                        <div class="notif-group-head">
                            <?php echo $groupKey === 'today' ? 'Today' : ($groupKey === 'yesterday' ? 'Yesterday' : 'Earlier'); ?>
                        </div>
                        <?php foreach ($groupItems as $n): ?>
                            <?php
                            $targetUrl = !empty($n['link']) ? base_url('pages/notification_details.php?id=' . (int)$n['id']) : base_url('pages/notification_details.php?id=' . (int)$n['id'] . '&view=1');
                            $shortTitle = (mb_strlen($n['title']) > 50) ? (mb_substr($n['title'], 0, 47) . '…') : $n['title'];
                            ?>
                            <div class="notif-item <?php echo $n['is_read'] ? '' : 'notif-unread'; ?>" data-status="<?php echo $n['is_read'] ? 'read' : 'unread'; ?>">
                                <div class="notif-thumb c-<?php echo notification_icon_color($n['icon']); ?>">
                                    <i class="fa-solid <?php echo e($n['icon']); ?>"></i>
                                </div>
                                <a href="<?php echo $targetUrl; ?>" class="notif-main-link" aria-label="View <?php echo e($shortTitle); ?>">
                                    <div class="notif-body">
                                        <div class="notif-head-line">
                                            <h3 class="notif-title-text"><?php echo e(str_replace('&middot;', '·', $n['title'])); ?></h3>
                                            <?php if (!$n['is_read']): ?>
                                                <span class="notif-badge unread">New</span>
                                            <?php endif; ?>
                                        </div>

                                        <?php if ($n['body'] !== ''): ?>
                                            <div class="notif-desc"><?php echo e(str_replace('&middot;', '·', $n['body'])); ?></div>
                                        <?php endif; ?>
                                    </div>
                                </a>
                                <div class="notif-side-group">
                                    <span class="notif-date-meta"><?php echo e(notification_time($n['created_at'])); ?></span>
                                    <form method="post" action="" class="d-inline" novalidate>
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="delete_notification" value="<?php echo (int)$n['id']; ?>">
                                        <button type="submit" class="notif-del-btn" data-confirm="Delete &ldquo;<?php echo e($shortTitle); ?>&rdquo;?" data-confirm-title="Delete notification" title="Delete notification" aria-label="Delete notification"><i class="fa-solid fa-trash-can"></i></button>
                                    </form>
                                    <a href="<?php echo $targetUrl; ?>" class="notif-arrow-link" aria-label="View notification"><i class="fa-solid fa-chevron-right"></i></a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <p class="mb-page-info">Showing <?php echo $showFrom; ?>&ndash;<?php echo $showTo; ?> of <?php echo $totalFiltered; ?> notification<?php echo $totalFiltered === 1 ? '' : 's'; ?></p>

            <?php if ($totalPages > 1): ?>
                <nav class="pagination" aria-label="Notifications pages" data-ajax-link="notificationsResults">
                    <?php if ($page > 1): ?>
                        <a class="page-link" href="<?php echo notif_url(['page' => $page - 1]); ?>" aria-label="Previous page"><i class="fa-solid fa-chevron-left"></i></a>
                    <?php endif; ?>
                    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                        <a class="page-link <?php echo $i === $page ? 'active' : ''; ?>" href="<?php echo notif_url(['page' => $i]); ?>"><?php echo $i; ?></a>
                    <?php endfor; ?>
                    <?php if ($page < $totalPages): ?>
                        <a class="page-link" href="<?php echo notif_url(['page' => $page + 1]); ?>" aria-label="Next page"><i class="fa-solid fa-chevron-right"></i></a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
