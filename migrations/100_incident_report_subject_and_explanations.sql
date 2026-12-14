-- Case 189 owner follow-up (2026-12-14):
-- 1) Every incident report has a subject: factory defect, item not the same as
--    the customer's sample, customer bought the wrong item, or others. The
--    Product Database counts factory-defect incident reports per product.
-- 2) "Explain the incident" is a log: staff add more explanations (with date,
--    time, agent and optional new evidence) to the same incident report
--    instead of opening a new incident report # for the same issue. The
--    report's original description stays the first explanation.
-- Safe to re-run.

SET @subject_exists := (
  SELECT COUNT(*)
  FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name = 'incident_reports'
    AND column_name = 'subject'
);
SET @sql := IF(
  @subject_exists = 0,
  'ALTER TABLE incident_reports ADD COLUMN subject VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL AFTER issue_type',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS incident_report_explanations (
  id INT NOT NULL AUTO_INCREMENT,
  main_id INT NOT NULL,
  incident_report_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  explanation TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  attachments JSON NULL,
  created_by_user_id INT NULL,
  created_by_name VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_incident_report_explanations_report (main_id, incident_report_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
