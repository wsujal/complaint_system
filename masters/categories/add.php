<?php
/**
 * masters/categories/add.php — Add new complaint category
 * Admin only. GET = form, POST = validate + insert.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__, 2));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';
require_once ROOT . '/includes/flash.php';

guardAuth();
guardRole([ROLE_ADMIN]);

$errors  = [];
$frmData = ['cat_name' => '', 'cat_desc' => ''];

// ── POST: validate + insert ───────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $catName = trim($_POST['cat_name'] ?? '');
    $catDesc = trim($_POST['cat_desc'] ?? '');

    // ── Server-side validation ────────────────────────────
    if ($catName === '') {
        $errors['cat_name'] = 'Category name is required.';
    } elseif (strlen($catName) < 3) {
        $errors['cat_name'] = 'Name must be at least 3 characters.';
    } elseif (strlen($catName) > 100) {
        $errors['cat_name'] = 'Name cannot exceed 100 characters.';
    } else {
        // Duplicate check
        $chk = $pdo->prepare(
            "SELECT cat_id FROM complaint_categories WHERE cat_name = ?"
        );
        $chk->execute([$catName]);
        if ($chk->fetch()) {
            $errors['cat_name'] = 'A category with this name already exists.';
        }
    }

    if ($catDesc !== '' && strlen($catDesc) > 255) {
        $errors['cat_desc'] = 'Description cannot exceed 255 characters.';
    }

    // ── Insert if clean ───────────────────────────────────
    if (empty($errors)) {
        $ins = $pdo->prepare("
            INSERT INTO complaint_categories (cat_name, cat_desc)
            VALUES (?, ?)
        ");
        $ins->execute([$catName, $catDesc ?: null]);

        flashMsg("Category '{$catName}' added successfully.", 'success');
        header('Location: ' . BASE_URL . 'masters/categories/index.php');
        exit;
    }

    // Re-populate form on error
    $frmData = ['cat_name' => $catName, 'cat_desc' => $catDesc];
}

$pageTitle = 'Add Category';
$activeNav = 'categories';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header">
    <h1><i class="bi bi-plus-circle me-2"></i>Add Category</h1>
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
        <i class="bi bi-tag me-1"></i> New Category Details
    </div>
    <div class="card-body">

        <form method="POST" action="" id="catAddFrm" novalidate>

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
                       placeholder="e.g. Street Light Outage"
                       required>
                <?php if (isset($errors['cat_name'])): ?>
                    <div class="invalid-feedback">
                        <?= htmlspecialchars($errors['cat_name'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php else: ?>
                    <div class="form-text">
                        Must be unique. Scoped to Lighting &amp; Electrical Fault domain.
                    </div>
                <?php endif; ?>
            </div>

            <!-- Description -->
            <div class="mb-4">
                <label for="cat_desc" class="form-label">Description</label>
                <textarea id="cat_desc" name="cat_desc"
                          class="form-control <?= isset($errors['cat_desc']) ? 'is-invalid' : '' ?>"
                          rows="3"
                          maxlength="255"
                          placeholder="Brief description of the fault type (optional)"
                          ><?= htmlspecialchars($frmData['cat_desc'], ENT_QUOTES, 'UTF-8') ?></textarea>
                <?php if (isset($errors['cat_desc'])): ?>
                    <div class="invalid-feedback">
                        <?= htmlspecialchars($errors['cat_desc'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-check-circle me-1"></i> Save Category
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
</div>

<script>
'use strict';
// ── Client-side validation ────────────────────────────────
document.getElementById('catAddFrm').addEventListener('submit', function(e) {
    let valid = true;

    const nameEl = document.getElementById('cat_name');
    const name   = nameEl.value.trim();

    if (name.length < 3) {
        nameEl.classList.add('is-invalid');
        // Show inline error without server round-trip
        let fb = nameEl.nextElementSibling;
        if (!fb || !fb.classList.contains('invalid-feedback')) {
            fb = document.createElement('div');
            fb.className = 'invalid-feedback';
            nameEl.insertAdjacentElement('afterend', fb);
        }
        fb.textContent = name === ''
            ? 'Category name is required.'
            : 'Name must be at least 3 characters.';
        valid = false;
    }

    if (!valid) e.preventDefault();
});

document.getElementById('cat_name').addEventListener('input', function() {
    this.classList.remove('is-invalid');
});
</script>

<?php require_once ROOT . '/includes/footer.php'; ?>
