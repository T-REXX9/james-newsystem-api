-- Daily Call Q&A: pictures, videos and PDFs attached to an answer.
-- JSON list of {filename, name, mime, bytes}; files live in
-- storage/daily-call-qa-attachments. Changing the list bumps the subject's
-- version so staff read it again.
-- setup.sh re-applies every migration, so only add the column when missing.
SET @column_exists := (
  SELECT COUNT(*)
  FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name = 'daily_call_qa_subjects'
    AND column_name = 'attachments'
);
SET @sql := IF(
  @column_exists = 0,
  'ALTER TABLE daily_call_qa_subjects ADD COLUMN attachments TEXT NULL AFTER answer',
  'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
