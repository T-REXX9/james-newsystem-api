-- Bell search favourites: up to 5 saved notification filters per user, saved to
-- the account so they follow the user to any computer. Also created on first use
-- by NotificationFavoritesRepository::ensureTable().
CREATE TABLE IF NOT EXISTS tblnotification_favorite (
  main_id INT NOT NULL,
  user_id INT NOT NULL,
  favorites TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (main_id, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
