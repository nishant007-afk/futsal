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
            'admin/users.php'
        );
    } else {
        // Prevent deleting the last admin
        $delTarget = $conn->prepare('SELECT role FROM users WHERE id = ?');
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
                    'admin/users.php'
                );
                redirect_self();
            }
        }
        $stmt = $conn->prepare('DELETE FROM users WHERE id = ?');
        $stmt->bind_param('i', $id);
        if ($stmt->execute() && $stmt->affected_rows > 0) {
            set_flash('success', 'User deleted.');
        } else {
            set_flash_error(
                'Could not delete that user.',
                'The account may have already been removed.',
                'Refresh the user list to confirm the current state.',
                'admin/users.php'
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
$perPage = 10;
$page = max(1, (int)($_GET['page'] ?? 1));

// If exporting, retrieve all matching users without pagination limit
if (isset($_GET['export']) || isset($_GET['export_excel'])) {
    $uExportSql = 'SELECT u.id, u.name, u.email, u.phone, u.role, u.created_at, DATE(u.created_at) AS joined_date,
                (SELECT COUNT(*) FROM grounds g WHERE g.manager_id = u.id) AS grounds_owned
         FROM users u
         WHERE ' . implode(' AND ', $uWhere) . '
         ORDER BY u.id';
    $uExportStmt = $conn->prepare($uExportSql);
    if ($uTypes !== '') { $uExportStmt->bind_param($uTypes, ...$uParams); }
    $uExportStmt->execute();
    $exportUsers = $uExportStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    if ($f_from !== '' || $f_to !== '') {
        $exportUsers = filter_rows_by_date($exportUsers, 'joined_date', $f_from, $f_to);
    }

    $rows = [['ID', 'Name', 'Email', 'Phone', 'Role', 'Grounds Owned', 'Joined At']];
    foreach ($exportUsers as $u) {
        $rows[] = [$u['id'], $u['name'], $u['email'], $u['phone'] ?? '', $u['role'], $u['grounds_owned'], $u['created_at']];
    }
    if (isset($_GET['export_excel'])) {
        export_excel($rows, 'users.xlsx');
    } else {
        export_csv($rows, 'users.csv');
    }
}

// Fetch every matching user; the joined-date filter, sortable columns and
// pagination all run in PHP on this one set (created_at is a datetime, so the
// date filter uses the DATE() alias).
$uSql = 'SELECT u.id, u.name, u.email, u.phone, u.role, u.created_at, DATE(u.created_at) AS joined_date,
            (SELECT COUNT(*) FROM grounds g WHERE g.manager_id = u.id) AS grounds_owned
     FROM users u
     WHERE ' . implode(' AND ', $uWhere) . '
     ORDER BY u.id';
$uStmt = $conn->prepare($uSql);
if ($uTypes !== '') { $uStmt->bind_param($uTypes, ...$uParams); }
$uStmt->execute();
$allUsers = $uStmt->get_result()->fetch_all(MYSQLI_ASSOC);

if ($f_from !== '' || $f_to !== '') {
    $allUsers = filter_rows_by_date($allUsers, 'joined_date', $f_from, $f_to);
}
$totalUsers = count($allUsers);

$userSortKeys = ['name', 'email', 'role', 'joined'];
apply_sort($allUsers, [
    'name'   => fn($u) => (string)$u['name'],
    'email'  => fn($u) => (string)$u['email'],
    'role'   => fn($u) => (string)$u['role'],
    'joined' => fn($u) => (string)$u['created_at'],
], $userSortKeys);

$totalPages = max(1, (int)ceil($totalUsers / $perPage));
if ($page > $totalPages) { $page = $totalPages; }
$offset = ($page - 1) * $perPage;
$users = array_slice($allUsers, $offset, $perPage);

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
    <a href="<?php echo base_url('admin/dashboard.php'); ?>" class="page-back-arrow" data-back aria-label="Back to dashboard"><i class="fa-solid fa-arrow-left"></i></a>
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
            <a href="<?php echo base_url('admin/users.php?' . build_users_query(['export_excel' => 1])); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-file-excel"></i> Export Excel</a>
            <a href="<?php echo base_url('admin/users.php?' . build_users_query(['export' => 1])); ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
        </div>
    </div>
</div>

<?php if (!empty($errors['general'])): render_inline($errors['general']); endif; ?>

<div class="courts-toolbar reveal">
    <form method="get" action="<?php echo base_url('admin/users.php'); ?>" class="courts-search" data-ajax-results="usersResults">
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
                    <a href="<?php echo base_url('admin/users.php'); ?>" class="btn btn-outline btn-sm">Clear</a>
                <?php endif; ?>
            </div>
        </div>
    </form>
    <?php echo date_range_toolbar(fn($o) => qs_url('admin/users.php', $o), $f_from, $f_to, $f_range, 'usersResults'); ?>
</div>

<div id="usersResults" class="reveal">
    <div class="table-wrap users-table-wrap">
        <table class="users-table">
            <thead>
                <tr>
                    <?php echo sort_th('Name', 'name', $userSortKeys, fn($o) => qs_url('admin/users.php', $o), '', 'col-name'); ?>
                    <?php echo sort_th('Email', 'email', $userSortKeys, fn($o) => qs_url('admin/users.php', $o), '', 'col-email'); ?>
                    <?php echo sort_th('Role', 'role', $userSortKeys, fn($o) => qs_url('admin/users.php', $o), '', 'col-role'); ?>
                    <th class="num col-courts">Courts owned</th>
                    <?php echo sort_th('Joined', 'joined', $userSortKeys, fn($o) => qs_url('admin/users.php', $o), '', 'col-joined'); ?>
                    <th class="col-actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$users): ?>
                    <tr><td colspan="6" class="muted table-empty"><?php echo $search !== '' || $roleFilter !== '' || $f_from !== '' || $f_to !== '' ? 'No users match your search.' : 'No users yet.'; ?></td></tr>
                <?php endif; ?>
                <?php foreach ($users as $u): ?>
                    <tr>
                        <td data-label="Name" class="strong cell-name" title="<?php echo e($u['name']); ?>"><?php echo e($u['name']); ?></td>
                        <td data-label="Email" class="cell-email" title="<?php echo e($u['email']); ?>"><?php echo e($u['email']); ?></td>
                        <td data-label="Role" class="cell-role"><span class="badge badge-<?php echo e($u['role']); ?>"><?php echo ucfirst(e($u['role'])); ?></span></td>
                        <td class="num cell-courts" data-label="Courts owned"><?php echo (int)$u['grounds_owned']; ?></td>
                        <td data-label="Joined" class="cell-joined"><?php echo date('M j, Y', strtotime($u['created_at'])); ?></td>
                        <td data-label="Actions" class="cell-actions">
                            <div class="actions">
                                <a href="<?php echo base_url('admin/edit_user.php?id=' . (int)$u['id']); ?>" class="btn btn-outline btn-sm action-btn-icon" title="Edit user" aria-label="Edit user <?php echo e($u['name']); ?>"><i class="fa-solid fa-pen"></i></a>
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
                                <?php if ((int)$u['id'] !== (int)$_SESSION['user_id']): ?>
                                    <form method="post" action="" style="display:inline;" data-confirm="Are you sure you want to delete this user? All their data will be removed." data-confirm-title="Delete user" data-confirm-ok="Yes, delete" data-confirm-cancel="No" novalidate>
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="delete_user" value="<?php echo (int)$u['id']; ?>">
                                        <button type="submit" class="btn btn-outline btn-sm action-btn-icon" title="Delete user" aria-label="Delete user" style="color:var(--danger); border-color:var(--line);"><i class="fa-solid fa-trash"></i></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <?php echo pagination_html(fn($p) => qs_url('admin/users.php', ['page' => $p]), $page, $totalPages, 'Users pages', 'usersResults'); ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
