<?php
/**
 * complaints/reopen.php — User reopen request
 * Role: User only.
 * Sets reopen_requested=1. Admin must approve (even-U rule).
 *
 * GET  → confirmation form
 * POST → validates ownership + status, sets flag, writes history
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';
require_once ROOT . '/includes/flash.php';

guardAuth();
guardRole([ROLE_USER]);

$usrId   = $_SESSION['usr_id'];
$cmpltId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$cmpltId) {
    flashMsg('Invalid complaint.', 'danger');
    header('Location: ' . BASE_URL . 'complaints/my_complaints.php');
    exit;
}

// ── Load + ownership check ────────────────────────────────
$stmt = $pdo->prepare("
    SELECT c.cmplt_id, c.cmplt_code, c.title,
           c.status_id, c.usr_id,
           c.reopen_requested,
           s.status_slug
    FROM   complaints c
    JOIN   status_master s ON s.status_id = c.status_id
    WHERE  c.cmplt_id = ?
");
$stmt->execute([$cmpltId]);
$complaint = $stmt->fetch();

if (!$complaint || (int)$complaint['usr_id'] !== $usrId) {
    flashMsg('Complaint not found or access denied.', 'danger');
    header('Location: ' . BASE_URL . 'complaints/my_complaints.php');
    exit;
}

// Only resolved or closed complaints can be reopened
if (!in_array($complaint['status_slug'], ['resolved', 'closed'], true)) {
    flashMsg('Only resolved or closed complaints can be reopened.', 'warning');
    header('Location: ' . BASE_URL . 'complaints/view.php?id=' . $cmpltId);
    exit;
}

// Already requested
if ($complaint['reopen_requested']) {
    flashMsg('A reopen request is already pending for this complaint.', 'info');
    header('Location: ' . BASE_URL . 'complaints/view.php?id=' . $cmpltId);
    exit;
}

$errors = [];

// ── POST ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $reason = trim($_POST['reason'] ?? '');

    if ($reason === '') {
        $errors['reason'] = 'Please provide a reason for reopening.';
    } elseif (strlen($reason) < 10) {
        $errors['reason'] = 'Reason must be at least 10 characters.';
    } elseif (strlen($reason) > 500) {
        $errors['reason'] = 'Reason cannot exceed 500 characters.';
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            $now = date('Y-m-d H:i:s');

            // Set reopen_requested flag
            $pdo->prepare("
                UPDATE complaints
                SET    reopen_requested = 1
                WHERE  cmplt_id = ?
            ")->execute([$cmpltId]);

            // Write to history — status unchanged until admin approves
            $pdo->prepare("
                INSERT INTO complaint_history
                    (cmplt_id, changed_by, old_status_id,
                     new_status_id, remark, changed_at)
                VALUES (?, ?, ?, ?, ?, ?)
            ")->execute([
                $cmpltId,
                $usrId,
                $complaint['status_id'],
                $complaint['status_id'],   // status unchanged
                'Reopen requested by complainant. Reason: ' . $reason,
                $now,
            ]);

            $pdo->commit();

            flashMsg(
                'Reopen request submitted for ' . $complaint['cmplt_code'] .
                '. A supervisor will review it shortly.',
                'success'
            );
            header('Location: ' . BASE_URL . 'complaints/view.php?id=' . $cmpltId);
            exit;

        } catch (PDOException $e) {
            $pdo->rollBack();
            $errors['db'] = APP_DEBUG ? $e->getMessage() : 'Request failed. Try again.';
        }
    }
}

$pageTitle = 'Request Reopen — ' . $complaint['cmplt_code'];
$activeNav = 'my_complaints';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header">
    <h1><i class="bi bi-arrow-repeat me-2"></i>Request Reopen</h1>
    <p>
        <a href="<?= BASE_URL ?>complaints/view.php?id=<?= $cmpltId ?>"
           class="text-decoration-none">
            <i class="bi bi-arrow-left"></i>
            Back to <?= htmlspecialchars($complaint['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
        </a>
    </p>
</div>

<div class="row">
<div class="col-lg-6">
<div class="card">
    <div class="card-header">
        <i class="bi bi-arrow-repeat me-1"></i>
        Reopen — <strong><?= htmlspecialchars($complaint['cmplt_code'], ENT_QUOTES, 'UTF-8') ?></strong>
    </div>
    <div class="card-body">

        <div class="alert alert-info py-2 small mb-3">
            <i class="bi bi-info-circle me-1"></i>
            Your request will be reviewed by a supervisor before the complaint
            is reassigned. This is required by the system policy (even-U rule).
        </div>

        <?php if (isset($errors['db'])): ?>
        <div class="alert alert-danger small">
            <?= htmlspecialchars($errors['db'], ENT_QUOTES, 'UTF-8') ?>
        </div>
        <?php endif; ?>

        <form method="POST" action="" id="reopenFrm" novalidate>

            <div class="mb-3 p-2 rounded small"
                 style="background:var(--clr-bg);border:1px solid var(--clr-border)">
                <div class="text-muted mb-1">Complaint:</div>
                <strong><?= htmlspecialchars($complaint['title'], ENT_QUOTES, 'UTF-8') ?></strong>
            </div>

            <div class="mb-4">
                <label for="reason" class="form-label fw-semibold">
                    Reason for Reopening <span class="text-danger">*</span>
                </label>
                <textarea id="reason" name="reason"
                          class="form-control <?= isset($errors['reason']) ? 'is-invalid' : '' ?>"
                          rows="4"
                          maxlength="500"
                          placeholder="Explain why the resolution was unsatisfactory and what still needs to be done (min 10 characters)"
                          required><?= htmlspecialchars($_POST['reason'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                <?php if (isset($errors['reason'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['reason'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-warning fw-semibold"
                        data-confirm="Submit reopen request for supervisor review?">
                    <i class="bi bi-arrow-repeat me-1"></i> Submit Request
                </button>
                <a href="<?= BASE_URL ?>complaints/view.php?id=<?= $cmpltId ?>"
                   class="btn btn-outline-secondary">Cancel</a>
            </div>

        </form>
    </div>
</div>
</div>
</div>

<script>
'use strict';
document.getElementById('reopenFrm')?.addEventListener('submit', function(e) {
    const r = document.getElementById('reason');
    if (r.value.trim().length < 10) {
        r.classList.add('is-invalid');
        e.preventDefault();
    }
});
document.getElementById('reason')?.addEventListener('input', function() {
    this.classList.remove('is-invalid');
});
</script>

<?php require_once ROOT . '/includes/footer.php'; ?>
