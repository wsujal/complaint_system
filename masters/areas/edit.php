<?php
/**
 * masters/areas/edit.php — Edit existing area record
 * Admin only. Name and active status editable.
 * Level and parent NOT editable after creation — would break hierarchy.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__, 2));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';
require_once ROOT . '/includes/flash.php';

guardAuth();
guardRole([ROLE_ADMIN]);

// ── Load area ─────────────────────────────────────────────
$areaId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$areaId) {
    flashMsg('Invalid area.', 'danger');
    header('Location: ' . BASE_URL . 'masters/areas/index.php');
    exit;
}

$stmt = $pdo->prepare("
    SELECT a.area_id, a.area_name, a.area_lvl, a.parent_id, a.is_active,
           p.area_name AS parent_name
    FROM   area_master a
    LEFT JOIN area_master p ON p.area_id = a.parent_id
    WHERE  a.area_id = ?
");
$stmt->execute([$areaId]);
$area = $stmt->fetch();

if (!$area) {
    flashMsg('Area not found.', 'danger');
    header('Location: ' . BASE_URL . 'masters/areas/index.php');
    exit;
}

// Count children (for warning message)
$childCount = $pdo->prepare(
    "SELECT COUNT(*) FROM area_master WHERE parent_id = ?"
);
$childCount->execute([$areaId]);
$numChildren = (int)$childCount->fetchColumn();

// Count complaints linked directly to this area
$cmpltCount = $pdo->prepare(
    "SELECT COUNT(*) FROM complaints WHERE area_id = ?"
);
$cmpltCount->execute([$areaId]);
$numComplaints = (int)$cmpltCount->fetchColumn();

$lvlLabels = [1 => 'Campus', 2 => 'Building', 3 => 'Spot'];
$errors    = [];
$frmData   = ['area_name' => $area['area_name']];

// ── POST: validate + update ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $areaName = trim($_POST['area_name'] ?? '');
    $isActive = isset($_POST['is_active']) ? 1 : 0;

    // ── Server-side validation ────────────────────────────
    if ($areaName === '') {
        $errors['area_name'] = 'Area name is required.';
    } elseif (strlen($areaName) < 2) {
        $errors['area_name'] = 'Name must be at least 2 characters.';
    } elseif (strlen($areaName) > 100) {
        $errors['area_name'] = 'Name cannot exceed 100 characters.';
    } else {
        // Duplicate check within same parent — exclude self
        $chk = $pdo->prepare("
            SELECT area_id FROM area_master
            WHERE  area_name = ?
            AND    area_id  != ?
            AND    (
                parent_id = ?
                OR (parent_id IS NULL AND ? IS NULL)
            )
        ");
        $chk->execute([$areaName, $areaId, $area['parent_id'], $area['parent_id']]);
        if ($chk->fetch()) {
            $errors['area_name'] = 'Another area with this name already exists under the same parent.';
        }
    }

    if (empty($errors)) {
        $upd = $pdo->prepare("
            UPDATE area_master
            SET    area_name = ?,
                   is_active = ?
            WHERE  area_id   = ?
        ");
        $upd->execute([$areaName, $isActive, $areaId]);

        flashMsg('Area updated successfully.', 'success');
        header('Location: ' . BASE_URL . 'masters/areas/index.php');
        exit;
    }

    $frmData = ['area_name' => $areaName];
}

$pageTitle = 'Edit Area';
$activeNav = 'areas';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header">
    <h1><i class="bi bi-pencil-square me-2"></i>Edit Area</h1>
    <p>
        <a href="<?= BASE_URL ?>masters/areas/index.php" class="text-decoration-none">
            <i class="bi bi-arrow-left"></i> Back to Areas
        </a>
    </p>
</div>

<div class="row">
<div class="col-md-7 col-lg-5">
<div class="card">
    <div class="card-header">
        <i class="bi bi-geo-alt me-1"></i>
        Editing:
        <strong><?= htmlspecialchars($area['area_name'], ENT_QUOTES, 'UTF-8') ?></strong>
        <span class="badge bg-secondary ms-1">
            <?= $lvlLabels[$area['area_lvl']] ?>
        </span>
    </div>
    <div class="card-body">

        <!-- Read-only info strip -->
        <div class="mb-3 p-2 rounded small"
             style="background:var(--clr-bg); border:1px solid var(--clr-border)">
            <div class="row g-2">
                <div class="col-6">
                    <span class="text-muted">Level:</span>
                    <strong class="ms-1"><?= $lvlLabels[$area['area_lvl']] ?></strong>
                </div>
                <div class="col-6">
                    <span class="text-muted">Parent:</span>
                    <strong class="ms-1">
                        <?= $area['parent_name']
                            ? htmlspecialchars($area['parent_name'], ENT_QUOTES, 'UTF-8')
                            : '—' ?>
                    </strong>
                </div>
            </div>
            <div class="text-muted mt-1" style="font-size:.75rem">
                Level and parent cannot be changed after creation.
            </div>
        </div>

        <form method="POST" action="" id="areaEditFrm" novalidate>

            <!-- Area Name -->
            <div class="mb-3">
                <label for="area_name" class="form-label">
                    Area Name <span class="text-danger">*</span>
                </label>
                <input type="text"
                       id="area_name" name="area_name"
                       class="form-control <?= isset($errors['area_name']) ? 'is-invalid' : '' ?>"
                       value="<?= htmlspecialchars($frmData['area_name'], ENT_QUOTES, 'UTF-8') ?>"
                       maxlength="100"
                       required>
                <?php if (isset($errors['area_name'])): ?>
                    <div class="invalid-feedback">
                        <?= htmlspecialchars($errors['area_name'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Active toggle -->
            <div class="mb-4">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox"
                           id="is_active" name="is_active"
                           <?= $area['is_active'] ? 'checked' : '' ?>>
                    <label class="form-check-label" for="is_active">
                        Area is active
                        <?php if ($numChildren > 0): ?>
                        <small class="text-muted d-block">
                            Disabling will also disable <?= $numChildren ?> child location(s).
                            Use the toggle on the list page for cascade disable.
                        </small>
                        <?php endif; ?>
                    </label>
                </div>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-check-circle me-1"></i> Update Area
                </button>
                <a href="<?= BASE_URL ?>masters/areas/index.php"
                   class="btn btn-outline-secondary">Cancel</a>
            </div>

        </form>
    </div>
</div>
</div>

<!-- Info card -->
<div class="col-md-5 col-lg-4 mt-3 mt-md-0">
    <div class="card <?= ($numComplaints > 0 || $numChildren > 0) ? 'border-warning' : '' ?>">
        <div class="card-header <?= ($numComplaints > 0 || $numChildren > 0) ? 'text-warning' : '' ?>">
            <i class="bi bi-info-circle me-1"></i> Area Usage
        </div>
        <div class="card-body small text-muted">
            <?php if ($numChildren > 0): ?>
            <p>
                <i class="bi bi-diagram-2 me-1"></i>
                This area has <strong><?= $numChildren ?> child location(s)</strong>.
            </p>
            <?php endif; ?>
            <?php if ($numComplaints > 0): ?>
            <p>
                <i class="bi bi-exclamation-circle me-1 text-warning"></i>
                <strong><?= $numComplaints ?> complaint(s)</strong> are linked to this spot.
                Disabling it will not affect existing complaints.
            </p>
            <?php else: ?>
            <p><i class="bi bi-check-circle me-1 text-success"></i>
               No complaints linked to this spot yet.</p>
            <?php endif; ?>
        </div>
    </div>
</div>
</div>

<script>
'use strict';
document.getElementById('areaEditFrm').addEventListener('submit', function(e) {
    const nameEl = document.getElementById('area_name');
    if (nameEl.value.trim().length < 2) {
        nameEl.classList.add('is-invalid');
        e.preventDefault();
    }
});
document.getElementById('area_name').addEventListener('input', function() {
    this.classList.remove('is-invalid');
});
</script>

<?php require_once ROOT . '/includes/footer.php'; ?>
