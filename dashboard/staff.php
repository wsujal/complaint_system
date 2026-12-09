<?php
/**
 * staff.php — Staff / Operator dashboard
 * Shows only complaints assigned to the logged-in staff member.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';

guardAuth();
guardRole([ROLE_STAFF]);

$pageTitle = 'Staff Dashboard';
$activeNav = 'dashboard';
$staffId   = $_SESSION['usr_id'];

// ── Stats for this staff member only ─────────────────────
$stats = $pdo->prepare("
    SELECT
        COUNT(*)                                                AS total_assigned,
        SUM(c.status_id = :inprog)                             AS in_progress,
        SUM(c.status_id = :resolved)                           AS resolved,
        SUM(
            c.SLA_resolve_dl IS NOT NULL
            AND c.SLA_resolve_dl < NOW()
            AND c.status_id NOT IN (:closed, :res2)
        )                                                      AS sla_breached
    FROM   assignments a
    JOIN   complaints  c ON c.cmplt_id = a.cmplt_id
    WHERE  a.staff_id  = :sid
    AND    a.is_active = 1
");
$stats->execute([
    ':inprog'   => ST_INPROGRESS,
    ':resolved' => ST_RESOLVED,
    ':closed'   => ST_CLOSED,
    ':res2'     => ST_RESOLVED,
    ':sid'      => $staffId,
]);
$stats = $stats->fetch();

// ── My active assignments ─────────────────────────────────
$mine = $pdo->prepare("
    SELECT c.cmplt_id, c.cmplt_code, c.title, c.priority,
           c.submitted_at, c.is_escalated, c.SLA_resolve_dl,
           s.status_name, s.status_slug,
           cat.cat_name  AS category,
           ar.area_name  AS spot,
           a.assigned_at, a.note AS assign_note
    FROM   assignments a
    JOIN   complaints  c   ON c.cmplt_id  = a.cmplt_id
    JOIN   status_master s ON s.status_id = c.status_id
    JOIN   complaint_categories cat ON cat.cat_id = c.cat_id
    JOIN   area_master ar  ON ar.area_id  = c.area_id
    WHERE  a.staff_id  = :sid
    AND    a.is_active = 1
    ORDER  BY c.is_escalated DESC, c.SLA_resolve_dl ASC
    LIMIT  10
");
$mine->execute([':sid' => $staffId]);
$myComplaints = $mine->fetchAll();

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header">
    <h1><i class="bi bi-person-workspace me-2"></i>My Dashboard</h1>
    <p>Complaints assigned to you &mdash; <?= date('d M Y') ?></p>
</div>

<!-- ── Stat cards ─────────────────────────────────────── -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="stat-card stat-card--blue">
            <div class="stat-card__icon"><i class="bi bi-clipboard-data"></i></div>
            <div>
                <div class="stat-card__val"><?= (int)$stats['total_assigned'] ?></div>
                <div class="stat-card__lbl">Assigned to Me</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card stat-card--amber">
            <div class="stat-card__icon"><i class="bi bi-tools"></i></div>
            <div>
                <div class="stat-card__val"><?= (int)$stats['in_progress'] ?></div>
                <div class="stat-card__lbl">In Progress</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card stat-card--green">
            <div class="stat-card__icon"><i class="bi bi-check2-all"></i></div>
            <div>
                <div class="stat-card__val"><?= (int)$stats['resolved'] ?></div>
                <div class="stat-card__lbl">Resolved</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card stat-card--red">
            <div class="stat-card__icon"><i class="bi bi-alarm"></i></div>
            <div>
                <div class="stat-card__val"><?= (int)$stats['sla_breached'] ?></div>
                <div class="stat-card__lbl">SLA Breached</div>
            </div>
        </div>
    </div>
</div>

<!-- ── My complaints ──────────────────────────────────── -->
<div class="card">
    <div class="card-header">
        <i class="bi bi-list-task me-1"></i> My Active Complaints
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
        <table class="table table-hover tbl-main mb-0">
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Title</th>
                    <th>Category</th>
                    <th>Spot</th>
                    <th>Priority</th>
                    <th>Status</th>
                    <th>SLA Deadline</th>
                    <th>Assigned</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($myComplaints)): ?>
                <tr>
                    <td colspan="8" class="text-center text-muted py-4">
                        <i class="bi bi-inbox fs-4 d-block mb-1"></i>
                        No complaints assigned to you yet.
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($myComplaints as $row):
                    $slaBreached = $row['SLA_resolve_dl']
                        && strtotime($row['SLA_resolve_dl']) < time()
                        && !in_array($row['status_slug'], ['closed','resolved']);
                ?>
                <tr class="<?= $slaBreached ? 'sla-breach' : '' ?>">
                    <td>
                        <a href="#" class="fw-semibold text-decoration-none">
                            <?= htmlspecialchars($row['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
                        </a>
                        <?php if ($row['is_escalated']): ?>
                        <span class="sla-badge ms-1">ESC</span>
                        <?php endif; ?>
                    </td>
                    <td><?= htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($row['category'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($row['spot'], ENT_QUOTES, 'UTF-8') ?></td>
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
                    <td>
                        <?php if ($slaBreached): ?>
                            <span class="sla-badge">BREACHED</span>
                        <?php elseif ($row['SLA_resolve_dl']): ?>
                            <small class="text-muted">
                                <?= date('d M H:i', strtotime($row['SLA_resolve_dl'])) ?>
                            </small>
                        <?php else: ?>
                            <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <small class="text-muted">
                            <?= date('d M', strtotime($row['assigned_at'])) ?>
                        </small>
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
