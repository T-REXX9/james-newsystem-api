-- Notifications must show the Sales Order number (e.g. NSO-49506), never the
-- internal refno. Older "converted" and "approved" messages stored the refno;
-- swap it for the SO number. Safe to re-run: repaired rows no longer match.
UPDATE tblnotifications n
JOIN tbltransaction so
  ON so.lrefno = SUBSTRING_INDEX(SUBSTRING_INDEX(n.lrefno, ':', 2), ':', -1)
SET n.lmessage = REPLACE(n.lmessage, so.lrefno, so.lsaleno)
WHERE n.ltitle IN ('Sales Inquiry Converted to Sales Order', 'Sales Order Approved')
  AND n.lrefno LIKE 'sales_order:%'
  AND COALESCE(so.lsaleno, '') <> ''
  AND so.lrefno <> ''
  AND LOCATE(so.lrefno, n.lmessage) > 0;

-- The Sales Order was deleted, so there is no number to show: drop the refno.
UPDATE tblnotifications
SET lmessage = CONCAT(SUBSTRING_INDEX(lmessage, ' to Sales Order ', 1), ' to a Sales Order.')
WHERE ltitle = 'Sales Inquiry Converted to Sales Order'
  AND lmessage REGEXP ' to Sales Order [0-9]{12,}\\.$';

UPDATE tblnotifications
SET lmessage = 'Sales Order has been approved.'
WHERE ltitle = 'Sales Order Approved'
  AND lmessage REGEXP '^Sales Order [0-9]{12,} has been approved\\.$';
