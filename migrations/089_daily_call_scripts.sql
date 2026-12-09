-- Owner call scripts for Daily Call Monitoring staff, one per list and
-- purchase color (priority/recovery x green/yellow/purple/white; verified and
-- unverified prospects use color 'all'). Each save inserts a row, so the
-- latest row per list/color is the current script and older rows are history.
CREATE TABLE IF NOT EXISTS daily_call_scripts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    main_id INT NOT NULL,
    list_key VARCHAR(32) NOT NULL,
    color_key VARCHAR(16) NOT NULL,
    script TEXT NOT NULL,
    created_by INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_daily_call_scripts_latest (main_id, list_key, color_key, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
