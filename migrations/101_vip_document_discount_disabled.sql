-- Case 195 owner request (2026-12-17): staff doing back-dated posting of
-- sales dated before 2026 may disable the VIP discount on that record.
-- ldisabled = 1 keeps the discount off when the document is rechecked,
-- recalculated or converted (SO -> Order Slip / Invoice).
-- Safe to re-run.

SET @vip_table_exists := (
  SELECT COUNT(*)
  FROM information_schema.tables
  WHERE table_schema = DATABASE()
    AND table_name = 'tblvip_document_discount'
);
SET @vip_disabled_exists := (
  SELECT COUNT(*)
  FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name = 'tblvip_document_discount'
    AND column_name = 'ldisabled'
);
SET @sql := IF(
  @vip_table_exists = 1 AND @vip_disabled_exists = 0,
  'ALTER TABLE tblvip_document_discount ADD COLUMN ldisabled TINYINT NOT NULL DEFAULT 0 AFTER ltotal_to_pay',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
