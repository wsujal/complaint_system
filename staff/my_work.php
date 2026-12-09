<?php
/**
 * staff/my_work.php — Staff full assigned complaint list
 * Role: Staff only.
 *
 * Full paginated list of all complaints ever assigned to this
 * staff member (active + historical). Filter by status.
 * Escalated and SLA-breached complaints sorted to top.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__, 1));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';

guardAuth();
guardRole([ROLE_STAFF]);

$staffId = $_SESSION['usr_id'];

// ── Filters ───────────────────────────────────────────────
$fltStatus = trim($_GET['status'] ?? '');
$fltActive = isset($_GET['active']) && $_GET['active'] === '1' ? 1 : null;

$perPage = 12;
$page    = isset($_GET['page']) && is_numeric($_GET['page']) ? max(1,(int)$_GET['page']) : 1;
$offset  = ($page - 1) * $perPage;

// ── WHERE builder ─────────────────────────────────────────
$where  = ['a.staff_id = ?'];
$params = [$staffId];

if ($fltStatus !== '') {
    $where[]  = 's.status_slug = ?';
    $params[] = $fltStatus;
}
if ($fltActive === 1) {
    $where[] = 'a.is_active = 1';
}

$whereSQL = implode(' AND ', $where);

// ── Count ─────────────────────────────────────────────────
$cntStmt = $pdo->prepare("
    SELECT COUNT(DISTINCT c.cmplt_id)
    FROM   assignments a
    JOIN   complaints c    ON c.cmplt_id  = a.cmplt_id
    JOIN   status_master s ON s.status_id = c.status_id
    WHERE  {$whereSQL}
");
$cntStmt->execute($params);
$totalRows  = (int)$cntStmt->fetchColumn();
$totalPages = (int)ceil($totalRows / $perPage);

// ── Data ──────────────────────────────────────────────────
$dataParams = array_merge($params, [ST_CLOSED, ST_RESOLVED, $perPage, $offset]);
$stmt = $pdo->prepare("
    SELECT c.cmplt_id, c.cmplt_code, c.title, c.priority,
           c.submitted_at, c.is_escalated, c.SLA_resolve_dl,
           s.status_name, s.status_slug,
           cat.cat_name  AS category,
           ar.area_name  AS spot,
           par.area_name AS building,
           u.full_name   AS complainant,
           a.assigned_at, a.is_active AS assign_active,
           a.note        AS assign_note
    FROM   assignments a
    JOIN   complaints c           ON c.cmplt_id  = a.cmplt_id
    JOIN   status_master s        ON s.status_id = c.status_id
    JOIN   complaint_categories cat ON cat.cat_id = c.cat_id
    JOIN   area_master ar         ON ar.area_id  = c.area_id
    LEFT JOIN area_master par     ON par.area_id = ar.parent_id
    JOIN   users u                ON u.usr_id    = c.usr_id
    WHERE  {$whereSQL}
    ORDER  BY c.is_escalated DESC,
              CASE WHEN c.SLA_resolve_dl < NOW()
                        AND c.status_id NOT IN (?, ?)
                   THEN 0 ELSE 1 END ASC,
              a.assigned_at DESC
    LIMIT ? OFFSET ?
");
$stmt->execute($dataParams);
$rows = $stmt->fetchAll();

// ── Summary for this staff member ────────────────────────
$smry = $pdo->prepare("
    SELECT
        COUNT(DISTINCT c.cmplt_id)                            AS total,
        SUM(a.is_active = 1)                                  AS currently_active,
        SUM(c.status_id = :inp AND a.is_active = 1)           AS in_progress,
        SUM(c.status_id = :res)                               AS resolved,
        SUM(
            c.SLA_resolve_dl IS NOT NULL
            AND c.SLA_resolve_dl < NOW()
            AND c.status_id NOT IN (:cls, :res2)
            AND a.is_active = 1
        )                                                     AS sla_breached
    FROM assignments a
    JOIN complaints c ON c.cmplt_id = a.cmplt_id
    WHERE a.staff_id = :sid
");
$smry->execute([
    ':inp'  => ST_INPROGRESS,
    ':res'  => ST_RESOLVED,
    ':cls'  => ST_CLOSED,
    ':res2' => ST_RESOLVED,
    ':sid'  => $staffId,
]);
$stats = $smry->fetch();

// Status list for filter
$statuses = $pdo->query(
    "SELECT status_name, status_slug FROM status_master ORDER BY status_id"
)->fetchAll();

$pageTitle = 'My Work';
$activeNav = 'my_complaints';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header d-flex align-items-center justify-content-between">
    <div>
        <h1><i class="bi bi-list-task me-2"></i>My Work</h1>
        <p>All complaints assigned to you — active and historical</p>
    </div>
</div>

<!-- ── Stat strip ─────────────────────────────────────── -->
<div class="row g-2 mb-3">
    <div class="col">
        <div class="card text-center py-2">
            <div class="fw-bold fs-5 text-primary"><?= (int)$stats['total'] ?></div>
            <div class="text-muted small">Total Assigned</div>
        </div>
    </div>
    <div class="col">
        <div class="card text-center py-2">
            <div class="fw-bold fs-5 text-warning"><?= (int)$stats['currently_active'] ?></div>
            <div class="text-muted small">Currently Active</div>
        </div>
    </div>
    <div class="col">
        <div class="card text-center py-2">
            <div class="fw-bold fs-5 text-info"><?= (int)$stats['in_progress'] ?></div>
            <div class="text-muted small">In Progress</div>
        </div>
    </div>
    <div class="col">
        <div class="card text-center py-2">
            <div class="fw-bold fs-5 text-success"><?= (int)$stats['resolved'] ?></div>
            <div class="text-muted small">Resolved</div>
        </div>
    </div>
    <div class="col">
        <div class="card text-center py-2">
            <div class="fw-bold fs-5 text-danger"><?= (int)$stats['sla_breached'] ?></div>
            <div class="text-muted small">SLA Breached</div>
        </div>
    </div>
</div>

<!-- ── Filter bar ─────────────────────────────────────── -->
<div class="card mb-3">
    <div class="card-body py-2">
        <form method="GET" action=""
              class="d-flex align-items-center gap-2 flex-wrap">
            <label class="form-label mb-0 small fw-semibold">Status:</label>
            <select name="status" class="form-select form-select-sm" style="width:auto">
                <option value="">All Statuses</option>
                <?php foreach ($statuses as $st): ?>
                <option value="<?= htmlspecialchars($st['status_slug'], ENT_QUOTES, 'UTF-8') ?>"
                    <?= $fltStatus === $st['status_slug'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($st['status_name'], ENT_QUOTES, 'UTF-8') ?>
                </option>
                <?php endforeach; ?>
            </select>

            <div class="form-check mb-0">
                <input class="form-check-input" type="checkbox"
                       name="active" value="1" id="chkActive"
                       <?= $fltActive === 1 ? 'checked' : '' ?>>
                <label class="form-check-label small" for="chkActive">
                    Active only
                </label>
            </div>

            <button type="submit" class="btn btn-sm btn-primary">
                <i class="bi bi-funnel"></i> Filter
            </button>
            <a href="?" class="btn btn-sm btn-outline-secondary">Clear</a>
            <span class="ms-auto text-muted small"><?= $totalRows ?> record(s)</span>
        </form>
    </div>
</div>

<!-- ── Work table ─────────────────────────────────────── -->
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
                <th>SLA Deadline</th>
                <th>Assigned</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($rows)): ?>
            <tr>
                <td colspan="9" class="text-center text-muted py-5">
                    <i class="bi bi-inbox fs-3 d-block mb-2"></i>
                    No complaints match your filters.
                </td>
            </tr>
        <?php else: ?>
            <?php foreach ($rows as $row):
                $slaBreached = $row['SLA_resolve_dl']
                    && strtotime($row['SLA_resolve_dl']) < time()
                    && !in_array($row['status_slug'], ['closed','resolved']);
                $location = implode(' › ', array_filter([
                    $row['building'], $row['spot']
                ]));
            ?>
            <tr class="<?= $slaBreached ? 'sla-breach' : '' ?>
                       <?= !$row['assign_active'] ? 'opacity-50' : '' ?>">
                <td style="white-space:nowrap">
                    <a href="<?= BASE_URL ?>complaints/view.php?code=<?= urlencode($row['cmplt_code']) ?>"
                       class="fw-semibold text-decoration-none small">
                        <?= htmlspecialchars($row['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
                    </a>
                    <?php if ($row['is_escalated']): ?>
                    <span class="sla-badge d-block mt-1">ESC</span>
                    <?php endif; ?>
                    <?php if (!$row['assign_active']): ?>
                    <span class="badge bg-secondary d-block mt-1"
                          style="font-size:.6rem">REASSIGNED</span>
                    <?php endif; ?>
                </td>
                <td style="max-width:180px">
                    <span class="d-inline-block text-truncate fw-semibold"
                          style="max-width:170px"
                          title="<?= htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </td>
                <td class="small text-muted">
                    <?= htmlspecialchars($row['category'], ENT_QUOTES, 'UTF-8') ?>
                </td>
                <td class="small text-muted" style="max-width:130px">
                    <span class="d-inline-block text-truncate"
                          style="max-width:120px"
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
                    <span class="badge badge-<?= str_replace('_','',$row['status_slug']) ?>">
                        <?= htmlspecialchars($row['status_name'], ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </td>
                <td style="white-space:nowrap">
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
                    <?= date('d M Y', strtotime($row['assigned_at'])) ?>
                </td>
                <td>
                    <a href="<?= BASE_URL ?>complaints/view.php?code=<?= urlencode($row['cmplt_code']) ?>"
                       class="btn btn-sm btn-outline-secondary me-1"
                       title="View">
                        <i class="bi bi-eye"></i>
                    </a>
                    <?php if ($row['assign_active']): ?>
                    <a href="<?= BASE_URL ?>complaints/update_status.php?id=<?= $row['cmplt_id'] ?>"
                       class="btn btn-sm btn-outline-success"
                       title="Update Status">
                        <i class="bi bi-arrow-right-circle"></i>
                    </a>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
    </div>

    <!-- Pagination -->
    <?php if ($totalPages > 1): ?>
    <div class="card-footer d-flex justify-content-between align-items-center">
        <small class="text-muted">
            Page <?= $page ?> of <?= $totalPages ?> &nbsp;|&nbsp; <?= $totalRows ?> total
        </small>
        <nav>
            <ul class="pagination pagination-sm mb-0">
                <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                    <a class="page-link"
                       href="?<?= http_build_query(array_merge($_GET,['page'=>$page-1])) ?>">
                        &laquo;
                    </a>
                </li>
                <?php for ($p = max(1,$page-2); $p <= min($totalPages,$page+2); $p++): ?>
                <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                    <a class="page-link"
                       href="?<?= http_build_query(array_merge($_GET,['page'=>$p])) ?>">
                        <?= $p ?>
                    </a>
                </li>
                <?php endfor; ?>
                <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                    <a class="page-link"
                       href="?<?= http_build_query(array_merge($_GET,['page'=>$page+1])) ?>">
                        &raquo;
                    </a>
                </li>
            </ul>
        </nav>
    </div>
    <?php endif; ?>
</div>

<?php require_once ROOT . '/includes/footer.php'; ?>
