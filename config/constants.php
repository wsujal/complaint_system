<?php
/**
 * constants.php — App-wide configuration & constants
 * All environment-specific values live here only.
 * Change this file when deploying; nothing else needs touching.
 */

declare(strict_types=1);

// ── Database ──────────────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_PORT', 3306);
define('DB_NAME', 'complaint_db');
define('DB_USER', 'root');
define('DB_PASS', '');          // XAMPP default: empty password

// ── Application ───────────────────────────────────────────
define('APP_NAME',    'EL-Complaint Tracker');
define('APP_VERSION', '1.0.0');
define('APP_DEBUG',   true);    // ⚠ set FALSE before submitting/demo

// Base URL — trailing slash always included
define('BASE_URL', 'http://localhost/complaint_system/');

// ── Personalized SLA (U=42) ───────────────────────────────
define('SLA_RESPONSE_HRS',   6);    // initial response SLA
define('SLA_RESOLUTION_HRS', 54);   // full resolution SLA

// ── Complaint code prefix (D2 = Electrical) ───────────────
define('CMPLT_PREFIX', 'EL');

// ── Role IDs  (must match roles table) ───────────────────
define('ROLE_ADMIN', 1);
define('ROLE_STAFF', 2);
define('ROLE_USER',  3);

// ── Status IDs  (must match status_master table) ──────────
define('ST_SUBMITTED',  1);
define('ST_VERIFIED',   2);
define('ST_ASSIGNED',   3);
define('ST_INPROGRESS', 4);
define('ST_RESOLVED',   5);
define('ST_CLOSED',     6);
define('ST_REOPENED',   7);
define('ST_ESCALATED',  8);

// ── File upload ───────────────────────────────────────────
define('UPLOAD_DIR',      __DIR__ . '/../uploads/');
define('UPLOAD_MAX_KB',   2048);    // 2 MB per file
define('UPLOAD_ALLOWED',  ['image/jpeg', 'image/png', 'application/pdf']);

// ── Session ───────────────────────────────────────────────
define('SESSION_NAME',       'cmplt_sess');
define('SESSION_LIFETIME',   3600);  // 1 hour idle timeout

// ── Cookie  (saved area preference — satisfies cookie requirement) ──
define('COOKIE_AREA',        'pref_area');
define('COOKIE_LIFETIME',    86400); // 24 hours
