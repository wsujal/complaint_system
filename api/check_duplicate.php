<?php
/**
 * api/check_duplicate.php — Duplicate complaint check API
 * JSON API endpoint #2 of 2 required by assignment.
 *
 * Called via AJAX before form submission to warn user of
 * an existing open complaint for the same area + category.
 *
 * GET params:
 *   ?cat_id=<id>&area_id=<id>
 *
 * Response:
 *   { "ok": true,  "duplicate": false }
 *   { "ok": true,  "duplicate": true, "code": "EL-2025-00001", "status": "In Progress" }
 *   { "ok": false, "msg": "reason" }
 *
 * Only checks complaints NOT closed/resolved within last 7 days.
 * Excludes the requesting user's own complaints (no self-duplicate).
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

// ── Auth gate ─────────────────────────────────────────────
if (empty($_SESSION['usr_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'msg' => 'Unauthorised']);
    exit;
}

// ── Input validation ──────────────────────────────────────
$catId  = isset($_GET['cat_id'])  && is_numeric($_GET['cat_id'])  ? (int)$_GET['cat_id']  : 0;
$areaId = isset($_GET['area_id']) && is_numeric($_GET['area_id']) ? (int)$_GET['area_id'] : 0;

if (!$catId || !$areaId) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'msg' => 'cat_id and area_id are required']);
    exit;
}

// ── Query ─────────────────────────────────────────────────
try {
    $stmt = $pdo->prepare("
        SELECT c.cmplt_code, s.status_name, c.submitted_at
        FROM   complaints c
        JOIN   status_master s ON s.status_id = c.status_id
        WHERE  c.cat_id   = ?
        AND    c.area_id  = ?
        AND    c.usr_id  != ?
        AND    c.status_id NOT IN (?, ?)
        AND    c.submitted_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
        ORDER  BY c.submitted_at DESC
        LIMIT  1
    ");
    $stmt->execute([
        $catId,
        $areaId,
        $_SESSION['usr_id'],
        ST_CLOSED,
        ST_RESOLVED,
    ]);

    $existing = $stmt->fetch();

    if ($existing) {
        echo json_encode([
            'ok'        => true,
            'duplicate' => true,
            'code'      => $existing['cmplt_code'],
            'status'    => $existing['status_name'],
            'filed_ago' => human_time_diff($existing['submitted_at']),
        ]);
    } else {
        echo json_encode(['ok' => true, 'duplicate' => false]);
    }

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'ok'  => false,
        'msg' => APP_DEBUG ? $e->getMessage() : 'Server error',
    ]);
}

// ── Helper ────────────────────────────────────────────────
/**
 * Returns human-readable time difference string.
 * e.g. "2 hours ago", "1 day ago"
 *
 * @param string $datetime  MySQL datetime string
 */
function human_time_diff(string $datetime): string
{
    $diff = time() - strtotime($datetime);

    if ($diff < 3600)  return (int)($diff / 60)  . ' minute(s) ago';
    if ($diff < 86400) return (int)($diff / 3600) . ' hour(s) ago';
    return (int)($diff / 86400) . ' day(s) ago';
}
