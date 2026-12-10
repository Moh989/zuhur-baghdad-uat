<?php
require_once __DIR__ . '/core/bootstrap.php';

if ($pdo instanceof PDO) {
    logout_user($pdo);
} else {
    $_SESSION = [];
    session_destroy();
}

redirect('login.php');
