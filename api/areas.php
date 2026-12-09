<?php
/**
 * api/areas.php — Area hierarchy JSON API
 *
 * Returns active child areas for a given parent.
 * Used by AJAX dependent dropdowns on complaint form.
 *
 * GET params:
 *   ?lvl=2&parent=<campus_id>    → returns buildings under campus
 *   ?lvl=3&parent=<building_id>  → returns spots under building
 *   ?lvl=1                       → returns all active campuses
 *
 * Response shape:
 *   { "ok": true,  "data": [ { "id": 1, "name": "..." }, ... ] }
 *   { "ok": false, "msg": "reason" }
 *
 * This is API endpoint 1 of 2 required by the assignment.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/config/db.php';
require_once ROOT . '/includes/auth_guard.php';

// ── Force JSON response regardless of outcome ─────────────
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');   // prevent MIME sniffing

// ── Must be logged in — no public API access ──────────────
if (empty($_SESSION['usr_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'msg' => 'Unauthorised']);
    exit;
}

// ── Input sanitisation ────────────────────────────────────
$lvl      = isset($_GET['lvl'])    && is_numeric($_GET['lvl'])    ? (int)$_GET['lvl']    : 0;
$parentId = isset($_GET['parent']) && is_numeric($_GET['parent']) ? (int)$_GET['parent'] : null;

// Validate level
if (!in_array($lvl, [1, 2, 3], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'msg' => 'Invalid level parameter']);
    exit;
}

// Level 2 and 3 require a parent
if ($lvl > 1 && !$parentId) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'msg' => 'Parent ID required for this level']);
    exit;
}

// ── Query ─────────────────────────────────────────────────
try {
    if ($lvl === 1) {
        // All active campuses — no parent filter
        $stmt = $pdo->prepare("
            SELECT area_id AS id, area_name AS name
            FROM   area_master
            WHERE  area_lvl  = 1
            AND    is_active = 1
            ORDER  BY area_name ASC
        ");
        $stmt->execute();

    } else {
        // Children of given parent at requested level
        $stmt = $pdo->prepare("
            SELECT area_id AS id, area_name AS name
            FROM   area_master
            WHERE  area_lvl  = ?
            AND    parent_id = ?
            AND    is_active = 1
            ORDER  BY area_name ASC
        ");
        $stmt->execute([$lvl, $parentId]);
    }

    $rows = $stmt->fetchAll();

    echo json_encode([
        'ok'    => true,
        'data'  => $rows,
        'count' => count($rows),
    ]);

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'ok'  => false,
        'msg' => APP_DEBUG ? $e->getMessage() : 'Server error',
    ]);
}
