<?php
/**
 * complaints/track.php — Public complaint tracker
 * Accessible without login — users can track by complaint code.
 *
 * GET  → shows search form (optionally pre-filled from ?code=)
 * AJAX → ?ajax=1&code=EL-2025-00001 returns JSON status data
 *        Used for live status refresh without page reload.
 *
 * This satisfies:
 *   - Third AJAX/jQuery live feature (live status polling)
 *   - Public-facing usability feature
 *   - Extra functionality (beyond base requirements)
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';

// No auth guard — public page
// Session started for flash only if already active
if (session_status() === PHP_SESSION_NONE) {
    session_name(SESSION_NAME);
    session_start();
}

$code = trim($_GET['code'] ?? '');

// ── AJAX handler ──────────────────────────────────────────
if (isset($_GET['ajax']) && $_GET['ajax'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');

    if ($code === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'msg' => 'Complaint code is required.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT c.cmplt_code, c.title, c.priority,
                   c.submitted_at, c.closed_at,
                   c.is_escalated, c.SLA_resolve_dl,
                   s.status_name, s.status_slug, s.color_code,
                   cat.cat_name  AS category,
                   ar.area_name  AS spot,
                   par.area_name AS building,
                   gp.area_name  AS campus
            FROM   complaints c
            JOIN   status_master s          ON s.status_id = c.status_id
            JOIN   complaint_categories cat ON cat.cat_id  = c.cat_id
            JOIN   area_master ar           ON ar.area_id  = c.area_id
            LEFT JOIN area_master par       ON par.area_id = ar.parent_id
            LEFT JOIN area_master gp        ON gp.area_id  = par.parent_id
            WHERE  c.cmplt_code = ?
            LIMIT  1
        ");
        $stmt->execute([$code]);
        $complaint = $stmt->fetch();

        if (!$complaint) {
            echo json_encode(['ok' => false, 'msg' => 'No complaint found with this code.']);
            exit;
        }

        // Fetch timeline (last 5 events)
        $histStmt = $pdo->prepare("
            SELECT ns.status_name AS new_status,
                   ns.status_slug AS new_slug,
                   h.remark, h.changed_at,
                   u.full_name   AS updated_by
            FROM   complaint_history h
            JOIN   status_master ns ON ns.status_id = h.new_status_id
            JOIN   users u          ON u.usr_id     = h.changed_by
            WHERE  h.cmplt_id = (
                SELECT cmplt_id FROM complaints WHERE cmplt_code = ? LIMIT 1
            )
            ORDER  BY h.changed_at DESC
            LIMIT  5
        ");
        $histStmt->execute([$code]);
        $timeline = $histStmt->fetchAll();

        $slaBreached = $complaint['SLA_resolve_dl']
            && strtotime($complaint['SLA_resolve_dl']) < time()
            && !in_array($complaint['status_slug'], ['closed', 'resolved']);

        echo json_encode([
            'ok'        => true,
            'complaint' => [
                'code'        => $complaint['cmplt_code'],
                'title'       => $complaint['title'],
                'category'    => $complaint['category'],
                'location'    => implode(' › ', array_filter([
                    $complaint['campus'],
                    $complaint['building'],
                    $complaint['spot'],
                ])),
                'priority'    => $complaint['priority'],
                'status'      => $complaint['status_name'],
                'status_slug' => $complaint['status_slug'],
                'color'       => $complaint['color_code'],
                'escalated'   => (bool)$complaint['is_escalated'],
                'sla_breached'=> $slaBreached,
                'submitted'   => date('d M Y, H:i', strtotime($complaint['submitted_at'])),
                'sla_deadline'=> $complaint['SLA_resolve_dl']
                    ? date('d M Y, H:i', strtotime($complaint['SLA_resolve_dl']))
                    : null,
            ],
            'timeline'  => array_map(fn($e) => [
                'status'     => $e['new_status'],
                'slug'       => $e['new_slug'],
                'remark'     => $e['remark'],
                'updated_by' => $e['updated_by'],
                'time'       => date('d M Y, H:i', strtotime($e['changed_at'])),
            ], $timeline),
            'fetched_at' => date('H:i:s'),
        ]);

    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode([
            'ok'  => false,
            'msg' => APP_DEBUG ? $e->getMessage() : 'Server error.',
        ]);
    }
    exit;
}

// ── Full page load ────────────────────────────────────────
// Fetch complaint server-side if code present (for non-JS fallback)
$complaint = null;
$timeline  = [];

if ($code !== '') {
    $stmt = $pdo->prepare("
        SELECT c.cmplt_code, c.title, c.priority,
               c.submitted_at, c.is_escalated, c.SLA_resolve_dl,
               s.status_name, s.status_slug, s.color_code,
               cat.cat_name  AS category,
               ar.area_name  AS spot,
               par.area_name AS building,
               gp.area_name  AS campus
        FROM   complaints c
        JOIN   status_master s          ON s.status_id = c.status_id
        JOIN   complaint_categories cat ON cat.cat_id  = c.cat_id
        JOIN   area_master ar           ON ar.area_id  = c.area_id
        LEFT JOIN area_master par       ON par.area_id = ar.parent_id
        LEFT JOIN area_master gp        ON gp.area_id  = par.parent_id
        WHERE  c.cmplt_code = ?
        LIMIT  1
    ");
    $stmt->execute([$code]);
    $complaint = $stmt->fetch() ?: null;

    if ($complaint) {
        $hStmt = $pdo->prepare("
            SELECT ns.status_name, ns.status_slug,
                   h.remark, h.changed_at,
                   u.full_name AS updated_by
            FROM   complaint_history h
            JOIN   status_master ns ON ns.status_id = h.new_status_id
            JOIN   users u          ON u.usr_id     = h.changed_by
            WHERE  h.cmplt_id = (
                SELECT cmplt_id FROM complaints WHERE cmplt_code = ? LIMIT 1
            )
            ORDER  BY h.changed_at ASC
        ");
        $hStmt->execute([$code]);
        $timeline = $hStmt->fetchAll();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="base-url" content="<?= BASE_URL ?>">
    <title>Track Complaint — <?= APP_NAME ?></title>

    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH"
          crossorigin="anonymous">
    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/main.css">

    <style>
        body { background: linear-gradient(135deg, var(--clr-primary) 0%, #3d44a8 100%); min-height: 100vh; }
        .track-wrap { max-width: 720px; margin: 0 auto; padding: 2rem 1rem; }
        .track-card { border-radius: 12px; box-shadow: var(--shadow-md); }
        .status-pill {
            display: inline-block;
            padding: .4rem 1.2rem;
            border-radius: 50px;
            font-weight: 700;
            font-size: 1rem;
            color: #fff;
        }
        .timeline-dot {
            width: 28px; height: 28px; min-width: 28px;
            border-radius: 50%;
            background: var(--clr-primary);
            color: #fff;
            font-size: .7rem;
            display: flex; align-items: center; justify-content: center;
        }
        #liveRefreshBadge { font-size: .7rem; }
    </style>
</head>
<body>

<div class="track-wrap">

    <!-- Header -->
    <div class="text-center mb-4">
        <div style="font-size:2.5rem; color:#fff">
            <i class="bi bi-lightning-charge-fill"></i>
        </div>
        <h1 class="text-white fw-bold mb-1" style="font-size:1.5rem"><?= APP_NAME ?></h1>
        <p class="text-white-50 small">Complaint Status Tracker</p>
    </div>

    <!-- Search form -->
    <div class="card track-card mb-3">
        <div class="card-body">
            <form method="GET" action="" id="trackFrm" class="d-flex gap-2">
                <input type="text"
                       id="trackCode" name="code"
                       class="form-control"
                       placeholder="Enter complaint code  e.g. EL-2025-00001"
                       value="<?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?>"
                       pattern="[A-Z]{2}-\d{4}-\d{5}"
                       required>
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-search"></i>
                </button>
            </form>
        </div>
    </div>

    <!-- Result panel (shown after search) -->
    <div id="resultPanel" class="<?= $complaint ? '' : 'd-none' ?>">

        <!-- Status card — updated by AJAX -->
        <div class="card track-card mb-3" id="statusCard">
            <?php if ($complaint): ?>
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
                    <div>
                        <div class="text-muted small mb-1">Complaint Code</div>
                        <div class="fw-bold fs-5">
                            <?= htmlspecialchars($complaint['cmplt_code'], ENT_QUOTES, 'UTF-8') ?>
                        </div>
                    </div>
                    <span class="status-pill"
                          style="background: <?= htmlspecialchars($complaint['color_code'], ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars($complaint['status_name'], ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </div>

                <div class="fw-semibold mb-2">
                    <?= htmlspecialchars($complaint['title'], ENT_QUOTES, 'UTF-8') ?>
                </div>

                <div class="row g-2 small text-muted mb-3">
                    <div class="col-6">
                        <i class="bi bi-tag me-1"></i>
                        <?= htmlspecialchars($complaint['category'], ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <div class="col-6">
                        <i class="bi bi-geo-alt me-1"></i>
                        <?= htmlspecialchars(implode(' › ', array_filter([
                            $complaint['campus'],
                            $complaint['building'],
                            $complaint['spot'],
                        ])), ENT_QUOTES, 'UTF-8') ?>
                    </div>
                    <div class="col-6">
                        <i class="bi bi-calendar me-1"></i>
                        <?= date('d M Y', strtotime($complaint['submitted_at'])) ?>
                    </div>
                    <?php if ($complaint['SLA_resolve_dl']): ?>
                    <div class="col-6">
                        <i class="bi bi-clock me-1"></i>
                        SLA: <?= date('d M Y, H:i', strtotime($complaint['SLA_resolve_dl'])) ?>
                    </div>
                    <?php endif; ?>
                </div>

                <?php if ($complaint['is_escalated']): ?>
                <div class="alert alert-danger py-1 small mb-2">
                    <i class="bi bi-exclamation-octagon me-1"></i>
                    This complaint has been escalated for urgent attention.
                </div>
                <?php endif; ?>

                <div class="d-flex justify-content-between align-items-center">
                    <span class="badge bg-light text-dark border">
                        Priority: <?= ucfirst($complaint['priority']) ?>
                    </span>
                    <span id="liveRefreshBadge" class="badge bg-secondary">
                        <i class="bi bi-arrow-repeat me-1"></i> Auto-refresh in <span id="countdown">30</span>s
                    </span>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- Timeline -->
        <?php if (!empty($timeline)): ?>
        <div class="card track-card" id="timelineCard">
            <div class="card-header bg-white">
                <i class="bi bi-clock-history me-1"></i> Status History
            </div>
            <div class="card-body" id="timelineBody">
                <?php foreach ($timeline as $i => $evt): ?>
                <div class="d-flex gap-3 mb-3">
                    <div class="d-flex flex-column align-items-center">
                        <div class="timeline-dot"><?= $i + 1 ?></div>
                        <?php if ($i < count($timeline) - 1): ?>
                        <div style="width:2px;flex:1;background:var(--clr-border);margin-top:4px"></div>
                        <?php endif; ?>
                    </div>
                    <div class="pb-2" style="flex:1">
                        <div class="d-flex justify-content-between flex-wrap">
                            <span class="badge badge-<?= str_replace('_','',$evt['status_slug']) ?>">
                                <?= htmlspecialchars($evt['status_name'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                            <small class="text-muted">
                                <?= date('d M Y, H:i', strtotime($evt['changed_at'])) ?>
                            </small>
                        </div>
                        <div class="small text-muted mt-1">
                            By <strong><?= htmlspecialchars($evt['updated_by'], ENT_QUOTES, 'UTF-8') ?></strong>
                            <?php if ($evt['remark']): ?>
                            — <?= htmlspecialchars($evt['remark'], ENT_QUOTES, 'UTF-8') ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

    </div><!-- /resultPanel -->

    <!-- Error panel -->
    <?php if ($code !== '' && !$complaint): ?>
    <div class="card track-card">
        <div class="card-body text-center text-muted py-4">
            <i class="bi bi-search fs-3 d-block mb-2"></i>
            No complaint found with code
            <strong><?= htmlspecialchars($code, ENT_QUOTES, 'UTF-8') ?></strong>.
            <div class="mt-2 small">Check the code format: EL-YYYY-NNNNN</div>
        </div>
    </div>
    <?php endif; ?>

    <div class="text-center mt-3">
        <a href="<?= BASE_URL ?>auth/login.php"
           class="text-white-50 small text-decoration-none">
            <i class="bi bi-box-arrow-in-right me-1"></i> Staff / Admin Login
        </a>
    </div>

</div><!-- /track-wrap -->

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-YvpcrYf0tY3lHB60NNkmXc4s9bIOgUxi8T/jzmcqTuWVboSwRJhqJl16/n4p1p1p"
        crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"
        integrity="sha256-/JqT3SQfawRcv/BIHPThkBvs0OEvtFFmqPF/lYI/Cxo="
        crossorigin="anonymous"></script>

<script>
'use strict';

const BASE_URL   = document.querySelector('meta[name="base-url"]').content;
const TRACK_API  = BASE_URL + 'complaints/track.php';
const REFRESH_S  = 30;   // auto-refresh interval in seconds

let _countdown  = REFRESH_S;
let _timer      = null;
let _currentCode= <?= json_encode($code) ?>;

// ── Build status card HTML from API response ──────────────
function buildStatusCard(c) {
    const slaHtml = c.sla_deadline
        ? `<div class="col-6"><i class="bi bi-clock me-1"></i>SLA: ${c.sla_deadline}</div>`
        : '';
    const escHtml = c.escalated
        ? `<div class="alert alert-danger py-1 small mb-2">
               <i class="bi bi-exclamation-octagon me-1"></i>
               This complaint has been escalated for urgent attention.
           </div>`
        : '';
    return `
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
            <div>
                <div class="text-muted small mb-1">Complaint Code</div>
                <div class="fw-bold fs-5">${c.code}</div>
            </div>
            <span class="status-pill" style="background:${c.color}">${c.status}</span>
        </div>
        <div class="fw-semibold mb-2">${c.title}</div>
        <div class="row g-2 small text-muted mb-3">
            <div class="col-6"><i class="bi bi-tag me-1"></i>${c.category}</div>
            <div class="col-6"><i class="bi bi-geo-alt me-1"></i>${c.location}</div>
            <div class="col-6"><i class="bi bi-calendar me-1"></i>${c.submitted}</div>
            ${slaHtml}
        </div>
        ${escHtml}
        <div class="d-flex justify-content-between align-items-center">
            <span class="badge bg-light text-dark border">Priority: ${c.priority.charAt(0).toUpperCase() + c.priority.slice(1)}</span>
            <span id="liveRefreshBadge" class="badge bg-secondary">
                <i class="bi bi-arrow-repeat me-1"></i> Auto-refresh in <span id="countdown">${_countdown}</span>s
            </span>
        </div>`;
}

// ── Build timeline HTML from API response ─────────────────
function buildTimeline(events) {
    if (!events.length) return '<p class="text-muted small">No history yet.</p>';
    return events.map((e, i) => `
        <div class="d-flex gap-3 mb-3">
            <div class="d-flex flex-column align-items-center">
                <div class="timeline-dot">${i + 1}</div>
                ${i < events.length - 1
                    ? '<div style="width:2px;flex:1;background:var(--clr-border);margin-top:4px"></div>'
                    : ''}
            </div>
            <div class="pb-2" style="flex:1">
                <div class="d-flex justify-content-between flex-wrap">
                    <span class="badge badge-${e.slug.replace('_','')}">${e.status}</span>
                    <small class="text-muted">${e.time}</small>
                </div>
                <div class="small text-muted mt-1">
                    By <strong>${e.updated_by}</strong>
                    ${e.remark ? '— ' + e.remark : ''}
                </div>
            </div>
        </div>`).join('');
}

// ── Fetch + refresh ───────────────────────────────────────
function fetchStatus(code) {
    $.getJSON(TRACK_API, { ajax: 1, code: code })
        .then(res => {
            if (!res.ok) return;
            $('#statusCard .card-body').html(buildStatusCard(res.complaint));
            if ($('#timelineCard').length) {
                $('#timelineBody').html(buildTimeline(res.timeline));
            }
        })
        .catch(() => {});   // fail silently — page data still valid
}

// ── Countdown timer ───────────────────────────────────────
function startCountdown(code) {
    clearInterval(_timer);
    _countdown = REFRESH_S;

    _timer = setInterval(() => {
        _countdown--;
        $('#countdown').text(_countdown);
        if (_countdown <= 0) {
            _countdown = REFRESH_S;
            fetchStatus(code);
        }
    }, 1000);
}

// ── Form submit — AJAX instead of page reload ─────────────
$('#trackFrm').on('submit', function(e) {
    const code = $('#trackCode').val().trim().toUpperCase();
    if (!code) return;

    e.preventDefault();
    clearInterval(_timer);

    $.getJSON(TRACK_API, { ajax: 1, code })
        .then(res => {
            if (!res.ok) {
                $('#resultPanel').addClass('d-none');
                // Show inline error
                const errHtml = `
                    <div class="card track-card mt-3">
                        <div class="card-body text-center text-muted py-4">
                            <i class="bi bi-search fs-3 d-block mb-2"></i>
                            ${res.msg}
                        </div>
                    </div>`;
                $('#resultPanel').after(errHtml);
                return;
            }

            _currentCode = code;
            // Update URL without reload
            window.history.pushState({}, '', '?code=' + encodeURIComponent(code));

            $('#resultPanel').removeClass('d-none');
            $('#statusCard .card-body').html(buildStatusCard(res.complaint));

            // Show/build timeline card
            if (!$('#timelineCard').length) {
                $('#statusCard').after(`
                    <div class="card track-card mt-3" id="timelineCard">
                        <div class="card-header bg-white">
                            <i class="bi bi-clock-history me-1"></i> Status History
                        </div>
                        <div class="card-body" id="timelineBody"></div>
                    </div>`);
            }
            $('#timelineBody').html(buildTimeline(res.timeline));
            startCountdown(code);
        })
        .catch(() => {});
});

// ── Boot: start countdown if code present on load ─────────
$(function() {
    if (_currentCode) {
        startCountdown(_currentCode);
    }
});
</script>

</body>
</html>
