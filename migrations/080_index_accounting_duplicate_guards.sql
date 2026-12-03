-- Support canonical document reads and serialized Sales Order document guards.
-- Legacy document identifiers and tenant columns are VARCHAR fields.
SET @accounting_guard_sql := IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblinvoice_list' AND INDEX_NAME = 'idx_invoice_guard_ref_customer') = 0,
  'ALTER TABLE tblinvoice_list ADD INDEX idx_invoice_guard_ref_customer (lrefno(64), lcustomerid(64), lmain_id(16))',
  'SELECT 1'
);
PREPARE accounting_guard_stmt FROM @accounting_guard_sql;
EXECUTE accounting_guard_stmt;
DEALLOCATE PREPARE accounting_guard_stmt;

SET @accounting_guard_sql := IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbldelivery_receipt' AND INDEX_NAME = 'idx_receipt_guard_ref_customer') = 0,
  'ALTER TABLE tbldelivery_receipt ADD INDEX idx_receipt_guard_ref_customer (lrefno(64), lcustomerid(64), lmain_id(16))',
  'SELECT 1'
);
PREPARE accounting_guard_stmt FROM @accounting_guard_sql;
EXECUTE accounting_guard_stmt;
DEALLOCATE PREPARE accounting_guard_stmt;

SET @accounting_guard_sql := IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblinvoice_list' AND INDEX_NAME = 'idx_invoice_guard_sales_order') = 0,
  'ALTER TABLE tblinvoice_list ADD INDEX idx_invoice_guard_sales_order (lsales_refno(64), lmain_id(16))',
  'SELECT 1'
);
PREPARE accounting_guard_stmt FROM @accounting_guard_sql;
EXECUTE accounting_guard_stmt;
DEALLOCATE PREPARE accounting_guard_stmt;

SET @accounting_guard_sql := IF(
  (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbldelivery_receipt' AND INDEX_NAME = 'idx_receipt_guard_sales_order') = 0,
  'ALTER TABLE tbldelivery_receipt ADD INDEX idx_receipt_guard_sales_order (lsales_refno(64), lmain_id(16))',
  'SELECT 1'
);
PREPARE accounting_guard_stmt FROM @accounting_guard_sql;
EXECUTE accounting_guard_stmt;
DEALLOCATE PREPARE accounting_guard_stmt;
