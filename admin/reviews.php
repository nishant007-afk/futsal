<?php
require_once __DIR__ . '/../config/db.php';
require_admin();

// Bulk delete of the ticked rows. Checked before the single-row handler:
// core.js confirms via form.submit(), which drops the clicked button's
// name/value, so `ids[]` is the reliable marker of a bulk action.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['bulk_delete']) || isset($_POST['ids']))) {
    verify_csrf();
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])), fn($v) => $v > 0)));
    if (!$ids) {
        set_flash_error(
            'Select at least one review first.',
            'Tick the checkboxes next to the reviews you want to delete.',
            'Refresh the reviews list and try again.',
            'admin/reviews.php'
        );
    } else {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $conn->prepare('DELETE FROM reviews WHERE id IN (' . $in . ')');
        $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
        if ($stmt->execute()) {
            $deleted = $stmt->affected_rows;
            set_flash('success', 'Deleted ' . $deleted . ' review' . ($deleted === 1 ? '' : 's') . '.');
        } else {
            set_flash_error('Could not delete the selected reviews.', 'Nothing was removed.', 'Refresh the reviews list and try again.', 'admin/reviews.php');
        }
    }
    redirect_self();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_review'])) {
    verify_csrf();
    $id = (int)$_POST['delete_review'];
    $stmt = $conn->prepare('DELETE FROM reviews WHERE id = ?');
    $stmt->bind_param('i', $id);
    if ($stmt->execute() && $stmt->affected_rows > 0) {
        set_flash('success', 'Review deleted successfully.');
    } else {
        set_flash_error('Could not delete review.', 'The review may have already been removed.', 'Refresh to view current reviews.', 'admin/reviews.php');
    }
    redirect_self();
}

$grounds = $conn->query('SELECT id, name FROM grounds ORDER BY name ASC')->fetch_all(MYSQLI_ASSOC);

$f_ground = (int)($_GET['ground'] ?? 0);
$f_rating = (int)($_GET['rating'] ?? 0);
$f_search = trim((string)($_GET['search'] ?? ''));
[$f_from, $f_to, $f_range] = resolve_date_range();

$where = ['1=1'];
$params = [];
$types = '';

if ($f_ground > 0) {
    $where[] = 'r.ground_id = ?';
    $params[] = $f_ground;
    $types .= 'i';
}
if ($f_rating >= 1 && $f_rating <= 5) {
    $where[] = 'r.rating = ?';
    $params[] = $f_rating;
    $types .= 'i';
}
if ($f_search !== '') {
    $where[] = '(u.name LIKE ? OR g.name LIKE ? OR r.comment LIKE ?)';
    $sLike = '%' . $f_search . '%';
    $params[] = $sLike;
    $params[] = $sLike;
    $params[] = $sLike;
    $types .= 'sss';
}

$sql = 'SELECT r.id, r.ground_id, r.user_id, r.rating, r.comment, r.created_at,
               DATE(r.created_at) AS created_date,
               g.name AS ground_name, u.name AS user_name, u.email AS user_email
        FROM reviews r
        JOIN grounds g ON g.id = r.ground_id
        JOIN users u ON u.id = r.user_id
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY r.created_at DESC';

$stmt = $conn->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$reviews = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

if ($f_from !== '' || $f_to !== '') {
    // created_at is a datetime, so filter on the DATE() alias from the SELECT.
    $reviews = filter_rows_by_date($reviews, 'created_date', $f_from, $f_to);
}

$reviewSortKeys = ['court', 'rating', 'date'];
apply_sort($reviews, [
    'court'  => fn($rv) => (string)$rv['ground_name'],
    'rating' => fn($rv) => (int)$rv['rating'],
    'date'   => fn($rv) => (string)$rv['created_at'],
], $reviewSortKeys);

// Export carries the active search/ground/rating/date filters (and the current
// sort), so it exports exactly the list the admin sees (minus pagination).
if (isset($_GET['export'])) {
    $csv = [['Court', 'Player', 'Player Email', 'Rating', 'Comment', 'Date']];
    foreach ($reviews as $rv) {
        $csv[] = [
            $rv['ground_name'],
            $rv['user_name'],
            $rv['user_email'],
            (int)$rv['rating'],
            (string)($rv['comment'] ?? ''),
            $rv['created_at'],
        ];
    }
    export_csv($csv, 'court-reviews.csv');
}

// Stats describe the rows that match the active filters; the labels below
// switch between "all reviews" and "matching reviews" so they never overclaim.
$filtersActive = ($f_ground > 0 || $f_rating > 0 || $f_search !== '' || $f_from !== '' || $f_to !== '');
$totalReviews = count($reviews);
$avgRating = 0;
if ($totalReviews > 0) {
    $sum = array_sum(array_column($reviews, 'rating'));
    $avgRating = round($sum / $totalReviews, 1);
}

$perPage = 10;
$totalPages = max(1, (int)ceil($totalReviews / $perPage));
$page = max(1, (int)($_GET['page'] ?? 1));
if ($page > $totalPages) { $page = $totalPages; }
$pageReviews = array_slice($reviews, ($page - 1) * $perPage, $perPage);

$exportQs = $_GET;
unset($exportQs['page']);
$exportQs['export'] = 1;

$page_title = 'Court reviews & moderation';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
    <div class="title-back-row">
        <a href="<?php echo base_url('admin/dashboard.php'); ?>" class="page-back-arrow" data-back aria-label="Back to dashboard"><i class="fa-solid fa-arrow-left"></i></a>
        <h1 class="page-title">Court reviews &amp; moderation</h1>
        <a href="<?php echo e(base_url('admin/reviews.php?' . http_build_query($exportQs))); ?>" class="btn btn-outline btn-sm btn-export" style="margin-inline-start:auto;" title="Export the filtered list as CSV"><i class="fa-solid fa-file-csv" aria-hidden="true"></i> Export CSV</a>
    </div>
</div>

<div class="stat-grid tight">
    <div class="stat reveal">
        <div class="stat-icon"><i class="fa-solid fa-comments"></i></div>
        <h3><?php echo $filtersActive ? 'Matching reviews' : 'Total reviews'; ?></h3>
        <p class="stat-amount"><?php echo $totalReviews; ?></p>
        <span class="muted"><?php echo $filtersActive ? 'Matching your current filters' : 'Across all courts'; ?></span>
    </div>
    <div class="stat reveal">
        <div class="stat-icon"><i class="fa-solid fa-star" style="color: #f59e0b;"></i></div>
        <h3>Average rating</h3>
        <p class="stat-amount"><?php echo $avgRating > 0 ? $avgRating . ' / 5' : 'N/A'; ?></p>
        <span class="muted"><?php echo $totalReviews > 0 ? ($filtersActive ? 'Average of matching reviews' : 'Verified player reviews') : 'No ratings yet'; ?></span>
    </div>
</div>

<div class="courts-toolbar reveal">
    <form method="get" action="<?php echo base_url('admin/reviews.php'); ?>" class="courts-search">
        <div class="toolbar-flex-main">
            <div class="search-field sf-grow">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="text" name="search" placeholder="Search player, court, or feedback" value="<?php echo e($f_search); ?>" autocomplete="off" aria-label="Search reviews">
            </div>
            <div class="search-field">
                <i class="fa-solid fa-store" aria-hidden="true"></i>
                <select name="ground" aria-label="Filter by ground">
                    <option value="0">All courts</option>
                    <?php foreach ($grounds as $g): ?>
                        <option value="<?php echo (int)$g['id']; ?>" <?php echo $f_ground === (int)$g['id'] ? 'selected' : ''; ?>><?php echo e($g['name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="search-field">
                <i class="fa-solid fa-star" aria-hidden="true"></i>
                <select name="rating" aria-label="Filter by rating">
                    <option value="0">All ratings</option>
                    <?php for ($star = 5; $star >= 1; $star--): ?>
                        <option value="<?php echo $star; ?>" <?php echo $f_rating === $star ? 'selected' : ''; ?>><?php echo $star; ?> Star<?php echo $star > 1 ? 's' : ''; ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-filter"></i> Filter</button>
            <?php if ($f_ground > 0 || $f_rating > 0 || $f_search !== '' || $f_from !== '' || $f_to !== ''): ?>
                <a href="<?php echo base_url('admin/reviews.php'); ?>" class="btn btn-outline btn-sm">Reset</a>
            <?php endif; ?>
        </div>
    </form>
    <?php echo date_range_toolbar(fn($o) => qs_url('admin/reviews.php', $o), $f_from, $f_to, $f_range); ?>
</div>

<?php /* Bulk delete. The row-level Delete buttons submit their own (hidden)
         forms rendered below via the HTML form="" attribute, so no <form> is
         nested inside this bulk form - nesting one would make the parser drop
         the inner form tag and leak that row's action into the bulk submission. */ ?>
<form class="bulk-form" method="post" action="<?php echo base_url('admin/reviews.php'); ?>">
    <?php echo csrf_field(); ?>
    <div class="table-wrap reveal">
        <table class="data-table">
            <thead>
                <tr>
                    <th class="bulk-col"><input type="checkbox" class="bulk-all" aria-label="Select all reviews"></th>
                    <?php echo sort_th('Court', 'court', $reviewSortKeys, fn($o) => qs_url('admin/reviews.php', $o)); ?>
                    <th>Player</th>
                    <?php echo sort_th('Rating', 'rating', $reviewSortKeys, fn($o) => qs_url('admin/reviews.php', $o)); ?>
                    <th>Feedback</th>
                    <?php echo sort_th('Date', 'date', $reviewSortKeys, fn($o) => qs_url('admin/reviews.php', $o)); ?>
                    <th style="text-align:right;">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$pageReviews): ?>
                    <tr>
                        <td colspan="7" class="muted table-empty" style="text-align:center; padding: 24px;">No reviews found matching your filter criteria.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($pageReviews as $rv): ?>
                        <tr>
                            <td class="bulk-col"><input type="checkbox" class="bulk-check" name="ids[]" value="<?php echo (int)$rv['id']; ?>" aria-label="Select review by <?php echo e($rv['user_name']); ?> on <?php echo e($rv['ground_name']); ?>"></td>
                            <td data-label="Court">
                                <strong><a href="<?php echo base_url('pages/ground.php?id=' . (int)$rv['ground_id']); ?>" target="_blank" rel="noopener"><?php echo e($rv['ground_name']); ?></a></strong>
                            </td>
                            <td data-label="Player">
                                <div><?php echo e($rv['user_name']); ?></div>
                                <span class="muted" style="font-size:12px;"><?php echo e($rv['user_email']); ?></span>
                            </td>
                            <td data-label="Rating">
                                <span style="color:#f59e0b; white-space:nowrap;">
                                    <?php for ($s = 1; $s <= 5; $s++): ?>
                                        <i class="fa-<?php echo $s <= (int)$rv['rating'] ? 'solid' : 'regular'; ?> fa-star"></i>
                                    <?php endfor; ?>
                                </span>
                            </td>
                            <td data-label="Feedback" style="max-width:320px;">
                                <?php if (!empty($rv['comment'])): ?>
                                    <span style="font-size:13.5px;"><?php echo e($rv['comment']); ?></span>
                                <?php else: ?>
                                    <span class="muted" style="font-style:italic;">No written comment</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Date">
                                <?php echo date('M j, Y', strtotime($rv['created_at'])); ?>
                            </td>
                            <td data-label="Action" style="text-align:right;">
                                <button type="submit" form="review-del-<?php echo (int)$rv['id']; ?>" class="btn btn-outline btn-sm" title="Delete Review" data-confirm="Are you sure you want to delete this review? This action cannot be undone." data-confirm-title="Delete review" data-confirm-ok="Yes, delete" data-confirm-cancel="Cancel" aria-label="Delete review" style="color:var(--danger); border-color:var(--line);"><i class="fa-solid fa-trash"></i></button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="bulk-bar" hidden>
        <span class="bulk-count">0 selected</span>
        <button type="submit" name="bulk_delete" value="1" class="btn btn-danger" data-confirm="Delete the selected reviews? This cannot be undone." data-confirm-title="Delete reviews" aria-label="Delete selected reviews"><i class="fa-solid fa-trash"></i> Delete selected</button>
    </div>
</form>

<?php /* Per-row delete forms live OUTSIDE the bulk form (see note above); the
         visible buttons above point at them with the form="" attribute. */ ?>
<div hidden>
    <?php foreach ($pageReviews as $rv): ?>
        <form method="post" action="<?php echo base_url('admin/reviews.php'); ?>" id="review-del-<?php echo (int)$rv['id']; ?>">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="delete_review" value="<?php echo (int)$rv['id']; ?>">
        </form>
    <?php endforeach; ?>
</div>

<?php echo pagination_html(fn($p) => qs_url('admin/reviews.php', ['page' => $p]), $page, $totalPages, 'Review pages'); ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
