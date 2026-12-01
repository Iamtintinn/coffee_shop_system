<?php
$pageHeaderTitle = $pageHeaderTitle ?? ($page_title ?? '');
$pageHeaderSubtitle = $pageHeaderSubtitle ?? ($page_subtitle ?? '');
$pageHeaderActions = $pageHeaderActions ?? ($page_actions ?? '');
$pageHeaderEyebrow = $pageHeaderEyebrow ?? '';
?>
<header class="page-header app-page-header">
    <div class="page-header-left">
        <?php if ($pageHeaderEyebrow !== ''): ?>
            <span class="app-page-eyebrow"><?= htmlspecialchars((string) $pageHeaderEyebrow, ENT_QUOTES, 'UTF-8') ?></span>
        <?php endif; ?>
        <h1><?= htmlspecialchars((string) $pageHeaderTitle, ENT_QUOTES, 'UTF-8') ?></h1>
        <?php if ($pageHeaderSubtitle !== ''): ?>
            <p><?= htmlspecialchars((string) $pageHeaderSubtitle, ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
        <div class="page-header-accent"></div>
    </div>
    <?php if ($pageHeaderActions !== ''): ?>
        <div class="page-header-actions"><?= $pageHeaderActions ?></div>
    <?php endif; ?>
</header>
