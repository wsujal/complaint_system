<?php
/**
 * masters/areas/index.php — Area master list
 * Admin only. Displays 3-level hierarchy: Campus > Building > Spot.
 * Toggle enable/disable per area record.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__, 2));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';
require_once ROOT . '/includes/flash.php';

guardAuth();
guardRole([ROLE_ADMIN]);

// ── Quick toggle ──────────────────────────────────────────
if (isset($_GET['toggle']) && is_numeric($_GET['toggle'])) {
    $areaId = (int)$_GET['toggle'];

    $stmt = $pdo->prepare(
        "SELECT area_id, is_active, area_lvl FROM area_master WHERE area_id = ?"
    );
    $stmt->execute([$areaId]);
    $area = $stmt->fetch();

    if ($area) {
        // Disabling a parent also disables all its children
        if ($area['is_active']) {
            // Disable self + all descendants
            $pdo->prepare("
                UPDATE area_master
                SET    is_active = 0
                WHERE  area_id = ?
                OR     parent_id = ?
                OR     parent_id IN (
                    SELECT area_id FROM (
                        SELECT area_id FROM area_master WHERE parent_id = ?
                    ) AS sub
                )
            ")->execute([$areaId, $areaId, $areaId]);
            flashMsg('Area and all child locations disabled.', 'warning');
        } else {
            // Enable only self — children must be re-enabled individually
            $pdo->prepare(
                "UPDATE area_master SET is_active = 1 WHERE area_id = ?"
            )->execute([$areaId]);
            flashMsg('Area enabled. Child locations must be enabled separately.', 'info');
        }
    }
    header('Location: ' . BASE_URL . 'masters/areas/index.php');
    exit;
}

// ── Fetch all areas grouped by level ─────────────────────
// Single query — build tree in PHP
$allAreas = $pdo->query("
    SELECT area_id, parent_id, area_name, area_lvl, is_active
    FROM   area_master
    ORDER  BY area_lvl ASC, area_name ASC
")->fetchAll();

// Build lookup maps
$campuses  = [];
$buildings = [];   // keyed by parent campus id
$spots     = [];   // keyed by parent building id

foreach ($allAreas as $a) {
    if ($a['area_lvl'] === 1) {
        $campuses[$a['area_id']] = $a;
    } elseif ($a['area_lvl'] === 2) {
        $buildings[$a['parent_id']][] = $a;
    } elseif ($a['area_lvl'] === 3) {
        $spots[$a['parent_id']][] = $a;
    }
}

$totalActive   = count(array_filter($allAreas, fn($a) => $a['is_active']));
$totalInactive = count($allAreas) - $totalActive;

$pageTitle = 'Area Master';
$activeNav = 'areas';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header d-flex align-items-center justify-content-between">
    <div>
        <h1><i class="bi bi-geo-alt me-2"></i>Area Master</h1>
        <p>Campus &rsaquo; Building &rsaquo; Spot hierarchy &mdash; GEC Bhavnagar</p>
    </div>
    <a href="<?= BASE_URL ?>masters/areas/add.php" class="btn btn-primary">
        <i class="bi bi-plus-circle me-1"></i> Add Area
    </a>
</div>

<!-- Stats strip -->
<div class="row g-2 mb-3">
    <div class="col-auto">
        <span class="badge bg-primary fs-6 fw-normal px-3 py-2">
            <i class="bi bi-building me-1"></i>
            <?= count($campuses) ?> Campus
        </span>
    </div>
    <div class="col-auto">
        <span class="badge bg-secondary fs-6 fw-normal px-3 py-2">
            <?= count($allAreas) - count($campuses) - array_sum(array_map('count', $spots)) ?> Buildings
        </span>
    </div>
    <div class="col-auto">
        <span class="badge bg-secondary fs-6 fw-normal px-3 py-2">
            <?= array_sum(array_map('count', $spots)) ?> Spots
        </span>
    </div>
    <div class="col-auto ms-auto">
        <span class="text-muted small">
            Active: <strong><?= $totalActive ?></strong>
            &nbsp;|&nbsp;
            Inactive: <strong><?= $totalInactive ?></strong>
        </span>
    </div>
</div>

<!-- Tree view -->
<?php if (empty($campuses)): ?>
<div class="card">
    <div class="card-body text-center text-muted py-4">
        No areas defined yet.
        <a href="<?= BASE_URL ?>masters/areas/add.php">Add first campus →</a>
    </div>
</div>

<?php else: ?>
<?php foreach ($campuses as $campus): ?>

<div class="card mb-3 <?= !$campus['is_active'] ? 'opacity-75' : '' ?>">

    <!-- Campus header -->
    <div class="card-header d-flex align-items-center justify-content-between"
         style="background: var(--clr-primary); color:#fff;">
        <span>
            <i class="bi bi-building me-2"></i>
            <strong><?= htmlspecialchars($campus['area_name'], ENT_QUOTES, 'UTF-8') ?></strong>
            <span class="badge ms-2 <?= $campus['is_active'] ? 'bg-success' : 'bg-danger' ?>">
                <?= $campus['is_active'] ? 'Active' : 'Inactive' ?>
            </span>
        </span>
        <div class="d-flex gap-2">
            <a href="<?= BASE_URL ?>masters/areas/edit.php?id=<?= $campus['area_id'] ?>"
               class="btn btn-sm btn-light" title="Edit">
                <i class="bi bi-pencil"></i>
            </a>
            <a href="?toggle=<?= $campus['area_id'] ?>"
               class="btn btn-sm <?= $campus['is_active'] ? 'btn-warning' : 'btn-success' ?>"
               data-confirm="<?= $campus['is_active']
                   ? 'Disable this campus and ALL its buildings and spots?'
                   : 'Enable this campus?' ?>">
                <i class="bi bi-<?= $campus['is_active'] ? 'toggle-on' : 'toggle-off' ?>"></i>
            </a>
        </div>
    </div>

    <div class="card-body p-0">

        <?php
        $campusBuildings = $buildings[$campus['area_id']] ?? [];
        if (empty($campusBuildings)):
        ?>
        <p class="text-muted small px-3 py-2 mb-0">
            No buildings added yet.
            <a href="<?= BASE_URL ?>masters/areas/add.php?parent=<?= $campus['area_id'] ?>&lvl=2">
                Add building →
            </a>
        </p>
        <?php else: ?>

        <table class="table table-sm tbl-main mb-0">
            <thead class="table-light">
                <tr>
                    <th style="width:35px"></th>
                    <th>Building</th>
                    <th>Spots</th>
                    <th style="width:80px">Status</th>
                    <th style="width:110px">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($campusBuildings as $bldg): ?>

                <!-- Building row -->
                <tr class="<?= !$bldg['is_active'] ? 'table-secondary' : '' ?>"
                    data-bs-toggle="collapse"
                    data-bs-target="#spots-<?= $bldg['area_id'] ?>"
                    style="cursor:pointer">
                    <td class="text-center text-muted">
                        <i class="bi bi-chevron-down small"></i>
                    </td>
                    <td>
                        <i class="bi bi-house me-1 text-muted"></i>
                        <strong><?= htmlspecialchars($bldg['area_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                    </td>
                    <td class="text-muted small">
                        <?= count($spots[$bldg['area_id']] ?? []) ?> spot(s)
                    </td>
                    <td>
                        <span class="badge <?= $bldg['is_active'] ? 'bg-success' : 'bg-secondary' ?>">
                            <?= $bldg['is_active'] ? 'Active' : 'Inactive' ?>
                        </span>
                    </td>
                    <td onclick="event.stopPropagation()">
                        <a href="<?= BASE_URL ?>masters/areas/edit.php?id=<?= $bldg['area_id'] ?>"
                           class="btn btn-sm btn-outline-primary me-1" title="Edit">
                            <i class="bi bi-pencil"></i>
                        </a>
                        <a href="?toggle=<?= $bldg['area_id'] ?>"
                           class="btn btn-sm <?= $bldg['is_active'] ? 'btn-outline-warning' : 'btn-outline-success' ?>"
                           data-confirm="<?= $bldg['is_active']
                               ? 'Disable this building and all its spots?'
                               : 'Enable this building?' ?>">
                            <i class="bi bi-<?= $bldg['is_active'] ? 'toggle-on' : 'toggle-off' ?>"></i>
                        </a>
                    </td>
                </tr>

                <!-- Spots collapse row -->
                <tr class="collapse show" id="spots-<?= $bldg['area_id'] ?>">
                    <td colspan="5" class="p-0 border-0">
                        <?php
                        $bldgSpots = $spots[$bldg['area_id']] ?? [];
                        if (empty($bldgSpots)):
                        ?>
                        <div class="ps-5 py-2 text-muted small">
                            No spots added.
                            <a href="<?= BASE_URL ?>masters/areas/add.php?parent=<?= $bldg['area_id'] ?>&lvl=3">
                                Add spot →
                            </a>
                        </div>
                        <?php else: ?>
                        <table class="table table-sm mb-0" style="background:#fafbff">
                            <?php foreach ($bldgSpots as $spot): ?>
                            <tr class="<?= !$spot['is_active'] ? 'table-secondary opacity-75' : '' ?>">
                                <td style="width:35px"></td>
                                <td style="width:35px" class="text-muted text-center">
                                    <i class="bi bi-geo-alt-fill small"></i>
                                </td>
                                <td>
                                    <?= htmlspecialchars($spot['area_name'], ENT_QUOTES, 'UTF-8') ?>
                                </td>
                                <td style="width:80px">
                                    <span class="badge <?= $spot['is_active'] ? 'bg-success' : 'bg-secondary' ?>">
                                        <?= $spot['is_active'] ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td style="width:110px">
                                    <a href="<?= BASE_URL ?>masters/areas/edit.php?id=<?= $spot['area_id'] ?>"
                                       class="btn btn-sm btn-outline-primary me-1" title="Edit">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    <a href="?toggle=<?= $spot['area_id'] ?>"
                                       class="btn btn-sm <?= $spot['is_active'] ? 'btn-outline-warning' : 'btn-outline-success' ?>"
                                       data-confirm="<?= $spot['is_active'] ? 'Disable this spot?' : 'Enable this spot?' ?>">
                                        <i class="bi bi-<?= $spot['is_active'] ? 'toggle-on' : 'toggle-off' ?>"></i>
                                    </a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </table>
                        <?php endif; ?>
                    </td>
                </tr>

            <?php endforeach; ?>
            </tbody>
        </table>

        <?php endif; ?>
    </div><!-- card-body -->

    <!-- Add building shortcut -->
    <div class="card-footer py-2 d-flex justify-content-end">
        <a href="<?= BASE_URL ?>masters/areas/add.php?parent=<?= $campus['area_id'] ?>&lvl=2"
           class="btn btn-sm btn-outline-primary">
            <i class="bi bi-plus me-1"></i> Add Building to this Campus
        </a>
    </div>

</div><!-- card -->
<?php endforeach; ?>
<?php endif; ?>

<?php require_once ROOT . '/includes/footer.php'; ?>
