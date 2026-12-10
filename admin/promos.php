<?php
require_once __DIR__ . '/../config/db.php';
require_admin();

$managers = $conn->query('SELECT id, name, email FROM users WHERE role = "manager" ORDER BY name ASC')->fetch_all(MYSQLI_ASSOC);

// Handle status toggle
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_promo'])) {
    verify_csrf();
    $id = (int)$_POST['toggle_promo'];
    $stmt = $conn->prepare('UPDATE promo_codes SET is_active = 1 - is_active WHERE id = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt->close();
    set_flash('success', 'Promo code status updated.');
    redirect('admin/promos');
}

// Handle delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_promo'])) {
    verify_csrf();
    $id = (int)$_POST['delete_promo'];
    $stmt = $conn->prepare('DELETE FROM promo_codes WHERE id = ?');
    $stmt->bind_param('i', $id);
    if ($stmt->execute()) {
        set_flash('success', 'Promo code deleted.');
    }
    $stmt->close();
    redirect('admin/promos');
}

// Handle create promo
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_promo'])) {
    verify_csrf();
    $code = strtoupper(trim((string)($_POST['code'] ?? '')));
    $target_scope = trim((string)($_POST['target_scope'] ?? 'all'));
    $manager_id = ($target_scope === 'specific') ? (int)($_POST['manager_id'] ?? 0) : null;
    if ($manager_id === 0) {
        $manager_id = null;
    }
    $discount_type = trim((string)($_POST['discount_type'] ?? 'percent'));
    $discount_value = max(0.01, (float)($_POST['discount_value'] ?? 0));
    $min_total = max(0, (float)($_POST['min_total'] ?? 0));
    $max_uses = max(0, (int)($_POST['max_uses'] ?? 0));
    $starts_at = trim((string)($_POST['starts_at'] ?? '')) ?: null;
    $expires_at = trim((string)($_POST['expires_at'] ?? '')) ?: null;

    $errors = [];
    if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) {
        $errors[] = 'Code must be 3-40 characters using letters, numbers, dash or underscore.';
    }
    if (!in_array($discount_type, ['percent', 'flat'], true)) {
        $errors[] = 'Invalid discount type.';
    } elseif ($discount_type === 'percent' && ($discount_value <= 0 || $discount_value > 90)) {
        $errors[] = 'Percentage discount must be between 1% and 90%.';
    } elseif ($discount_type === 'flat' && $discount_value <= 0) {
        $errors[] = 'Flat discount must be greater than 0.';
    }
    if ($starts_at && $expires_at && $expires_at < $starts_at) {
        $errors[] = 'Expiry date must be on or after start date.';
    }

    if ($errors) {
        set_flash_error('Could not create promo code.', implode(' ', $errors), 'Please correct the fields and try again.', 'admin/promos');
    } else {
        $chk = $conn->prepare('SELECT id FROM promo_codes WHERE code = ?');
        $chk->bind_param('s', $code);
        $chk->execute();
        if ($chk->get_result()->num_rows > 0) {
            $chk->close();
            set_flash_error('Code already exists.', 'A promo code with this exact text is already registered.', 'Choose a different code name.', 'admin/promos');
        } else {
            $chk->close();
            $stmt = $conn->prepare('INSERT INTO promo_codes (manager_id, code, discount_type, discount_value, min_total, max_uses, starts_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->bind_param('issddiss', $manager_id, $code, $discount_type, $discount_value, $min_total, $max_uses, $starts_at, $expires_at);
            if ($stmt->execute()) {
                set_flash('success', 'Promo code ' . $code . ' created successfully.');
            } else {
                set_flash_error('Database error.', 'Could not save promo code.', 'Try again later.', 'admin/promos');
            }
            $stmt->close();
        }
    }
    redirect('admin/promos');
}

// Filter and search
$scopeFilter = in_array($_GET['scope'] ?? '', ['all', 'platform', 'manager'], true) ? $_GET['scope'] : 'all';
$search = trim((string)($_GET['search'] ?? ''));

$sql = 'SELECT p.*, u.name AS manager_name, u.email AS manager_email
        FROM promo_codes p
        LEFT JOIN users u ON u.id = p.manager_id
        WHERE 1=1';
$params = [];
$types = '';

if ($scopeFilter === 'platform') {
    $sql .= ' AND p.manager_id IS NULL';
} elseif ($scopeFilter === 'manager') {
    $sql .= ' AND p.manager_id IS NOT NULL';
}

if ($search !== '') {
    $sql .= ' AND (p.code LIKE ? OR u.name LIKE ? OR u.email LIKE ?)';
    $sLike = '%' . $search . '%';
    $params[] = $sLike;
    $params[] = $sLike;
    $params[] = $sLike;
    $types .= 'sss';
}

$sql .= ' ORDER BY p.id DESC';

$stmt = $conn->prepare($sql);
if ($params) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$promos = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

// Stats
$totalPromos = count($promos);
$activeCount = count(array_filter($promos, fn($p) => in_array(promo_status($p)['key'], ['active', 'expiring'], true)));
$totalUses = array_sum(array_column($promos, 'used_count'));

$page_title = 'Promo codes · Admin';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
    <div class="title-back-row">
        <a href="<?php echo base_url('admin/dashboard'); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
        <h1 class="page-title">Platform promo codes</h1>
    </div>
    <div class="actions">
        <button type="button" class="btn btn-primary btn-sm" id="openCreatePromoBtn">
            <i class="fa-solid fa-plus"></i> Create promo code
        </button>
    </div>
</div>

<div class="stat-grid tight mb-20">
    <div class="stat reveal">
        <div class="stat-icon"><i class="fa-solid fa-ticket"></i></div>
        <h3>Total promo codes</h3>
        <p class="stat-amount"><?php echo $totalPromos; ?></p>
        <span class="muted"><?php echo $activeCount; ?> currently active</span>
    </div>
    <div class="stat reveal">
        <div class="stat-icon"><i class="fa-solid fa-chart-line"></i></div>
        <h3>Total redemptions</h3>
        <p class="stat-amount"><?php echo number_format($totalUses, 0); ?></p>
        <span class="muted">Redeemed across bookings</span>
    </div>
    <div class="stat reveal">
        <div class="stat-icon"><i class="fa-solid fa-building"></i></div>
        <h3>Managers registered</h3>
        <p class="stat-amount"><?php echo count($managers); ?></p>
        <span class="muted">Eligible for partner codes</span>
    </div>
</div>

<div class="court-location-pills" role="tablist" aria-label="Filter promos" style="margin-bottom: 20px;">
    <a class="loc-pill<?php echo $scopeFilter === 'all' ? ' active' : ''; ?>" href="<?php echo qs_url('admin/promos', ['scope' => 'all']); ?>">
        <span>All promos</span>
    </a>
    <a class="loc-pill<?php echo $scopeFilter === 'platform' ? ' active' : ''; ?>" href="<?php echo qs_url('admin/promos', ['scope' => 'platform']); ?>">
        <span>Platform-wide (all venues)</span>
    </a>
    <a class="loc-pill<?php echo $scopeFilter === 'manager' ? ' active' : ''; ?>" href="<?php echo qs_url('admin/promos', ['scope' => 'manager']); ?>">
        <span>Manager-specific</span>
    </a>
</div>

<div class="courts-toolbar reveal mb-16">
    <form method="get" action="<?php echo base_url('admin/promos'); ?>" class="courts-search">
        <div class="toolbar-flex-main">
            <div class="search-field sf-grow">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="text" name="search" placeholder="Search promo code or manager" value="<?php echo e($search); ?>" autocomplete="off" aria-label="Search promo codes">
            </div>
            <?php if ($scopeFilter !== 'all'): ?>
                <input type="hidden" name="scope" value="<?php echo e($scopeFilter); ?>">
            <?php endif; ?>
            <div class="toolbar-actions">
                <button type="submit" class="btn btn-outline btn-sm">Search</button>
                <?php if ($search !== ''): ?>
                    <a href="<?php echo qs_url('admin/promos', ['search' => '']); ?>" class="btn btn-ghost btn-sm">Clear</a>
                <?php endif; ?>
            </div>
        </div>
    </form>
</div>

<div class="table-wrap reveal">
    <table class="data-table">
        <thead>
            <tr>
                <th>Code</th>
                <th>Scope</th>
                <th>Discount</th>
                <th>Conditions</th>
                <th>Uses</th>
                <th>Status</th>
                <th style="text-align:right;">Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!$promos): ?>
                <tr>
                    <td colspan="7" class="empty-cell" style="text-align:center; padding:32px 16px;">
                        <i class="fa-solid fa-ticket muted" style="font-size:28px; display:block; margin-bottom:8px;"></i>
                        No promo codes found matching your criteria.
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($promos as $p): ?>
                    <tr>
                        <td data-label="Code">
                            <strong class="font-mono" style="font-size:14px; letter-spacing:0.04em; color:var(--brand);"><?php echo e($p['code']); ?></strong>
                        </td>
                        <td data-label="Scope">
                            <?php if ($p['manager_id'] === null): ?>
                                <span class="badge badge-info" style="font-size:11px; font-weight:600;"><i class="fa-solid fa-globe"></i> All Managers (Platform)</span>
                            <?php else: ?>
                                <span style="font-size:13px; font-weight:500; color:var(--ink);"><i class="fa-solid fa-store muted"></i> <?php echo e($p['manager_name'] ?: 'Manager #' . $p['manager_id']); ?></span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Discount">
                            <strong style="color:var(--ink);">
                                <?php if ($p['discount_type'] === 'percent'): ?>
                                    <?php echo (float)$p['discount_value']; ?>% off
                                <?php else: ?>
                                    Rs <?php echo number_format((float)$p['discount_value'], 0); ?> off
                                <?php endif; ?>
                            </strong>
                        </td>
                        <td data-label="Conditions" style="font-size:12.5px; color:var(--ink-2); line-height:1.4;">
                            <?php if ((float)$p['min_total'] > 0): ?>
                                <div>Min spend: Rs <?php echo number_format((float)$p['min_total'], 0); ?></div>
                            <?php endif; ?>
                            <?php if ($p['starts_at'] || $p['expires_at']): ?>
                                <div>Valid: <?php echo $p['starts_at'] ? date('M j', strtotime($p['starts_at'])) : 'Anytime'; ?> &ndash; <?php echo $p['expires_at'] ? date('M j, Y', strtotime($p['expires_at'])) : 'Ongoing'; ?></div>
                            <?php endif; ?>
                            <?php if (!(float)$p['min_total'] && !$p['starts_at'] && !$p['expires_at']): ?>
                                <span class="muted">No restrictions</span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Uses" style="font-variant-numeric:tabular-nums; font-size:13px;">
                            <strong><?php echo (int)$p['used_count']; ?></strong>
                            <?php if ((int)$p['max_uses'] > 0): ?>
                                <span class="muted">/ <?php echo (int)$p['max_uses']; ?> max</span>
                            <?php else: ?>
                                <span class="muted">(unlimited)</span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Status">
                            <?php /* Shared promo_status(): an expired/depleted code must not
                                 read "Active" just because its is_active flag is still 1
                                 (the manager page already uses this helper). */
                                  $st = promo_status($p);
                                  $stCls = ['ok' => 'badge-success', 'warn' => 'badge-warning', 'muted' => 'badge-muted'][$st['tone']] ?? 'badge-muted';
                                  $stIcon = ['ok' => 'fa-circle-check', 'warn' => 'fa-triangle-exclamation', 'muted' => 'fa-circle-pause'][$st['tone']] ?? 'fa-circle-pause'; ?>
                            <span class="badge <?php echo $stCls; ?>"><i class="fa-solid <?php echo $stIcon; ?>"></i> <?php echo e($st['label']); ?></span>
                        </td>
                        <td data-label="" style="text-align:right;">
                            <div style="display:inline-flex; align-items:center; gap:6px;">
                                <form method="post" action="<?php echo base_url('admin/promos'); ?>" style="display:inline; margin:0;">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="toggle_promo" value="<?php echo (int)$p['id']; ?>">
                                    <button type="submit" class="btn btn-outline btn-xs" <?php echo in_array($st['key'], ['expired', 'depleted'], true) ? 'disabled title="Expired or depleted codes cannot be reactivated"' : 'title="' . ((int)$p['is_active'] === 1 ? 'Pause code' : 'Activate code') . '"'; ?>>
                                        <?php if ((int)$p['is_active'] === 1): ?>
                                            <i class="fa-solid fa-pause"></i> Pause
                                        <?php else: ?>
                                            <i class="fa-solid fa-play"></i> Activate
                                        <?php endif; ?>
                                    </button>
                                </form>
                                <form method="post" action="<?php echo base_url('admin/promos'); ?>" style="display:inline; margin:0;">
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="delete_promo" value="<?php echo (int)$p['id']; ?>">
                                    <button type="submit" class="btn btn-outline btn-xs text-danger" title="Delete promo"
                                            data-confirm="Delete promo code <?php echo e(addslashes($p['code'])); ?>? Players will no longer be able to use it."
                                            data-confirm-title="Delete promo code?"
                                            data-confirm-ok="Delete"
                                            data-confirm-cancel="Cancel">
                                        <i class="fa-solid fa-trash-can"></i>
                                    </button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<!-- Modal: Create Promo Code with Conditions -->
<div id="createPromoModal" class="modal-wrap" style="display:none;" data-modal-backdrop>
    <div class="modal" role="dialog" aria-labelledby="createPromoTitle" style="max-width:520px;">
        <div class="modal-head">
            <h2 id="createPromoTitle"><i class="fa-solid fa-ticket"></i> Create Promo Code</h2>
        </div>
        <form method="post" action="<?php echo base_url('admin/promos'); ?>">
            <?php echo csrf_field(); ?>
            <div class="modal-body" style="padding:18px 22px; display:flex; flex-direction:column; gap:14px;">
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                    <div class="form-group">
                        <label for="pCode" style="display:block; font-weight:600; font-size:13px; margin-bottom:4px;">Promo Code <span style="color:var(--danger)">*</span></label>
                        <input type="text" id="pCode" name="code" placeholder="e.g. KICKOFF20" required maxlength="40" class="input font-mono" style="width:100%; text-transform:uppercase; height:42px;">
                        <span class="muted" style="font-size:11.5px;">Letters, numbers, dash or underscore</span>
                    </div>

                    <div class="form-group">
                        <label for="pScope" style="display:block; font-weight:600; font-size:13px; margin-bottom:4px;">Target / Scope</label>
                        <select id="pScope" name="target_scope" class="input" style="width:100%; height:42px;">
                            <option value="all">Platform-wide (All venues)</option>
                            <option value="specific">Specific Manager / Partner</option>
                        </select>
                    </div>
                </div>

                <div class="form-group" id="managerSelectWrap" style="display:none;">
                    <label for="pManager" style="display:block; font-weight:600; font-size:13px; margin-bottom:4px;">Select Manager</label>
                    <select id="pManager" name="manager_id" class="input" style="width:100%;">
                        <option value="0">-- Choose a manager --</option>
                        <?php foreach ($managers as $mgr): ?>
                            <option value="<?php echo (int)$mgr['id']; ?>"><?php echo e($mgr['name']); ?> (<?php echo e($mgr['email']); ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                    <div class="form-group">
                        <label for="pType" style="display:block; font-weight:600; font-size:13px; margin-bottom:4px;">Discount Type</label>
                        <select id="pType" name="discount_type" class="input" style="width:100%;">
                            <option value="percent">Percentage (%)</option>
                            <option value="flat">Flat Amount (Rs)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="pValue" style="display:block; font-weight:600; font-size:13px; margin-bottom:4px;">Discount Value</label>
                        <input type="number" id="pValue" name="discount_value" placeholder="e.g. 15" min="1" step="0.5" required class="input" style="width:100%;">
                    </div>
                </div>

                <div style="border-top:1px solid var(--line); padding-top:10px;">
                    <span style="font-size:12.5px; font-weight:600; color:var(--ink-2); display:block; margin-bottom:10px;">
                        <i class="fa-solid fa-sliders"></i> Conditions &amp; Rules
                    </span>

                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
                        <div class="form-group">
                            <label for="pMinTotal" style="display:block; font-weight:600; font-size:12px; margin-bottom:4px;">Min Booking (Rs)</label>
                            <input type="number" id="pMinTotal" name="min_total" placeholder="0 = no minimum" min="0" step="50" class="input" style="width:100%;">
                        </div>
                        <div class="form-group">
                            <label for="pMaxUses" style="display:block; font-weight:600; font-size:12px; margin-bottom:4px;">Usage Limit</label>
                            <input type="number" id="pMaxUses" name="max_uses" placeholder="0 = unlimited" min="0" step="1" class="input" style="width:100%;">
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-top:10px;">
                        <div class="form-group">
                            <label for="pStarts" style="display:block; font-weight:600; font-size:12px; margin-bottom:4px;">Valid From Date</label>
                            <input type="date" id="pStarts" name="starts_at" class="input" style="width:100%;">
                        </div>
                        <div class="form-group">
                            <label for="pExpires" style="display:block; font-weight:600; font-size:12px; margin-bottom:4px;">Valid Until Date</label>
                            <input type="date" id="pExpires" name="expires_at" class="input" style="width:100%;">
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-foot" style="padding:14px 22px; display:flex; justify-content:flex-end; gap:8px;">
                <button type="button" class="btn btn-outline btn-sm" id="closeCreatePromoBtn">Cancel</button>
                <button type="submit" name="create_promo" value="1" class="btn btn-primary btn-sm"><i class="fa-solid fa-check"></i> Create Promo</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var modal = document.getElementById('createPromoModal');
    var openBtn = document.getElementById('openCreatePromoBtn');
    var closeBtn = document.getElementById('closeCreatePromoBtn');
    var scope = document.getElementById('pScope');
    var mgrWrap = document.getElementById('managerSelectWrap');
    function openModal() { if (modal) modal.style.display = 'flex'; }
    function closeModal() { if (modal) modal.style.display = 'none'; }
    if (openBtn) openBtn.addEventListener('click', openModal);
    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    if (modal) modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
    if (scope && mgrWrap) scope.addEventListener('change', function () {
        mgrWrap.style.display = scope.value === 'specific' ? 'block' : 'none';
    });
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
