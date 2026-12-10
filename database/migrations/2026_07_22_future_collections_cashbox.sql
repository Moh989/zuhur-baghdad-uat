-- Future-year collections enter cash/POS immediately; only their credit side is deferred.
UPDATE accounts
SET name = 'أقساط مستلمة مقدماً', updated_at = NOW()
WHERE code = '2200' AND deleted_at IS NULL;

UPDATE accounts
INNER JOIN academic_years
    ON accounts.code = CONCAT('2200-Y', academic_years.id)
SET accounts.name = CONCAT('أقساط مستلمة مقدماً للعام الدراسي ', academic_years.name),
    accounts.updated_at = NOW()
WHERE accounts.deleted_at IS NULL
  AND academic_years.deleted_at IS NULL;

