<?php
/**
 * complaints/my_complaints.php — Complainant's complaint list
 * Role: User only.
 * Shows all complaints filed by the logged-in user with
 * filtering by status and pagination.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';

guardAuth();
guardRole([ROLE_USER]);

$usrId = $_SESSION['usr_id'];

// ── Pagination + filter ───────────────────────────────────
$perPage    = 10;
$page       = isset($_GET['page']) && is_numeric($_GET['page'])
              ? max(1, (int)$_GET['page']) : 1;
$offset     = ($page - 1) * $perPage;

$filterStatus = isset($_GET['status']) && $_GET['status'] !== ''
                ? trim($_GET['status']) : '';

// ── Count query (for pagination) ──────────────────────────
$countSql = "
    SELECT COUNT(*) FROM complaints c
    JOIN   status_master s ON s.status_id = c.status_id
    WHERE  c.usr_id = ?
";
$countParams = [$usrId];

if ($filterStatus !== '') {
    $countSql   .= " AND s.status_slug = ?";
    $countParams[] = $filterStatus;
}

$totalRows  = (int)$pdo->prepare($countSql) && false ?: (function() use ($pdo, $countSql, $countParams) {
    $s = $pdo->prepare($countSql);
    $s->execute($countParams);
    return (int)$s->fetchColumn();
})();
$totalPages = (int)ceil($totalRows / $perPage);

// ── Main query ────────────────────────────────────────────
$sql = "
    SELECT c.cmplt_id, c.cmplt_code, c.title, c.priority,
           c.submitted_at, c.closed_at, c.is_escalated,
           c.is_duplicate, c.reopen_requested, c.reopen_approved,
           c.SLA_resolve_dl,
           s.status_name, s.status_slug,
           cat.cat_name   AS category,
           ar.area_name   AS spot,
           par.area_name  AS building,
           gp.area_name   AS campus
    FROM   complaints c
    JOIN   status_master s        ON s.status_id  = c.status_id
    JOIN   complaint_categories cat ON cat.cat_id = c.cat_id
    JOIN   area_master ar         ON ar.area_id   = c.area_id
    LEFT JOIN area_master par     ON par.area_id  = ar.parent_id
    LEFT JOIN area_master gp      ON gp.area_id   = par.parent_id
    WHERE  c.usr_id = ?
";
$params = [$usrId];

if ($filterStatus !== '') {
    $sql    .= " AND s.status_slug = ?";
    $params[] = $filterStatus;
}

$sql .= " ORDER BY c.submitted_at DESC LIMIT ? OFFSET ?";
$params[] = $perPage;
$params[] = $offset;

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$complaints = $stmt->fetchAll();

// ── Summary stats for user ────────────────────────────────
$summary = $pdo->prepare("
    SELECT
        COUNT(*)                                    AS total,
        SUM(status_id = :sub)                       AS submitted,
        SUM(status_id IN (:asgn, :inp))             AS active,
        SUM(status_id = :res)                       AS resolved,
        SUM(status_id = :cls)                       AS closed,
        SUM(status_id = :esc)                       AS escalated
    FROM complaints
    WHERE usr_id = :uid
");
$summary->execute([
    ':sub'  => ST_SUBMITTED,
    ':asgn' => ST_ASSIGNED,
    ':inp'  => ST_INPROGRESS,
    ':res'  => ST_RESOLVED,
    ':cls'  => ST_CLOSED,
    ':esc'  => ST_ESCALATED,
    ':uid'  => $usrId,
]);
$stats = $summary->fetch();

// ── Status list for filter dropdown ──────────────────────
$statuses = $pdo->query("
    SELECT status_name, status_slug FROM status_master ORDER BY status_id
")->fetchAll();

$pageTitle = 'My Complaints';
$activeNav = 'my_complaints';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header d-flex align-items-center justify-content-between">
    <div>
        <h1><i class="bi bi-clock-history me-2"></i>My Complaints</h1>
        <p>All complaints filed by you</p>
    </div>
    <a href="<?= BASE_URL ?>complaints/register.php" class="btn btn-primary">
        <i class="bi bi-plus-circle me-1"></i> New Complaint
    </a>
</div>

<!-- ── Summary strip ──────────────────────────────────── -->
<div class="row g-2 mb-3">
    <?php
    $strips = [
        ['total',    'Total',     'primary',   ''],
        ['submitted','Pending',   'info',      ST_SUBMITTED],
        ['active',   'Active',    'warning',   ''],
        ['resolved', 'Resolved',  'success',   ST_RESOLVED],
        ['escalated','Escalated', 'danger',    ST_ESCALATED],
    ];
    foreach ($strips as [$key, $label, $color, $stId]):
    ?>
    <div class="col">
        <div class="card text-center py-2">
            <div class="fw-bold fs-5 text-<?= $color ?>">
                <?= (int)$stats[$key] ?>
            </div>
            <div class="text-muted small"><?= $label ?></div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<!-- ── Filter bar ─────────────────────────────────────── -->
<div class="card mb-3">
    <div class="card-body py-2">
        <form method="GET" action="" class="d-flex align-items-center gap-2 flex-wrap">
            <label class="form-label mb-0 me-1 small fw-semibold">
                Filter by Status:
            </label>
            <select name="status" class="form-select form-select-sm" style="width:auto">
                <option value="">All Statuses</option>
                <?php foreach ($statuses as $st): ?>
                <option value="<?= htmlspecialchars($st['status_slug'], ENT_QUOTES, 'UTF-8') ?>"
                    <?= $filterStatus === $st['status_slug'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($st['status_name'], ENT_QUOTES, 'UTF-8') ?>
                </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-sm btn-outline-primary">Apply</button>
            <?php if ($filterStatus): ?>
            <a href="?" class="btn btn-sm btn-outline-secondary">Clear</a>
            <?php endif; ?>
            <span class="text-muted small ms-auto">
                <?= $totalRows ?> complaint(s) found
            </span>
        </form>
    </div>
</div>

<!-- ── Complaints table ───────────────────────────────── -->
<div class="card">
    <div class="card-body p-0">
        <div class="table-responsive">
        <table class="table table-hover tbl-main mb-0">
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Title</th>
                    <th>Category</th>
                    <th>Location</th>
                    <th>Priority</th>
                    <th>Status</th>
                    <th>SLA</th>
                    <th>Filed</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($complaints)): ?>
                <tr>
                    <td colspan="9" class="text-center text-muted py-5">
                        <i class="bi bi-inbox fs-3 d-block mb-2"></i>
                        <?= $filterStatus ? 'No complaints match this filter.' : 'You have not filed any complaints yet.' ?>
                        <?php if (!$filterStatus): ?>
                        <a href="<?= BASE_URL ?>complaints/register.php" class="d-block mt-1">
                            File your first complaint →
                        </a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($complaints as $row):
                    $slaBreached = $row['SLA_resolve_dl']
                        && strtotime($row['SLA_resolve_dl']) < time()
                        && !in_array($row['status_slug'], ['closed', 'resolved']);
                    $location = implode(' › ', array_filter([
                        $row['campus'], $row['building'], $row['spot']
                    ]));
                ?>
                <tr class="<?= $slaBreached ? 'sla-breach' : '' ?>">
                    <td>
                        <a href="<?= BASE_URL ?>complaints/view.php?code=<?= urlencode($row['cmplt_code']) ?>"
                           class="fw-semibold text-decoration-none">
                            <?= htmlspecialchars($row['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
                        </a>
                        <?php if ($row['is_duplicate']): ?>
                        <span class="badge bg-warning text-dark ms-1"
                              title="Possible duplicate" style="font-size:.65rem">DUP</span>
                        <?php endif; ?>
                        <?php if ($row['is_escalated']): ?>
                        <span class="sla-badge ms-1">ESC</span>
                        <?php endif; ?>
                    </td>
                    <td class="fw-semibold" style="max-width:200px">
                        <span class="d-inline-block text-truncate" style="max-width:190px"
                              title="<?= htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </td>
                    <td class="small text-muted">
                        <?= htmlspecialchars($row['category'], ENT_QUOTES, 'UTF-8') ?>
                    </td>
                    <td class="small text-muted" style="max-width:160px">
                        <span class="d-inline-block text-truncate" style="max-width:150px"
                              title="<?= htmlspecialchars($location, ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($location, ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </td>
                    <td>
                        <span class="badge pri-<?= $row['priority'] ?>">
                            <?= ucfirst($row['priority']) ?>
                        </span>
                    </td>
                    <td>
                        <span class="badge badge-<?= str_replace('_', '', $row['status_slug']) ?>">
                            <?= htmlspecialchars($row['status_name'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                        <?php if ($row['reopen_requested'] && !$row['reopen_approved']): ?>
                        <br><small class="text-warning">
                            <i class="bi bi-hourglass-split"></i> Reopen pending
                        </small>
                        <?php endif; ?>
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
                    <td class="small text-muted">
                        <?= date('d M Y', strtotime($row['submitted_at'])) ?>
                    </td>
                    <td>
                        <a href="<?= BASE_URL ?>complaints/view.php?code=<?= urlencode($row['cmplt_code']) ?>"
                           class="btn btn-sm btn-outline-primary"
                           title="View details">
                            <i class="bi bi-eye"></i>
                        </a>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>

    <!-- ── Pagination ─────────────────────────────────── -->
    <?php if ($totalPages > 1): ?>
    <div class="card-footer d-flex justify-content-between align-items-center">
        <small class="text-muted">
            Page <?= $page ?> of <?= $totalPages ?>
            &nbsp;|&nbsp; <?= $totalRows ?> total
        </small>
        <nav>
            <ul class="pagination pagination-sm mb-0">
                <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                    <a class="page-link"
                       href="?page=<?= $page - 1 ?>&status=<?= urlencode($filterStatus) ?>">
                        &laquo;
                    </a>
                </li>
                <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                    <a class="page-link"
                       href="?page=<?= $p ?>&status=<?= urlencode($filterStatus) ?>">
                        <?= $p ?>
                    </a>
                </li>
                <?php endfor; ?>
                <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                    <a class="page-link"
                       href="?page=<?= $page + 1 ?>&status=<?= urlencode($filterStatus) ?>">
                        &raquo;
                    </a>
                </li>
            </ul>
        </nav>
    </div>
    <?php endif; ?>
</div>

<?php require_once ROOT . '/includes/footer.php'; ?>
