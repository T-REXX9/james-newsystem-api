-- Case 192: per-user "read" state of incident reports, so each master/staff
-- user can see which incident reports they have not read yet (by day, week or
-- month). A report is read for a user once they open that customer's Incident
-- Reports tab, or use "Mark all read". Kept separate from incident_reports so
-- one user's reading never changes another user's unread list.
CREATE TABLE IF NOT EXISTS incident_report_read_states (
  incident_report_id VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  user_id INT NOT NULL,
  main_id INT NOT NULL,
  read_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (incident_report_id, user_id),
  KEY idx_incident_report_read_states_main_user (main_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
