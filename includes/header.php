<?php
$schoolSystemName = school_system_name($pdo instanceof PDO ? $pdo : null);
$pageTitle = $pageTitle ?? $schoolSystemName;
$activePage = $activePage ?? 'dashboard';
$breadcrumb = $breadcrumb ?? [];
$isAuthPage = $isAuthPage ?? false;
$currentUser = (!$isAuthPage && $pdo instanceof PDO) ? current_user($pdo) : null;
$isPdfOutput = $isPdfOutput ?? !empty($GLOBALS['isPdfOutput']);
$sessionIdleSeconds = (!$isAuthPage && $pdo instanceof PDO && is_logged_in())
    ? session_lifetime_minutes($pdo) * 60
    : 0;
$cssVersion = is_file(BASE_PATH . '/assets/css/style.css') ? (string) filemtime(BASE_PATH . '/assets/css/style.css') : (string) time();
$theme = [
    'primary_color' => '#118C44',
    'primary_dark' => '#0D6933',
    'secondary_color' => '#FCDB06',
    'accent_color' => '#FCDB06',
];
?>
<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <title><?= e($pageTitle) ?> - <?= e($schoolSystemName) ?></title>
    <?php if (!$isPdfOutput): ?>
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@400;500;600;700;800&display=swap" rel="stylesheet">
        <link rel="stylesheet" href="<?= asset('css/style.css') ?>?v=<?= e($cssVersion) ?>">
    <?php endif; ?>
    <?php if (!$isPdfOutput): ?>
        <style>
            :root {
                --primary-color: <?= e($theme['primary_color']) ?>;
                --primary-dark: <?= e($theme['primary_dark']) ?>;
                --secondary-color: <?= e($theme['secondary_color']) ?>;
                --accent-color: <?= e($theme['accent_color']) ?>;
                --print-logo-image: url("<?= e(school_logo_url($pdo instanceof PDO ? $pdo : null)) ?>");
            }
        </style>
    <?php endif; ?>
</head>
<body class="<?= $isAuthPage ? 'auth-body' : 'app-body' ?>" data-session-idle-seconds="<?= e((string) $sessionIdleSeconds) ?>">
<?php if (!$isAuthPage): ?>
<div class="app-shell">
    <?php include BASE_PATH . '/includes/sidebar.php'; ?>
    <main class="main-panel">
        <?php include BASE_PATH . '/includes/topbar.php'; ?>
        <section class="content-panel">
            <?php if (!$isPdfOutput): ?><div class="alert alert-warning no-print"><strong>UAT</strong> | نسخة اختبار</div><?php endif; ?>
            <?php if ($databaseError): ?>
                <div class="alert alert-danger"><?= e($databaseError) ?></div>
            <?php endif; ?>
            <?php foreach (get_flash() as $flash): ?>
                <div class="alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
            <?php endforeach; ?>
            <?php if (empty($hidePageHeading)): ?>
                <div class="page-heading">
                    <div>
                        <h1><?= e($pageTitle) ?></h1>
                        <?php if ($breadcrumb): ?>
                            <nav class="breadcrumb" aria-label="مسار الصفحة">
                                <a href="<?= url('dashboard.php') ?>">الرئيسية</a>
                                <?php foreach ($breadcrumb as $item): ?>
                                    <span>/</span><span><?= e($item) ?></span>
                                <?php endforeach; ?>
                            </nav>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
<?php else: ?>
    <?php foreach (get_flash() as $flash): ?>
        <div class="auth-flash alert alert-<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
    <?php endforeach; ?>
<?php endif; ?>
