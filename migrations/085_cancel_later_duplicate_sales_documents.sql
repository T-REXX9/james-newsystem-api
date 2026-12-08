-- Case 173: cancel Order Slips and Invoices that were re-created for a Sales
-- Order that already had one (for example two posted copies of N-D33023).
-- Keeps the copy the Sales Order links to and cancels only LATER copies, using
-- the same proof as `scripts/repair-duplicate-sales-documents.php --later-only`:
--   * same Sales Order, customer, posted status, tax type, and items;
--   * no payments, credit returns, or debit memos on the copy;
--   * its stock-out logs exactly mirror its items (removed, so stock is not doubled);
--   * its single ledger debit matches the kept copy's debit (removed).
-- Every changed or removed row is archived as JSON in
-- tblsales_document_duplicate_archive before the change.
-- setup.sh reapplies migrations; once the data is clean, later runs change nothing.

CREATE TABLE IF NOT EXISTS tblsales_document_duplicate_archive (
    lid BIGINT AUTO_INCREMENT PRIMARY KEY,
    lbatch VARCHAR(64) NOT NULL,
    ldocument_type VARCHAR(32) NOT NULL,
    ldocument_refno VARCHAR(255) NOT NULL,
    lkeep_refno VARCHAR(255) NOT NULL,
    lsource_table VARCHAR(64) NOT NULL,
    lsource_lid INT NOT NULL,
    laction VARCHAR(16) NOT NULL,
    lrow JSON NOT NULL,
    larchived_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_duplicate_archive_document (ldocument_refno),
    KEY idx_duplicate_archive_batch (lbatch)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Legacy text columns hold numbers; compare them leniently like the PHP tool does.
SET @sales_document_duplicates_085_mode := @@SESSION.sql_mode;
SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION';

DROP PROCEDURE IF EXISTS archive_sales_document_duplicates_085;
DROP PROCEDURE IF EXISTS cancel_later_sales_document_duplicates_085;
DELIMITER //

-- Copies whole rows (every current column) into the archive as JSON.
CREATE PROCEDURE archive_sales_document_duplicates_085(IN p_table VARCHAR(64), IN p_join TEXT, IN p_action VARCHAR(16))
BEGIN
    SET @duplicate_085_columns := NULL;
    SELECT GROUP_CONCAT(CONCAT(QUOTE(column_name), ', t.`', REPLACE(column_name, '`', '``'), '`')
                        ORDER BY ordinal_position SEPARATOR ', ')
      INTO @duplicate_085_columns
      FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = p_table;
    SET @duplicate_085_sql := CONCAT(
        'INSERT INTO tblsales_document_duplicate_archive ',
        '(lbatch, ldocument_type, ldocument_refno, lkeep_refno, lsource_table, lsource_lid, laction, lrow) ',
        'SELECT @duplicate_085_batch, w.doc_type, w.refno, w.keep_ref, ', QUOTE(p_table), ', t.lid, ',
        QUOTE(p_action), ', JSON_OBJECT(', @duplicate_085_columns, ') ',
        'FROM `', p_table, '` t JOIN sales_document_duplicates_085 w ON ', p_join);
    PREPARE duplicate_085_stmt FROM @duplicate_085_sql;
    EXECUTE duplicate_085_stmt;
    DEALLOCATE PREPARE duplicate_085_stmt;
END//

CREATE PROCEDURE cancel_later_sales_document_duplicates_085()
cleanup: BEGIN
    DECLARE v_locked INT DEFAULT 0;
    DECLARE v_order_slips INT DEFAULT 0;
    DECLARE v_invoices INT DEFAULT 0;
    DECLARE v_inventory INT DEFAULT 0;
    DECLARE v_ledger INT DEFAULT 0;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        ROLLBACK;
        DROP TABLE IF EXISTS sales_document_duplicates_085, sales_document_duplicate_facts_085;
        RESIGNAL;
    END;

    IF (SELECT COUNT(*) FROM information_schema.tables
        WHERE table_schema = DATABASE() AND engine = 'InnoDB'
          AND table_name IN ('tbldelivery_receipt', 'tblinvoice_list', 'tblinventory_logs', 'tblledger')) <> 4 THEN
        SELECT '[SKIP] 085 duplicate sales document cleanup needs transactional (InnoDB) tables' AS cleanup_status;
        LEAVE cleanup;
    END IF;

    SET SESSION group_concat_max_len = 16777216;
    DROP TABLE IF EXISTS sales_document_duplicates_085;
    CREATE TABLE sales_document_duplicates_085 (
        doc_type VARBINARY(32) NOT NULL,
        label VARBINARY(32) NOT NULL,
        doc_lid INT NOT NULL,
        refno VARBINARY(255) NOT NULL,
        main_id VARBINARY(255) NOT NULL,
        sales_refno VARBINARY(255) NOT NULL,
        customer VARBINARY(255) NOT NULL,
        keep_ref VARBINARY(255) NOT NULL,
        keep_lid INT NULL,
        PRIMARY KEY (doc_type, doc_lid),
        KEY idx_duplicates_085_refno (refno),
        KEY idx_duplicates_085_keep (keep_ref)
    ) ENGINE=InnoDB;
    DROP TABLE IF EXISTS sales_document_duplicate_facts_085;
    CREATE TABLE sales_document_duplicate_facts_085 (
        fact VARBINARY(32) NOT NULL,
        refno VARBINARY(255) NOT NULL,
        cnt INT NOT NULL DEFAULT 0,
        bad INT NOT NULL DEFAULT 0,
        sig LONGBLOB NULL,
        sig2 LONGBLOB NULL,
        PRIMARY KEY (fact, refno)
    ) ENGINE=InnoDB;

    START TRANSACTION;

    -- Active documents whose Sales Order links to a different copy.
    INSERT IGNORE INTO sales_document_duplicates_085
        (doc_type, label, doc_lid, refno, main_id, sales_refno, customer, keep_ref, keep_lid)
    SELECT 'order_slip', 'Order Slip', d.lid, d.lrefno, d.lmain_id, d.lsales_refno, d.lcustomerid, so.ldr_refno,
           (SELECT MIN(cur.lid) FROM tbldelivery_receipt cur WHERE cur.lmain_id = d.lmain_id AND cur.lrefno = so.ldr_refno)
      FROM tbldelivery_receipt d
      INNER JOIN tbltransaction so ON so.lmain_id = d.lmain_id AND so.lrefno = d.lsales_refno
           AND so.lcustomerid = d.lcustomerid
     WHERE COALESCE(d.lcancel, 0) = 0 AND LOWER(COALESCE(d.lstatus, '')) <> 'cancelled'
       AND COALESCE(so.lcancel, 0) = 0
       AND COALESCE(so.ldr_refno, '') <> '' AND so.ldr_refno <> d.lrefno;

    INSERT IGNORE INTO sales_document_duplicates_085
        (doc_type, label, doc_lid, refno, main_id, sales_refno, customer, keep_ref, keep_lid)
    SELECT 'invoice', 'Invoice', d.lid, d.lrefno, d.lmain_id, d.lsales_refno, d.lcustomerid, so.invoice_refno,
           (SELECT MIN(cur.lid) FROM tblinvoice_list cur WHERE cur.lmain_id = d.lmain_id AND cur.lrefno = so.invoice_refno)
      FROM tblinvoice_list d
      INNER JOIN tbltransaction so ON so.lmain_id = d.lmain_id AND so.lrefno = d.lsales_refno
           AND so.lcustomerid = d.lcustomerid
     WHERE COALESCE(d.lcancel, 0) = 0 AND LOWER(COALESCE(d.lstatus, '')) <> 'cancelled'
       AND COALESCE(so.lcancel, 0) = 0
       AND COALESCE(so.invoice_refno, '') <> '' AND so.invoice_refno <> d.lrefno;

    -- Later copies only: keep the earlier record when the Sales Order links to a later copy.
    DELETE FROM sales_document_duplicates_085 WHERE keep_lid IS NULL OR doc_lid < keep_lid;

    IF NOT EXISTS (SELECT 1 FROM sales_document_duplicates_085) THEN
        COMMIT;
        DROP TABLE IF EXISTS sales_document_duplicates_085, sales_document_duplicate_facts_085;
        SELECT '[OK] 085 no later duplicate sales documents to cancel' AS cleanup_status;
        LEAVE cleanup;
    END IF;

    -- Serialize with document creation, which locks the Sales Order row.
    SELECT COUNT(*) INTO v_locked
      FROM tbltransaction o
      JOIN sales_document_duplicates_085 w ON o.lmain_id = w.main_id AND o.lrefno = w.sales_refno
       FOR UPDATE;
    SELECT COUNT(*) INTO v_locked
      FROM tbldelivery_receipt x
      JOIN sales_document_duplicates_085 w ON w.doc_type = 'order_slip' AND x.lmain_id = w.main_id
           AND x.lrefno IN (w.refno, w.keep_ref)
       FOR UPDATE;
    SELECT COUNT(*) INTO v_locked
      FROM tblinvoice_list x
      JOIN sales_document_duplicates_085 w ON w.doc_type = 'invoice' AND x.lmain_id = w.main_id
           AND x.lrefno IN (w.refno, w.keep_ref)
       FOR UPDATE;

    -- Exactly one Sales Order.
    DELETE FROM sales_document_duplicates_085
     WHERE (SELECT COUNT(*) FROM tbltransaction o
             WHERE o.lmain_id = sales_document_duplicates_085.main_id
               AND o.lrefno = sales_document_duplicates_085.sales_refno) <> 1;

    -- Both copies exist once, belong to the same active sale, and share a tax type.
    DELETE FROM sales_document_duplicates_085
     WHERE doc_type = 'order_slip' AND (
        (SELECT COUNT(*) FROM tbldelivery_receipt x
          WHERE x.lmain_id = sales_document_duplicates_085.main_id
            AND x.lrefno IN (sales_document_duplicates_085.refno, sales_document_duplicates_085.keep_ref)) <> 2
        OR EXISTS (
            SELECT 1 FROM tbldelivery_receipt x
              JOIN tbltransaction o ON o.lmain_id = sales_document_duplicates_085.main_id
                   AND o.lrefno = sales_document_duplicates_085.sales_refno
             WHERE x.lmain_id = sales_document_duplicates_085.main_id
               AND x.lrefno IN (sales_document_duplicates_085.refno, sales_document_duplicates_085.keep_ref)
               AND NOT (CAST(COALESCE(x.lsales_refno, '') AS BINARY) = sales_document_duplicates_085.sales_refno
                        AND CAST(COALESCE(x.lcustomerid, '') AS BINARY) = CAST(COALESCE(o.lcustomerid, '') AS BINARY)
                        AND COALESCE(x.lcancel, 0) = 0
                        AND LOWER(COALESCE(x.lstatus, '')) = 'posted'))
        OR (SELECT COUNT(DISTINCT CAST(LOWER(TRIM(COALESCE(x.ltax_type, ''))) AS BINARY)) FROM tbldelivery_receipt x
             WHERE x.lmain_id = sales_document_duplicates_085.main_id
               AND x.lrefno IN (sales_document_duplicates_085.refno, sales_document_duplicates_085.keep_ref)) <> 1);

    DELETE FROM sales_document_duplicates_085
     WHERE doc_type = 'invoice' AND (
        (SELECT COUNT(*) FROM tblinvoice_list x
          WHERE x.lmain_id = sales_document_duplicates_085.main_id
            AND x.lrefno IN (sales_document_duplicates_085.refno, sales_document_duplicates_085.keep_ref)) <> 2
        OR EXISTS (
            SELECT 1 FROM tblinvoice_list x
              JOIN tbltransaction o ON o.lmain_id = sales_document_duplicates_085.main_id
                   AND o.lrefno = sales_document_duplicates_085.sales_refno
             WHERE x.lmain_id = sales_document_duplicates_085.main_id
               AND x.lrefno IN (sales_document_duplicates_085.refno, sales_document_duplicates_085.keep_ref)
               AND NOT (CAST(COALESCE(x.lsales_refno, '') AS BINARY) = sales_document_duplicates_085.sales_refno
                        AND CAST(COALESCE(x.lcustomerid, '') AS BINARY) = CAST(COALESCE(o.lcustomerid, '') AS BINARY)
                        AND COALESCE(x.lcancel, 0) = 0 AND COALESCE(x.lcancel_invoice, 0) = 0
                        AND LOWER(COALESCE(x.lstatus, '')) = 'posted'))
        OR (SELECT COUNT(DISTINCT CAST(LOWER(TRIM(COALESCE(x.ltax_type, ''))) AS BINARY)) FROM tblinvoice_list x
             WHERE x.lmain_id = sales_document_duplicates_085.main_id
               AND x.lrefno IN (sales_document_duplicates_085.refno, sales_document_duplicates_085.keep_ref)) <> 1);

    -- Keep copies that have payments, credit returns, or debit memos.
    DELETE w FROM sales_document_duplicates_085 w
      JOIN tblcollection_item_transactions t ON t.ltransaction_refno = w.refno;
    DELETE w FROM sales_document_duplicates_085 w
      JOIN tblcredit_return_item t ON t.ltransaction_item_id = w.refno;
    DELETE w FROM sales_document_duplicates_085 w
      JOIN tbldebit_memo t ON t.ltrans_refno = w.refno;

    -- One pass per table: item signatures (code, part no, description, brand,
    -- qty, price, remark; order-insensitive), stock-out logs, and ledger debits.
    INSERT INTO sales_document_duplicate_facts_085 (fact, refno, cnt, sig, sig2)
    SELECT 'order_slip_items', r.refno, COUNT(*),
           GROUP_CONCAT(
               CAST(CONCAT_WS(CHAR(31), COALESCE(i.litemcode, CHAR(0)), COALESCE(i.lpartno, CHAR(0)), COALESCE(i.ldesc, CHAR(0)),
                    COALESCE(i.lbrand, CHAR(0)), COALESCE(i.lqty, 0) + 0E0, COALESCE(i.lprice, 0) + 0E0, TRIM(COALESCE(i.lremark, ''))) AS BINARY)
               ORDER BY CAST(CONCAT_WS(CHAR(31), COALESCE(i.litemcode, CHAR(0)), COALESCE(i.lpartno, CHAR(0)), COALESCE(i.ldesc, CHAR(0)),
                    COALESCE(i.lbrand, CHAR(0)), COALESCE(i.lqty, 0) + 0E0, COALESCE(i.lprice, 0) + 0E0, TRIM(COALESCE(i.lremark, ''))) AS BINARY)
               SEPARATOR 0x1e),
           GROUP_CONCAT(
               CONCAT(CAST(COALESCE(i.lqty, 0) AS DECIMAL(20,4)), '|', CAST(COALESCE(i.lprice, 0) AS DECIMAL(20,2)))
               ORDER BY CONCAT(CAST(COALESCE(i.lqty, 0) AS DECIMAL(20,4)), '|', CAST(COALESCE(i.lprice, 0) AS DECIMAL(20,2)))
               SEPARATOR ',')
      FROM (SELECT refno FROM sales_document_duplicates_085 WHERE doc_type = 'order_slip'
            UNION SELECT keep_ref FROM sales_document_duplicates_085 WHERE doc_type = 'order_slip') r
      JOIN tbldelivery_receipt_items i ON i.lor_refno = r.refno
     GROUP BY r.refno;

    INSERT INTO sales_document_duplicate_facts_085 (fact, refno, cnt, sig, sig2)
    SELECT 'invoice_items', r.refno, COUNT(*),
           GROUP_CONCAT(
               CAST(CONCAT_WS(CHAR(31), COALESCE(i.litemcode, CHAR(0)), COALESCE(i.lpartno, CHAR(0)), COALESCE(i.ldesc, CHAR(0)),
                    COALESCE(i.lbrand, CHAR(0)), COALESCE(i.lqty, 0) + 0E0, COALESCE(i.lprice, 0) + 0E0, TRIM(COALESCE(i.lremark, ''))) AS BINARY)
               ORDER BY CAST(CONCAT_WS(CHAR(31), COALESCE(i.litemcode, CHAR(0)), COALESCE(i.lpartno, CHAR(0)), COALESCE(i.ldesc, CHAR(0)),
                    COALESCE(i.lbrand, CHAR(0)), COALESCE(i.lqty, 0) + 0E0, COALESCE(i.lprice, 0) + 0E0, TRIM(COALESCE(i.lremark, ''))) AS BINARY)
               SEPARATOR 0x1e),
           GROUP_CONCAT(
               CONCAT(CAST(COALESCE(i.lqty, 0) AS DECIMAL(20,4)), '|', CAST(COALESCE(i.lprice, 0) AS DECIMAL(20,2)))
               ORDER BY CONCAT(CAST(COALESCE(i.lqty, 0) AS DECIMAL(20,4)), '|', CAST(COALESCE(i.lprice, 0) AS DECIMAL(20,2)))
               SEPARATOR ',')
      FROM (SELECT refno FROM sales_document_duplicates_085 WHERE doc_type = 'invoice'
            UNION SELECT keep_ref FROM sales_document_duplicates_085 WHERE doc_type = 'invoice') r
      JOIN tblinvoice_itemrec i ON i.linvoice_refno = r.refno
     GROUP BY r.refno;

    INSERT INTO sales_document_duplicate_facts_085 (fact, refno, cnt, bad, sig)
    SELECT 'inventory', w.refno, COUNT(*),
           SUM(NOT (CAST(COALESCE(l.ltransaction_type, '') AS BINARY) = w.label
                    AND COALESCE(l.lin, 0) = 0 AND COALESCE(l.lout, 0) > 0
                    AND TRIM(COALESCE(l.lstatus_logs, '')) = '-')),
           GROUP_CONCAT(
               CONCAT(CAST(COALESCE(l.lout, 0) AS DECIMAL(20,4)), '|', CAST(COALESCE(l.lprice, 0) AS DECIMAL(20,2)))
               ORDER BY CONCAT(CAST(COALESCE(l.lout, 0) AS DECIMAL(20,4)), '|', CAST(COALESCE(l.lprice, 0) AS DECIMAL(20,2)))
               SEPARATOR ',')
      FROM sales_document_duplicates_085 w
      JOIN tblinventory_logs l ON l.lrefno = w.refno
     GROUP BY w.refno;

    -- Ledger debit for the copy (any branch) and for the kept copy (same branch).
    INSERT INTO sales_document_duplicate_facts_085 (fact, refno, cnt, bad, sig)
    SELECT 'ledger', w.refno, COUNT(*),
           SUM(NOT (CAST(COALESCE(l.lmainid, '') AS SIGNED) = CAST(w.main_id AS SIGNED)
                    AND CAST(COALESCE(l.lcustomerid, '') AS BINARY) = w.customer
                    AND CAST(COALESCE(l.ltype, '') AS BINARY) = 'Debit'
                    AND CAST(COALESCE(l.lref_name, '') AS BINARY) = w.label
                    AND COALESCE(l.lcredit, 0) = 0
                    AND COALESCE(l.lpdc, '') + 0 = 0
                    AND COALESCE(l.lcollection_id, 0) = 0
                    AND COALESCE(l.ldebit, 0) > 0
                    AND CAST(COALESCE(l.lamt, '') + 0 AS DECIMAL(20,2)) = CAST(l.ldebit AS DECIMAL(20,2)))),
           GROUP_CONCAT(CAST(l.ldebit AS DECIMAL(20,2)) ORDER BY l.lid SEPARATOR ',')
      FROM sales_document_duplicates_085 w
      JOIN tblledger l ON l.lrefno = w.refno
     GROUP BY w.refno;

    INSERT INTO sales_document_duplicate_facts_085 (fact, refno, cnt, bad, sig)
    SELECT 'keep_ledger', w.refno, COUNT(*),
           SUM(NOT (CAST(COALESCE(l.lmainid, '') AS SIGNED) = CAST(w.main_id AS SIGNED)
                    AND CAST(COALESCE(l.lcustomerid, '') AS BINARY) = w.customer
                    AND CAST(COALESCE(l.ltype, '') AS BINARY) = 'Debit'
                    AND CAST(COALESCE(l.lref_name, '') AS BINARY) = w.label
                    AND COALESCE(l.lcredit, 0) = 0
                    AND COALESCE(l.lpdc, '') + 0 = 0
                    AND COALESCE(l.lcollection_id, 0) = 0
                    AND COALESCE(l.ldebit, 0) > 0
                    AND CAST(COALESCE(l.lamt, '') + 0 AS DECIMAL(20,2)) = CAST(l.ldebit AS DECIMAL(20,2)))),
           GROUP_CONCAT(CAST(l.ldebit AS DECIMAL(20,2)) ORDER BY l.lid SEPARATOR ',')
      FROM sales_document_duplicates_085 w
      JOIN tblledger l ON l.lrefno = w.keep_ref AND l.lmainid = w.main_id
     GROUP BY w.refno;

    -- Same items; stock-out mirrors the items; one ledger debit equal to the kept copy's.
    DELETE w FROM sales_document_duplicates_085 w
      LEFT JOIN sales_document_duplicate_facts_085 oi ON oi.fact = CONCAT(w.doc_type, '_items') AND oi.refno = w.refno
      LEFT JOIN sales_document_duplicate_facts_085 ki ON ki.fact = CONCAT(w.doc_type, '_items') AND ki.refno = w.keep_ref
      LEFT JOIN sales_document_duplicate_facts_085 iv ON iv.fact = 'inventory' AND iv.refno = w.refno
      LEFT JOIN sales_document_duplicate_facts_085 lo ON lo.fact = 'ledger' AND lo.refno = w.refno
      LEFT JOIN sales_document_duplicate_facts_085 lk ON lk.fact = 'keep_ledger' AND lk.refno = w.refno
     WHERE oi.cnt IS NULL
        OR NOT (oi.sig <=> ki.sig)
        OR (iv.cnt IS NOT NULL AND (iv.cnt <> oi.cnt OR iv.bad > 0 OR NOT (iv.sig <=> oi.sig2)))
        OR (lo.cnt IS NOT NULL AND (lo.cnt <> 1 OR COALESCE(lk.cnt, 0) <> 1 OR lo.bad > 0
                                    OR COALESCE(lk.bad, 0) > 0 OR NOT (lo.sig <=> lk.sig)));

    SELECT COALESCE(SUM(w.doc_type = 'order_slip'), 0), COALESCE(SUM(w.doc_type = 'invoice'), 0),
           COALESCE(SUM(iv.cnt), 0), COALESCE(SUM(lo.cnt), 0)
      INTO v_order_slips, v_invoices, v_inventory, v_ledger
      FROM sales_document_duplicates_085 w
      LEFT JOIN sales_document_duplicate_facts_085 iv ON iv.fact = 'inventory' AND iv.refno = w.refno
      LEFT JOIN sales_document_duplicate_facts_085 lo ON lo.fact = 'ledger' AND lo.refno = w.refno;

    IF v_order_slips + v_invoices = 0 THEN
        COMMIT;
        DROP TABLE IF EXISTS sales_document_duplicates_085, sales_document_duplicate_facts_085;
        SELECT '[OK] 085 no later duplicate sales documents to cancel' AS cleanup_status;
        LEAVE cleanup;
    END IF;

    SET @duplicate_085_batch := CONCAT('085-', DATE_FORMAT(NOW(), '%Y%m%d%H%i%s'));
    CALL archive_sales_document_duplicates_085('tbldelivery_receipt', 't.lid = w.doc_lid AND w.doc_type = ''order_slip''', 'cancelled');
    CALL archive_sales_document_duplicates_085('tblinvoice_list', 't.lid = w.doc_lid AND w.doc_type = ''invoice''', 'cancelled');
    CALL archive_sales_document_duplicates_085('tbldelivery_receipt_items', 't.lor_refno = w.refno AND w.doc_type = ''order_slip''', 'reference');
    CALL archive_sales_document_duplicates_085('tblinvoice_itemrec', 't.linvoice_refno = w.refno AND w.doc_type = ''invoice''', 'reference');
    CALL archive_sales_document_duplicates_085('tblinventory_logs', 't.lrefno = w.refno', 'deleted');
    CALL archive_sales_document_duplicates_085('tblledger', 't.lrefno = w.refno', 'deleted');

    UPDATE tbldelivery_receipt d
      JOIN sales_document_duplicates_085 w ON w.doc_type = 'order_slip' AND d.lid = w.doc_lid
           AND d.lmain_id = w.main_id AND d.lrefno = w.refno
       SET d.lcancel = 1, d.lstatus = 'Cancelled';
    IF ROW_COUNT() <> v_order_slips THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '085: an Order Slip changed during duplicate cleanup';
    END IF;

    UPDATE tblinvoice_list d
      JOIN sales_document_duplicates_085 w ON w.doc_type = 'invoice' AND d.lid = w.doc_lid
           AND d.lmain_id = w.main_id AND d.lrefno = w.refno
       SET d.lcancel = 1, d.lstatus = 'Cancelled', d.lcancel_invoice = 1;
    IF ROW_COUNT() <> v_invoices THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '085: an Invoice changed during duplicate cleanup';
    END IF;

    DELETE l FROM tblinventory_logs l JOIN sales_document_duplicates_085 w ON l.lrefno = w.refno;
    IF ROW_COUNT() <> v_inventory THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '085: stock movement changed during duplicate cleanup';
    END IF;

    DELETE l FROM tblledger l JOIN sales_document_duplicates_085 w ON l.lrefno = w.refno;
    IF ROW_COUNT() <> v_ledger THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '085: ledger changed during duplicate cleanup';
    END IF;

    COMMIT;
    DROP TABLE IF EXISTS sales_document_duplicates_085, sales_document_duplicate_facts_085;
    SELECT CONCAT('[OK] 085 cancelled ', v_order_slips, ' order slips and ', v_invoices, ' invoices; removed ',
                  v_inventory, ' stock logs and ', v_ledger, ' ledger debits (archive batch ', @duplicate_085_batch, ')') AS cleanup_status;
END//
DELIMITER ;

CALL cancel_later_sales_document_duplicates_085();
DROP PROCEDURE cancel_later_sales_document_duplicates_085;
DROP PROCEDURE archive_sales_document_duplicates_085;
SET SESSION sql_mode = @sales_document_duplicates_085_mode;
