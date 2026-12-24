-- One-name Facebook accounts were saved twice ("Melson Melson") because Meta
-- repeats the name as first and last name. Clears only those names; the inbox
-- looks them up again the next time it is opened. Safe to re-run.

SET @messenger_table_exists := (
  SELECT COUNT(*)
  FROM information_schema.tables
  WHERE table_schema = DATABASE()
    AND table_name = 'messenger_conversations'
);
SET @sql := IF(
  @messenger_table_exists = 1,
  'UPDATE messenger_conversations SET customer_name = NULL, profile_checked_at = NULL WHERE CHAR_LENGTH(customer_name) >= 3 AND CHAR_LENGTH(customer_name) % 2 = 1 AND SUBSTRING(customer_name, (CHAR_LENGTH(customer_name) + 1) DIV 2, 1) = '' '' AND LEFT(customer_name, CHAR_LENGTH(customer_name) DIV 2) = RIGHT(customer_name, CHAR_LENGTH(customer_name) DIV 2)',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
