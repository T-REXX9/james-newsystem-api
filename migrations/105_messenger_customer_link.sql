-- Links a Messenger conversation (one Facebook profile on our Page) to a
-- customer in the Customer Database. One profile has at most one customer; a
-- customer can have several profiles. customer_id holds tblpatient.lsessionid
-- and uses the same character set so the two columns can be joined.
-- Safe to re-run.

SET @messenger_table_exists := (
  SELECT COUNT(*)
  FROM information_schema.tables
  WHERE table_schema = DATABASE()
    AND table_name = 'messenger_conversations'
);
SET @messenger_customer_exists := (
  SELECT COUNT(*)
  FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name = 'messenger_conversations'
    AND column_name = 'customer_id'
);
SET @sql := IF(
  @messenger_table_exists = 1 AND @messenger_customer_exists = 0,
  'ALTER TABLE messenger_conversations ADD COLUMN customer_id VARCHAR(50) CHARACTER SET latin1 COLLATE latin1_swedish_ci NULL, ADD KEY idx_messenger_customer (customer_id)',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
