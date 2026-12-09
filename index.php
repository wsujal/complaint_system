<?php
/**
 * index.php — Application entry point
 * Redirects authenticated users to their dashboard,
 * unauthenticated users to login.
 */

declare(strict_types=1);

define('ROOT', __DIR__);

require_once ROOT . '/config/constants.php';
require_once ROOT . '/includes/auth_guard.php';

// If already logged in → send to role dashboard
if (!empty($_SESSION['usr_id'])) {
    $slug = currentRoleSlug();
    header('Location: ' . BASE_URL . 'dashboard/' . $slug . '.php');
    exit;
}

// Not logged in → login page
header('Location: ' . BASE_URL . 'auth/login.php');
exit;
