<?php
/**
 * complaints/all_complaints.php — Admin full complaint list
 * Role: Admin only.
 *
 * Features:
 *   - Search by code or title
 *   - Filter by status, priority, category, escalated
 *   - Pagination (15 per page)
 *   - SLA breach highlight
 *   - Quick action links to assign + update status
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';

guardAuth();
guardRole([ROLE_ADMIN]);

// ── Filter + search inputs ────────────────────────────────
$search      = trim($_GET['q']        ?? '');
$fltStatus   = trim($_GET['status']   ?? '');
$fltPriority = trim($_GET['priority'] ?? '');
$fltCat      = isset($_GET['cat']) && is_numeric($_GET['cat']) ? (int)$_GET['cat'] : 0;
$fltEsc      = isset($_GET['esc'])    && $_GET['esc'] === '1' ? 1 : null;

$perPage = 15;
$page    = isset($_GET['page']) && is_numeric($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$offset  = ($page - 1) * $perPage;

// ── Build WHERE clause dynamically ───────────────────────
$where  = ['1=1'];
$params = [];

if ($search !== '') {
    $where[]  = '(c.cmplt_code LIKE ? OR c.title LIKE ?)';
    $params[] = '%' . $search . '%';
    $params[] = '%' . $search . '%';
}
if ($fltStatus !== '') {
    $where[]  = 's.status_slug = ?';
    $params[] = $fltStatus;
}
if ($fltPriority !== '') {
    $where[]  = 'c.priority = ?';
    $params[] = $fltPriority;
}
if ($fltCat) {
    $where[]  = 'c.cat_id = ?';
    $params[] = $fltCat;
}
if ($fltEsc === 1) {
    $where[] = 'c.is_escalated = 1';
}

$whereSQL = implode(' AND ', $where);

// ── Count ─────────────────────────────────────────────────
$cntStmt = $pdo->prepare("
    SELECT COUNT(*)
    FROM   complaints c
    JOIN   status_master s ON s.status_id = c.status_id
    WHERE  {$whereSQL}
");
$cntStmt->execute($params);
$totalRows  = (int)$cntStmt->fetchColumn();
$totalPages = (int)ceil($totalRows / $perPage);

// ── Data query ────────────────────────────────────────────
$dataParams   = array_merge($params, [$perPage, $offset]);
$complaints   = $pdo->prepare("
    SELECT c.cmplt_id, c.cmplt_code, c.title, c.priority,
           c.submitted_at, c.is_escalated, c.is_duplicate,
           c.reopen_requested, c.reopen_approved,
           c.SLA_resolve_dl,
           s.status_name, s.status_slug,
           cat.cat_name    AS category,
           ar.area_name    AS spot,
           par.area_name   AS building,
           u.full_name     AS complainant,
           asgn.full_name  AS assigned_to
    FROM   complaints c
    JOIN   status_master s          ON s.status_id  = c.status_id
    JOIN   complaint_categories cat ON cat.cat_id   = c.cat_id
    JOIN   area_master ar           ON ar.area_id   = c.area_id
    LEFT JOIN area_master par       ON par.area_id  = ar.parent_id
    JOIN   users u                  ON u.usr_id     = c.usr_id
    LEFT JOIN (
        SELECT a.cmplt_id, usr.full_name
        FROM   assignments a
        JOIN   users usr ON usr.usr_id = a.staff_id
        WHERE  a.is_active = 1
    ) asgn ON asgn.cmplt_id = c.cmplt_id
    WHERE  {$whereSQL}
    ORDER  BY c.is_escalated DESC,
              CASE WHEN c.SLA_resolve_dl < NOW()
                        AND c.status_id NOT IN (?, ?)
                   THEN 0 ELSE 1 END ASC,
              c.submitted_at DESC
    LIMIT  ? OFFSET ?
");
// Add ST_CLOSED, ST_RESOLVED for ORDER BY SLA check
$dataParams = array_merge($params, [ST_CLOSED, ST_RESOLVED, $perPage, $offset]);
$complaints->execute($dataParams);
$rows = $complaints->fetchAll();

// ── Reference data for filter dropdowns ──────────────────
$statuses   = $pdo->query(
    "SELECT status_name, status_slug FROM status_master ORDER BY status_id"
)->fetchAll();

$categories = $pdo->query(
    "SELECT cat_id, cat_name FROM complaint_categories WHERE is_active = 1 ORDER BY cat_name"
)->fetchAll();

// ── Summary counts (top stat strip) ──────────────────────
$summary = $pdo->query("
    SELECT
        COUNT(*)                                          AS total,
        SUM(status_id = " . ST_SUBMITTED . ")            AS unverified,
        SUM(is_escalated = 1)                            AS escalated,
        SUM(reopen_requested = 1 AND reopen_approved = 0) AS reopen_pending,
        SUM(
            SLA_resolve_dl IS NOT NULL
            AND SLA_resolve_dl < NOW()
            AND status_id NOT IN (" . ST_CLOSED . "," . ST_RESOLVED . ")
        )                                                AS sla_breached
    FROM complaints
")->fetch();

$pageTitle = 'All Complaints';
$activeNav = 'complaints';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header d-flex align-items-center justify-content-between">
    <div>
        <h1><i class="bi bi-exclamation-circle me-2"></i>All Complaints</h1>
        <p>Full complaint registry — search, filter, and take action</p>
    </div>
</div>

<!-- ── Quick stat strip ───────────────────────────────── -->
<div class="row g-2 mb-3">
    <?php
    $qStats = [
        ['total',         'Total',           'primary', ''],
        ['unverified',    'Pending Verify',   'info',    'status=submitted'],
        ['escalated',     'Escalated',        'danger',  'esc=1'],
        ['reopen_pending','Reopen Pending',   'warning', 'status=reopened'],
        ['sla_breached',  'SLA Breached',     'dark',    ''],
    ];
    foreach ($qStats as [$key, $label, $color, $link]):
    ?>
    <div class="col">
        <a class="card text-center py-2 text-decoration-none d-block
                  <?= $link ? 'hover-shadow' : '' ?>"
           href="<?= $link ? '?' . $link : '#' ?>">
            <div class="fw-bold fs-5 text-<?= $color ?>">
                <?= (int)$summary[$key] ?>
            </div>
            <div class="text-muted small"><?= $label ?></div>
        </a>
    </div>
    <?php endforeach; ?>
</div>

<!-- ── Search + filter bar ───────────────────────────── -->
<div class="card mb-3">
    <div class="card-body py-2">
        <form method="GET" action="" id="filterFrm"
              class="row g-2 align-items-end">

            <div class="col-sm-3">
                <label class="form-label mb-1 small fw-semibold">Search</label>
                <input type="text" name="q" class="form-control form-control-sm"
                       placeholder="Code or title…"
                       value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>">
            </div>

            <div class="col-sm-2">
                <label class="form-label mb-1 small fw-semibold">Status</label>
                <select name="status" class="form-select form-select-sm">
                    <option value="">All</option>
                    <?php foreach ($statuses as $st): ?>
                    <option value="<?= htmlspecialchars($st['status_slug'], ENT_QUOTES, 'UTF-8') ?>"
                        <?= $fltStatus === $st['status_slug'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($st['status_name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-sm-2">
                <label class="form-label mb-1 small fw-semibold">Priority</label>
                <select name="priority" class="form-select form-select-sm">
                    <option value="">All</option>
                    <?php foreach (['low','medium','high','critical'] as $p): ?>
                    <option value="<?= $p ?>"
                        <?= $fltPriority === $p ? 'selected' : '' ?>>
                        <?= ucfirst($p) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-sm-2">
                <label class="form-label mb-1 small fw-semibold">Category</label>
                <select name="cat" class="form-select form-select-sm">
                    <option value="">All</option>
                    <?php foreach ($categories as $cat): ?>
                    <option value="<?= $cat['cat_id'] ?>"
                        <?= $fltCat === (int)$cat['cat_id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($cat['cat_name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="col-sm-1">
                <div class="form-check mt-4">
                    <input class="form-check-input" type="checkbox"
                           name="esc" value="1" id="chkEsc"
                           <?= $fltEsc === 1 ? 'checked' : '' ?>>
                    <label class="form-check-label small" for="chkEsc">
                        Escalated
                    </label>
                </div>
            </div>

            <div class="col-sm-2 d-flex gap-1">
                <button type="submit" class="btn btn-sm btn-primary">
                    <i class="bi bi-search"></i> Filter
                </button>
                <a href="?" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-x"></i> Clear
                </a>
            </div>

        </form>
    </div>
</div>

<!-- ── Complaints table ───────────────────────────────── -->
<div class="card">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span>
            <i class="bi bi-table me-1"></i> Results
            <span class="badge bg-secondary ms-1"><?= $totalRows ?></span>
        </span>
        <small class="text-muted">
            Sorted: Escalated first → SLA breached → newest
        </small>
    </div>
    <div class="card-body p-0">
    <div class="table-responsive">
    <table class="table table-hover tbl-main mb-0">
        <thead>
            <tr>
                <th>Code</th>
                <th>Title</th>
                <th>Category</th>
                <th>Location</th>
                <th>Filed by</th>
                <th>Assigned to</th>
                <th>Priority</th>
                <th>Status</th>
                <th>SLA</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($rows)): ?>
            <tr>
                <td colspan="10" class="text-center text-muted py-5">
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
            <tr class="<?= $slaBreached ? 'sla-breach' : '' ?>">
                <td style="white-space:nowrap">
                    <a href="<?= BASE_URL ?>complaints/view.php?code=<?= urlencode($row['cmplt_code']) ?>"
                       class="fw-semibold text-decoration-none small">
                        <?= htmlspecialchars($row['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
                    </a>
                    <?php if ($row['is_escalated']): ?>
                    <span class="sla-badge d-block mt-1">ESC</span>
                    <?php endif; ?>
                    <?php if ($row['is_duplicate']): ?>
                    <span class="badge bg-warning text-dark d-block mt-1"
                          style="font-size:.6rem">DUP</span>
                    <?php endif; ?>
                    <?php if ($row['reopen_requested'] && !$row['reopen_approved']): ?>
                    <span class="badge bg-warning text-dark d-block mt-1"
                          style="font-size:.6rem">REOPEN?</span>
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
                <td class="small">
                    <?= htmlspecialchars($row['complainant'], ENT_QUOTES, 'UTF-8') ?>
                </td>
                <td class="small">
                    <?php if ($row['assigned_to']): ?>
                        <?= htmlspecialchars($row['assigned_to'], ENT_QUOTES, 'UTF-8') ?>
                    <?php else: ?>
                        <span class="text-muted">—</span>
                    <?php endif; ?>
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
                <td style="white-space:nowrap">
                    <a href="<?= BASE_URL ?>complaints/view.php?code=<?= urlencode($row['cmplt_code']) ?>"
                       class="btn btn-sm btn-outline-secondary me-1"
                       title="View">
                        <i class="bi bi-eye"></i>
                    </a>
                    <a href="<?= BASE_URL ?>complaints/assign.php?id=<?= $row['cmplt_id'] ?>"
                       class="btn btn-sm btn-outline-primary me-1"
                       title="Assign">
                        <i class="bi bi-person-plus"></i>
                    </a>
                    <a href="<?= BASE_URL ?>complaints/update_status.php?id=<?= $row['cmplt_id'] ?>"
                       class="btn btn-sm btn-outline-success"
                       title="Update Status">
                        <i class="bi bi-arrow-right-circle"></i>
                    </a>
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
            Page <?= $page ?> of <?= $totalPages ?>
            &nbsp;|&nbsp; <?= $totalRows ?> total
        </small>
        <nav>
            <ul class="pagination pagination-sm mb-0">
                <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
                    <a class="page-link"
                       href="?<?= http_build_query(array_merge($_GET, ['page' => $page - 1])) ?>">
                        &laquo;
                    </a>
                </li>
                <?php for ($p = max(1,$page-2); $p <= min($totalPages,$page+2); $p++): ?>
                <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                    <a class="page-link"
                       href="?<?= http_build_query(array_merge($_GET, ['page' => $p])) ?>">
                        <?= $p ?>
                    </a>
                </li>
                <?php endfor; ?>
                <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
                    <a class="page-link"
                       href="?<?= http_build_query(array_merge($_GET, ['page' => $page + 1])) ?>">
                        &raquo;
                    </a>
                </li>
            </ul>
        </nav>
    </div>
    <?php endif; ?>
</div>

<?php require_once ROOT . '/includes/footer.php'; ?>
