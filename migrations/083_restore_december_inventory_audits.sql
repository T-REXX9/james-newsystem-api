-- Restore missing inventory audit records from December 1, 2026 onward.
-- Import the backup into inventory_audit_pre_081 to enable recovery.
-- Pause inventory writes during recovery. Existing destination rows take precedence.

DROP PROCEDURE IF EXISTS restore_december_inventory_audits_083;
DELIMITER //
CREATE PROCEDURE restore_december_inventory_audits_083()
recovery: BEGIN
    DECLARE keep_from DATE DEFAULT '2026-12-01';
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        RESIGNAL;
    END;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.schemata WHERE schema_name = 'inventory_audit_pre_081'
    ) THEN
        SELECT '[SKIP] 083 restore pending: inventory_audit_pre_081 is missing or inaccessible' AS recovery_status;
        LEAVE recovery;
    END IF;

    IF DATABASE() = 'inventory_audit_pre_081'
        OR (SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema = DATABASE() AND engine = 'InnoDB'
              AND table_name IN ('tblstock_adjustment', 'tblstock_adjustment_item', 'tblinventory_logs')) <> 3 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recovery requires a destination with transactional inventory tables';
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM inventory_audit_pre_081.tblstock_adjustment AS backup
        JOIN tblstock_adjustment AS current_row ON current_row.lrefno = backup.lrefno
        WHERE backup.lrefno = '2026120116361783637'
          AND backup.lmain_id = '1' AND current_row.lmain_id = '1'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The backup and destination must both contain Topnotch audit SA26-3182';
    END IF;

    START TRANSACTION;

    -- Reject a reused reference rather than attaching backup rows to another audit.
    IF EXISTS (
        SELECT 1
        FROM inventory_audit_pre_081.tblstock_adjustment AS backup
        JOIN tblstock_adjustment AS current_row ON current_row.lrefno = backup.lrefno
        WHERE backup.lmain_id = '1' AND backup.ldatetime >= keep_from
          AND COALESCE(backup.ladjustment_type, 'physical_count') = 'physical_count'
          AND (NOT (current_row.lmain_id <=> backup.lmain_id)
               OR NOT (current_row.ladjustment_number <=> backup.ladjustment_number))
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An inventory audit reference conflicts with the backup';
    END IF;

    INSERT INTO tblstock_adjustment
        (lid, lrefno, ldatetime, ladjustment_number, luser_id, lmain_id, lstatus, lnotes, ladjustment_type)
    SELECT backup.lid, backup.lrefno, backup.ldatetime, backup.ladjustment_number,
           backup.luser_id, backup.lmain_id, backup.lstatus, backup.lnotes, backup.ladjustment_type
    FROM inventory_audit_pre_081.tblstock_adjustment AS backup
    WHERE backup.lmain_id = '1' AND backup.ldatetime >= keep_from
      AND COALESCE(backup.ladjustment_type, 'physical_count') = 'physical_count'
      AND NOT EXISTS (SELECT 1 FROM tblstock_adjustment AS current_row WHERE current_row.lrefno = backup.lrefno);
    SELECT ROW_COUNT() AS restored_audit_headers;

    INSERT INTO tblstock_adjustment_item
        (lid, litemsession, lwarehouse, lold_qty, ladjust_qty, llocation, ldatetime, lremarks, linv_value, ladjustment_refno)
    SELECT backup.lid, backup.litemsession, backup.lwarehouse, backup.lold_qty, backup.ladjust_qty,
           backup.llocation, backup.ldatetime, backup.lremarks, backup.linv_value, backup.ladjustment_refno
    FROM inventory_audit_pre_081.tblstock_adjustment_item AS backup
    LEFT JOIN inventory_audit_pre_081.tblstock_adjustment AS audit ON audit.lrefno = backup.ladjustment_refno
    WHERE ((audit.lmain_id = '1' AND audit.ldatetime >= keep_from
            AND COALESCE(audit.ladjustment_type, 'physical_count') = 'physical_count')
           OR (audit.lid IS NULL AND backup.ldatetime >= keep_from))
      AND NOT EXISTS (
          SELECT 1 FROM tblstock_adjustment_item AS current_row
          WHERE current_row.lid = backup.lid
            AND current_row.ladjustment_refno <=> backup.ladjustment_refno
            AND current_row.litemsession <=> backup.litemsession
      );
    SELECT ROW_COUNT() AS restored_audit_details;

    INSERT INTO tblinventory_logs
        (lid, linvent_id, lin, lout, ltotal, ldateadded, lprocess_by, lstatus_logs, lnote, linventory_id,
         ltransaction_item_id, lpurchase_item_id, lprice, lrefno, llocation, lcustomer_id, lsupplier_id,
         lupdated, lwarehouse, lphysical_count, ltransaction_type, litemcode, lpartno)
    SELECT backup.lid, backup.linvent_id, backup.lin, backup.lout, backup.ltotal, backup.ldateadded,
           backup.lprocess_by, backup.lstatus_logs, backup.lnote, backup.linventory_id,
           backup.ltransaction_item_id, backup.lpurchase_item_id, backup.lprice, backup.lrefno,
           backup.llocation, backup.lcustomer_id, backup.lsupplier_id, backup.lupdated, backup.lwarehouse,
           backup.lphysical_count, backup.ltransaction_type, backup.litemcode, backup.lpartno
    FROM inventory_audit_pre_081.tblinventory_logs AS backup
    LEFT JOIN inventory_audit_pre_081.tblstock_adjustment AS audit ON audit.lrefno = backup.lrefno
    WHERE backup.ltransaction_type = 'Stock Adjustment'
      AND ((audit.lmain_id = '1' AND audit.ldatetime >= keep_from
            AND COALESCE(audit.ladjustment_type, 'physical_count') = 'physical_count')
           OR (audit.lid IS NULL AND backup.ldateadded >= keep_from))
      AND NOT EXISTS (
          SELECT 1 FROM tblinventory_logs AS current_row
          WHERE current_row.lid = backup.lid
            AND current_row.lrefno <=> backup.lrefno
            AND current_row.linvent_id <=> backup.linvent_id
            AND current_row.ltransaction_type = 'Stock Adjustment'
      );
    SELECT ROW_COUNT() AS restored_audit_movements;

    COMMIT;
END//
DELIMITER ;

CALL restore_december_inventory_audits_083();
DROP PROCEDURE restore_december_inventory_audits_083;
