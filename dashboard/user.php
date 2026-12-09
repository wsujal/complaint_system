<?php
/**
 * user.php — Complainant dashboard
 * Shows the user's own complaints + quick status summary.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';

guardAuth();
guardRole([ROLE_USER]);

$pageTitle = 'My Dashboard';
$activeNav = 'dashboard';
$usrId     = $_SESSION['usr_id'];

// ── Stats for this user ───────────────────────────────────
$stats = $pdo->prepare("
    SELECT
        COUNT(*)                            AS total,
        SUM(status_id = :submitted)         AS pending,
        SUM(status_id IN (:assigned,:inprog)) AS in_progress,
        SUM(status_id = :resolved)          AS resolved,
        SUM(status_id = :closed)            AS closed
    FROM complaints
    WHERE usr_id = :uid
");
$stats->execute([
    ':submitted' => ST_SUBMITTED,
    ':assigned'  => ST_ASSIGNED,
    ':inprog'    => ST_INPROGRESS,
    ':resolved'  => ST_RESOLVED,
    ':closed'    => ST_CLOSED,
    ':uid'       => $usrId,
]);
$stats = $stats->fetch();

// ── User's recent complaints ──────────────────────────────
$recent = $pdo->prepare("
    SELECT c.cmplt_id, c.cmplt_code, c.title, c.priority,
           c.submitted_at, c.is_escalated,
           c.reopen_requested, c.reopen_approved,
           s.status_name, s.status_slug,
           cat.cat_name  AS category,
           ar.area_name  AS spot
    FROM   complaints c
    JOIN   status_master s      ON s.status_id = c.status_id
    JOIN   complaint_categories cat ON cat.cat_id = c.cat_id
    JOIN   area_master ar       ON ar.area_id  = c.area_id
    WHERE  c.usr_id = :uid
    ORDER  BY c.submitted_at DESC
    LIMIT  8
");
$recent->execute([':uid' => $usrId]);
$myComplaints = $recent->fetchAll();

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header d-flex align-items-center justify-content-between">
    <div>
        <h1><i class="bi bi-house-gear me-2"></i>My Dashboard</h1>
        <p>Track your complaints &mdash; <?= date('d M Y') ?></p>
    </div>
    <a href="#" class="btn btn-primary">
        <i class="bi bi-plus-circle me-1"></i> New Complaint
    </a>
</div>

<!-- ── Stat cards ─────────────────────────────────────── -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="stat-card stat-card--blue">
            <div class="stat-card__icon"><i class="bi bi-collection"></i></div>
            <div>
                <div class="stat-card__val"><?= (int)$stats['total'] ?></div>
                <div class="stat-card__lbl">My Complaints</div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="stat-card stat-card--amber">
            <div class="stat-card__icon"><i class="bi bi-hourglass"></i></div>
            <div>
                <div class="stat-card__val"><?= (int)$stats['pending'] ?></div>
                <div class="stat-card__lbl">Awaiting Review</div>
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
            <div class="stat-card__icon"><i class="bi bi-archive"></i></div>
            <div>
                <div class="stat-card__val"><?= (int)$stats['closed'] ?></div>
                <div class="stat-card__lbl">Closed</div>
            </div>
        </div>
    </div>
</div>

<!-- ── My complaints table ────────────────────────────── -->
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span><i class="bi bi-clock-history me-1"></i> My Recent Complaints</span>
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
                    <th>Submitted</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($myComplaints)): ?>
                <tr>
                    <td colspan="8" class="text-center text-muted py-4">
                        <i class="bi bi-inbox fs-4 d-block mb-1"></i>
                        You have not filed any complaints yet.
                        <a href="#">File your first complaint →</a>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($myComplaints as $row): ?>
                <tr>
                    <td>
                        <a href="#" class="fw-semibold text-decoration-none">
                            <?= htmlspecialchars($row['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
                        </a>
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
                        <?php
                        // Even-U special rule: show reopen request status
                        if ($row['reopen_requested'] && !$row['reopen_approved']): ?>
                        <br><small class="text-warning fw-semibold">
                            <i class="bi bi-hourglass-split"></i> Reopen pending approval
                        </small>
                        <?php endif; ?>
                    </td>
                    <td>
                        <small class="text-muted">
                            <?= date('d M Y', strtotime($row['submitted_at'])) ?>
                        </small>
                    </td>
                    <td>
                        <a href="#"
                           class="btn btn-sm btn-outline-secondary"
                           title="Track complaint">
                            <i class="bi bi-search"></i>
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
