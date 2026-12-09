<?php
/**
 * flash.php — Flash message helper
 * Sets a one-time session message consumed by header.php.
 *
 * Usage:
 *   flashMsg('Category added successfully.', 'success');
 *   flashMsg('Something went wrong.', 'danger');
 *
 * Types map to Bootstrap alert classes:
 *   success | danger | warning | info
 */

declare(strict_types=1);

function flashMsg(string $msg, string $type = 'success'): void
{
    $allowed = ['success', 'danger', 'warning', 'info'];
    $_SESSION['flash'] = [
        'msg'  => $msg,
        'type' => in_array($type, $allowed, true) ? $type : 'info',
    ];
}
