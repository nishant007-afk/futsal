<?php
require_once __DIR__ . '/../config/db.php';
require_manager();

$errors = [];

/**
 * Shared validation for the create and edit forms (same rules, one source).
 * Returns ['errors' => [...], 'clean' => [...]] where 'clean' holds normalised
 * string values so flash_form() can repopulate either form. $in['code'] is only
 * passed when creating: an existing code is immutable, so there is nothing to
 * re-check once it is in the table.
 */
function promo_validate(array $in): array
{
    $errors = [];
    $clean = [
        'discount_type' => (string)($in['discount_type'] ?? 'percent'),
        'discount_value' => (string)(float)($in['discount_value'] ?? 0),
        'min_total' => (string)(float)($in['min_total'] ?? 0),
        'max_uses' => (string)(int)($in['max_uses'] ?? 0),
        'starts_at' => trim((string)($in['starts_at'] ?? '')),
        'expires_at' => trim((string)($in['expires_at'] ?? '')),
    ];

    if (array_key_exists('code', $in)) {
        $code = strtoupper(trim((string)$in['code']));
        $clean['code'] = $code;
        if (!preg_match('/^[A-Z0-9_-]{3,40}$/', $code)) {
            $errors['code'] = 'Code must be 3-40 characters using letters, numbers, dash or underscore.';
        }
    }

    $discount_type = $clean['discount_type'];
    $discount_value = (float)$clean['discount_value'];
    $min_total = (float)$clean['min_total'];
    $max_uses = (int)$clean['max_uses'];
    $starts_at = $clean['starts_at'] !== '' ? $clean['starts_at'] : null;
    $expires_at = $clean['expires_at'] !== '' ? $clean['expires_at'] : null;

    if (!in_array($discount_type, ['percent', 'flat'], true)) {
        $errors['discount_type'] = 'Discount type is invalid.';
    } else {
        if ($discount_type === 'percent' && ($discount_value <= 0 || $discount_value > 90)) {
            $errors['discount_value'] = 'Percent discount must be between 1 and 90 (100% free codes are not allowed).';
        } elseif ($discount_type === 'flat' && $discount_value <= 0) {
            $errors['discount_value'] = 'Flat discount must be greater than 0.';
        }
    }
    if ($min_total < 0) {
        $errors['min_total'] = 'Minimum total can\'t be a negative amount.';
    }
    if ($max_uses < 0) {
        $errors['max_uses'] = 'Max uses can\'t be negative.';
    }
    if ($starts_at !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $starts_at)) {
        $errors['starts_at'] = 'Start date must use YYYY-MM-DD format.';
    }
    if ($expires_at !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expires_at)) {
        $errors['expires_at'] = 'End date must use YYYY-MM-DD format.';
    }
    if ($starts_at && $expires_at && $expires_at < $starts_at) {
        $errors['expires_at'] = 'End date must be on or after the start date.';
    }

    return ['errors' => $errors, 'clean' => $clean];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_promo'])) {
    verify_csrf();
    $res = promo_validate([
        'code' => $_POST['code'] ?? '',
        'discount_type' => $_POST['discount_type'] ?? 'percent',
        'discount_value' => $_POST['discount_value'] ?? 0,
        'min_total' => $_POST['min_total'] ?? 0,
        'max_uses' => $_POST['max_uses'] ?? 0,
        'starts_at' => $_POST['starts_at'] ?? '',
        'expires_at' => $_POST['expires_at'] ?? '',
    ]);
    $errors = $res['errors'];
    $clean = $res['clean'];
    $code = $clean['code'];

    if ($errors) {
        flash_form($errors, $clean);
    } else {
        $discount_type = $clean['discount_type'];
        $discount_value = (float)$clean['discount_value'];
        $min_total = (float)$clean['min_total'];
        $max_uses = (int)$clean['max_uses'];
        $starts_at = $clean['starts_at'] !== '' ? $clean['starts_at'] : null;
        $expires_at = $clean['expires_at'] !== '' ? $clean['expires_at'] : null;
        $stmt = $conn->prepare('INSERT INTO promo_codes (manager_id, code, discount_type, discount_value, min_total, max_uses, starts_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->bind_param('issddiss', $_SESSION['user_id'], $code, $discount_type, $discount_value, $min_total, $max_uses, $starts_at, $expires_at);
        if ($stmt->execute()) {
            set_flash('success', 'Promo code created successfully.');
        } else {
        set_flash_error(
            'That promo code already exists.',
            'Each code must be unique on the platform.',
            'Pick a different code and try again.',
            'manager/promos'
        );
        }
    }
    redirect('manager/promos');
}

// Editing keeps the code itself fixed (players may already hold it), so this
// updates everything else. Scoped to the owner twice over: the lookup and the
// UPDATE both carry manager_id.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_promo'])) {
    verify_csrf();
    $id = (int)($_POST['promo_id'] ?? 0);
    $stmt = $conn->prepare('SELECT code FROM promo_codes WHERE id = ? AND manager_id = ?');
    $stmt->bind_param('ii', $id, $_SESSION['user_id']);
    $stmt->execute();
    $mine = $stmt->get_result()->fetch_assoc();
    if (!$mine) {
        set_flash_error(
            'We couldn\'t find that promo code.',
            'It may have been deleted, or it isn\'t linked to your account.',
            'Refresh your promo list to see what you can manage.',
            'manager/promos'
        );
        redirect('manager/promos');
    }

    $res = promo_validate([
        'discount_type' => $_POST['discount_type'] ?? 'percent',
        'discount_value' => $_POST['discount_value'] ?? 0,
        'min_total' => $_POST['min_total'] ?? 0,
        'max_uses' => $_POST['max_uses'] ?? 0,
        'starts_at' => $_POST['starts_at'] ?? '',
        'expires_at' => $_POST['expires_at'] ?? '',
    ]);
    if ($res['errors']) {
        flash_form($res['errors'], $res['clean']);
        redirect('manager/promos?edit=' . $id);
    }

    $clean = $res['clean'];
    $discount_type = $clean['discount_type'];
    $discount_value = (float)$clean['discount_value'];
    $min_total = (float)$clean['min_total'];
    $max_uses = (int)$clean['max_uses'];
    $starts_at = $clean['starts_at'] !== '' ? $clean['starts_at'] : null;
    $expires_at = $clean['expires_at'] !== '' ? $clean['expires_at'] : null;
    $stmt = $conn->prepare(
        'UPDATE promo_codes SET discount_type = ?, discount_value = ?, min_total = ?, max_uses = ?, starts_at = ?, expires_at = ?
         WHERE id = ? AND manager_id = ?'
    );
    $stmt->bind_param('sddissii', $discount_type, $discount_value, $min_total, $max_uses, $starts_at, $expires_at, $id, $_SESSION['user_id']);
    if ($stmt->execute()) {
        set_flash('success', 'Promo code updated successfully.');
    } else {
        set_flash_error('Could not update that promo code.', 'The database rejected the change.', 'Try again.', 'manager/promos?edit=' . $id);
    }
    redirect_self();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['toggle_promo'])) {
    verify_csrf();
    $id = (int)$_POST['toggle_promo'];
    $stmt = $conn->prepare('UPDATE promo_codes SET is_active = 1 - is_active WHERE id = ? AND manager_id = ?');
    $stmt->bind_param('ii', $id, $_SESSION['user_id']);
    $stmt->execute();
    set_flash('success', 'Promo code updated.');
    redirect('manager/promos');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_promo'])) {
    verify_csrf();
    $id = (int)$_POST['delete_promo'];
    $stmt = $conn->prepare('DELETE FROM promo_codes WHERE id = ? AND manager_id = ?');
    $stmt->bind_param('ii', $id, $_SESSION['user_id']);
    $stmt->execute();
    set_flash('success', 'Promo code deleted.');
    redirect('manager/promos');
}

$promos = manager_promo_codes((int)$_SESSION['user_id']);
$today = date('Y-m-d');
$errors = form_errors();
$old = form_old();

// Summary counters above the table. Derived from the same rows the table renders,
// using the shared promo_status() so the two can never disagree.
$promoStats = manager_promo_stats((int)$_SESSION['user_id'], $promos, $today);

// Optional code search (?q=...). Stats above stay all-codes; only the table filters.
$q = trim((string)($_GET['q'] ?? ''));
$shownPromos = $promos;
if ($q !== '') {
    $shownPromos = array_values(array_filter($promos, static function ($p) use ($q) {
        return stripos((string)$p['code'], $q) !== false;
    }));
}

// ?edit=<id> -> the same form, prefilled, for updating an existing code.
$editingPromo = null;
if (isset($_GET['edit'])) {
    $editId = (int)$_GET['edit'];
    $stmt = $conn->prepare('SELECT * FROM promo_codes WHERE id = ? AND manager_id = ?');
    $stmt->bind_param('ii', $editId, $_SESSION['user_id']);
    $stmt->execute();
    $editingPromo = $stmt->get_result()->fetch_assoc();
    if (!$editingPromo) {
        set_flash_error(
            'We couldn\'t find that promo code.',
            'It may have been removed, or it isn\'t linked to your account.',
            'Refresh your promo list to see what you can manage.',
            'manager/promos'
        );
        redirect('manager/promos');
    }
}

// ?usage=<id> -> which bookings actually redeemed this code.
$usagePromo = null;
$usageRows = [];
$usageTotal = 0;
$usageShown = 0;
$usageDiscount = 0.0;
$usageFuture = 0;
if (isset($_GET['usage'])) {
    $usageId = (int)$_GET['usage'];
    $stmt = $conn->prepare('SELECT * FROM promo_codes WHERE id = ? AND manager_id = ?');
    $stmt->bind_param('ii', $usageId, $_SESSION['user_id']);
    $stmt->execute();
    $usagePromo = $stmt->get_result()->fetch_assoc();
    if (!$usagePromo) {
        set_flash_error(
            'We couldn\'t find that promo code.',
            'It may have been removed, or it isn\'t linked to your account.',
            'Refresh your promo list to see what you can manage.',
            'manager/promos'
        );
        redirect('manager/promos');
    }
    $usageId = (int)$usagePromo['id'];

    $stmt = $conn->prepare(
        'SELECT COUNT(*) c,
                COALESCE(SUM(b.discount), 0) d,
                COALESCE(SUM(CASE WHEN b.status != "cancelled" AND b.booking_date >= CURDATE() THEN 1 ELSE 0 END), 0) f
         FROM bookings b
         INNER JOIN grounds g ON g.id = b.ground_id AND g.manager_id = ?
         WHERE b.promo_id = ?'
    );
    $stmt->bind_param('ii', $_SESSION['user_id'], $usageId);
    $stmt->execute();
    $sumRow = $stmt->get_result()->fetch_assoc();
    $usageTotal = (int)($sumRow['c'] ?? 0);
    $usageDiscount = (float)($sumRow['d'] ?? 0);
    $usageFuture = (int)($sumRow['f'] ?? 0);

    // 51 rows: the extra one only tells us whether a "more" line is needed.
    $stmt = $conn->prepare(
        'SELECT b.id, b.booking_ref, b.booking_date, b.start_time, b.end_time, b.total_price, b.discount,
                b.status, b.payment_status, b.created_at,
                u.name AS user_name, u.email AS user_email, g.name AS ground_name
         FROM bookings b
         INNER JOIN grounds g ON g.id = b.ground_id AND g.manager_id = ?
         LEFT JOIN users u ON u.id = b.user_id
         WHERE b.promo_id = ?
         ORDER BY b.created_at DESC, b.id DESC
         LIMIT 51'
    );
    $stmt->bind_param('ii', $_SESSION['user_id'], $usageId);
    $stmt->execute();
    $allUsage = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $usageShown = min($usageTotal, count($allUsage));
    $usageRows = array_slice($allUsage, 0, 50);
}

$page_title = $usagePromo ? 'Promo usage'
    : ($editingPromo ? 'Edit promo code' : 'Promo codes');
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head">
    <div class="title-back-row">
        <?php if ($editingPromo || $usagePromo): ?>
            <a href="<?php echo qs_url('manager/promos', ['edit' => '', 'usage' => '']); ?>" class="page-back-arrow" aria-label="Back to promo codes"><i class="fa-solid fa-arrow-left"></i></a>
        <?php else: ?>
            <a href="<?php echo base_url('manager/dashboard'); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
        <?php endif; ?>
        <h1 class="page-title"><?php echo $usagePromo ? 'Promo redemptions' : ($editingPromo ? 'Edit promo code' : 'My promo codes'); ?></h1>
        <?php if ($usagePromo || $editingPromo): ?>
            <span class="promo-chip promo-chip--page"><?php echo e($usagePromo ? $usagePromo['code'] : $editingPromo['code']); ?></span>
        <?php endif; ?>
    </div>
</div>

<?php if ($usagePromo): ?>
<!-- ======================= REDEMPTION DETAIL (?usage=) ======================= -->
<div class="promo-usage reveal">
    <div class="promo-stats" role="group" aria-label="Redemption summary">
        <div class="promo-stat">
            <span class="promo-stat-label">Redemptions</span>
            <strong class="promo-stat-value"><?php echo number_format($usageTotal); ?></strong>
        </div>
        <div class="promo-stat">
            <span class="promo-stat-label">Total discount given</span>
            <strong class="promo-stat-value"><?php echo format_price($usageDiscount); ?></strong>
        </div>
        <div class="promo-stat">
            <span class="promo-stat-label">Still to play</span>
            <strong class="promo-stat-value"><?php echo number_format($usageFuture); ?></strong>
        </div>
    </div>

    <p class="promo-usage-note">
        Showing <?php echo $usageShown; ?> of <?php echo number_format($usageTotal); ?> redemption<?php echo $usageTotal === 1 ? '' : 's'; ?>
        for <strong><?php echo e($usagePromo['code']); ?></strong><?php echo $usageTotal > $usageShown ? ' — the 50 most recent' : ''; ?>.
        <a href="<?php echo qs_url('manager/promos', ['usage' => '']); ?>">Back to all promo codes</a>
    </p>

    <?php if (!$usageRows): ?>
        <?php empty_state('fa-solid fa-ticket', 'No redemptions yet', 'As soon as a player applies this code at checkout, the booking shows up here with the discount it gave.'); ?>
    <?php else: ?>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Booking</th>
                        <th>Player</th>
                        <th>Court</th>
                        <th>When</th>
                        <th class="num">Total</th>
                        <th class="num">Discount</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($usageRows as $ur): ?>
                        <?php
                        $cancelled = $ur['status'] === 'cancelled';
                        if ($cancelled) {
                            $uStatusText = 'Cancelled';
                            $uStatusIcon = 'fa-circle-xmark';
                            $uStatusClass = 'status-cancelled';
                        } elseif ($ur['status'] === 'pending') {
                            $uStatusText = 'Pending';
                            $uStatusIcon = 'fa-clock';
                            $uStatusClass = 'status-pending';
                        } else {
                            $uStatusText = 'Confirmed';
                            $uStatusIcon = 'fa-circle-check';
                            $uStatusClass = 'status-confirmed';
                        }
                        ?>
                        <tr>
                            <td class="strong" data-label="Booking"><?php echo e($ur['booking_ref'] ?? ('#' . ($ur['id'] ?? ''))); ?></td>
                            <td data-label="Player">
                                <?php if (!empty($ur['user_name'])): ?>
                                    <span class="promo-usage-player"><?php echo e($ur['user_name']); ?></span>
                                    <span class="muted promo-usage-email"><?php echo e($ur['user_email']); ?></span>
                                <?php else: ?>
                                    <span class="muted">Deleted player</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Court"><?php echo e($ur['ground_name']); ?></td>
                            <td data-label="When">
                                <?php echo e(date('D, M j, Y', strtotime($ur['booking_date']))); ?>
                                <span class="muted"><?php echo e(substr($ur['start_time'], 0, 5)); ?> – <?php echo e(substr($ur['end_time'], 0, 5)); ?></span>
                            </td>
                            <td class="num" data-label="Total"><?php echo format_price((float)$ur['total_price']); ?></td>
                            <td class="num" data-label="Discount"><strong class="promo-usage-discount">-<?php echo format_price((float)$ur['discount']); ?></strong></td>
                            <td data-label="Status">
                                <span class="status-badge <?php echo $uStatusClass; ?>"><i class="fa-solid <?php echo $uStatusIcon; ?>"></i> <?php echo e($uStatusText); ?></span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php else: ?>
<div class="promos-layout">
<div class="form-card reveal md" id="promoCodeForm">
    <h3><?php echo $editingPromo ? 'Edit promo code' : 'New promo code'; ?></h3>
    <?php if ($editingPromo): ?>
        <p class="field-hint promo-edit-hint"><i class="fa-solid fa-lock"></i> The code itself can't be changed — players may already have it shared. Everything else below is editable.</p>
    <?php endif; ?>
    <form method="post" action="" class="promo-form" novalidate>
        <?php echo csrf_field(); ?>
        <?php
        // Edit mode prefills from the code itself; after a validation bounce the
        // posted values (form_old) win, same as the create form.
        $fp = $editingPromo ?: [];
        $pv = static function (string $field, string $default = '') use ($old, $fp) {
            return old_value($old, $field, $fp ? (string)$fp[$field] : $default);
        };
        ?>
        <?php if ($editingPromo): ?>
            <input type="hidden" name="promo_id" value="<?php echo (int)$editingPromo['id']; ?>">
            <div class="form-group">
                <label for="codeLocked">Code</label>
                <div class="promo-chip promo-chip--locked" id="codeLocked"><i class="fa-solid fa-lock"></i> <?php echo e($editingPromo['code']); ?></div>
                <p class="field-hint">Codes are fixed once created so shared links keep working.</p>
            </div>
        <?php else: ?>
        <div class="form-group<?php echo has_error($errors, 'code'); ?>">
            <div class="input-group floating code-input-group">
                <input type="text" id="code" name="code" maxlength="40" value="<?php echo e(old_value($old, 'code')); ?>" placeholder=" " required
                       class="js-upper" autocapitalize="characters" autocomplete="off" spellcheck="false">
                <label for="code">Code <span class="req">*</span></label>
                <button type="button" class="code-generate-btn" id="generateCodeBtn"
                        data-generate-url="<?php echo e(base_url('ajax/generate_promo_code.php')); ?>"
                        aria-label="Generate a random unused promo code" title="Generate a random unused code">
                    <i class="fa-solid fa-dice" aria-hidden="true"></i><span>Generate</span>
                </button>
            </div>
            <?php field_error($errors, 'code'); ?>
        </div>
        <?php endif; ?>
        <div class="grid grid-2">
            <div class="form-group<?php echo has_error($errors, 'discount_type'); ?>">
                <label for="discountType">Discount type <span class="req">*</span></label>
                <select id="discountType" name="discount_type" data-affix-for="discountValue">
                    <option value="percent" <?php echo $pv('discount_type', 'percent') === 'percent' ? 'selected' : ''; ?>>Percent off</option>
                    <option value="flat" <?php echo $pv('discount_type', 'percent') === 'flat' ? 'selected' : ''; ?>>Fixed amount off</option>
                </select>
                <?php field_error($errors, 'discount_type'); ?>
            </div>
            <div class="form-group<?php echo has_error($errors, 'discount_value'); ?>">
                <label for="discountValue">Discount value <span class="req">*</span></label>
                <div class="input-group affix-group" id="discountValueGroup"
                     data-affix-state="<?php echo $pv('discount_type', 'percent') === 'flat' ? 'flat' : 'percent'; ?>">
                    <span class="affix affix-prefix" id="discountValuePrefix" aria-hidden="true">Rs</span>
                    <input type="number" id="discountValue" name="discount_value" step="0.01" min="1" value="<?php echo e($pv('discount_value')); ?>" placeholder="e.g. 15" required>
                    <span class="affix affix-suffix" id="discountValueSuffix" aria-hidden="true">%</span>
                </div>
                <?php field_error($errors, 'discount_value'); ?>
            </div>
        </div>
        <div class="grid grid-2">
            <div class="form-group<?php echo has_error($errors, 'min_total'); ?>">
                <div class="input-group floating">
                    <input type="number" id="minTotal" name="min_total" step="0.01" min="0" value="<?php echo e($pv('min_total', '0')); ?>" placeholder=" ">
                    <label for="minTotal">Min. booking</label>
                </div>
                <p class="field-hint">0 = no minimum</p>
                <?php field_error($errors, 'min_total'); ?>
            </div>
            <div class="form-group<?php echo has_error($errors, 'max_uses'); ?>">
                <div class="input-group floating">
                    <input type="number" id="maxUses" name="max_uses" min="0" value="<?php echo e($pv('max_uses', '0')); ?>" placeholder=" ">
                    <label for="maxUses">Usage Limit</label>
                </div>
                <p class="field-hint">0 = unlimited</p>
                <?php field_error($errors, 'max_uses'); ?>
            </div>
        </div>

        <div class="grid grid-2">
            <div class="form-group<?php echo has_error($errors, 'starts_at'); ?>">
                <label for="startsAt">Start Date <span class="muted">(optional)</span></label>
                <input type="date" id="startsAt" name="starts_at" value="<?php echo e($pv('starts_at')); ?>">
                <?php field_error($errors, 'starts_at'); ?>
            </div>
            <div class="form-group<?php echo has_error($errors, 'expires_at'); ?>">
                <label for="expiresAt">End Date <span class="muted">(optional)</span></label>
                <input type="date" id="expiresAt" name="expires_at" value="<?php echo e($pv('expires_at')); ?>">
                <?php field_error($errors, 'expires_at'); ?>
            </div>
        </div>
        <div class="promo-form-actions">
            <?php if ($editingPromo): ?>
                <a href="<?php echo qs_url('manager/promos', ['edit' => '']); ?>" class="btn btn-ghost">Cancel</a>
            <?php endif; ?>
            <button type="submit" name="<?php echo $editingPromo ? 'update_promo' : 'add_promo'; ?>" value="1" class="btn btn-primary">
                <i class="fa-solid fa-check"></i>
                <?php echo $editingPromo ? 'Save changes' : 'Save code'; ?>
            </button>
        </div>
    </form>
</div>

<div class="promos-list">
<div class="promos-list-head reveal">
    <h3 class="block-title">My promo codes</h3>
    <?php if (count($promos) > 0): ?>
        <!-- NICE: filter the table by code. GET form, so ?q= survives in the URL. -->
        <form method="get" action="<?php echo base_url('manager/promos'); ?>" class="promo-search" role="search">
            <label class="visually-hidden" for="promoSearch">Search promo codes</label>
            <input type="search" id="promoSearch" name="q" value="<?php echo e($q); ?>" placeholder="Search codes..." autocomplete="off">
            <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
            <?php if ($q !== ''): ?>
                <a href="<?php echo base_url('manager/promos'); ?>" class="btn btn-ghost btn-sm">Clear</a>
            <?php endif; ?>
        </form>
    <?php endif; ?>
</div>
<?php if ($q !== '' && count($shownPromos) !== count($promos)): ?>
    <p class="promo-search-note">
        <?php echo count($shownPromos); ?> of <?php echo count($promos); ?> code<?php echo count($promos) === 1 ? '' : 's'; ?> match <strong><?php echo e($q); ?></strong>.
        <a href="<?php echo base_url('manager/promos'); ?>">Clear search</a>
    </p>
<?php endif; ?>

<div class="promo-stats reveal" role="group" aria-label="Promo code summary">
    <div class="promo-stat">
        <span class="promo-stat-label">Active promos</span>
        <strong class="promo-stat-value"><?php echo (int)$promoStats['active']; ?></strong>
    </div>
    <div class="promo-stat">
        <span class="promo-stat-label">Total redemptions</span>
        <strong class="promo-stat-value"><?php echo number_format((int)$promoStats['redemptions']); ?></strong>
    </div>
    <div class="promo-stat">
        <span class="promo-stat-label">Total discount given</span>
        <strong class="promo-stat-value"><?php echo format_price((float)$promoStats['discount']); ?></strong>
    </div>
</div>

<?php if (!$promos): ?>
    <div class="promo-empty reveal">
        <span class="promo-empty-icon"><i class="fa-solid fa-ticket"></i></span>
        <h3>No active promo codes</h3>
        <p>Create and share discount codes to offer special rates and fill open slots.</p>
        <a href="#promoCodeForm" class="btn btn-primary btn-sm">
            <i class="fa-solid fa-plus"></i> Create your first promo
        </a>
    </div>
<?php elseif (!$shownPromos): ?>
    <div class="promo-empty reveal">
        <span class="promo-empty-icon"><i class="fa-solid fa-magnifying-glass"></i></span>
        <h3>No codes match that search</h3>
        <p>Nothing here contains <strong><?php echo e($q); ?></strong>. Clear the search to see every code you have created.</p>
        <a href="<?php echo base_url('manager/promos'); ?>" class="btn btn-outline btn-sm">
            <i class="fa-solid fa-xmark"></i> Clear search
        </a>
    </div>
<?php else: ?>
    <div class="table-wrap reveal">
        <table>
            <thead>
                <tr>
                    <th>Code</th>
                    <th class="num">Discount</th>
                    <th class="num">Min booking</th>
                    <th class="num">Uses</th>
                    <th>Valid</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($shownPromos as $p): ?>
                    <?php
                    // Single source of truth for the label + colour, shared with the counters above.
                    $st = promo_status($p, $today);
                    $canToggle = !in_array($st['key'], ['expired', 'depleted'], true);
                    $isRowBeingEdited = $editingPromo && (int)$editingPromo['id'] === (int)$p['id'];
                    ?>
                    <tr<?php echo $isRowBeingEdited ? ' class="is-editing"' : ''; ?>>
                        <td class="strong" data-label="Code">
                            <div class="promo-code-cell">
                                <span class="promo-chip"><?php echo e($p['code']); ?></span>
                                <button type="button" class="btn btn-outline btn-xs promo-copy"
                                        data-copy="<?php echo e($p['code']); ?>"
                                        aria-label="Copy promo code <?php echo e($p['code']); ?>">
                                    <i class="fa-solid fa-copy"></i> <span class="promo-copy-text">Copy Code</span>
                                </button>
                            </div>
                        </td>
                        <td class="num" data-label="Discount"><?php echo $p['discount_type'] === 'percent' ? number_format((float)$p['discount_value'], 0) . '% off' : 'Rs ' . number_format((float)$p['discount_value'], 0) . ' off'; ?></td>
                        <td class="num" data-label="Min booking"><?php echo (float)$p['min_total'] > 0 ? 'Rs ' . number_format((float)$p['min_total'], 0) : '-'; ?></td>
                        <td class="num" data-label="Uses"><?php echo (int)$p['used_count']; ?><?php echo $p['max_uses'] > 0 ? ' / ' . (int)$p['max_uses'] : ' / &infin;'; ?></td>
                        <td data-label="Valid"><?php echo $p['expires_at'] ? e(date('M j, Y', strtotime($p['expires_at']))) : 'no expiry'; ?></td>
                        <td data-label="Status">
                            <span class="badge promo-badge promo-badge--<?php echo e($st['tone']); ?>">
                                <?php echo e($st['label']); ?>
                            </span>
                        </td>
                        <td data-label="">
                            <div class="row-actions">
                                <a href="<?php echo qs_url('manager/promos', ['edit' => (int)$p['id'], 'usage' => '']); ?>"
                                   class="btn btn-outline btn-xs" title="Edit this code" aria-label="Edit promo code <?php echo e($p['code']); ?>"
                                   <?php echo $isRowBeingEdited ? 'aria-current="true"' : ''; ?>>
                                    <i class="fa-solid fa-pen"></i> <span class="promo-action-text"><?php echo $isRowBeingEdited ? 'Editing' : 'Edit'; ?></span>
                                </a>
                                <?php if ((int)$p['used_count'] > 0): ?>
                                    <a href="<?php echo qs_url('manager/promos', ['usage' => (int)$p['id'], 'edit' => '']); ?>"
                                       class="btn btn-outline btn-xs" title="See the bookings that used this code" aria-label="See bookings that used promo code <?php echo e($p['code']); ?>">
                                        <i class="fa-solid fa-receipt"></i> <span class="promo-action-text">Usage</span>
                                    </a>
                                <?php endif; ?>
                                  <!-- Expired and depleted codes cannot be reactivated. -->
                                <form method="post" action="" class="promo-toggle-form" novalidate>
                                    <?php echo csrf_field(); ?>
                                    <input type="hidden" name="toggle_promo" value="<?php echo (int)$p['id']; ?>">
                                    <button type="submit"
                                            class="promo-switch<?php echo (int)$p['is_active'] === 1 ? ' is-on' : ''; ?>"
                                            role="switch"
                                            aria-checked="<?php echo (int)$p['is_active'] === 1 ? 'true' : 'false'; ?>"
                                            <?php echo $canToggle ? '' : 'disabled title="Expired or depleted codes cannot be reactivated"'; ?>>
                                        <span class="promo-switch-track"><span class="promo-switch-thumb"></span></span>
                                        <span class="promo-switch-text"><?php echo (int)$p['is_active'] === 1 ? 'Active' : 'Paused'; ?></span>
                                    </button>
                                </form>
                                <?php echo post_action_form(base_url('manager/promos'), 'delete_promo', (string)(int)$p['id'], '<i class="fa-solid fa-trash"></i>', 'btn btn-danger btn-xs', 'Delete this promo code?', 'Delete promo', [], 'Delete promo code?'); ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php
$platPromos = platform_promo_codes();
if ($platPromos): ?>
    <div style="margin-top:28px;" class="reveal">
        <h4 style="font-size:14px; font-weight:700; color:var(--ink); margin-bottom:8px;">
            <i class="fa-solid fa-globe" style="color:var(--brand);"></i> Platform-wide promo codes
        </h4>
        <p style="font-size:12.5px; color:var(--ink-2); margin-bottom:12px;">Promo codes set by the platform. They can be used at any venue.</p>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Code</th>
                        <th class="num">Discount</th>
                        <th class="num">Min booking</th>
                        <th>Valid</th>
                        <th>Scope</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($platPromos as $pp): ?>
                        <tr>
                            <td><strong class="font-mono" style="color:var(--brand);"><?php echo e($pp['code']); ?></strong></td>
                            <td class="num">
                                <?php echo $pp['discount_type'] === 'percent' ? (float)$pp['discount_value'] . '%' : 'Rs ' . number_format((float)$pp['discount_value'], 0); ?> off
                            </td>
                            <td class="num">
                                <?php echo (float)$pp['min_total'] > 0 ? 'Rs ' . number_format((float)$pp['min_total'], 0) : 'None'; ?>
                            </td>
                            <td>
                                <?php echo $pp['starts_at'] ? date('M j', strtotime($pp['starts_at'])) : 'Anytime'; ?> &ndash; <?php echo $pp['expires_at'] ? date('M j, Y', strtotime($pp['expires_at'])) : 'Ongoing'; ?>
                            </td>
                            <td>
                                <span class="badge badge-info" style="font-size:11px;"><i class="fa-solid fa-globe"></i> All courts</span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
</div>
</div>
<?php endif; ?>

<style>
/* Page-local styles: edit/usage views, search box, redemption detail */
.promos-list-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}
.promos-list-head .block-title {
    margin: 28px 0 0;
}
.promo-search {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
    margin-top: 28px;
}
.promo-search input[type="search"] {
    min-height: 38px;
    padding: 8px 12px;
    border: 1px solid var(--line);
    border-radius: var(--r-sm);
    background: var(--bg);
    color: var(--ink);
    font: inherit;
    min-width: 180px;
}
.promo-search-note {
    margin: 10px 0 0;
    font-size: 0.9rem;
    color: var(--ink-3);
}
.promo-search-note a {
    font-weight: 700;
}
/* Random-code button sitting inside the Code field. */
.input-group.floating.code-input-group input {
    padding-right: 118px !important;
}
.code-generate-btn {
    position: absolute;
    right: 6px;
    top: 50%;
    transform: translateY(-50%);
    z-index: 3;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 30px;
    padding: 0 11px;
    border: 1px solid var(--line);
    border-radius: 999px;
    background: var(--bg-soft);
    color: var(--ink-2);
    font: inherit;
    font-size: 12px;
    font-weight: 600;
    line-height: 1;
    cursor: pointer;
}
.code-generate-btn i {
    font-size: 13px;
}
.code-generate-btn:hover {
    border-color: var(--brand);
    color: var(--brand-700);
}
.code-generate-btn:focus-visible {
    outline: 2px solid var(--brand);
    outline-offset: 2px;
}
.code-generate-btn:disabled {
    opacity: 0.65;
    cursor: progress;
}
.code-generate-btn.is-done {
    border-color: var(--ok);
    color: var(--ok);
    background: var(--ok-soft);
}
.code-generate-btn.is-failed {
    border-color: var(--danger);
    color: var(--danger);
    background: var(--danger-soft, transparent);
}
.promo-form-actions {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 18px;
}
.promo-edit-hint {
    display: flex;
    align-items: center;
    gap: 7px;
    margin: 0 0 16px;
}
.promo-chip--locked {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    font-size: 1rem;
    padding: 9px 12px;
    background: var(--brand-soft);
    color: var(--brand-700);
    border: 1px dashed var(--brand);
    border-radius: var(--r-sm);
    font-weight: 600;
    font-family: var(--font-mono, monospace);
    letter-spacing: 0.5px;
}
.promo-chip--locked i {
    font-size: 0.8rem;
}
.promo-chip--page {
    margin-left: auto;
}
.promo-usage-player {
    display: block;
    font-weight: 700;
}
.promo-usage-email {
    display: block;
    font-size: 0.8rem;
}
.promo-usage-discount {
    color: var(--brand-700);
}
.promo-usage-note {
    margin: 0 0 14px;
    font-size: 0.92rem;
    color: var(--ink-3);
}
.promo-usage-note strong {
    color: var(--ink);
}
.table-wrap tr.is-editing td {
    background: var(--brand-soft);
}
</style>

<script>
/* Promo page: dynamic unit on the discount value, and copy-to-clipboard for codes. */
document.addEventListener('DOMContentLoaded', function () {
    // 1. Swap the inner unit when the discount type changes.
    //    "Percent off" -> % badge on the right edge, "Fixed amount off" -> Rs prefix.
    var typeSel = document.getElementById('discountType');
    var group = document.getElementById('discountValueGroup');
    var prefix = document.getElementById('discountValuePrefix');
    var suffix = document.getElementById('discountValueSuffix');

    function syncAffix() {
        if (!typeSel || !group) return;
        var isFlat = typeSel.value === 'flat';
        group.setAttribute('data-affix-state', isFlat ? 'flat' : 'percent');
        if (prefix) prefix.hidden = !isFlat;
        if (suffix) suffix.hidden = isFlat;
    }
    if (typeSel) {
        typeSel.addEventListener('change', syncAffix);
        syncAffix();                       // apply the restored value on first paint too
    }

    // 2. Copy Code buttons.
    document.querySelectorAll('[data-copy]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var text = btn.getAttribute('data-copy') || '';
            var label = btn.querySelector('.promo-copy-text');
            var original = label ? label.textContent : null;

            function flash(ok) {
                var icon = btn.querySelector('i');
                if (icon) icon.className = ok ? 'fa-solid fa-check' : 'fa-solid fa-xmark';
                if (label) label.textContent = ok ? 'Copied' : 'Press Ctrl+C';
                btn.classList.toggle('is-copied', ok);
                btn.classList.toggle('is-failed', !ok);
                setTimeout(function () {
                    if (icon) icon.className = 'fa-solid fa-copy';
                    if (label && original !== null) label.textContent = original;
                    btn.classList.remove('is-copied', 'is-failed');
                }, 1600);
            }

            // navigator.clipboard needs a secure context; fall back to a hidden textarea
            // so this still works on plain http:// on a LAN or local XAMPP.
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(function () { flash(true); }, function () { legacy(); });
            } else {
                legacy();
            }

            function legacy() {
                try {
                    var ta = document.createElement('textarea');
                    ta.value = text;
                    ta.setAttribute('readonly', '');
                    ta.style.position = 'fixed';
                    ta.style.opacity = '0';
                    document.body.appendChild(ta);
                    ta.select();
                    var ok = document.execCommand('copy');
                    document.body.removeChild(ta);
                    flash(ok);
                } catch (err) {
                    flash(false);
                }
            }
        });
    });

    // 3. Generate button in the Code field. The server returns a code it has
    //    verified is not already in promo_codes (which also carries a UNIQUE
    //    key, so a repeat can never be saved either way).
    var genBtn = document.getElementById('generateCodeBtn');
    var codeInput = document.getElementById('code');
    if (genBtn && codeInput) {
        var genBusy = false;
        genBtn.addEventListener('click', function () {
            if (genBusy) return;
            genBusy = true;

            var icon = genBtn.querySelector('i');
            var label = genBtn.querySelector('span');
            var oldIcon = icon ? icon.className : '';
            var oldLabel = label ? label.textContent : 'Generate';

            genBtn.disabled = true;
            if (icon) icon.className = 'fa-solid fa-circle-notch fa-spin';
            if (label) label.textContent = 'Generating';

            var form = genBtn.closest('form');
            var tokenField = form ? form.querySelector('[name="csrf_token"]') : null;
            var body = new FormData();
            if (tokenField) body.append('csrf_token', tokenField.value);

            function flashGen(ok) {
                genBtn.classList.toggle('is-done', ok);
                genBtn.classList.toggle('is-failed', !ok);
                if (icon) icon.className = ok ? 'fa-solid fa-check' : 'fa-solid fa-xmark';
                if (label) label.textContent = ok ? 'Generated' : 'Try again';
                setTimeout(function () {
                    genBtn.disabled = false;
                    genBtn.classList.remove('is-done', 'is-failed');
                    if (icon) icon.className = oldIcon;
                    if (label) label.textContent = oldLabel;
                    genBusy = false;
                }, ok ? 1400 : 1800);
            }

            fetch(genBtn.getAttribute('data-generate-url'), {
                method: 'POST',
                body: body,
                headers: { 'X-CSRF-Token': tokenField ? tokenField.value : '' },
                credentials: 'same-origin'
            }).then(function (resp) {
                return resp.json().then(function (json) {
                    return { ok: resp.ok && !!json.ok, code: json && json.code };
                }).catch(function () { return { ok: false, code: null }; });
            }).then(function (res) {
                if (res.ok && res.code) {
                    codeInput.value = res.code;
                    codeInput.dispatchEvent(new Event('input', { bubbles: true }));
                    codeInput.focus();
                    codeInput.select();
                    flashGen(true);
                } else {
                    flashGen(false);
                }
            }).catch(function () {
                flashGen(false);
            });
        });
    }
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
