<?php
require_once __DIR__ . '/core/bootstrap.php';
require_login();

$isAuthorizedDeveloper = $pdo instanceof PDO && developer_session_is_authorized($pdo);
$isDeveloperPreview = $isAuthorizedDeveloper && (string) ($_GET['preview'] ?? '') === '1';
if (!$pdo instanceof PDO || !developer_maintenance_enabled($pdo) || ($isAuthorizedDeveloper && !$isDeveloperPreview)) {
    redirect($isAuthorizedDeveloper ? 'modules/developer/index.php' : 'dashboard.php');
}

$isAuthPage = true;
$pageTitle = 'النظام قيد الصيانة';
$title = developer_setting($pdo, 'maintenance_title', 'النظام قيد الصيانة');
$message = developer_setting($pdo, 'maintenance_message', 'الرجاء الانتظار قليلاً والمحاولة في وقت لاحق.');
$schoolAbout = developer_setting($pdo, 'maintenance_school_about', 'مدارس زهور بغداد بيئة تعليمية تهتم بالطالب علمياً وتربوياً.');
$systemAbout = developer_setting($pdo, 'maintenance_system_about', 'نظام متكامل لإدارة الطلاب والأقساط والمدفوعات والحسابات والتقارير المالية.');
include BASE_PATH . '/includes/header.php';
?>
<main class="maintenance-page">
    <section class="maintenance-shell">
        <header class="maintenance-brand">
            <img src="<?= e(school_logo_url($pdo)) ?>" alt="شعار <?= e(school_system_name($pdo)) ?>">
            <div><strong><?= e(school_system_name($pdo)) ?></strong><span><?= e(school_print_address($pdo)) ?></span></div>
        </header>
        <div class="maintenance-status"><span></span><strong><?= e($title) ?></strong><p><?= e($message) ?></p></div>
        <div class="maintenance-slider" data-maintenance-slider>
            <article class="active"><span>عن المدرسة</span><h2><?= e(school_system_name($pdo)) ?></h2><p><?= e($schoolAbout) ?></p></article>
            <article><span>عن النظام</span><h2>الإدارة المالية والمدرسية</h2><p><?= e($systemAbout) ?></p></article>
            <article><span>أثناء الانتظار</span><h2>نعمل على تحسين الخدمة</h2><p>سيُعاد فتح النظام فور انتهاء أعمال الصيانة، مع المحافظة على سلامة البيانات والحركات المالية.</p></article>
        </div>
        <div class="maintenance-dots"><button class="active" type="button" aria-label="الشريحة الأولى"></button><button type="button" aria-label="الشريحة الثانية"></button><button type="button" aria-label="الشريحة الثالثة"></button></div>
        <footer><span>آخر تحقق: <?= e(short_datetime(date('Y-m-d H:i:s'))) ?></span><?php if ($isDeveloperPreview): ?><a href="<?= url('modules/developer/index.php') ?>">العودة إلى لوحة المطور</a><?php else: ?><a href="<?= url('logout.php') ?>">تسجيل الخروج</a><?php endif; ?></footer>
    </section>
</main>
<script>
(() => {
    const slides = [...document.querySelectorAll('[data-maintenance-slider] article')];
    const dots = [...document.querySelectorAll('.maintenance-dots button')];
    let current = 0;
    const show = (index) => {
        current = index % slides.length;
        slides.forEach((slide, i) => slide.classList.toggle('active', i === current));
        dots.forEach((dot, i) => dot.classList.toggle('active', i === current));
    };
    dots.forEach((dot, i) => dot.addEventListener('click', () => show(i)));
    window.setInterval(() => show(current + 1), 5500);
    window.setTimeout(() => window.location.reload(), 30000);
})();
</script>
<?php include BASE_PATH . '/includes/footer.php'; ?>
