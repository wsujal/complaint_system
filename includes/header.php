<?php
/**
 * header.php — Shared HTML head + topbar + sidebar
 *
 * Expects these vars set by the including page:
 *   $pageTitle   string   — shown in <title> and page header
 *   $activeNav   string   — slug matching sidebar link (e.g. 'dashboard')
 *
 * auth_guard must already be included before this file.
 */

defined('APP_NAME') || die('Direct access not permitted.');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="base-url"    content="<?= BASE_URL ?>">
    <meta name="csrf-token"  content=""><!-- Phase 5: CSRF tokens added -->

    <title><?= htmlspecialchars($pageTitle ?? 'Dashboard', ENT_QUOTES, 'UTF-8') ?> — <?= APP_NAME ?></title>

    <!-- Bootstrap 5.3 CDN -->
    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH"
          crossorigin="anonymous">

    <!-- Bootstrap Icons CDN -->
    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- App CSS -->
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/main.css">
</head>
<body>

<!-- ── Topbar ─────────────────────────────────────────── -->
<nav class="topbar">
    <a class="topbar__brand" href="<?= BASE_URL ?>dashboard/<?= currentRoleSlug() ?>.php">
        <span class="dot"></span>
        <?= APP_NAME ?>
    </a>

    <div class="topbar__right">
        <span class="topbar__user">
            <span class="topbar__avatar">
                <?= strtoupper(substr(currentUserName(), 0, 1)) ?>
            </span>
            <?= currentUserName() ?>
            <span class="badge bg-secondary ms-1" style="font-size:.65rem">
                <?= ucfirst(currentRoleSlug()) ?>
            </span>
        </span>
        <a href="<?= BASE_URL ?>auth/logout.php"
           class="btn btn-sm btn-outline-light"
           data-confirm="Log out?">
            <i class="bi bi-box-arrow-right"></i> Logout
        </a>
    </div>
</nav>

<!-- ── Sidebar ────────────────────────────────────────── -->
<aside class="sidebar">

    <?php if (isAdmin()): ?>
    <div class="sidebar__section">Admin</div>
    <a class="sidebar__link <?= ($activeNav ?? '') === 'dashboard' ? 'active' : '' ?>"
       href="<?= BASE_URL ?>dashboard/admin.php">
        <i class="bi bi-speedometer2"></i> Dashboard
    </a>
    <a class="sidebar__link <?= ($activeNav ?? '') === 'complaints' ? 'active' : '' ?>"
       href="<?= BASE_URL ?>complaints/all_complaints.php">
        <i class="bi bi-exclamation-circle"></i> All Complaints
    </a>
    <a class="sidebar__link <?= ($activeNav ?? '') === 'reopen_approvals' ? 'active' : '' ?>"
       href="<?= BASE_URL ?>admin/reopen_approvals.php">
        <i class="bi bi-arrow-repeat"></i> Reopen Approvals
    </a>
    <a class="sidebar__link <?= ($activeNav ?? '') === 'escalate_sla' ? 'active' : '' ?>"
       href="<?= BASE_URL ?>admin/escalate_sla.php">
        <i class="bi bi-alarm"></i> SLA Escalation
    </a>

    <div class="sidebar__section">Masters</div>
    <a class="sidebar__link <?= ($activeNav ?? '') === 'categories' ? 'active' : '' ?>"
       href="<?= BASE_URL ?>masters/categories/index.php">
        <i class="bi bi-tags"></i> Categories
    </a>
    <a class="sidebar__link <?= ($activeNav ?? '') === 'areas' ? 'active' : '' ?>"
       href="<?= BASE_URL ?>masters/areas/index.php">
        <i class="bi bi-geo-alt"></i> Area Master
    </a>
    <a class="sidebar__link <?= ($activeNav ?? '') === 'users' ? 'active' : '' ?>"
       href="<?= BASE_URL ?>admin/users.php">
        <i class="bi bi-people"></i> Users
    </a>

    <div class="sidebar__section">Reports</div>
    <a class="sidebar__link <?= ($activeNav ?? '') === 'reports' ? 'active' : '' ?>"
       href="<?= BASE_URL ?>reports/area_trend.php">
        <i class="bi bi-bar-chart-line"></i> Area Trend Report
    </a>

    <?php elseif (isStaff()): ?>
    <div class="sidebar__section">Staff</div>
    <a class="sidebar__link <?= ($activeNav ?? '') === 'dashboard' ? 'active' : '' ?>"
       href="<?= BASE_URL ?>dashboard/staff.php">
        <i class="bi bi-speedometer2"></i> Dashboard
    </a>
    <a class="sidebar__link <?= ($activeNav ?? '') === 'my_complaints' ? 'active' : '' ?>"
       href="<?= BASE_URL ?>staff/my_work.php">
        <i class="bi bi-list-task"></i> My Work
    </a>

    <?php elseif (isUser()): ?>
    <div class="sidebar__section">My Account</div>
    <a class="sidebar__link <?= ($activeNav ?? '') === 'dashboard' ? 'active' : '' ?>"
       href="<?= BASE_URL ?>dashboard/user.php">
        <i class="bi bi-speedometer2"></i> Dashboard
    </a>
    <a class="sidebar__link <?= ($activeNav ?? '') === 'new_complaint' ? 'active' : '' ?>"
       href="<?= BASE_URL ?>complaints/register.php">
        <i class="bi bi-plus-circle"></i> New Complaint
    </a>
    <a class="sidebar__link <?= ($activeNav ?? '') === 'my_complaints' ? 'active' : '' ?>"
       href="<?= BASE_URL ?>complaints/my_complaints.php">
        <i class="bi bi-clock-history"></i> My Complaints
    </a>
    <a class="sidebar__link <?= ($activeNav ?? '') === 'track' ? 'active' : '' ?>"
       href="<?= BASE_URL ?>complaints/track.php">
        <i class="bi bi-search"></i> Track Complaint
    </a>
    <?php endif; ?>

</aside>

<!-- ── Page content starts ────────────────────────────── -->
<main class="main-wrap">

<?php
// Flash message display (set via $_SESSION['flash'])
if (!empty($_SESSION['flash'])):
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
?>
<div class="alert alert-<?= htmlspecialchars($flash['type'], ENT_QUOTES, 'UTF-8') ?> alert-dismissible"
     role="alert" data-auto-dismiss="4000">
    <?= htmlspecialchars($flash['msg'], ENT_QUOTES, 'UTF-8') ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
<?php endif; ?>
