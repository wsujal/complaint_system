<?php
/**
 * complaints/view.php — Complaint detail + status timeline
 * Accessible by all 3 roles — each sees appropriate actions.
 *
 * GET param:
 *   ?code=EL-2025-00001   complaint code (preferred, URL-shareable)
 *   ?id=42                complaint id   (fallback)
 *
 * Role-based actions shown:
 *   User  → Request reopen (if resolved/closed, even-U rule applies)
 *   Staff → Update status, upload action proof
 *   Admin → Assign staff, approve reopen, escalate
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';
require_once ROOT . '/includes/flash.php';

guardAuth();

$usrId   = $_SESSION['usr_id'];
$roleId  = $_SESSION['role_id'];

// ── Load complaint ────────────────────────────────────────
if (isset($_GET['code']) && $_GET['code'] !== '') {
    $lookup = $pdo->prepare("
        SELECT cmplt_id FROM complaints
        WHERE  cmplt_code = ?
        LIMIT  1
    ");
    $lookup->execute([trim($_GET['code'])]);
    $cmpltId = (int)($lookup->fetchColumn() ?: 0);
} elseif (isset($_GET['id']) && is_numeric($_GET['id'])) {
    $cmpltId = (int)$_GET['id'];
} else {
    $cmpltId = 0;
}

if (!$cmpltId) {
    flashMsg('Complaint not found.', 'danger');
    header('Location: ' . BASE_URL . 'dashboard/' . currentRoleSlug() . '.php');
    exit;
}

// ── Main complaint fetch ──────────────────────────────────
$stmt = $pdo->prepare("
    SELECT c.*,
           s.status_name,   s.status_slug,   s.allowed_next,
           cat.cat_name     AS category,
           ar.area_name     AS spot,
           par.area_name    AS building,
           gp.area_name     AS campus,
           u.full_name      AS complainant,
           u.email          AS complainant_email
    FROM   complaints c
    JOIN   status_master s        ON s.status_id  = c.status_id
    JOIN   complaint_categories cat ON cat.cat_id = c.cat_id
    JOIN   area_master ar         ON ar.area_id   = c.area_id
    LEFT JOIN area_master par     ON par.area_id  = ar.parent_id
    LEFT JOIN area_master gp      ON gp.area_id   = par.parent_id
    JOIN   users u                ON u.usr_id     = c.usr_id
    WHERE  c.cmplt_id = ?
");
$stmt->execute([$cmpltId]);
$complaint = $stmt->fetch();

if (!$complaint) {
    flashMsg('Complaint not found.', 'danger');
    header('Location: ' . BASE_URL . 'dashboard/' . currentRoleSlug() . '.php');
    exit;
}

// ── Access control ────────────────────────────────────────
// Users can only view their own complaints
if ($roleId === ROLE_USER && (int)$complaint['usr_id'] !== $usrId) {
    flashMsg('You do not have access to this complaint.', 'danger');
    header('Location: ' . BASE_URL . 'complaints/my_complaints.php');
    exit;
}

// Staff can only view complaints assigned to them
if ($roleId === ROLE_STAFF) {
    $assigned = $pdo->prepare("
        SELECT assign_id FROM assignments
        WHERE  cmplt_id  = ? AND staff_id = ? AND is_active = 1
    ");
    $assigned->execute([$cmpltId, $usrId]);
    if (!$assigned->fetch()) {
        flashMsg('This complaint is not assigned to you.', 'danger');
        header('Location: ' . BASE_URL . 'dashboard/staff.php');
        exit;
    }
}

// ── Status timeline ───────────────────────────────────────
$history = $pdo->prepare("
    SELECT h.remark, h.changed_at,
           os.status_name AS old_status,
           ns.status_name AS new_status,
           ns.status_slug AS new_slug,
           u.full_name    AS changed_by
    FROM   complaint_history h
    JOIN   status_master ns   ON ns.status_id = h.new_status_id
    LEFT JOIN status_master os ON os.status_id = h.old_status_id
    JOIN   users u             ON u.usr_id     = h.changed_by
    WHERE  h.cmplt_id = ?
    ORDER  BY h.changed_at ASC
");
$history->execute([$cmpltId]);
$timeline = $history->fetchAll();

// ── Attachments ───────────────────────────────────────────
$attStmt = $pdo->prepare("
    SELECT a.attach_id, a.attach_type, a.orig_name,
           a.stored_name, a.file_size_kb, a.mime_type,
           a.uploaded_at, u.full_name AS uploaded_by
    FROM   complaint_attachments a
    JOIN   users u ON u.usr_id = a.uploaded_by
    WHERE  a.cmplt_id = ?
    ORDER  BY a.uploaded_at ASC
");
$attStmt->execute([$cmpltId]);
$attachments = $attStmt->fetchAll();

// ── Active assignment (if any) ────────────────────────────
$assignStmt = $pdo->prepare("
    SELECT a.assign_id, a.assigned_at, a.note,
           u.full_name AS staff_name,
           ab.full_name AS assigned_by
    FROM   assignments a
    JOIN   users u  ON u.usr_id  = a.staff_id
    JOIN   users ab ON ab.usr_id = a.assigned_by
    WHERE  a.cmplt_id = ? AND a.is_active = 1
    LIMIT  1
");
$assignStmt->execute([$cmpltId]);
$assignment = $assignStmt->fetch();

// ── SLA status helpers ────────────────────────────────────
$slaRespBreached = $complaint['SLA_response_dl']
    && strtotime($complaint['SLA_response_dl']) < time()
    && in_array($complaint['status_id'], [ST_SUBMITTED, ST_VERIFIED]);

$slaResBreached  = $complaint['SLA_resolve_dl']
    && strtotime($complaint['SLA_resolve_dl']) < time()
    && !in_array($complaint['status_id'], [ST_CLOSED, ST_RESOLVED]);

$isClosed = in_array((int)$complaint['status_id'], [ST_CLOSED, ST_RESOLVED]);

$pageTitle = 'Complaint — ' . $complaint['cmplt_code'];
$activeNav = isUser() ? 'my_complaints' : 'complaints';

require_once ROOT . '/includes/header.php';
?>

<!-- ── Breadcrumb ─────────────────────────────────────── -->
<nav aria-label="breadcrumb" class="mb-3">
    <ol class="breadcrumb small">
        <li class="breadcrumb-item">
            <a href="<?= BASE_URL ?>dashboard/<?= currentRoleSlug() ?>.php">Dashboard</a>
        </li>
        <?php if (isUser()): ?>
        <li class="breadcrumb-item">
            <a href="<?= BASE_URL ?>complaints/my_complaints.php">My Complaints</a>
        </li>
        <?php endif; ?>
        <li class="breadcrumb-item active">
            <?= htmlspecialchars($complaint['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
        </li>
    </ol>
</nav>

<!-- ── Header strip ──────────────────────────────────── -->
<div class="pg-header d-flex align-items-start justify-content-between flex-wrap gap-2">
    <div>
        <h1 class="d-flex align-items-center gap-2 flex-wrap">
            <span><?= htmlspecialchars($complaint['cmplt_code'], ENT_QUOTES, 'UTF-8') ?></span>
            <span class="badge badge-<?= str_replace('_', '', $complaint['status_slug']) ?> fs-6">
                <?= htmlspecialchars($complaint['status_name'], ENT_QUOTES, 'UTF-8') ?>
            </span>
            <?php if ($complaint['is_escalated']): ?>
            <span class="badge bg-danger">ESCALATED</span>
            <?php endif; ?>
            <?php if ($complaint['is_duplicate']): ?>
            <span class="badge bg-warning text-dark">POSSIBLE DUPLICATE</span>
            <?php endif; ?>
        </h1>
        <p class="mb-0 fw-semibold">
            <?= htmlspecialchars($complaint['title'], ENT_QUOTES, 'UTF-8') ?>
        </p>
    </div>
    <span class="badge pri-<?= $complaint['priority'] ?> fs-6">
        <?= ucfirst($complaint['priority']) ?> Priority
    </span>
</div>

<div class="row g-3">

<!-- ── Left column: details + timeline ───────────────── -->
<div class="col-lg-8">

    <!-- Complaint details card -->
    <div class="card mb-3">
        <div class="card-header">
            <i class="bi bi-file-earmark-text me-1"></i> Complaint Details
        </div>
        <div class="card-body">

            <div class="row g-3 mb-3">
                <div class="col-sm-6">
                    <div class="text-muted small mb-1">Category</div>
                    <div class="fw-semibold">
                        <?= htmlspecialchars($complaint['category'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                </div>
                <div class="col-sm-6">
                    <div class="text-muted small mb-1">Location</div>
                    <div class="fw-semibold">
                        <?= implode(' <i class="bi bi-chevron-right small"></i> ', array_map(
                            fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8'),
                            array_filter([$complaint['campus'], $complaint['building'], $complaint['spot']])
                        )) ?>
                    </div>
                    <div class="text-muted small mt-1">
                        <i class="bi bi-geo-alt me-1"></i>
                        <?= htmlspecialchars($complaint['exact_loc'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                </div>
                <div class="col-sm-6">
                    <div class="text-muted small mb-1">Filed by</div>
                    <div><?= htmlspecialchars($complaint['complainant'], ENT_QUOTES, 'UTF-8') ?></div>
                </div>
                <div class="col-sm-6">
                    <div class="text-muted small mb-1">Submitted</div>
                    <div><?= date('d M Y, H:i', strtotime($complaint['submitted_at'])) ?></div>
                </div>
            </div>

            <div class="mb-3">
                <div class="text-muted small mb-1">Description</div>
                <div class="p-3 rounded" style="background:var(--clr-bg); white-space:pre-wrap">
                    <?= htmlspecialchars($complaint['description'], ENT_QUOTES, 'UTF-8') ?>
                </div>
            </div>

            <!-- SLA info -->
            <div class="row g-2">
                <div class="col-sm-6">
                    <div class="p-2 rounded small <?= $slaRespBreached ? 'bg-danger bg-opacity-10 border border-danger' : '' ?>"
                         style="border:1px solid var(--clr-border)">
                        <div class="text-muted mb-1">Response SLA (<?= SLA_RESPONSE_HRS ?>h)</div>
                        <div class="fw-semibold <?= $slaRespBreached ? 'text-danger' : '' ?>">
                            <?= $complaint['SLA_response_dl']
                                ? date('d M Y, H:i', strtotime($complaint['SLA_response_dl']))
                                : '—' ?>
                            <?php if ($slaRespBreached): ?>
                            <span class="sla-badge ms-1">BREACHED</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <div class="col-sm-6">
                    <div class="p-2 rounded small <?= $slaResBreached ? 'bg-danger bg-opacity-10 border border-danger' : '' ?>"
                         style="border:1px solid var(--clr-border)">
                        <div class="text-muted mb-1">Resolution SLA (<?= SLA_RESOLUTION_HRS ?>h)</div>
                        <div class="fw-semibold <?= $slaResBreached ? 'text-danger' : '' ?>">
                            <?= $complaint['SLA_resolve_dl']
                                ? date('d M Y, H:i', strtotime($complaint['SLA_resolve_dl']))
                                : '—' ?>
                            <?php if ($slaResBreached): ?>
                            <span class="sla-badge ms-1">BREACHED</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

        </div>
    </div>

    <!-- Status timeline -->
    <div class="card mb-3">
        <div class="card-header">
            <i class="bi bi-clock-history me-1"></i> Status Timeline
        </div>
        <div class="card-body">
            <?php if (empty($timeline)): ?>
            <p class="text-muted small mb-0">No history recorded yet.</p>
            <?php else: ?>
            <div class="timeline">
                <?php foreach ($timeline as $i => $evt): ?>
                <div class="d-flex gap-3 mb-3">
                    <!-- Dot + line -->
                    <div class="d-flex flex-column align-items-center">
                        <div class="rounded-circle d-flex align-items-center justify-content-center"
                             style="width:32px;height:32px;min-width:32px;
                                    background:var(--clr-primary);color:#fff;font-size:.7rem">
                            <?= $i + 1 ?>
                        </div>
                        <?php if ($i < count($timeline) - 1): ?>
                        <div style="width:2px;flex:1;background:var(--clr-border);margin-top:4px"></div>
                        <?php endif; ?>
                    </div>
                    <!-- Content -->
                    <div class="pb-3" style="flex:1">
                        <div class="d-flex justify-content-between align-items-start flex-wrap">
                            <div>
                                <span class="badge badge-<?= str_replace('_', '', $evt['new_slug']) ?>">
                                    <?= htmlspecialchars($evt['new_status'], ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <?php if ($evt['old_status']): ?>
                                <small class="text-muted ms-1">
                                    from <?= htmlspecialchars($evt['old_status'], ENT_QUOTES, 'UTF-8') ?>
                                </small>
                                <?php endif; ?>
                            </div>
                            <small class="text-muted">
                                <?= date('d M Y, H:i', strtotime($evt['changed_at'])) ?>
                            </small>
                        </div>
                        <div class="small text-muted mt-1">
                            By <strong><?= htmlspecialchars($evt['changed_by'], ENT_QUOTES, 'UTF-8') ?></strong>
                            <?php if ($evt['remark']): ?>
                            — <?= htmlspecialchars($evt['remark'], ENT_QUOTES, 'UTF-8') ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Attachments -->
    <?php if (!empty($attachments)): ?>
    <div class="card">
        <div class="card-header">
            <i class="bi bi-paperclip me-1"></i> Attachments
        </div>
        <div class="card-body p-0">
            <table class="table table-sm tbl-main mb-0">
                <thead>
                    <tr>
                        <th>File</th>
                        <th>Type</th>
                        <th>Size</th>
                        <th>Uploaded by</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($attachments as $att): ?>
                <tr>
                    <td>
                        <i class="bi bi-<?= str_contains($att['mime_type'], 'pdf') ? 'filetype-pdf' : 'image' ?> me-1 text-muted"></i>
                        <?= htmlspecialchars($att['orig_name'], ENT_QUOTES, 'UTF-8') ?>
                    </td>
                    <td>
                        <span class="badge <?= $att['attach_type'] === 'proof' ? 'bg-info' : 'bg-success' ?>">
                            <?= $att['attach_type'] === 'proof' ? 'Complaint Proof' : 'Action Proof' ?>
                        </span>
                    </td>
                    <td class="text-muted small"><?= $att['file_size_kb'] ?> KB</td>
                    <td class="small">
                        <?= htmlspecialchars($att['uploaded_by'], ENT_QUOTES, 'UTF-8') ?>
                    </td>
                    <td class="small text-muted">
                        <?= date('d M Y', strtotime($att['uploaded_at'])) ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

</div><!-- /col-lg-8 -->

<!-- ── Right column: meta + actions ──────────────────── -->
<div class="col-lg-4">

    <!-- Assignment card -->
    <div class="card mb-3">
        <div class="card-header">
            <i class="bi bi-person-check me-1"></i> Assignment
        </div>
        <div class="card-body small">
            <?php if ($assignment): ?>
            <div class="mb-2">
                <span class="text-muted">Assigned to:</span>
                <strong class="ms-1">
                    <?= htmlspecialchars($assignment['staff_name'], ENT_QUOTES, 'UTF-8') ?>
                </strong>
            </div>
            <div class="mb-2">
                <span class="text-muted">By:</span>
                <span class="ms-1">
                    <?= htmlspecialchars($assignment['assigned_by'], ENT_QUOTES, 'UTF-8') ?>
                </span>
            </div>
            <div class="mb-2">
                <span class="text-muted">On:</span>
                <span class="ms-1">
                    <?= date('d M Y, H:i', strtotime($assignment['assigned_at'])) ?>
                </span>
            </div>
            <?php if ($assignment['note']): ?>
            <div class="mt-2 p-2 rounded"
                 style="background:var(--clr-bg);font-size:.8rem">
                <?= htmlspecialchars($assignment['note'], ENT_QUOTES, 'UTF-8') ?>
            </div>
            <?php endif; ?>
            <?php else: ?>
            <p class="text-muted mb-0">Not yet assigned to any staff member.</p>
            <?php endif; ?>
        </div>
    </div>

    <!-- Reopen status (even-U special rule — visible to user) -->
    <?php if (isUser() && $complaint['reopen_requested']): ?>
    <div class="card mb-3 border-warning">
        <div class="card-header text-warning">
            <i class="bi bi-arrow-repeat me-1"></i> Reopen Request
        </div>
        <div class="card-body small">
            <?php if ($complaint['reopen_approved']): ?>
            <span class="badge bg-success">Approved</span>
            <p class="text-muted mt-2 mb-0">
                Your reopen request was approved. Complaint is being re-assigned.
            </p>
            <?php else: ?>
            <span class="badge bg-warning text-dark">Pending Approval</span>
            <p class="text-muted mt-2 mb-0">
                Your reopen request is awaiting supervisor approval.
            </p>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- User actions -->
    <?php if (isUser() && $isClosed): ?>
    <div class="card mb-3">
        <div class="card-header">
            <i class="bi bi-gear me-1"></i> Actions
        </div>
        <div class="card-body d-grid gap-2">

            <?php
            // Check if feedback already submitted
            $fbCheck = $pdo->prepare(
                "SELECT fb_id FROM feedback WHERE cmplt_id = ?"
            );
            $fbCheck->execute([$cmpltId]);
            $hasFeedback = (bool)$fbCheck->fetch();
            ?>

            <?php if ($hasFeedback): ?>
            <div class="alert alert-success py-2 small mb-0">
                <i class="bi bi-check-circle me-1"></i>
                You have already rated this resolution. Thank you.
            </div>
            <?php else: ?>
            <a href="<?= BASE_URL ?>feedback/submit.php?id=<?= $cmpltId ?>"
               class="btn btn-success btn-sm">
                <i class="bi bi-star me-1"></i> Rate This Resolution
            </a>
            <?php endif; ?>

            <?php if (!$complaint['reopen_requested']): ?>
            <a href="<?= BASE_URL ?>complaints/reopen.php?id=<?= $cmpltId ?>"
               class="btn btn-outline-warning btn-sm"
               data-confirm="Request to reopen this complaint?">
                <i class="bi bi-arrow-repeat me-1"></i> Request Reopen
            </a>
            <?php endif; ?>

            <a href="<?= BASE_URL ?>complaints/export_pdf.php?id=<?= $cmpltId ?>"
               class="btn btn-outline-secondary btn-sm"
               target="_blank">
                <i class="bi bi-file-earmark-pdf me-1"></i> Export PDF
            </a>

        </div>
    </div>
    <?php endif; ?>

    <!-- Admin actions -->
    <?php if (isAdmin()): ?>
    <div class="card mb-3">
        <div class="card-header">
            <i class="bi bi-shield-check me-1"></i> Admin Actions
        </div>
        <div class="card-body d-grid gap-2">
            <a href="<?= BASE_URL ?>complaints/assign.php?id=<?= $cmpltId ?>"
               class="btn btn-sm btn-outline-primary">
                <i class="bi bi-person-plus me-1"></i>
                <?= $assignment ? 'Reassign Staff' : 'Assign Staff' ?>
            </a>
            <a href="<?= BASE_URL ?>complaints/update_status.php?id=<?= $cmpltId ?>"
               class="btn btn-sm btn-outline-success">
                <i class="bi bi-arrow-right-circle me-1"></i> Update Status
            </a>
            <?php if (!$complaint['is_escalated']): ?>
            <a href="<?= BASE_URL ?>admin/escalate_sla.php"
               class="btn btn-sm btn-outline-danger">
                <i class="bi bi-alarm me-1"></i> SLA Escalation
            </a>
            <?php else: ?>
            <div class="alert alert-danger py-1 small mb-0">
                <i class="bi bi-exclamation-octagon me-1"></i> Already escalated
            </div>
            <?php endif; ?>
            <a href="<?= BASE_URL ?>complaints/export_pdf.php?id=<?= $cmpltId ?>"
               class="btn btn-sm btn-outline-secondary"
               target="_blank">
                <i class="bi bi-file-earmark-pdf me-1"></i> Export PDF
            </a>
        </div>
    </div>
    <?php endif; ?>

    <!-- Staff actions -->
    <?php if (isStaff()): ?>
    <div class="card mb-3">
        <div class="card-header">
            <i class="bi bi-tools me-1"></i> Staff Actions
        </div>
        <div class="card-body d-grid gap-2">
            <a href="<?= BASE_URL ?>complaints/update_status.php?id=<?= $cmpltId ?>"
               class="btn btn-sm btn-outline-success">
                <i class="bi bi-check-circle me-1"></i> Update Status
            </a>
            <a href="<?= BASE_URL ?>complaints/export_pdf.php?id=<?= $cmpltId ?>"
               class="btn btn-sm btn-outline-secondary"
               target="_blank">
                <i class="bi bi-file-earmark-pdf me-1"></i> Export PDF
            </a>
        </div>
    </div>
    <?php endif; ?>

</div><!-- /col-lg-4 -->
</div><!-- /row -->

<?php require_once ROOT . '/includes/footer.php'; ?>
