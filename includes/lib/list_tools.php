<?php
// Shared list-page tools for admin/manager tables.
// Keeps pagination, sorting, date-range filters and post-action redirects
// consistent across every list page instead of each page re-inventing them.

/**
 * PRG (post/redirect/get) back to the EXACT url the form came from, so filters,
 * search terms, the active tab and the page number all survive an action.
 * Usage: after handling a POST, call redirect_self() instead of redirect('admin/x').
 */
function redirect_self(): void
{
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    if ($uri === '' || $uri[0] !== '/') {
        $uri = '/' . ltrim($uri, '/');
    }
    redirect($uri);
}

/**
 * Build a URL on the current script with overridden query params.
 * - Any param set to '' or null is removed.
 * - When $over touches any filter key (not page/sort/dir), the page param is
 *   dropped so a new filter always starts at page 1.
 * - export/export_excel params are always stripped.
 *
 * $path: relative script path, e.g. 'admin/bookings'
 */
function qs_url(string $path, array $over = [], array $filterKeys = ['page', 'sort', 'dir', 'q', 'search', 'status', 'payment', 'view', 'range', 'from', 'to', 'role', 'filter', 'ground', 'rating']): string
{
    $q = $_GET;
    $overKeys = array_keys($over);
    if (array_intersect($overKeys, $filterKeys) && !array_key_exists('page', $over)) {
        unset($q['page']);
    }
    $q = array_merge($q, $over);
    foreach ($q as $k => $v) {
        if ($v === '' || $v === null) {
            unset($q[$k]);
        }
    }
    unset($q['export'], $q['export_excel']);
    if (isset($q['page']) && (int)$q['page'] <= 1) {
        unset($q['page']);
    }
    return base_url($path) . ($q ? '?' . http_build_query($q) : '');
}

/**
 * Pagination with ellipsis window (1 … 4 5 [6] 7 8 … 99) instead of printing
 * every page number.
 *
 * $urlFor: callable(int $page): string
 * $ajaxTarget: element id to enable data-ajax-link swapping (optional)
 */
function pagination_html(callable $urlFor, int $page, int $totalPages, string $ariaLabel = 'Pages', string $ajaxTarget = ''): string
{
    if ($totalPages <= 1) {
        return '';
    }
    $page = max(1, min($page, $totalPages));
    $ajax = $ajaxTarget !== '' ? ' data-ajax-link="' . e($ajaxTarget) . '"' : '';

    $h = '<nav class="pagination" aria-label="' . e($ariaLabel) . '"' . $ajax . '>';
    if ($page > 1) {
        $h .= '<a class="page-link" href="' . e($urlFor($page - 1)) . '" aria-label="Previous page"><i class="fa-solid fa-chevron-left"></i></a>';
    }

    $window = array_unique(array_merge([1, $totalPages], range(max(1, $page - 1), min($totalPages, $page + 1))));
    sort($window);
    $prev = 0;
    foreach ($window as $p) {
        if ($p - $prev > 1) {
            $h .= '<span class="page-link page-ellipsis" aria-hidden="true">&hellip;</span>';
        }
        $current = $p === $page;
        $h .= '<a class="page-link' . ($current ? ' active' : '') . '"'
            . ($current ? ' aria-current="page"' : '')
            . ' href="' . e($urlFor($p)) . '">' . $p . '</a>';
        $prev = $p;
    }

    if ($page < $totalPages) {
        $h .= '<a class="page-link" href="' . e($urlFor($page + 1)) . '" aria-label="Next page"><i class="fa-solid fa-chevron-right"></i></a>';
    }
    $h .= '</nav>';
    return $h;
}

/** Read ?sort / ?dir safely against an allow-list. Returns [key, dir('asc'|'desc')]. */
function current_sort(array $allowed, string $default = ''): array
{
    $key = (string)($_GET['sort'] ?? $default);
    if (!in_array($key, $allowed, true)) {
        $key = $default;
    }
    $dir = strtolower((string)($_GET['dir'] ?? '')) === 'desc' ? 'desc' : 'asc';
    return [$key, $dir];
}

/**
 * Sort $rows in place using the current ?sort/?dir.
 * $valueFns: map of sort-key => callable(row): mixed (the value to sort by).
 */
function apply_sort(array &$rows, array $valueFns, array $allowed, string $default = ''): void
{
    [$key, $dir] = current_sort($allowed, $default);
    if ($key === '' || !isset($valueFns[$key])) {
        return;
    }
    $fn = $valueFns[$key];
    usort($rows, function ($a, $b) use ($fn, $dir) {
        $va = $fn($a);
        $vb = $fn($b);
        $cmp = (is_numeric($va) && is_numeric($vb)) ? ($va <=> $vb) : strnatcmp((string)$va, (string)$vb);
        return $dir === 'desc' ? -$cmp : $cmp;
    });
}

/**
 * Render a clickable, accessible <th> that toggles sort direction.
 * $urlFor: callable(array $over): string — returns a URL with the given query overrides.
 */
function sort_th(string $label, string $key, array $allowed, callable $urlFor, string $default = '', string $class = ''): string
{
    [$curKey, $curDir] = current_sort($allowed, $default);
    $isSorted = ($curKey === $key);
    $newDir = ($isSorted && $curDir === 'asc') ? 'desc' : 'asc';
    $aria = $isSorted ? ' aria-sort="' . ($curDir === 'asc' ? 'ascending' : 'descending') . '"' : '';
    $icon = $isSorted
        ? ($curDir === 'asc' ? 'fa-sort-up' : 'fa-sort-down')
        : 'fa-sort';
    $cls = trim('sortable ' . ($isSorted ? 'sorted ' : '') . $class);
    return '<th' . $aria . ' class="' . e($cls) . '">'
        . '<a class="sort-link" href="' . e($urlFor(['sort' => $key, 'dir' => $newDir])) . '">'
        . e($label) . ' <i class="fa-solid ' . $icon . '" aria-hidden="true"></i>'
        . '<span class="sr-only">Sort by ' . e($label) . '</span></a></th>';
}

/**
 * Resolve a date range from query params.
 * Supports presets via ?range=today|7|30|90 and custom ?from=YYYY-MM-DD&to=YYYY-MM-DD.
 * Returns [from, to, range] where from/to are '' when unfiltered.
 */
function resolve_date_range(): array
{
    $today = date('Y-m-d');
    $range = (string)($_GET['range'] ?? '');
    $from = trim((string)($_GET['from'] ?? ''));
    $to = trim((string)($_GET['to'] ?? ''));

    if (in_array($range, ['today', '7', '30', '90'], true)) {
        $to = $today;
        $from = $range === 'today' ? $today : date('Y-m-d', strtotime('-' . ((int)$range - 1) . ' days'));
        return [$from, $to, $range];
    }
    $range = '';
    $valid = function ($d) {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
            return false;
        }
        $dt = DateTime::createFromFormat('Y-m-d', $d);
        return $dt && $dt->format('Y-m-d') === $d;
    };
    if (!$valid($from)) { $from = ''; }
    if (!$valid($to)) { $to = ''; }
    if ($from !== '' && $to !== '' && $from > $to) {
        [$from, $to] = [$to, $from];
    }
    return [$from, $to, $range];
}

/**
 * Keep only rows whose $field (Y-m-d string) falls inside [from, to].
 * Empty bounds mean open-ended. $rows are filtered (not sorted) so the caller
 * keeps control of ordering.
 */
function filter_rows_by_date(array $rows, string $field, string $from, string $to): array
{
    if ($from === '' && $to === '') {
        return $rows;
    }
    return array_values(array_filter($rows, function ($r) use ($field, $from, $to) {
        $v = (string)($r[$field] ?? '');
        if ($v === '') {
            return false;
        }
        if ($from !== '' && $v < $from) {
            return false;
        }
        if ($to !== '' && $v > $to) {
            return false;
        }
        return true;
    }));
}

/**
 * Toolbar HTML: preset chips (All / Today / 7 / 30 days) + custom from/to inputs.
 * $urlFor: callable(array $over): string
 */
function date_range_toolbar(callable $urlFor, string $from, string $to, string $range, string $ajaxTarget = '', bool $showCustom = true): string
{
    $today = date('Y-m-d');
    if ($range === 'today') { $from = $today; $to = $today; }
    $isSet = ($from !== '' || $to !== '');
    $chips = [
        '' => 'All time',
        'today' => 'Today',
        '7' => 'Last 7 days',
        '30' => 'Last 30 days',
    ];
    $active = $range;
    if ($active === '' && $isSet && !in_array($range, array_keys($chips), true)) {
        $active = 'custom';
    }

    $h = '<div class="date-range-bar">';
    $h .= '<div class="view-tabs date-range-chips" role="group" aria-label="Date range presets">';
    foreach ($chips as $val => $label) {
        $isActive = ($active === $val) || ($val === '' && $active === '' && !$isSet);
        $h .= '<a class="view-tab' . ($isActive ? ' active' : '') . '" href="'
            . e($urlFor(['range' => $val, 'from' => '', 'to' => ''])) . '"'
            . ($ajaxTarget !== '' ? ' data-ajax-link="' . e($ajaxTarget) . '"' : '')
            . '>' . e($label) . '</a>';
    }
    $h .= '</div>';
    if ($showCustom) {
    $h .= '<form method="get" action="' . e($urlFor([])) . '" class="date-range-form">';
    // carry current sort/tab params that are not range-related
    foreach ($_GET as $k => $v) {
        if (in_array($k, ['range', 'from', 'to', 'page', 'export', 'export_excel'], true)) {
            continue;
        }
        if ($v === '' || $v === null) {
            continue;
        }
        $h .= '<input type="hidden" name="' . e((string)$k) . '" value="' . e((string)$v) . '">';
    }
    $h .= '<label class="sr-only" for="drFrom">From date</label>';
    $h .= '<input class="dr-input" type="date" id="drFrom" name="from" value="' . e($from) . '">';
    $h .= '<span class="dr-sep" aria-hidden="true">&ndash;</span>';
    $h .= '<label class="sr-only" for="drTo">To date</label>';
    $h .= '<input class="dr-input" type="date" id="drTo" name="to" value="' . e($to) . '">';
    $h .= '<button type="submit" class="btn btn-outline btn-sm">Apply</button>';
    if ($isSet) {
        $h .= '<a href="' . e($urlFor(['range' => '', 'from' => '', 'to' => ''])) . '" class="btn btn-outline btn-sm">Clear</a>';
    }
    $h .= '</form>';
    }
    $h .= '</div>';
    return $h;
}
