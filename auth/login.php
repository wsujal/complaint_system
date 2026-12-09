<?php
/**
 * login.php — Authentication entry point
 * Handles both GET (show form) and POST (process login).
 * Single-file handler pattern: keeps related logic together.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';

// Already logged in → redirect to dashboard
if (!empty($_SESSION['usr_id'])) {
    header('Location: ' . BASE_URL . 'dashboard/' . currentRoleSlug() . '.php');
    exit;
}

$err     = '';
$ref     = $_GET['ref'] ?? '';
$refMsgs = [
    'timeout'   => 'Your session expired. Please log in again.',
    'guard'     => 'Please log in to access that page.',
    'forbidden' => 'You do not have permission to access that page.',
    'logout'    => 'You have been logged out successfully.',
];
$refMsg  = $refMsgs[$ref] ?? '';
$refType = ($ref === 'logout') ? 'success' : 'warning';

// ── POST: process login ───────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $email = trim($_POST['email'] ?? '');
    $pwd   = $_POST['pwd'] ?? '';

    // Basic server-side validation
    if ($email === '' || $pwd === '') {
        $err = 'Email and password are required.';

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $err = 'Enter a valid email address.';

    } else {
        // Fetch user + role in one query
        $stmt = $pdo->prepare("
            SELECT u.usr_id, u.full_name, u.pwd_hash,
                   u.is_active, u.role_id,
                   r.role_slug
            FROM   users u
            JOIN   roles r ON r.role_id = u.role_id
            WHERE  u.email = ?
            LIMIT  1
        ");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($pwd, $user['pwd_hash'])) {
            // Intentionally vague — don't reveal which part was wrong
            $err = 'Invalid email or password.';

        } elseif (!(bool)$user['is_active']) {
            $err = 'Your account is inactive. Contact the administrator.';

        } else {
            // ── Successful login ──────────────────────────
            session_regenerate_id(true);   // prevent session fixation

            $_SESSION['usr_id']    = (int)$user['usr_id'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['role_id']   = (int)$user['role_id'];
            $_SESSION['role_slug'] = $user['role_slug'];
            $_SESSION['last_active'] = time();

            // Update last_login timestamp
            $upd = $pdo->prepare(
                "UPDATE users SET last_login = NOW() WHERE usr_id = ?"
            );
            $upd->execute([$user['usr_id']]);

            // Cookie: remember last selected area (satisfies cookie requirement)
            // Value set later when user actually picks an area; init here as empty
            if (!isset($_COOKIE[COOKIE_AREA])) {
                setcookie(
                    COOKIE_AREA, '',
                    time() + COOKIE_LIFETIME,
                    '/', '', false, true   // httpOnly
                );
            }

            header('Location: ' . BASE_URL . 'dashboard/' . $user['role_slug'] . '.php');
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login — <?= APP_NAME ?></title>

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH"
          crossorigin="anonymous">
    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/main.css">
</head>
<body>

<div class="login-wrap">
    <div class="login-card">

        <!-- Logo / branding -->
        <div class="login-card__logo">
            <div style="font-size:2.5rem; color:var(--clr-primary)">
                <i class="bi bi-lightning-charge-fill"></i>
            </div>
            <h2><?= APP_NAME ?></h2>
            <p>Lighting &amp; Electrical Fault Tracker<br>GEC Bhavnagar</p>
        </div>

        <!-- Redirect message (timeout / forbidden / logout) -->
        <?php if ($refMsg): ?>
        <div class="alert alert-<?= $refType ?> py-2 small" role="alert">
            <i class="bi bi-info-circle me-1"></i>
            <?= htmlspecialchars($refMsg, ENT_QUOTES, 'UTF-8') ?>
        </div>
        <?php endif; ?>

        <!-- Error message -->
        <?php if ($err): ?>
        <div class="alert alert-danger py-2 small" role="alert">
            <i class="bi bi-exclamation-triangle me-1"></i>
            <?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?>
        </div>
        <?php endif; ?>

        <!-- Login form -->
        <form method="POST" action="" id="loginFrm" novalidate>

            <div class="mb-3">
                <label for="email" class="form-label">Email address</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-envelope"></i></span>
                    <input type="email"
                           id="email" name="email"
                           class="form-control"
                           placeholder="you@gec.edu"
                           value="<?= htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                           required autofocus>
                </div>
            </div>

            <div class="mb-4">
                <label for="pwd" class="form-label">Password</label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-lock"></i></span>
                    <input type="password"
                           id="pwd" name="pwd"
                           class="form-control"
                           placeholder="••••••••"
                           required>
                    <button type="button"
                            class="btn btn-outline-secondary"
                            id="togglePwd"
                            tabindex="-1"
                            title="Show/hide password">
                        <i class="bi bi-eye" id="eyeIcon"></i>
                    </button>
                </div>
            </div>

            <button type="submit" class="btn btn-primary w-100 fw-semibold">
                <i class="bi bi-box-arrow-in-right me-1"></i> Log In
            </button>

        </form>

        <!-- Demo credentials hint (remove before final submission) -->
        <?php if (APP_DEBUG): ?>
        <div class="mt-3 p-2 rounded small"
             style="background:#f8f9fa; font-size:.75rem; color:var(--clr-muted)">
            <strong>Dev credentials:</strong><br>
            Admin: admin@gec.edu &nbsp;|&nbsp;
            Staff: staff1@gec.edu &nbsp;|&nbsp;
            User:  user1@gec.edu<br>
            Password for all: <code>password</code>
            <!-- ⚠ WARNING: Remove APP_DEBUG block before submission -->
        </div>
        <?php endif; ?>

    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-YvpcrYf0tY3lHB60NNkmXc4s9bIOgUxi8T/jzmcqTuWVboSwRJhqJl16/n4p1p1p"
        crossorigin="anonymous"></script>

<script>
'use strict';
// ── Client-side validation ────────────────────────────────
document.getElementById('loginFrm').addEventListener('submit', function(e) {
    const email = document.getElementById('email').value.trim();
    const pwd   = document.getElementById('pwd').value;
    const emailRx = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

    if (!email || !emailRx.test(email)) {
        e.preventDefault();
        document.getElementById('email').classList.add('is-invalid');
        return;
    }
    if (pwd.length < 6) {
        e.preventDefault();
        document.getElementById('pwd').classList.add('is-invalid');
        return;
    }
});

// Remove is-invalid on input
['email','pwd'].forEach(id => {
    document.getElementById(id).addEventListener('input', function() {
        this.classList.remove('is-invalid');
    });
});

// ── Toggle password visibility ────────────────────────────
document.getElementById('togglePwd').addEventListener('click', function() {
    const inp  = document.getElementById('pwd');
    const icon = document.getElementById('eyeIcon');
    if (inp.type === 'password') {
        inp.type  = 'text';
        icon.className = 'bi bi-eye-slash';
    } else {
        inp.type  = 'password';
        icon.className = 'bi bi-eye';
    }
});
</script>

</body>
</html>
