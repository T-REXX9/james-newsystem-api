-- Messenger Inbox: Facebook Page conversations and messages received through
-- the Messenger webhook, plus replies staff send from the system.
-- Times are stored in UTC. Safe to re-run.

CREATE TABLE IF NOT EXISTS messenger_conversations (
  id INT NOT NULL AUTO_INCREMENT,
  page_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  psid VARCHAR(64) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  customer_name VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
  profile_pic TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
  profile_checked_at DATETIME NULL,
  last_message_text TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
  last_message_at DATETIME NULL,
  last_customer_message_at DATETIME NULL,
  unread_count INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_page_psid (page_id, psid),
  KEY idx_last_message_at (last_message_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS messenger_messages (
  id INT NOT NULL AUTO_INCREMENT,
  conversation_id INT NOT NULL,
  mid VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  direction VARCHAR(3) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL,
  message_text MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
  attachments MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
  sent_at DATETIME NOT NULL,
  sent_by_user_id INT NULL,
  sent_by_name VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_mid (mid),
  KEY idx_conversation (conversation_id, id)
) ENGINE=InnoDB;
