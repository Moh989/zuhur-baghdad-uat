-- توحيد المرحلة الداخلية للمدرسة وربط الطالب بالصف الصحيح.
-- لا يحذف هذا الترحيل أي بيانات، ويمكن تشغيله أكثر من مرة بأمان.

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

START TRANSACTION;

INSERT INTO education_stages (
    school_id,
    name,
    sort_order,
    status,
    created_at,
    updated_at,
    deleted_at
)
SELECT
    schools.id,
    CONCAT(
        CASE schools.level_type
            WHEN 'primary' THEN 'المرحلة الابتدائية'
            WHEN 'middle' THEN 'المرحلة المتوسطة'
            WHEN 'preparatory' THEN 'المرحلة الإعدادية'
            ELSE 'المرحلة الدراسية'
        END,
        ' - ',
        CASE schools.gender
            WHEN 'girls' THEN 'بنات'
            ELSE 'بنين'
        END
    ),
    1,
    'active',
    CURRENT_TIMESTAMP,
    NULL,
    NULL
FROM schools
WHERE schools.deleted_at IS NULL
  AND NOT EXISTS (
      SELECT 1
      FROM education_stages
      WHERE education_stages.school_id = schools.id
        AND education_stages.name = CONCAT(
            CASE schools.level_type
                WHEN 'primary' THEN 'المرحلة الابتدائية'
                WHEN 'middle' THEN 'المرحلة المتوسطة'
                WHEN 'preparatory' THEN 'المرحلة الإعدادية'
                ELSE 'المرحلة الدراسية'
            END,
            ' - ',
            CASE schools.gender
                WHEN 'girls' THEN 'بنات'
                ELSE 'بنين'
            END
        )
  );

UPDATE education_stages
INNER JOIN schools ON schools.id = education_stages.school_id
SET education_stages.status = 'active',
    education_stages.deleted_at = NULL,
    education_stages.updated_at = CURRENT_TIMESTAMP
WHERE education_stages.name = CONCAT(
    CASE schools.level_type
        WHEN 'primary' THEN 'المرحلة الابتدائية'
        WHEN 'middle' THEN 'المرحلة المتوسطة'
        WHEN 'preparatory' THEN 'المرحلة الإعدادية'
        ELSE 'المرحلة الدراسية'
    END,
    ' - ',
    CASE schools.gender
        WHEN 'girls' THEN 'بنات'
        ELSE 'بنين'
    END
);

CREATE TEMPORARY TABLE tmp_canonical_school_stages (
    school_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    stage_id BIGINT UNSIGNED NOT NULL
) ENGINE=InnoDB;

INSERT INTO tmp_canonical_school_stages (school_id, stage_id)
SELECT education_stages.school_id, MIN(education_stages.id)
FROM education_stages
INNER JOIN schools ON schools.id = education_stages.school_id
WHERE education_stages.deleted_at IS NULL
  AND education_stages.name = CONCAT(
      CASE schools.level_type
          WHEN 'primary' THEN 'المرحلة الابتدائية'
          WHEN 'middle' THEN 'المرحلة المتوسطة'
          WHEN 'preparatory' THEN 'المرحلة الإعدادية'
          ELSE 'المرحلة الدراسية'
      END,
      ' - ',
      CASE schools.gender
          WHEN 'girls' THEN 'بنات'
          ELSE 'بنين'
      END
  )
GROUP BY education_stages.school_id;

UPDATE classes
INNER JOIN tmp_canonical_school_stages
    ON tmp_canonical_school_stages.school_id = classes.school_id
SET classes.stage_id = tmp_canonical_school_stages.stage_id,
    classes.updated_at = CURRENT_TIMESTAMP
WHERE classes.stage_id <> tmp_canonical_school_stages.stage_id;

UPDATE students
INNER JOIN classes ON classes.id = students.class_id
SET students.school_id = classes.school_id,
    students.stage_id = classes.stage_id,
    students.updated_at = CURRENT_TIMESTAMP
WHERE students.school_id <> classes.school_id
   OR students.stage_id <> classes.stage_id;

UPDATE student_academic_records
INNER JOIN classes ON classes.id = student_academic_records.class_id
SET student_academic_records.school_id = classes.school_id,
    student_academic_records.stage_id = classes.stage_id,
    student_academic_records.updated_at = CURRENT_TIMESTAMP
WHERE student_academic_records.school_id <> classes.school_id
   OR student_academic_records.stage_id <> classes.stage_id;

UPDATE seat_reservations
INNER JOIN classes ON classes.id = seat_reservations.requested_class_id
SET seat_reservations.requested_school_id = classes.school_id,
    seat_reservations.requested_stage_id = classes.stage_id,
    seat_reservations.updated_at = CURRENT_TIMESTAMP
WHERE seat_reservations.requested_school_id <> classes.school_id
   OR seat_reservations.requested_stage_id <> classes.stage_id;

UPDATE education_stages
INNER JOIN schools ON schools.id = education_stages.school_id
LEFT JOIN classes ON classes.stage_id = education_stages.id
SET education_stages.status = 'inactive',
    education_stages.updated_at = CURRENT_TIMESTAMP
WHERE classes.id IS NULL
  AND education_stages.deleted_at IS NULL
  AND education_stages.name <> CONCAT(
      CASE schools.level_type
          WHEN 'primary' THEN 'المرحلة الابتدائية'
          WHEN 'middle' THEN 'المرحلة المتوسطة'
          WHEN 'preparatory' THEN 'المرحلة الإعدادية'
          ELSE 'المرحلة الدراسية'
      END,
      ' - ',
      CASE schools.gender
          WHEN 'girls' THEN 'بنات'
          ELSE 'بنين'
      END
  );

DROP TEMPORARY TABLE tmp_canonical_school_stages;

COMMIT;
