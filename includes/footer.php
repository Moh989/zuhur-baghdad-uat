<?php if (!$isAuthPage): ?>
        </section>
    </main>
</div>
<?php endif; ?>
<?php if (empty($isPdfOutput)): ?>
    <?php $jsVersion = is_file(BASE_PATH . '/assets/js/app.js') ? (string) filemtime(BASE_PATH . '/assets/js/app.js') : (string) time(); ?>
    <script src="<?= asset('js/app.js') ?>?v=<?= e($jsVersion) ?>"></script>
<?php endif; ?>
</body>
</html>
