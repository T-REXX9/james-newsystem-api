-- Case 195 (owner, 2026-12-16/17): Referral discount.
-- Customer A refers new customer B; staff note B on A's Sales Inquiry.
-- After B's first Order Slip / Invoice, A gets a one-time referral discount
-- (default 10%, valid 12 months), applied after the VIP discount.
-- The owner can rename it, change the percent/validity, and stop/start it.
-- Safe to re-run.

CREATE TABLE IF NOT EXISTS referral_discount_settings (
  main_id INT NOT NULL,
  name VARCHAR(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Referral Discount',
  percentage DECIMAL(5,2) NOT NULL DEFAULT 10.00,
  validity_months INT NOT NULL DEFAULT 12,
  active TINYINT NOT NULL DEFAULT 1,
  updated_by INT NULL,
  updated_at DATETIME NULL,
  PRIMARY KEY (main_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS customer_referrals (
  id INT NOT NULL AUTO_INCREMENT,
  main_id INT NOT NULL,
  referrer_customer_id VARCHAR(64) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  referred_customer_id VARCHAR(64) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uniq_referred_customer (main_id, referred_customer_id),
  KEY idx_referrer (main_id, referrer_customer_id)
) ENGINE=InnoDB;

SET @vip_table_exists := (
  SELECT COUNT(*) FROM information_schema.tables
  WHERE table_schema = DATABASE() AND table_name = 'tblvip_document_discount'
);

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'tblvip_document_discount' AND column_name = 'lreferral_id'
);
SET @sql := IF(@vip_table_exists = 1 AND @col_exists = 0,
  'ALTER TABLE tblvip_document_discount ADD COLUMN lreferral_id INT NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'tblvip_document_discount' AND column_name = 'lreferral_name'
);
SET @sql := IF(@vip_table_exists = 1 AND @col_exists = 0,
  'ALTER TABLE tblvip_document_discount ADD COLUMN lreferral_name VARCHAR(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'tblvip_document_discount' AND column_name = 'lreferral_percentage'
);
SET @sql := IF(@vip_table_exists = 1 AND @col_exists = 0,
  'ALTER TABLE tblvip_document_discount ADD COLUMN lreferral_percentage DECIMAL(10,2) NOT NULL DEFAULT 0',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (
  SELECT COUNT(*) FROM information_schema.columns
  WHERE table_schema = DATABASE() AND table_name = 'tblvip_document_discount' AND column_name = 'lreferral_amount'
);
SET @sql := IF(@vip_table_exists = 1 AND @col_exists = 0,
  'ALTER TABLE tblvip_document_discount ADD COLUMN lreferral_amount DECIMAL(15,2) NOT NULL DEFAULT 0',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_exists := (
  SELECT COUNT(*) FROM information_schema.statistics
  WHERE table_schema = DATABASE() AND table_name = 'tblvip_document_discount' AND index_name = 'idx_vip_doc_referral'
);
SET @sql := IF(@vip_table_exists = 1 AND @idx_exists = 0,
  'ALTER TABLE tblvip_document_discount ADD INDEX idx_vip_doc_referral (lreferral_id)',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
