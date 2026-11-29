-- Customer merges update every supported reference in the same transaction as
-- retiring the duplicate. MyISAM tables cannot participate in that transaction
-- when GTID consistency is enabled, so convert the two legacy reference tables.

SET @customer_merge_engine_sql := IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbladjustment' AND ENGINE <> 'InnoDB') = 1,
  'ALTER TABLE tbladjustment ENGINE=InnoDB',
  'SELECT 1'
);
PREPARE customer_merge_engine_stmt FROM @customer_merge_engine_sql;
EXECUTE customer_merge_engine_stmt;
DEALLOCATE PREPARE customer_merge_engine_stmt;

SET @customer_merge_engine_sql := IF(
  (SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblcustomer_logs' AND ENGINE <> 'InnoDB') = 1,
  'ALTER TABLE tblcustomer_logs ENGINE=InnoDB',
  'SELECT 1'
);
PREPARE customer_merge_engine_stmt FROM @customer_merge_engine_sql;
EXECUTE customer_merge_engine_stmt;
DEALLOCATE PREPARE customer_merge_engine_stmt;
