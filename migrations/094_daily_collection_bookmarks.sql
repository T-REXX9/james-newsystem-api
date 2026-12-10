-- Case 59: per-user "stop here" bookmark inside a Daily Collection Entry report,
-- so staff can see where they stopped encoding/posting payment lines. One
-- bookmark per user per collection report; created on first use by
-- CollectionRepository::ensureBookmarkTable().
CREATE TABLE IF NOT EXISTS daily_collection_bookmarks (
  main_id INT NOT NULL,
  user_id INT NOT NULL,
  collection_refno VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  item_id INT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (main_id, user_id, collection_refno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
