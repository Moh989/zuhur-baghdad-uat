<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Baghdad');

define('BASE_PATH', dirname(__DIR__));
define('APP_NAME', 'مدارس زهور بغداد');
define('APP_CURRENCY', 'د.ع');

require_once BASE_PATH . '/core/error_handler.php';
app_boot_error_logger();
app_register_error_handlers();

require_once BASE_PATH . '/core/functions.php';
$isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
if (session_status() !== PHP_SESSION_ACTIVE) {
    // Keep PHP's session storage available for the longest duration allowed by settings.
    // The exact lifetime is enforced after the database connection is ready.
    ini_set('session.gc_maxlifetime', '604800');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    $sessionDirectory = BASE_PATH . '/storage/private/sessions';
    if (!is_dir($sessionDirectory) && !mkdir($sessionDirectory, 0700, true) && !is_dir($sessionDirectory)) {
        throw new RuntimeException('UAT session storage is not writable.');
    }
    session_save_path($sessionDirectory);
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => base_url() . '/',
        'domain' => '',
        'secure' => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name('ZUHUR_UAT_SESSION');
    session_start();
}

if (!headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}

require_once BASE_PATH . '/config/database.php';
require_once BASE_PATH . '/core/security.php';
require_once BASE_PATH . '/core/auth.php';
require_once BASE_PATH . '/includes/functions/numbering_functions.php';
require_once BASE_PATH . '/includes/functions/audit_functions.php';
require_once BASE_PATH . '/includes/functions/print_functions.php';
require_once BASE_PATH . '/includes/functions/developer_functions.php';
require_once BASE_PATH . '/includes/functions/developer_tools_functions.php';
require_once BASE_PATH . '/includes/functions/hr_functions.php';
require_once BASE_PATH . '/includes/functions/attendance_functions.php';
require_once BASE_PATH . '/includes/functions/attendance_report_functions.php';
require_once BASE_PATH . '/includes/functions/attendance_leave_report_functions.php';
require_once BASE_PATH . '/includes/functions/pdf_functions.php';
require_once BASE_PATH . '/includes/functions/student_reset_functions.php';
require_once BASE_PATH . '/includes/functions/factory_reset_functions.php';
require_once BASE_PATH . '/includes/functions/initial_setup_functions.php';
require_once BASE_PATH . '/includes/functions/academic_year_functions.php';
require_once BASE_PATH . '/includes/functions/accounting_functions.php';
require_once BASE_PATH . '/includes/functions/financial_year_closing_functions.php';
require_once BASE_PATH . '/includes/functions/payments_functions.php';
require_once BASE_PATH . '/core/finance.php';

$pdo = null;
$databaseError = null;

pdf_output_buffer_start();

try {
    $pdo = Database::connect();
    $uatReady = fetch_value($pdo, "SELECT setting_value FROM system_settings WHERE setting_key = 'uat_initialized' AND deleted_at IS NULL");
    if ((string) $uatReady !== '1') {
        throw new RuntimeException('Run tools/initialize.php on the UAT database first.');
    }

    /*
     * Database migrations, index creation and financial reconciliation never
     * belong to a web request. On a populated installation an ALTER TABLE can
     * exceed the PHP timeout and make every page appear unavailable. New
     * installations receive the full schema from database/schema.sql, while
     * controlled maintenance tools invoke migration helpers explicitly.
     */
    enforce_session_lifetime($pdo);
    refresh_session_permissions($pdo);
    enforce_developer_maintenance($pdo);
    enable_developer_simulation($pdo);
    touch_current_user_activity($pdo);
} catch (Throwable $exception) {
    $pdo = null;
    $databaseError = 'قاعدة UAT غير متاحة أو غير مهيأة. تحقق من config/database.local.php وشغّل أداة التهيئة على قاعدة الاختبار فقط.';
    error_log($exception->getMessage());
}
