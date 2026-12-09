<?php
/**
 * auth_guard.php — Session authentication gate
 *
 * Include at top of every protected page:
 *   require_once ROOT . '/includes/auth_guard.php';
 *
 * Optionally restrict to specific roles:
 *   guardRole([ROLE_ADMIN]);
 *   guardRole([ROLE_ADMIN, ROLE_STAFF]);
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';

// Start session with secure settings (once only)
if (session_status() === PHP_SESSION_NONE) {
    session_name(SESSION_NAME);
    session_set_cookie_params([
        'lifetime' => SESSION_LIFETIME,
        'path'     => '/',
        'secure'   => false,   // true on HTTPS — set true before production
        'httponly' => true,    // JS cannot read session cookie
        'samesite' => 'Strict',
    ]);
    session_start();
}

/**
 * Redirect to login if not authenticated.
 * Call this on every protected page.
 */
function guardAuth(): void
{
    if (empty($_SESSION['usr_id'])) {
        header('Location: ' . BASE_URL . 'auth/login.php?ref=guard');
        exit;
    }

    // Idle timeout check
    if (isset($_SESSION['last_active'])) {
        if ((time() - $_SESSION['last_active']) > SESSION_LIFETIME) {
            session_unset();
            session_destroy();
            header('Location: ' . BASE_URL . 'auth/login.php?ref=timeout');
            exit;
        }
    }
    $_SESSION['last_active'] = time();
}

/**
 * Restrict page to specific roles.
 * Always call guardAuth() before guardRole().
 *
 * @param int[] $allowed  Array of allowed ROLE_* constants
 */
function guardRole(array $allowed): void
{
    if (!in_array($_SESSION['role_id'] ?? 0, $allowed, true)) {
        http_response_code(403);
        header('Location: ' . BASE_URL . 'auth/login.php?ref=forbidden');
        exit;
    }
}

/**
 * Quick helpers — use in views to conditionally show UI elements
 */
function isAdmin(): bool { return ($_SESSION['role_id'] ?? 0) === ROLE_ADMIN; }
function isStaff(): bool { return ($_SESSION['role_id'] ?? 0) === ROLE_STAFF; }
function isUser():  bool { return ($_SESSION['role_id'] ?? 0) === ROLE_USER;  }

/**
 * Returns current logged-in user's display name
 */
function currentUserName(): string
{
    return htmlspecialchars($_SESSION['full_name'] ?? 'Unknown', ENT_QUOTES, 'UTF-8');
}

/**
 * Returns current logged-in user's role slug
 */
function currentRoleSlug(): string
{
    return $_SESSION['role_slug'] ?? '';
}
