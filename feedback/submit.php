<?php
/**
 * feedback/submit.php — Post-closure complaint feedback
 * Role: User only.
 *
 * GET  → star rating form (only shown for closed complaints)
 * POST → validates rating + comment, inserts to feedback table
 *
 * Constraints:
 *   - Complaint must be Closed (ST_CLOSED)
 *   - Must be owned by logged-in user
 *   - One feedback per complaint (UNIQUE KEY uq_fb_cmplt enforced in DB)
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

// ── Load + validate ───────────────────────────────────────
$stmt = $pdo->prepare("
    SELECT c.cmplt_id, c.cmplt_code, c.title,
           c.status_id, c.usr_id
    FROM   complaints c
    WHERE  c.cmplt_id = ?
");
$stmt->execute([$cmpltId]);
$complaint = $stmt->fetch();

if (!$complaint || (int)$complaint['usr_id'] !== $usrId) {
    flashMsg('Complaint not found or access denied.', 'danger');
    header('Location: ' . BASE_URL . 'complaints/my_complaints.php');
    exit;
}

if ((int)$complaint['status_id'] !== ST_CLOSED) {
    flashMsg('Feedback can only be submitted for closed complaints.', 'warning');
    header('Location: ' . BASE_URL . 'complaints/view.php?id=' . $cmpltId);
    exit;
}

// ── Check if feedback already exists ─────────────────────
$existing = $pdo->prepare(
    "SELECT fb_id FROM feedback WHERE cmplt_id = ?"
);
$existing->execute([$cmpltId]);
if ($existing->fetch()) {
    flashMsg('You have already submitted feedback for this complaint.', 'info');
    header('Location: ' . BASE_URL . 'complaints/view.php?id=' . $cmpltId);
    exit;
}

$errors  = [];
$frmData = ['rating' => 0, 'comments' => ''];

// ── POST ──────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $rating   = isset($_POST['rating']) && is_numeric($_POST['rating'])
                ? (int)$_POST['rating'] : 0;
    $comments = trim($_POST['comments'] ?? '');

    if ($rating < 1 || $rating > 5) {
        $errors['rating'] = 'Please select a rating between 1 and 5.';
    }
    if ($comments !== '' && strlen($comments) > 500) {
        $errors['comments'] = 'Comments cannot exceed 500 characters.';
    }

    if (empty($errors)) {
        try {
            $ins = $pdo->prepare("
                INSERT INTO feedback (cmplt_id, given_by, rating, comments)
                VALUES (?, ?, ?, ?)
            ");
            $ins->execute([
                $cmpltId,
                $usrId,
                $rating,
                $comments ?: null,
            ]);

            $stars = str_repeat('★', $rating) . str_repeat('☆', 5 - $rating);
            flashMsg(
                "Thank you for your feedback ({$stars}). It helps us improve.",
                'success'
            );
            header('Location: ' . BASE_URL . 'complaints/view.php?id=' . $cmpltId);
            exit;

        } catch (PDOException $e) {
            // UNIQUE KEY violation = already submitted (race condition guard)
            if ($e->getCode() === '23000') {
                flashMsg('Feedback already recorded for this complaint.', 'info');
                header('Location: ' . BASE_URL . 'complaints/view.php?id=' . $cmpltId);
                exit;
            }
            $errors['db'] = APP_DEBUG
                ? $e->getMessage()
                : 'Could not save feedback. Please try again.';
        }
    }

    $frmData = ['rating' => $rating, 'comments' => $comments];
}

$pageTitle = 'Rate Resolution — ' . $complaint['cmplt_code'];
$activeNav = 'my_complaints';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header">
    <h1><i class="bi bi-star-half me-2"></i>Rate Resolution</h1>
    <p>
        <a href="<?= BASE_URL ?>complaints/view.php?id=<?= $cmpltId ?>"
           class="text-decoration-none">
            <i class="bi bi-arrow-left"></i>
            Back to <?= htmlspecialchars($complaint['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
        </a>
    </p>
</div>

<div class="row justify-content-center">
<div class="col-md-6">
<div class="card">
    <div class="card-header">
        <i class="bi bi-star me-1"></i>
        Feedback —
        <strong><?= htmlspecialchars($complaint['cmplt_code'], ENT_QUOTES, 'UTF-8') ?></strong>
    </div>
    <div class="card-body">

        <div class="mb-3 p-2 rounded small"
             style="background:var(--clr-bg);border:1px solid var(--clr-border)">
            <div class="text-muted mb-1">Complaint:</div>
            <strong><?= htmlspecialchars($complaint['title'], ENT_QUOTES, 'UTF-8') ?></strong>
        </div>

        <?php if (isset($errors['db'])): ?>
        <div class="alert alert-danger small">
            <?= htmlspecialchars($errors['db'], ENT_QUOTES, 'UTF-8') ?>
        </div>
        <?php endif; ?>

        <form method="POST" action="" id="fbFrm" novalidate>

            <!-- Star rating -->
            <div class="mb-4">
                <label class="form-label fw-semibold">
                    How satisfied are you with the resolution?
                    <span class="text-danger">*</span>
                </label>

                <?php if (isset($errors['rating'])): ?>
                <div class="text-danger small mb-2">
                    <?= htmlspecialchars($errors['rating'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php endif; ?>

                <!-- Star UI — hidden radio inputs + styled labels -->
                <div class="star-rating d-flex gap-1 mb-2" id="starRating">
                    <?php for ($s = 1; $s <= 5; $s++): ?>
                    <input type="radio"
                           class="d-none"
                           name="rating"
                           id="star<?= $s ?>"
                           value="<?= $s ?>"
                           <?= (int)$frmData['rating'] === $s ? 'checked' : '' ?>>
                    <label for="star<?= $s ?>"
                           class="star-label"
                           style="font-size:2rem;cursor:pointer;color:#dee2e6;
                                  transition:color .15s"
                           data-val="<?= $s ?>">
                        &#9733;
                    </label>
                    <?php endfor; ?>
                </div>
                <div id="ratingText" class="small text-muted">
                    <?php
                    $ratingLabels = [1=>'Poor',2=>'Fair',3=>'Good',4=>'Very Good',5=>'Excellent'];
                    echo $frmData['rating'] > 0
                        ? $ratingLabels[$frmData['rating']]
                        : 'Click a star to rate';
                    ?>
                </div>
            </div>

            <!-- Comments -->
            <div class="mb-4">
                <label for="comments" class="form-label fw-semibold">
                    Additional Comments
                    <span class="text-muted small">(optional)</span>
                </label>
                <textarea id="comments" name="comments"
                          class="form-control <?= isset($errors['comments']) ? 'is-invalid' : '' ?>"
                          rows="3"
                          maxlength="500"
                          placeholder="What was done well? What could be improved?"
                          ><?= htmlspecialchars($frmData['comments'], ENT_QUOTES, 'UTF-8') ?></textarea>
                <?php if (isset($errors['comments'])): ?>
                <div class="invalid-feedback">
                    <?= htmlspecialchars($errors['comments'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php endif; ?>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary" id="fbSubmit">
                    <i class="bi bi-send me-1"></i> Submit Feedback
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

const labels = ['','Poor','Fair','Good','Very Good','Excellent'];
const stars  = document.querySelectorAll('.star-label');
const ratingText = document.getElementById('ratingText');

// ── Highlight stars up to hovered/selected value ──────────
function paintStars(upTo, colour) {
    stars.forEach(s => {
        s.style.color = parseInt(s.dataset.val) <= upTo ? colour : '#dee2e6';
    });
}

// ── Hover effects ─────────────────────────────────────────
stars.forEach(star => {
    star.addEventListener('mouseenter', () => {
        paintStars(parseInt(star.dataset.val), '#f5a623');
    });
    star.addEventListener('mouseleave', () => {
        const checked = document.querySelector('input[name="rating"]:checked');
        const val = checked ? parseInt(checked.value) : 0;
        paintStars(val, '#f5a623');
    });
    star.addEventListener('click', () => {
        const val = parseInt(star.dataset.val);
        paintStars(val, '#f5a623');
        ratingText.textContent = labels[val];
    });
});

// ── Re-paint on load if rating pre-selected (POST error) ──
const preChecked = document.querySelector('input[name="rating"]:checked');
if (preChecked) paintStars(parseInt(preChecked.value), '#f5a623');

// ── Form validation ───────────────────────────────────────
document.getElementById('fbFrm').addEventListener('submit', function(e) {
    const checked = document.querySelector('input[name="rating"]:checked');
    if (!checked) {
        ratingText.textContent = 'Please select a rating.';
        ratingText.classList.add('text-danger');
        ratingText.classList.remove('text-muted');
        e.preventDefault();
    }
});
</script>

<?php require_once ROOT . '/includes/footer.php'; ?>
