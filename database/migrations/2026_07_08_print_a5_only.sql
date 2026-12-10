ALTER TABLE receipts
  MODIFY print_size ENUM('a4','thermal','a5') NOT NULL DEFAULT 'a5';

UPDATE receipts
SET print_size = 'a5';

ALTER TABLE receipts
  MODIFY print_size ENUM('a5') NOT NULL DEFAULT 'a5';
