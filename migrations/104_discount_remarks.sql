-- Discount remarks (Melson, 2026-12-22): one line for every discount given,
-- changed or removed on an order. Written by the system only and never printed.
-- Kept apart from the remarks staff type (lnote).
-- Past orders are not filled in: nothing was recorded for them at the time.
-- Safe to re-run.

SET @needs_column := (
  SELECT COUNT(*) FROM information_schema.tables
  WHERE table_schema = DATABASE() AND table_name = 'tblinquiry'
) = 1 AND (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'tblinquiry' AND column_name = 'ldiscount_remarks'
) = 0;
SET @sql := IF(@needs_column,
  'ALTER TABLE tblinquiry ADD COLUMN ldiscount_remarks MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @needs_column := (
  SELECT COUNT(*) FROM information_schema.tables
  WHERE table_schema = DATABASE() AND table_name = 'tbltransaction'
) = 1 AND (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'tbltransaction' AND column_name = 'ldiscount_remarks'
) = 0;
SET @sql := IF(@needs_column,
  'ALTER TABLE tbltransaction ADD COLUMN ldiscount_remarks MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @needs_column := (
  SELECT COUNT(*) FROM information_schema.tables
  WHERE table_schema = DATABASE() AND table_name = 'tbldelivery_receipt'
) = 1 AND (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'tbldelivery_receipt' AND column_name = 'ldiscount_remarks'
) = 0;
SET @sql := IF(@needs_column,
  'ALTER TABLE tbldelivery_receipt ADD COLUMN ldiscount_remarks MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @needs_column := (
  SELECT COUNT(*) FROM information_schema.tables
  WHERE table_schema = DATABASE() AND table_name = 'tblinvoice_list'
) = 1 AND (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'tblinvoice_list' AND column_name = 'ldiscount_remarks'
) = 0;
SET @sql := IF(@needs_column,
  'ALTER TABLE tblinvoice_list ADD COLUMN ldiscount_remarks MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
