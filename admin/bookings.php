<?php
require_once __DIR__ . '/../config/db.php';
require_admin();

/**
 * Cancel one booking as the platform: notify the player, refund the advance and
 * free the waitlist slot. Shared by the single-row Cancel button and the bulk
 * cancel handler below so both paths behave identically.
 *
 * Returns 'cancelled' | 'started' | 'failed'.
 */
function ab_cancel_booking(mysqli $conn, int $id): string
{
    $stmt = $conn->prepare('SELECT user_id, ground_id, booking_date, start_time, promo_id, amount_paid FROM bookings WHERE id = ? AND status != "cancelled"');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $cancelTarget = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$cancelTarget) {
        return 'failed';
    }

    // Do not cancel games that already started.
    if (strtotime($cancelTarget['booking_date'] . ' ' . $cancelTarget['start_time']) < time()) {
        return 'started';
    }

    $cancelled = cancel_booking_with_refund(
        $id,
        (float)($cancelTarget['amount_paid'] ?? 0),
        'Cancelled by platform',
        static function () use ($conn, $id, $cancelTarget): bool {
            $update = $conn->prepare('UPDATE bookings SET status = "cancelled" WHERE id = ? AND status != "cancelled"');
            if (!$update) {
                return false;
            }
            $update->bind_param('i', $id);
            $ok = $update->execute() && $update->affected_rows > 0;
            $update->close();
            if (!$ok) {
                return false;
            }
            if ((int)($cancelTarget['promo_id'] ?? 0) > 0 && !decrement_promo_usage((int)$cancelTarget['promo_id'])) {
                return false;
            }
            return true;
        }
    );
    if ($cancelled) {
        notify_user((int)$cancelTarget['user_id'], 'Booking cancelled', 'Your booking was cancelled by the platform. Any advance will be refunded.', 'fa-circle-xmark', 'booking/' . $id);
        notify_waitlist_freed((int)$cancelTarget['ground_id'], $cancelTarget['booking_date'], $cancelTarget['start_time']);
        return 'cancelled';
    }
    return 'failed';
}

// Bulk cancel of the ticked rows. Checked BEFORE the single-row handler:
// core.js confirms via form.submit(), which drops the clicked button's
// name/value, so `ids[]` is the reliable marker of a bulk action.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['bulk_cancel']) || isset($_POST['ids']))) {
    verify_csrf();
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])), fn($v) => $v > 0)));
    if (!$ids) {
        set_flash_error(
            'Select at least one booking first.',
            'Tick the checkboxes next to the bookings you want to cancel.',
            'Refresh the bookings list to see the current status.',
            'admin/bookings'
        );
    } else {
        $cancelled = 0;
        $skipped = 0;
        foreach ($ids as $bulkId) {
            if (ab_cancel_booking($conn, $bulkId) === 'cancelled') {
                $cancelled++;
            } else {
                $skipped++;
            }
        }
        $bulkMsg = 'Cancelled ' . $cancelled . ' booking' . ($cancelled === 1 ? '' : 's') . '.';
        if ($skipped > 0) {
            $bulkMsg .= ' Skipped ' . $skipped . ' (already cancelled or already started).';
        }
        set_flash('success', $bulkMsg);
    }
    redirect_self();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_booking'])) {
    verify_csrf();
    $id = (int)$_POST['cancel_booking'];
    $singleResult = ab_cancel_booking($conn, $id);
    if ($singleResult === 'cancelled') {
        set_flash('success', 'Booking cancelled.');
    } elseif ($singleResult === 'started') {
        set_flash('info', 'That game already started, so it cannot be cancelled.');
    } else {
        set_flash_error(
            'This booking could not be cancelled.',
            'It may already be cancelled, so there was nothing left to cancel.',
            'Refresh the bookings list to see the current status.',
            'admin/bookings'
        );
    }
    redirect_self();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_booking'])) {
    redirect('admin/walkin');
}

// Whether the platform has any bookings at all (used only for the first-run
// empty state, independent of the toolbar filters below).
$hasAnyBookings = (int)($conn->query('SELECT COUNT(*) AS c FROM bookings')->fetch_assoc()['c'] ?? 0) > 0;

// Toolbar filters (same names/UX as the user-facing My Bookings + manager views)
$f_search = trim($_GET['search'] ?? '');
if (mb_strlen($f_search) > 60) { $f_search = mb_substr($f_search, 0, 60); }
$f_status = trim($_GET['status'] ?? '');
if (!in_array($f_status, ['', 'confirmed', 'pending', 'cancelled'], true)) { $f_status = ''; }
$f_payment = trim($_GET['payment'] ?? '');
if (!in_array($f_payment, ['', 'unpaid', 'partial', 'paid'], true)) { $f_payment = ''; }
[$f_from, $f_to, $f_range] = resolve_date_range();

// Filter, count, sort and page in SQL instead of loading every booking.
$abWhere = ['1=1'];
$abParams = [];
$abTypes = '';
if ($f_search !== '') {
    $like = '%' . $f_search . '%';
    $abWhere[] = '(g.name LIKE ? OR m.name LIKE ? OR u.name LIKE ? OR u.email LIKE ? OR b.booking_ref LIKE ?)';
    for ($i = 0; $i < 5; $i++) { $abParams[] = $like; }
    $abTypes .= 'sssss';
}
if ($f_status !== '') { $abWhere[] = 'b.status = ?'; $abParams[] = $f_status; $abTypes .= 's'; }
if ($f_payment !== '') { $abWhere[] = 'b.payment_status = ?'; $abParams[] = $f_payment; $abTypes .= 's'; }
if ($f_from !== '') { $abWhere[] = 'b.booking_date >= ?'; $abParams[] = $f_from; $abTypes .= 's'; }
if ($f_to !== '') { $abWhere[] = 'b.booking_date <= ?'; $abParams[] = $f_to; $abTypes .= 's'; }

$abFrom = ' FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     JOIN users u ON u.id = b.user_id
     LEFT JOIN users m ON m.id = g.manager_id';
$abWhereSql = implode(' AND ', $abWhere);

$abCount = function (string $extra = '') use ($conn, $abFrom, $abWhereSql, $abTypes, $abParams): int {
    $stmt = $conn->prepare('SELECT COUNT(*) AS c' . $abFrom . ' WHERE ' . $abWhereSql . $extra);
    if (!$stmt) { return 0; }
    if ($abTypes !== '') { $stmt->bind_param($abTypes, ...$abParams); }
    $stmt->execute();
    $count = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0);
    $stmt->close();
    return $count;
};

$allCount = $abCount();
$upcomingCount = $abCount(" AND b.booking_date >= CURDATE() AND b.status != 'cancelled'");
$unpaidCount = $abCount(" AND b.payment_status IN ('unpaid','partial') AND b.status != 'cancelled'");
$pastCount = $abCount(' AND (b.booking_date < CURDATE() OR b.status = "cancelled")');

$view = $_GET['view'] ?? 'all';
if (!in_array($view, ['all', 'upcoming', 'unpaid', 'past'], true)) { $view = 'all'; }
$viewWhere = '';
if ($view === 'upcoming') {
    $viewWhere = " AND b.booking_date >= CURDATE() AND b.status != 'cancelled'";
} elseif ($view === 'unpaid') {
    $viewWhere = " AND b.payment_status IN ('unpaid','partial') AND b.status != 'cancelled'";
} elseif ($view === 'past') {
    $viewWhere = ' AND (b.booking_date < CURDATE() OR b.status = "cancelled")';
}
$totalRows = $abCount($viewWhere);

$sortKeys = ['date', 'player', 'court', 'total'];
[$f_sort, $f_sort_dir] = current_sort($sortKeys);
$sortMap = [
    'date'   => 'b.booking_date',
    'player' => 'u.name',
    'court'  => 'g.name',
    'total'  => 'b.total_price',
];
if ($f_sort !== '' && isset($sortMap[$f_sort])) {
    $orderSql = ' ORDER BY ' . $sortMap[$f_sort] . ($f_sort_dir === 'desc' ? ' DESC' : ' ASC');
} else {
    $orderSql = " ORDER BY (b.booking_date >= CURDATE() AND b.status != 'cancelled') DESC,
        CASE WHEN b.booking_date >= CURDATE() AND b.status != 'cancelled' THEN b.booking_date END ASC,
        CASE WHEN b.booking_date >= CURDATE() AND b.status != 'cancelled' THEN b.start_time END ASC,
        b.booking_date DESC, b.start_time DESC";
}

$abSelect = 'SELECT b.id, b.booking_ref, b.booking_date, b.start_time, b.end_time, b.total_price, b.discount, b.status,
            b.payment_status, b.amount_paid, b.payment_method, b.transaction_ref, b.claimed_amount, b.created_at,
            g.name AS ground_name, g.location, u.name AS user_name, u.email AS user_email,
            m.name AS manager_name' . $abFrom;

$perPage = 10;
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = max(1, (int)($_GET['page'] ?? 1));
if ($page > $totalPages) { $page = $totalPages; }
$offset = ($page - 1) * $perPage;

$abStmt = $conn->prepare($abSelect . ' WHERE ' . $abWhereSql . $viewWhere . $orderSql . ' LIMIT ? OFFSET ?');
$abBindTypes = $abTypes . 'ii';
$abBindParams = array_merge($abParams, [$perPage, $offset]);
$abStmt->bind_param($abBindTypes, ...$abBindParams);
$abStmt->execute();
$bookings = $abStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$abStmt->close();

// Exports carry the active search/status/payment/date/sort/tab so a filtered
// list exports exactly what is on screen (page aside - exports are complete).
$exportQsBase = $_GET;
unset($exportQsBase['export'], $exportQsBase['export_excel'], $exportQsBase['page']);
$exportQs = $exportQsBase ? http_build_query($exportQsBase) . '&' : '';

if (isset($_GET['export']) || isset($_GET['export_excel'])) {
    $abExportStmt = $conn->prepare($abSelect . ' WHERE ' . $abWhereSql . $viewWhere . $orderSql);
    if ($abTypes !== '') { $abExportStmt->bind_param($abTypes, ...$abParams); }
    $abExportStmt->execute();
    $abExportRows = $abExportStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $abExportStmt->close();
    $csv = [['Reference', 'Court', 'Manager', 'Customer', 'Customer Email', 'Date', 'Start', 'End', 'Total (Rs)', 'Status', 'Payment', 'Method', 'Paid (Rs)', 'Booked At']];
    foreach ($abExportRows as $b) {
        $csv[] = [
            $b['booking_ref'] ?? '',
            $b['ground_name'],
            $b['manager_name'] ?? '',
            $b['user_name'],
            $b['user_email'],
            $b['booking_date'],
            substr($b['start_time'], 0, 5),
            substr($b['end_time'], 0, 5),
            number_format((float)$b['total_price'], 2),
            $b['status'],
            $b['payment_status'],
            $b['payment_method'] ?? '',
            number_format((float)$b['amount_paid'], 2),
            $b['created_at'],
        ];
    }
    if (isset($_GET['export_excel'])) {
        export_excel($csv, 'all-bookings.xlsx');
    }
    export_csv($csv, 'all-bookings.csv');
}

function ab_url(array $over = []): string
{
    $q = $_GET;
    if (isset($over['view']) || isset($over['status']) || isset($over['payment']) || isset($over['q']) || isset($over['search'])) {
        unset($q['page']);
    }
    $q = array_merge($q, $over);
    foreach ($q as $k => $v) {
        if ($v === '' || $v === null) { unset($q[$k]); }
    }
    unset($q['export'], $q['export_excel']);
    if (isset($q['page']) && (int)$q['page'] <= 1) {
        unset($q['page']);
    }
    return base_url('admin/bookings') . ($q ? '?' . http_build_query($q) : '');
}

$page_title = 'Manage bookings';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head dash-page-head">
    <a href="<?php echo base_url('admin/dashboard'); ?>" class="page-back-arrow" data-back aria-label="Back to dashboard"><i class="fa-solid fa-arrow-left"></i></a>
    <div class="dash-head-main">
        <h1 class="page-title">All bookings</h1>
        <div class="actions actions-compact">
            <a href="<?php echo base_url('admin/walkin'); ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i> New booking</a>
            <a href="<?php echo base_url('admin/bookings?' . $exportQs . 'export_excel=1'); ?>" class="btn btn-outline btn-sm btn-export"><i class="fa-solid fa-file-excel"></i> Export Excel</a>
            <a href="<?php echo base_url('admin/bookings?' . $exportQs . 'export=1'); ?>" class="btn btn-outline btn-sm btn-export"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
        </div>
    </div>
</div>

<div class="courts-toolbar reveal">
    <form method="get" action="<?php echo base_url('admin/bookings'); ?>" class="courts-search" data-ajax-results="bookingsResults">
        <div class="courts-search-main courts-search-main--4">
            <div class="search-field sf-grow">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="text" id="adminSearch" name="search" placeholder="Search court, player, manager, reference" value="<?php echo e($f_search); ?>" autocomplete="off" aria-label="Search bookings">
            </div>
            <div class="search-field">
                <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                <select id="fStatus" name="status" aria-label="Filter by status">
                    <option value="">All statuses</option>
                    <option value="confirmed" <?php echo $f_status === 'confirmed' ? 'selected' : ''; ?>>Confirmed</option>
                    <option value="pending" <?php echo $f_status === 'pending' ? 'selected' : ''; ?>>Pending</option>
                    <option value="cancelled" <?php echo $f_status === 'cancelled' ? 'selected' : ''; ?>>Cancelled</option>
                </select>
            </div>
            <div class="search-field">
                <i class="fa-solid fa-credit-card" aria-hidden="true"></i>
                <select id="fPayment" name="payment" aria-label="Filter by payment">
                    <option value="">Any payment</option>
                    <option value="unpaid" <?php echo $f_payment === 'unpaid' ? 'selected' : ''; ?>>Unpaid</option>
                    <option value="partial" <?php echo $f_payment === 'partial' ? 'selected' : ''; ?>>Partial</option>
                    <option value="paid" <?php echo $f_payment === 'paid' ? 'selected' : ''; ?>>Paid</option>
                </select>
            </div>
            <div class="toolbar-actions">
                <?php if ($f_search !== '' || $f_status !== '' || $f_payment !== '' || $f_from !== '' || $f_to !== ''): ?>
                    <a href="<?php echo base_url('admin/bookings'); ?>" class="btn btn-outline btn-sm">Clear</a>
                <?php endif; ?>
            </div>
        </div>
    </form>
    <?php echo date_range_toolbar(fn($o) => qs_url('admin/bookings', $o), $f_from, $f_to, $f_range, 'bookingsResults'); ?>
</div>

<?php /* Bulk cancel. Structure: the bulk form wraps ONLY the results area - the
         GET filter toolbar above stays outside it, and the sticky bulk-bar sits
         after the results div but inside the form.

         HTML-parser note (this is why an empty guard <table> appears inside the
         results): while a <form> is open the parser IGNORES any nested <form>
         start tag, and the first nested </form> clears the parser's form pointer
         (a <td>/<th> scope boundary stops it from closing the outer form). The
         shared bookings_table_html emits one <form> per cancelable row, so
         without a guard the FIRST row's cancel inputs would leak into this bulk
         form and its Cancel click would submit the bulk form. The empty
         <form></form> inside a <td> absorbs that pointer clear, so every row
         form below parses as a real DOM-nested form with its own inputs.
         Consequence of the same rule: this bulk form's own </form> no longer
         pops it, so the shared footer markup ends up DOM-nested inside it. The
         footer contains no form controls, so nothing changes functionally -
         keep it that way. */ ?>
<form class="bulk-form" method="post" action="<?php echo base_url('admin/bookings'); ?>">
    <?php echo csrf_field(); ?>
    <div id="bookingsResults">
        <?php if (!$hasAnyBookings): ?>
            <?php empty_state('fa-regular fa-calendar-xmark', 'No bookings yet', 'Once players start reserving, everything lands here.'); ?>
        <?php else: ?>
            <div class="view-tabs">
                <a href="<?php echo ab_url(['view' => '']); ?>" class="view-tab <?php echo $view === 'all' ? 'active' : ''; ?>" data-ajax-link="bookingsResults">All (<?php echo $allCount; ?>)</a>
                <a href="<?php echo ab_url(['view' => 'upcoming']); ?>" class="view-tab <?php echo $view === 'upcoming' ? 'active' : ''; ?>" data-ajax-link="bookingsResults">Upcoming (<?php echo $upcomingCount; ?>)</a>
                <a href="<?php echo ab_url(['view' => 'unpaid']); ?>" class="view-tab <?php echo $view === 'unpaid' ? 'active' : ''; ?>" data-ajax-link="bookingsResults">Unpaid (<?php echo $unpaidCount; ?>)</a>
                <a href="<?php echo ab_url(['view' => 'past']); ?>" class="view-tab <?php echo $view === 'past' ? 'active' : ''; ?>" data-ajax-link="bookingsResults">Past (<?php echo $pastCount; ?>)</a>
            </div>

            <?php if ($totalRows === 0): ?>
                <?php if ($view === 'unpaid'): ?>
                    <?php empty_state('fa-solid fa-circle-check', "You're all paid up", '', ab_url(['view' => '']), 'View all bookings'); ?>
                <?php elseif ($view === 'upcoming'): ?>
                    <?php empty_state('fa-regular fa-calendar-xmark', 'Nothing upcoming', ''); ?>
                <?php else: ?>
                    <?php empty_state('fa-regular fa-calendar-xmark', 'No past bookings yet', ''); ?>
                <?php endif; ?>
            <?php else: ?>
                <?php
                // Sort control: sort_th() cannot go in the shared table's <th>s,
                // so the sorts live in this accessible link group above it.
                $sortLabels = ['date' => 'Date', 'player' => 'Player', 'court' => 'Court', 'total' => 'Total'];
                ?>
                <div role="group" aria-label="Sort bookings" style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin:0 0 14px;">
                    <span class="muted" style="font-size:13px; font-weight:600;">Sort:</span>
                    <?php foreach ($sortLabels as $sortKey => $sortLabel): ?>
                        <?php
                        $sortActive = $f_sort === $sortKey;
                        $sortNextDir = ($sortActive && $f_sort_dir === 'asc') ? 'desc' : 'asc';
                        ?>
                        <a class="view-tab<?php echo $sortActive ? ' active' : ''; ?>" href="<?php echo e(qs_url('admin/bookings', ['sort' => $sortKey, 'dir' => $sortNextDir])); ?>"<?php echo $sortActive ? ' aria-current="true"' : ''; ?>>
                            <?php echo e($sortLabel); ?>
                            <i class="fa-solid <?php echo $sortActive ? ($f_sort_dir === 'asc' ? 'fa-sort-up' : 'fa-sort-down') : 'fa-sort'; ?>" aria-hidden="true"></i>
                            <span class="sr-only"><?php echo $sortActive ? 'Sorted by ' . e($sortLabel) . ' ' . e($f_sort_dir) . ', activate to reverse' : 'Sort by ' . e($sortLabel); ?></span>
                        </a>
                    <?php endforeach; ?>
                    <?php if ($f_sort !== ''): ?>
                        <?php $sortToggleDir = $f_sort_dir === 'asc' ? 'desc' : 'asc'; ?>
                        <a class="view-tab" href="<?php echo e(qs_url('admin/bookings', ['sort' => $f_sort, 'dir' => $sortToggleDir])); ?>" aria-label="Sort <?php echo e($sortLabels[$f_sort] ?? 'bookings'); ?> <?php echo $sortToggleDir === 'asc' ? 'ascending' : 'descending'; ?> first" title="Reverse sort direction">
                            <i class="fa-solid fa-sort" aria-hidden="true"></i> Direction
                        </a>
                    <?php endif; ?>
                </div>

                <table style="display:none;" aria-hidden="true"><tbody><tr><td><form></form></td></tr></tbody></table>
                <?php bookings_table_html($bookings, ['cancel_action' => 'admin/bookings', 'bulk' => true, 'show_player' => true, 'show_ref' => true, 'drawer' => true]); ?>
            <?php endif; ?>

            <?php if ($totalPages > 1): ?>
                <nav class="pagination" aria-label="Bookings pages" data-ajax-link="bookingsResults">
                    <?php if ($page > 1): ?>
                        <a class="page-link" href="<?php echo ab_url(['page' => $page - 1]); ?>" aria-label="Previous page"><i class="fa-solid fa-chevron-left"></i></a>
                    <?php endif; ?>
                    <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                        <a class="page-link <?php echo $i === $page ? 'active' : ''; ?>" href="<?php echo ab_url(['page' => $i]); ?>"><?php echo $i; ?></a>
                    <?php endfor; ?>
                    <?php if ($page < $totalPages): ?>
                        <a class="page-link" href="<?php echo ab_url(['page' => $page + 1]); ?>" aria-label="Next page"><i class="fa-solid fa-chevron-right"></i></a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <div class="bulk-bar" hidden>
        <span class="bulk-count">0 selected</span>
        <button type="submit" name="bulk_cancel" value="1" class="btn btn-danger" data-confirm="Cancel the selected bookings? Players will be notified and any advance refunded." data-confirm-title="Cancel selected bookings" aria-label="Cancel selected bookings"><i class="fa-solid fa-ban"></i> Cancel selected</button>
    </div>
</form>

<?php require __DIR__ . '/../includes/footer.php'; ?>
