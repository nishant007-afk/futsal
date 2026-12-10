<?php
require_once __DIR__ . '/../config/db.php';

$q = trim($_GET['q'] ?? '');
if (mb_strlen($q) > 100) {
    $q = mb_substr($q, 0, 100);
}
$city = trim($_GET['location'] ?? '');
$allowed_cities = ['Kathmandu', 'Bhaktapur', 'Lalitpur'];
if (!in_array($city, $allowed_cities, true)) {
    $city = '';
}
$date = trim($_GET['date'] ?? '');
// The hero search hands us dd/mm/yyyy; accept ISO too and normalize once so
// filter chips, links and the toolbar all share the same value.
if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $date, $dm)) {
    $day = (int)$dm[1];
    $mon = (int)$dm[2];
    $yr = (int)$dm[3];
    $date = checkdate($mon, $day, $yr) ? sprintf('%04d-%02d-%02d', $yr, $mon, $day) : '';
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !$date || strtotime($date) === false) {
    $date = date('Y-m-d');
} elseif (date('Y-m-d', strtotime($date)) !== $date) {
    $date = date('Y-m-d');
}
// Same bookable window as book.php / the court page: today .. +60 days.
if ($date < date('Y-m-d')) {
    $date = date('Y-m-d');
} elseif ($date > date('Y-m-d', strtotime('+60 days'))) {
    $date = date('Y-m-d', strtotime('+60 days'));
}
$_GET['date'] = $date;
$sort = $_GET['sort'] ?? 'price_asc';
if (!in_array($sort, ['price_asc', 'price_desc', 'name_asc'], true)) {
    $sort = 'price_asc';
}
$slot = trim($_GET['slot'] ?? '');
$slotLabels = ['morning' => 'Morning', 'afternoon' => 'Afternoon', 'evening' => 'Evening', 'night' => 'Night'];
if (!isset($slotLabels[$slot])) {
    $slot = '';
} elseif ($date === '') {
    // A time-slot filter only makes sense with a day attached; default to today.
    $date = date('Y-m-d');
}
$slotWindows = ['morning' => [360, 720], 'afternoon' => [720, 1020], 'evening' => [1020, 1320], 'night' => [1320, 1800]];

$where = ['g.is_active = 1'];
$params = [];
$types = '';
if ($q !== '') {
    $where[] = '(g.name LIKE ? OR g.location LIKE ?)';
    $like = '%' . $q . '%';
    $params[] = $like;
    $params[] = $like;
    $types .= 'ss';
}
if ($city !== '') {
    // Same bucket mapping as the landing pills/cards (views.php): Lalitpur
    // keywords first, then Bhaktapur, everything else Kathmandu. A plain
    // LIKE '%Kathmandu%' silently dropped grounds whose location string
    // carries no city suffix (e.g. "Baneshwor") from the Kathmandu filter,
    // while the landing count included them.
    $where[] = "CASE WHEN g.location LIKE '%Lalitpur%' OR g.location LIKE '%Patan%' OR g.location LIKE '%Jawalakhel%' OR g.location LIKE '%Balkumari%' THEN 'Lalitpur' WHEN g.location LIKE '%Bhaktapur%' THEN 'Bhaktapur' ELSE 'Kathmandu' END = ?";
    $params[] = $city;
    $types .= 's';
}

// Narrow the venue set to courts with at least one free slot in the chosen window.
if ($slot !== '') {
    $win = $slotWindows[$slot];
    $cands = $conn->query('SELECT id FROM grounds WHERE is_active = 1')->fetch_all(MYSQLI_ASSOC);
    $candIds = array_map(fn($r) => (int)$r['id'], $cands);
    $busyMap = [];
    $blockedSet = [];
    if ($candIds !== []) {
        $ph = implode(',', array_fill(0, count($candIds), '?'));
        $ts = $conn->prepare("SELECT ground_id, start_time, end_time FROM bookings WHERE booking_date = ? AND status != 'cancelled' AND ground_id IN ($ph)");
        $ts->bind_param('s' . str_repeat('i', count($candIds)), $date, ...$candIds);
        $ts->execute();
        $takenRows = $ts->get_result();
        while ($row = $takenRows->fetch_assoc()) {
            // Range-based: a 18:00-20:00 booking also blocks the 19:00 slot.
            $busyMap[(int)$row['ground_id']][] = [substr($row['start_time'], 0, 5), substr($row['end_time'], 0, 5)];
        }
        $bs = $conn->prepare("SELECT ground_id FROM blocked_dates WHERE block_date = ? AND ground_id IN ($ph)");
        $bs->bind_param('s' . str_repeat('i', count($candIds)), $date, ...$candIds);
        $bs->execute();
        $blockedRows = $bs->get_result();
        while ($row = $blockedRows->fetch_assoc()) {
            $blockedSet[(int)$row['ground_id']] = true;
        }
    }
    $freeIds = [];
    foreach ($candIds as $gid) {
        if (isset($blockedSet[$gid])) {
            continue;
        }
        foreach (slots_for_day($date, $gid) as $row) {
            $startMin = (int)substr($row['start'], 0, 2) * 60 + (int)substr($row['start'], 3, 2);
            if ($startMin < $win[0] || $startMin >= $win[1]) {
                continue;
            }
            $slotStart = substr($row['start'], 0, 5);
            $slotEnd = substr($row['end'], 0, 5);
            $busy = false;
            foreach (($busyMap[$gid] ?? []) as $range) {
                if ($range[0] < $slotEnd && $range[1] > $slotStart) {
                    $busy = true;
                    break;
                }
            }
            if ($busy) {
                continue;
            }
            $freeIds[] = $gid;
            break;
        }
    }
    $where[] = $freeIds !== [] ? 'g.id IN (' . implode(',', array_map('intval', $freeIds)) . ')' : '1 = 0';
}

$orderBy = 'g.price_per_hour ASC';
if ($sort === 'price_desc') {
    $orderBy = 'g.price_per_hour DESC';
} elseif ($sort === 'name_asc') {
    $orderBy = 'g.name ASC';
}

$isMobile = preg_match('/(android|iphone|ipad|ipod|blackberry|iemobile|opera mobile|mobile|kindle)/i', $_SERVER['HTTP_USER_AGENT'] ?? '');
$perPage = $isMobile ? 6 : 12;
$page = max(1, (int)($_GET['page'] ?? 1));
$offset = ($page - 1) * $perPage;

$selectedCols = 'g.*, u.name AS owner_name';
$sql = 'SELECT ' . $selectedCols . ' FROM grounds g
         LEFT JOIN users u ON u.id = g.manager_id
         WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $orderBy . ' LIMIT ? OFFSET ?';
$types .= 'ii';
$params[] = $perPage;
$params[] = $offset;

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$grounds = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
if ($grounds) {
    preload_ground_cards(array_column($grounds, 'id'));
}

$availability = null;
if ($date !== '') {
    $availability = [];
    $gids = array_map(fn($g) => (int)$g['id'], $grounds);
    $busyMap = [];
    $blockedSet = [];
    if ($gids !== []) {
        $gidPlaceholders = implode(',', array_fill(0, count($gids), '?'));
        $takenStmt = $conn->prepare(
            "SELECT ground_id, start_time, end_time FROM bookings
             WHERE booking_date = ? AND status != 'cancelled' AND ground_id IN ($gidPlaceholders)"
        );
        $takenTypes = 's' . str_repeat('i', count($gids));
        $takenStmt->bind_param($takenTypes, $date, ...$gids);
        $takenStmt->execute();
        $takenRows = $takenStmt->get_result();
        while ($row = $takenRows->fetch_assoc()) {
            $busyMap[(int)$row['ground_id']][] = [substr($row['start_time'], 0, 5), substr($row['end_time'], 0, 5)];
        }
        $blockedStmt = $conn->prepare(
            "SELECT ground_id FROM blocked_dates WHERE block_date = ? AND ground_id IN ($gidPlaceholders)"
        );
        $blockedTypes = 's' . str_repeat('i', count($gids));
        $blockedStmt->bind_param($blockedTypes, $date, ...$gids);
        $blockedStmt->execute();
        $blockedRows = $blockedStmt->get_result();
        while ($row = $blockedRows->fetch_assoc()) {
            $blockedSet[(int)$row['ground_id']] = true;
        }
    }
    foreach ($grounds as $g) {
        $gid = (int)$g['id'];
        $daySlots = slots_for_day($date, $gid);
        $gTotal = count($daySlots);
        if (isset($blockedSet[$gid])) {
            $free = 0;
        } else {
            // Count slots that are not covered by any booking range.
            $free = 0;
            foreach ($daySlots as $daySlot) {
                $slotStart = substr($daySlot['start'], 0, 5);
                $slotEnd = substr($daySlot['end'], 0, 5);
                $busy = false;
                foreach (($busyMap[$gid] ?? []) as $range) {
                    if ($range[0] < $slotEnd && $range[1] > $slotStart) {
                        $busy = true;
                        break;
                    }
                }
                if (!$busy) {
                    $free++;
                }
            }
        }
        $availability[$gid] = ['free' => $free, 'total' => $gTotal];
    }
}

$countSql = 'SELECT COUNT(*) c FROM grounds g WHERE ' . implode(' AND ', $where);
$countTypes = '';
$countParams = [];
if ($q !== '') {
    $countTypes .= 'ss';
    $countParams[] = '%' . $q . '%';
    $countParams[] = '%' . $q . '%';
}
if ($city !== '') {
    $countTypes .= 's';
    $countParams[] = $city;
}
$cstmt = $conn->prepare($countSql);
if ($countTypes !== '') {
    $cstmt->bind_param($countTypes, ...$countParams);
}
$cstmt->execute();
$total = (int)$cstmt->get_result()->fetch_assoc()['c'];
$totalPages = max(1, (int)ceil($total / $perPage));

function build_query(array $overrides): string
{
    $params = array_merge(
        [
            'q' => trim($_GET['q'] ?? ''),
            'location' => trim($_GET['location'] ?? ''),
            'date' => trim($_GET['date'] ?? ''),
            'slot' => trim($_GET['slot'] ?? ''),
            'sort' => $_GET['sort'] ?? 'price_asc',
        ],
        $overrides
    );
    $params = array_filter($params, fn($v) => $v !== '' && $v !== null);
    return http_build_query($params);
}

function city_label(string $city): string
{
    return $city === 'Kathmandu' ? 'Kathmandu' : ($city === 'Bhaktapur' ? 'Bhaktapur' : 'Lalitpur');
}

// Per-city active counts (same bucket mapping as the filter above) so the
// location select only offers cities that actually have courts, unless one
// is already selected via a shared/bookmarked link.
$cityAvailCounts = [];
$ccRes = $conn->query("SELECT CASE WHEN location LIKE '%Lalitpur%' OR location LIKE '%Patan%' OR location LIKE '%Jawalakhel%' OR location LIKE '%Balkumari%' THEN 'Lalitpur' WHEN location LIKE '%Bhaktapur%' THEN 'Bhaktapur' ELSE 'Kathmandu' END AS b, COUNT(*) AS c FROM grounds WHERE is_active = 1 GROUP BY b");
if ($ccRes) {
    while ($ccRow = $ccRes->fetch_assoc()) {
        $cityAvailCounts[(string)$ccRow['b']] = (int)$ccRow['c'];
    }
}

$page_title = 'Browse Courts';
$page_description = 'Browse all futsal courts in Kathmandu, Bhaktapur, and Lalitpur. Compare prices, amenities, and open slots to book your next game on GoalSpace.';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head reveal">
    <div class="title-back-row">
        <a href="<?php echo base_url('/'); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
        <div>
            <h1 class="page-title">Browse courts</h1>
        </div>
    </div>
    <div class="page-head-meta">
        <span class="courts-count-pill">
            <?php if ($total > count($grounds)): ?>
                <span class="count-long">Showing <?php echo count($grounds); ?> of <?php echo $total; ?> venue<?php echo $total === 1 ? '' : 's'; ?></span>
                <span class="count-short"><?php echo count($grounds); ?>/<?php echo $total; ?></span>
            <?php else: ?>
                <span class="count-long"><?php echo $total; ?> venue<?php echo $total === 1 ? '' : 's'; ?> available</span>
                <span class="count-short"><?php echo $total; ?> venue<?php echo $total === 1 ? '' : 's'; ?></span>
            <?php endif; ?>
        </span>
    </div>
</div>

<div class="courts-toolbar reveal">
    <form method="get" action="<?php echo base_url('courts'); ?>" class="courts-search" data-ajax-results="courtsResults">
        <div class="courts-search-main">
            <div class="search-field sf-query">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="text" id="courtsQ" name="q" placeholder="Search court or area" aria-label="Search court or area" value="<?php echo e($q); ?>" autocomplete="off">
            </div>
            <div class="search-field sf-loc">
                <i class="fa-solid fa-location-dot" aria-hidden="true"></i>
                <select id="courtsLocation" name="location" aria-label="Filter by location">
                    <option value="">All locations</option>
                    <?php foreach ($allowed_cities as $c): ?>
                        <?php if (($cityAvailCounts[$c] ?? 0) > 0 || $city === $c): ?>
                        <option value="<?php echo e($c); ?>" <?php echo $city === $c ? 'selected' : ''; ?>><?php echo e($c); ?></option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="search-field sf-date">
                <i class="fa-regular fa-calendar" aria-hidden="true"></i>
                <input type="date" id="courtsDate" name="date" aria-label="Filter by date" value="<?php echo e($date); ?>" min="<?php echo e(date('Y-m-d')); ?>">
            </div>
            <div class="search-field sf-slot">
                <i class="fa-regular fa-clock" aria-hidden="true"></i>
                <select id="courtsSlot" name="slot" aria-label="Filter by time slot">
                    <option value="">Any time</option>
                    <?php foreach ($slotLabels as $slotKey => $slotName): ?>
                        <option value="<?php echo e($slotKey); ?>" <?php echo $slot === $slotKey ? 'selected' : ''; ?>><?php echo e($slotName); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="search-field sf-sort">
                <i class="fa-solid fa-arrow-down-wide-short" aria-hidden="true"></i>
                <select id="courtsSort" name="sort" aria-label="Sort courts by">
                    <option value="price_asc" <?php echo $sort === 'price_asc' ? 'selected' : ''; ?>>Lowest price</option>
                    <option value="price_desc" <?php echo $sort === 'price_desc' ? 'selected' : ''; ?>>Highest price</option>
                    <option value="name_asc" <?php echo $sort === 'name_asc' ? 'selected' : ''; ?>>Name A to Z</option>
                </select>
            </div>
            
        </div>
    </form>
</div>

<?php
$filterChips = [];
if ($q !== '') {
    $filterChips[] = ['q', 'Search: "' . $q . '"'];
}
if ($city !== '') {
    $filterChips[] = ['location', city_label($city)];
}
if ($slot !== '') {
    $filterChips[] = ['slot', $slotLabels[$slot]];
}
if ($sort !== 'price_asc') {
    $sortLabels = ['price_desc' => 'High to Low', 'name_asc' => 'A to Z'];
    $filterChips[] = ['sort', ($sortLabels[$sort] ?? 'Custom')];
}
?>
<div id="courtsResults">

    <?php if ($filterChips): ?>
        <div class="filter-chips">
            <?php foreach ($filterChips as $chip): ?>
                <a class="fc-chip" href="<?php echo base_url('courts?' . build_query([$chip[0] => ''])); ?>" title="Remove this filter">
                    <?php echo e($chip[1]); ?>
                    <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                </a>
            <?php endforeach; ?>
            <?php if (count($filterChips) > 1): ?>
                <a class="fc-chip fc-chip-clear" href="<?php echo base_url('courts'); ?>">Clear all</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>



    <?php if (!$grounds): ?>
        <?php empty_state('fa-solid fa-futbol', 'No courts found matching your filters', 'Try clearing your location or changing the date or time slot.', grounds_list_url(), 'Clear all filters', 'btn btn-primary btn-sm'); ?>
    <?php else: ?>
        <div class="grid grid-3">
            <?php foreach ($grounds as $ground) { ground_card_html($ground, $availability[(int)$ground['id']] ?? null); } ?>
        </div>

        <?php if ($totalPages > 1): ?>
            <nav class="pagination" aria-label="Courts pages" data-ajax-link="courtsResults">
                <?php if ($page > 1): ?>
                    <a class="page-link" href="<?php echo base_url('courts?' . build_query(['page' => $page - 1])); ?>" aria-label="Previous page"><i class="fa-solid fa-chevron-left"></i></a>
                <?php endif; ?>
                <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                    <a class="page-link <?php echo $i === $page ? 'active' : ''; ?>" href="<?php echo base_url('courts?' . build_query(['page' => $i])); ?>"><?php echo $i; ?></a>
                <?php endfor; ?>
                <?php if ($page < $totalPages): ?>
                    <a class="page-link" href="<?php echo base_url('courts?' . build_query(['page' => $page + 1])); ?>" aria-label="Next page"><i class="fa-solid fa-chevron-right"></i></a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
