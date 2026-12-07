<?php
require_once __DIR__ . '/../config/db.php';
require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user'])) {
    verify_csrf();
    $id = (int)$_POST['delete_user'];
    if ($id === (int)$_SESSION['user_id']) {
        set_flash_error(
            'You can\'t delete your own account.',
            'Deleting it would lock you out of the platform.',
            'Use the role switcher to manage your account instead.',
            'admin/users'
        );
    } else {
        // Prevent deleting the last admin
        $delTarget = $conn->prepare('SELECT role, email FROM users WHERE id = ?');
        $delTarget->bind_param('i', $id);
        $delTarget->execute();
        $delRow = $delTarget->get_result()->fetch_assoc();
        $delTarget->close();
        if ($delRow && $delRow['role'] === 'admin') {
            $adminCount = $conn->query('SELECT COUNT(*) c FROM users WHERE role = "admin"')->fetch_assoc()['c'] ?? 0;
            if ((int)$adminCount <= 1) {
                set_flash_error(
                    'Cannot delete the last admin.',
                    'This would lock out all administrators.',
                    'Promote another user to admin first.',
                    'admin/users'
                );
                redirect_self();
            }
        }
        if (!$delRow) {
            set_flash_error('User not found.', 'That account no longer exists.', 'Refresh the user list.', 'admin/users');
            redirect_self();
        }
        // Never hard-delete bookings or revenue history. This anonymises the
        // player and preserves their bookings, or refuses while future games
        // are still active.
        if (delete_user_account($id, (string)$delRow['email'])) {
            set_flash('success', 'User deleted. Historical bookings were anonymised for financial records.');
        } else {
            set_flash_error(
                'Could not delete that user.',
                'They may have upcoming confirmed bookings or be the last administrator.',
                'Cancel their upcoming bookings first, then try again.',
                'admin/users'
            );
        }
    }
    redirect_self();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['role'])) {
    verify_csrf();
    $id = (int)$_POST['id'];
    $role = $_POST['role'];
    if (!in_array($role, ['admin', 'manager', 'user'], true)) {
        flash_form(['role' => 'Invalid role.'], ['user_id' => $id, 'role' => $role]);
    } elseif ($id === (int)$_SESSION['user_id'] && $role !== 'admin') {
        flash_form(['role' => 'You can\'t change your own role - you are the logged-in admin.'], ['user_id' => $id, 'role' => $role]);
    } else {
        // Prevent demoting the last admin
        $targetUser = $conn->prepare('SELECT role FROM users WHERE id = ?');
        $targetUser->bind_param('i', $id);
        $targetUser->execute();
        $targetRow = $targetUser->get_result()->fetch_assoc();
        $targetUser->close();
        if ($targetRow && $targetRow['role'] === 'admin' && $role !== 'admin') {
            $adminCount = $conn->query('SELECT COUNT(*) c FROM users WHERE role = "admin"')->fetch_assoc()['c'] ?? 0;
            if ((int)$adminCount <= 1) {
                flash_form(['role' => 'Cannot demote the last admin. Promote another user first.'], ['user_id' => $id, 'role' => $role]);
                redirect_self();
            }
        }
        $stmt = $conn->prepare('UPDATE users SET role = ? WHERE id = ?');
        $stmt->bind_param('si', $role, $id);
        if ($stmt->execute()) {
            if ($role === 'manager' && !manager_subscription($id)) {
                create_manager_subscription($id);
            }
            set_flash('success', 'User role updated.');
        } else {
            flash_form(['general' => 'Could not update role.'], ['user_id' => $id, 'role' => $role]);
        }
    }
    redirect_self();
}

$search = trim($_GET['search'] ?? '');
$roleFilter = trim($_GET['role'] ?? '');
if (mb_strlen($search) > 80) { $search = mb_substr($search, 0, 80); }
if (!in_array($roleFilter, ['', 'admin', 'manager', 'user'], true)) { $roleFilter = ''; }
[$f_from, $f_to, $f_range] = resolve_date_range();

$uWhere = ['1=1'];
$uParams = [];
$uTypes = '';
if ($search !== '') {
    $uWhere[] = '(u.name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)';
    $like = '%' . $search . '%';
    $uParams[] = $like;
    $uParams[] = $like;
    $uParams[] = $like;
    $uTypes .= 'sss';
}
if ($roleFilter !== '') {
    $uWhere[] = 'u.role = ?';
    $uParams[] = $roleFilter;
    $uTypes .= 's';
}
if ($f_from !== '') {
    $uWhere[] = 'DATE(u.created_at) >= ?';
    $uParams[] = $f_from;
    $uTypes .= 's';
}
if ($f_to !== '') {
    $uWhere[] = 'DATE(u.created_at) <= ?';
    $uParams[] = $f_to;
    $uTypes .= 's';
}
$perPage = 10;
$page = max(1, (int)($_GET['page'] ?? 1));

// If exporting, retrieve all matching users without pagination limit
if (isset($_GET['export']) || isset($_GET['export_excel'])) {
    $uExportSql = 'SELECT u.id, u.name, u.email, u.phone, u.avatar, u.role, u.created_at, DATE(u.created_at) AS joined_date,
                (SELECT COUNT(*) FROM grounds g WHERE g.manager_id = u.id) AS grounds_owned
         FROM users u
         WHERE ' . implode(' AND ', $uWhere) . '
         ORDER BY u.id';
    $uExportStmt = $conn->prepare($uExportSql);
    if ($uTypes !== '') { $uExportStmt->bind_param($uTypes, ...$uParams); }
    $uExportStmt->execute();
    $exportUsers = $uExportStmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $rows = [['ID', 'Name', 'Email', 'Phone', 'Role', 'Courts owned', 'Joined At']];
    foreach ($exportUsers as $u) {
        $rows[] = [$u['id'], $u['name'], $u['email'], $u['phone'] ?? '', $u['role'], $u['grounds_owned'], $u['created_at']];
    }
    if (isset($_GET['export_excel'])) {
        export_excel($rows, 'users.xlsx');
    } else {
        export_csv($rows, 'users.csv');
    }
}

// Filter, count, sort and paginate in SQL. Loading every user into PHP no
// longer scales once the platform has real signups.
$userSortKeys = ['name', 'email', 'role', 'joined'];
[$userSort, $userSortDir] = current_sort($userSortKeys, 'name');
$userSortSql = [
    'name'   => 'u.name',
    'email'  => 'u.email',
    'role'   => 'u.role',
    'joined' => 'u.created_at',
][$userSort] ?? 'u.id';
$orderSql = ' ORDER BY ' . $userSortSql . ($userSortDir === 'desc' ? ' DESC' : ' ASC');
$whereSql = implode(' AND ', $uWhere);

$countStmt = $conn->prepare('SELECT COUNT(*) AS c FROM users u WHERE ' . $whereSql);
if ($uTypes !== '') { $countStmt->bind_param($uTypes, ...$uParams); }
$countStmt->execute();
$totalUsers = (int)($countStmt->get_result()->fetch_assoc()['c'] ?? 0);
$countStmt->close();

$totalPages = max(1, (int)ceil($totalUsers / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}
$offset = ($page - 1) * $perPage;

$uSql = 'SELECT u.id, u.name, u.email, u.phone, u.avatar, u.role, u.created_at, DATE(u.created_at) AS joined_date,
            (SELECT COUNT(*) FROM grounds g WHERE g.manager_id = u.id) AS grounds_owned
     FROM users u
     WHERE ' . $whereSql . $orderSql . ' LIMIT ? OFFSET ?';
$uStmt = $conn->prepare($uSql);
$bindTypes = $uTypes . 'ii';
$bindParams = array_merge($uParams, [$perPage, $offset]);
$uStmt->bind_param($bindTypes, ...$bindParams);
$uStmt->execute();
$users = $uStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$uStmt->close();

$errors = form_errors();
$old = form_old();
$affectedId = (int)($old['user_id'] ?? 0);

function build_users_query(array $overrides): string
{
    $params = array_merge(
        [
            'search' => trim($_GET['search'] ?? ''),
            'role' => trim($_GET['role'] ?? ''),
            'range' => trim($_GET['range'] ?? ''),
            'from' => trim($_GET['from'] ?? ''),
            'to' => trim($_GET['to'] ?? ''),
        ],
        $overrides
    );
    $params = array_filter($params, fn($v) => $v !== '' && $v !== null);
    return http_build_query($params);
}

$page_title = 'Manage users';
require __DIR__ . '/../includes/header.php';
?>

<div class="page-head dash-page-head">
    <a href="<?php echo base_url('admin/dashboard'); ?>" class="page-back-arrow" data-back aria-label="Back to dashboard"><i class="fa-solid fa-arrow-left"></i></a>
    <div class="dash-head-main">
        <h1 class="page-title">Manage users</h1>
        <div class="actions">
            <span class="courts-count-pill">
                <?php if ($totalUsers > count($users)): ?>
                    Showing <?php echo count($users); ?> of <?php echo $totalUsers; ?> user<?php echo $totalUsers === 1 ? '' : 's'; ?>
                <?php else: ?>
                    <?php echo $totalUsers; ?> user<?php echo $totalUsers === 1 ? '' : 's'; ?>
                <?php endif; ?>
            </span>
        </div>
    </div>
</div>

<?php if (!empty($errors['general'])): render_inline($errors['general']); endif; ?>

<div class="courts-toolbar reveal">
    <form method="get" action="<?php echo base_url('admin/users'); ?>" class="courts-search" data-ajax-results="usersResults">
        <div class="toolbar-flex-main">
            <div class="search-field sf-grow">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input type="text" id="uSearch" name="search" placeholder="Search name, email, or phone" value="<?php echo e($search); ?>" autocomplete="off" aria-label="Search name, email or phone">
            </div>
            <div class="search-field">
                <i class="fa-solid fa-user-tag" aria-hidden="true"></i>
                <select id="uRole" name="role" aria-label="Filter by role">
                    <option value="">All roles</option>
                    <option value="user" <?php echo $roleFilter === 'user' ? 'selected' : ''; ?>>Player</option>
                    <option value="manager" <?php echo $roleFilter === 'manager' ? 'selected' : ''; ?>>Manager</option>
                    <option value="admin" <?php echo $roleFilter === 'admin' ? 'selected' : ''; ?>>Admin</option>
                </select>
            </div>
            <div class="toolbar-actions">
                <?php if ($search !== '' || $roleFilter !== '' || $f_from !== '' || $f_to !== ''): ?>
                    <a href="<?php echo base_url('admin/users'); ?>" class="btn btn-outline btn-sm">Clear</a>
                <?php endif; ?>
                <a href="<?php echo base_url('admin/users?' . build_users_query(['export_excel' => 1])); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-file-excel"></i> Export Excel</a>
                <a href="<?php echo base_url('admin/users?' . build_users_query(['export' => 1])); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
            </div>
        </div>
    </form>
    <?php echo date_range_toolbar(fn($o) => qs_url('admin/users', $o), $f_from, $f_to, $f_range, 'usersResults'); ?>
</div>

<div id="usersResults" class="reveal">
    <div class="table-wrap users-table-wrap">
        <table class="users-table">
            <thead>
                <tr>
                    <?php echo sort_th('User', 'name', $userSortKeys, fn($o) => qs_url('admin/users', $o), '', 'col-user'); ?>
                    <?php echo sort_th('Email', 'email', $userSortKeys, fn($o) => qs_url('admin/users', $o), '', 'col-email'); ?>
                    <?php echo sort_th('Role', 'role', $userSortKeys, fn($o) => qs_url('admin/users', $o), '', 'col-role'); ?>
                    <th class="col-courts">Courts Owned</th>
                    <?php echo sort_th('Joined', 'joined', $userSortKeys, fn($o) => qs_url('admin/users', $o), '', 'col-joined'); ?>
                    <th class="col-actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$users): ?>
                    <tr><td colspan="6" class="muted table-empty"><?php echo $search !== '' || $roleFilter !== '' || $f_from !== '' || $f_to !== '' ? 'No users match your search.' : 'No users yet.'; ?></td></tr>
                <?php endif; ?>
                <?php foreach ($users as $u): ?>
                    <tr>
                        <td data-label="User" class="cell-user">
                            <div class="user-cell">
                                <div class="user-avatar-wrap">
                                    <?php if (!empty($u['avatar'])): ?>
                                        <img src="<?php echo base_url('uploads/avatars/' . rawurlencode($u['avatar'])); ?>" alt="<?php echo e($u['name']); ?>" class="user-avatar-img" loading="lazy" decoding="async">
                                    <?php else: ?>
                                        <span class="user-avatar-init"><?php echo e(strtoupper(mb_substr($u['name'], 0, 1))); ?></span>
                                    <?php endif; ?>
                                </div>
                                <div class="user-cell-meta">
                                    <strong class="user-cell-name" title="<?php echo e($u['name']); ?>"><?php echo e($u['name']); ?></strong>
                                    <?php if (!empty($u['phone'])): ?>
                                        <span class="user-cell-phone"><i class="fa-solid fa-phone" aria-hidden="true"></i> <?php echo e($u['phone']); ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td data-label="Email" class="cell-email">
                            <a href="mailto:<?php echo e($u['email']); ?>" class="user-email-link" title="<?php echo e($u['email']); ?>">
                                <i class="fa-regular fa-envelope" aria-hidden="true"></i>
                                <span><?php echo e($u['email']); ?></span>
                            </a>
                        </td>
                        <td data-label="Role" class="cell-role">
                            <form method="post" action="" class="role-switch<?php echo (int)$u['id'] === $affectedId ? ' has-error' : ''; ?>" data-role="<?php echo e($u['role']); ?>" novalidate>
                                <?php echo csrf_field(); ?>
                                <input type="hidden" name="id" value="<?php echo (int)$u['id']; ?>">
                                <select name="role" data-role-select data-user="<?php echo e($u['name']); ?>" aria-label="Change role for <?php echo e($u['name']); ?>">
                                    <?php $selRole = ((int)$u['id'] === $affectedId && !empty($old['role'])) ? (string)$old['role'] : $u['role']; ?>
                                    <?php foreach (['user' => 'Player', 'manager' => 'Manager', 'admin' => 'Admin'] as $val => $label): ?>
                                        <option value="<?php echo $val; ?>" <?php echo $selRole === $val ? 'selected' : ''; ?>><?php echo $label; ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <noscript><button class="btn btn-outline btn-sm" type="submit" aria-label="Save role"><i class="fa-solid fa-check"></i></button></noscript>
                                <?php if ((int)$u['id'] === $affectedId && !empty($errors['role'])): ?>
                                    <p class="field-error role-error"><i class="fa-solid fa-circle-exclamation"></i><?php echo e($errors['role']); ?></p>
                                <?php endif; ?>
                            </form>
                        </td>
                        <td class="cell-courts" data-label="Courts Owned">
                            <?php if ((int)$u['grounds_owned'] > 0): ?>
                                <span class="badge-courts-owned"><i class="fa-solid fa-futbol" aria-hidden="true"></i> <?php echo (int)$u['grounds_owned']; ?> court<?php echo (int)$u['grounds_owned'] === 1 ? '' : 's'; ?></span>
                            <?php else: ?>
                                <span class="badge-courts-none"><i class="fa-solid fa-futbol" aria-hidden="true"></i> 0 courts</span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Joined" class="cell-joined">
                            <span class="user-joined-date"><i class="fa-regular fa-calendar" aria-hidden="true"></i> <?php echo date('M j, Y', strtotime($u['created_at'])); ?></span>
                        </td>
                        <td data-label="Actions" class="cell-actions">
                            <div class="user-row-actions">
                                <a href="<?php echo base_url('admin/edit-user?id=' . (int)$u['id']); ?>" class="btn btn-outline btn-sm action-btn-flex" title="Edit user" aria-label="Edit user <?php echo e($u['name']); ?>"><i class="fa-solid fa-pen"></i> <span class="btn-text">Edit</span></a>
                                <?php if ((int)$u['id'] !== (int)$_SESSION['user_id']): ?>
                                    <form method="post" action="" style="display:inline;" data-confirm="Are you sure you want to delete this user? All their data will be removed." data-confirm-title="Delete user" data-confirm-ok="Yes, delete" data-confirm-cancel="No" novalidate>
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="delete_user" value="<?php echo (int)$u['id']; ?>">
                                        <button type="submit" class="btn btn-outline btn-sm action-btn-flex action-btn-danger" title="Delete user" aria-label="Delete user"><i class="fa-solid fa-trash"></i> <span class="btn-text">Delete</span></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php echo pagination_html(fn($p) => qs_url('admin/users', ['page' => $p]), $page, $totalPages, 'Users pages', 'usersResults'); ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
