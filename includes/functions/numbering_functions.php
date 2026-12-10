<?php
declare(strict_types=1);

function generate_yearly_number(PDO $pdo, string $table, string $column, string $prefix, ?int $year = null, int $digits = 6): string
{
    $year = $year ?: (int) date('Y');
    $like = sprintf('%s-%s-%%', $prefix, $year);
    $statement = $pdo->prepare("SELECT {$column} FROM {$table} WHERE {$column} LIKE ? ORDER BY id DESC LIMIT 1");
    $statement->execute([$like]);
    $last = $statement->fetchColumn();
    $number = 1;

    if ($last && preg_match('/(\d+)$/', (string) $last, $matches)) {
        $number = ((int) $matches[1]) + 1;
    }

    return sprintf('%s-%s-%0' . $digits . 'd', $prefix, $year, $number);
}

function generate_payment_code(PDO $pdo, ?int $year = null): string
{
    return generate_yearly_number($pdo, 'payments', 'payment_code', 'PAY', $year, 6);
}

function generate_receipt_number(PDO $pdo, ?int $year = null): string
{
    return generate_yearly_number($pdo, 'receipts', 'receipt_number', 'REC', $year, 6);
}

function generate_receipt_voucher_number(PDO $pdo, ?int $year = null): string
{
    return generate_yearly_number($pdo, 'vouchers', 'voucher_number', 'RV', $year, 6);
}

function generate_adjustment_voucher_number(PDO $pdo, ?int $year = null): string
{
    return generate_yearly_number($pdo, 'vouchers', 'voucher_number', 'ADJ', $year, 6);
}
