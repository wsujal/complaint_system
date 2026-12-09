<?php
/**
 * complaints/export_pdf.php — Complaint detail PDF export
 * Role: All authenticated roles (own data rules apply).
 * Extra feature — not in base assignment requirements.
 *
 * Approach: generates a clean HTML page then triggers browser
 * print-to-PDF via JavaScript window.print().
 * Pure PHP — zero external libraries, works on any server.
 *
 * Access rules (mirrors view.php):
 *   User  → own complaints only
 *   Staff → actively assigned complaints only
 *   Admin → all complaints
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';

guardAuth();

$usrId  = $_SESSION['usr_id'];
$roleId = $_SESSION['role_id'];

// ── Load complaint ────────────────────────────────────────
$cmpltId = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$cmpltId) {
    header('Location: ' . BASE_URL . 'dashboard/' . currentRoleSlug() . '.php');
    exit;
}

$stmt = $pdo->prepare("
    SELECT c.*,
           s.status_name,  s.status_slug,  s.color_code,
           cat.cat_name    AS category,
           ar.area_name    AS spot,
           par.area_name   AS building,
           gp.area_name    AS campus,
           u.full_name     AS complainant,
           u.email         AS complainant_email,
           u.phone         AS complainant_phone
    FROM   complaints c
    JOIN   status_master s          ON s.status_id  = c.status_id
    JOIN   complaint_categories cat ON cat.cat_id   = c.cat_id
    JOIN   area_master ar           ON ar.area_id   = c.area_id
    LEFT JOIN area_master par       ON par.area_id  = ar.parent_id
    LEFT JOIN area_master gp        ON gp.area_id   = par.parent_id
    JOIN   users u                  ON u.usr_id     = c.usr_id
    WHERE  c.cmplt_id = ?
");
$stmt->execute([$cmpltId]);
$c = $stmt->fetch();

if (!$c) {
    header('Location: ' . BASE_URL . 'dashboard/' . currentRoleSlug() . '.php');
    exit;
}

// ── Access control (same as view.php) ────────────────────
if ($roleId === ROLE_USER && (int)$c['usr_id'] !== $usrId) {
    header('Location: ' . BASE_URL . 'complaints/my_complaints.php');
    exit;
}
if ($roleId === ROLE_STAFF) {
    $chk = $pdo->prepare(
        "SELECT assign_id FROM assignments
         WHERE cmplt_id = ? AND staff_id = ? AND is_active = 1"
    );
    $chk->execute([$cmpltId, $usrId]);
    if (!$chk->fetch()) {
        header('Location: ' . BASE_URL . 'dashboard/staff.php');
        exit;
    }
}

// ── Timeline ──────────────────────────────────────────────
$histStmt = $pdo->prepare("
    SELECT h.remark, h.changed_at,
           ns.status_name AS new_status,
           os.status_name AS old_status,
           u.full_name    AS changed_by
    FROM   complaint_history h
    JOIN   status_master ns   ON ns.status_id = h.new_status_id
    LEFT JOIN status_master os ON os.status_id = h.old_status_id
    JOIN   users u             ON u.usr_id     = h.changed_by
    WHERE  h.cmplt_id = ?
    ORDER  BY h.changed_at ASC
");
$histStmt->execute([$cmpltId]);
$timeline = $histStmt->fetchAll();

// ── Assignment ────────────────────────────────────────────
$asgn = $pdo->prepare("
    SELECT u.full_name AS staff_name, a.assigned_at, a.note
    FROM   assignments a
    JOIN   users u ON u.usr_id = a.staff_id
    WHERE  a.cmplt_id = ? AND a.is_active = 1
    LIMIT  1
");
$asgn->execute([$cmpltId]);
$assignment = $asgn->fetch();

// ── Attachments ───────────────────────────────────────────
$attStmt = $pdo->prepare("
    SELECT orig_name, attach_type, file_size_kb, uploaded_at
    FROM   complaint_attachments
    WHERE  cmplt_id = ?
    ORDER  BY uploaded_at ASC
");
$attStmt->execute([$cmpltId]);
$attachments = $attStmt->fetchAll();

// ── Feedback ──────────────────────────────────────────────
$fbStmt = $pdo->prepare(
    "SELECT rating, comments, submitted_at FROM feedback WHERE cmplt_id = ?"
);
$fbStmt->execute([$cmpltId]);
$feedback = $fbStmt->fetch();

// ── SLA status ────────────────────────────────────────────
$slaBreached = $c['SLA_resolve_dl']
    && strtotime($c['SLA_resolve_dl']) < time()
    && !in_array($c['status_slug'], ['closed','resolved']);

// ── Priority label map ────────────────────────────────────
$priColors = [
    'low'      => '#198754',
    'medium'   => '#ffc107',
    'high'     => '#fd7e14',
    'critical' => '#dc3545',
];
$priColor = $priColors[$c['priority']] ?? '#6c757d';

$exportedAt = date('d M Y, H:i');
$location   = implode(' › ', array_filter([
    $c['campus'], $c['building'], $c['spot']
]));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>
        <?= htmlspecialchars($c['cmplt_code'], ENT_QUOTES, 'UTF-8') ?> — <?= APP_NAME ?>
    </title>
    <style>
        /* ── Base ─────────────────────────────────────── */
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: 'Segoe UI', Arial, sans-serif;
            font-size: 13px;
            color: #212529;
            background: #fff;
            padding: 0;
        }

        /* ── Print wrapper ───────────────────────────── */
        .page {
            width: 210mm;
            min-height: 297mm;
            margin: 0 auto;
            padding: 14mm 16mm;
        }

        /* ── Header ──────────────────────────────────── */
        .doc-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            padding-bottom: 10px;
            border-bottom: 3px solid #1a1f5e;
            margin-bottom: 16px;
        }

        .doc-header__brand h1 {
            font-size: 17px;
            font-weight: 700;
            color: #1a1f5e;
            margin-bottom: 2px;
        }

        .doc-header__brand p {
            font-size: 11px;
            color: #6c757d;
            margin: 0;
        }

        .doc-header__meta {
            text-align: right;
            font-size: 11px;
            color: #6c757d;
        }

        .doc-header__meta .code {
            font-size: 15px;
            font-weight: 700;
            color: #1a1f5e;
            display: block;
        }

        /* ── Status pill ─────────────────────────────── */
        .status-pill {
            display: inline-block;
            padding: 3px 12px;
            border-radius: 50px;
            font-size: 12px;
            font-weight: 700;
            color: #fff;
            background: <?= htmlspecialchars($c['color_code'], ENT_QUOTES, 'UTF-8') ?>;
        }

        .badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 4px;
            font-size: 11px;
            font-weight: 600;
        }

        .badge-escalated { background: #f8d7da; color: #842029; }
        .badge-duplicate { background: #fff3cd; color: #664d03; }

        /* ── Title block ─────────────────────────────── */
        .complaint-title {
            font-size: 15px;
            font-weight: 700;
            color: #1a1f5e;
            margin-bottom: 4px;
        }

        .title-meta {
            display: flex;
            gap: 12px;
            align-items: center;
            flex-wrap: wrap;
            margin-bottom: 14px;
        }

        /* ── Sections ────────────────────────────────── */
        .section {
            margin-bottom: 16px;
        }

        .section-title {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.8px;
            color: #1a1f5e;
            border-bottom: 1px solid #dee2e6;
            padding-bottom: 4px;
            margin-bottom: 10px;
        }

        /* ── Two-column grid ─────────────────────────── */
        .grid-2 {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px 20px;
        }

        .field-label {
            font-size: 11px;
            color: #6c757d;
            margin-bottom: 2px;
        }

        .field-value {
            font-size: 13px;
            font-weight: 600;
        }

        /* ── Description box ─────────────────────────── */
        .desc-box {
            background: #f8f9fa;
            border: 1px solid #dee2e6;
            border-radius: 4px;
            padding: 10px 12px;
            font-size: 13px;
            line-height: 1.6;
            white-space: pre-wrap;
        }

        /* ── SLA boxes ───────────────────────────────── */
        .sla-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px;
        }

        .sla-box {
            border: 1px solid #dee2e6;
            border-radius: 4px;
            padding: 8px 10px;
        }

        .sla-box.breached {
            border-color: #dc3545;
            background: #fff5f5;
        }

        .sla-box .sla-label {
            font-size: 10px;
            color: #6c757d;
            margin-bottom: 2px;
        }

        .sla-box .sla-val {
            font-size: 12px;
            font-weight: 600;
        }

        .sla-box.breached .sla-val { color: #dc3545; }

        /* ── Timeline ────────────────────────────────── */
        .timeline-row {
            display: flex;
            gap: 10px;
            margin-bottom: 10px;
            padding-bottom: 10px;
            border-bottom: 1px dashed #dee2e6;
        }

        .timeline-row:last-child {
            border-bottom: none;
            margin-bottom: 0;
            padding-bottom: 0;
        }

        .tl-num {
            width: 22px;
            height: 22px;
            min-width: 22px;
            border-radius: 50%;
            background: #1a1f5e;
            color: #fff;
            font-size: 10px;
            font-weight: 700;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .tl-content { flex: 1; }

        .tl-status {
            font-weight: 700;
            font-size: 12px;
            color: #1a1f5e;
        }

        .tl-meta {
            font-size: 11px;
            color: #6c757d;
            margin-top: 2px;
        }

        .tl-remark {
            font-size: 12px;
            margin-top: 3px;
            color: #495057;
        }

        /* ── Tables ──────────────────────────────────── */
        table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12px;
        }

        th {
            background: #f0f3ff;
            color: #1a1f5e;
            font-weight: 700;
            padding: 6px 8px;
            text-align: left;
            border: 1px solid #dee2e6;
        }

        td {
            padding: 6px 8px;
            border: 1px solid #dee2e6;
        }

        tr:nth-child(even) td { background: #fafbff; }

        /* ── Priority indicator ──────────────────────── */
        .pri-dot {
            display: inline-block;
            width: 10px; height: 10px;
            border-radius: 50%;
            margin-right: 4px;
            background: <?= $priColor ?>;
        }

        /* ── Star rating ─────────────────────────────── */
        .stars { color: #f5a623; font-size: 16px; letter-spacing: 2px; }

        /* ── Footer ──────────────────────────────────── */
        .doc-footer {
            margin-top: 20px;
            padding-top: 8px;
            border-top: 1px solid #dee2e6;
            font-size: 10px;
            color: #adb5bd;
            display: flex;
            justify-content: space-between;
        }

        /* ── Screen-only controls ────────────────────── */
        .screen-only {
            position: fixed;
            top: 16px;
            right: 16px;
            display: flex;
            gap: 8px;
            z-index: 999;
        }

        .btn-print {
            background: #1a1f5e;
            color: #fff;
            border: none;
            padding: 8px 18px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 13px;
            font-weight: 600;
        }

        .btn-back {
            background: #f8f9fa;
            color: #1a1f5e;
            border: 1px solid #dee2e6;
            padding: 8px 18px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 13px;
            text-decoration: none;
            font-weight: 600;
        }

        /* ── Print rules ─────────────────────────────── */
        @media print {
            .screen-only { display: none !important; }
            body { padding: 0; }
            .page { width: 100%; padding: 10mm 12mm; }
            .section { break-inside: avoid; }
            .timeline-row { break-inside: avoid; }
        }

        @page {
            size: A4;
            margin: 0;
        }
    </style>
</head>
<body>

<!-- Screen controls -->
<div class="screen-only">
    <a href="<?= BASE_URL ?>complaints/view.php?id=<?= $cmpltId ?>"
       class="btn-back">← Back</a>
    <button class="btn-print" onclick="window.print()">
        ⬇ Save / Print PDF
    </button>
</div>

<div class="page">

    <!-- ── Document header ──────────────────────────── -->
    <div class="doc-header">
        <div class="doc-header__brand">
            <h1><?= APP_NAME ?></h1>
            <p>GEC Bhavnagar — Lighting &amp; Electrical Fault Tracker</p>
            <p>Web Programming (3160713) &nbsp;|&nbsp; Enrollment: 230210107042</p>
        </div>
        <div class="doc-header__meta">
            <span class="code">
                <?= htmlspecialchars($c['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
            </span>
            <span>Exported: <?= $exportedAt ?></span><br>
            <span class="status-pill" style="margin-top:4px;display:inline-block">
                <?= htmlspecialchars($c['status_name'], ENT_QUOTES, 'UTF-8') ?>
            </span>
        </div>
    </div>

    <!-- ── Title ────────────────────────────────────── -->
    <div class="complaint-title">
        <?= htmlspecialchars($c['title'], ENT_QUOTES, 'UTF-8') ?>
    </div>
    <div class="title-meta">
        <span>
            <span class="pri-dot"></span>
            <?= ucfirst($c['priority']) ?> Priority
        </span>
        <?php if ($c['is_escalated']): ?>
        <span class="badge badge-escalated">ESCALATED</span>
        <?php endif; ?>
        <?php if ($c['is_duplicate']): ?>
        <span class="badge badge-duplicate">POSSIBLE DUPLICATE</span>
        <?php endif; ?>
        <?php if ($slaBreached): ?>
        <span class="badge badge-escalated">SLA BREACHED</span>
        <?php endif; ?>
    </div>

    <!-- ── Complaint details ─────────────────────────── -->
    <div class="section">
        <div class="section-title">Complaint Details</div>
        <div class="grid-2">
            <div>
                <div class="field-label">Category</div>
                <div class="field-value">
                    <?= htmlspecialchars($c['category'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>
            <div>
                <div class="field-label">Location</div>
                <div class="field-value">
                    <?= htmlspecialchars($location, ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>
            <div>
                <div class="field-label">Exact Location</div>
                <div class="field-value">
                    <?= htmlspecialchars($c['exact_loc'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>
            <div>
                <div class="field-label">Submitted</div>
                <div class="field-value">
                    <?= date('d M Y, H:i', strtotime($c['submitted_at'])) ?>
                </div>
            </div>
            <div>
                <div class="field-label">Complainant</div>
                <div class="field-value">
                    <?= htmlspecialchars($c['complainant'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>
            <div>
                <div class="field-label">Contact</div>
                <div class="field-value">
                    <?= htmlspecialchars($c['complainant_email'], ENT_QUOTES, 'UTF-8') ?>
                    <?php if ($c['complainant_phone']): ?>
                    &nbsp;|&nbsp; <?= htmlspecialchars($c['complainant_phone'], ENT_QUOTES, 'UTF-8') ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($assignment): ?>
            <div>
                <div class="field-label">Assigned To</div>
                <div class="field-value">
                    <?= htmlspecialchars($assignment['staff_name'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>
            <div>
                <div class="field-label">Assigned On</div>
                <div class="field-value">
                    <?= date('d M Y', strtotime($assignment['assigned_at'])) ?>
                </div>
            </div>
            <?php endif; ?>
            <?php if ($c['closed_at']): ?>
            <div>
                <div class="field-label">Closed On</div>
                <div class="field-value">
                    <?= date('d M Y, H:i', strtotime($c['closed_at'])) ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ── Description ───────────────────────────────── -->
    <div class="section">
        <div class="section-title">Description</div>
        <div class="desc-box">
            <?= htmlspecialchars($c['description'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    </div>

    <!-- ── SLA ───────────────────────────────────────── -->
    <div class="section">
        <div class="section-title">SLA Deadlines</div>
        <div class="sla-grid">
            <div class="sla-box">
                <div class="sla-label">
                    Initial Response SLA (<?= SLA_RESPONSE_HRS ?>h)
                </div>
                <div class="sla-val">
                    <?= $c['SLA_response_dl']
                        ? date('d M Y, H:i', strtotime($c['SLA_response_dl']))
                        : '—' ?>
                </div>
            </div>
            <div class="sla-box <?= $slaBreached ? 'breached' : '' ?>">
                <div class="sla-label">
                    Resolution SLA (<?= SLA_RESOLUTION_HRS ?>h)
                    <?= $slaBreached ? ' — BREACHED' : '' ?>
                </div>
                <div class="sla-val">
                    <?= $c['SLA_resolve_dl']
                        ? date('d M Y, H:i', strtotime($c['SLA_resolve_dl']))
                        : '—' ?>
                </div>
            </div>
        </div>
    </div>

    <!-- ── Timeline ──────────────────────────────────── -->
    <?php if (!empty($timeline)): ?>
    <div class="section">
        <div class="section-title">Status Timeline</div>
        <?php foreach ($timeline as $i => $evt): ?>
        <div class="timeline-row">
            <div class="tl-num"><?= $i + 1 ?></div>
            <div class="tl-content">
                <div class="tl-status">
                    <?= htmlspecialchars($evt['new_status'], ENT_QUOTES, 'UTF-8') ?>
                    <?php if ($evt['old_status']): ?>
                    <span style="font-weight:400;color:#6c757d;font-size:11px">
                        from <?= htmlspecialchars($evt['old_status'], ENT_QUOTES, 'UTF-8') ?>
                    </span>
                    <?php endif; ?>
                </div>
                <div class="tl-meta">
                    By <strong>
                        <?= htmlspecialchars($evt['changed_by'], ENT_QUOTES, 'UTF-8') ?>
                    </strong>
                    &nbsp;·&nbsp;
                    <?= date('d M Y, H:i', strtotime($evt['changed_at'])) ?>
                </div>
                <?php if ($evt['remark']): ?>
                <div class="tl-remark">
                    <?= htmlspecialchars($evt['remark'], ENT_QUOTES, 'UTF-8') ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- ── Attachments ───────────────────────────────── -->
    <?php if (!empty($attachments)): ?>
    <div class="section">
        <div class="section-title">Attachments</div>
        <table>
            <thead>
                <tr>
                    <th>File Name</th>
                    <th>Type</th>
                    <th>Size</th>
                    <th>Uploaded</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($attachments as $att): ?>
            <tr>
                <td><?= htmlspecialchars($att['orig_name'], ENT_QUOTES, 'UTF-8') ?></td>
                <td>
                    <?= $att['attach_type'] === 'proof'
                        ? 'Complaint Proof'
                        : 'Action Proof' ?>
                </td>
                <td><?= $att['file_size_kb'] ?> KB</td>
                <td><?= date('d M Y', strtotime($att['uploaded_at'])) ?></td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>

    <!-- ── Feedback ──────────────────────────────────── -->
    <?php if ($feedback): ?>
    <div class="section">
        <div class="section-title">Resolution Feedback</div>
        <div style="display:flex;gap:16px;align-items:flex-start">
            <div>
                <div class="field-label">Rating</div>
                <div class="stars">
                    <?= str_repeat('★', (int)$feedback['rating']) ?>
                    <?= str_repeat('☆', 5 - (int)$feedback['rating']) ?>
                </div>
                <div style="font-size:11px;color:#6c757d;margin-top:2px">
                    <?= $feedback['rating'] ?> / 5
                    &nbsp;·&nbsp;
                    <?= date('d M Y', strtotime($feedback['submitted_at'])) ?>
                </div>
            </div>
            <?php if ($feedback['comments']): ?>
            <div style="flex:1">
                <div class="field-label">Comments</div>
                <div style="font-size:13px">
                    <?= htmlspecialchars($feedback['comments'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- ── Document footer ──────────────────────────── -->
    <div class="doc-footer">
        <span>
            <?= APP_NAME ?> &nbsp;|&nbsp;
            Web Programming (3160713) &nbsp;|&nbsp;
            GEC Bhavnagar
        </span>
        <span>Generated: <?= $exportedAt ?></span>
    </div>

</div><!-- /page -->

<script>
// Auto-trigger print dialog after short delay
// Remove or comment out if you want manual print only
window.addEventListener('load', function() {
    // Slight delay so styles fully render
    setTimeout(() => {
        // Only auto-print if ?autoprint=1 in URL
        if (new URLSearchParams(window.location.search).get('autoprint') === '1') {
            window.print();
        }
    }, 600);
});
</script>

</body>
</html>
