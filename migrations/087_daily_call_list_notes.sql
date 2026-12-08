-- Owner instructions for staff, one note per Daily Call Monitoring list
-- (priority, recovery, verified, unverified). Each save inserts a row, so the
-- latest row per list is the current note and older rows are its history.
CREATE TABLE IF NOT EXISTS daily_call_list_notes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    main_id INT NOT NULL,
    list_key VARCHAR(32) NOT NULL,
    note TEXT NOT NULL,
    created_by INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_daily_call_list_notes_latest (main_id, list_key, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
