-- Case 189: every sales return (credit memo) must reference the incident report
-- that recorded the customer's issue. Kept outside the legacy latin1
-- tblcredit_memo table. One incident report per sales return, and an incident
-- report can only be used by one sales return. Deleting a pending sales return
-- deletes its link so the incident report becomes selectable again.
CREATE TABLE IF NOT EXISTS sales_return_incident_links (
  lid BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  main_id INT NOT NULL,
  credit_memo_refno VARCHAR(64) NOT NULL,
  incident_report_id VARCHAR(64) NOT NULL,
  linked_by INT NOT NULL DEFAULT 0,
  linked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (lid),
  UNIQUE KEY uniq_sales_return_incident_refno (main_id, credit_memo_refno),
  UNIQUE KEY uniq_sales_return_incident_report (main_id, incident_report_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
