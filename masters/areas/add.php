<?php
/**
 * masters/areas/add.php — Add new area (Campus / Building / Spot)
 * Admin only. Level and parent pre-filled from query string when
 * called via shortcut links from index.php.
 *
 * GET params (optional):
 *   ?lvl=1|2|3      pre-select level
 *   ?parent=<id>    pre-select parent area
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__, 2));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';
require_once ROOT . '/includes/flash.php';

guardAuth();
guardRole([ROLE_ADMIN]);

// ── Pre-fill from GET params (shortcut links) ─────────────
$preLvl    = isset($_GET['lvl'])    && in_array((int)$_GET['lvl'], [1,2,3], true)
             ? (int)$_GET['lvl'] : 1;
$preParent = isset($_GET['parent']) && is_numeric($_GET['parent'])
             ? (int)$_GET['parent'] : 0;

// ── Load parent options for dropdowns ────────────────────
$campuses  = $pdo->query("
    SELECT area_id, area_name FROM area_master
    WHERE  area_lvl = 1 AND is_active = 1
    ORDER  BY area_name
")->fetchAll();

$buildings = $pdo->query("
    SELECT area_id, area_name, parent_id FROM area_master
    WHERE  area_lvl = 2 AND is_active = 1
    ORDER  BY area_name
")->fetchAll();

$errors  = [];
$frmData = [
    'area_name' => '',
    'area_lvl'  => $preLvl,
    'parent_id' => $preParent,
];

// ── POST: validate + insert ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $areaName = trim($_POST['area_name'] ?? '');
    $areaLvl  = isset($_POST['area_lvl']) && in_array((int)$_POST['area_lvl'], [1,2,3], true)
                ? (int)$_POST['area_lvl'] : 0;
    $parentId = isset($_POST['parent_id']) && is_numeric($_POST['parent_id'])
                ? (int)$_POST['parent_id'] : null;

    // ── Server-side validation ────────────────────────────
    if ($areaName === '') {
        $errors['area_name'] = 'Area name is required.';
    } elseif (strlen($areaName) < 2) {
        $errors['area_name'] = 'Name must be at least 2 characters.';
    } elseif (strlen($areaName) > 100) {
        $errors['area_name'] = 'Name cannot exceed 100 characters.';
    }

    if (!$areaLvl) {
        $errors['area_lvl'] = 'Please select a level.';
    }

    // Parent required for Building and Spot
    if ($areaLvl === 2 && !$parentId) {
        $errors['parent_id'] = 'Please select a parent Campus.';
    }
    if ($areaLvl === 3 && !$parentId) {
        $errors['parent_id'] = 'Please select a parent Building.';
    }

    // Validate parent actually exists at the right level
    if ($parentId && $areaLvl > 1) {
        $expectedParentLvl = $areaLvl - 1;
        $chkParent = $pdo->prepare(
            "SELECT area_id FROM area_master
             WHERE  area_id = ? AND area_lvl = ?"
        );
        $chkParent->execute([$parentId, $expectedParentLvl]);
        if (!$chkParent->fetch()) {
            $errors['parent_id'] = 'Invalid parent selection.';
        }
    }

    // Duplicate name within same parent
    if (empty($errors)) {
        $chkDup = $pdo->prepare("
            SELECT area_id FROM area_master
            WHERE  area_name = ?
            AND    (parent_id = ? OR (parent_id IS NULL AND ? IS NULL))
        ");
        $chkDup->execute([$areaName, $parentId, $parentId]);
        if ($chkDup->fetch()) {
            $errors['area_name'] = 'An area with this name already exists under the same parent.';
        }
    }

    // ── Insert if clean ───────────────────────────────────
    if (empty($errors)) {
        $ins = $pdo->prepare("
            INSERT INTO area_master (parent_id, area_name, area_lvl)
            VALUES (?, ?, ?)
        ");
        $ins->execute([$parentId ?: null, $areaName, $areaLvl]);

        $lvlLabel = ['', 'Campus', 'Building', 'Spot'][$areaLvl];
        flashMsg("{$lvlLabel} '{$areaName}' added successfully.", 'success');
        header('Location: ' . BASE_URL . 'masters/areas/index.php');
        exit;
    }

    $frmData = [
        'area_name' => $areaName,
        'area_lvl'  => $areaLvl,
        'parent_id' => $parentId,
    ];
}

$pageTitle = 'Add Area';
$activeNav = 'areas';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header">
    <h1><i class="bi bi-plus-circle me-2"></i>Add Area</h1>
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
        <i class="bi bi-geo-alt me-1"></i> New Area Details
    </div>
    <div class="card-body">

        <form method="POST" action="" id="areaAddFrm" novalidate>

            <!-- Level selector -->
            <div class="mb-3">
                <label class="form-label">
                    Area Level <span class="text-danger">*</span>
                </label>
                <div class="d-flex gap-2">
                    <?php
                    $levels = [1 => 'Campus', 2 => 'Building', 3 => 'Spot'];
                    foreach ($levels as $lvlVal => $lvlLabel):
                    ?>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="radio"
                               name="area_lvl" id="lvl<?= $lvlVal ?>"
                               value="<?= $lvlVal ?>"
                               <?= (int)$frmData['area_lvl'] === $lvlVal ? 'checked' : '' ?>>
                        <label class="form-check-label" for="lvl<?= $lvlVal ?>">
                            <?= $lvlLabel ?>
                        </label>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php if (isset($errors['area_lvl'])): ?>
                    <div class="text-danger small mt-1">
                        <?= htmlspecialchars($errors['area_lvl'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Parent: Campus (shown when level = Building) -->
            <div class="mb-3" id="parentCampusWrap"
                 style="display:<?= (int)$frmData['area_lvl'] === 2 ? 'block' : 'none' ?>">
                <label for="parent_campus" class="form-label">
                    Parent Campus <span class="text-danger">*</span>
                </label>
                <select id="parent_campus" name="parent_id"
                        class="form-select <?= isset($errors['parent_id']) && (int)$frmData['area_lvl'] === 2 ? 'is-invalid' : '' ?>">
                    <option value="">— Select Campus —</option>
                    <?php foreach ($campuses as $c): ?>
                    <option value="<?= $c['area_id'] ?>"
                        <?= (int)$frmData['parent_id'] === (int)$c['area_id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($c['area_name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['parent_id'])): ?>
                    <div class="invalid-feedback">
                        <?= htmlspecialchars($errors['parent_id'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Parent: Building (shown when level = Spot) -->
            <div class="mb-3" id="parentBuildingWrap"
                 style="display:<?= (int)$frmData['area_lvl'] === 3 ? 'block' : 'none' ?>">
                <label for="parent_building" class="form-label">
                    Parent Building <span class="text-danger">*</span>
                </label>
                <select id="parent_building" name="parent_id"
                        class="form-select <?= isset($errors['parent_id']) && (int)$frmData['area_lvl'] === 3 ? 'is-invalid' : '' ?>">
                    <option value="">— Select Building —</option>
                    <?php foreach ($buildings as $b): ?>
                    <option value="<?= $b['area_id'] ?>"
                        <?= (int)$frmData['parent_id'] === (int)$b['area_id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($b['area_name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <?php if (isset($errors['parent_id'])): ?>
                    <div class="invalid-feedback">
                        <?= htmlspecialchars($errors['parent_id'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Area Name -->
            <div class="mb-4">
                <label for="area_name" class="form-label">
                    Area Name <span class="text-danger">*</span>
                </label>
                <input type="text"
                       id="area_name" name="area_name"
                       class="form-control <?= isset($errors['area_name']) ? 'is-invalid' : '' ?>"
                       value="<?= htmlspecialchars($frmData['area_name'], ENT_QUOTES, 'UTF-8') ?>"
                       maxlength="100"
                       placeholder="e.g. Computer Lab 3"
                       required>
                <?php if (isset($errors['area_name'])): ?>
                    <div class="invalid-feedback">
                        <?= htmlspecialchars($errors['area_name'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php else: ?>
                    <div class="form-text">
                        Must be unique within the same parent.
                    </div>
                <?php endif; ?>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-check-circle me-1"></i> Save Area
                </button>
                <a href="<?= BASE_URL ?>masters/areas/index.php"
                   class="btn btn-outline-secondary">Cancel</a>
            </div>

        </form>
    </div>
</div>
</div>

<!-- Level guide -->
<div class="col-md-5 col-lg-4 mt-3 mt-md-0">
    <div class="card">
        <div class="card-header">
            <i class="bi bi-diagram-3 me-1"></i> Hierarchy Guide
        </div>
        <div class="card-body small">
            <div class="d-flex align-items-center gap-2 mb-2">
                <span class="badge bg-primary">Level 1</span>
                <span><strong>Campus</strong> — top level, no parent</span>
            </div>
            <div class="d-flex align-items-center gap-2 mb-2 ps-3">
                <span class="badge bg-secondary">Level 2</span>
                <span><strong>Building</strong> — belongs to a Campus</span>
            </div>
            <div class="d-flex align-items-center gap-2 ps-5">
                <span class="badge bg-success">Level 3</span>
                <span><strong>Spot</strong> — belongs to a Building</span>
            </div>
            <hr>
            <p class="text-muted mb-0">
                Complaints are always filed against a <strong>Spot</strong>
                (Level 3). Campus and Building are for navigation and reporting.
            </p>
        </div>
    </div>
</div>
</div>

<script>
'use strict';
// ── Show/hide parent dropdowns based on level ─────────────
const lvlRadios      = document.querySelectorAll('input[name="area_lvl"]');
const campusWrap     = document.getElementById('parentCampusWrap');
const buildingWrap   = document.getElementById('parentBuildingWrap');
const campusSel      = document.getElementById('parent_campus');
const buildingSel    = document.getElementById('parent_building');

function syncParentDropdowns() {
    const lvl = parseInt(
        document.querySelector('input[name="area_lvl"]:checked')?.value ?? '1',
        10
    );
    campusWrap.style.display   = lvl === 2 ? 'block' : 'none';
    buildingWrap.style.display = lvl === 3 ? 'block' : 'none';

    // Clear irrelevant selects so they don't submit stale values
    if (lvl !== 2) campusSel.value    = '';
    if (lvl !== 3) buildingSel.value  = '';
}

lvlRadios.forEach(r => r.addEventListener('change', syncParentDropdowns));

// ── Client-side validation ────────────────────────────────
document.getElementById('areaAddFrm').addEventListener('submit', function(e) {
    let valid = true;

    const nameEl = document.getElementById('area_name');
    if (nameEl.value.trim().length < 2) {
        nameEl.classList.add('is-invalid');
        valid = false;
    }

    const lvl = parseInt(
        document.querySelector('input[name="area_lvl"]:checked')?.value ?? '0', 10
    );

    if (lvl === 2 && !campusSel.value) {
        campusSel.classList.add('is-invalid');
        valid = false;
    }
    if (lvl === 3 && !buildingSel.value) {
        buildingSel.classList.add('is-invalid');
        valid = false;
    }

    if (!valid) e.preventDefault();
});

['area_name'].forEach(id => {
    document.getElementById(id)?.addEventListener('input', function() {
        this.classList.remove('is-invalid');
    });
});
</script>

<?php require_once ROOT . '/includes/footer.php'; ?>
