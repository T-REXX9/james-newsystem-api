-- One-time Topnotch cleanup. Run while inventory writes are paused.
-- Keep audits dated December 1, 2026 onward and all rows linked to them.
-- For orphan rows, use the date on the detail or movement itself.
-- Stock balances derived from inventory logs will reflect the deleted movements.

DROP PROCEDURE IF EXISTS cleanup_legacy_inventory_081;
DELIMITER //
CREATE PROCEDURE cleanup_legacy_inventory_081()
BEGIN
    DECLARE keep_from DATE DEFAULT '2026-12-01';
    DECLARE keep_ref VARCHAR(255) DEFAULT '2026120116361783637';
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    -- Orphaned details and logs have no tenant key. Limit this cleanup to
    -- the known single-company data set before allowing their removal.
    IF EXISTS (SELECT 1 FROM tblinventory_item WHERE NOT (lmain_id <=> 1))
        OR EXISTS (SELECT 1 FROM tblstock_adjustment WHERE NOT (lmain_id <=> '1'))
        OR EXISTS (SELECT 1 FROM tblbranchinventory_transferlist WHERE NOT (lmain_id <=> '1')) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Migration 081 requires the Topnotch single-company inventory';
    END IF;

    IF (SELECT COUNT(*) FROM tblstock_adjustment WHERE lrefno = keep_ref) <> 1
        OR NOT EXISTS (
            SELECT 1 FROM tblstock_adjustment
            WHERE lrefno = keep_ref
              AND ladjustment_number = 'SA26-3182'
              AND lstatus = 'Posted'
              AND ldatetime >= keep_from
              AND ldatetime < '2026-12-02'
              AND COALESCE(ladjustment_type, 'physical_count') = 'physical_count'
        )
        OR NOT EXISTS (
            SELECT 1 FROM tblstock_adjustment_item WHERE ladjustment_refno = keep_ref
        ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Migration 081 could not verify December 1 audit SA26-3182';
    END IF;

    -- The legacy adjustment header is MyISAM on existing installations.
    IF EXISTS (
        SELECT 1 FROM information_schema.tables
        WHERE table_schema = DATABASE()
          AND table_name = 'tblstock_adjustment'
          AND engine = 'MyISAM'
    ) THEN
        ALTER TABLE tblstock_adjustment ENGINE = InnoDB;
    END IF;

    IF (SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND engine = 'InnoDB'
          AND table_name IN ('tblinventory_logs', 'tblstock_adjustment_item', 'tblstock_adjustment')) <> 3 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Migration 081 requires transactional inventory tables';
    END IF;

    START TRANSACTION;

    DELETE FROM tblinventory_logs
    WHERE ltransaction_type = 'Transfer Product';

    DELETE log
    FROM tblinventory_logs AS log
    LEFT JOIN tblstock_adjustment AS adjustment ON adjustment.lrefno = log.lrefno
    WHERE log.ltransaction_type = 'Stock Adjustment'
      AND COALESCE(IF(adjustment.lid IS NULL, log.ldateadded, adjustment.ldatetime) >= keep_from, 0) = 0
      AND COALESCE(adjustment.ladjustment_type, 'physical_count') = 'physical_count';

    DELETE item
    FROM tblstock_adjustment_item AS item
    LEFT JOIN tblstock_adjustment AS adjustment ON adjustment.lrefno = item.ladjustment_refno
    WHERE COALESCE(IF(adjustment.lid IS NULL, item.ldatetime, adjustment.ldatetime) >= keep_from, 0) = 0
      AND COALESCE(adjustment.ladjustment_type, 'physical_count') = 'physical_count';

    DELETE FROM tblstock_adjustment
    WHERE (ldatetime IS NULL OR ldatetime < keep_from)
      AND COALESCE(ladjustment_type, 'physical_count') = 'physical_count';

    COMMIT;
END//
DELIMITER ;

CALL cleanup_legacy_inventory_081();
DROP PROCEDURE cleanup_legacy_inventory_081;
