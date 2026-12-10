ALTER TABLE classes
  ADD COLUMN annual_fee DECIMAL(14,2) NOT NULL DEFAULT 0 AFTER name;

ALTER TABLE seat_reservations
  ADD COLUMN student_id BIGINT UNSIGNED NULL AFTER reservation_code;

ALTER TABLE seat_reservations
  ADD INDEX idx_reservations_student_id (student_id);

ALTER TABLE seat_reservations
  ADD CONSTRAINT fk_reservations_selected_student
  FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE SET NULL;

UPDATE classes
INNER JOIN schools ON schools.id = classes.school_id
SET classes.annual_fee = CASE
  WHEN schools.level_type = 'primary' AND schools.gender = 'girls' THEN 1900000
  WHEN schools.level_type = 'primary' THEN 1800000
  WHEN schools.level_type = 'middle' THEN 2200000
  WHEN schools.level_type = 'preparatory' THEN 2500000
  ELSE classes.annual_fee
END
WHERE classes.annual_fee = 0;
