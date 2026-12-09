<?php
/**
 * reports/area_trend.php — Area-wise Complaint Trend Report
 * Role: Admin only.
 * Mandatory report R=6 (U=42 configuration).
 *
 * Shows:
 *   1. Summary: total complaints per campus + building + spot
 *   2. Monthly trend: complaint counts grouped by month + campus
 *   3. Filters: date range, campus
 *   4. Status breakdown per area
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';

guardAuth();
guardRole([ROLE_ADMIN]);

// ── Filters ───────────────────────────────────────────────
$dateFrom  = $_GET['from']   ?? date('Y-m-01', strtotime('-5 months'));
$dateTo    = $_GET['to']     ?? date('Y-m-t');
$fltCampus = isset($_GET['campus']) && is_numeric($_GET['campus'])
             ? (int)$_GET['campus'] : 0;

// Basic date sanity
if (!strtotime($dateFrom)) $dateFrom = date('Y-m-01', strtotime('-5 months'));
if (!strtotime($dateTo))   $dateTo   = date('Y-m-t');

// ── 1. Summary: complaints by area (building + spot level) ─
$summaryParams = [$dateFrom, $dateTo];
$campusFilter  = '';
if ($fltCampus) {
    $campusFilter   = 'AND gp.area_id = ?';
    $summaryParams[] = $fltCampus;
}

$summary = $pdo->prepare("
    SELECT
        gp.area_id    AS campus_id,
        gp.area_name  AS campus,
        par.area_id   AS building_id,
        par.area_name AS building,
        ar.area_id    AS spot_id,
        ar.area_name  AS spot,
        COUNT(c.cmplt_id)                                   AS total,
        SUM(c.status_id = " . ST_RESOLVED . "
            OR  c.status_id = " . ST_CLOSED   . ")          AS resolved,
        SUM(c.status_id NOT IN (" . ST_RESOLVED . ","
                                 . ST_CLOSED   . ","
                                 . ST_ESCALATED . "))       AS open,
        SUM(c.is_escalated = 1)                             AS escalated,
        SUM(c.is_duplicate = 1)                             AS duplicates,
        AVG(
            CASE WHEN c.closed_at IS NOT NULL
                 THEN TIMESTAMPDIFF(HOUR, c.submitted_at, c.closed_at)
                 ELSE NULL END
        )                                                   AS avg_resolve_hrs
    FROM   complaints c
    JOIN   area_master ar  ON ar.area_id  = c.area_id
    JOIN   area_master par ON par.area_id = ar.parent_id
    JOIN   area_master gp  ON gp.area_id  = par.parent_id
    WHERE  c.submitted_at BETWEEN ? AND ?
    {$campusFilter}
    GROUP  BY gp.area_id, gp.area_name,
              par.area_id, par.area_name,
              ar.area_id,  ar.area_name
    ORDER  BY gp.area_name, par.area_name, total DESC
");
$summary->execute($summaryParams);
$summaryRows = $summary->fetchAll();

// Build tree: campus → building → spots[]
$tree = [];
foreach ($summaryRows as $row) {
    $cid = $row['campus_id'];
    $bid = $row['building_id'];
    if (!isset($tree[$cid])) {
        $tree[$cid] = [
            'name'      => $row['campus'],
            'buildings' => [],
            'totals'    => ['total'=>0,'resolved'=>0,'open'=>0,'escalated'=>0,'duplicates'=>0],
        ];
    }
    if (!isset($tree[$cid]['buildings'][$bid])) {
        $tree[$cid]['buildings'][$bid] = [
            'name'   => $row['building'],
            'spots'  => [],
            'totals' => ['total'=>0,'resolved'=>0,'open'=>0,'escalated'=>0,'duplicates'=>0],
        ];
    }
    $tree[$cid]['buildings'][$bid]['spots'][] = $row;

    // Roll up to building
    foreach (['total','resolved','open','escalated','duplicates'] as $k) {
        $tree[$cid]['buildings'][$bid]['totals'][$k] += (int)$row[$k];
    }
    // Roll up to campus
    foreach (['total','resolved','open','escalated','duplicates'] as $k) {
        $tree[$cid]['totals'][$k] += (int)$row[$k];
    }
}

// ── 2. Monthly trend ──────────────────────────────────────
$trendParams = [$dateFrom, $dateTo];
$trendFilter = '';
if ($fltCampus) {
    $trendFilter   = 'AND gp.area_id = ?';
    $trendParams[] = $fltCampus;
}

$trend = $pdo->prepare("
    SELECT
        DATE_FORMAT(c.submitted_at, '%Y-%m') AS yr_mon,
        DATE_FORMAT(c.submitted_at, '%b %Y') AS mon_label,
        gp.area_name                         AS campus,
        COUNT(c.cmplt_id)                    AS total,
        SUM(c.status_id IN (" . ST_RESOLVED . "," . ST_CLOSED . ")) AS resolved
    FROM   complaints c
    JOIN   area_master ar  ON ar.area_id  = c.area_id
    JOIN   area_master par ON par.area_id = ar.parent_id
    JOIN   area_master gp  ON gp.area_id  = par.parent_id
    WHERE  c.submitted_at BETWEEN ? AND ?
    {$trendFilter}
    GROUP  BY yr_mon, mon_label, gp.area_id, gp.area_name
    ORDER  BY yr_mon ASC, gp.area_name ASC
");
$trend->execute($trendParams);
$trendRows = $trend->fetchAll();

// Pivot: months (cols) × campus (rows)
$months   = [];
$campuses = [];
$pivot    = [];

foreach ($trendRows as $r) {
    if (!in_array($r['mon_label'], $months, true)) {
        $months[] = $r['mon_label'];
    }
    if (!in_array($r['campus'], $campuses, true)) {
        $campuses[] = $r['campus'];
    }
    $pivot[$r['campus']][$r['mon_label']] = (int)$r['total'];
}

// ── 3. Top spots (most complaints) ───────────────────────
$topParams = [$dateFrom, $dateTo];
if ($fltCampus) $topParams[] = $fltCampus;

$topSpots = $pdo->prepare("
    SELECT
        ar.area_name  AS spot,
        par.area_name AS building,
        gp.area_name  AS campus,
        COUNT(c.cmplt_id) AS total,
        SUM(c.is_escalated = 1) AS escalated
    FROM   complaints c
    JOIN   area_master ar  ON ar.area_id  = c.area_id
    JOIN   area_master par ON par.area_id = ar.parent_id
    JOIN   area_master gp  ON gp.area_id  = par.parent_id
    WHERE  c.submitted_at BETWEEN ? AND ?
    " . ($fltCampus ? 'AND gp.area_id = ?' : '') . "
    GROUP  BY ar.area_id, ar.area_name, par.area_name, gp.area_name
    ORDER  BY total DESC
    LIMIT  10
");
$topSpots->execute($topParams);
$topRows = $topSpots->fetchAll();

// ── Campuses for filter dropdown ──────────────────────────
$campusList = $pdo->query("
    SELECT area_id, area_name FROM area_master
    WHERE  area_lvl = 1 AND is_active = 1
    ORDER  BY area_name
")->fetchAll();

// ── Grand totals ──────────────────────────────────────────
$grand = ['total'=>0,'resolved'=>0,'open'=>0,'escalated'=>0,'duplicates'=>0];
foreach ($summaryRows as $r) {
    foreach ($grand as $k => $_) {
        $grand[$k] += (int)$r[$k];
    }
}

$pageTitle = 'Area-wise Complaint Trend';
$activeNav = 'reports';

require_once ROOT . '/includes/header.php';
?>

<div class="pg-header d-flex align-items-start justify-content-between flex-wrap gap-2">
    <div>
        <h1><i class="bi bi-bar-chart-line me-2"></i>Area-wise Complaint Trend</h1>
        <p>
            Mandatory Report R=6 &mdash; U=42 Configuration &nbsp;|&nbsp;
            <?= date('d M Y', strtotime($dateFrom)) ?>
            &mdash;
            <?= date('d M Y', strtotime($dateTo)) ?>
        </p>
    </div>
    <button onclick="window.print()" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-printer me-1"></i> Print / Export
    </button>
</div>

<!-- ── Filter bar ─────────────────────────────────────── -->
<div class="card mb-3">
    <div class="card-body py-2">
        <form method="GET" action="" class="d-flex gap-2 align-items-end flex-wrap">
            <div>
                <label class="form-label mb-1 small fw-semibold">From</label>
                <input type="date" name="from" class="form-control form-control-sm"
                       value="<?= htmlspecialchars($dateFrom, ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div>
                <label class="form-label mb-1 small fw-semibold">To</label>
                <input type="date" name="to" class="form-control form-control-sm"
                       value="<?= htmlspecialchars($dateTo, ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div>
                <label class="form-label mb-1 small fw-semibold">Campus</label>
                <select name="campus" class="form-select form-select-sm">
                    <option value="">All Campuses</option>
                    <?php foreach ($campusList as $c): ?>
                    <option value="<?= $c['area_id'] ?>"
                        <?= $fltCampus === (int)$c['area_id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($c['area_name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-sm btn-primary">
                <i class="bi bi-funnel"></i> Apply
            </button>
            <a href="?" class="btn btn-sm btn-outline-secondary">Reset</a>
        </form>
    </div>
</div>

<!-- ── Grand total strip ──────────────────────────────── -->
<div class="row g-2 mb-3">
    <?php
    $gStats = [
        ['total',      'Total',      'primary'],
        ['open',       'Open',       'warning'],
        ['resolved',   'Resolved',   'success'],
        ['escalated',  'Escalated',  'danger'],
        ['duplicates', 'Duplicates', 'secondary'],
    ];
    foreach ($gStats as [$k,$lbl,$col]):
    ?>
    <div class="col">
        <div class="card text-center py-2">
            <div class="fw-bold fs-5 text-<?= $col ?>"><?= $grand[$k] ?></div>
            <div class="text-muted small"><?= $lbl ?></div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<!-- ── Monthly trend table ───────────────────────────── -->
<?php if (!empty($months)): ?>
<div class="card mb-3">
    <div class="card-header">
        <i class="bi bi-calendar3 me-1"></i> Monthly Trend by Campus
    </div>
    <div class="card-body p-0">
    <div class="table-responsive">
    <table class="table table-bordered table-sm tbl-main mb-0">
        <thead class="table-light">
            <tr>
                <th>Campus</th>
                <?php foreach ($months as $m): ?>
                <th class="text-center"><?= htmlspecialchars($m, ENT_QUOTES, 'UTF-8') ?></th>
                <?php endforeach; ?>
                <th class="text-center fw-bold">Total</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($campuses as $campus): ?>
        <tr>
            <td class="fw-semibold">
                <?= htmlspecialchars($campus, ENT_QUOTES, 'UTF-8') ?>
            </td>
            <?php
            $rowTotal = 0;
            foreach ($months as $m):
                $val = $pivot[$campus][$m] ?? 0;
                $rowTotal += $val;
            ?>
            <td class="text-center <?= $val > 0 ? 'fw-semibold' : 'text-muted' ?>">
                <?= $val > 0 ? $val : '—' ?>
            </td>
            <?php endforeach; ?>
            <td class="text-center fw-bold text-primary"><?= $rowTotal ?></td>
        </tr>
        <?php endforeach; ?>
        <!-- Column totals -->
        <tr class="table-light fw-bold">
            <td>Total</td>
            <?php
            $grandMonthTotal = 0;
            foreach ($months as $m):
                $colTotal = array_sum(array_column(
                    array_filter($trendRows, fn($r) => $r['mon_label'] === $m),
                    'total'
                ));
                $grandMonthTotal += $colTotal;
            ?>
            <td class="text-center"><?= $colTotal ?: '—' ?></td>
            <?php endforeach; ?>
            <td class="text-center text-primary"><?= $grandMonthTotal ?></td>
        </tr>
        </tbody>
    </table>
    </div>
    </div>
</div>
<?php endif; ?>

<!-- ── Area tree: campus > building > spot ───────────── -->
<div class="card mb-3">
    <div class="card-header">
        <i class="bi bi-diagram-3 me-1"></i>
        Complaints by Area — Campus &rsaquo; Building &rsaquo; Spot
    </div>
    <div class="card-body p-0">
    <div class="table-responsive">
    <table class="table table-sm tbl-main mb-0">
        <thead class="table-light">
            <tr>
                <th>Location</th>
                <th class="text-center">Total</th>
                <th class="text-center">Open</th>
                <th class="text-center">Resolved</th>
                <th class="text-center">Escalated</th>
                <th class="text-center">Duplicates</th>
                <th class="text-center">Avg Resolve (h)</th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($tree)): ?>
            <tr>
                <td colspan="7" class="text-center text-muted py-4">
                    No complaints found for the selected period.
                </td>
            </tr>
        <?php else: ?>
        <?php foreach ($tree as $campus): ?>

            <!-- Campus row -->
            <tr style="background:var(--clr-primary);color:#fff">
                <td colspan="7" class="fw-bold py-2 px-3">
                    <i class="bi bi-building me-1"></i>
                    <?= htmlspecialchars($campus['name'], ENT_QUOTES, 'UTF-8') ?>
                    <span class="badge bg-light text-dark ms-2">
                        <?= $campus['totals']['total'] ?> total
                    </span>
                </td>
            </tr>

            <?php foreach ($campus['buildings'] as $bldg): ?>

            <!-- Building row -->
            <tr style="background:#f0f3ff">
                <td class="ps-4 fw-semibold">
                    <i class="bi bi-house me-1 text-muted"></i>
                    <?= htmlspecialchars($bldg['name'], ENT_QUOTES, 'UTF-8') ?>
                </td>
                <td class="text-center fw-semibold text-primary">
                    <?= $bldg['totals']['total'] ?>
                </td>
                <td class="text-center text-warning fw-semibold">
                    <?= $bldg['totals']['open'] ?: '—' ?>
                </td>
                <td class="text-center text-success fw-semibold">
                    <?= $bldg['totals']['resolved'] ?: '—' ?>
                </td>
                <td class="text-center text-danger fw-semibold">
                    <?= $bldg['totals']['escalated'] ?: '—' ?>
                </td>
                <td class="text-center text-muted">
                    <?= $bldg['totals']['duplicates'] ?: '—' ?>
                </td>
                <td class="text-center text-muted">—</td>
            </tr>

            <!-- Spot rows -->
            <?php foreach ($bldg['spots'] as $spot): ?>
            <tr>
                <td class="ps-5 small text-muted">
                    <i class="bi bi-geo-alt-fill me-1" style="font-size:.65rem"></i>
                    <?= htmlspecialchars($spot['spot'], ENT_QUOTES, 'UTF-8') ?>
                </td>
                <td class="text-center small">
                    <?= (int)$spot['total'] ?>
                </td>
                <td class="text-center small <?= $spot['open'] > 0 ? 'text-warning fw-semibold' : 'text-muted' ?>">
                    <?= $spot['open'] ?: '—' ?>
                </td>
                <td class="text-center small text-muted">
                    <?= $spot['resolved'] ?: '—' ?>
                </td>
                <td class="text-center small <?= $spot['escalated'] > 0 ? 'text-danger fw-semibold' : 'text-muted' ?>">
                    <?= $spot['escalated'] ?: '—' ?>
                </td>
                <td class="text-center small text-muted">
                    <?= $spot['duplicates'] ?: '—' ?>
                </td>
                <td class="text-center small text-muted">
                    <?= $spot['avg_resolve_hrs'] !== null
                        ? round((float)$spot['avg_resolve_hrs'], 1) . 'h'
                        : '—' ?>
                </td>
            </tr>
            <?php endforeach; ?>

            <?php endforeach; ?>
        <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>
    </div>
    </div>
</div>

<!-- ── Top 10 complaint hotspots ─────────────────────── -->
<?php if (!empty($topRows)): ?>
<div class="card">
    <div class="card-header">
        <i class="bi bi-fire me-1 text-danger"></i> Top 10 Complaint Hotspots
    </div>
    <div class="card-body p-0">
    <table class="table table-sm tbl-main mb-0">
        <thead class="table-light">
            <tr>
                <th>#</th>
                <th>Spot</th>
                <th>Building</th>
                <th>Campus</th>
                <th class="text-center">Total</th>
                <th class="text-center">Escalated</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($topRows as $i => $r): ?>
        <tr>
            <td class="text-muted small"><?= $i + 1 ?></td>
            <td class="fw-semibold small">
                <?= htmlspecialchars($r['spot'], ENT_QUOTES, 'UTF-8') ?>
            </td>
            <td class="small text-muted">
                <?= htmlspecialchars($r['building'], ENT_QUOTES, 'UTF-8') ?>
            </td>
            <td class="small text-muted">
                <?= htmlspecialchars($r['campus'], ENT_QUOTES, 'UTF-8') ?>
            </td>
            <td class="text-center">
                <span class="badge bg-primary"><?= (int)$r['total'] ?></span>
            </td>
            <td class="text-center">
                <?php if ($r['escalated'] > 0): ?>
                <span class="badge bg-danger"><?= (int)$r['escalated'] ?></span>
                <?php else: ?>
                <span class="text-muted">—</span>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<style>
@media print {
    .sidebar, .topbar, .app-footer,
    .card-header form, .btn { display: none !important; }
    .main-wrap { margin-left: 0 !important; }
    .card { break-inside: avoid; }
}
</style>

<?php require_once ROOT . '/includes/footer.php'; ?>
