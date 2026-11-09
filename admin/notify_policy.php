<?php
// Admin tool: announce a legal-page update to users.
// Sends ONE combined email + ONE in-app notification per recipient (never one email per page).
// The same-day guard (saved as setting('policy_notice_sent')) prevents accidental duplicate sends.
require_once __DIR__ . '/../config/db.php';
require_admin();
require_once __DIR__ . '/../includes/functions.php';

/**
 * Recipient preview for ?count=1&scope=..., identical to the one on
 * admin/announce.php (that file is a page, so the helper is repeated here
 * rather than shared). Prepared statement, same 500-recipient run cap that
 * notify_policy_update() applies.
 */
function policy_scope_count(string $scope): int
{
    global $conn;
    $roleMap = ['admins' => 'admin', 'managers' => 'manager', 'users' => 'user'];
    $sql = 'SELECT COUNT(*) c FROM users';
    $role = $roleMap[$scope] ?? '';
    if ($role !== '') {
        $sql .= ' WHERE role = ?';
    }
    $stmt = $conn->prepare($sql);
    if ($role !== '') {
        $stmt->bind_param('s', $role);
    }
    $stmt->execute();
    $n = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0);
    return min(500, $n);
}

// Recipient count preview: JSON answered before any HTML is emitted.
if (isset($_GET['count'])) {
    $countScope = trim((string)($_GET['scope'] ?? 'all'));
    if (!in_array($countScope, ['all', 'admins', 'managers', 'users'], true)) {
        $countScope = 'all';
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['count' => policy_scope_count($countScope)]);
    exit;
}

$legal = [
    'privacy' => 'Privacy Policy',
    'terms'   => 'Terms of Service',
    'about'   => 'About GoalSpace',
    'help'    => 'Help and Support',
    'contact' => 'Contact',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $slugs  = array_values((array)($_POST['slugs'] ?? []));
    $scope  = $_POST['scope'] ?? 'admins';
    $force  = !empty($_POST['force']);

    $validScopes = ['all', 'admins', 'managers', 'users'];
    $invalid = array_diff($slugs, array_keys($legal));

    if (!empty($invalid) || !in_array($scope, $validScopes, true)) {
        set_flash_error('Invalid selection.', 'One of your choices was not recognised.', 'Please use the form below.', 'admin/notify_policy.php');
    } elseif (empty($slugs)) {
        set_flash_error('Nothing selected.', 'No pages were selected.', 'Choose the pages you updated.', 'admin/notify_policy.php');
    } else {
        $already = setting('policy_notice_sent') === date('Y-m-d');
        if ($already && !$force) {
            set_flash_error(
                'Already sent today.',
                'A notice was already sent today (' . setting('policy_notice_sent') . ').',
                'Check "Force resend" if you really want to send another.',
                'admin/notify_policy.php'
            );
        } else {
            $n = notify_policy_update($slugs, date('F j, Y'), $scope);
            save_setting('policy_notice_sent', date('Y-m-d'));
            set_flash('success', $n > 0
                ? "Notified $n user(s). Each received one combined email and one in-app notification."
                : 'No users matched that scope.');
        }
    }
    redirect('admin/notify_policy.php');
}

$page_title = 'Announce Policy Update';
require __DIR__ . '/../includes/header.php';
?>

<div class="content-hero">
    <div class="title-back-row">
        <a href="<?php echo base_url('admin/dashboard.php'); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
        <h1>Broadcasts &amp; announcements</h1>
    </div>
    <div class="hero-subtext">
        <p class="muted"><strong>When to use:</strong> Run this after you update legal pages in <code>pages/page.php</code>.</p>
        <p class="muted"><strong>What happens:</strong> Each recipient gets one combined message (every selected page in a single email) and one notification in their tab.</p>
    </div>
</div>

<nav class="subtabs" aria-label="Broadcast type">
    <a class="subtab" href="<?php echo base_url('admin/announce.php'); ?>"><i class="fa-solid fa-bullhorn" aria-hidden="true"></i> General announcement</a>
    <a class="subtab is-active" href="<?php echo base_url('admin/notify_policy.php'); ?>" aria-current="page"><i class="fa-solid fa-file-pen" aria-hidden="true"></i> Policy update notice</a>
</nav>

<form method="post" action="" id="policyForm" novalidate data-count-url="<?php echo e(base_url('admin/notify_policy.php')); ?>">
    <?php echo csrf_field(); ?>
    <div class="form-group">
        <strong>Pages that were updated <span class="req">*</span></strong>
        <?php foreach ($legal as $slug => $label): ?>
            <div class="tick-row">
                <label for="slug_<?php echo e($slug); ?>" class="tick-label"><?php echo e($label); ?></label>
                <?php /* KEPT (removed per request): every checkbox carried `required`, and a
                       required checkbox means "must be checked" - the browser refused to submit
                       unless ALL five pages were ticked, which contradicts "Choose the pages you
                       updated". The onsubmit check below asks for at least one instead, and the
                       empty($slugs) branch in the POST handler is the server-side backstop. */ ?>
                <input type="checkbox" name="slugs[]" value="<?php echo e($slug); ?>" id="slug_<?php echo e($slug); ?>">
            </div>
        <?php endforeach; ?>
        <p class="field-error" id="slugError" hidden><i class="fa-solid fa-circle-exclamation"></i> Choose at least one page to include in the notice.</p>
    </div>

    <div class="form-group" role="radiogroup" aria-labelledby="scopeLabel">
        <strong id="scopeLabel">Send to</strong>
        <div class="scope-options">
            <label class="scope-row">
                <input type="radio" name="scope" value="all" checked>
                <span class="scope-label"><i class="fa-solid fa-users"></i> All users (default)</span>
            </label>
            <label class="scope-row">
                <input type="radio" name="scope" value="admins">
                <span class="scope-label"><i class="fa-solid fa-shield-halved"></i> Admins only</span>
            </label>
            <label class="scope-row">
                <input type="radio" name="scope" value="managers">
                <span class="scope-label"><i class="fa-solid fa-store"></i> Managers only</span>
            </label>
            <label class="scope-row">
                <input type="radio" name="scope" value="users">
                <span class="scope-label"><i class="fa-solid fa-futbol"></i> Players only</span>
            </label>
        </div>
    </div>

    <div class="form-group">
        <div class="tick-row">
            <label for="force" class="tick-label">Force resend (ignores the same-day guard)</label>
            <input type="checkbox" name="force" value="1" id="force">
        </div>
    </div>

    <style>
    .tick-row { display: flex; align-items: center; padding: 6px 0; }
    .tick-row label { flex: 0 0 200px; text-align: left; cursor: default; }
    /* checkbox hugs its label: with margin-left:auto the boxes floated at the
       far right of the full-width row, leaving a ~1000px void per row */
    .tick-row input { margin-left: 16px; cursor: pointer; }
    .tick-row input:focus {
        outline: none !important;
        box-shadow: none !important;
        border-color: inherit !important;
    }
    .tick-row input:focus-visible {
        outline: 2px solid #4a90d9 !important;
        outline-offset: 1px !important;
        box-shadow: none !important;
    }
    .tick-row:hover, .tick-row:focus-within { background: transparent; }
    .tick-row label:hover { background: transparent; color: inherit; }
    .field-error[hidden] { display: none; }
    /* Scope radios as cards - same markup and classes as admin/announce.php so the
       two broadcast screens look like one feature. */
    .scope-options {
        display: grid;
        grid-template-columns: 1fr 1fr;
        gap: 8px;
        margin-top: 6px;
    }
    .scope-row {
        display: flex;
        align-items: center;
        gap: 8px;
        padding: 10px 12px;
        border: 1px solid var(--line);
        border-radius: var(--r-md);
        cursor: pointer;
        background: var(--bg-soft);
        transition: all 0.15s ease;
    }
    .scope-row:hover {
        border-color: var(--brand);
        background: var(--bg);
    }
    .scope-row input[type="radio"] {
        margin: 0;
        accent-color: var(--brand);
        cursor: pointer;
    }
    .scope-row .scope-label {
        font-size: 0.9rem;
        font-weight: 500;
        color: var(--ink);
        display: flex;
        align-items: center;
        gap: 6px;
    }
    .policy-send-row {
        display: flex;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
    }
    .audience-badge {
        font-size: 0.82rem;
        font-weight: 600;
        padding: 3px 9px;
        border-radius: 999px;
        background: var(--brand-soft);
        color: var(--brand-700);
        border: 1px solid var(--brand);
        display: inline-flex;
        align-items: center;
        gap: 5px;
    }
    .hero-subtext { display: flex; flex-direction: column; gap: 10px; margin-top: 8px; }
    /* KEPT (removed per request): border-left: 3px solid var(--brand) on .hero-subtext p -
       the same accent bar removed from the message cards, cookie box and FAQ answers.
       The tinted panel still separates each block. */
    .hero-subtext p { margin: 0; padding: 10px 14px; background: var(--bg-soft); border: 1px solid var(--line); border-radius: 8px; }
    .hero-subtext p strong { color: var(--ink); }
    @media (max-width: 540px) {
        .scope-options { grid-template-columns: 1fr; }
    }
    </style>

    <div class="policy-send-row">
        <button type="submit" id="policySend" class="btn btn-primary"
                data-confirm="Send this notice? This cannot be undone.">
            <i class="fa-solid fa-paper-plane"></i> Send notice
        </button>
        <span class="audience-badge" id="policyCountBadge" aria-live="polite"><i class="fa-solid fa-users"></i> Counting recipients…</span>
    </div>
</form>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var form = document.getElementById('policyForm');
    var sendBtn = document.getElementById('policySend');
    var errEl = document.getElementById('slugError');
    var countBadge = document.getElementById('policyCountBadge');
    var countBaseUrl = form ? (form.getAttribute('data-count-url') || '') : '';
    if (!form || !sendBtn) { return; }

    function slugsChecked() {
        return !!form.querySelector('input[name="slugs[]"]:checked');
    }
    function showSlugError() {
        if (errEl) {
            errEl.hidden = false;
            errEl.scrollIntoView({ block: 'nearest' });
        }
    }
    function hideSlugError() {
        if (errEl) { errEl.hidden = true; }
    }

    // Native submit (Enter key, no JS modal involved).
    form.addEventListener('submit', function (e) {
        if (!slugsChecked()) {
            e.preventDefault();
            showSlugError();
        } else {
            hideSlugError();
        }
    });

    /* core.js answers its data-confirm modal with form.submit(), which skips the
       submit event entirely - so the check also has to run on the click itself,
       before the event reaches the document-level confirm listener. */
    sendBtn.addEventListener('click', function (e) {
        if (!slugsChecked()) {
            e.preventDefault();
            e.stopPropagation();
            showSlugError();
        } else {
            hideSlugError();
        }
    });

    form.querySelectorAll('input[name="slugs[]"]').forEach(function (cb) {
        cb.addEventListener('change', function () {
            if (slugsChecked()) { hideSlugError(); }
        });
    });

    function currentScope() {
        var sel = form.querySelector('input[name="scope"]:checked');
        return sel ? sel.value : 'all';
    }
    function updateCount() {
        if (!countBadge || !countBaseUrl) { return; }
        sendBtn.setAttribute('data-confirm', 'Send this notice? This cannot be undone.');
        countBadge.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Counting recipients…';
        fetch(countBaseUrl + '?count=1&scope=' + encodeURIComponent(currentScope()), { credentials: 'same-origin' })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                var n = (data && typeof data.count === 'number') ? data.count : 0;
                countBadge.innerHTML = '<i class="fa-solid fa-users"></i> ' + n + ' recipient' + (n === 1 ? '' : 's');
                sendBtn.setAttribute('data-confirm', 'Send this notice to ' + n + ' user' + (n === 1 ? '' : 's') + '? This cannot be undone.');
            })
            .catch(function () {
                countBadge.innerHTML = '<i class="fa-solid fa-users"></i> Recipient count unavailable';
            });
    }

    form.querySelectorAll('input[name="scope"]').forEach(function (r) {
        r.addEventListener('change', updateCount);
    });
    updateCount();
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
