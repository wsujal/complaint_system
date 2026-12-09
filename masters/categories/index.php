<?php
/**
 * masters/categories/index.php — Category list
 * Admin only. Lists all complaint categories with status toggle.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__, 2));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';
require_once ROOT . '/includes/flash.php';

guardAuth();
guardRole([ROLE_ADMIN]);

// ── Quick toggle: enable / disable category ───────────────
if (isset($_GET['toggle']) && is_numeric($_GET['toggle'])) {
    $catId = (int)$_GET['toggle'];

    $stmt = $pdo->prepare(
        "SELECT cat_id, is_active FROM complaint_categories WHERE cat_id = ?"
    );
    $stmt->execute([$catId]);
    $cat = $stmt->fetch();

    if ($cat) {
        $newState = $cat['is_active'] ? 0 : 1;
        $upd = $pdo->prepare(
            "UPDATE complaint_categories SET is_active = ? WHERE cat_id = ?"
        );
        $upd->execute([$newState, $catId]);
        flashMsg(
            'Category ' . ($newState ? 'enabled' : 'disabled') . ' successfully.',
            $newState ? 'success' : 'warning'
        );
    }
    header('Location: ' . BASE_URL . 'masters/categories/index.php');
    exit;
}

// ── Fetch all categories ──────────────────────────────────
$cats = $pdo->query("
    SELECT cat_id, cat_name, cat_desc, is_active, created_at
    FROM   complaint_categories
    ORDER  BY is_active DESC, cat_name ASC
")->fetchAll();

$pageTitle = 'Complaint Categories';
$activeNav = 'categories';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header d-flex align-items-center justify-content-between">
    <div>
        <h1><i class="bi bi-tags me-2"></i>Complaint Categories</h1>
        <p>Manage categories for the Lighting &amp; Electrical Fault domain</p>
    </div>
    <a href="<?= BASE_URL ?>masters/categories/add.php"
       class="btn btn-primary">
        <i class="bi bi-plus-circle me-1"></i> Add Category
    </a>
</div>

<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span>
            <i class="bi bi-list-ul me-1"></i>
            All Categories
            <span class="badge bg-secondary ms-1"><?= count($cats) ?></span>
        </span>
        <small class="text-muted">
            Active: <?= count(array_filter($cats, fn($c) => $c['is_active'])) ?>
            &nbsp;|&nbsp;
            Inactive: <?= count(array_filter($cats, fn($c) => !$c['is_active'])) ?>
        </small>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
        <table class="table table-hover tbl-main mb-0">
            <thead>
                <tr>
                    <th style="width:50px">#</th>
                    <th>Category Name</th>
                    <th>Description</th>
                    <th style="width:100px">Status</th>
                    <th style="width:120px">Created</th>
                    <th style="width:120px">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($cats)): ?>
                <tr>
                    <td colspan="6" class="text-center text-muted py-4">
                        No categories found.
                        <a href="<?= BASE_URL ?>masters/categories/add.php">Add one →</a>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($cats as $i => $cat): ?>
                <tr class="<?= !$cat['is_active'] ? 'table-secondary opacity-75' : '' ?>">
                    <td class="text-muted"><?= $i + 1 ?></td>
                    <td class="fw-semibold">
                        <?= htmlspecialchars($cat['cat_name'], ENT_QUOTES, 'UTF-8') ?>
                    </td>
                    <td class="text-muted">
                        <?= htmlspecialchars($cat['cat_desc'] ?? '—', ENT_QUOTES, 'UTF-8') ?>
                    </td>
                    <td>
                        <?php if ($cat['is_active']): ?>
                            <span class="badge bg-success">Active</span>
                        <?php else: ?>
                            <span class="badge bg-secondary">Inactive</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-muted small">
                        <?= date('d M Y', strtotime($cat['created_at'])) ?>
                    </td>
                    <td>
                        <a href="<?= BASE_URL ?>masters/categories/edit.php?id=<?= $cat['cat_id'] ?>"
                           class="btn btn-sm btn-outline-primary me-1"
                           title="Edit">
                            <i class="bi bi-pencil"></i>
                        </a>
                        <a href="?toggle=<?= $cat['cat_id'] ?>"
                           class="btn btn-sm <?= $cat['is_active'] ? 'btn-outline-warning' : 'btn-outline-success' ?>"
                           title="<?= $cat['is_active'] ? 'Disable' : 'Enable' ?>"
                           data-confirm="<?= $cat['is_active'] ? 'Disable this category?' : 'Enable this category?' ?>">
                            <i class="bi bi-<?= $cat['is_active'] ? 'toggle-on' : 'toggle-off' ?>"></i>
                        </a>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<?php require_once ROOT . '/includes/footer.php'; ?>
