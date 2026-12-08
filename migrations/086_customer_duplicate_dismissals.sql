-- Customer pairs a user marked "not the same customer" on the Duplicate
-- Customers page, so the pair is not suggested again. session_a < session_b.
CREATE TABLE IF NOT EXISTS customer_duplicate_dismissals (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    main_id INT NOT NULL,
    session_a VARCHAR(64) NOT NULL,
    session_b VARCHAR(64) NOT NULL,
    dismissed_by INT NOT NULL,
    dismissed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_customer_duplicate_dismissal (main_id, session_a, session_b)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
