-- Recycle Bin showed "Merged into <internal customer ID>: ..." for merged
-- customers. Replace the ID with the kept customer's name. Safe to re-run:
-- rows that already show a name no longer match the LIKE pattern.
UPDATE tblpatient d
JOIN customer_merge_redirects r
  ON r.main_id = d.lmain_id
 AND r.old_customer_session_id = d.lsessionid
JOIN tblpatient s
  ON s.lmain_id = r.main_id
 AND s.lsessionid = r.surviving_customer_session_id
SET d.ldelete_reason = CONCAT(
    'Merged into ',
    TRIM(s.lcompany),
    SUBSTRING(d.ldelete_reason, CHAR_LENGTH(CONCAT('Merged into ', r.surviving_customer_session_id)) + 1)
)
WHERE d.ldeleted = 1
  AND TRIM(COALESCE(s.lcompany, '')) <> ''
  AND d.ldelete_reason LIKE CONCAT('Merged into ', r.surviving_customer_session_id, ':%');
