<?php
/**
 * complaints/assign.php — Assign complaint to staff member
 * Role: Admin only.
 *
 * GET  → shows complaint summary + staff dropdown + note field
 * POST → deactivates previous assignment (if any), inserts new
 *        assignment, updates status to Assigned, writes history.
 *
 * Re-assigning is allowed — previous assignment marked is_active=0.
 * Status forced to ST_ASSIGNED on every new assignment.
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

// ── Load complaint ────────────────────────────────────────
$cmpltId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$cmpltId) {
    flashMsg('Invalid complaint.', 'danger');
    header('Location: ' . BASE_URL . 'complaints/all_complaints.php');
    exit;
}

$stmt = $pdo->prepare("
    SELECT c.cmplt_id, c.cmplt_code, c.title,
           c.status_id, c.is_escalated,
           s.status_name, s.status_slug,
           cat.cat_name AS category,
           ar.area_name AS spot
    FROM   complaints c
    JOIN   status_master s          ON s.status_id = c.status_id
    JOIN   complaint_categories cat ON cat.cat_id  = c.cat_id
    JOIN   area_master ar           ON ar.area_id  = c.area_id
    WHERE  c.cmplt_id = ?
");
$stmt->execute([$cmpltId]);
$complaint = $stmt->fetch();

if (!$complaint) {
    flashMsg('Complaint not found.', 'danger');
    header('Location: ' . BASE_URL . 'complaints/all_complaints.php');
    exit;
}

// ── Current active assignment (if any) ───────────────────
$curAssign = $pdo->prepare("
    SELECT a.assign_id, a.note, u.full_name AS staff_name, u.usr_id AS staff_id
    FROM   assignments a
    JOIN   users u ON u.usr_id = a.staff_id
    WHERE  a.cmplt_id = ? AND a.is_active = 1
    LIMIT  1
");
$curAssign->execute([$cmpltId]);
$currentAssign = $curAssign->fetch();

// ── Active staff list ─────────────────────────────────────
$staffList = $pdo->query("
    SELECT u.usr_id, u.full_name,
           COUNT(a.assign_id) AS active_count
    FROM   users u
    LEFT JOIN assignments a ON a.staff_id  = u.usr_id
                            AND a.is_active = 1
    WHERE  u.role_id   = " . ROLE_STAFF . "
    AND    u.is_active = 1
    GROUP  BY u.usr_id, u.full_name
    ORDER  BY active_count ASC, u.full_name ASC
")->fetchAll();

$errors  = [];
$frmData = [
    'staff_id' => $currentAssign['staff_id'] ?? '',
    'note'     => $currentAssign['note']     ?? '',
];

// ── POST: validate + assign ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $staffId = isset($_POST['staff_id']) && is_numeric($_POST['staff_id'])
               ? (int)$_POST['staff_id'] : 0;
    $note    = trim($_POST['note'] ?? '');

    // Validate staff exists and is active
    if (!$staffId) {
        $errors['staff_id'] = 'Please select a staff member.';
    } else {
        $chk = $pdo->prepare(
            "SELECT usr_id FROM users WHERE usr_id = ? AND role_id = ? AND is_active = 1"
        );
        $chk->execute([$staffId, ROLE_STAFF]);
        if (!$chk->fetch()) {
            $errors['staff_id'] = 'Selected staff member is invalid or inactive.';
        }
    }

    if ($note !== '' && strlen($note) > 300) {
        $errors['note'] = 'Note cannot exceed 300 characters.';
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            $now = date('Y-m-d H:i:s');

            // Deactivate previous assignment
            $pdo->prepare("
                UPDATE assignments
                SET    is_active = 0
                WHERE  cmplt_id  = ?
            ")->execute([$cmpltId]);

            // Insert new assignment
            $ins = $pdo->prepare("
                INSERT INTO assignments
                    (cmplt_id, staff_id, assigned_by, assigned_at, is_active, note)
                VALUES (?, ?, ?, ?, 1, ?)
            ");
            $ins->execute([
                $cmpltId,
                $staffId,
                $adminId,
                $now,
                $note ?: null,
            ]);

            // Force status to Assigned
            $oldStatusId = (int)$complaint['status_id'];
            $pdo->prepare("
                UPDATE complaints
                SET    status_id = ?
                WHERE  cmplt_id  = ?
            ")->execute([ST_ASSIGNED, $cmpltId]);

            // Fetch assigned staff name for history remark
            $staffName = $pdo->prepare(
                "SELECT full_name FROM users WHERE usr_id = ?"
            );
            $staffName->execute([$staffId]);
            $staffNameVal = $staffName->fetchColumn();

            // Write history
            $hist = $pdo->prepare("
                INSERT INTO complaint_history
                    (cmplt_id, changed_by, old_status_id, new_status_id, remark, changed_at)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $hist->execute([
                $cmpltId,
                $adminId,
                $oldStatusId,
                ST_ASSIGNED,
                "Assigned to {$staffNameVal}" . ($note ? " — Note: {$note}" : ''),
                $now,
            ]);

            $pdo->commit();

            flashMsg(
                "Complaint {$complaint['cmplt_code']} assigned to {$staffNameVal}.",
                'success'
            );
            header('Location: ' . BASE_URL . 'complaints/view.php?id=' . $cmpltId);
            exit;

        } catch (PDOException $e) {
            $pdo->rollBack();
            $errors['db'] = APP_DEBUG
                ? 'DB error: ' . $e->getMessage()
                : 'Assignment failed. Please try again.';
        }
    }

    $frmData = ['staff_id' => $staffId, 'note' => $note];
}

$pageTitle = 'Assign Staff — ' . $complaint['cmplt_code'];
$activeNav = 'complaints';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header">
    <h1><i class="bi bi-person-plus me-2"></i>Assign Staff</h1>
    <p>
        <a href="<?= BASE_URL ?>complaints/view.php?id=<?= $cmpltId ?>"
           class="text-decoration-none">
            <i class="bi bi-arrow-left"></i>
            Back to <?= htmlspecialchars($complaint['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
        </a>
    </p>
</div>

<?php if (isset($errors['db'])): ?>
<div class="alert alert-danger">
    <?= htmlspecialchars($errors['db'], ENT_QUOTES, 'UTF-8') ?>
</div>
<?php endif; ?>

<div class="row">
<div class="col-lg-7">
<div class="card">
    <div class="card-header">
        <i class="bi bi-person-check me-1"></i>
        Assign —
        <strong><?= htmlspecialchars($complaint['cmplt_code'], ENT_QUOTES, 'UTF-8') ?></strong>
        <?php if ($currentAssign): ?>
        <span class="badge bg-warning text-dark ms-2">Reassignment</span>
        <?php endif; ?>
    </div>
    <div class="card-body">

        <?php if ($currentAssign): ?>
        <div class="alert alert-warning py-2 small mb-3">
            <i class="bi bi-exclamation-triangle me-1"></i>
            Currently assigned to
            <strong><?= htmlspecialchars($currentAssign['staff_name'], ENT_QUOTES, 'UTF-8') ?></strong>.
            Saving will reassign and mark the previous assignment inactive.
        </div>
        <?php endif; ?>

        <form method="POST" action="" id="assignFrm" novalidate>

            <!-- Staff select with active complaint count -->
            <div class="mb-3">
                <label for="staff_id" class="form-label fw-semibold">
                    Assign To <span class="text-danger">*</span>
                </label>
                <select id="staff_id" name="staff_id"
                        class="form-select <?= isset($errors['staff_id']) ? 'is-invalid' : '' ?>"
                        required>
                    <option value="">— Select Staff Member —</option>
                    <?php foreach ($staffList as $staff): ?>
                    <option value="<?= $staff['usr_id'] ?>"
                        <?= (int)$frmData['staff_id'] === (int)$staff['usr_id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($staff['full_name'], ENT_QUOTES, 'UTF-8') ?>
                        (<?= $staff['active_count'] ?> active)
                    </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['staff_id'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['staff_id'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php else: ?>
                <div class="form-text">
                    Number in parentheses shows current active complaint count.
                    Lower = less busy.
                </div>
                <?php endif; ?>
            </div>

            <!-- Assignment note -->
            <div class="mb-4">
                <label for="note" class="form-label fw-semibold">
                    Assignment Note
                    <span class="text-muted small">(optional)</span>
                </label>
                <textarea id="note" name="note"
                          class="form-control <?= isset($errors['note']) ? 'is-invalid' : '' ?>"
                          rows="2"
                          maxlength="300"
                          placeholder="Any specific instructions for the staff member…"
                          ><?= htmlspecialchars($frmData['note'], ENT_QUOTES, 'UTF-8') ?></textarea>
                <?php if (isset($errors['note'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['note'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-check-circle me-1"></i>
                    <?= $currentAssign ? 'Reassign' : 'Assign' ?>
                </button>
                <a href="<?= BASE_URL ?>complaints/view.php?id=<?= $cmpltId ?>"
                   class="btn btn-outline-secondary">Cancel</a>
            </div>

        </form>
    </div>
</div>
</div>

<!-- Complaint summary sidebar -->
<div class="col-lg-5 mt-3 mt-lg-0">
    <div class="card">
        <div class="card-header">
            <i class="bi bi-file-earmark-text me-1"></i> Complaint Summary
        </div>
        <div class="card-body small">
            <div class="mb-2">
                <span class="text-muted">Code:</span>
                <strong class="ms-1">
                    <?= htmlspecialchars($complaint['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
                </strong>
            </div>
            <div class="mb-2">
                <span class="text-muted">Title:</span>
                <div><?= htmlspecialchars($complaint['title'], ENT_QUOTES, 'UTF-8') ?></div>
            </div>
            <div class="mb-2">
                <span class="text-muted">Category:</span>
                <span class="ms-1">
                    <?= htmlspecialchars($complaint['category'], ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
            <div class="mb-2">
                <span class="text-muted">Spot:</span>
                <span class="ms-1">
                    <?= htmlspecialchars($complaint['spot'], ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
            <div class="mb-2">
                <span class="text-muted">Status:</span>
                <span class="badge badge-<?= str_replace('_','',$complaint['status_slug']) ?> ms-1">
                    <?= htmlspecialchars($complaint['status_name'], ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
            <?php if ($complaint['is_escalated']): ?>
            <div>
                <span class="badge bg-danger">ESCALATED</span>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($staffList)): ?>
    <div class="card mt-3">
        <div class="card-header small">
            <i class="bi bi-people me-1"></i> Staff Workload
        </div>
        <div class="card-body p-0">
            <table class="table table-sm mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th>Staff Member</th>
                        <th class="text-end">Active</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($staffList as $s): ?>
                <tr>
                    <td><?= htmlspecialchars($s['full_name'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td class="text-end">
                        <span class="badge <?= $s['active_count'] > 5
                            ? 'bg-danger' : ($s['active_count'] > 2
                            ? 'bg-warning text-dark' : 'bg-success') ?>">
                            <?= $s['active_count'] ?>
                        </span>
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

<script>
'use strict';
document.getElementById('assignFrm')?.addEventListener('submit', function(e) {
    const sel = document.getElementById('staff_id');
    if (!sel.value) {
        sel.classList.add('is-invalid');
        e.preventDefault();
    }
});
document.getElementById('staff_id')?.addEventListener('change', function() {
    this.classList.remove('is-invalid');
});
</script>

<?php require_once ROOT . '/includes/footer.php'; ?>
