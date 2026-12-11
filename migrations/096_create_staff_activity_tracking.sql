-- Staff Activity (case 193): page opens/prints and 5-minute active slots.
CREATE TABLE IF NOT EXISTS tblpage_visit (
  id BIGINT NOT NULL AUTO_INCREMENT,
  main_id INT NOT NULL,
  user_id INT NOT NULL,
  module_id VARCHAR(120) NOT NULL,
  page_label VARCHAR(160) NOT NULL DEFAULT '',
  kind VARCHAR(10) NOT NULL DEFAULT 'open',
  opened_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY idx_user_time (main_id, user_id, opened_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tblstaff_active_slot (
  main_id INT NOT NULL,
  user_id INT NOT NULL,
  slot_start DATETIME NOT NULL,
  module_id VARCHAR(120) NOT NULL DEFAULT '',
  PRIMARY KEY (main_id, user_id, slot_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
