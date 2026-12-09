<?php
require_once __DIR__ . '/../config/db.php';
require_admin();
require_once __DIR__ . '/../includes/functions.php';

$legal = legal_pages_defaults();

// Restore a page to the static defaults in legal_pages_defaults(). Only offered
// for pages that actually differ from the defaults (see $modified below).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_page'])) {
    verify_csrf();
    $resetSlug = (string)$_POST['reset_page'];
    if (!isset($legal[$resetSlug])) {
        set_flash_error(
            'Unknown page.',
            'That slug is not one of the editable pages.',
            'Pick a page from the list.',
            'admin/pages'
        );
    } else {
        $d = $legal[$resetSlug];
        // Deleting the override row is the true reset: page_content() then
        // falls back to the static defaults, and the list status returns to
        // "Using defaults" instead of Modified forever.
        $del = $conn->prepare('DELETE FROM pages WHERE slug = ?');
        $resetOk = false;
        if ($del) {
            $del->bind_param('s', $resetSlug);
            $resetOk = $del->execute();
            $del->close();
        }
        if ($resetOk) {
            set_flash('success', "'" . $d['title'] . "' reset to its default content.");
        } else {
            set_flash_error(
                'Could not reset the page.',
                'The pages table may be missing.',
                'Run the database migration, then try again.',
                'admin/pages'
            );
        }
    }
    redirect_self();
}

$page_title = 'Legal Pages';
require __DIR__ . '/../includes/header.php';
?>

<div class="content-hero">
    <div class="title-back-row">
        <a href="<?php echo base_url('admin/dashboard'); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
        <h1>Legal pages</h1>
    </div>
</div>

<div class="admin-legal-list">
    <h2>Pages</h2>
    <div class="table-wrap">
    <table class="admin-table">
        <thead>
            <tr>
                <th>Slug</th>
                <th>Label</th>
                <th>Status</th>
                <th class="actions">Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($legal as $slug => $default): ?>
                <?php
                $live = page_content($slug);
                $liveAt = is_array($live) ? ($live['updated_at'] ?? '') : '';
                $modified = $liveAt !== ''
                    && ($live['title'] !== $default['title']
                        || ($live['summary'] ?? '') !== ($default['summary'] ?? '')
                        || sanitize_page_body((string)($live['body'] ?? '')) !== sanitize_page_body((string)($default['body'] ?? '')));
                ?>
                <tr>
                    <td data-label="Slug"><?php echo e($slug); ?></td>
                    <td data-label="Label"><?php echo e($default['title']); ?></td>
                    <td data-label="Status"><?php echo $modified ? ('Modified ' . e(date('M j, Y', strtotime($liveAt)))) : '<span class="muted">Using defaults</span>'; ?></td>
                    <td class="actions" data-label="">
                        <a class="btn btn-sm" href="<?php echo e(base_url('admin/edit-page?slug=' . urlencode($slug))); ?>">Edit</a>
                        <a class="btn btn-sm" href="<?php echo e(base_url('/' . rawurlencode((string)$slug))); ?>"
                           target="_blank" rel="noopener" title="View the live page in a new tab">
                            <i class="fa-solid fa-up-right-from-square" aria-hidden="true"></i> View live
                        </a>
                        <?php if ($modified): ?>
                            <?php echo post_action_form(
                                '',
                                'reset_page',
                                $slug,
                                '<i class="fa-solid fa-rotate-left" aria-hidden="true"></i> Reset to defaults',
                                'btn btn-outline btn-sm',
                                'Reset ' . $default['title'] . ' to its default content?',
                                'Reset ' . $default['title'] . ' to defaults'
                            ); ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
