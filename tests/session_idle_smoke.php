<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/core/auth.php';

$now = 1_800_000_000;
$fiveMinutes = 5;

if (session_idle_expired($now - 299, $now, $fiveMinutes)) {
    throw new RuntimeException('تم إنهاء الجلسة قبل اكتمال مهلة الخمول.');
}
if (!session_idle_expired($now - 300, $now, $fiveMinutes)) {
    throw new RuntimeException('لم تنته الجلسة عند اكتمال مهلة الخمول.');
}
if (session_idle_expired(0, $now, $fiveMinutes)) {
    throw new RuntimeException('وقت النشاط غير المهيأ يجب ألا ينهي الجلسة مباشرة.');
}
if (session_idle_expired($now + 10, $now, $fiveMinutes)) {
    throw new RuntimeException('انحراف ساعة الخادم يجب ألا ينهي الجلسة.');
}
if (session_idle_expired($now - 599, $now, 10)) {
    throw new RuntimeException('تجديد النشاط لم يحافظ على الجلسة ضمن المهلة الجديدة.');
}

echo "session idle smoke: ok\n";
