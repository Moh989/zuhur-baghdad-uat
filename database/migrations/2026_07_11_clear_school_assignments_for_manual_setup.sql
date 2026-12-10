DELETE FROM user_school_assignments;
UPDATE users SET assigned_school_id = NULL WHERE assigned_school_id IS NOT NULL;
