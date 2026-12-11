-- Staff Activity (case 193): where each Activity Logs row happened, so the
-- timeline can open the exact record, tab and item (a Call Report message,
-- a collection payment line, an incident report). One row per tblaudit_trail
-- row created by a signed-in write request. Safe to re-run.
CREATE TABLE IF NOT EXISTS tblaudit_target (
  audit_id INT NOT NULL,
  method VARCHAR(8) NOT NULL,
  route VARCHAR(200) NOT NULL,
  refs TEXT NULL,
  PRIMARY KEY (audit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
