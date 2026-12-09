<?php
/**
 * complaints/update_status.php — Complaint status update
 * Role: Admin + Staff.
 *
 * GET  → shows current status + allowed next statuses + remark form
 * POST → validates transition against allowed_next, updates status,
 *        writes complaint_history, handles action proof upload on resolve
 *
 * Transition rules read from status_master.allowed_next (CSV of slugs).
 * No hardcoded transitions in PHP — all driven by DB data.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';
require_once ROOT . '/includes/flash.php';

guardAuth();
guardRole([ROLE_ADMIN, ROLE_STAFF]);

$usrId  = $_SESSION['usr_id'];
$roleId = $_SESSION['role_id'];

// ── Load complaint ────────────────────────────────────────
$cmpltId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$cmpltId) {
    flashMsg('Invalid complaint.', 'danger');
    header('Location: ' . BASE_URL . 'dashboard/' . currentRoleSlug() . '.php');
    exit;
}

$stmt = $pdo->prepare("
    SELECT c.cmplt_id, c.cmplt_code, c.title, c.usr_id,
           c.status_id, c.is_escalated,
           s.status_name, s.status_slug, s.allowed_next
    FROM   complaints c
    JOIN   status_master s ON s.status_id = c.status_id
    WHERE  c.cmplt_id = ?
");
$stmt->execute([$cmpltId]);
$complaint = $stmt->fetch();

if (!$complaint) {
    flashMsg('Complaint not found.', 'danger');
    header('Location: ' . BASE_URL . 'dashboard/' . currentRoleSlug() . '.php');
    exit;
}

// ── Staff: must be actively assigned ─────────────────────
if ($roleId === ROLE_STAFF) {
    $chk = $pdo->prepare("
        SELECT assign_id FROM assignments
        WHERE  cmplt_id = ? AND staff_id = ? AND is_active = 1
    ");
    $chk->execute([$cmpltId, $usrId]);
    if (!$chk->fetch()) {
        flashMsg('You are not assigned to this complaint.', 'danger');
        header('Location: ' . BASE_URL . 'dashboard/staff.php');
        exit;
    }
}

// ── Parse allowed next statuses from CSV ─────────────────
$allowedSlugs = array_filter(
    array_map('trim', explode(',', $complaint['allowed_next'] ?? ''))
);

// Fetch full status records for allowed transitions
$nextStatuses = [];
if (!empty($allowedSlugs)) {
    $placeholders = implode(',', array_fill(0, count($allowedSlugs), '?'));
    $nxtStmt = $pdo->prepare("
        SELECT status_id, status_name, status_slug, color_code
        FROM   status_master
        WHERE  status_slug IN ({$placeholders})
        ORDER  BY status_id ASC
    ");
    $nxtStmt->execute($allowedSlugs);
    $nextStatuses = $nxtStmt->fetchAll();
}

// ── File upload helper (action proof on resolve) ──────────
function handleActionProof(array $file): array
{
    if ($file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'skipped' => true];   // optional on resolve
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'err' => 'File upload failed.'];
    }
    $sizeKb = (int)ceil($file['size'] / 1024);
    if ($sizeKb > UPLOAD_MAX_KB) {
        return ['ok' => false, 'err' => 'File exceeds ' . UPLOAD_MAX_KB . ' KB.'];
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($file['tmp_name']);
    if (!in_array($mime, UPLOAD_ALLOWED, true)) {
        return ['ok' => false, 'err' => 'Only JPG, PNG and PDF allowed.'];
    }
    $extMap     = ['image/jpeg'=>'jpg','image/png'=>'png','application/pdf'=>'pdf'];
    $ext        = $extMap[$mime];
    $stored     = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $dest       = UPLOAD_DIR . $stored;
    if (!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR, 0755, true);
    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        return ['ok' => false, 'err' => 'Could not save file.'];
    }
    return [
        'ok'          => true,
        'skipped'     => false,
        'stored_name' => $stored,
        'orig_name'   => basename($file['name']),
        'size_kb'     => $sizeKb,
        'mime'        => $mime,
    ];
}

$errors = [];

// ── POST: validate + update ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $newSlug = trim($_POST['new_status'] ?? '');
    $remark  = trim($_POST['remark']     ?? '');

    // Validate new status is in allowed_next
    $targetStatus = null;
    foreach ($nextStatuses as $ns) {
        if ($ns['status_slug'] === $newSlug) {
            $targetStatus = $ns;
            break;
        }
    }

    if (!$targetStatus) {
        $errors['new_status'] = 'Invalid or disallowed status transition.';
    }

    if (empty($remark)) {
        $errors['remark'] = 'A remark is required for every status update.';
    } elseif (strlen($remark) > 500) {
        $errors['remark'] = 'Remark cannot exceed 500 characters.';
    }

    // Action proof — required when resolving
    $uploadResult = ['ok' => true, 'skipped' => true];
    if ($newSlug === 'resolved' && isset($_FILES['action_proof'])) {
        $uploadResult = handleActionProof($_FILES['action_proof']);
        if (!$uploadResult['ok']) {
            $errors['action_proof'] = $uploadResult['err'];
        }
    }

    // ── Perform update in transaction ─────────────────────
    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            $now = date('Y-m-d H:i:s');

            // Update complaint status
            $isEscalated = ($newSlug === 'escalated') ? 1 : $complaint['is_escalated'];
            $closedAt    = in_array($newSlug, ['closed']) ? $now : null;

            $upd = $pdo->prepare("
                UPDATE complaints
                SET    status_id    = ?,
                       is_escalated = ?,
                       closed_at    = COALESCE(?, closed_at)
                WHERE  cmplt_id    = ?
            ");
            $upd->execute([
                $targetStatus['status_id'],
                $isEscalated,
                $closedAt,
                $cmpltId,
            ]);

            // Write history
            $hist = $pdo->prepare("
                INSERT INTO complaint_history
                    (cmplt_id, changed_by, old_status_id, new_status_id, remark, changed_at)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $hist->execute([
                $cmpltId,
                $usrId,
                $complaint['status_id'],
                $targetStatus['status_id'],
                $remark,
                $now,
            ]);

            // Save action proof if uploaded
            if (!$uploadResult['skipped']) {
                $att = $pdo->prepare("
                    INSERT INTO complaint_attachments
                        (cmplt_id, uploaded_by, attach_type,
                         orig_name, stored_name, file_size_kb, mime_type)
                    VALUES (?, ?, 'action_proof', ?, ?, ?, ?)
                ");
                $att->execute([
                    $cmpltId,
                    $usrId,
                    $uploadResult['orig_name'],
                    $uploadResult['stored_name'],
                    $uploadResult['size_kb'],
                    $uploadResult['mime'],
                ]);
            }

            $pdo->commit();

            flashMsg(
                "Status updated to <strong>{$targetStatus['status_name']}</strong> successfully.",
                'success'
            );
            header('Location: ' . BASE_URL . 'complaints/view.php?id=' . $cmpltId);
            exit;

        } catch (PDOException $e) {
            $pdo->rollBack();
            if (!empty($uploadResult['stored_name'])) {
                @unlink(UPLOAD_DIR . $uploadResult['stored_name']);
            }
            $errors['db'] = APP_DEBUG
                ? 'DB error: ' . $e->getMessage()
                : 'Could not update status. Please try again.';
        }
    }
}

$pageTitle = 'Update Status — ' . $complaint['cmplt_code'];
$activeNav = isAdmin() ? 'complaints' : 'my_complaints';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header">
    <h1><i class="bi bi-arrow-right-circle me-2"></i>Update Status</h1>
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
        <i class="bi bi-arrow-left-right me-1"></i>
        Status Transition —
        <strong><?= htmlspecialchars($complaint['cmplt_code'], ENT_QUOTES, 'UTF-8') ?></strong>
    </div>
    <div class="card-body">

        <!-- Current status -->
        <div class="mb-4 d-flex align-items-center gap-3">
            <div class="text-muted small">Current:</div>
            <span class="badge badge-<?= str_replace('_','',$complaint['status_slug']) ?> fs-6">
                <?= htmlspecialchars($complaint['status_name'], ENT_QUOTES, 'UTF-8') ?>
            </span>
            <i class="bi bi-arrow-right text-muted"></i>
            <div class="text-muted small">Next:</div>
        </div>

        <?php if (empty($nextStatuses)): ?>
        <div class="alert alert-secondary">
            <i class="bi bi-lock me-1"></i>
            This complaint is in a terminal state — no further status changes allowed.
        </div>
        <?php else: ?>

        <form method="POST" action=""
              id="statusFrm"
              enctype="multipart/form-data"
              novalidate>

            <!-- Status options -->
            <div class="mb-4">
                <label class="form-label fw-semibold">
                    Select New Status <span class="text-danger">*</span>
                </label>
                <?php if (isset($errors['new_status'])): ?>
                <div class="text-danger small mb-2">
                    <?= htmlspecialchars($errors['new_status'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php endif; ?>
                <div class="d-flex gap-2 flex-wrap">
                    <?php foreach ($nextStatuses as $ns): ?>
                    <div class="form-check">
                        <input class="form-check-input" type="radio"
                               name="new_status"
                               id="st_<?= $ns['status_slug'] ?>"
                               value="<?= $ns['status_slug'] ?>"
                               <?= ($_POST['new_status'] ?? '') === $ns['status_slug'] ? 'checked' : '' ?>>
                        <label class="form-check-label"
                               for="st_<?= $ns['status_slug'] ?>">
                            <span class="badge badge-<?= str_replace('_','',$ns['status_slug']) ?> fs-6">
                                <?= htmlspecialchars($ns['status_name'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </label>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Remark -->
            <div class="mb-3">
                <label for="remark" class="form-label fw-semibold">
                    Remark <span class="text-danger">*</span>
                </label>
                <textarea id="remark" name="remark"
                          class="form-control <?= isset($errors['remark']) ? 'is-invalid' : '' ?>"
                          rows="3"
                          maxlength="500"
                          placeholder="Describe what was done or why the status is changing…"
                          required><?= htmlspecialchars($_POST['remark'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
                <?php if (isset($errors['remark'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['remark'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php endif; ?>
            </div>

            <!-- Action proof (shown only when "Resolved" selected) -->
            <div class="mb-4" id="proofWrap" style="display:none">
                <label for="action_proof" class="form-label fw-semibold">
                    Action Proof
                    <span class="text-muted small">(optional)</span>
                </label>
                <input type="file"
                       id="action_proof" name="action_proof"
                       class="form-control <?= isset($errors['action_proof']) ? 'is-invalid' : '' ?>"
                       accept=".jpg,.jpeg,.png,.pdf">
                <?php if (isset($errors['action_proof'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['action_proof'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php else: ?>
                <div class="form-text">
                    Upload a photo or document showing the issue was resolved.
                    JPG, PNG or PDF — max <?= UPLOAD_MAX_KB ?> KB.
                </div>
                <?php endif; ?>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-check-circle me-1"></i> Confirm Update
                </button>
                <a href="<?= BASE_URL ?>complaints/view.php?id=<?= $cmpltId ?>"
                   class="btn btn-outline-secondary">Cancel</a>
            </div>

        </form>
        <?php endif; ?>
    </div>
</div>
</div>

<!-- Info sidebar -->
<div class="col-lg-5 mt-3 mt-lg-0">
    <div class="card">
        <div class="card-header">
            <i class="bi bi-info-circle me-1"></i> Complaint Summary
        </div>
        <div class="card-body small">
            <div class="mb-2">
                <span class="text-muted">Title:</span>
                <div class="fw-semibold">
                    <?= htmlspecialchars($complaint['title'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>
            <div class="mb-2">
                <span class="text-muted">Current status:</span>
                <span class="badge badge-<?= str_replace('_','',$complaint['status_slug']) ?> ms-1">
                    <?= htmlspecialchars($complaint['status_name'], ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
            <?php if ($complaint['is_escalated']): ?>
            <div class="mb-2">
                <span class="badge bg-danger">ESCALATED</span>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="card mt-3 border-warning">
        <div class="card-header text-warning">
            <i class="bi bi-exclamation-triangle me-1"></i> Workflow Rules
        </div>
        <div class="card-body small text-muted">
            <ul class="ps-3 mb-0">
                <li>Only the statuses shown above are valid next steps.</li>
                <li>Every update requires a remark — it becomes part of the audit trail.</li>
                <li>Selecting <strong>Escalated</strong> sets the escalation flag permanently.</li>
                <li>Selecting <strong>Resolved</strong> shows the action proof upload field.</li>
                <li>Selecting <strong>Closed</strong> sets the closure timestamp.</li>
            </ul>
        </div>
    </div>
</div>
</div>

<script>
'use strict';
// Show action proof upload when "resolved" is selected
const radios    = document.querySelectorAll('input[name="new_status"]');
const proofWrap = document.getElementById('proofWrap');

function toggleProof() {
    const selected = document.querySelector('input[name="new_status"]:checked');
    if (proofWrap) {
        proofWrap.style.display = (selected?.value === 'resolved') ? 'block' : 'none';
    }
}

radios.forEach(r => r.addEventListener('change', toggleProof));
toggleProof(); // run on load in case of POST re-render

// Validate remark on submit
document.getElementById('statusFrm')?.addEventListener('submit', function(e) {
    const remark  = document.getElementById('remark');
    const checked = document.querySelector('input[name="new_status"]:checked');

    let valid = true;

    if (!checked) {
        document.querySelector('.d-flex.gap-2.flex-wrap')
            ?.insertAdjacentHTML('beforebegin',
                '<div class="text-danger small mb-2">Please select a status.</div>');
        valid = false;
    }
    if (!remark.value.trim()) {
        remark.classList.add('is-invalid');
        valid = false;
    }
    if (!valid) e.preventDefault();
});

document.getElementById('remark')?.addEventListener('input', function() {
    this.classList.remove('is-invalid');
});
</script>

<?php require_once ROOT . '/includes/footer.php'; ?>
