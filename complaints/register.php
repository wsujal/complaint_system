<?php
/**
 * complaints/register.php — Complaint registration
 * Role: User (complainant) only.
 *
 * GET  → renders empty form with area cascade dropdowns
 * POST → validates, uploads proof file, inserts complaint + history
 *
 * Generates: EL-YYYY-NNNNN complaint code
 * Sets:      SLA_response_dl = submitted_at + 6h
 *            SLA_resolve_dl  = submitted_at + 54h
 * Detects:   duplicate (same area + category within 7 days) — flag only,
 *            actual AJAX check done client-side via check_duplicate.php
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';
require_once ROOT . '/includes/flash.php';

guardAuth();
guardRole([ROLE_USER]);

// ── Helpers ───────────────────────────────────────────────

/**
 * Generate next complaint code: EL-2025-00042
 * Padded to 5 digits, year-scoped, uses DB MAX to find next seq.
 */
function generateCmpltCode(PDO $pdo): string
{
    $yr  = date('Y');
    $pfx = CMPLT_PREFIX . '-' . $yr . '-';

    $stmt = $pdo->prepare("
        SELECT MAX(CAST(SUBSTRING(cmplt_code, -5) AS UNSIGNED)) AS last_seq
        FROM   complaints
        WHERE  cmplt_code LIKE ?
    ");
    $stmt->execute([$pfx . '%']);
    $lastSeq = (int)($stmt->fetchColumn() ?? 0);

    return $pfx . str_pad((string)($lastSeq + 1), 5, '0', STR_PAD_LEFT);
}

/**
 * Validate and move uploaded file.
 * Returns ['ok' => true, 'stored_name' => '...', 'orig_name' => '...', 'size_kb' => n, 'mime' => '...']
 * or      ['ok' => false, 'err' => '...']
 */
function handleUpload(array $file): array
{
    if ($file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'err' => 'Complaint proof is required.'];
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'err' => 'File upload failed. Please try again.'];
    }

    // Size check (client already checked, server re-checks)
    $sizeKb = (int)ceil($file['size'] / 1024);
    if ($sizeKb > UPLOAD_MAX_KB) {
        return ['ok' => false, 'err' => 'File exceeds ' . UPLOAD_MAX_KB . ' KB limit.'];
    }

    // MIME check via finfo — not trusting $_FILES['type']
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($file['tmp_name']);

    if (!in_array($mime, UPLOAD_ALLOWED, true)) {
        return ['ok' => false, 'err' => 'Only JPG, PNG, and PDF files are allowed.'];
    }

    // Build secure stored filename: <timestamp>_<random>.<ext>
    $extMap      = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'application/pdf' => 'pdf'];
    $ext         = $extMap[$mime];
    $storedName  = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $destPath    = UPLOAD_DIR . $storedName;

    if (!is_dir(UPLOAD_DIR)) {
        mkdir(UPLOAD_DIR, 0755, true);
    }

    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        return ['ok' => false, 'err' => 'Could not save file. Check server permissions.'];
    }

    return [
        'ok'          => true,
        'stored_name' => $storedName,
        'orig_name'   => basename($file['name']),
        'size_kb'     => $sizeKb,
        'mime'        => $mime,
    ];
}

// ── Load form reference data ──────────────────────────────

// Active categories only
$categories = $pdo->query("
    SELECT cat_id, cat_name
    FROM   complaint_categories
    WHERE  is_active = 1
    ORDER  BY cat_name ASC
")->fetchAll();

// Active campuses for level-1 dropdown
// Buildings + spots loaded via AJAX (area_dropdown.js)
$campuses = $pdo->query("
    SELECT area_id, area_name
    FROM   area_master
    WHERE  area_lvl = 1 AND is_active = 1
    ORDER  BY area_name ASC
")->fetchAll();

// ── Form state ────────────────────────────────────────────
$errors  = [];
$frmData = [
    'title'      => '',
    'cat_id'     => '',
    'campus_id'  => '',
    'building_id'=> '',
    'area_id'    => '',   // spot (lvl 3)
    'exact_loc'  => '',
    'priority'   => 'medium',
    'description'=> '',
];

// ── POST handler ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Collect + sanitise
    $title      = trim($_POST['title']       ?? '');
    $catId      = isset($_POST['cat_id'])      && is_numeric($_POST['cat_id'])      ? (int)$_POST['cat_id']      : 0;
    $areaId     = isset($_POST['area_id'])     && is_numeric($_POST['area_id'])     ? (int)$_POST['area_id']     : 0;
    $exactLoc   = trim($_POST['exact_loc']   ?? '');
    $priority   = in_array($_POST['priority'] ?? '', ['low','medium','high','critical'], true)
                  ? $_POST['priority'] : 'medium';
    $desc       = trim($_POST['description'] ?? '');

    // ── Server-side validation ────────────────────────────
    if ($title === '') {
        $errors['title'] = 'Complaint title is required.';
    } elseif (strlen($title) < 10) {
        $errors['title'] = 'Title must be at least 10 characters.';
    } elseif (strlen($title) > 200) {
        $errors['title'] = 'Title cannot exceed 200 characters.';
    }

    if (!$catId) {
        $errors['cat_id'] = 'Please select a category.';
    } else {
        $chkCat = $pdo->prepare(
            "SELECT cat_id FROM complaint_categories WHERE cat_id = ? AND is_active = 1"
        );
        $chkCat->execute([$catId]);
        if (!$chkCat->fetch()) {
            $errors['cat_id'] = 'Selected category is invalid or inactive.';
        }
    }

    if (!$areaId) {
        $errors['area_id'] = 'Please select a spot (exact location).';
    } else {
        // Spot must be level 3 and active
        $chkArea = $pdo->prepare(
            "SELECT area_id FROM area_master WHERE area_id = ? AND area_lvl = 3 AND is_active = 1"
        );
        $chkArea->execute([$areaId]);
        if (!$chkArea->fetch()) {
            $errors['area_id'] = 'Selected spot is invalid or inactive.';
        }
    }

    if ($exactLoc === '') {
        $errors['exact_loc'] = 'Exact location detail is required.';
    } elseif (strlen($exactLoc) > 255) {
        $errors['exact_loc'] = 'Exact location cannot exceed 255 characters.';
    }

    if ($desc === '') {
        $errors['description'] = 'Description is required.';
    } elseif (strlen($desc) < 20) {
        $errors['description'] = 'Description must be at least 20 characters.';
    } elseif (strlen($desc) > 2000) {
        $errors['description'] = 'Description cannot exceed 2000 characters.';
    }

    // ── File upload validation ────────────────────────────
    $uploadResult = [];
    if (isset($_FILES['proof'])) {
        $uploadResult = handleUpload($_FILES['proof']);
        if (!$uploadResult['ok']) {
            $errors['proof'] = $uploadResult['err'];
        }
    } else {
        $errors['proof'] = 'Complaint proof file is required.';
    }

    // ── Duplicate detection (server-side flag) ────────────
    // Client already warned via AJAX; server marks is_duplicate if found
    $isDuplicate    = 0;
    $parentCmpltId  = null;

    if (empty($errors) && $catId && $areaId) {
        $dupCheck = $pdo->prepare("
            SELECT cmplt_id
            FROM   complaints
            WHERE  cat_id   = ?
            AND    area_id  = ?
            AND    usr_id  != ?
            AND    status_id NOT IN (?, ?)
            AND    submitted_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
            LIMIT  1
        ");
        $dupCheck->execute([$catId, $areaId, $_SESSION['usr_id'], ST_CLOSED, ST_RESOLVED]);
        $existing = $dupCheck->fetch();
        if ($existing) {
            $isDuplicate   = 1;
            $parentCmpltId = (int)$existing['cmplt_id'];
        }
    }

    // ── DB insert (transaction) ───────────────────────────
    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            $cmpltCode = generateCmpltCode($pdo);
            $now       = date('Y-m-d H:i:s');
            $slaResp   = date('Y-m-d H:i:s', strtotime($now . ' +' . SLA_RESPONSE_HRS   . ' hours'));
            $slaRes    = date('Y-m-d H:i:s', strtotime($now . ' +' . SLA_RESOLUTION_HRS . ' hours'));

            // Insert complaint
            $ins = $pdo->prepare("
                INSERT INTO complaints (
                    cmplt_code, usr_id, cat_id, area_id,
                    exact_loc, title, description, priority,
                    status_id, SLA_response_dl, SLA_resolve_dl,
                    is_duplicate, parent_cmplt_id, submitted_at
                ) VALUES (
                    ?, ?, ?, ?,
                    ?, ?, ?, ?,
                    ?, ?, ?,
                    ?, ?, ?
                )
            ");
            $ins->execute([
                $cmpltCode,
                $_SESSION['usr_id'],
                $catId,
                $areaId,
                $exactLoc,
                $title,
                $desc,
                $priority,
                ST_SUBMITTED,
                $slaResp,
                $slaRes,
                $isDuplicate,
                $parentCmpltId,
                $now,
            ]);

            $newCmpltId = (int)$pdo->lastInsertId();

            // Insert initial history record
            $hist = $pdo->prepare("
                INSERT INTO complaint_history
                    (cmplt_id, changed_by, old_status_id, new_status_id, remark, changed_at)
                VALUES (?, ?, NULL, ?, ?, ?)
            ");
            $hist->execute([
                $newCmpltId,
                $_SESSION['usr_id'],
                ST_SUBMITTED,
                'Complaint submitted by ' . currentUserName(),
                $now,
            ]);

            // Insert attachment record
            $att = $pdo->prepare("
                INSERT INTO complaint_attachments
                    (cmplt_id, uploaded_by, attach_type,
                     orig_name, stored_name, file_size_kb, mime_type)
                VALUES (?, ?, 'proof', ?, ?, ?, ?)
            ");
            $att->execute([
                $newCmpltId,
                $_SESSION['usr_id'],
                $uploadResult['orig_name'],
                $uploadResult['stored_name'],
                $uploadResult['size_kb'],
                $uploadResult['mime'],
            ]);

            $pdo->commit();

            // Save area preference cookie on successful submit
            $campusIdFromPost = (int)($_POST['campus_id'] ?? 0);
            if ($campusIdFromPost) {
                setcookie(
                    COOKIE_AREA,
                    (string)$campusIdFromPost,
                    time() + COOKIE_LIFETIME,
                    '/', '', false, true
                );
            }

            $msg = $isDuplicate
                ? "Complaint {$cmpltCode} submitted. Note: a similar complaint exists — yours has been flagged as a possible duplicate."
                : "Complaint {$cmpltCode} submitted successfully.";

            flashMsg($msg, $isDuplicate ? 'warning' : 'success');
            header('Location: ' . BASE_URL . 'complaints/view.php?code=' . urlencode($cmpltCode));
            exit;

        } catch (PDOException $e) {
            $pdo->rollBack();

            // Remove uploaded file if DB insert failed
            if (!empty($uploadResult['stored_name'])) {
                @unlink(UPLOAD_DIR . $uploadResult['stored_name']);
            }

            $errors['db'] = APP_DEBUG
                ? 'Database error: ' . $e->getMessage()
                : 'Could not submit complaint. Please try again.';
        }
    }

    // Re-populate form on error
    $frmData = [
        'title'       => $title,
        'cat_id'      => $catId,
        'campus_id'   => (int)($_POST['campus_id']   ?? 0),
        'building_id' => (int)($_POST['building_id'] ?? 0),
        'area_id'     => $areaId,
        'exact_loc'   => $exactLoc,
        'priority'    => $priority,
        'description' => $desc,
    ];
}

$pageTitle  = 'Register Complaint';
$activeNav  = 'new_complaint';
$pageScript = 'complaint_form.js';   // loads area_dropdown.js dependency too

require_once ROOT . '/includes/header.php';
?>

<!-- Extra script: area dropdown (loaded before complaint_form.js) -->
<script src="<?= BASE_URL ?>assets/js/area_dropdown.js"></script>

<div class="pg-header">
    <h1><i class="bi bi-plus-circle me-2"></i>Register Complaint</h1>
    <p>Lighting &amp; Electrical Fault — GEC Bhavnagar</p>
</div>

<?php if (isset($errors['db'])): ?>
<div class="alert alert-danger">
    <i class="bi bi-exclamation-triangle me-1"></i>
    <?= htmlspecialchars($errors['db'], ENT_QUOTES, 'UTF-8') ?>
</div>
<?php endif; ?>

<!-- Duplicate warning banner (populated by AJAX in complaint_form.js) -->
<div id="dupWarning" class="alert alert-warning d-none" role="alert">
    <i class="bi bi-exclamation-triangle-fill me-1"></i>
    <strong>Possible duplicate:</strong>
    <span id="dupMsg"></span>
    You may still submit — your complaint will be flagged for review.
</div>

<div class="row">
<div class="col-lg-8">
<div class="card">
    <div class="card-header">
        <i class="bi bi-file-earmark-text me-1"></i> Complaint Details
    </div>
    <div class="card-body">
    <form method="POST"
          action=""
          id="cmpltFrm"
          enctype="multipart/form-data"
          novalidate>

        <!-- Hidden campus + building for cookie + re-population -->
        <input type="hidden" id="campus_id"   name="campus_id"   value="<?= (int)$frmData['campus_id'] ?>">
        <input type="hidden" id="building_id" name="building_id" value="<?= (int)$frmData['building_id'] ?>">

        <!-- ── Title ─────────────────────────────────── -->
        <div class="mb-3">
            <label for="title" class="form-label">
                Complaint Title <span class="text-danger">*</span>
            </label>
            <input type="text"
                   id="title" name="title"
                   class="form-control <?= isset($errors['title']) ? 'is-invalid' : '' ?>"
                   value="<?= htmlspecialchars($frmData['title'], ENT_QUOTES, 'UTF-8') ?>"
                   maxlength="200"
                   placeholder="Brief summary of the issue (min 10 characters)"
                   required>
            <?php if (isset($errors['title'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['title'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- ── Category ──────────────────────────────── -->
        <div class="mb-3">
            <label for="cat_id" class="form-label">
                Fault Category <span class="text-danger">*</span>
            </label>
            <select id="cat_id" name="cat_id"
                    class="form-select <?= isset($errors['cat_id']) ? 'is-invalid' : '' ?>"
                    required>
                <option value="">— Select Category —</option>
                <?php foreach ($categories as $cat): ?>
                <option value="<?= $cat['cat_id'] ?>"
                    <?= (int)$frmData['cat_id'] === (int)$cat['cat_id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($cat['cat_name'], ENT_QUOTES, 'UTF-8') ?>
                </option>
                <?php endforeach; ?>
            </select>
            <?php if (isset($errors['cat_id'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['cat_id'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- ── Area cascade ──────────────────────────── -->
        <div class="row g-2 mb-3">
            <div class="col-md-4">
                <label for="sel_campus" class="form-label">
                    Campus <span class="text-danger">*</span>
                </label>
                <select id="sel_campus"
                        class="form-select <?= isset($errors['area_id']) ? 'is-invalid' : '' ?>">
                    <option value="">— Campus —</option>
                    <?php foreach ($campuses as $c): ?>
                    <option value="<?= $c['area_id'] ?>"
                        <?= (int)$frmData['campus_id'] === (int)$c['area_id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($c['area_name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <label for="sel_building" class="form-label">
                    Building <span class="text-danger">*</span>
                </label>
                <select id="sel_building" class="form-select" disabled>
                    <option value="">— Building —</option>
                </select>
            </div>
            <div class="col-md-4">
                <label for="sel_spot" class="form-label">
                    Spot <span class="text-danger">*</span>
                </label>
                <!-- This is the actual submitted field -->
                <select id="sel_spot" name="area_id"
                        class="form-select <?= isset($errors['area_id']) ? 'is-invalid' : '' ?>"
                        disabled required>
                    <option value="">— Spot —</option>
                </select>
                <?php if (isset($errors['area_id'])): ?>
                    <div class="invalid-feedback">
                        <?= htmlspecialchars($errors['area_id'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- ── Exact location ────────────────────────── -->
        <div class="mb-3">
            <label for="exact_loc" class="form-label">
                Exact Location <span class="text-danger">*</span>
            </label>
            <input type="text"
                   id="exact_loc" name="exact_loc"
                   class="form-control <?= isset($errors['exact_loc']) ? 'is-invalid' : '' ?>"
                   value="<?= htmlspecialchars($frmData['exact_loc'], ENT_QUOTES, 'UTF-8') ?>"
                   maxlength="255"
                   placeholder="e.g. Near window, row 3, left side">
            <?php if (isset($errors['exact_loc'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['exact_loc'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- ── Priority ──────────────────────────────── -->
        <div class="mb-3">
            <label class="form-label">Priority <span class="text-danger">*</span></label>
            <div class="d-flex gap-3">
                <?php
                $priorities = [
                    'low'      => ['Low',      'success'],
                    'medium'   => ['Medium',   'warning'],
                    'high'     => ['High',     'orange'],
                    'critical' => ['Critical', 'danger'],
                ];
                foreach ($priorities as $val => [$label, $color]):
                ?>
                <div class="form-check">
                    <input class="form-check-input" type="radio"
                           name="priority" id="pri_<?= $val ?>"
                           value="<?= $val ?>"
                           <?= $frmData['priority'] === $val ? 'checked' : '' ?>>
                    <label class="form-check-label" for="pri_<?= $val ?>">
                        <span class="badge pri-<?= $val ?>"><?= $label ?></span>
                    </label>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- ── Description ───────────────────────────── -->
        <div class="mb-3">
            <label for="description" class="form-label">
                Description <span class="text-danger">*</span>
            </label>
            <textarea id="description" name="description"
                      class="form-control <?= isset($errors['description']) ? 'is-invalid' : '' ?>"
                      rows="5"
                      maxlength="2000"
                      placeholder="Describe the fault in detail — when it started, how it affects you, what you observed (min 20 characters)"
                      required><?= htmlspecialchars($frmData['description'], ENT_QUOTES, 'UTF-8') ?></textarea>
            <?php if (isset($errors['description'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['description'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- ── File upload ───────────────────────────── -->
        <div class="mb-4">
            <label for="proof" class="form-label">
                Complaint Proof <span class="text-danger">*</span>
            </label>
            <input type="file"
                   id="proof" name="proof"
                   class="form-control <?= isset($errors['proof']) ? 'is-invalid' : '' ?>"
                   accept=".jpg,.jpeg,.png,.pdf"
                   required>
            <?php if (isset($errors['proof'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['proof'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php else: ?>
                <div class="form-text">
                    JPG, PNG or PDF — max <?= UPLOAD_MAX_KB ?> KB (<?= UPLOAD_MAX_KB / 1024 ?> MB).
                </div>
            <?php endif; ?>
            <!-- File preview (populated by JS) -->
            <div id="filePreview" class="mt-2 d-none">
                <small class="text-muted">
                    <i class="bi bi-paperclip me-1"></i>
                    <span id="fileName"></span>
                    (<span id="fileSize"></span>)
                </small>
            </div>
        </div>

        <!-- ── SLA info strip ────────────────────────── -->
        <div class="mb-4 p-2 rounded small"
             style="background:var(--clr-bg); border:1px solid var(--clr-border)">
            <i class="bi bi-clock me-1 text-primary"></i>
            <strong>SLA:</strong>
            Initial response within <strong><?= SLA_RESPONSE_HRS ?> hours</strong>
            &nbsp;|&nbsp;
            Resolution within <strong><?= SLA_RESOLUTION_HRS ?> hours</strong> of submission.
        </div>

        <div class="d-flex gap-2">
            <button type="submit" class="btn btn-primary" id="submitBtn">
                <i class="bi bi-send me-1"></i> Submit Complaint
            </button>
            <a href="<?= BASE_URL ?>dashboard/user.php"
               class="btn btn-outline-secondary">Cancel</a>
        </div>

    </form>
    </div>
</div>
</div>

<!-- Side info card -->
<div class="col-lg-4 mt-3 mt-lg-0">
    <div class="card mb-3">
        <div class="card-header">
            <i class="bi bi-info-circle me-1"></i> What happens next?
        </div>
        <div class="card-body small text-muted">
            <ol class="ps-3">
                <li class="mb-2">Your complaint is logged with code <strong>EL-YYYY-NNNNN</strong></li>
                <li class="mb-2">Admin verifies and assigns to staff within <strong><?= SLA_RESPONSE_HRS ?>h</strong></li>
                <li class="mb-2">Staff resolves within <strong><?= SLA_RESOLUTION_HRS ?>h</strong> of submission</li>
                <li class="mb-2">You will see status updates on your dashboard</li>
                <li>After closure you can rate the resolution</li>
            </ol>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <i class="bi bi-shield-check me-1"></i> Accepted file types
        </div>
        <div class="card-body small text-muted">
            <div class="d-flex gap-2 flex-wrap">
                <span class="badge bg-light text-dark border">
                    <i class="bi bi-filetype-jpg"></i> JPG
                </span>
                <span class="badge bg-light text-dark border">
                    <i class="bi bi-filetype-png"></i> PNG
                </span>
                <span class="badge bg-light text-dark border">
                    <i class="bi bi-filetype-pdf"></i> PDF
                </span>
            </div>
            <p class="mt-2 mb-0">Max size: <?= UPLOAD_MAX_KB ?> KB</p>
        </div>
    </div>
</div>
</div>

<?php require_once ROOT . '/includes/footer.php'; ?>
