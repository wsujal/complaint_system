<?php
/**
 * admin/users.php — User management
 * Role: Admin only.
 *
 * GET              → list all users
 * GET ?add=1       → show add user form
 * POST ?add=1      → validate + insert new user with bcrypt
 * GET ?toggle=<id> → enable / disable user
 *
 * Admin cannot disable their own account.
 * Password set at creation — no reset UI in this phase.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';
require_once ROOT . '/includes/flash.php';

guardAuth();
guardRole([ROLE_ADMIN]);

$adminId = $_SESSION['usr_id'];

// ── Toggle enable / disable ───────────────────────────────
if (isset($_GET['toggle']) && is_numeric($_GET['toggle'])) {
    $tgtId = (int)$_GET['toggle'];

    if ($tgtId === $adminId) {
        flashMsg('You cannot disable your own account.', 'danger');
        header('Location: ' . BASE_URL . 'admin/users.php');
        exit;
    }

    $stmt = $pdo->prepare(
        "SELECT usr_id, is_active, full_name FROM users WHERE usr_id = ?"
    );
    $stmt->execute([$tgtId]);
    $tgt = $stmt->fetch();

    if ($tgt) {
        $newState = $tgt['is_active'] ? 0 : 1;
        $pdo->prepare(
            "UPDATE users SET is_active = ? WHERE usr_id = ?"
        )->execute([$newState, $tgtId]);

        flashMsg(
            htmlspecialchars($tgt['full_name'], ENT_QUOTES, 'UTF-8') .
            ' has been ' . ($newState ? 'enabled' : 'disabled') . '.',
            $newState ? 'success' : 'warning'
        );
    }

    header('Location: ' . BASE_URL . 'admin/users.php');
    exit;
}

// ── Add user form + handler ───────────────────────────────
$showAdd = isset($_GET['add']);
$errors  = [];
$frmData = ['full_name' => '', 'email' => '', 'phone' => '', 'role_id' => ''];

if ($showAdd && $_SERVER['REQUEST_METHOD'] === 'POST') {

    $fullName = trim($_POST['full_name'] ?? '');
    $email    = trim($_POST['email']     ?? '');
    $phone    = trim($_POST['phone']     ?? '');
    $roleId   = isset($_POST['role_id']) && is_numeric($_POST['role_id'])
                ? (int)$_POST['role_id'] : 0;
    $pwd      = $_POST['pwd']            ?? '';
    $pwdConf  = $_POST['pwd_confirm']    ?? '';

    // ── Server-side validation ────────────────────────────
    if ($fullName === '') {
        $errors['full_name'] = 'Full name is required.';
    } elseif (strlen($fullName) < 2 || strlen($fullName) > 100) {
        $errors['full_name'] = 'Name must be 2–100 characters.';
    }

    if ($email === '') {
        $errors['email'] = 'Email is required.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'Enter a valid email address.';
    } else {
        $chk = $pdo->prepare("SELECT usr_id FROM users WHERE email = ?");
        $chk->execute([$email]);
        if ($chk->fetch()) {
            $errors['email'] = 'This email is already registered.';
        }
    }

    if ($phone !== '' && !preg_match('/^\d{10}$/', $phone)) {
        $errors['phone'] = 'Phone must be exactly 10 digits.';
    }

    if (!in_array($roleId, [ROLE_ADMIN, ROLE_STAFF, ROLE_USER], true)) {
        $errors['role_id'] = 'Please select a valid role.';
    }

    if (strlen($pwd) < 8) {
        $errors['pwd'] = 'Password must be at least 8 characters.';
    } elseif ($pwd !== $pwdConf) {
        $errors['pwd_confirm'] = 'Passwords do not match.';
    }

    // ── Insert ────────────────────────────────────────────
    if (empty($errors)) {
        $hash = password_hash($pwd, PASSWORD_DEFAULT);

        $ins = $pdo->prepare("
            INSERT INTO users (role_id, full_name, email, phone, pwd_hash)
            VALUES (?, ?, ?, ?, ?)
        ");
        $ins->execute([
            $roleId,
            $fullName,
            $email,
            $phone ?: null,
            $hash,
        ]);

        flashMsg(
            "User '{$fullName}' created successfully.",
            'success'
        );
        header('Location: ' . BASE_URL . 'admin/users.php');
        exit;
    }

    $frmData = [
        'full_name' => $fullName,
        'email'     => $email,
        'phone'     => $phone,
        'role_id'   => $roleId,
    ];
}

// ── Load user list ────────────────────────────────────────
$users = $pdo->query("
    SELECT u.usr_id, u.full_name, u.email, u.phone,
           u.is_active, u.created_at, u.last_login,
           r.role_name, r.role_slug,
           COUNT(DISTINCT c.cmplt_id)  AS complaint_count,
           COUNT(DISTINCT a.assign_id) AS assignment_count
    FROM   users u
    JOIN   roles r ON r.role_id = u.role_id
    LEFT JOIN complaints  c ON c.usr_id   = u.usr_id
    LEFT JOIN assignments a ON a.staff_id = u.usr_id AND a.is_active = 1
    GROUP  BY u.usr_id, u.full_name, u.email, u.phone,
              u.is_active, u.created_at, u.last_login,
              r.role_name, r.role_slug
    ORDER  BY r.role_id ASC, u.full_name ASC
")->fetchAll();

// Roles for add form dropdown
$roles = $pdo->query(
    "SELECT role_id, role_name, role_slug FROM roles ORDER BY role_id"
)->fetchAll();

$pageTitle = 'User Management';
$activeNav = 'users';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header d-flex align-items-center justify-content-between">
    <div>
        <h1><i class="bi bi-people me-2"></i>User Management</h1>
        <p>Manage system users — add, enable, and disable accounts</p>
    </div>
    <a href="?add=1" class="btn btn-primary">
        <i class="bi bi-person-plus me-1"></i> Add User
    </a>
</div>

<!-- ── Add user form (collapsible via ?add=1) ─────────── -->
<?php if ($showAdd): ?>
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-person-plus me-1"></i> New User</span>
        <a href="?" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-x"></i> Cancel
        </a>
    </div>
    <div class="card-body">
    <form method="POST" action="?add=1" id="addUsrFrm" novalidate>
        <div class="row g-3">

            <div class="col-md-6">
                <label for="full_name" class="form-label fw-semibold">
                    Full Name <span class="text-danger">*</span>
                </label>
                <input type="text" id="full_name" name="full_name"
                       class="form-control <?= isset($errors['full_name']) ? 'is-invalid' : '' ?>"
                       value="<?= htmlspecialchars($frmData['full_name'], ENT_QUOTES, 'UTF-8') ?>"
                       maxlength="100" required>
                <?php if (isset($errors['full_name'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['full_name'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="col-md-6">
                <label for="email" class="form-label fw-semibold">
                    Email <span class="text-danger">*</span>
                </label>
                <input type="email" id="email" name="email"
                       class="form-control <?= isset($errors['email']) ? 'is-invalid' : '' ?>"
                       value="<?= htmlspecialchars($frmData['email'], ENT_QUOTES, 'UTF-8') ?>"
                       required>
                <?php if (isset($errors['email'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['email'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="col-md-4">
                <label for="phone" class="form-label fw-semibold">
                    Phone
                    <span class="text-muted small">(optional)</span>
                </label>
                <input type="text" id="phone" name="phone"
                       class="form-control <?= isset($errors['phone']) ? 'is-invalid' : '' ?>"
                       value="<?= htmlspecialchars($frmData['phone'], ENT_QUOTES, 'UTF-8') ?>"
                       maxlength="10"
                       placeholder="10-digit number">
                <?php if (isset($errors['phone'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['phone'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="col-md-4">
                <label for="role_id" class="form-label fw-semibold">
                    Role <span class="text-danger">*</span>
                </label>
                <select id="role_id" name="role_id"
                        class="form-select <?= isset($errors['role_id']) ? 'is-invalid' : '' ?>"
                        required>
                    <option value="">— Select Role —</option>
                    <?php foreach ($roles as $role): ?>
                    <option value="<?= $role['role_id'] ?>"
                        <?= (int)$frmData['role_id'] === (int)$role['role_id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($role['role_name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['role_id'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['role_id'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="col-md-4">
                <!-- spacer for layout -->
            </div>

            <div class="col-md-4">
                <label for="pwd" class="form-label fw-semibold">
                    Password <span class="text-danger">*</span>
                </label>
                <input type="password" id="pwd" name="pwd"
                       class="form-control <?= isset($errors['pwd']) ? 'is-invalid' : '' ?>"
                       minlength="8"
                       placeholder="Min 8 characters"
                       required>
                <?php if (isset($errors['pwd'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['pwd'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="col-md-4">
                <label for="pwd_confirm" class="form-label fw-semibold">
                    Confirm Password <span class="text-danger">*</span>
                </label>
                <input type="password" id="pwd_confirm" name="pwd_confirm"
                       class="form-control <?= isset($errors['pwd_confirm']) ? 'is-invalid' : '' ?>"
                       placeholder="Re-enter password"
                       required>
                <?php if (isset($errors['pwd_confirm'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['pwd_confirm'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php endif; ?>
            </div>

        </div><!-- /row -->

        <div class="mt-3 d-flex gap-2">
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-check-circle me-1"></i> Create User
            </button>
            <a href="?" class="btn btn-outline-secondary">Cancel</a>
        </div>

    </form>
    </div>
</div>
<?php endif; ?>

<!-- ── User list ──────────────────────────────────────── -->
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span>
            <i class="bi bi-list-ul me-1"></i> All Users
            <span class="badge bg-secondary ms-1"><?= count($users) ?></span>
        </span>
        <small class="text-muted">
            Active: <?= count(array_filter($users, fn($u) => $u['is_active'])) ?>
            &nbsp;|&nbsp;
            Inactive: <?= count(array_filter($users, fn($u) => !$u['is_active'])) ?>
        </small>
    </div>
    <div class="card-body p-0">
    <div class="table-responsive">
    <table class="table table-hover tbl-main mb-0">
        <thead>
            <tr>
                <th>Name</th>
                <th>Email</th>
                <th>Phone</th>
                <th>Role</th>
                <th>Activity</th>
                <th>Last Login</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
        <?php
        $roleColors = [
            'admin' => 'primary',
            'staff' => 'info',
            'user'  => 'secondary',
        ];
        foreach ($users as $usr):
            $isSelf = (int)$usr['usr_id'] === $adminId;
        ?>
        <tr class="<?= !$usr['is_active'] ? 'table-secondary opacity-75' : '' ?>">
            <td class="fw-semibold">
                <?= htmlspecialchars($usr['full_name'], ENT_QUOTES, 'UTF-8') ?>
                <?php if ($isSelf): ?>
                <span class="badge bg-light text-dark border ms-1"
                      style="font-size:.65rem">You</span>
                <?php endif; ?>
            </td>
            <td class="small">
                <?= htmlspecialchars($usr['email'], ENT_QUOTES, 'UTF-8') ?>
            </td>
            <td class="small text-muted">
                <?= $usr['phone']
                    ? htmlspecialchars($usr['phone'], ENT_QUOTES, 'UTF-8')
                    : '—' ?>
            </td>
            <td>
                <span class="badge bg-<?= $roleColors[$usr['role_slug']] ?? 'secondary' ?>">
                    <?= htmlspecialchars($usr['role_name'], ENT_QUOTES, 'UTF-8') ?>
                </span>
            </td>
            <td class="small text-muted">
                <?php if ($usr['role_slug'] === 'user'): ?>
                    <?= (int)$usr['complaint_count'] ?> complaint(s)
                <?php elseif ($usr['role_slug'] === 'staff'): ?>
                    <?= (int)$usr['assignment_count'] ?> active assignment(s)
                <?php else: ?>
                    —
                <?php endif; ?>
            </td>
            <td class="small text-muted">
                <?= $usr['last_login']
                    ? date('d M Y, H:i', strtotime($usr['last_login']))
                    : 'Never' ?>
            </td>
            <td>
                <?php if ($usr['is_active']): ?>
                <span class="badge bg-success">Active</span>
                <?php else: ?>
                <span class="badge bg-secondary">Inactive</span>
                <?php endif; ?>
            </td>
            <td>
                <?php if (!$isSelf): ?>
                <a href="?toggle=<?= $usr['usr_id'] ?>"
                   class="btn btn-sm <?= $usr['is_active']
                       ? 'btn-outline-warning'
                       : 'btn-outline-success' ?>"
                   data-confirm="<?= $usr['is_active']
                       ? 'Disable ' . htmlspecialchars($usr['full_name'], ENT_QUOTES, 'UTF-8') . '?'
                       : 'Enable '  . htmlspecialchars($usr['full_name'], ENT_QUOTES, 'UTF-8') . '?' ?>">
                    <i class="bi bi-<?= $usr['is_active'] ? 'person-dash' : 'person-check' ?>"></i>
                    <?= $usr['is_active'] ? 'Disable' : 'Enable' ?>
                </a>
                <?php else: ?>
                <span class="text-muted small">—</span>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    </div>
</div>

<script>
'use strict';
document.getElementById('addUsrFrm')?.addEventListener('submit', function(e) {
    let valid = true;

    const name = document.getElementById('full_name');
    if (name && name.value.trim().length < 2) {
        name.classList.add('is-invalid'); valid = false;
    }

    const email = document.getElementById('email');
    const emailRx = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
    if (email && !emailRx.test(email.value.trim())) {
        email.classList.add('is-invalid'); valid = false;
    }

    const phone = document.getElementById('phone');
    if (phone && phone.value !== '' && !/^\d{10}$/.test(phone.value)) {
        phone.classList.add('is-invalid'); valid = false;
    }

    const role = document.getElementById('role_id');
    if (role && !role.value) {
        role.classList.add('is-invalid'); valid = false;
    }

    const pwd     = document.getElementById('pwd');
    const pwdConf = document.getElementById('pwd_confirm');
    if (pwd && pwd.value.length < 8) {
        pwd.classList.add('is-invalid'); valid = false;
    }
    if (pwdConf && pwd && pwdConf.value !== pwd.value) {
        pwdConf.classList.add('is-invalid'); valid = false;
    }

    if (!valid) e.preventDefault();
});

// Clear is-invalid on input
['full_name','email','phone','role_id','pwd','pwd_confirm'].forEach(id => {
    document.getElementById(id)?.addEventListener('input', function() {
        this.classList.remove('is-invalid');
    });
});
</script>

<?php require_once ROOT . '/includes/footer.php'; ?>
