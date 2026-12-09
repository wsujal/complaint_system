<?php
/**
 * footer.php — Shared closing tags + scripts
 * Included at bottom of every protected page.
 */

defined('APP_NAME') || die('Direct access not permitted.');
?>

</main><!-- /.main-wrap -->

<footer class="app-footer" style="margin-left: var(--sidebar-w);">
    <?= APP_NAME ?> &nbsp;|&nbsp; <?= APP_VERSION ?>
    &nbsp;&mdash;&nbsp; Web Programming (3160713) &nbsp;|&nbsp; GEC Bhavnagar
</footer>

<!-- Bootstrap 5 JS bundle (includes Popper) -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
        integrity="sha384-YvpcrYf0tY3lHB60NNkmXc4s9bIOgUxi8T/jzmcqTuWVboSwRJhqJl16/n4p1p1p"
        crossorigin="anonymous"></script>

<!-- jQuery 3.7 (needed for AJAX features, Phase 5+) -->
<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"
        integrity="sha256-/JqT3SQfawRcv/BIHPThkBvs0OEvtFFmqPF/lYI/Cxo="
        crossorigin="anonymous"></script>

<!-- App JS -->
<script src="<?= BASE_URL ?>assets/js/main.js"></script>

<!-- Per-page JS block (optional — set $pageScript in including file) -->
<?php if (!empty($pageScript)): ?>
<script src="<?= BASE_URL ?>assets/js/<?= htmlspecialchars($pageScript, ENT_QUOTES, 'UTF-8') ?>"></script>
<?php endif; ?>

</body>
</html>
