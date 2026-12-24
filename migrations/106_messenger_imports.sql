-- Progress of "Import past conversations" on the Messenger Inbox, so a stopped
-- import continues where it left off. Times are stored in UTC. Safe to re-run.

CREATE TABLE IF NOT EXISTS messenger_imports (
  id INT NOT NULL AUTO_INCREMENT,
  status VARCHAR(10) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  next_cursor TEXT CHARACTER SET ascii COLLATE ascii_general_ci NULL,
  batch_size INT NOT NULL,
  conversations_checked INT NOT NULL DEFAULT 0,
  people_added INT NOT NULL DEFAULT 0,
  messages_added INT NOT NULL DEFAULT 0,
  conversations_skipped INT NOT NULL DEFAULT 0,
  last_error VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
  started_by INT NOT NULL,
  started_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB;
