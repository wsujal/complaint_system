<?php
/**
 * masters/categories/edit.php — Edit existing complaint category
 * Admin only. GET = pre-filled form, POST = validate + update.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__, 2));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';
require_once ROOT . '/includes/flash.php';

guardAuth();
guardRole([ROLE_ADMIN]);

// ── Load existing category ────────────────────────────────
$catId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$catId) {
    flashMsg('Invalid category.', 'danger');
    header('Location: ' . BASE_URL . 'masters/categories/index.php');
    exit;
}

$stmt = $pdo->prepare(
    "SELECT cat_id, cat_name, cat_desc, is_active FROM complaint_categories WHERE cat_id = ?"
);
$stmt->execute([$catId]);
$cat = $stmt->fetch();

if (!$cat) {
    flashMsg('Category not found.', 'danger');
    header('Location: ' . BASE_URL . 'masters/categories/index.php');
    exit;
}

$errors  = [];
$frmData = ['cat_name' => $cat['cat_name'], 'cat_desc' => $cat['cat_desc'] ?? ''];

// ── POST: validate + update ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $catName  = trim($_POST['cat_name'] ?? '');
    $catDesc  = trim($_POST['cat_desc'] ?? '');
    $isActive = isset($_POST['is_active']) ? 1 : 0;

    // ── Server-side validation ────────────────────────────
    if ($catName === '') {
        $errors['cat_name'] = 'Category name is required.';
    } elseif (strlen($catName) < 3) {
        $errors['cat_name'] = 'Name must be at least 3 characters.';
    } elseif (strlen($catName) > 100) {
        $errors['cat_name'] = 'Name cannot exceed 100 characters.';
    } else {
        // Duplicate check — exclude current record
        $chk = $pdo->prepare("
            SELECT cat_id FROM complaint_categories
            WHERE  cat_name = ? AND cat_id != ?
        ");
        $chk->execute([$catName, $catId]);
        if ($chk->fetch()) {
            $errors['cat_name'] = 'Another category with this name already exists.';
        }
    }

    if ($catDesc !== '' && strlen($catDesc) > 255) {
        $errors['cat_desc'] = 'Description cannot exceed 255 characters.';
    }

    // ── Update if clean ───────────────────────────────────
    if (empty($errors)) {
        $upd = $pdo->prepare("
            UPDATE complaint_categories
            SET    cat_name  = ?,
                   cat_desc  = ?,
                   is_active = ?
            WHERE  cat_id    = ?
        ");
        $upd->execute([$catName, $catDesc ?: null, $isActive, $catId]);

        flashMsg("Category updated successfully.", 'success');
        header('Location: ' . BASE_URL . 'masters/categories/index.php');
        exit;
    }

    $frmData = ['cat_name' => $catName, 'cat_desc' => $catDesc];
}

$pageTitle = 'Edit Category';
$activeNav = 'categories';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header">
    <h1><i class="bi bi-pencil-square me-2"></i>Edit Category</h1>
    <p>
        <a href="<?= BASE_URL ?>masters/categories/index.php" class="text-decoration-none">
            <i class="bi bi-arrow-left"></i> Back to Categories
        </a>
    </p>
</div>

<div class="row">
<div class="col-md-7 col-lg-6">
<div class="card">
    <div class="card-header">
        <i class="bi bi-tag me-1"></i>
        Editing: <strong><?= htmlspecialchars($cat['cat_name'], ENT_QUOTES, 'UTF-8') ?></strong>
    </div>
    <div class="card-body">

        <form method="POST" action="" id="catEditFrm" novalidate>

            <!-- Category Name -->
            <div class="mb-3">
                <label for="cat_name" class="form-label">
                    Category Name <span class="text-danger">*</span>
                </label>
                <input type="text"
                       id="cat_name" name="cat_name"
                       class="form-control <?= isset($errors['cat_name']) ? 'is-invalid' : '' ?>"
                       value="<?= htmlspecialchars($frmData['cat_name'], ENT_QUOTES, 'UTF-8') ?>"
                       maxlength="100"
                       required>
                <?php if (isset($errors['cat_name'])): ?>
                    <div class="invalid-feedback">
                        <?= htmlspecialchars($errors['cat_name'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Description -->
            <div class="mb-3">
                <label for="cat_desc" class="form-label">Description</label>
                <textarea id="cat_desc" name="cat_desc"
                          class="form-control <?= isset($errors['cat_desc']) ? 'is-invalid' : '' ?>"
                          rows="3"
                          maxlength="255"
                          ><?= htmlspecialchars($frmData['cat_desc'], ENT_QUOTES, 'UTF-8') ?></textarea>
                <?php if (isset($errors['cat_desc'])): ?>
                    <div class="invalid-feedback">
                        <?= htmlspecialchars($errors['cat_desc'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Active toggle -->
            <div class="mb-4">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox"
                           id="is_active" name="is_active"
                           <?= $cat['is_active'] ? 'checked' : '' ?>>
                    <label class="form-check-label" for="is_active">
                        Category is active
                        <small class="text-muted d-block">
                            Inactive categories cannot be selected in new complaints.
                        </small>
                    </label>
                </div>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-check-circle me-1"></i> Update Category
                </button>
                <a href="<?= BASE_URL ?>masters/categories/index.php"
                   class="btn btn-outline-secondary">
                    Cancel
                </a>
            </div>

        </form>

    </div>
</div>
</div>

<!-- Info card: usage warning -->
<div class="col-md-5 col-lg-4 mt-3 mt-md-0">
    <div class="card border-warning">
        <div class="card-header text-warning">
            <i class="bi bi-exclamation-triangle me-1"></i> Note
        </div>
        <div class="card-body small text-muted">
            <p>Disabling a category will hide it from new complaint forms.</p>
            <p class="mb-0">Existing complaints linked to this category are
               <strong>not affected</strong> — their records remain intact.</p>
        </div>
    </div>
</div>
</div>

<script>
'use strict';
document.getElementById('catEditFrm').addEventListener('submit', function(e) {
    const nameEl = document.getElementById('cat_name');
    const name   = nameEl.value.trim();
    if (name.length < 3) {
        nameEl.classList.add('is-invalid');
        e.preventDefault();
    }
});
document.getElementById('cat_name').addEventListener('input', function() {
    this.classList.remove('is-invalid');
});
</script>

<?php require_once ROOT . '/includes/footer.php'; ?>
