SELECT 'students.full_name' AS field_name, id, student_code AS code, full_name AS value
FROM students
WHERE full_name LIKE '%?%'
UNION ALL
SELECT 'students.guardian_name', id, student_code, guardian_name
FROM students
WHERE guardian_name LIKE '%?%'
UNION ALL
SELECT 'schools.name', id, code, name
FROM schools
WHERE name LIKE '%?%'
UNION ALL
SELECT 'classes.name', id, CAST(id AS CHAR), name
FROM classes
WHERE name LIKE '%?%'
UNION ALL
SELECT 'accounts.name', id, code, name
FROM accounts
WHERE name LIKE '%?%'
UNION ALL
SELECT 'installments.title', id, installment_code, title
FROM installments
WHERE title LIKE '%?%'
UNION ALL
SELECT 'payments.payer_name', id, payment_code, payer_name
FROM payments
WHERE payer_name LIKE '%?%'
UNION ALL
SELECT 'seat_reservations.student_name', id, reservation_code, student_name
FROM seat_reservations
WHERE student_name LIKE '%?%'
UNION ALL
SELECT 'users.name', id, username, name
FROM users
WHERE name LIKE '%?%';
