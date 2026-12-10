<?php
declare(strict_types=1);

require_once __DIR__ . '/../../core/bootstrap.php';
require_login();
require_system_administrator();
require_permission('users.manage');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit;
}
require_csrf();

if (!$pdo instanceof PDO) {
    set_flash('danger', 'تعذر الاتصال بقاعدة البيانات القديمة.');
    redirect('modules/system/users.php');
}

function user_transfer_sql_literal(PDO $pdo, mixed $value): string
{
    if ($value === null || $value === '') {
        return 'NULL';
    }
    if (is_int($value) || is_float($value)) {
        return (string) $value;
    }
    return $pdo->quote((string) $value);
}

$hasDeveloperFlag = database_column_exists($pdo, 'users', 'is_developer');
$hasHiddenFlag = database_column_exists($pdo, 'users', 'is_hidden');
$hasProtectedFlag = database_column_exists($pdo, 'users', 'is_protected');
$hasAssignedSchool = database_column_exists($pdo, 'users', 'assigned_school_id')
    && database_table_exists($pdo, 'schools');
$normalUserCondition = $hasDeveloperFlag ? ' AND COALESCE(users.is_developer, 0) = 0' : '';
$hiddenSelect = $hasHiddenFlag ? 'users.is_hidden' : '0 AS is_hidden';
$protectedSelect = $hasProtectedFlag ? 'users.is_protected' : '0 AS is_protected';
$schoolSelect = $hasAssignedSchool ? 'assigned_school.code AS assigned_school_code' : 'NULL AS assigned_school_code';
$schoolJoin = $hasAssignedSchool ? 'LEFT JOIN schools AS assigned_school ON assigned_school.id = users.assigned_school_id' : '';

$users = fetch_all(
    $pdo,
    "SELECT users.id, users.name, users.username, users.email, users.password_hash, users.status,
            users.last_login_at, users.created_at, {$hiddenSelect}, {$protectedSelect},
            roles.slug AS role_slug, {$schoolSelect}
     FROM users
     INNER JOIN roles ON roles.id = users.role_id
     {$schoolJoin}
     WHERE users.deleted_at IS NULL
       {$normalUserCondition}
     ORDER BY users.id"
);

if (!$users) {
    set_flash('warning', 'لا توجد حسابات مستخدمين قابلة للتصدير.');
    redirect('modules/system/users.php');
}

$roles = fetch_all(
    $pdo,
    "SELECT DISTINCT roles.name, roles.slug, roles.description
     FROM roles
     INNER JOIN users ON users.role_id = roles.id
     WHERE users.deleted_at IS NULL
       {$normalUserCondition}
     ORDER BY roles.id"
);
$permissions = database_table_exists($pdo, 'permissions')
    ? fetch_all(
        $pdo,
        "SELECT name, slug, module, description
         FROM permissions
         WHERE deleted_at IS NULL
         ORDER BY id"
    )
    : [];
$rolePermissions = database_table_exists($pdo, 'role_permissions')
    ? fetch_all(
        $pdo,
        "SELECT DISTINCT roles.slug AS role_slug, permissions.slug AS permission_slug
         FROM role_permissions
         INNER JOIN roles ON roles.id = role_permissions.role_id
         INNER JOIN permissions ON permissions.id = role_permissions.permission_id
         INNER JOIN users ON users.role_id = roles.id
         WHERE users.deleted_at IS NULL
           AND permissions.deleted_at IS NULL
           {$normalUserCondition}
         ORDER BY roles.slug, permissions.slug"
    )
    : [];
$userPermissions = database_table_exists($pdo, 'user_permissions')
    ? fetch_all(
        $pdo,
        "SELECT users.username, permissions.slug AS permission_slug, user_permissions.allowed
         FROM user_permissions
         INNER JOIN users ON users.id = user_permissions.user_id
         INNER JOIN permissions ON permissions.id = user_permissions.permission_id
         WHERE users.deleted_at IS NULL
           AND permissions.deleted_at IS NULL
           {$normalUserCondition}
         ORDER BY users.username, permissions.slug"
    )
    : [];
$schoolAssignments = database_table_exists($pdo, 'user_school_assignments')
    ? fetch_all(
        $pdo,
        "SELECT users.username, schools.code AS school_code
         FROM user_school_assignments
         INNER JOIN users ON users.id = user_school_assignments.user_id
         INNER JOIN schools ON schools.id = user_school_assignments.school_id
         WHERE users.deleted_at IS NULL
           AND schools.deleted_at IS NULL
           {$normalUserCondition}
         ORDER BY users.username, schools.code"
    )
    : [];

$sql = [
    '-- Zuhur Baghdad users transfer',
    '-- Generated at ' . date('Y-m-d H:i:s') . ' Asia/Baghdad',
    '-- Import after database/schema.sql and database/seed.sql in the new database.',
    '-- Password hashes are preserved; cashbox balances and financial movements are not transferred.',
    'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;',
    'SET FOREIGN_KEY_CHECKS = 0;',
    'START TRANSACTION;',
    '',
];

foreach ($roles as $role) {
    $sql[] = sprintf(
        "INSERT INTO roles (name, slug, description, created_at) VALUES (%s, %s, %s, NOW())\n"
        . "ON DUPLICATE KEY UPDATE name = VALUES(name), description = VALUES(description), deleted_at = NULL, updated_at = NOW();",
        user_transfer_sql_literal($pdo, $role['name']),
        user_transfer_sql_literal($pdo, $role['slug']),
        user_transfer_sql_literal($pdo, $role['description'] ?? null)
    );
}
$sql[] = '';

foreach ($permissions as $permission) {
    $sql[] = sprintf(
        "INSERT INTO permissions (name, slug, module, description, created_at) VALUES (%s, %s, %s, %s, NOW())\n"
        . "ON DUPLICATE KEY UPDATE name = VALUES(name), module = VALUES(module), description = VALUES(description), deleted_at = NULL, updated_at = NOW();",
        user_transfer_sql_literal($pdo, $permission['name']),
        user_transfer_sql_literal($pdo, $permission['slug']),
        user_transfer_sql_literal($pdo, $permission['module']),
        user_transfer_sql_literal($pdo, $permission['description'] ?? null)
    );
}
$sql[] = '';

foreach ($rolePermissions as $assignment) {
    $sql[] = sprintf(
        "INSERT IGNORE INTO role_permissions (role_id, permission_id, created_at)\n"
        . "SELECT roles.id, permissions.id, NOW() FROM roles, permissions\n"
        . "WHERE roles.slug = %s AND permissions.slug = %s;",
        user_transfer_sql_literal($pdo, $assignment['role_slug']),
        user_transfer_sql_literal($pdo, $assignment['permission_slug'])
    );
}
$sql[] = '';

foreach ($users as $user) {
    $assignedSchoolSql = !empty($user['assigned_school_code'])
        ? '(SELECT id FROM schools WHERE code = ' . user_transfer_sql_literal($pdo, $user['assigned_school_code']) . ' LIMIT 1)'
        : 'NULL';
    $createdAt = !empty($user['created_at']) ? $user['created_at'] : date('Y-m-d H:i:s');
    $sql[] = sprintf(
        "INSERT INTO users\n"
        . "(role_id, assigned_school_id, name, username, email, password_hash, status, is_developer, is_hidden, is_protected, last_login_at, created_at, deleted_at)\n"
        . "SELECT roles.id, %s, %s, %s, %s, %s, %s, 0, %d, %d, %s, %s, NULL\n"
        . "FROM roles WHERE roles.slug = %s\n"
        . "ON DUPLICATE KEY UPDATE role_id = VALUES(role_id), assigned_school_id = VALUES(assigned_school_id),\n"
        . "name = VALUES(name), username = VALUES(username), email = VALUES(email), password_hash = VALUES(password_hash),\n"
        . "status = VALUES(status), is_developer = 0, is_hidden = VALUES(is_hidden), is_protected = VALUES(is_protected),\n"
        . "deleted_at = NULL, updated_at = NOW();",
        $assignedSchoolSql,
        user_transfer_sql_literal($pdo, $user['name']),
        user_transfer_sql_literal($pdo, $user['username']),
        user_transfer_sql_literal($pdo, $user['email'] ?? null),
        user_transfer_sql_literal($pdo, $user['password_hash']),
        user_transfer_sql_literal($pdo, $user['status']),
        (int) ($user['is_hidden'] ?? 0),
        (int) ($user['is_protected'] ?? 0),
        user_transfer_sql_literal($pdo, $user['last_login_at'] ?? null),
        user_transfer_sql_literal($pdo, $createdAt),
        user_transfer_sql_literal($pdo, $user['role_slug'])
    );
}
$sql[] = '';

foreach ($userPermissions as $assignment) {
    $sql[] = sprintf(
        "INSERT INTO user_permissions (user_id, permission_id, allowed, created_at)\n"
        . "SELECT users.id, permissions.id, %d, NOW() FROM users, permissions\n"
        . "WHERE users.username = %s AND permissions.slug = %s\n"
        . "ON DUPLICATE KEY UPDATE allowed = VALUES(allowed), updated_at = NOW();",
        (int) $assignment['allowed'],
        user_transfer_sql_literal($pdo, $assignment['username']),
        user_transfer_sql_literal($pdo, $assignment['permission_slug'])
    );
}
$sql[] = '';

foreach ($users as $user) {
    $sql[] = sprintf(
        "DELETE user_school_assignments FROM user_school_assignments\n"
        . "INNER JOIN users ON users.id = user_school_assignments.user_id\n"
        . "WHERE users.username = %s;",
        user_transfer_sql_literal($pdo, $user['username'])
    );
}
foreach ($schoolAssignments as $assignment) {
    $sql[] = sprintf(
        "INSERT IGNORE INTO user_school_assignments (user_id, school_id, created_at)\n"
        . "SELECT users.id, schools.id, NOW() FROM users, schools\n"
        . "WHERE users.username = %s AND schools.code = %s;",
        user_transfer_sql_literal($pdo, $assignment['username']),
        user_transfer_sql_literal($pdo, $assignment['school_code'])
    );
}
$sql[] = '';

$exportedUsernames = implode(', ', array_map(
    static fn (array $user): string => user_transfer_sql_literal($pdo, $user['username']),
    $users
));
$sql[] = "INSERT INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)\n"
    . "SELECT users.id, 'cash', CONCAT('صندوق النقد - ', users.name), 'active', users.id, NOW()\n"
    . "FROM users WHERE users.username IN ({$exportedUsernames})\n"
    . "ON DUPLICATE KEY UPDATE name = VALUES(name), status = 'active', deleted_at = NULL, updated_at = NOW();";
$sql[] = "INSERT INTO user_cashboxes (user_id, cashbox_type, name, status, created_by, created_at)\n"
    . "SELECT users.id, 'pos', CONCAT('صندوق POS - ', users.name), 'active', users.id, NOW()\n"
    . "FROM users WHERE users.username IN ({$exportedUsernames})\n"
    . "ON DUPLICATE KEY UPDATE name = VALUES(name), status = 'active', deleted_at = NULL, updated_at = NOW();";
$sql[] = "INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)\n"
    . "SELECT parent.account_type_id, parent.id, CONCAT('1000-U', users.id), CONCAT('صندوق النقد - ', users.name), 'active', NOW()\n"
    . "FROM users INNER JOIN accounts AS parent ON parent.code = '1000' AND parent.deleted_at IS NULL\n"
    . "WHERE users.username IN ({$exportedUsernames})\n"
    . "ON DUPLICATE KEY UPDATE account_type_id = VALUES(account_type_id), parent_id = VALUES(parent_id), name = VALUES(name), status = 'active', deleted_at = NULL, updated_at = NOW();";
$sql[] = "INSERT INTO accounts (account_type_id, parent_id, code, name, status, created_at)\n"
    . "SELECT parent.account_type_id, parent.id, CONCAT('1020-U', users.id), CONCAT('صندوق POS - ', users.name), 'active', NOW()\n"
    . "FROM users INNER JOIN accounts AS parent ON parent.code = '1020' AND parent.deleted_at IS NULL\n"
    . "WHERE users.username IN ({$exportedUsernames})\n"
    . "ON DUPLICATE KEY UPDATE account_type_id = VALUES(account_type_id), parent_id = VALUES(parent_id), name = VALUES(name), status = 'active', deleted_at = NULL, updated_at = NOW();";
$sql[] = "UPDATE user_cashboxes\n"
    . "INNER JOIN users ON users.id = user_cashboxes.user_id\n"
    . "INNER JOIN accounts ON accounts.code = CONCAT(CASE WHEN user_cashboxes.cashbox_type = 'pos' THEN '1020-U' ELSE '1000-U' END, users.id)\n"
    . "SET user_cashboxes.account_id = accounts.id, user_cashboxes.updated_at = NOW()\n"
    . "WHERE users.username IN ({$exportedUsernames}) AND user_cashboxes.deleted_at IS NULL;";
$sql[] = '';
$sql[] = 'COMMIT;';
$sql[] = 'SET FOREIGN_KEY_CHECKS = 1;';
$sql[] = '-- Exported users: ' . count($users);

while (ob_get_level() > 0) {
    ob_end_clean();
}
$filename = 'zuhur-users-transfer-' . date('Ymd-His') . '.sql';
header('Content-Type: application/sql; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
echo implode("\n", $sql) . "\n";
exit;
