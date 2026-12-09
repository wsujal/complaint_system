<?php
/**
 * logout.php — Session teardown
 * Clears session data, destroys session, redirects to login.
 */

declare(strict_types=1);

define('ROOT', dirname(__DIR__));

require_once ROOT . '/config/constants.php';
require_once ROOT . '/includes/auth_guard.php';

// Tear down session properly
$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(), '',
        time() - 3600,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

session_destroy();

header('Location: ' . BASE_URL . 'auth/login.php?ref=logout');
exit;
