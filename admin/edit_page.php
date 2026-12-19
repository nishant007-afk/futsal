<?php
require_once __DIR__ . '/../config/db.php';
require_admin();
require_once __DIR__ . '/../includes/functions.php';

$legal = legal_pages_defaults();

// Only these slugs are editable. An unknown ?slug= used to silently fall back to
// editing "about", so an admin could save the wrong page without noticing - it now
// bounces back to the list with an error instead.
$slug = (string)($_GET['slug'] ?? 'about');
if (!isset($legal[$slug])) {
    set_flash_error(
        'Unknown page.',
        $slug === '' ? 'No page was specified.' : '"' . $slug . '" is not an editable page.',
        'Pick a page from the list.',
        'admin/pages'
    );
    redirect('admin/pages');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_page'])) {
    verify_csrf();
    $resetSlug = (string)($_POST['slug'] ?? '');
    if (!isset($legal[$resetSlug])) {
        set_flash_error('Unknown page.', 'That slug is not one of the editable pages.', 'Pick a page from the list.', 'admin/pages');
        redirect('admin/pages');
    }
    $d = $legal[$resetSlug];
    if (save_page($resetSlug, $d['title'], (string)($d['summary'] ?? ''), (string)($d['body'] ?? ''))) {
        set_flash('success', "'" . $d['title'] . "' reset to its default content.");
    } else {
        set_flash_error('Could not reset the page.', 'The pages table may be missing.', 'Run the database migration, then try again.', 'admin/edit-page?slug=' . urlencode($resetSlug));
    }
    redirect_self();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $postSlug = $_POST['slug'] ?? '';
    $title   = trim($_POST['title'] ?? '');
    $summary = trim($_POST['summary'] ?? '');
    $body    = sanitize_page_body($_POST['body'] ?? '');

    if (!isset($legal[$postSlug])) {
        set_flash_error('Unknown page.', 'The slug you sent was not recognised.', 'Use the editor form.', 'admin/edit-page?slug=' . urlencode($slug));
        redirect('admin/edit-page?slug=' . urlencode($slug));
    }
    if ($title === '' || $body === '') {
        set_flash_error('Missing fields.', 'The title and body are required.', 'Please fill the form and try again.', 'admin/edit-page?slug=' . urlencode($postSlug));
        redirect('admin/edit-page?slug=' . urlencode($postSlug));
    }

    if (save_page($postSlug, $title, $summary, $body)) {
        set_flash('success', "Saved '" . $legal[$postSlug]['title'] . "'.");
    } else {
        set_flash_error('Could not save.', 'The pages table may be missing.', 'Run the database migration, then try again.', 'admin/edit-page?slug=' . urlencode($postSlug));
    }
    redirect('admin/edit-page?slug=' . urlencode($postSlug));
}

$page = page_content($slug);
$title   = is_array($page) && ($page['title'] ?? '') !== '' ? $page['title'] : $legal[$slug]['title'];
$summary = is_array($page) ? ($page['summary'] ?? '') : (string)($legal[$slug]['summary'] ?? '');
$body    = is_array($page) ? ($page['body'] ?? '') : (string)$legal[$slug]['body'];

$page_title = 'Edit: ' . $legal[$slug]['title'];
require __DIR__ . '/../includes/header.php';
?>

<div class="content-hero">
    <div class="title-back-row">
        <a href="<?php echo base_url('admin/pages'); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
        <h1>Edit: <?php echo e($legal[$slug]['title']); ?></h1>
        <?php if (isset($legal[$slug])): ?>
            <a class="btn btn-outline btn-sm" href="<?php echo e(base_url('/' . rawurlencode((string)$slug))); ?>"
               target="_blank" rel="noopener" title="Open the live page in a new tab">
                <i class="fa-solid fa-up-right-from-square" aria-hidden="true"></i> View live page
            </a>
        <?php endif; ?>
    </div>
</div>

<div class="admin-page-body">
<div class="admin-legal-edit-card">
    <form method="post" action="" class="admin-legal-form" novalidate>
        <?php echo csrf_field(); ?>
        <input type="hidden" name="slug" value="<?php echo e($slug); ?>">

        <div class="form-group">
            <div class="input-group floating">
                <input type="text" id="pTitle" name="title" value="<?php echo e($title); ?>" maxlength="150" placeholder=" " required>
                <label for="pTitle">Title <span class="req">*</span></label>
            </div>
        </div>

        <div class="form-group">
            <div class="input-group floating">
                <input type="text" id="pSummary" name="summary" value="<?php echo e($summary); ?>" maxlength="255" placeholder=" ">
                <label for="pSummary">Summary</label>
            </div>
        </div>

        <div class="form-group">
            <label for="pBody">Body (HTML allowed - live preview on the right) <span class="req">*</span></label>
            <div class="editor-split">
                <textarea id="pBody" name="body" rows="24" required spellcheck="false"><?php echo e($body); ?></textarea>
                <div class="editor-preview" id="editorPreview"></div>
            </div>
        </div>

        <div class="form-group">
            <?php /* Reset sits inside the same form: the POST handler branches on
                     reset_page first, so the typed-in fields are ignored and the
                     defaults are written instead. */ ?>
            <button type="submit" class="btn btn-primary" id="savePageBtn"><i class="fa-solid fa-check" aria-hidden="true"></i> Save page</button>
            <a class="btn" href="<?php echo e(base_url('admin/pages')); ?>">Cancel</a>
            <button type="submit" name="reset_page" value="1" id="resetPageBtn" class="btn btn-outline"
                    data-confirm="Reset <?php echo e($legal[$slug]['title']); ?> to its default content?"
                    data-confirm-ok="Reset to defaults">
                <i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Reset to defaults
            </button>
        </div>
    </form>
    <p class="muted small">Tip: <code>&lt;p&gt;</code>, <code>&lt;h2&gt;</code>, <code>&lt;ul&gt;</code>/<code>&lt;li&gt;</code>, <code>&lt;strong&gt;</code>, <code>&lt;a&gt;</code> are supported.</p>
</div>
</div>

<script>
(function () {
    var ta = document.getElementById('pBody');
    var pv = document.getElementById('editorPreview');
    if (!ta || !pv) { return; }
    var links = Array.from(document.querySelectorAll('link[rel="stylesheet"][href*="/assets/css/style"]'));
    function render() {
        var html = (ta.value || '').replace(/<\/?script[^>]*>/gi, '');
        pv.innerHTML = links.map(function (link) {
            return '<link rel="stylesheet" href="' + link.href + '">';
        }).join('')
            + '<div class="prose">' + html + '</div>';
    }
    render();
    ta.addEventListener('input', render);
})();
</script>

<script>
/* Unsaved-changes guard: compare every field against its value on load and ask
   before the tab is unloaded while something differs. The flag is cleared as soon
   as the form is actually submitted (Save) or the reset button is pressed, so a
   successful save or reset never raises the browser prompt. */
(function () {
    var form = document.querySelector('.admin-legal-form');
    if (!form) { return; }

    var fields = ['pTitle', 'pSummary', 'pBody']
        .map(function (id) { return document.getElementById(id); })
        .filter(Boolean);
    var initial = {};
    fields.forEach(function (f) { initial[f.id] = f.value; });
    var dirty = false;

    function checkDirty() {
        dirty = fields.some(function (f) { return f.value !== initial[f.id]; });
    }
    fields.forEach(function (f) { f.addEventListener('input', checkDirty); });

    window.addEventListener('beforeunload', function (e) {
        if (!dirty) { return; }
        e.preventDefault();
        e.returnValue = '';
        return '';
    });

    // Fires only when native validation passed and the page is really leaving.
    form.addEventListener('submit', function () { dirty = false; });

    // Reset goes through core.js's confirm modal, which submits with
    // form.submit() and skips the submit event - clear on the click instead.
    var resetBtn = document.getElementById('resetPageBtn');
    if (resetBtn) {
        resetBtn.addEventListener('click', function () { dirty = false; });
    }
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
