<?php
declare(strict_types=1);

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): bool
{
    $posted = $_POST['csrf_token'] ?? '';
    return is_string($posted) && hash_equals($_SESSION['csrf_token'] ?? '', $posted);
}

function require_csrf(): void
{
    if (!verify_csrf()) {
        set_flash('danger', 'انتهت صلاحية الطلب أو أن رمز الحماية غير صحيح.');
        redirect($_SERVER['HTTP_REFERER'] ?? 'dashboard.php');
    }
}

function clean_string(?string $value): string
{
    return trim(strip_tags((string) $value));
}
