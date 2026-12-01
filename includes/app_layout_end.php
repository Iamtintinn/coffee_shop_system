        </main>
        <footer class="app-footer">
            <span>&copy; <?= date('Y') ?> <?= htmlspecialchars(APP_NAME, ENT_QUOTES, 'UTF-8') ?></span>
            <span><?= htmlspecialchars(APP_TAGLINE, ENT_QUOTES, 'UTF-8') ?></span>
        </footer>
    </div>
</div>
<script src="<?= BASE_URL ?>/assets/js/app-shell.js?v=<?= @filemtime(__DIR__ . '/../assets/js/app-shell.js') ?: '1' ?>" defer></script>
<?php require_once __DIR__ . '/footer.php'; ?>
