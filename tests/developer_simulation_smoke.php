<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/config/database.php';

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDOUT, "SKIP: pdo_sqlite is unavailable.\n");
    exit(0);
}

$pdo = new ApplicationPDO('sqlite::memory:');
$pdo->exec('CREATE TABLE financial_test (id INTEGER PRIMARY KEY, amount INTEGER NOT NULL)');
$pdo->enableSimulationMode();
$pdo->beginTransaction();
$pdo->exec('INSERT INTO financial_test (amount) VALUES (100000)');
$pdo->commit();

$inside = (int) $pdo->query('SELECT COUNT(*) FROM financial_test')->fetchColumn();
if ($inside !== 1) {
    fwrite(STDERR, "FAIL: simulated data was not visible inside the request.\n");
    exit(1);
}

$pdo->rollbackSimulation();
$after = (int) $pdo->query('SELECT COUNT(*) FROM financial_test')->fetchColumn();
if ($after !== 0) {
    fwrite(STDERR, "FAIL: simulated data persisted after rollback.\n");
    exit(1);
}

fwrite(STDOUT, "PASS: developer financial simulation rolls back all changes.\n");
