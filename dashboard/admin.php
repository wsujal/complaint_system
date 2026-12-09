<?php
/**
 * admin.php — Supervisor / Admin dashboard
 * Phase 1: stat cards + recent complaints table (live DB data).
 * Charts and full report added Phase 6.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';

guardAuth();
guardRole([ROLE_ADMIN]);

$pageTitle = 'Admin Dashboard';
$activeNav = 'dashboard';

// ── Stat queries ──────────────────────────────────────────

// Total complaints by status group
$stats = $pdo->query("
    SELECT
        COUNT(*)                                        AS total,
        SUM(status_id = " . ST_SUBMITTED . ")          AS pending_verify,
        SUM(status_id IN (" . ST_ASSIGNED . "," . ST_INPROGRESS . ")) AS in_progress,
        SUM(status_id = " . ST_RESOLVED . ")           AS resolved,
        SUM(is_escalated = 1)                          AS escalated,
        SUM(
            (SLA_resolve_dl IS NOT NULL AND SLA_resolve_dl < NOW())
            AND status_id NOT IN (" . ST_CLOSED . "," . ST_RESOLVED . ")
        )                                              AS sla_breached
    FROM complaints
")->fetch();

// Reopen approvals pending (even-U special rule)
$reopenPending = $pdo->query("
    SELECT COUNT(*) AS cnt
    FROM   complaints
    WHERE  reopen_requested = 1
    AND    reopen_approved  = 0
")->fetch()['cnt'];

// Recent 8 complaints
$recent = $pdo->query("
    SELECT c.cmplt_id, c.cmplt_code, c.title, c.priority,
           c.submitted_at, c.is_escalated,
           c.SLA_resolve_dl,
           s.status_name, s.status_slug, s.color_code,
           u.full_name  AS complainant,
           cat.cat_name AS category,
           a.area_name  AS spot
    FROM   complaints c
    JOIN   status_master s  ON s.status_id = c.status_id
    JOIN   users u          ON u.usr_id    = c.usr_id
    JOIN   complaint_categories cat ON cat.cat_id = c.cat_id
    JOIN   area_master a    ON a.area_id   = c.area_id
    ORDER  BY c.submitted_at DESC
    LIMIT  8
")->fetchAll();

require_once ROOT . '/includes/header.php';
?>

<!-- ── Page header ────────────────────────────────────── -->
<div class="pg-header d-flex align-items-center justify-content-between">
    <div>
        <h1><i class="bi bi-speedometer2 me-2"></i>Admin Dashboard</h1>
        <p>Overview of all complaints &mdash; <?= date('d M Y') ?></p>
    </div>
    <?php if ($reopenPending > 0): ?>
    <a href="#" class="btn btn-danger btn-sm">
        <i class="bi bi-arrow-repeat me-1"></i>
        <?= $reopenPending ?> Reopen Approval<?= $reopenPending > 1 ? 's' : '' ?> Pending
    </a>
    <?php endif; ?>
</div>

<!-- ── Stat cards ─────────────────────────────────────── -->
<div class="row g-3 mb-4">

    <div class="col-6 col-md-3">
        <div class="stat-card stat-card--blue">
            <div class="stat-card__icon"><i class="bi bi-collection"></i></div>
            <div>
                <div class="stat-card__val"><?= (int)$stats['total'] ?></div>
                <div class="stat-card__lbl">Total Complaints</div>
            </div>
        </div>
    </div>

    <div class="col-6 col-md-3">
        <div class="stat-card stat-card--amber">
            <div class="stat-card__icon"><i class="bi bi-hourglass-split"></i></div>
            <div>
                <div class="stat-card__val"><?= (int)$stats['in_progress'] ?></div>
                <div class="stat-card__lbl">In Progress</div>
            </div>
        </div>
    </div>

    <div class="col-6 col-md-3">
        <div class="stat-card stat-card--green">
            <div class="stat-card__icon"><i class="bi bi-check-circle"></i></div>
            <div>
                <div class="stat-card__val"><?= (int)$stats['resolved'] ?></div>
                <div class="stat-card__lbl">Resolved</div>
            </div>
        </div>
    </div>

    <div class="col-6 col-md-3">
        <div class="stat-card stat-card--red">
            <div class="stat-card__icon"><i class="bi bi-exclamation-octagon"></i></div>
            <div>
                <div class="stat-card__val"><?= (int)$stats['escalated'] ?></div>
                <div class="stat-card__lbl">Escalated</div>
            </div>
        </div>
    </div>

</div>

<!-- ── SLA breach alert banner ────────────────────────── -->
<?php if ((int)$stats['sla_breached'] > 0): ?>
<div class="alert alert-danger d-flex align-items-center mb-4" role="alert">
    <i class="bi bi-alarm-fill me-2 fs-5"></i>
    <div>
        <strong><?= (int)$stats['sla_breached'] ?> complaint(s)</strong>
        have breached the <?= SLA_RESOLUTION_HRS ?>-hour resolution SLA
        and are not yet resolved.
        <a href="#" class="alert-link ms-1">View all →</a>
    </div>
</div>
<?php endif; ?>

<!-- ── Recent complaints table ────────────────────────── -->
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-list-ul me-1"></i> Recent Complaints</span>
        <a href="#" class="btn btn-sm btn-outline-primary">View All</a>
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
                    <th>SLA</th>
                    <th>Submitted</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($recent)): ?>
                <tr>
                    <td colspan="8" class="text-center text-muted py-4">
                        No complaints yet.
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($recent as $row):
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
                            <?= date('d M Y', strtotime($row['submitted_at'])) ?>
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
