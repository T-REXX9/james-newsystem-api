-- tblinquiry and tblinventory_logs were the only sales tables without an index
-- on lrefno. Every save, edit and unpost locked the whole table, so two staff
-- saving at once could get "Deadlock found". Safe to re-run.

SET @needs_index := (
  SELECT COUNT(*) FROM information_schema.tables
  WHERE table_schema = DATABASE() AND table_name = 'tblinquiry'
) = 1 AND (
  SELECT COUNT(*) FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'tblinquiry' AND column_name = 'lrefno' AND seq_in_index = 1
) = 0;
SET @sql := IF(@needs_index, 'ALTER TABLE tblinquiry ADD INDEX idx_tblinquiry_refno (lrefno)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @needs_index := (
  SELECT COUNT(*) FROM information_schema.tables
  WHERE table_schema = DATABASE() AND table_name = 'tblinventory_logs'
) = 1 AND (
  SELECT COUNT(*) FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'tblinventory_logs' AND column_name = 'lrefno' AND seq_in_index = 1
) = 0;
SET @sql := IF(@needs_index, 'ALTER TABLE tblinventory_logs ADD INDEX idx_tblinventory_logs_refno (lrefno)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
