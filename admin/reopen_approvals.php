<?php
/**
 * admin/reopen_approvals.php — Reopen request management
 * Role: Admin only. Even-U (U=42) special rule implementation.
 *
 * Lists all pending reopen requests.
 * Approve → sets reopen_approved=1, status=Reopened, writes history.
 * Reject  → clears reopen_requested flag, writes history, notifies via flash.
 *
 * GET ?action=approve&id=N  → approve
 * GET ?action=reject&id=N   → reject
 * Default GET               → list pending requests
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

// ── Action handler ────────────────────────────────────────
$action  = $_GET['action'] ?? '';
$cmpltId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;

if (in_array($action, ['approve','reject'], true) && $cmpltId) {

    // Load complaint
    $stmt = $pdo->prepare("
        SELECT c.cmplt_id, c.cmplt_code, c.status_id,
               c.reopen_requested, c.reopen_approved,
               u.full_name AS complainant
        FROM   complaints c
        JOIN   users u ON u.usr_id = c.usr_id
        WHERE  c.cmplt_id = ?
        AND    c.reopen_requested = 1
        AND    c.reopen_approved  = 0
    ");
    $stmt->execute([$cmpltId]);
    $complaint = $stmt->fetch();

    if ($complaint) {
        try {
            $pdo->beginTransaction();
            $now = date('Y-m-d H:i:s');

            if ($action === 'approve') {

                // Update complaint: approved + status = Reopened
                $pdo->prepare("
                    UPDATE complaints
                    SET    reopen_approved = 1,
                           status_id       = ?
                    WHERE  cmplt_id        = ?
                ")->execute([ST_REOPENED, $cmpltId]);

                // Write history
                $pdo->prepare("
                    INSERT INTO complaint_history
                        (cmplt_id, changed_by, old_status_id,
                         new_status_id, remark, changed_at)
                    VALUES (?, ?, ?, ?, ?, ?)
                ")->execute([
                    $cmpltId,
                    $adminId,
                    $complaint['status_id'],
                    ST_REOPENED,
                    'Reopen request approved by supervisor. Complaint reopened for reassignment.',
                    $now,
                ]);

                $pdo->commit();
                flashMsg(
                    $complaint['cmplt_code'] . ' reopen approved. Assign to staff via All Complaints.',
                    'success'
                );

            } else {
                // Reject: clear flags, status unchanged
                $pdo->prepare("
                    UPDATE complaints
                    SET    reopen_requested = 0,
                           reopen_approved  = 0
                    WHERE  cmplt_id = ?
                ")->execute([$cmpltId]);

                $pdo->prepare("
                    INSERT INTO complaint_history
                        (cmplt_id, changed_by, old_status_id,
                         new_status_id, remark, changed_at)
                    VALUES (?, ?, ?, ?, ?, ?)
                ")->execute([
                    $cmpltId,
                    $adminId,
                    $complaint['status_id'],
                    $complaint['status_id'],
                    'Reopen request rejected by supervisor. Complaint remains closed.',
                    $now,
                ]);

                $pdo->commit();
                flashMsg(
                    $complaint['cmplt_code'] . ' reopen request rejected.',
                    'warning'
                );
            }

        } catch (PDOException $e) {
            $pdo->rollBack();
            flashMsg(
                APP_DEBUG ? $e->getMessage() : 'Action failed. Please try again.',
                'danger'
            );
        }
    } else {
        flashMsg('Complaint not found or already processed.', 'danger');
    }

    header('Location: ' . BASE_URL . 'admin/reopen_approvals.php');
    exit;
}

// ── Load all pending reopen requests ─────────────────────
$pending = $pdo->query("
    SELECT c.cmplt_id, c.cmplt_code, c.title, c.priority,
           c.submitted_at, c.closed_at,
           s.status_name, s.status_slug,
           cat.cat_name   AS category,
           ar.area_name   AS spot,
           u.full_name    AS complainant,
           -- Last history remark that mentions 'Reopen requested'
           (
               SELECT h.remark
               FROM   complaint_history h
               WHERE  h.cmplt_id = c.cmplt_id
               AND    h.remark LIKE 'Reopen requested%'
               ORDER  BY h.changed_at DESC
               LIMIT  1
           ) AS reopen_reason
    FROM   complaints c
    JOIN   status_master s          ON s.status_id = c.status_id
    JOIN   complaint_categories cat ON cat.cat_id  = c.cat_id
    JOIN   area_master ar           ON ar.area_id  = c.area_id
    JOIN   users u                  ON u.usr_id    = c.usr_id
    WHERE  c.reopen_requested = 1
    AND    c.reopen_approved  = 0
    ORDER  BY c.submitted_at ASC
")->fetchAll();

// Also show recently processed (last 5 approved/rejected)
$recent = $pdo->query("
    SELECT c.cmplt_id, c.cmplt_code, c.title,
           c.reopen_approved,
           u.full_name AS complainant,
           h.changed_at AS processed_at,
           h.remark
    FROM   complaints c
    JOIN   users u ON u.usr_id = c.usr_id
    JOIN   complaint_history h ON h.cmplt_id = c.cmplt_id
    WHERE  c.reopen_requested = 1
    AND    h.remark LIKE '%reopen request%'
    AND    h.remark NOT LIKE 'Reopen requested by%'
    ORDER  BY h.changed_at DESC
    LIMIT  5
")->fetchAll();

$pageTitle = 'Reopen Approvals';
$activeNav = 'complaints';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header d-flex align-items-center justify-content-between">
    <div>
        <h1><i class="bi bi-arrow-repeat me-2"></i>Reopen Approvals</h1>
        <p>
            Even-U special rule (U=42) — all reopen requests require supervisor approval
        </p>
    </div>
    <?php if (!empty($pending)): ?>
    <span class="badge bg-danger fs-6">
        <?= count($pending) ?> pending
    </span>
    <?php endif; ?>
</div>

<!-- ── Pending requests ───────────────────────────────── -->
<div class="card mb-4">
    <div class="card-header">
        <i class="bi bi-hourglass-split me-1"></i>
        Pending Reopen Requests
        <span class="badge bg-secondary ms-1"><?= count($pending) ?></span>
    </div>
    <div class="card-body p-0">
    <?php if (empty($pending)): ?>
        <div class="text-center text-muted py-5">
            <i class="bi bi-check-circle fs-3 d-block mb-2 text-success"></i>
            No pending reopen requests.
        </div>
    <?php else: ?>
    <div class="table-responsive">
    <table class="table table-hover tbl-main mb-0">
        <thead>
            <tr>
                <th>Code</th>
                <th>Title</th>
                <th>Complainant</th>
                <th>Category</th>
                <th>Current Status</th>
                <th>Reason Given</th>
                <th>Filed</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($pending as $row): ?>
        <tr>
            <td>
                <a href="<?= BASE_URL ?>complaints/view.php?code=<?= urlencode($row['cmplt_code']) ?>"
                   class="fw-semibold text-decoration-none small">
                    <?= htmlspecialchars($row['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
                </a>
            </td>
            <td style="max-width:160px">
                <span class="d-inline-block text-truncate"
                      style="max-width:150px"
                      title="<?= htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') ?>
                </span>
            </td>
            <td class="small">
                <?= htmlspecialchars($row['complainant'], ENT_QUOTES, 'UTF-8') ?>
            </td>
            <td class="small text-muted">
                <?= htmlspecialchars($row['category'], ENT_QUOTES, 'UTF-8') ?>
            </td>
            <td>
                <span class="badge badge-<?= str_replace('_','',$row['status_slug']) ?>">
                    <?= htmlspecialchars($row['status_name'], ENT_QUOTES, 'UTF-8') ?>
                </span>
            </td>
            <td class="small text-muted" style="max-width:200px">
                <?php
                $reason = $row['reopen_reason'] ?? '';
                // Strip prefix for clean display
                $reason = preg_replace('/^Reopen requested by complainant\. Reason: /i', '', $reason);
                ?>
                <span title="<?= htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars(
                        strlen($reason) > 80 ? substr($reason, 0, 77) . '…' : $reason,
                        ENT_QUOTES, 'UTF-8'
                    ) ?>
                </span>
            </td>
            <td class="small text-muted">
                <?= date('d M Y', strtotime($row['submitted_at'])) ?>
            </td>
            <td style="white-space:nowrap">
                <a href="?action=approve&id=<?= $row['cmplt_id'] ?>"
                   class="btn btn-sm btn-success me-1"
                   data-confirm="Approve reopen for <?= htmlspecialchars($row['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>?">
                    <i class="bi bi-check-lg"></i> Approve
                </a>
                <a href="?action=reject&id=<?= $row['cmplt_id'] ?>"
                   class="btn btn-sm btn-outline-danger"
                   data-confirm="Reject reopen request for <?= htmlspecialchars($row['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>?">
                    <i class="bi bi-x-lg"></i> Reject
                </a>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
    </div>
</div>

<!-- ── Recently processed ─────────────────────────────── -->
<?php if (!empty($recent)): ?>
<div class="card">
    <div class="card-header text-muted">
        <i class="bi bi-clock-history me-1"></i> Recently Processed
    </div>
    <div class="card-body p-0">
    <table class="table table-sm tbl-main mb-0">
        <thead>
            <tr>
                <th>Code</th>
                <th>Complainant</th>
                <th>Decision</th>
                <th>Processed</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($recent as $r): ?>
        <tr>
            <td>
                <a href="<?= BASE_URL ?>complaints/view.php?code=<?= urlencode($r['cmplt_code']) ?>"
                   class="text-decoration-none small fw-semibold">
                    <?= htmlspecialchars($r['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
                </a>
            </td>
            <td class="small">
                <?= htmlspecialchars($r['complainant'], ENT_QUOTES, 'UTF-8') ?>
            </td>
            <td>
                <?php if ($r['reopen_approved']): ?>
                <span class="badge bg-success">Approved</span>
                <?php else: ?>
                <span class="badge bg-danger">Rejected</span>
                <?php endif; ?>
            </td>
            <td class="small text-muted">
                <?= date('d M Y, H:i', strtotime($r['processed_at'])) ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<?php require_once ROOT . '/includes/footer.php'; ?>
