<?php
/**
 * admin/escalate_sla.php — SLA breach escalation trigger
 * Role: Admin only.
 *
 * Lists all complaints that have breached their resolution SLA
 * and are not yet closed/resolved/escalated.
 *
 * Bulk action: mark all un-escalated SLA-breached complaints
 * as is_escalated=1 in one UPDATE + write history for each.
 *
 * GET ?run=1 → execute bulk escalation
 * Default GET → show preview list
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

// ── Bulk escalation action ────────────────────────────────
if (isset($_GET['run']) && $_GET['run'] === '1') {

    // Fetch IDs + current status of all SLA-breached, non-escalated complaints
    $breach = $pdo->query("
        SELECT cmplt_id, status_id
        FROM   complaints
        WHERE  SLA_resolve_dl < NOW()
        AND    is_escalated = 0
        AND    status_id NOT IN (" . ST_CLOSED . "," . ST_RESOLVED . ")
    ")->fetchAll();

    if (empty($breach)) {
        flashMsg('No SLA-breached complaints found to escalate.', 'info');
        header('Location: ' . BASE_URL . 'admin/escalate_sla.php');
        exit;
    }

    try {
        $pdo->beginTransaction();

        $now        = date('Y-m-d H:i:s');
        $ids        = array_column($breach, 'cmplt_id');
        $pholds     = implode(',', array_fill(0, count($ids), '?'));

        // Bulk update is_escalated flag
        $pdo->prepare("
            UPDATE complaints
            SET    is_escalated = 1
            WHERE  cmplt_id IN ({$pholds})
        ")->execute($ids);

        // Write one history record per complaint
        $histStmt = $pdo->prepare("
            INSERT INTO complaint_history
                (cmplt_id, changed_by, old_status_id, new_status_id, remark, changed_at)
            VALUES (?, ?, ?, ?, ?, ?)
        ");

        foreach ($breach as $b) {
            $histStmt->execute([
                $b['cmplt_id'],
                $adminId,
                $b['status_id'],
                $b['status_id'],  // status unchanged — only flag set
                'Auto-escalated: Resolution SLA breached. Marked for urgent attention.',
                $now,
            ]);
        }

        $pdo->commit();

        flashMsg(
            count($breach) . ' complaint(s) escalated due to SLA breach.',
            'warning'
        );

    } catch (PDOException $e) {
        $pdo->rollBack();
        flashMsg(
            APP_DEBUG ? $e->getMessage() : 'Escalation failed. Please try again.',
            'danger'
        );
    }

    header('Location: ' . BASE_URL . 'admin/escalate_sla.php');
    exit;
}

// ── Load SLA breach data ──────────────────────────────────

// Already escalated + SLA breached (for info)
$alreadyEsc = $pdo->query("
    SELECT COUNT(*) FROM complaints
    WHERE  SLA_resolve_dl < NOW()
    AND    is_escalated = 1
    AND    status_id NOT IN (" . ST_CLOSED . "," . ST_RESOLVED . ")
")->fetchColumn();

// Pending escalation (breached + not yet escalated)
$pending = $pdo->query("
    SELECT c.cmplt_id, c.cmplt_code, c.title, c.priority,
           c.submitted_at, c.SLA_resolve_dl,
           s.status_name, s.status_slug,
           cat.cat_name   AS category,
           ar.area_name   AS spot,
           par.area_name  AS building,
           u.full_name    AS complainant,
           asgn.full_name AS assigned_to,
           TIMESTAMPDIFF(HOUR, c.SLA_resolve_dl, NOW()) AS hrs_overdue
    FROM   complaints c
    JOIN   status_master s          ON s.status_id = c.status_id
    JOIN   complaint_categories cat ON cat.cat_id  = c.cat_id
    JOIN   area_master ar           ON ar.area_id  = c.area_id
    LEFT JOIN area_master par       ON par.area_id = ar.parent_id
    JOIN   users u                  ON u.usr_id    = c.usr_id
    LEFT JOIN (
        SELECT a.cmplt_id, usr.full_name
        FROM   assignments a
        JOIN   users usr ON usr.usr_id = a.staff_id
        WHERE  a.is_active = 1
    ) asgn ON asgn.cmplt_id = c.cmplt_id
    WHERE  c.SLA_resolve_dl < NOW()
    AND    c.is_escalated   = 0
    AND    c.status_id NOT IN (" . ST_CLOSED . "," . ST_RESOLVED . ")
    ORDER  BY c.SLA_resolve_dl ASC
")->fetchAll();

// Recently escalated (last 7 days)
$recentEsc = $pdo->query("
    SELECT c.cmplt_id, c.cmplt_code, c.title,
           c.SLA_resolve_dl,
           s.status_name, s.status_slug,
           h.changed_at AS escalated_at
    FROM   complaints c
    JOIN   status_master s ON s.status_id = c.status_id
    JOIN   complaint_history h ON h.cmplt_id = c.cmplt_id
    WHERE  c.is_escalated = 1
    AND    h.remark LIKE 'Auto-escalated%'
    AND    h.changed_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
    ORDER  BY h.changed_at DESC
    LIMIT  10
")->fetchAll();

$pageTitle = 'SLA Escalation';
$activeNav = 'escalate_sla';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header d-flex align-items-start justify-content-between flex-wrap gap-2">
    <div>
        <h1><i class="bi bi-alarm me-2"></i>SLA Escalation</h1>
        <p>
            Complaints breaching the <?= SLA_RESOLUTION_HRS ?>-hour resolution SLA
            (U=42 configuration)
        </p>
    </div>
    <?php if (!empty($pending)): ?>
    <a href="?run=1"
       class="btn btn-danger"
       data-confirm="Escalate all <?= count($pending) ?> SLA-breached complaint(s)?">
        <i class="bi bi-lightning-charge me-1"></i>
        Escalate All (<?= count($pending) ?>)
    </a>
    <?php endif; ?>
</div>

<!-- ── Summary strip ──────────────────────────────────── -->
<div class="row g-2 mb-4">
    <div class="col-md-4">
        <div class="card text-center py-3">
            <div class="fw-bold fs-3 text-danger"><?= count($pending) ?></div>
            <div class="text-muted small">Pending Escalation</div>
            <div class="text-muted" style="font-size:.7rem">
                SLA breached, not yet escalated
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card text-center py-3">
            <div class="fw-bold fs-3 text-warning"><?= (int)$alreadyEsc ?></div>
            <div class="text-muted small">Already Escalated</div>
            <div class="text-muted" style="font-size:.7rem">
                SLA breached + is_escalated=1
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card text-center py-3">
            <div class="fw-bold fs-3 text-primary"><?= SLA_RESOLUTION_HRS ?>h</div>
            <div class="text-muted small">Resolution SLA</div>
            <div class="text-muted" style="font-size:.7rem">
                Configured for U=42
            </div>
        </div>
    </div>
</div>

<!-- ── Pending escalation table ──────────────────────── -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span>
            <i class="bi bi-exclamation-triangle me-1 text-danger"></i>
            Pending Escalation
            <span class="badge bg-danger ms-1"><?= count($pending) ?></span>
        </span>
        <?php if (!empty($pending)): ?>
        <a href="?run=1"
           class="btn btn-sm btn-danger"
           data-confirm="Escalate all <?= count($pending) ?> complaint(s)?">
            <i class="bi bi-lightning-charge me-1"></i> Run Escalation
        </a>
        <?php endif; ?>
    </div>
    <div class="card-body p-0">
    <?php if (empty($pending)): ?>
        <div class="text-center text-muted py-5">
            <i class="bi bi-check-circle fs-3 d-block mb-2 text-success"></i>
            No complaints pending escalation. All SLA deadlines are on track.
        </div>
    <?php else: ?>
    <div class="table-responsive">
    <table class="table table-hover tbl-main mb-0">
        <thead>
            <tr>
                <th>Code</th>
                <th>Title</th>
                <th>Category</th>
                <th>Assigned To</th>
                <th>Priority</th>
                <th>Status</th>
                <th>SLA Deadline</th>
                <th>Overdue By</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($pending as $row): ?>
        <tr class="sla-breach">
            <td>
                <a href="<?= BASE_URL ?>complaints/view.php?code=<?= urlencode($row['cmplt_code']) ?>"
                   class="fw-semibold text-decoration-none small">
                    <?= htmlspecialchars($row['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
                </a>
            </td>
            <td style="max-width:160px">
                <span class="d-inline-block text-truncate fw-semibold"
                      style="max-width:150px"
                      title="<?= htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') ?>
                </span>
            </td>
            <td class="small text-muted">
                <?= htmlspecialchars($row['category'], ENT_QUOTES, 'UTF-8') ?>
            </td>
            <td class="small">
                <?= $row['assigned_to']
                    ? htmlspecialchars($row['assigned_to'], ENT_QUOTES, 'UTF-8')
                    : '<span class="text-danger fw-semibold">Unassigned</span>' ?>
            </td>
            <td>
                <span class="badge pri-<?= $row['priority'] ?>">
                    <?= ucfirst($row['priority']) ?>
                </span>
            </td>
            <td>
                <span class="badge badge-<?= str_replace('_','',$row['status_slug']) ?>">
                    <?= htmlspecialchars($row['status_name'], ENT_QUOTES, 'UTF-8') ?>
                </span>
            </td>
            <td class="small text-danger fw-semibold">
                <?= date('d M Y, H:i', strtotime($row['SLA_resolve_dl'])) ?>
            </td>
            <td>
                <span class="badge bg-danger">
                    <?= (int)$row['hrs_overdue'] ?>h overdue
                </span>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
    </div>
</div>

<!-- ── Recently escalated ─────────────────────────────── -->
<?php if (!empty($recentEsc)): ?>
<div class="card">
    <div class="card-header text-muted">
        <i class="bi bi-clock-history me-1"></i>
        Recently Auto-Escalated (last 7 days)
    </div>
    <div class="card-body p-0">
    <table class="table table-sm tbl-main mb-0">
        <thead>
            <tr>
                <th>Code</th>
                <th>Title</th>
                <th>Status</th>
                <th>SLA Deadline</th>
                <th>Escalated At</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($recentEsc as $r): ?>
        <tr>
            <td>
                <a href="<?= BASE_URL ?>complaints/view.php?code=<?= urlencode($r['cmplt_code']) ?>"
                   class="fw-semibold text-decoration-none small">
                    <?= htmlspecialchars($r['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
                </a>
            </td>
            <td class="small">
                <?= htmlspecialchars($r['title'], ENT_QUOTES, 'UTF-8') ?>
            </td>
            <td>
                <span class="badge badge-<?= str_replace('_','',$r['status_slug']) ?>">
                    <?= htmlspecialchars($r['status_name'], ENT_QUOTES, 'UTF-8') ?>
                </span>
            </td>
            <td class="small text-muted">
                <?= date('d M Y, H:i', strtotime($r['SLA_resolve_dl'])) ?>
            </td>
            <td class="small text-muted">
                <?= date('d M Y, H:i', strtotime($r['escalated_at'])) ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<?php require_once ROOT . '/includes/footer.php'; ?>
