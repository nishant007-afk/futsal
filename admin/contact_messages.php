<?php
require_once __DIR__ . '/../config/db.php';
require_admin();

// Bulk resolve / delete of the ticked rows. "Resolve selected" submits
// natively, so it carries its own bulk_resolve marker; core.js confirms the
// delete button via form.submit(), which drops the clicked button's name/value,
// so a bulk POST without bulk_resolve means bulk delete (`ids[]` is the
// reliable payload either way).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['bulk_resolve']) || isset($_POST['bulk_delete']) || isset($_POST['ids']))) {
    verify_csrf();
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])), fn($v) => $v > 0)));
    if (!$ids) {
        set_flash_error(
            'Select at least one message first.',
            'Tick the checkboxes next to the messages you want to action.',
            'Refresh the messages list and try again.',
            'admin/contact_messages.php'
        );
    } else {
        $in = implode(',', array_fill(0, count($ids), '?'));
        if (isset($_POST['bulk_resolve'])) {
            $stmt = $conn->prepare('UPDATE contact_messages SET is_resolved = 1 WHERE id IN (' . $in . ')');
            $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
            if ($stmt->execute()) {
                $touched = $stmt->affected_rows;
                set_flash('success', 'Marked ' . $touched . ' message' . ($touched === 1 ? '' : 's') . ' as resolved.');
            } else {
                set_flash_error('Could not resolve the selected messages.', 'Nothing was changed.', 'Refresh the messages list and try again.', 'admin/contact_messages.php');
            }
        } else {
            $stmt = $conn->prepare('DELETE FROM contact_messages WHERE id IN (' . $in . ')');
            $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
            if ($stmt->execute()) {
                $deleted = $stmt->affected_rows;
                set_flash('success', 'Deleted ' . $deleted . ' message' . ($deleted === 1 ? '' : 's') . '.');
            } else {
                set_flash_error('Could not delete the selected messages.', 'Nothing was removed.', 'Refresh the messages list and try again.', 'admin/contact_messages.php');
            }
        }
    }
    redirect_self();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['resolve_msg'])) {
    verify_csrf();
    $id = (int)$_POST['resolve_msg'];
    $stmt = $conn->prepare('UPDATE contact_messages SET is_resolved = 1 WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    set_flash('success', 'Message marked as resolved.');
    redirect_self();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_msg'])) {
    verify_csrf();
    $id = (int)$_POST['delete_msg'];
    $stmt = $conn->prepare('DELETE FROM contact_messages WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    set_flash('success', 'Message deleted.');
    redirect_self();
}

$filter = $_GET['filter'] ?? 'all';
if (!in_array($filter, ['all', 'open', 'resolved', 'login_locked'], true)) {
    $filter = 'all';
}
$f_search = trim((string)($_GET['search'] ?? ''));
if (mb_strlen($f_search) > 60) { $f_search = mb_substr($f_search, 0, 60); }

$where = ['1=1'];
$params = [];
$types = '';
if ($filter === 'open') {
    $where[] = 'is_resolved = 0';
} elseif ($filter === 'resolved') {
    $where[] = 'is_resolved = 1';
} elseif ($filter === 'login_locked') {
    $where[] = 'topic = "login_locked"';
}
if ($f_search !== '') {
    $where[] = '(name LIKE ? OR email LIKE ? OR subject LIKE ? OR message LIKE ?)';
    $like = '%' . $f_search . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $types .= 'ssss';
}

$sql = 'SELECT * FROM contact_messages WHERE ' . implode(' AND ', $where) . ' ORDER BY is_resolved ASC, id DESC';
$stmt = $conn->prepare($sql);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$allMessages = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// Export carries the active tab and search query, so it exports the same set
// the list shows (minus pagination - the export is the complete filtered list).
if (isset($_GET['export'])) {
    $topicLabelsExport = [
        'general' => 'General', 'booking' => 'Booking', 'account' => 'Account',
        'manager' => 'Manager', 'feedback' => 'Feedback', 'login_locked' => 'Login locked',
    ];
    $csv = [['ID', 'Name', 'Email', 'Topic', 'Subject', 'Message', 'Resolved', 'User ID', 'Created At']];
    foreach ($allMessages as $m) {
        $csv[] = [
            (int)$m['id'],
            $m['name'],
            $m['email'],
            $topicLabelsExport[$m['topic']] ?? $m['topic'],
            $m['subject'],
            $m['message'],
            $m['is_resolved'] ? 'Yes' : 'No',
            (int)$m['user_id'],
            $m['created_at'],
        ];
    }
    export_csv($csv, 'contact-messages.csv');
}

// KEPT (removed per request): the "All (n)" tab read count($messages), which is the
// size of the *active* filter - so on ?filter=open the "All" tab advertised the open
// count. These are the real per-view totals, straight from the table, so each tab
// states how many rows it will actually show. Prepared like the query above, because
// ->get_result() only exists on a statement - $conn->query() already hands back a
// mysqli_result.
$stmt = $conn->prepare(
    'SELECT COUNT(*) AS all_n,
            COALESCE(SUM(is_resolved = 0), 0) AS open_n,
            COALESCE(SUM(is_resolved = 1), 0) AS resolved_n,
            COALESCE(SUM(topic = "login_locked"), 0) AS locked_n
     FROM contact_messages'
);
$stmt->execute();
$msgCounts = $stmt->get_result()->fetch_assoc() ?: [];
$msgCounts += ['all_n' => 0, 'open_n' => 0, 'resolved_n' => 0, 'locked_n' => 0];

$perPage = 10;
$totalMsgs = count($allMessages);
$totalPages = max(1, (int)ceil($totalMsgs / $perPage));
$page = max(1, (int)($_GET['page'] ?? 1));
if ($page > $totalPages) { $page = $totalPages; }
$messages = array_slice($allMessages, ($page - 1) * $perPage, $perPage);

$topicLabels = [
    'general' => 'General',
    'booking' => 'Booking',
    'account' => 'Account',
    'manager' => 'Manager',
    'feedback' => 'Feedback',
    'login_locked' => 'Login locked',
];

$exportQs = $_GET;
unset($exportQs['page']);
$exportQs['export'] = 1;

$page_title = 'Contact Messages';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head dash-page-head has-export">
    <a href="<?php echo base_url('admin/dashboard.php'); ?>" class="page-back-arrow" data-back aria-label="Back to dashboard"><i class="fa-solid fa-arrow-left"></i></a>
    <div class="dash-head-main">
        <h1 class="page-title">Contact Messages</h1>
        <div class="actions">
            <a href="<?php echo e(base_url('admin/contact_messages.php?' . http_build_query($exportQs))); ?>" class="btn btn-outline btn-sm btn-export"><i class="fa-solid fa-file-csv" aria-hidden="true"></i> Export CSV</a>
        </div>
    </div>
</div>

<?php /* KEPT (removed per request): All / Open / Login locked used to sit in the same
        .actions row as Export CSV as `btn btn-outline btn-sm`, with the active one
        flipped to btn-primary. That put a view filter and a real action in the same
        group and gave the active filter no container to sit in. Export CSV now stands
        alone in .actions, and the views are a .subtabs tab group below - the same
        component admin/announce.php already uses.
        (Update: ?filter=resolved - which the backend always supported - is now
        surfaced as a "Resolved" tab too.) */ ?>
<nav class="subtabs" aria-label="Message views">
    <a class="subtab<?php echo $filter === 'all' ? ' is-active' : ''; ?>" href="<?php echo e(qs_url('admin/contact_messages.php', ['filter' => ''])); ?>"<?php echo $filter === 'all' ? ' aria-current="page"' : ''; ?>>
        <i class="fa-solid fa-layer-group" aria-hidden="true"></i> All <span class="subtab-count"><?php echo (int)$msgCounts['all_n']; ?></span>
    </a>
    <a class="subtab<?php echo $filter === 'open' ? ' is-active' : ''; ?>" href="<?php echo e(qs_url('admin/contact_messages.php', ['filter' => 'open'])); ?>"<?php echo $filter === 'open' ? ' aria-current="page"' : ''; ?>>
        <i class="fa-solid fa-envelope-open" aria-hidden="true"></i> Open <span class="subtab-count"><?php echo (int)$msgCounts['open_n']; ?></span>
    </a>
    <a class="subtab<?php echo $filter === 'resolved' ? ' is-active' : ''; ?>" href="<?php echo e(qs_url('admin/contact_messages.php', ['filter' => 'resolved'])); ?>"<?php echo $filter === 'resolved' ? ' aria-current="page"' : ''; ?>>
        <i class="fa-solid fa-circle-check" aria-hidden="true"></i> Resolved <span class="subtab-count"><?php echo (int)$msgCounts['resolved_n']; ?></span>
    </a>
    <a class="subtab<?php echo $filter === 'login_locked' ? ' is-active' : ''; ?>" href="<?php echo e(qs_url('admin/contact_messages.php', ['filter' => 'login_locked'])); ?>"<?php echo $filter === 'login_locked' ? ' aria-current="page"' : ''; ?>>
        <i class="fa-solid fa-lock" aria-hidden="true"></i> Login locked <span class="subtab-count"><?php echo (int)$msgCounts['locked_n']; ?></span>
    </a>
</nav>

<div class="courts-toolbar reveal">
    <form method="get" action="<?php echo base_url('admin/contact_messages.php'); ?>" class="courts-search">
        <div class="toolbar-flex-main">
            <input type="hidden" name="filter" value="<?php echo e($filter); ?>">
            <div class="search-field sf-grow">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="text" name="search" placeholder="Search sender, email, subject or message..." value="<?php echo e($f_search); ?>" autocomplete="off" aria-label="Search messages">
            </div>
            <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
            <?php if ($f_search !== ''): ?>
                <a href="<?php echo e(qs_url('admin/contact_messages.php', ['search' => ''])); ?>" class="btn btn-outline btn-sm">Clear</a>
            <?php endif; ?>
        </div>
    </form>
</div>

<?php if (!$allMessages): ?>
    <div class="empty reveal"><span class="big"><i class="fa-regular fa-envelope-open"></i></span><h3>No contact messages</h3><p>Messages from the contact form will appear here.</p></div>
<?php else: ?>
    <?php /* KEPT (removed per request): the card was built from the shared .mbooking
            primitives (.mbooking-head / .mbooking-meta / .mbooking-side), so the sender
            name, email, user id and timestamp sat in a column to the right of the body
            text while the resolve and delete buttons sat in a third column with a
            128px min-width each. It now uses its own .msgcard shell: subject, then the
            metadata directly beneath it, and a compact icon-button group in the
            top-right. The .mbooking primitives are untouched - bookings_table_html()
            still renders those, so restyling them here would have moved the booking
            cards too. */ ?>
    <?php /* Bulk resolve/delete. The per-card resolve/delete buttons submit their own
             (hidden) forms rendered below via the HTML form="" attribute, so no <form>
             is nested inside this bulk form - nesting one would make the parser drop
             the inner form tag and leak that card's action into the bulk submission. */ ?>
    <form class="bulk-form" method="post" action="<?php echo base_url('admin/contact_messages.php'); ?>">
        <?php echo csrf_field(); ?>
        <label class="bulk-select-all" style="display:inline-flex; align-items:center; gap:8px; margin:0 0 12px; font-size:13.5px; font-weight:600; cursor:pointer;">
            <input type="checkbox" class="bulk-all"> Select all
        </label>
        <div class="msgcards reveal">
            <?php foreach ($messages as $m):
                $mName    = $m['name'] !== '' ? $m['name'] : 'Anonymous';
                $mTopic   = $topicLabels[$m['topic']] ?? ucfirst($m['topic']);
                $mSubject = $m['subject'] !== '' ? $m['subject'] : 'No subject';
                $mWhen    = date('M j, Y g:i A', strtotime($m['created_at']));
                // Only offer Reply when the stored address is still a valid mailto target.
                $mReply = filter_var($m['email'], FILTER_VALIDATE_EMAIL)
                    ? 'mailto:' . rawurlencode($m['email']) . '?subject=' . rawurlencode('Re: ' . $mSubject)
                    : '';
            ?>
                <article class="msgcard<?php echo $m['is_resolved'] ? '' : ' is-open'; ?>">
                    <div class="msgcard-head">
                        <input type="checkbox" class="bulk-check" name="ids[]" value="<?php echo (int)$m['id']; ?>" aria-label="Select message: <?php echo e($mSubject); ?>" style="margin-top:3px; flex-shrink:0;">
                        <div class="msgcard-id">
                            <h3 class="msgcard-subject"><?php echo e($mSubject); ?></h3>
                            <div class="msgcard-meta">
                                <span class="msgcard-topic"><?php echo e($mTopic); ?></span>
                                <span><i class="fa-solid fa-user" aria-hidden="true"></i> <?php echo e($mName); ?></span>
                                <span><i class="fa-solid fa-envelope" aria-hidden="true"></i> <?php echo e($m['email']); ?></span>
                                <span><i class="fa-regular fa-clock" aria-hidden="true"></i> <?php echo e($mWhen); ?></span>
                                <?php if ($m['user_id']): ?>
                                    <span><i class="fa-solid fa-id-card" aria-hidden="true"></i>
                                        <?php if (filter_var($m['email'], FILTER_VALIDATE_EMAIL)): ?>
                                            <a href="<?php echo e(base_url('admin/users.php?search=' . rawurlencode($m['email']))); ?>">User #<?php echo (int)$m['user_id']; ?></a>
                                        <?php else: ?>
                                            User #<?php echo (int)$m['user_id']; ?>
                                        <?php endif; ?>
                                    </span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php /* Icon-only tools. The tooltip is drawn from aria-label via
                                content: attr(aria-label), so the bubble and the accessible
                                name can never drift apart. Each button points at its own
                                (hidden) form outside the bulk form via form="". */ ?>
                        <div class="msgcard-tools">
                            <span class="badge <?php echo $m['is_resolved'] ? 'badge-confirmed' : 'badge-pending'; ?>"><?php echo $m['is_resolved'] ? 'Resolved' : 'Open'; ?></span>
                            <?php if ($mReply !== ''): ?>
                                <a class="msgcard-tool msgcard-tool--reply" href="<?php echo e($mReply); ?>"
                                   aria-label="Reply to <?php echo e($mName); ?>"><i class="fa-solid fa-reply" aria-hidden="true"></i></a>
                            <?php endif; ?>
                            <?php if (!$m['is_resolved']): ?>
                                <button type="submit" form="msg-res-<?php echo (int)$m['id']; ?>" class="msgcard-tool msgcard-tool--resolve" aria-label="Mark as resolved"><i class="fa-solid fa-check" aria-hidden="true"></i></button>
                            <?php endif; ?>
                            <button type="submit" form="msg-del-<?php echo (int)$m['id']; ?>" class="msgcard-tool msgcard-tool--danger" data-confirm="Delete this message?" data-confirm-title="Delete message" data-confirm-ok="Yes, delete" data-confirm-cancel="Cancel" aria-label="Delete message"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
                        </div>
                    </div>
                    <p class="msgcard-body"><?php echo e($m['message']); ?></p>
                </article>
            <?php endforeach; ?>
        </div>
        <div class="bulk-bar" hidden>
            <span class="bulk-count">0 selected</span>
            <button type="submit" name="bulk_resolve" value="1" class="btn btn-outline" aria-label="Mark selected messages as resolved"><i class="fa-solid fa-check"></i> Resolve selected</button>
            <button type="submit" name="bulk_delete" value="1" class="btn btn-danger" data-confirm="Delete the selected messages? This cannot be undone." data-confirm-title="Delete messages" aria-label="Delete selected messages"><i class="fa-solid fa-trash"></i> Delete selected</button>
        </div>
    </form>

    <?php /* Per-row action forms live OUTSIDE the bulk form (see note above); the
             visible card buttons point at them with the form="" attribute. */ ?>
    <div hidden>
        <?php foreach ($messages as $m): ?>
            <?php if (!$m['is_resolved']): ?>
                <form method="post" action="<?php echo base_url('admin/contact_messages.php'); ?>" id="msg-res-<?php echo (int)$m['id']; ?>">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="resolve_msg" value="<?php echo (int)$m['id']; ?>">
                </form>
            <?php endif; ?>
            <form method="post" action="<?php echo base_url('admin/contact_messages.php'); ?>" id="msg-del-<?php echo (int)$m['id']; ?>">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="delete_msg" value="<?php echo (int)$m['id']; ?>">
            </form>
        <?php endforeach; ?>
    </div>

    <?php echo pagination_html(fn($p) => qs_url('admin/contact_messages.php', ['page' => $p]), $page, $totalPages, 'Message pages'); ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
