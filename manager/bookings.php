<?php
require_once __DIR__ . '/../config/db.php';
require_manager();

function manager_cancel_booking(int $bookingId, int $managerId, array $target): bool
{
    global $conn;
    return cancel_booking_with_refund(
        $bookingId,
        (float)($target['amount_paid'] ?? 0),
        'Cancelled by court',
        static function () use ($conn, $bookingId, $managerId, $target): bool {
            $stmt = $conn->prepare(
                'UPDATE bookings b
                 JOIN grounds g ON g.id = b.ground_id
                 SET b.status = "cancelled"
                 WHERE b.id = ? AND g.manager_id = ? AND b.status != "cancelled"'
            );
            if (!$stmt) {
                return false;
            }
            $stmt->bind_param('ii', $bookingId, $managerId);
            $ok = $stmt->execute() && $stmt->affected_rows > 0;
            $stmt->close();
            if (!$ok) {
                return false;
            }
            if ((int)($target['promo_id'] ?? 0) > 0 && !decrement_promo_usage((int)$target['promo_id'])) {
                return false;
            }
            return true;
        }
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_booking'])) {
    verify_csrf();
    $booking_id = (int)$_POST['cancel_booking'];
    $stmt = $conn->prepare('SELECT b.user_id, b.ground_id, b.booking_ref, b.booking_date, b.start_time, b.total_price, b.amount_paid, b.payment_status, b.payment_method, b.promo_id FROM bookings b
         JOIN grounds g ON g.id = b.ground_id
         WHERE b.id = ? AND g.manager_id = ? AND b.status != "cancelled"');
    $stmt->bind_param('ii', $booking_id, $_SESSION['user_id']);
    $stmt->execute();
    $cancelTarget = $stmt->get_result()->fetch_assoc();

    if ($cancelTarget && strtotime($cancelTarget['booking_date'] . ' ' . $cancelTarget['start_time']) < time()) {
        set_flash('info', 'That game already started, so it cannot be cancelled.');
        redirect_self();
    }

    if ($cancelTarget && manager_cancel_booking($booking_id, (int)$_SESSION['user_id'], $cancelTarget)) {
        notify_user((int)$cancelTarget['user_id'], 'Booking cancelled by the court', 'The court cancelled your booking. Any eligible advance will be refunded after confirmation.', 'fa-circle-xmark', 'booking/' . $booking_id);
        notify_waitlist_freed((int)$cancelTarget['ground_id'], $cancelTarget['booking_date'], $cancelTarget['start_time']);
        set_flash('success', 'Booking cancelled.');
    } else {
        set_flash_error(
            'You can only cancel bookings on your own grounds.',
            'This booking belongs to a court that isn\'t linked to your account.',
            'Manage the bookings from your own courts instead.',
            'manager/bookings'
        );
    }
    redirect_self();
}

// Bulk cancel: same rules as the single-row cancel above, applied to every
// selected booking that belongs to one of this manager's grounds.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancel_selected'])) {
    verify_csrf();
    $cancelIds = array_values(array_unique(array_map('intval', (array)($_POST['ids'] ?? []))));
    if (!$cancelIds) {
        set_flash('info', 'Select at least one booking first.');
        redirect_self();
    }
    $cancelled = 0;
    $skipped = 0;
    foreach ($cancelIds as $cancelId) {
        $stmt = $conn->prepare('SELECT b.user_id, b.ground_id, b.booking_ref, b.booking_date, b.start_time, b.amount_paid, b.promo_id FROM bookings b
             JOIN grounds g ON g.id = b.ground_id
             WHERE b.id = ? AND g.manager_id = ? AND b.status != "cancelled"');
        $stmt->bind_param('ii', $cancelId, $_SESSION['user_id']);
        $stmt->execute();
        $bulkTarget = $stmt->get_result()->fetch_assoc();
        if (!$bulkTarget || strtotime($bulkTarget['booking_date'] . ' ' . $bulkTarget['start_time']) < time()) {
            $skipped++;
            continue;
        }
        if (manager_cancel_booking($cancelId, (int)$_SESSION['user_id'], $bulkTarget)) {
            notify_user((int)$bulkTarget['user_id'], 'Booking cancelled by the court', 'The court cancelled your booking. Any eligible advance will be refunded after confirmation.', 'fa-circle-xmark', 'booking/' . $cancelId);
            notify_waitlist_freed((int)$bulkTarget['ground_id'], $bulkTarget['booking_date'], $bulkTarget['start_time']);
            $cancelled++;
        } else {
            $skipped++;
        }
    }
    if ($cancelled > 0 && $skipped > 0) {
        set_flash('info', $cancelled . ' booking(s) cancelled. ' . $skipped . ' were skipped (already started, cancelled, or not yours).');
    } elseif ($cancelled > 0) {
        set_flash('success', $cancelled . ' booking(s) cancelled.');
    } else {
        set_flash_error(
            'None of those bookings could be cancelled.',
            'They may have already started, or belong to another court.',
            'Refresh your bookings list and try again.',
            'manager/bookings'
        );
    }
    redirect_self();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['mark_paid'])) {
    verify_csrf();
    $booking_id = (int)$_POST['mark_paid'];
    $stmt = $conn->prepare('SELECT b.user_id, b.ground_id, b.booking_ref, b.booking_date, b.start_time, b.end_time, b.total_price, b.discount, b.amount_paid, b.payment_method, b.transaction_ref, g.name AS ground_name FROM bookings b
         JOIN grounds g ON g.id = b.ground_id
         WHERE b.id = ? AND g.manager_id = ? AND b.status = "confirmed" AND b.payment_status IN ("unpaid", "partial")');
    $stmt->bind_param('ii', $booking_id, $_SESSION['user_id']);
    $stmt->execute();
    $target = $stmt->get_result()->fetch_assoc();

    if (!$target) {
        set_flash_error('That booking could not be marked as paid.', 'It may already be fully paid, or it belongs to another court.', 'Return to your bookings list to pick another one.', 'manager/bookings');
    } else {
        $netTotal = round((float)$target['total_price'] - (float)($target['discount'] ?? 0), 2);
        $wasQr = ($target['payment_method'] ?? '') === 'qr';
        // Keep the QR provenance when a QR transfer is being verified, otherwise
        // record it as cash collected at the court.
        $update = $conn->prepare('UPDATE bookings SET payment_status = "paid", payment_type = "full", amount_paid = ?, payment_method = IF(payment_method = "qr", "qr", "at_court"), paid_at = NOW(), payment_verified_at = NOW(), payment_verified_by = ? WHERE id = ? AND status = "confirmed"');
        $update->bind_param('dii', $netTotal, $_SESSION['user_id'], $booking_id);
        if ($update->execute() && $update->affected_rows > 0) {
            $paidLabel = $wasQr ? 'Payment confirmed by the court (QR transfer)' : 'Payment confirmed by the court';
            $paidDetail = $wasQr
                ? 'Your booking ' . $target['booking_ref'] . ' is now marked as paid after the court verified your QR transfer.'
                : 'Your booking ' . $target['booking_ref'] . ' is now marked as paid at court.';
            notify_user(
                (int)$target['user_id'],
                $paidLabel,
                $paidDetail,
                'fa-sack-dollar',
                'booking/' . $booking_id
            );
            $playerEmail = $conn->prepare('SELECT email, name FROM users WHERE id = ?');
            $playerEmail->bind_param('i', $target['user_id']);
            $playerEmail->execute();
            $playerRow = $playerEmail->get_result()->fetch_assoc();
            if ($playerRow) {
                send_booking_email(
                    $playerRow['email'],
                    'Payment confirmed at ' . ($target['ground_name'] ?? 'the court'),
                    'Your booking is marked as paid',
                    [
                        'Booking ref' => $target['booking_ref'],
                        'Court' => $target['ground_name'] ?? 'the court',
                        'Date' => date('D, M j, Y', strtotime($target['booking_date'])),
                        'Time' => substr($target['start_time'], 0, 5) . ' - ' . substr($target['end_time'], 0, 5),
                        'Paid' => 'Rs ' . number_format((float)$target['total_price'], 0) . ($wasQr ? ' (QR verified)' : ' (at court)'),
                    ],
                    'Your payment has been received and confirmed by venue staff.',
                    $playerRow['name'] ?? ''
                );
            }
            notify_user((int)$_SESSION['user_id'], 'Payment confirmed', 'You marked booking ' . $target['booking_ref'] . ' as paid' . ($wasQr ? ' (QR verified).' : ' at court.'), 'fa-sack-dollar', 'manager/bookings');
            set_flash('success', 'Booking marked as paid' . ($wasQr ? ' (QR transfer verified).' : ' at court.') . ' The player can see it on their receipt.');
        } else {
            set_flash_error('That booking could not be marked as paid.', 'It was probably updated by another manager.', 'Try again from your bookings list.', 'manager/bookings');
        }
    }
    redirect_self();
}

$subStatus = subscription_status((int)$_SESSION['user_id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_walkin'])) {
    redirect('manager/walkin');
}

$myGrounds = $conn->query(
    'SELECT id, name FROM grounds WHERE manager_id = ' . (int)$_SESSION['user_id'] . ' ORDER BY name'
)->fetch_all(MYSQLI_ASSOC);

// Manager all-time revenue & payment stats for their grounds
$mgrFinStmt = $conn->prepare(
    'SELECT 
        COALESCE(SUM(CASE WHEN b.status = "confirmed" THEN (b.total_price - COALESCE(b.discount, 0)) ELSE 0 END), 0) AS gross_rev,
        COALESCE(SUM(CASE WHEN b.status = "confirmed" THEN b.amount_paid ELSE 0 END), 0) AS total_collected,
        COALESCE(SUM(CASE WHEN b.status = "confirmed" AND b.payment_status IN ("unpaid", "partial") THEN ((b.total_price - COALESCE(b.discount, 0)) - b.amount_paid) ELSE 0 END), 0) AS outstanding_due
     FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     WHERE g.manager_id = ?'
);
$mgrFinStmt->bind_param('i', $_SESSION['user_id']);
$mgrFinStmt->execute();
$mgrFin = $mgrFinStmt->get_result()->fetch_assoc();

$today = date('Y-m-d');
$f_date = trim($_GET['date'] ?? '');
$f_date_from = trim($_GET['date_from'] ?? '');
$f_date_to = trim($_GET['date_to'] ?? '');
$f_status = trim($_GET['status'] ?? '');
$f_payment = trim($_GET['payment'] ?? '');
$f_ground = (int)($_GET['ground'] ?? 0);
$f_search = trim($_GET['search'] ?? '');
if (mb_strlen($f_search) > 60) { $f_search = mb_substr($f_search, 0, 60); }
$quick = trim($_GET['quick'] ?? ''); // 'today' | 'upcoming' | 'unpaid'
if (!in_array($quick, ['', 'today', 'upcoming', 'unpaid', 'past'], true)) {
    $quick = '';
}

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f_date)) {
    $f_date = '';
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f_date_from)) {
    $f_date_from = '';
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f_date_to)) {
    $f_date_to = '';
}
// Date filter input ALWAYS defaults to today's date, matching pages/courts.php
$displayDate = ($f_date !== '' ? $f_date : $today);
$hasCustomDate = isset($_GET['date']) && $f_date !== '' && $f_date !== $today;
// The implicit today default IS an active filter (list, stats and export all
// scope to it): flag it so the empty state and stat cards don't claim
// "all-time / no bookings yet" while showing a today-only list.
$dateWasDefaulted = false;
if (!isset($_GET['date']) && $quick === '' && $f_search === '' && $f_ground === 0 && $f_status === '' && $f_payment === '') {
    $f_date = $today;
    $dateWasDefaulted = true;
} elseif ($quick === 'today') {
    $f_date = $today;
}
$activeDate = $displayDate;
if (!in_array($f_status, ['', 'confirmed', 'cancelled'], true)) {
    $f_status = '';
}
if (!in_array($f_payment, ['', 'unpaid', 'partial', 'paid'], true)) {
    $f_payment = '';
}

$where = ['g.manager_id = ' . (int)$_SESSION['user_id']];
$params = [];
$types = '';
if ($f_search !== '') {
    $where[] = '(u.name LIKE ? OR g.name LIKE ? OR b.booking_ref LIKE ?)';
    $sLike = '%' . $f_search . '%';
    $params[] = $sLike;
    $params[] = $sLike;
    $params[] = $sLike;
    $types .= 'sss';
}
if ($quick === 'past' || $quick === 'upcoming' || $quick === 'unpaid') {
    if ($hasCustomDate) {
        $where[] = 'b.booking_date = ?';
        $params[] = $f_date;
        $types .= 's';
    }
} elseif ($f_date !== '') {
    $where[] = 'b.booking_date = ?';
    $params[] = $f_date;
    $types .= 's';
} elseif ($f_date_from !== '' && $f_date_to !== '') {
    $where[] = 'b.booking_date >= ? AND b.booking_date <= ?';
    $params[] = $f_date_from;
    $params[] = $f_date_to;
    $types .= 'ss';
} elseif ($f_date_from !== '') {
    $where[] = 'b.booking_date >= ?';
    $params[] = $f_date_from;
    $types .= 's';
} elseif ($f_date_to !== '') {
    $where[] = 'b.booking_date <= ?';
    $params[] = $f_date_to;
    $types .= 's';
}
if ($f_status !== '') {
    $where[] = 'b.status = ?';
    $params[] = $f_status;
    $types .= 's';
}
if ($f_payment !== '') {
    $where[] = 'b.payment_status = ?';
    $params[] = $f_payment;
    $types .= 's';
}
if ($f_ground > 0) {
    $where[] = 'b.ground_id = ?';
    $params[] = $f_ground;
    $types .= 'i';
}

// Tab badge counts use toolbar filters except the default single-day restriction so tabs show all upcoming/unpaid/past bookings
$whereCounts = ['g.manager_id = ' . (int)$_SESSION['user_id']];
$countParams = [];
$countTypes = '';
if ($f_search !== '') {
    $whereCounts[] = '(u.name LIKE ? OR g.name LIKE ? OR b.booking_ref LIKE ?)';
    $countParams[] = $sLike;
    $countParams[] = $sLike;
    $countParams[] = $sLike;
    $countTypes .= 'sss';
}
if ($hasCustomDate) {
    $whereCounts[] = 'b.booking_date = ?';
    $countParams[] = $f_date;
    $countTypes .= 's';
} elseif ($f_date_from !== '' && $f_date_to !== '') {
    $whereCounts[] = 'b.booking_date >= ? AND b.booking_date <= ?';
    $countParams[] = $f_date_from;
    $countParams[] = $f_date_to;
    $countTypes .= 'ss';
}
if ($f_status !== '') {
    $whereCounts[] = 'b.status = ?';
    $countParams[] = $f_status;
    $countTypes .= 's';
}
if ($f_payment !== '') {
    $whereCounts[] = 'b.payment_status = ?';
    $countParams[] = $f_payment;
    $countTypes .= 's';
}
if ($f_ground > 0) {
    $whereCounts[] = 'b.ground_id = ?';
    $countParams[] = $f_ground;
    $countTypes .= 'i';
}
$whereCountsSql = implode(' AND ', $whereCounts);
$mgrTabCount = function (string $extra = '') use ($conn, $whereCountsSql, $countTypes, $countParams): int {
    $stmt = $conn->prepare('SELECT COUNT(*) AS c FROM bookings b JOIN grounds g ON g.id = b.ground_id JOIN users u ON u.id = b.user_id WHERE ' . $whereCountsSql . $extra);
    if ($countTypes !== '') { $stmt->bind_param($countTypes, ...$countParams); }
    $stmt->execute();
    $count = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0);
    $stmt->close();
    return $count;
};
$tabCounts = [
    'all' => $mgrTabCount(),
    'upcoming' => $mgrTabCount(" AND b.booking_date >= CURDATE() AND b.status != 'cancelled'"),
    'unpaid' => $mgrTabCount(" AND b.payment_status IN ('unpaid','partial') AND b.status != 'cancelled'"),
    'past' => $mgrTabCount(' AND (b.booking_date < CURDATE() OR b.status = "cancelled")'),
];

// Quick-tab condition applied to the listing query only (counts above intentionally exclude it).
if ($quick === 'today') {
    $where[] = 'b.booking_date = ?';
    $params[] = $today;
    $types .= 's';
}
if ($quick === 'upcoming') {
    $where[] = 'b.booking_date >= ?';
    $params[] = $today;
    $types .= 's';
    $where[] = "b.status != 'cancelled'";
}
if ($quick === 'unpaid') {
    $where[] = "b.payment_status IN ('unpaid','partial')";
    // Match the tab count above (status != cancelled): a pending unpaid
    // booking belongs here too: '= confirmed' hid one from its own tab.
    $where[] = "b.status != 'cancelled'";
}
if ($quick === 'past') {
    $where[] = "(b.booking_date < ? OR b.status = 'cancelled')";
    $params[] = $today;
    $types .= 's';
}

$perPage = 10;
$page = max(1, (int)($_GET['page'] ?? 1));

// Sort keys for the accessible "Sort:" link row above the table. The shared
// bookings_table_html() owns the markup (so there are no clickable <th>s), and
// no ?sort= keeps the SQL default order (booking_date DESC, start_time ASC).
$sortAllowed = ['date', 'player', 'court', 'total'];
[$sortKey, $sortDir] = current_sort($sortAllowed);
$mgrSortMap = [
    'date' => 'b.booking_date',
    'player' => 'u.name',
    'court' => 'g.name',
    'total' => '(b.total_price - COALESCE(b.discount, 0))',
];
if ($sortKey !== '' && isset($mgrSortMap[$sortKey])) {
    $mgrOrder = ' ORDER BY ' . $mgrSortMap[$sortKey] . ($sortDir === 'desc' ? ' DESC' : ' ASC');
} else {
    $mgrOrder = ' ORDER BY b.booking_date DESC, b.start_time ASC';
}

$mgrWhereSql = implode(' AND ', $where);
$mgrFrom = ' FROM bookings b
     JOIN grounds g ON g.id = b.ground_id
     JOIN users u ON u.id = b.user_id';

$mgrCountStmt = $conn->prepare('SELECT COUNT(*) AS c' . $mgrFrom . ' WHERE ' . $mgrWhereSql);
if ($types !== '') { $mgrCountStmt->bind_param($types, ...$params); }
$mgrCountStmt->execute();
$total = (int)($mgrCountStmt->get_result()->fetch_assoc()['c'] ?? 0);
$mgrCountStmt->close();

$totalPages = max(1, (int)ceil($total / $perPage));
if ($page > $totalPages) { $page = $totalPages; }
$offset = ($page - 1) * $perPage;

$mgrSelect = 'SELECT b.id, b.booking_ref, b.booking_date, b.start_time, b.end_time, b.total_price, b.discount, b.status,
            b.payment_status, b.amount_paid, b.payment_method, b.transaction_ref, b.claimed_amount, b.created_at,
            g.name AS ground_name, u.name AS user_name, u.email AS user_email' . $mgrFrom;
$mgrPageStmt = $conn->prepare($mgrSelect . ' WHERE ' . $mgrWhereSql . $mgrOrder . ' LIMIT ? OFFSET ?');
$mgrPageTypes = $types . 'ii';
$mgrPageParams = array_merge($params, [$perPage, $offset]);
$mgrPageStmt->bind_param($mgrPageTypes, ...$mgrPageParams);
$mgrPageStmt->execute();
$pageRows = $mgrPageStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$mgrPageStmt->close();

$hasFilters = $dateWasDefaulted || $f_search !== '' || (isset($_GET['date']) && $f_date !== '') || $f_date_from !== '' || $f_date_to !== '' || $f_status !== '' || $f_payment !== '' || $f_ground > 0 || $quick !== '';

if (isset($_GET['export'])) {
    // CSV export = the exact filtered (and sorted) set the table paginates over:
    // search, date range, ground, payment, status AND the quick tab all carry over.
    $mgrExportStmt = $conn->prepare($mgrSelect . ' WHERE ' . $mgrWhereSql . $mgrOrder);
    if ($types !== '') { $mgrExportStmt->bind_param($types, ...$params); }
    $mgrExportStmt->execute();
    $mgrExportRows = $mgrExportStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $mgrExportStmt->close();
    $csvData = [['ID', 'Ref', 'Player', 'Email', 'Court', 'Date', 'Start', 'End', 'Total', 'Discount', 'Status', 'Payment', 'Method', 'Amount Paid', 'Created']];
    foreach ($mgrExportRows as $r) {
        $csvData[] = [
            $r['id'], $r['booking_ref'], $r['user_name'], $r['user_email'],
            $r['ground_name'], $r['booking_date'], $r['start_time'], $r['end_time'],
            $r['total_price'], $r['discount'], $r['status'], $r['payment_status'],
            $r['payment_method'], $r['amount_paid'], $r['created_at']
        ];
    }
    export_csv($csvData, 'bookings.csv');
}

// Stat cards follow the list: with any filter active (including the quick tab)
// they recompute from the filtered rows above; otherwise they stay all-time.
// The scope is labelled on every card so the numbers can't be misread.
$statScope = 'all-time';
$statTotals = [
    'gross' => (float)$mgrFin['gross_rev'],
    'collected' => (float)$mgrFin['total_collected'],
    'outstanding' => (float)$mgrFin['outstanding_due'],
];
if ($hasFilters) {
    $mgrStatStmt = $conn->prepare(
        'SELECT
            COALESCE(SUM(CASE WHEN b.status = "confirmed" THEN (b.total_price - COALESCE(b.discount, 0)) ELSE 0 END), 0) AS gross,
            COALESCE(SUM(CASE WHEN b.status = "confirmed" THEN b.amount_paid ELSE 0 END), 0) AS collected,
            COALESCE(SUM(CASE WHEN b.status = "confirmed" AND b.payment_status IN ("unpaid", "partial")
                THEN GREATEST(0, (b.total_price - COALESCE(b.discount, 0)) - b.amount_paid) ELSE 0 END), 0) AS outstanding
         ' . $mgrFrom . ' WHERE ' . $mgrWhereSql
    );
    if ($types !== '') { $mgrStatStmt->bind_param($types, ...$params); }
    $mgrStatStmt->execute();
    $mgrStatRow = $mgrStatStmt->get_result()->fetch_assoc();
    $mgrStatStmt->close();
    $statTotals = [
        'gross' => (float)($mgrStatRow['gross'] ?? 0),
        'collected' => (float)($mgrStatRow['collected'] ?? 0),
        'outstanding' => (float)($mgrStatRow['outstanding'] ?? 0),
    ];
    $statScope = 'filtered results';
}

$baseFilters = [];
if ($f_search !== '') { $baseFilters['search'] = $f_search; }
if ($f_date !== '') { $baseFilters['date'] = $f_date; }
if ($f_date_from !== '') { $baseFilters['date_from'] = $f_date_from; }
if ($f_date_to !== '') { $baseFilters['date_to'] = $f_date_to; }
if ($f_status !== '') { $baseFilters['status'] = $f_status; }
if ($f_payment !== '') { $baseFilters['payment'] = $f_payment; }
if ($f_ground > 0) { $baseFilters['ground'] = $f_ground; }
$baseQuery = $baseFilters ? http_build_query($baseFilters) . '&' : '';
if ($quick !== '') { $baseQuery .= 'quick=' . rawurlencode($quick) . '&'; }

function mgr_b_url(?string $qTab = null, ?int $p = null): string
{
    $params = $_GET;
    if ($qTab !== null) {
        if ($qTab === '') {
            unset($params['quick']);
            // All/clear must escape the implicit today default: only an
            // explicit (empty) date param disables it server-side. Without
            // this the bare URL re-defaults to today and "All" shows today.
            if (!isset($params['date'])) {
                $params['date'] = '';
            }
        } else {
            $params['quick'] = $qTab;
        }
        unset($params['page']);
    }
    if ($p !== null) {
        if ($p <= 1) {
            unset($params['page']);
        } else {
            $params['page'] = $p;
        }
    }
    unset($params['export']);
    $qs = http_build_query($params);
    return base_url('manager/bookings' . ($qs !== '' ? '?' . $qs : ''));
}

$page_title = 'Manage bookings';
require __DIR__ . '/../includes/header.php';
?>

<?php
// Export href built from the CURRENT filters. Page-local JS keeps it in sync
// after AJAX filtering (the link sits outside #bookingsResults, so the shared
// swap script never rewrites it): see the script block at the bottom.
$exportParams = $_GET;
unset($exportParams['page'], $exportParams['export'], $exportParams['export_excel']);
$exportParams['export'] = 1;
$exportHref = base_url('manager/bookings') . '?' . http_build_query($exportParams);
?>

<div class="page-head dash-page-head">
    <a href="<?php echo base_url('manager/dashboard'); ?>" class="page-back-arrow" data-back aria-label="Back to dashboard"><i class="fa-solid fa-arrow-left"></i></a>
    <div class="dash-head-main">
        <h1 class="page-title">Bookings on my courts</h1>
        <div class="actions actions-compact">
            <?php if ($subStatus['active']): ?>
                <a href="<?php echo base_url('manager/walkin'); ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i> Walk-in booking</a>
            <?php else: ?>
                <a href="<?php echo base_url('manager/subscription'); ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-triangle-exclamation"></i> Renew to book</a>
            <?php endif; ?>
            <a id="exportCsvLink" href="<?php echo e($exportHref); ?>" data-base-path="<?php echo e(base_url('manager/bookings')); ?>" class="btn btn-outline btn-sm btn-export">Export CSV</a>
        </div>
    </div>
</div>

<?php if (!$subStatus['active']): ?>
    <div class="notice-alert reveal" role="status" style="margin-bottom: 16px;">
        <i class="fa-solid fa-triangle-exclamation notice-alert-icon" aria-hidden="true"></i>
        <div class="notice-alert-body">
            <strong>Subscription required:</strong> Courts and walk-in bookings are paused until activated.
        </div>
        <a href="<?php echo base_url('manager/subscription'); ?>" class="btn btn-primary btn-sm notice-alert-cta">Pay subscription</a>
    </div>
<?php endif; ?>

<div class="stat-grid reveal" style="margin-bottom: 18px;">
    <div class="stat">
        <h3>Total revenue</h3>
        <p class="stat-amount"><?php echo format_price($statTotals['gross']); ?></p>
        <span class="muted"><?php echo $hasFilters ? 'Filtered confirmed bookings' : 'All-time confirmed bookings'; ?></span>
    </div>
    <div class="stat">
        <h3 title="Collected &amp; confirmed payments">Collected</h3>
        <p class="stat-amount" style="color: var(--brand);"><?php echo format_price($statTotals['collected']); ?></p>
        <span class="muted"><?php echo $hasFilters ? 'Filtered results' : 'Funds received &amp; confirmed'; ?></span>
    </div>
    <div class="stat">
        <h3>Outstanding due</h3>
        <p class="stat-amount" style="color: <?php echo $statTotals['outstanding'] > 0 ? 'var(--danger)' : 'var(--ink)'; ?>;"><?php echo format_price($statTotals['outstanding']); ?></p>
        <span class="muted"><?php echo $statTotals['outstanding'] > 0 ? 'To be collected upon arrival' : 'All accounts settled'; ?></span>
    </div>
    <div class="stat">
        <h3>Subscription</h3>
        <p class="stat-amount stat-sub-val" style="color: <?php echo $subStatus['active'] ? 'var(--brand)' : ($subStatus['key'] === 'setup_pending' ? 'var(--warn)' : 'var(--danger)'); ?>;"><?php echo e($subStatus['label']); ?></p>
        <span class="muted"><?php if ($subStatus['active'] && !empty($subStatus['sub']['period_end'])): ?>Valid until <?php echo date('M j, Y', strtotime($subStatus['sub']['period_end'])); ?><?php elseif ($subStatus['key'] === 'setup_pending'): ?>Payment required<?php elseif ($subStatus['key'] === 'overdue'): ?>Renewal required<?php else: ?>Inactive<?php endif; ?></span>
    </div>
</div>



<div class="courts-toolbar reveal">
    <form method="get" action="<?php echo base_url('manager/bookings'); ?>" class="courts-search" data-ajax-results="bookingsResults">
        <div class="toolbar-flex-main manager-filters-grid">
            <div class="filter-group filter-group-search">
                <div class="mgr-search-head">
                    <label for="managerSearch" class="mgr-filter-label">Search</label>
                    <a href="<?php echo base_url('manager/bookings?date='); ?>" id="managerClear" class="filter-reset-link <?php echo $hasFilters ? 'is-active' : ''; ?>" data-ajax-link="bookingsResults" title="Reset all filters">
                        <i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Reset filters
                    </a>
                </div>
                <div class="search-field sf-grow">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    <input type="text" id="managerSearch" name="search" placeholder="Search player, court, or reference" value="<?php echo e($f_search); ?>" autocomplete="off" aria-label="Search bookings">
                    <button type="button" id="managerSearchClear" class="search-field-clear" title="Clear search text" aria-label="Clear search text" style="<?php echo $f_search !== '' ? '' : 'display:none;'; ?>"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button>
                </div>
            </div>

            <div class="filter-group">
                <label for="fGround" class="mgr-filter-label">Court</label>
                <div class="search-field">
                    <i class="fa-solid fa-store" aria-hidden="true"></i>
                    <select id="fGround" name="ground" aria-label="Filter by court">
                        <option value="0">All courts</option>
                        <?php foreach ($myGrounds as $mg): ?>
                            <option value="<?php echo (int)$mg['id']; ?>" <?php echo $f_ground === (int)$mg['id'] ? 'selected' : ''; ?>><?php echo e($mg['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="filter-group">
                <label for="fDate" class="mgr-filter-label">Date</label>
                <div class="search-field sf-date">
                    <i class="fa-regular fa-calendar" aria-hidden="true"></i>
                    <input type="date" id="fDate" name="date" value="<?php echo e($displayDate); ?>" data-today="<?php echo e($today); ?>" aria-label="Filter by date">
                </div>
            </div>

            <div class="filter-group">
                <label for="fStatus" class="mgr-filter-label">Status</label>
                <div class="search-field">
                    <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                    <select id="fStatus" name="status" aria-label="Filter by status">
                        <option value="">All statuses</option>
                        <option value="confirmed" <?php echo $f_status === 'confirmed' ? 'selected' : ''; ?>>Confirmed</option>
                        <option value="cancelled" <?php echo $f_status === 'cancelled' ? 'selected' : ''; ?>>Cancelled</option>
                    </select>
                </div>
            </div>

            <div class="filter-group">
                <label for="fPayment" class="mgr-filter-label">Payment</label>
                <div class="search-field">
                    <i class="fa-solid fa-credit-card" aria-hidden="true"></i>
                    <select id="fPayment" name="payment" aria-label="Filter by payment">
                        <option value="">Any payment</option>
                        <option value="unpaid" <?php echo $f_payment === 'unpaid' ? 'selected' : ''; ?>>Unpaid</option>
                        <option value="partial" <?php echo $f_payment === 'partial' ? 'selected' : ''; ?>>Partial</option>
                        <option value="paid" <?php echo $f_payment === 'paid' ? 'selected' : ''; ?>>Paid</option>
                    </select>
                </div>
            </div>
        </div>
    </form>
</div>

<div id="bookingsResults">
<?php if ($quick === 'today'): ?>
    <!-- quick=today is a hidden filter (no visible control sets it), so surface it
         as a clearable chip instead of silently narrowing the list. -->
    <div class="view-tabs" style="margin: 12px 0 0;" role="group" aria-label="Active quick filter">
        <span class="view-tab active"><i class="fa-regular fa-calendar-day" aria-hidden="true"></i> Today: <?php echo e(date('D, M j', strtotime($today))); ?>
            <a href="<?php echo e(mgr_b_url('')); ?>" class="quick-chip-clear" data-ajax-link="bookingsResults" aria-label="Clear the Today filter" title="Clear"><i class="fa-solid fa-xmark"></i></a>
        </span>
    </div>
<?php endif; ?>

<div class="view-tabs" style="margin:12px 0 6px;">
    <a href="<?php echo mgr_b_url(''); ?>" class="view-tab <?php echo $quick === '' ? 'active' : ''; ?>" data-ajax-link="bookingsResults"<?php echo $quick === '' ? ' aria-current="true"' : ''; ?>>All (<?php echo $tabCounts['all']; ?>)</a>
    <a href="<?php echo mgr_b_url('upcoming'); ?>" class="view-tab <?php echo $quick === 'upcoming' ? 'active' : ''; ?>" data-ajax-link="bookingsResults"<?php echo $quick === 'upcoming' ? ' aria-current="true"' : ''; ?>>Upcoming (<?php echo $tabCounts['upcoming']; ?>)</a>
    <a href="<?php echo mgr_b_url('unpaid'); ?>" class="view-tab <?php echo $quick === 'unpaid' ? 'active' : ''; ?>" data-ajax-link="bookingsResults"<?php echo $quick === 'unpaid' ? ' aria-current="true"' : ''; ?>>Unpaid (<?php echo $tabCounts['unpaid']; ?>)</a>
    <a href="<?php echo mgr_b_url('past'); ?>" class="view-tab <?php echo $quick === 'past' ? 'active' : ''; ?>" data-ajax-link="bookingsResults"<?php echo $quick === 'past' ? ' aria-current="true"' : ''; ?>>Past (<?php echo $tabCounts['past']; ?>)</a>
</div>

<?php if (empty($pageRows)): ?>
    <div class="empty <?php echo $quick === 'today' ? 'empty-compact' : ''; ?>"><span class="big"><i class="fa-regular fa-calendar-xmark"></i></span><h3><?php echo $hasFilters ? 'No bookings match your filters' : 'No bookings on your courts yet'; ?></h3><p><?php echo $hasFilters ? 'Try adjusting or clearing the filters above.' : 'When players reserve a slot, it will appear here.'; ?></p></div>
<?php else: ?>

    <?php
    // Sort control row: the shared bookings_table_html() owns the table markup,
    // so sorting is offered as an accessible link row above it. Each link toggles
    // the direction for its column; the default (no ?sort=) keeps the natural
    // booking_date DESC, start_time ASC order.
    $sortLabels = ['date' => 'Date', 'player' => 'Player', 'court' => 'Court', 'total' => 'Total'];
    ?>
    <div class="bk-sort-row" role="group" aria-label="Sort bookings">
        <span class="bk-sort-label"><i class="fa-solid fa-arrow-down-wide-short" aria-hidden="true"></i> Sort:</span>
        <?php foreach ($sortLabels as $sKey => $sLabel): ?>
            <?php
            $isCurrent = ($sortKey === $sKey);
            $nextDir = ($isCurrent && $sortDir === 'asc') ? 'desc' : 'asc';
            $sortUrl = qs_url('manager/bookings', ['sort' => $sKey, 'dir' => $nextDir]);
            ?>
            <a href="<?php echo e($sortUrl); ?>"
               class="view-tab bk-sort-tab<?php echo $isCurrent ? ' active' : ''; ?>"
               data-ajax-link="bookingsResults"
               <?php echo $isCurrent ? 'aria-current="true"' : ''; ?>>
                <?php echo e($sLabel); ?>
                <?php if ($isCurrent): ?><i class="fa-solid <?php echo $sortDir === 'asc' ? 'fa-sort-up' : 'fa-sort-down'; ?>" aria-hidden="true"></i><span class="sr-only">, sorted <?php echo $sortDir === 'asc' ? 'ascending' : 'descending'; ?>, click to reverse</span>
                <?php else: ?><i class="fa-solid fa-sort" aria-hidden="true"></i><span class="sr-only">, sort ascending</span><?php endif; ?>
            </a>
        <?php endforeach; ?>
        <?php if ($sortKey !== ''): ?>
            <a href="<?php echo e(qs_url('manager/bookings', ['sort' => '', 'dir' => ''])); ?>" class="bk-sort-clear" data-ajax-link="bookingsResults">Reset order</a>
        <?php endif; ?>
    </div>

    <form class="bulk-form" method="post" action="<?php echo base_url('manager/bookings'); ?>">
        <?php echo csrf_field(); ?>
        <?php bookings_table_html($pageRows, ['show_player' => true, 'manager_action' => true, 'drawer' => true, 'cancel_action' => 'manager/bookings', 'bulk' => true]); ?>

        <div class="bulk-bar" hidden>
            <span class="bulk-count">0 selected</span>
            <button type="submit" name="cancel_selected" value="1" class="btn btn-danger btn-sm"
                    data-confirm="Cancel all selected bookings? Players will be notified and any advance refunded."
                    data-confirm-title="Cancel selected bookings?">
                <i class="fa-solid fa-ban"></i> Cancel selected
            </button>
        </div>
    </form>

    <?php echo pagination_html(
        fn($p) => qs_url('manager/bookings', ['page' => $p]),
        $page,
        $totalPages,
        'Bookings pages',
        'bookingsResults'
    ); ?>
<?php endif; ?>
</div>

<style>
.bk-sort-row { display: flex; align-items: center; flex-wrap: wrap; gap: 6px; margin: 10px 0 8px; }
.bk-sort-label { font-size: 12.5px; font-weight: 500; color: var(--ink-3); text-transform: none; letter-spacing: 0; margin-right: 2px; }
.bk-sort-tab { padding: 5px 12px; font-size: 13px; border: 1px solid var(--line); }
.bk-sort-clear { font-size: 12.5px; color: var(--brand-700); font-weight: 600; margin-left: 4px; }
.quick-chip-clear { display: inline-flex; align-items: center; justify-content: center; width: 18px; height: 18px; border-radius: 50%; background: rgba(255,255,255,0.25); color: inherit; margin-left: 2px; }
.quick-chip-clear:hover { background: rgba(255,255,255,0.5); }
</style>

<script>
/* Export CSV href sync.
   The Export link lives in the page head, OUTSIDE #bookingsResults, so the
   shared AJAX filter swaps never touch it and it kept the query the page
   first loaded with. Recompute it from location.search on load, on popstate
   (back/forward through filter states) and whenever the results container
   is mutated (every AJAX filter/page/sort swap). */
(function () {
    var link = document.getElementById('exportCsvLink');
    if (!link) return;
    var base = link.getAttribute('data-base-path') || '/manager/bookings.php';

    function syncExportHref() {
        var params = new URLSearchParams(window.location.search);
        params.set('export', '1');
        params.delete('page'); // export always covers the whole filtered set
        link.setAttribute('href', base + '?' + params.toString());
    }

    syncExportHref();
    window.addEventListener('popstate', syncExportHref);

    var results = document.getElementById('bookingsResults');
    if (results && window.MutationObserver) {
        new MutationObserver(syncExportHref).observe(results, { childList: true, subtree: true });
    }
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>

