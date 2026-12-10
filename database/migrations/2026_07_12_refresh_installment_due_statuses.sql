-- يعيد مزامنة كل دفعة من توزيعات المدفوعات الفعلية ثم يحدد حالتها من تاريخ الاستحقاق.
-- لا يحذف أي سجل ولا يغير مبالغ الأقساط أو المدفوعات.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

UPDATE installments
LEFT JOIN (
    SELECT payment_allocations.installment_id,
           COALESCE(SUM(payment_allocations.allocated_amount), 0) AS paid_total,
           MAX(payments.payment_date) AS last_payment_date
    FROM payment_allocations
    INNER JOIN payments ON payments.id = payment_allocations.payment_id
    WHERE payment_allocations.deleted_at IS NULL
      AND payments.deleted_at IS NULL
      AND payments.payment_status = 'completed'
    GROUP BY payment_allocations.installment_id
) allocations ON allocations.installment_id = installments.id
SET installments.paid_amount = LEAST(installments.total_amount, COALESCE(allocations.paid_total, 0)),
    installments.remaining_amount = GREATEST(installments.total_amount - COALESCE(allocations.paid_total, 0), 0),
    installments.last_payment_date = allocations.last_payment_date,
    installments.status = CASE
    WHEN installments.status IN ('void', 'full_exempt') THEN installments.status
    WHEN installments.total_amount - COALESCE(allocations.paid_total, 0) <= 0.001 THEN 'paid'
    WHEN installments.due_date < CURDATE() THEN 'overdue'
    WHEN COALESCE(allocations.paid_total, 0) > 0 THEN 'partial'
    ELSE 'unpaid'
END,
    installments.updated_at = NOW()
WHERE installments.deleted_at IS NULL;
