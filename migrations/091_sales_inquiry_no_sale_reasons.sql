-- Case 183: why an inquiry did not push through (price high, undecided, ...).
-- Kept outside tblinquiry because the legacy row is close to MySQL's maximum
-- inline row size. One reason per inquiry; clearing the reason deletes the row.
CREATE TABLE IF NOT EXISTS sales_inquiry_no_sale_reasons (
  lid BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  main_id INT NOT NULL,
  inquiry_refno VARCHAR(64) NOT NULL,
  reason VARCHAR(32) NOT NULL,
  note VARCHAR(255) NOT NULL DEFAULT '',
  updated_by INT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (lid),
  UNIQUE KEY uniq_sales_inquiry_no_sale_reason (main_id, inquiry_refno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
