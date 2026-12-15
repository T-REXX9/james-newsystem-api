<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Support\AccountingReadGuard;
use App\Support\DailyCallAccessPolicy;
use App\Support\DailyCallClaimPolicy;
use App\Support\IncidentReportExplanationStore;
use App\Support\IncidentReportOrderStore;
use App\Support\PostedSalesDocumentSql;
use App\Support\Exceptions\HttpException;
use App\Support\SqlDateTimeNormalizer;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

final class DailyCallMonitoringRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function isApprover(int $mainId, int $userId): bool
    {
        $statement = $this->db->pdo()->prepare(
            "SELECT 1 FROM tblapprover WHERE lmain_id = ? AND lstaff_id = ? AND UPPER(COALESCE(ltrans_type, '')) IN ('INCIDENT', 'INCIDENT REPORT', 'IR', 'SALES RETURN', 'SR') LIMIT 1"
        );
        $statement->execute([$mainId, $userId]);
        return (bool) $statement->fetchColumn();
    }

    public function getExcelRows(int $mainId, string $status = 'all', string $search = '', ?int $viewerUserId = null): array
    {
        $customers = $this->getCustomerBaseRows($mainId, 'all', $search, $viewerUserId);
        if (count($customers) === 0) {
            return [];
        }

        $customerIds = array_values(array_filter(array_map(
            static fn(array $row): string => (string) ($row['id'] ?? ''),
            $customers
        )));

        $monthFrom = date('Y-m-01');
        $lastMonthFrom = date('Y-m-01', strtotime('first day of last month'));
        $purchases = $this->getPurchaseRows($mainId, $customerIds, $lastMonthFrom);
        $callLogs = $this->getCallLogRows($mainId, $customerIds);
        $metrics = $this->getCustomerMetrics($mainId, $customerIds);

        $purchasesByCustomer = [];
        foreach ($purchases as $row) {
            $cid = (string) ($row['contact_id'] ?? '');
            if ($cid === '') {
                continue;
            }
            if (!isset($purchasesByCustomer[$cid])) {
                $purchasesByCustomer[$cid] = [];
            }
            $purchasesByCustomer[$cid][] = $row;
        }

        $logsByCustomer = [];
        foreach ($callLogs as $row) {
            $cid = (string) ($row['contact_id'] ?? '');
            if ($cid === '') {
                continue;
            }
            if (!isset($logsByCustomer[$cid])) {
                $logsByCustomer[$cid] = [];
            }
            $logsByCustomer[$cid][] = $row;
        }

        $rows = [];
        foreach ($customers as $customer) {
            $cid = (string) ($customer['id'] ?? '');
            $customerPurchases = $purchasesByCustomer[$cid] ?? [];
            $monthlyOrder = $this->computeCurrentMonthOrder($customerPurchases);
            $lastMonthOrder = $this->computeMonthOrder($customerPurchases, $lastMonthFrom);
            $weeklyTotals = $this->computeWeeklyRangeTotals($customerPurchases);
            $dailyActivity = $this->buildDailyActivity($logsByCustomer[$cid] ?? []);

            $metricsRow = $metrics[$cid] ?? null;
            $statusLabel = $this->resolveDailyCallStatus($monthlyOrder, (string) ($customer['status_label'] ?? ''));

            $rows[] = [
                'id' => $cid,
                'source' => $customer['source'] ?: 'Manual',
                'assignedTo' => $customer['assigned_to'] ?: 'Unassigned',
                'assignedTeamId' => trim((string) ($customer['assigned_team_id'] ?? '')) === '0' ? '' : trim((string) ($customer['assigned_team_id'] ?? '')),
                'assignedTeam' => (string) ($customer['assigned_team'] ?? ''),
                'assignedDate' => $this->formatDateText($customer['assigned_date']),
                'clientSince' => $this->formatDateText($metricsRow['first_purchase_date'] ?? null),
                'province' => $customer['province'] ?: '—',
                'city' => $customer['city'] ?: '—',
                'shopName' => $customer['shop_name'] ?: 'Unnamed Shop',
                'doNotContact' => (bool) ($customer['do_not_contact'] ?? false),
                'pastName' => $customer['past_name'] ?: '',
                'contactNumber' => $customer['contact_number'] ?: '—',
                'contactPersonName' => $customer['contact_person_name'] ?: '',
                'codeDate' => $this->formatCodeDate($customer['code_text'], $customer['code_date']),
                'dealerPriceGroup' => $customer['dealer_price_group'] ?: '',
                'dealerPriceDate' => $this->formatDateText($customer['dealer_price_date']),
                'ishinomotoDealerSince' => $this->formatDateText($customer['dealer_since']),
                'ishinomotoSignageSince' => $this->formatDateText($customer['signage_since']),
                'preferredBrand' => $this->normalizePreferredBrand((string) ($customer['preferred_brand'] ?? '')),
                'quota' => (float) ($customer['quota'] ?? 0),
                'terms' => $customer['mode_of_payment'] ?: '—',
                'modeOfPayment' => $customer['mode_of_payment'] ?: '—',
                'courier' => $customer['courier'] ?: '—',
                'status' => $statusLabel,
                'statusDate' => $this->formatDateText($customer['status_date']),
                'debtType' => (string) ($customer['debt_type'] ?? 'Good'),
                'customerStatus' => (int) ($customer['customer_status'] ?? 1),
                'lastPurchaseDate' => $this->formatDateText($metricsRow['last_purchase_date'] ?? null),
                'outstandingBalance' => (float) ($metricsRow['outstanding_balance'] ?? 0),
                'averageMonthlyOrder' => (float) ($metricsRow['average_monthly_purchase'] ?? 0),
                'monthlyOrder' => $monthlyOrder,
                'lastMonthOrder' => $lastMonthOrder,
                'weeklyRangeTotals' => $weeklyTotals,
                'dailyActivity' => $dailyActivity,
            ];
        }

        $statusLower = strtolower(trim($status));
        if ($statusLower !== '' && $statusLower !== 'all') {
            $rows = array_values(array_filter(
                $rows,
                static fn(array $row): bool => strtolower((string) ($row['status'] ?? '')) === $statusLower
            ));
        }

        usort($rows, static fn(array $a, array $b) => strcmp((string) $a['shopName'], (string) $b['shopName']));
        return $rows;
    }

    public function getOwnerSnapshot(int $mainId): array
    {
        $contacts = $this->getOwnerContacts($mainId);
        $contactIds = array_values(array_filter(array_map(
            static fn(array $row): string => (string) ($row['id'] ?? ''),
            $contacts
        )));

        $twelveMonthsAgo = date('Y-m-01', strtotime('-12 months'));
        return [
            'contacts' => $contacts,
            'callLogs' => $this->getCallLogRows($mainId, $contactIds),
            'purchases' => $this->getPurchaseRows($mainId, $contactIds, $twelveMonthsAgo),
            'inquiries' => $this->getInquiryRows($mainId, $contactIds),
            'returns' => [],
            'deals' => [],
            'profiles' => $this->getProfileRows($mainId),
        ];
    }

    public function getSalesPerformanceDashboard(int $mainId, int $year): array
    {
        $currentMonth = (int) date('n');
        $yearStart = sprintf('%04d-01-01', $year);
        $nextYearStart = sprintf('%04d-01-01', $year + 1);
        $monthStart = sprintf('%04d-%02d-01', $year, $currentMonth);
        $nextMonthStart = date('Y-m-d', strtotime($monthStart . ' +1 month'));

        $summaryStmt = $this->db->pdo()->prepare(<<<'SQL'
SELECT
    monthly.month,
    COALESCE(SUM(monthly.sales), 0) AS sales,
    COALESCE(SUM(monthly.collections), 0) AS collections
FROM (
    SELECT
        MONTH(t.ldate) AS month,
        SUM(COALESCE(item.lqty, 0) * COALESCE(item.lprice, 0)
            * CASE WHEN t.ltax_type = 'Exclusive' THEN 1.12 ELSE 1 END) AS sales,
        0 AS collections
    FROM tbltransaction t
    INNER JOIN tbltransaction_item item ON item.lrefno = t.lrefno
    WHERE t.lmain_id = :sales_main_id
      AND t.ldate >= :sales_year_start
      AND t.ldate < :sales_next_year_start
    GROUP BY MONTH(t.ldate)

    UNION ALL

    SELECT
        MONTH(lg.ldatetime) AS month,
        0 AS sales,
        SUM(COALESCE(lg.lcredit, 0)) AS collections
    FROM tblledger lg
    WHERE lg.lmainid = :collection_main_id
      AND LOWER(TRIM(COALESCE(lg.ltype, ''))) = 'credit'
      AND LOWER(TRIM(COALESCE(lg.lref_name, ''))) IN ('dcr', 'collection', 'collections')
      AND COALESCE(lg.lcredit, 0) > 0
      AND lg.ldatetime >= :collections_year_start
      AND lg.ldatetime < :collections_next_year_start
    GROUP BY MONTH(lg.ldatetime)
) monthly
GROUP BY monthly.month
ORDER BY monthly.month
SQL);
        $summaryStmt->execute([
            'sales_main_id' => $mainId,
            'sales_year_start' => $yearStart,
            'sales_next_year_start' => $nextYearStart,
            'collection_main_id' => $mainId,
            'collections_year_start' => $yearStart,
            'collections_next_year_start' => $nextYearStart,
        ]);
        $summaryRows = $summaryStmt->fetchAll(PDO::FETCH_ASSOC);
        $monthlySales = array_map(
            static fn(int $monthNumber): array => [
                'month' => $monthNumber,
                'sales' => 0.0,
                'collections' => 0.0,
            ],
            range(1, 12)
        );
        foreach ($summaryRows as $row) {
            $month = (int) ($row['month'] ?? 0);
            if ($month >= 1 && $month <= 12) {
                $monthlySales[$month - 1] = [
                    'month' => $month,
                    'sales' => (float) ($row['sales'] ?? 0),
                    'collections' => (float) ($row['collections'] ?? 0),
                ];
            }
        }
        // Keep the headline total in lockstep with the legacy transaction
        // calculation used to build the monthly series.
        $totalSalesYtd = array_sum(array_column($monthlySales, 'sales'));

        $kpiStmt = $this->db->pdo()->prepare(<<<'SQL'
SELECT
    COALESCE(SUM(CASE
        WHEN lg.ldatetime >= :collections_year_start AND lg.ldatetime < :collections_next_year_start
          AND LOWER(TRIM(COALESCE(lg.ltype, ''))) = 'credit'
          AND LOWER(TRIM(COALESCE(lg.lref_name, ''))) IN ('dcr', 'collection', 'collections')
          AND COALESCE(lg.lcredit, 0) > 0 THEN lg.lcredit
        ELSE 0 END), 0) AS total_collections_ytd,
    COALESCE(SUM(COALESCE(lg.ldebit, 0) - COALESCE(lg.lcredit, 0)), 0) AS outstanding_receivables
FROM tblledger lg
WHERE lg.lmainid = :main_id
SQL);
        $kpiStmt->execute([
            'main_id' => $mainId,
            'collections_year_start' => $yearStart,
            'collections_next_year_start' => $nextYearStart,
        ]);
        $kpis = $kpiStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $activeStmt = $this->db->pdo()->prepare(<<<'SQL'
SELECT COUNT(*)
FROM tblpatient p
WHERE p.lmain_id = :main_id
  AND COALESCE(p.ldeleted, 0) = 0
  AND LOWER(COALESCE(p.lactive, '')) NOT LIKE '%inactive%'
  AND COALESCE(p.lstatus, 1) <> 0
  AND LOWER(COALESCE(p.lprofile_type, '')) NOT LIKE '%prospective%'
  AND COALESCE(p.lstatus, 1) <> 3
SQL);
        $activeStmt->execute(['main_id' => $mainId]);
        $activeCustomers = (int) ($activeStmt->fetchColumn() ?: 0);

        // The legacy dashboard ranked each customer by one monthly transaction
        // from get_monthly_purchasers(), not by a sum of ledger debits. That
        // grouped query selected the first transaction; MIN(lid) preserves
        // that observed behavior deterministically under strict SQL modes.
        $topCustomersStmt = $this->db->pdo()->prepare(<<<'SQL'
SELECT
    t.lcustomerid AS customer_id,
    COALESCE(NULLIF(TRIM(t.lcompany), ''), 'Unnamed Customer') AS customer_name,
    SUM(COALESCE(item.lqty, 0) * COALESCE(item.lprice, 0))
        * CASE WHEN t.ltax_type = 'Exclusive' THEN 1.12 ELSE 1 END AS amount
FROM tbltransaction t
INNER JOIN (
    SELECT lmain_id, lcustomerid, MIN(lid) AS first_transaction_id
    FROM tbltransaction
    WHERE lmain_id = :main_id
      AND limported = 1
      AND lcancel = 0
      AND ldate >= :month_start
      AND ldate < :next_month_start
    GROUP BY lmain_id, lcustomerid
) monthly_purchasers ON monthly_purchasers.first_transaction_id = t.lid
INNER JOIN tbltransaction_item item ON item.lrefno = t.lrefno
GROUP BY t.lcustomerid, t.lcompany, t.ltax_type
HAVING amount > 0
ORDER BY amount DESC, customer_name ASC
LIMIT 10
SQL);
        $topCustomersStmt->execute([
            'main_id' => $mainId,
            'month_start' => $monthStart,
            'next_month_start' => $nextMonthStart,
        ]);
        $topCustomers = $topCustomersStmt->fetchAll(PDO::FETCH_ASSOC);

        $topSalespeopleStmt = $this->db->pdo()->prepare(<<<'SQL'
SELECT
    COALESCE(NULLIF(TRIM(CONCAT(a.lfname, ' ', a.llname)), ''), 'Unassigned') AS salesperson,
    COALESCE(SUM(CASE WHEN COALESCE(lg.ldebit, 0) > 0 THEN COALESCE(lg.ldebit, 0) ELSE 0 END), 0) AS amount
FROM tblledger lg
LEFT JOIN tblpatient p ON p.lsessionid = lg.lcustomerid AND p.lmain_id = lg.lmainid AND COALESCE(p.ldeleted, 0) = 0
LEFT JOIN tblaccount a ON a.lid = p.lsales_person AND COALESCE(a.lstatus, 0) = 1
WHERE lg.lmainid = :main_id
  AND lg.ldatetime >= :month_start
  AND lg.ldatetime < :next_month_start
  AND LOWER(TRIM(COALESCE(lg.ltype, ''))) = 'debit'
  AND LOWER(TRIM(COALESCE(lg.lref_name, ''))) IN ('invoice', 'order slip', 'order_slip')
GROUP BY p.lsales_person, a.lfname, a.llname
HAVING amount > 0
ORDER BY amount DESC, salesperson ASC
LIMIT 10
SQL);
        $topSalespeopleStmt->execute([
            'main_id' => $mainId,
            'month_start' => $monthStart,
            'next_month_start' => $nextMonthStart,
        ]);
        $topSalespeople = $topSalespeopleStmt->fetchAll(PDO::FETCH_ASSOC);

        $itemsStmt = $this->db->pdo()->prepare(<<<'SQL'
SELECT
    COALESCE(NULLIF(TRIM(s.item_code), ''), '—') AS item_code,
    COALESCE(NULLIF(TRIM(s.part_no), ''), '—') AS part_no,
    COALESCE(NULLIF(TRIM(s.description), ''), '—') AS description,
    COALESCE(SUM(s.qty), 0) AS qty_ytd,
    COALESCE(SUM(CASE WHEN s.sale_date >= :month_start THEN s.qty ELSE 0 END), 0) AS qty_mtd
FROM (
    SELECT
        inv.lmain_id,
        inv.ldate AS sale_date,
        item.litemcode AS item_code,
        item.lpartno AS part_no,
        item.ldesc AS description,
        COALESCE(item.lqty, 0) AS qty
    FROM tblinvoice_list inv
    INNER JOIN tblinvoice_itemrec item ON item.linvoice_refno = inv.lrefno
    WHERE inv.lmain_id = :invoice_main_id
      AND inv.ldate >= :invoice_year_start
      AND inv.ldate < :invoice_next_year_start
      AND COALESCE(inv.lcancel_invoice, 0) = 0
      AND LOWER(COALESCE(inv.lstatus, '')) <> 'cancelled'
    UNION ALL
    SELECT
        dr.lmain_id,
        dr.ldate AS sale_date,
        item.litemcode AS item_code,
        item.lpartno AS part_no,
        item.ldesc AS description,
        COALESCE(item.lqty, 0) AS qty
    FROM tbldelivery_receipt dr
    INNER JOIN tbldelivery_receipt_items item ON item.lor_refno = dr.lrefno
    WHERE dr.lmain_id = :receipt_main_id
      AND dr.ldate >= :receipt_year_start
      AND dr.ldate < :receipt_next_year_start
      AND COALESCE(dr.lcancel, 0) = 0
      AND LOWER(COALESCE(dr.lstatus, '')) <> 'cancelled'
) s
GROUP BY s.item_code, s.part_no, s.description
HAVING qty_ytd > 0
ORDER BY qty_ytd DESC, s.item_code ASC
SQL);
        $itemsStmt->execute([
            'month_start' => $monthStart,
            'invoice_main_id' => $mainId,
            'invoice_year_start' => $yearStart,
            'invoice_next_year_start' => $nextYearStart,
            'receipt_main_id' => $mainId,
            'receipt_year_start' => $yearStart,
            'receipt_next_year_start' => $nextYearStart,
        ]);
        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'year' => $year,
            'month' => $currentMonth,
            'kpis' => [
                'total_sales_ytd' => $totalSalesYtd,
                'total_collections_ytd' => (float) ($kpis['total_collections_ytd'] ?? 0),
                'outstanding_receivables' => (float) ($kpis['outstanding_receivables'] ?? 0),
                'active_customers' => $activeCustomers,
            ],
            'monthly_sales' => $monthlySales,
            'top_customers' => $topCustomers,
            'top_salespeople' => $topSalespeople,
            'item_performance' => $items,
        ];
    }

    /**
     * Current-month posted sales and assigned-customer status totals for the
     * Daily Call Monitoring team view. Sales amounts use the canonical Sales
     * Report invoice/delivery-receipt definition; each customer is assigned to
     * exactly one current salesperson or to the unassigned group.
     */
    public function getDailyCallSalesColorBreakdown(int $mainId): array
    {
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $agentStmt = $this->db->pdo()->prepare(<<<'SQL'
SELECT CAST(a.lid AS CHAR) AS id,
       COALESCE(NULLIF(TRIM(REGEXP_REPLACE(CONCAT_WS(' ', NULLIF(TRIM(a.lfname), ''), NULLIF(TRIM(a.lmname), ''), NULLIF(TRIM(a.llname), '')), '[[:space:]]+', ' ')), ''), 'Unnamed agent') AS name
FROM tblaccount a
JOIN tblusertype agent_type
  ON agent_type.lid = a.ltype
 AND LOWER(TRIM(REGEXP_REPLACE(COALESCE(agent_type.ltype_name, ''), '[[:space:]]+', ' '))) IN ('sales agent', 'sales person', 'salesperson')
WHERE a.lmother_id = :main_id
  AND a.lstatus = 1
ORDER BY name ASC, a.lid ASC
SQL);
        $agentStmt->execute(['main_id' => $mainId]);
        $agents = [];
        foreach ($agentStmt->fetchAll(PDO::FETCH_ASSOC) as $agent) {
            $id = (string) ($agent['id'] ?? '');
            if ($id !== '') {
                $agents[$id] = $this->emptyDailyCallSalesColorAgent($id, (string) $agent['name']);
            }
        }

        $blockedBreakdown = [
            'total' => 0,
            'existing_client' => 0,
            'verified_prospective' => 0,
            'unverified_prospective' => 0,
        ];
        foreach ((new CustomerDatabaseRepository($this->db))->listCustomerIdentifiers($mainId) as $customer) {
            $identifiers = $customer['identifiers'] ?? [];
            if (!in_array('Blacklisted', $identifiers, true)) {
                continue;
            }

            $blockedBreakdown['total']++;
            if (in_array('Verified Prospective', $identifiers, true)) {
                $blockedBreakdown['verified_prospective']++;
            } elseif (in_array('Unverified Prospective', $identifiers, true)) {
                $blockedBreakdown['unverified_prospective']++;
            } else {
                // New and existing non-prospect identities share this bucket.
                $blockedBreakdown['existing_client']++;
            }
        }

        $postedSalesCtes = PostedSalesDocumentSql::currentMonthCustomerSalesCtes();
        $blankCustomerSalesCte = PostedSalesDocumentSql::currentMonthBlankCustomerSalesCte();
        $sql = <<<SQL
WITH {$postedSalesCtes},
{$blankCustomerSalesCte},
purchase_date_candidates AS (
    SELECT lg.lcustomerid AS customer_id, MAX(DATE(lg.ldatetime)) AS last_purchase_date
    FROM tblledger lg
    WHERE lg.lmainid = :ledger_main_id
      AND lg.ldatetime >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 2 MONTH)
      AND lg.ldatetime < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
      AND COALESCE(lg.lcustomerid, '') <> ''
      AND LOWER(TRIM(COALESCE(lg.ltype, ''))) = 'debit'
      AND LOWER(TRIM(COALESCE(lg.lref_name, ''))) IN ('invoice', 'order slip', 'order_slip')
    GROUP BY lg.lcustomerid

    UNION ALL

    SELECT tr.lcustomerid AS customer_id, MAX(DATE(tr.ldate)) AS last_purchase_date
    FROM tbltransaction tr
    WHERE tr.lmain_id = :transaction_main_id
      AND tr.ldate >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 2 MONTH)
      AND tr.ldate < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
      AND COALESCE(tr.lcancel, 0) = 0
      AND COALESCE(tr.lsubmitstat, '') IN ('Approved', 'Posted', 'Submitted')
      AND COALESCE(tr.invoice_refno, '') = ''
      AND COALESCE(tr.ldr_refno, '') = ''
      AND COALESCE(tr.lcustomerid, '') <> ''
    GROUP BY tr.lcustomerid
),
purchase_history AS (
    SELECT customer_id, MAX(last_purchase_date) AS last_purchase_date
    FROM purchase_date_candidates
    GROUP BY customer_id
),
purchase_customer_ids AS (
    SELECT customer_id FROM purchase_history
    UNION
    SELECT customer_id FROM sales_report_current_month
),
scoped_sales_agents AS (
    SELECT a.lid,
           LOWER(TRIM(REGEXP_REPLACE(CONCAT_WS(' ', NULLIF(TRIM(a.lfname), ''), NULLIF(TRIM(a.llname), '')), '[[:space:]]+', ' '))) AS legacy_normalized_name,
           LOWER(TRIM(REGEXP_REPLACE(CONCAT_WS(' ', NULLIF(TRIM(a.lfname), ''), NULLIF(TRIM(a.lmname), ''), NULLIF(TRIM(a.llname), '')), '[[:space:]]+', ' '))) AS full_normalized_name
    FROM tblaccount a
    JOIN tblusertype agent_type
      ON agent_type.lid = a.ltype
     AND LOWER(TRIM(REGEXP_REPLACE(COALESCE(agent_type.ltype_name, ''), '[[:space:]]+', ' '))) IN ('sales agent', 'sales person', 'salesperson')
    WHERE a.lmother_id = :assignment_main_id
      AND a.lstatus = 1
),
sales_agent_name_aliases AS (
    SELECT lid, legacy_normalized_name AS normalized_name
    FROM scoped_sales_agents
    WHERE legacy_normalized_name <> ''

    UNION

    SELECT lid, full_normalized_name AS normalized_name
    FROM scoped_sales_agents
    WHERE full_normalized_name <> ''
),
unique_sales_agent_names AS (
    SELECT normalized_name, MIN(lid) AS agent_id
    FROM sales_agent_name_aliases
    WHERE normalized_name <> ''
    GROUP BY normalized_name
    HAVING COUNT(*) = 1
),
last_purchase AS (
    SELECT customer.customer_id,
           COALESCE(history.last_purchase_date, sales.last_sale_date) AS last_purchase_date
    FROM purchase_customer_ids customer
    LEFT JOIN purchase_history history ON history.customer_id = customer.customer_id
    LEFT JOIN sales_report_current_month sales ON sales.customer_id = customer.customer_id
),
live_customers AS (
    SELECT p.lsessionid AS customer_id,
           p.lsales_person AS assigned_agent_id,
           COALESCE(p.lstatus, 1) AS customer_status,
           COALESCE(p.ldebt_type, 'Good') AS debt_type
    FROM tblpatient p
    WHERE p.lmain_id = :customer_main_id
      AND COALESCE(p.ldeleted, 0) = 0
),
missing_sales_customers AS (
    SELECT sales.customer_id, NULL AS assigned_agent_id, 1 AS customer_status,
           'Good' AS debt_type
    FROM sales_report_current_month sales
    LEFT JOIN live_customers p ON p.customer_id = sales.customer_id
    WHERE p.customer_id IS NULL
),
customer_universe AS (
    SELECT * FROM live_customers
    UNION ALL
    SELECT * FROM missing_sales_customers
),
classified_customers AS (
    SELECT
        CASE WHEN account.lid IS NULL THEN NULL ELSE CAST(account.lid AS CHAR) END AS agent_id,
        COALESCE(NULLIF(TRIM(REGEXP_REPLACE(CONCAT_WS(' ', NULLIF(TRIM(account.lfname), ''), NULLIF(TRIM(account.lmname), ''), NULLIF(TRIM(account.llname), '')), '[[:space:]]+', ' ')), ''), 'Unassigned') AS agent_name,
        CASE
            WHEN customer.customer_status = 4 OR LOWER(TRIM(customer.debt_type)) = 'bad' THEN 'red'
            WHEN COALESCE(sales.current_month_sales, 0) > 0 THEN 'green'
            WHEN purchase.last_purchase_date IS NULL THEN 'white'
            WHEN ((YEAR(CURDATE()) - YEAR(purchase.last_purchase_date)) * 12
                + MONTH(CURDATE()) - MONTH(purchase.last_purchase_date)) >= 3 THEN 'white'
            WHEN ((YEAR(CURDATE()) - YEAR(purchase.last_purchase_date)) * 12
                + MONTH(CURDATE()) - MONTH(purchase.last_purchase_date)) = 2 THEN 'purple'
            ELSE 'yellow'
        END AS color,
        COALESCE(sales.current_month_sales, 0) AS sales
    FROM customer_universe customer
    LEFT JOIN scoped_sales_agents direct_account
      ON CAST(direct_account.lid AS CHAR) = TRIM(CAST(customer.assigned_agent_id AS CHAR))
    LEFT JOIN unique_sales_agent_names assigned_name
      ON assigned_name.normalized_name = LOWER(TRIM(REGEXP_REPLACE(CAST(customer.assigned_agent_id AS CHAR), '[[:space:]]+', ' ')))
    LEFT JOIN tblaccount account
     ON account.lid = COALESCE(direct_account.lid, assigned_name.agent_id)
     AND account.lmother_id = :agent_main_id
     AND account.lstatus = 1
     AND EXISTS (
        SELECT 1
        FROM tblusertype account_type
        WHERE account_type.lid = account.ltype
          AND LOWER(TRIM(REGEXP_REPLACE(COALESCE(account_type.ltype_name, ''), '[[:space:]]+', ' '))) IN ('sales agent', 'sales person', 'salesperson')
     )
    LEFT JOIN sales_report_current_month sales ON sales.customer_id = customer.customer_id
    LEFT JOIN last_purchase purchase ON purchase.customer_id = customer.customer_id
)
SELECT agent_id, agent_name, color, COUNT(*) AS customer_count,
       COALESCE(SUM(sales), 0) AS sales
FROM classified_customers
GROUP BY agent_id, agent_name, color
UNION ALL
SELECT NULL AS agent_id, 'Unassigned' AS agent_name, 'unclassified' AS color,
       0 AS customer_count, blank_sales.amount AS sales
FROM posted_sales_current_month_blank_customer blank_sales
WHERE blank_sales.amount <> 0
ORDER BY agent_name ASC, color ASC
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'sales_report_invoice_main_id' => $mainId,
            'sales_report_dr_main_id' => $mainId,
            'blank_sales_invoice_main_id' => $mainId,
            'blank_sales_receipt_main_id' => $mainId,
            'ledger_main_id' => $mainId,
            'transaction_main_id' => $mainId,
            'customer_main_id' => $mainId,
            'assignment_main_id' => $mainId,
            'agent_main_id' => $mainId,
        ]);

        $companyTotal = 0.0;
        $unassigned = $this->emptyDailyCallSalesColorAgent('', 'Unassigned');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = trim((string) ($row['agent_id'] ?? ''));
            $name = (string) ($row['agent_name'] ?? 'Unassigned');
            if ($id === '') {
                $target =& $unassigned;
            } else {
                if (!isset($agents[$id])) {
                    // Keep an attributed row in the totals if the account
                    // roster changed between the roster and aggregation queries.
                    $agents[$id] = $this->emptyDailyCallSalesColorAgent($id, $name);
                }
                $target =& $agents[$id];
            }
            $color = (string) ($row['color'] ?? 'white');
            $customerCount = (int) ($row['customer_count'] ?? 0);
            $sales = (float) ($row['sales'] ?? 0);
            $target['customer_count'] += $customerCount;
            $target['sales'] += $sales;
            if ($color === 'unclassified') {
                $target['unclassified_sales'] += $sales;
            } else {
                $target['colors'][$color]['customer_count'] += $customerCount;
                $target['colors'][$color]['sales'] += $sales;
            }
            $companyTotal += $sales;
            unset($target);
        }

        $agents = array_values($agents);
        usort($agents, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        return [
            'month' => date('Y-m'),
            'company_total' => $companyTotal,
            'blocked_customers' => [
                'total' => (int) ($blockedBreakdown['total'] ?? 0),
                'existing_client' => (int) ($blockedBreakdown['existing_client'] ?? 0),
                'verified_prospective' => (int) ($blockedBreakdown['verified_prospective'] ?? 0),
                'unverified_prospective' => (int) ($blockedBreakdown['unverified_prospective'] ?? 0),
            ],
            'agents' => $agents,
            'unassigned' => $unassigned,
        ];
    }

    private function emptyDailyCallSalesColorAgent(string $id, string $name): array
    {
        $colors = [];
        foreach (['green', 'yellow', 'purple', 'white', 'red'] as $color) {
            $colors[$color] = ['customer_count' => 0, 'sales' => 0.0];
        }
        return ['id' => $id, 'name' => $name, 'customer_count' => 0, 'sales' => 0.0, 'unclassified_sales' => 0.0, 'colors' => $colors];
    }

    public function getPurchaseMasterList(
        int $mainId,
        string $fromDate = '2025-10-01',
        string $search = '',
        ?int $viewerUserId = null
    ): array
    {
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $normalizedFromDate = $this->normalizeDateOrDefault($fromDate, '2025-10-01');
        $viewerAssignmentId = $this->resolveViewerAssignmentId($mainId, $viewerUserId);
        $where = [
            'p.lmain_id = :main_id',
            'COALESCE(p.ldeleted, 0) = 0',
        ];
        $mainIdStr = (string) $mainId;
        $params = [
            'main_id' => $mainId,
            'priority_from_date' => $normalizedFromDate,
            'historical_before_date_count' => $normalizedFromDate,
            'current_month' => date('Y-m'),
            'last_month' => date('Y-m', strtotime('-1 month')),
            'ledger_main_id' => $mainIdStr,
            'txn_priority_from_date' => $normalizedFromDate,
            'txn_historical_before_date' => $normalizedFromDate,
            'txn_current_month' => date('Y-m'),
            'txn_last_month' => date('Y-m', strtotime('-1 month')),
            'txn_main_id' => $mainId,
            'sales_report_invoice_main_id' => $mainId,
            'sales_report_dr_main_id' => $mainId,
            'purchase_invoice_main_id' => $mainId,
            'purchase_receipt_main_id' => $mainId,
            'customer_universe_main_id' => $mainId,
            'customer_universe_orphan_main_id' => $mainId,
            'customer_universe_live_main_id' => $mainId,
            'sales_report_thread_main_id' => $mainId,
            'sales_report_message_main_id' => $mainId,
            'override_message_main_id' => $mainId,
            'verification_main_id' => $mainId,
        ];

        if ($viewerAssignmentId !== null) {
            $where[] = '(
                CAST(COALESCE(p.lsales_person, 0) AS SIGNED) = :master_viewer_user_id
                OR (
                    CAST(COALESCE(p.lsales_team, 0) AS SIGNED) > 0
                    AND CAST(COALESCE(p.lsales_team, 0) AS SIGNED) = (
                    SELECT CAST(COALESCE(lteam, 0) AS SIGNED)
                    FROM tblaccount
                    WHERE lid = :master_viewer_team_user_id
                    LIMIT 1
                    )
                )
            )';
            $params['master_viewer_user_id'] = $viewerAssignmentId;
            $params['master_viewer_team_user_id'] = $viewerAssignmentId;
        }

        if (trim($search) !== '') {
            $where[] = "(
                p.lcompany LIKE :search_company
                OR EXISTS (
                    SELECT 1
                    FROM tlbCustomer_Details old_customer
                    WHERE old_customer.lsessionid = p.lsessionid
                      AND COALESCE(old_customer.loldname, '') LIKE :search_old_name
                )
                OR p.lcity LIKE :search_city
                OR p.lprovince LIKE :search_province
                OR p.lmobile LIKE :search_mobile
                OR p.lphone LIKE :search_phone
                OR cp_first.lc_mobile LIKE :search_contact_mobile
                OR cp_first.lc_phone LIKE :search_contact_phone
                OR p.lpatient_code LIKE :search_code
            )";
            $searchValue = '%' . trim($search) . '%';
            $params['search_company'] = $searchValue;
            $params['search_old_name'] = $searchValue;
            $params['search_city'] = $searchValue;
            $params['search_province'] = $searchValue;
            $params['search_mobile'] = $searchValue;
            $params['search_phone'] = $searchValue;
            $params['search_contact_mobile'] = $searchValue;
            $params['search_contact_phone'] = $searchValue;
            $params['search_code'] = $searchValue;
        }

        $whereSql = implode(' AND ', $where);
        $customerMergeSalesReportSql = '';
        if ($this->hasTable('customer_merge_requests')) {
            $params['sales_report_merge_main_id'] = $mainId;
            $customerMergeSalesReportSql = <<<'SQL'

    UNION ALL

    SELECT
        merge_request.main_id,
        merge_request.survivor_session_id AS contact_id,
        CONCAT(
            'Customer merge completed. Merged customer: ',
            COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(merge_request.before_snapshot, '$[1].lcompany')), ''), 'Unnamed customer'),
            '. Surviving customer: ',
            merge_request.final_company_name, '. Reason: ',
            merge_request.merge_reason
        ) AS body,
        merge_request.completed_at AS created_at,
        COALESCE(NULLIF(TRIM(CONCAT(COALESCE(approver.lfname, ''), ' ', COALESCE(approver.llname, ''))), ''), 'Master User') AS author_name,
        'Call Report (Customer Merge)' AS source_label,
        merge_request.id AS activity_id,
        2 AS activity_source_order
    FROM customer_merge_requests merge_request
    LEFT JOIN tblaccount approver ON approver.lid = merge_request.approved_by
    WHERE merge_request.main_id = :sales_report_merge_main_id
      AND merge_request.status = 'completed'
SQL;
        }
        /*
         * Aggregate each source into one row per customer-month before deriving
         * trailing metrics.  The previous query counted "later active months"
         * with a correlated subquery for every ledger/transaction row.  On a
         * busy database that turned one dashboard load into millions of index
         * lookups.  The row number below expresses the same last-12-active-
         * months rule in one set-based pass.
         */
        $sql = <<<SQL
WITH
ledger_monthly AS (
    SELECT
        lg.lcustomerid,
        lg.lmainid,
        DATE_FORMAT(lg.ldatetime, '%Y-%m') AS purchase_month,
        DATE(MIN(lg.ldatetime)) AS first_purchase_date_raw,
        DATE(MAX(lg.ldatetime)) AS last_purchase_date_raw,
        MAX(lg.ldatetime) AS last_purchase_at_raw,
        COUNT(DISTINCT lg.lrefno) AS purchase_count,
        COUNT(CASE WHEN lg.ldatetime >= :priority_from_date THEN lg.lid END) AS priority_transaction_count,
        COUNT(lg.lid) AS ledger_transaction_count,
        COUNT(CASE WHEN lg.ldatetime < :historical_before_date_count THEN lg.lid END) AS historical_transaction_count,
        SUM(CASE WHEN COALESCE(lg.ldebit, 0) > 0 THEN COALESCE(lg.ldebit, 0) ELSE 0 END) AS total_sales,
        SUM(CASE WHEN lg.ldatetime >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) AND COALESCE(lg.ldebit, 0) > 0 THEN COALESCE(lg.ldebit, 0) ELSE 0 END) AS priority_trailing_12_month_sales,
        MAX(CASE WHEN lg.ldatetime >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) AND COALESCE(lg.ldebit, 0) > 0 THEN 1 ELSE 0 END) AS priority_trailing_12_month_active,
        SUM(CASE WHEN DATE_FORMAT(lg.ldatetime, '%Y-%m') = :current_month AND COALESCE(lg.ldebit, 0) > 0 THEN COALESCE(lg.ldebit, 0) ELSE 0 END) AS current_month_sales,
        SUM(CASE WHEN DATE_FORMAT(lg.ldatetime, '%Y-%m') = :last_month AND COALESCE(lg.ldebit, 0) > 0 THEN COALESCE(lg.ldebit, 0) ELSE 0 END) AS last_month_sales,
        SUM(CASE WHEN lg.ldatetime >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH) AND COALESCE(lg.ldebit, 0) > 0 THEN COALESCE(lg.ldebit, 0) ELSE 0 END) AS recent_three_month_sales,
        SUM(CASE WHEN lg.ldatetime >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH) AND lg.ldatetime < DATE_SUB(CURDATE(), INTERVAL 3 MONTH) AND COALESCE(lg.ldebit, 0) > 0 THEN COALESCE(lg.ldebit, 0) ELSE 0 END) AS previous_three_month_sales,
        ROW_NUMBER() OVER (
            PARTITION BY lg.lmainid, lg.lcustomerid
            ORDER BY CASE WHEN SUM(CASE WHEN COALESCE(lg.ldebit, 0) > 0 THEN COALESCE(lg.ldebit, 0) ELSE 0 END) > 0
                THEN MAX(DATE_FORMAT(lg.ldatetime, '%Y-%m')) END DESC
        ) AS active_month_rank
    FROM tblledger lg
    WHERE lg.lmainid = :ledger_main_id
      AND lg.ldatetime < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
      AND COALESCE(lg.lcustomerid, '') <> ''
      AND LOWER(TRIM(COALESCE(lg.ltype, ''))) = 'debit'
      -- Sales = invoice / order slip / delivery-receipt debits (delivery
      -- receipts are recorded as 'Order Slip' in the ledger). This matches the
      -- Sales Report total exactly; Freight Charges / Debit Memo / Adjustment
      -- are NOT sales and must stay excluded.
      AND LOWER(TRIM(COALESCE(lg.lref_name, ''))) IN ('invoice', 'order slip', 'order_slip')
    GROUP BY lg.lcustomerid, lg.lmainid, DATE_FORMAT(lg.ldatetime, '%Y-%m')
),
ledger_summary AS (
    SELECT
        lcustomerid, lmainid,
        MIN(first_purchase_date_raw) AS first_purchase_date_raw,
        MAX(last_purchase_date_raw) AS last_purchase_date_raw,
        MAX(last_purchase_at_raw) AS last_purchase_at_raw,
        SUM(purchase_count) AS purchase_count,
        SUM(priority_transaction_count) AS priority_transaction_count,
        SUM(ledger_transaction_count) AS ledger_transaction_count,
        SUM(historical_transaction_count) AS historical_transaction_count,
        COUNT(*) AS active_purchase_month_count,
        SUM(total_sales) AS total_sales,
        SUM(priority_trailing_12_month_sales) AS priority_trailing_12_month_sales,
        SUM(priority_trailing_12_month_active) AS priority_trailing_12_month_month_count,
        SUM(CASE WHEN active_month_rank <= 12 AND total_sales > 0 THEN total_sales ELSE 0 END) AS recovery_trailing_12_month_sales,
        SUM(CASE WHEN active_month_rank <= 12 AND total_sales > 0 THEN 1 ELSE 0 END) AS recovery_trailing_12_month_month_count,
        MAX(YEAR(last_purchase_date_raw)) AS last_active_year,
        SUM(current_month_sales) AS current_month_sales,
        SUM(last_month_sales) AS last_month_sales,
        SUM(recent_three_month_sales) AS recent_three_month_sales,
        SUM(previous_three_month_sales) AS previous_three_month_sales
    FROM ledger_monthly
    GROUP BY lcustomerid, lmainid
),
txn_monthly AS (
    SELECT
        tr.lcustomerid,
        CAST(tr.lmain_id AS CHAR) AS lmainid,
        DATE_FORMAT(tr.ldate, '%Y-%m') AS purchase_month,
        DATE(MIN(tr.ldate)) AS first_purchase_date_raw,
        DATE(MAX(tr.ldate)) AS last_purchase_date_raw,
        MAX(tr.ldate) AS last_purchase_at_raw,
        COUNT(tr.lid) AS purchase_count,
        COUNT(CASE WHEN tr.ldate >= :txn_priority_from_date THEN tr.lid END) AS priority_transaction_count,
        COUNT(CASE WHEN tr.ldate < :txn_historical_before_date THEN tr.lid END) AS historical_transaction_count,
        SUM(COALESCE(NULLIF(tr.lamount, 0), 0)) AS total_sales,
        SUM(CASE WHEN COALESCE(NULLIF(tr.lamount, 0), 0) > 0 THEN COALESCE(NULLIF(tr.lamount, 0), 0) ELSE 0 END) AS positive_sales,
        SUM(CASE WHEN tr.ldate >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) THEN COALESCE(NULLIF(tr.lamount, 0), 0) ELSE 0 END) AS priority_trailing_12_month_sales,
        MAX(CASE WHEN tr.ldate >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) AND COALESCE(NULLIF(tr.lamount, 0), 0) > 0 THEN 1 ELSE 0 END) AS priority_trailing_12_month_active,
        SUM(CASE WHEN DATE_FORMAT(tr.ldate, '%Y-%m') = :txn_current_month THEN COALESCE(NULLIF(tr.lamount, 0), 0) ELSE 0 END) AS current_month_sales,
        SUM(CASE WHEN DATE_FORMAT(tr.ldate, '%Y-%m') = :txn_last_month THEN COALESCE(NULLIF(tr.lamount, 0), 0) ELSE 0 END) AS last_month_sales,
        SUM(CASE WHEN tr.ldate >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH) THEN COALESCE(NULLIF(tr.lamount, 0), 0) ELSE 0 END) AS recent_three_month_sales,
        SUM(CASE WHEN tr.ldate >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH) AND tr.ldate < DATE_SUB(CURDATE(), INTERVAL 3 MONTH) THEN COALESCE(NULLIF(tr.lamount, 0), 0) ELSE 0 END) AS previous_three_month_sales,
        ROW_NUMBER() OVER (
            PARTITION BY tr.lmain_id, tr.lcustomerid
            ORDER BY CASE WHEN SUM(CASE WHEN COALESCE(NULLIF(tr.lamount, 0), 0) > 0 THEN COALESCE(NULLIF(tr.lamount, 0), 0) ELSE 0 END) > 0
                THEN MAX(DATE_FORMAT(tr.ldate, '%Y-%m')) END DESC
        ) AS active_month_rank
    FROM tbltransaction tr
    WHERE tr.lmain_id = :txn_main_id
      AND tr.ldate < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
      AND COALESCE(tr.lcancel, 0) = 0
      AND COALESCE(tr.lsubmitstat, '') IN ('Approved', 'Posted', 'Submitted')
      -- A linked sales order is already represented by its posted invoice or
      -- delivery receipt in tblledger.  Only standalone sales orders belong
      -- here; otherwise every linked sale is counted a second time.
      AND COALESCE(tr.invoice_refno, '') = ''
      AND COALESCE(tr.ldr_refno, '') = ''
      AND COALESCE(tr.lcustomerid, '') <> ''
    GROUP BY tr.lcustomerid, tr.lmain_id, DATE_FORMAT(tr.ldate, '%Y-%m')
),
txn_summary AS (
    SELECT
        lcustomerid, lmainid,
        MIN(first_purchase_date_raw) AS first_purchase_date_raw,
        MAX(last_purchase_date_raw) AS last_purchase_date_raw,
        MAX(last_purchase_at_raw) AS last_purchase_at_raw,
        SUM(purchase_count) AS purchase_count,
        SUM(priority_transaction_count) AS priority_transaction_count,
        SUM(purchase_count) AS transaction_count,
        SUM(historical_transaction_count) AS historical_transaction_count,
        COUNT(*) AS active_purchase_month_count,
        SUM(total_sales) AS total_sales,
        SUM(priority_trailing_12_month_sales) AS priority_trailing_12_month_sales,
        SUM(priority_trailing_12_month_active) AS priority_trailing_12_month_month_count,
        SUM(CASE WHEN active_month_rank <= 12 AND positive_sales > 0 THEN positive_sales ELSE 0 END) AS recovery_trailing_12_month_sales,
        SUM(CASE WHEN active_month_rank <= 12 AND positive_sales > 0 THEN 1 ELSE 0 END) AS recovery_trailing_12_month_month_count,
        MAX(YEAR(last_purchase_date_raw)) AS last_active_year,
        SUM(current_month_sales) AS current_month_sales,
        SUM(last_month_sales) AS last_month_sales,
        SUM(recent_three_month_sales) AS recent_three_month_sales,
        SUM(previous_three_month_sales) AS previous_three_month_sales
    FROM txn_monthly
    GROUP BY lcustomerid, lmainid
),
SQL;
        // Current-month sales use the exact same posted-document definition as
        // Sales Report. This intentionally excludes standalone sales orders.
        $sql .= "\n" . PostedSalesDocumentSql::currentMonthCustomerSalesCtes() . ",\n";
        $sql .= PostedSalesDocumentSql::lastMonthCustomerSalesCte() . ",\n";
        $sql .= <<<SQL
customer_universe AS (
    SELECT
        p.lmain_id, p.lsessionid, p.lcompany, p.lpatient_code, p.lprovince, p.lcity,
        p.lmobile, p.lphone, p.lsales_person, p.ldate_assigned, p.lsales_team,
        p.lprofile_type, p.lverification, p.lstatus, p.ldebt_type, p.ldatetime,
p.lprice_group, p.ldeleted, p.lrefer_by, p.lencoded_by, p.ldatereg, p.lterms, 0 AS posted_sales_customer_missing
    FROM tblpatient p
    WHERE p.lmain_id = :customer_universe_main_id
      AND COALESCE(p.ldeleted, 0) = 0

    UNION ALL

    SELECT
        :customer_universe_orphan_main_id AS lmain_id,
        sales.customer_id AS lsessionid,
        COALESCE(sales.customer_name, 'Unnamed posted-sales customer') AS lcompany,
        '' AS lpatient_code, '' AS lprovince, '' AS lcity, '' AS lmobile,
        '' AS lphone, '' AS lsales_person, NULL AS ldate_assigned,
        0 AS lsales_team, '' AS lprofile_type, '' AS lverification, 1 AS lstatus,
        'Good' AS ldebt_type, '' AS ldatetime, '' AS lprice_group, 0 AS ldeleted,
'' AS lrefer_by, 0 AS lencoded_by, NULL AS ldatereg, '' AS lterms,
        1 AS posted_sales_customer_missing
    FROM sales_report_current_month sales
    LEFT JOIN tblpatient live_customer
        ON live_customer.lmain_id = :customer_universe_live_main_id
        AND live_customer.lsessionid = sales.customer_id
        AND COALESCE(live_customer.ldeleted, 0) = 0
    WHERE live_customer.lsessionid IS NULL
),
sales_report_activity AS (
    SELECT
        t.main_id,
        t.contact_id,
        t.report_body AS body,
        t.created_at,
        NULLIF(TRIM(t.agent_name), '') AS author_name,
        CASE
            WHEN NULLIF(TRIM(t.outcome), '') IS NULL THEN 'Call Report'
            ELSE CONCAT('Call Report (', TRIM(t.outcome), ')')
        END AS source_label,
        t.id AS activity_id,
        0 AS activity_source_order
    FROM call_report_threads t
    WHERE t.main_id = :sales_report_thread_main_id
      AND t.report_deleted_at IS NULL
      AND TRIM(COALESCE(t.report_body, '')) <> ''

    UNION ALL

    SELECT
        t.main_id,
        t.contact_id,
        m.body,
        m.created_at,
        NULLIF(TRIM(m.sender_name), '') AS author_name,
        CASE
            WHEN m.sender_role = 'master' THEN 'Master Reply'
            ELSE 'Agent Reply'
        END AS source_label,
        m.id AS activity_id,
        1 AS activity_source_order
    FROM call_report_messages m
    INNER JOIN call_report_threads t ON t.id = m.thread_id
    WHERE t.main_id = :sales_report_message_main_id
      AND t.report_deleted_at IS NULL
      AND m.deleted_at IS NULL
      AND TRIM(COALESCE(m.body, '')) <> ''
{$customerMergeSalesReportSql}
),
latest_sales_report AS (
    SELECT main_id, contact_id, body, created_at, author_name, source_label
    FROM (
        SELECT
            main_id,
            contact_id,
            body,
            created_at,
            author_name,
            source_label,
            ROW_NUMBER() OVER (
                PARTITION BY main_id, contact_id
                ORDER BY created_at DESC, activity_id DESC, activity_source_order DESC
            ) AS activity_rank
        FROM sales_report_activity
    ) ranked_sales_report_activity
    WHERE activity_rank = 1
),
priority_list_override_activity AS (
    SELECT
        t.main_id,
        t.contact_id,
        m.body,
        m.created_at,
        ROW_NUMBER() OVER (
            PARTITION BY t.main_id, t.contact_id
            ORDER BY m.created_at DESC, m.id DESC
        ) AS action_rank
    FROM call_report_messages m
    INNER JOIN call_report_threads t ON t.id = m.thread_id
    WHERE t.main_id = :override_message_main_id
      AND m.deleted_at IS NULL
      AND m.sender_role = 'master'
      AND (
          m.body LIKE 'Priority List Override: Enabled\nReason: %'
          OR m.body = 'Priority List Override: Removed'
      )
),
latest_priority_list_override AS (
    SELECT
        main_id,
        contact_id,
        created_at AS override_created_at,
        CASE WHEN body LIKE 'Priority List Override: Enabled\nReason: %' THEN 1 ELSE 0 END AS is_overridden,
        CASE
            WHEN body LIKE 'Priority List Override: Enabled\nReason: %'
            THEN TRIM(SUBSTRING_INDEX(body, '\nReason: ', -1))
            ELSE ''
        END AS override_reason
    FROM priority_list_override_activity
    WHERE action_rank = 1
)
SELECT
    p.lsessionid AS id,
    COALESCE(priority_override.is_overridden, 0) AS is_overridden,
    priority_override.override_created_at,
    COALESCE(priority_override.override_reason, '') AS override_reason,
    EXISTS (SELECT 1 FROM daily_call_do_not_contact_flags dnc WHERE dnc.main_id = p.lmain_id AND dnc.contact_id = p.lsessionid) AS do_not_contact,
    COALESCE((SELECT dnc.reason FROM daily_call_do_not_contact_flags dnc WHERE dnc.main_id = p.lmain_id AND dnc.contact_id = p.lsessionid LIMIT 1), '') AS do_not_contact_reason,
    COALESCE((SELECT s.lis_starred FROM tblpatient_stars s WHERE s.lmain_id = p.lmain_id AND s.lsessionid = p.lsessionid), 0) AS is_starred,
    COALESCE(NULLIF(TRIM(p.lcompany), ''), 'Unnamed Shop') AS shop_name,
    COALESCE((
        SELECT old_customer.loldname
        FROM tlbCustomer_Details old_customer
        WHERE old_customer.lsessionid = p.lsessionid
          AND COALESCE(TRIM(old_customer.loldname), '') <> ''
        ORDER BY old_customer.ldate DESC, old_customer.lid DESC
        LIMIT 1
    ), '') AS past_name,
    COALESCE(p.lprovince, '') AS province,
    COALESCE(p.lcity, '') AS city,
CASE
        WHEN TRIM(COALESCE(p.lrefer_by, '')) <> '' THEN p.lrefer_by
        WHEN YEAR(COALESCE(
            STR_TO_DATE(NULLIF(NULLIF(TRIM(COALESCE(p.ldatereg, '')), ''), '0000-00-00'), '%Y-%m-%d'),
            STR_TO_DATE(NULLIF(NULLIF(TRIM(SUBSTRING(COALESCE(p.ldatetime, ''), 1, 10)), ''), '0000-00-00'), '%Y-%m-%d')
        )) >= 2025 THEN 'TND'
        ELSE 'QBP'
    END AS prospect_source,
    NULLIF(TRIM(CONCAT(COALESCE(encoder.lfname, ''), ' ', COALESCE(encoder.llname, ''))), '') AS prospect_created_by,
    COALESCE(p.lencoded_by, 0) AS prospect_creator_id,
    COALESCE(
        NULLIF(TRIM(p.lmobile), ''),
        NULLIF(TRIM(p.lphone), ''),
        NULLIF(TRIM(cp_first.lc_mobile), ''),
        NULLIF(TRIM(cp_first.lc_phone), ''),
        ''
    ) AS contact_number,
    NULLIF(TRIM(CONCAT_WS(' ', cp_first.lfname, cp_first.lmname, cp_first.llname)), '') AS contact_person_name,
    COALESCE((
        SELECT GROUP_CONCAT(DISTINCT NULLIF(TRIM(CONCAT_WS(' ', cp.lfname, cp.lmname, cp.llname)), '') SEPARATOR ' | ')
        FROM tblcontact_person cp
        WHERE cp.lrefno = p.lsessionid
    ), '') AS contact_person_names,
    CONCAT_WS('|',
        NULLIF(TRIM(p.lmobile), ''),
        NULLIF(TRIM(p.lphone), ''),
        (SELECT GROUP_CONCAT(DISTINCT CONCAT_WS('|', NULLIF(TRIM(cp.lc_mobile), ''), NULLIF(TRIM(cp.lc_phone), '')) SEPARATOR '|')
         FROM tblcontact_person cp
         WHERE cp.lrefno = p.lsessionid)
    ) AS contact_numbers,
    TRIM(CONCAT(COALESCE(a.lfname, ''), ' ', COALESCE(a.llname, ''))) AS assigned_to,
    p.ldate_assigned AS assigned_date_raw,
    CAST(COALESCE(p.lsales_person, '') AS CHAR) AS assigned_agent_id,
    CAST(COALESCE(p.lsales_team, 0) AS CHAR) AS assigned_team_id,
    COALESCE(team.lteamname, '') AS assigned_team,
    COALESCE(p.lprofile_type, '') AS profile_type,
    COALESCE(p.lverification, '') AS verification,
    COALESCE(p.lstatus, 1) AS customer_status,
    COALESCE(p.ldebt_type, 'Good') AS debt_type,
    COALESCE(p.posted_sales_customer_missing, 0) AS posted_sales_customer_missing,
    COALESCE(NULLIF(TRIM(CONCAT(COALESCE(verifier.lfname, ''), ' ', COALESCE(verifier.llname, ''))), ''), '') AS verified_by,
    CASE WHEN verification_audit.lid IS NULL THEN 0 ELSE 1 END AS verified_in_system,
    COALESCE(p.ldatetime, '') AS created_at,
    COALESCE(duplicate_req.lexisting_prospect_id, 0) AS duplicate_existing_prospect_id,
    COALESCE(duplicate_req.existing_company, '') AS duplicate_existing_company,
    COALESCE(duplicate_req.existing_contact_person, '') AS duplicate_existing_contact_person,
    COALESCE(duplicate_req.existing_phone, '') AS duplicate_existing_phone,
    COALESCE(duplicate_req.lmatching_fields, '[]') AS duplicate_matching_fields,
    COALESCE(duplicate_req.duplicate_status, '') AS duplicate_status,
    COALESCE(latest_sales_report.body, '') AS latest_sales_report_message,
    COALESCE(latest_sales_report.author_name, '') AS latest_sales_report_author,
    COALESCE(latest_sales_report.source_label, '') AS latest_sales_report_source,
    latest_sales_report.created_at AS latest_sales_report_at,
    COALESCE(p.lprice_group, '') AS price_group,
    COALESCE(p.lterms, '') AS terms,
    CASE
        WHEN ledger_summary.first_purchase_date_raw IS NULL AND txn_summary.first_purchase_date_raw IS NULL THEN sales_report_current_month.first_sale_date
        WHEN ledger_summary.first_purchase_date_raw IS NULL THEN txn_summary.first_purchase_date_raw
        WHEN txn_summary.first_purchase_date_raw IS NULL THEN ledger_summary.first_purchase_date_raw
        WHEN ledger_summary.first_purchase_date_raw <= txn_summary.first_purchase_date_raw THEN ledger_summary.first_purchase_date_raw
        ELSE txn_summary.first_purchase_date_raw
    END AS first_purchase_date_raw,
    CASE
        WHEN ledger_summary.last_purchase_date_raw IS NULL AND txn_summary.last_purchase_date_raw IS NULL THEN sales_report_current_month.last_sale_date
        WHEN ledger_summary.last_purchase_date_raw IS NULL THEN txn_summary.last_purchase_date_raw
        WHEN txn_summary.last_purchase_date_raw IS NULL THEN ledger_summary.last_purchase_date_raw
        WHEN ledger_summary.last_purchase_date_raw >= txn_summary.last_purchase_date_raw THEN ledger_summary.last_purchase_date_raw
        ELSE txn_summary.last_purchase_date_raw
    END AS last_purchase_date_raw,
    CASE
        WHEN ledger_summary.last_purchase_at_raw IS NULL AND txn_summary.last_purchase_at_raw IS NULL THEN sales_report_current_month.last_sale_at
        WHEN ledger_summary.last_purchase_at_raw IS NULL THEN txn_summary.last_purchase_at_raw
        WHEN txn_summary.last_purchase_at_raw IS NULL THEN ledger_summary.last_purchase_at_raw
        WHEN ledger_summary.last_purchase_at_raw >= txn_summary.last_purchase_at_raw THEN ledger_summary.last_purchase_at_raw
        ELSE txn_summary.last_purchase_at_raw
    END AS last_purchase_at_raw,
    COALESCE(ledger_summary.purchase_count, 0) + COALESCE(txn_summary.purchase_count, 0) + CASE WHEN COALESCE(ledger_summary.purchase_count, 0) + COALESCE(txn_summary.purchase_count, 0) = 0 THEN COALESCE(sales_report_current_month.document_count, 0) ELSE 0 END AS purchase_count,
    CASE
        WHEN COALESCE(sales_report_current_month.document_count, 0) > 0 THEN GREATEST(
            1,
            COALESCE(ledger_summary.priority_transaction_count, 0) + COALESCE(txn_summary.priority_transaction_count, 0)
        )
        ELSE COALESCE(ledger_summary.priority_transaction_count, 0) + COALESCE(txn_summary.priority_transaction_count, 0)
    END AS priority_transaction_count,
    COALESCE(ledger_summary.ledger_transaction_count, 0) + COALESCE(txn_summary.transaction_count, 0) + CASE WHEN COALESCE(ledger_summary.ledger_transaction_count, 0) + COALESCE(txn_summary.transaction_count, 0) = 0 THEN COALESCE(sales_report_current_month.document_count, 0) ELSE 0 END AS ledger_transaction_count,
    COALESCE(ledger_summary.historical_transaction_count, 0) + COALESCE(txn_summary.historical_transaction_count, 0) AS historical_transaction_count,
    GREATEST(
        COALESCE(ledger_summary.active_purchase_month_count, 0),
        COALESCE(txn_summary.active_purchase_month_count, 0)
    ) AS active_purchase_month_count,
    COALESCE(ledger_summary.total_sales, 0) + COALESCE(txn_summary.total_sales, 0) + CASE WHEN COALESCE(ledger_summary.total_sales, 0) + COALESCE(txn_summary.total_sales, 0) = 0 THEN COALESCE(sales_report_current_month.current_month_sales, 0) ELSE 0 END AS total_sales,
    COALESCE(ledger_summary.priority_trailing_12_month_sales, 0) + COALESCE(txn_summary.priority_trailing_12_month_sales, 0) + CASE WHEN COALESCE(ledger_summary.priority_trailing_12_month_sales, 0) + COALESCE(txn_summary.priority_trailing_12_month_sales, 0) = 0 THEN COALESCE(sales_report_current_month.current_month_sales, 0) ELSE 0 END AS priority_trailing_12_month_sales,
    GREATEST(
        COALESCE(ledger_summary.priority_trailing_12_month_month_count, 0),
        COALESCE(txn_summary.priority_trailing_12_month_month_count, 0),
        CASE WHEN COALESCE(sales_report_current_month.current_month_sales, 0) > 0 THEN 1 ELSE 0 END
    ) AS priority_trailing_12_month_month_count,
    CASE
        WHEN COALESCE(ledger_summary.recovery_trailing_12_month_sales, 0) > 0 THEN ledger_summary.recovery_trailing_12_month_sales
        ELSE COALESCE(txn_summary.recovery_trailing_12_month_sales, 0)
    END AS recovery_trailing_12_month_sales,
    CASE
        WHEN COALESCE(ledger_summary.recovery_trailing_12_month_month_count, 0) > 0 THEN ledger_summary.recovery_trailing_12_month_month_count
        ELSE COALESCE(txn_summary.recovery_trailing_12_month_month_count, 0)
    END AS recovery_trailing_12_month_month_count,
    COALESCE(ledger_summary.last_active_year, txn_summary.last_active_year) AS last_active_year,
    -- Current-month sales come SOLELY from the Sales Report definition
    -- (posted invoices + delivery receipts via PostedSalesDocumentSql), the
    -- same source as the dashboard "Current Month Sales (Sales Report)"
    -- headline. This keeps every current-month sales figure reconciled with
    -- the Sales Report and excludes unconverted sales orders that only exist
    -- as ledger "Order Slip" debits.
    COALESCE(sales_report_current_month.current_month_sales, 0) AS current_month_sales,
    COALESCE(sales_report_current_month.current_month_vip_spend, 0) AS current_month_vip_spend,
    COALESCE(sales_report_last_month.last_month_sales, 0) AS last_month_sales,
    COALESCE(ledger_summary.recent_three_month_sales, 0) + COALESCE(txn_summary.recent_three_month_sales, 0) AS recent_three_month_sales,
    COALESCE(ledger_summary.previous_three_month_sales, 0) + COALESCE(txn_summary.previous_three_month_sales, 0) AS previous_three_month_sales,
    DATEDIFF(
        CURDATE(),
        CASE
            WHEN ledger_summary.last_purchase_date_raw IS NULL AND txn_summary.last_purchase_date_raw IS NULL THEN sales_report_current_month.last_sale_date
            WHEN ledger_summary.last_purchase_date_raw IS NULL THEN txn_summary.last_purchase_date_raw
            WHEN txn_summary.last_purchase_date_raw IS NULL THEN ledger_summary.last_purchase_date_raw
            WHEN ledger_summary.last_purchase_date_raw >= txn_summary.last_purchase_date_raw THEN ledger_summary.last_purchase_date_raw
            ELSE txn_summary.last_purchase_date_raw
        END
    ) AS days_since_last_purchase,
    TIMESTAMPDIFF(
        MONTH,
        CASE
            WHEN ledger_summary.last_purchase_date_raw IS NULL AND txn_summary.last_purchase_date_raw IS NULL THEN sales_report_current_month.last_sale_date
            WHEN ledger_summary.last_purchase_date_raw IS NULL THEN txn_summary.last_purchase_date_raw
            WHEN txn_summary.last_purchase_date_raw IS NULL THEN ledger_summary.last_purchase_date_raw
            WHEN ledger_summary.last_purchase_date_raw >= txn_summary.last_purchase_date_raw THEN ledger_summary.last_purchase_date_raw
            ELSE txn_summary.last_purchase_date_raw
        END,
        CURDATE()
    ) AS months_since_last_purchase
FROM customer_universe p
LEFT JOIN tblaccount a
    ON a.lid = p.lsales_person AND COALESCE(a.lstatus, 0) = 1
LEFT JOIN tblaccount encoder
    ON encoder.lid = p.lencoded_by
LEFT JOIN tblteamstaff team
    ON team.lid = p.lsales_team AND team.lmain_id = p.lmain_id
LEFT JOIN (
    SELECT cp.lrefno, cp.lfname, cp.lmname, cp.llname, cp.lc_mobile, cp.lc_phone
    FROM tblcontact_person cp
    INNER JOIN (
        SELECT lrefno, MIN(lid) AS min_lid FROM tblcontact_person GROUP BY lrefno
    ) cp_min ON cp_min.lrefno = cp.lrefno AND cp_min.min_lid = cp.lid
) cp_first ON cp_first.lrefno = p.lsessionid
LEFT JOIN (
    SELECT 
        lnew_prospect_id,
        lexisting_prospect_id,
        lcompany_name AS existing_company,
        lcontact_person AS existing_contact_person,
        lphone AS existing_phone,
        lmatching_fields,
        lstatus AS duplicate_status
    FROM tblpatient_duplicate_request
    WHERE lstatus = 'pending'
) duplicate_req ON duplicate_req.lnew_prospect_id = p.lsessionid
LEFT JOIN latest_priority_list_override priority_override
    ON priority_override.main_id = p.lmain_id AND priority_override.contact_id = p.lsessionid
/* Replaced by the set-based ledger_summary CTE above.
LEFT JOIN (
    SELECT
        lg.lcustomerid,
        lg.lmainid,
        DATE(MIN(lg.ldatetime)) AS first_purchase_date_raw,
        DATE(MAX(lg.ldatetime)) AS last_purchase_date_raw,
        COUNT(DISTINCT lg.lrefno) AS purchase_count,
        COUNT(CASE WHEN lg.ldatetime >= :priority_from_date THEN lg.lid END) AS priority_transaction_count,
        COUNT(lg.lid) AS ledger_transaction_count,
        COUNT(CASE WHEN lg.ldatetime < :historical_before_date_count THEN lg.lid END) AS historical_transaction_count,
        COUNT(DISTINCT DATE_FORMAT(lg.ldatetime, '%Y-%m')) AS active_purchase_month_count,
        SUM(CASE WHEN COALESCE(lg.ldebit, 0) > 0 THEN COALESCE(lg.ldebit, 0) ELSE 0 END) AS total_sales,
        SUM(CASE WHEN lg.ldatetime >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) AND COALESCE(lg.ldebit, 0) > 0 THEN COALESCE(lg.ldebit, 0) ELSE 0 END) AS priority_trailing_12_month_sales,
        COUNT(DISTINCT CASE WHEN lg.ldatetime >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) AND COALESCE(lg.ldebit, 0) > 0 THEN DATE_FORMAT(lg.ldatetime, '%Y-%m') END) AS priority_trailing_12_month_month_count,
        SUM(CASE
            WHEN COALESCE(lg.ldebit, 0) > 0
              AND (
                  SELECT COUNT(DISTINCT DATE_FORMAT(later_ledger.ldatetime, '%Y-%m'))
                  FROM tblledger later_ledger
                  WHERE later_ledger.lmainid = lg.lmainid
                    AND later_ledger.lcustomerid = lg.lcustomerid
                    AND later_ledger.ldatetime < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
                    AND LOWER(TRIM(COALESCE(later_ledger.ltype, ''))) = 'debit'
                    AND LOWER(TRIM(COALESCE(later_ledger.lref_name, ''))) IN ('invoice', 'order slip', 'order_slip')
                    AND COALESCE(later_ledger.ldebit, 0) > 0
                    AND DATE_FORMAT(later_ledger.ldatetime, '%Y-%m') > DATE_FORMAT(lg.ldatetime, '%Y-%m')
              ) < 12
            THEN COALESCE(lg.ldebit, 0)
            ELSE 0
        END) AS recovery_trailing_12_month_sales,
        COUNT(DISTINCT CASE
            WHEN COALESCE(lg.ldebit, 0) > 0
              AND (
                  SELECT COUNT(DISTINCT DATE_FORMAT(later_ledger.ldatetime, '%Y-%m'))
                  FROM tblledger later_ledger
                  WHERE later_ledger.lmainid = lg.lmainid
                    AND later_ledger.lcustomerid = lg.lcustomerid
                    AND later_ledger.ldatetime < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
                    AND LOWER(TRIM(COALESCE(later_ledger.ltype, ''))) = 'debit'
                    AND LOWER(TRIM(COALESCE(later_ledger.lref_name, ''))) IN ('invoice', 'order slip', 'order_slip')
                    AND COALESCE(later_ledger.ldebit, 0) > 0
                    AND DATE_FORMAT(later_ledger.ldatetime, '%Y-%m') > DATE_FORMAT(lg.ldatetime, '%Y-%m')
              ) < 12
            THEN DATE_FORMAT(lg.ldatetime, '%Y-%m')
        END) AS recovery_trailing_12_month_month_count,
        ly.last_active_year,
        SUM(CASE WHEN DATE_FORMAT(lg.ldatetime, '%Y-%m') = :current_month AND COALESCE(lg.ldebit, 0) > 0 THEN COALESCE(lg.ldebit, 0) ELSE 0 END) AS current_month_sales,
        SUM(CASE WHEN DATE_FORMAT(lg.ldatetime, '%Y-%m') = :last_month AND COALESCE(lg.ldebit, 0) > 0 THEN COALESCE(lg.ldebit, 0) ELSE 0 END) AS last_month_sales,
        SUM(CASE WHEN lg.ldatetime >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH) AND COALESCE(lg.ldebit, 0) > 0 THEN COALESCE(lg.ldebit, 0) ELSE 0 END) AS recent_three_month_sales,
        SUM(CASE WHEN lg.ldatetime >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH) AND lg.ldatetime < DATE_SUB(CURDATE(), INTERVAL 3 MONTH) AND COALESCE(lg.ldebit, 0) > 0 THEN COALESCE(lg.ldebit, 0) ELSE 0 END) AS previous_three_month_sales,
        DATEDIFF(CURDATE(), DATE(MAX(lg.ldatetime))) AS days_since_last_purchase,
        TIMESTAMPDIFF(MONTH, DATE(MAX(lg.ldatetime)), CURDATE()) AS months_since_last_purchase
    FROM tblledger lg
        LEFT JOIN (
            SELECT
                latest_active.lcustomerid,
                latest_active.lmainid,
                MAX(YEAR(latest_active.ldatetime)) AS last_active_year,
                MAX(latest_active.ldatetime) AS last_active_purchase_at
            FROM tblledger latest_active
            WHERE latest_active.lmainid = :latest_active_main_id
              AND latest_active.ldatetime < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
              AND COALESCE(latest_active.ldebit, 0) > 0
              AND COALESCE(latest_active.lcustomerid, '') <> ''
            GROUP BY latest_active.lcustomerid, latest_active.lmainid
        ) ly ON ly.lcustomerid = lg.lcustomerid
        AND ly.lmainid = lg.lmainid
    WHERE lg.lmainid = :ledger_main_id
      AND lg.ldatetime < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
      AND COALESCE(lg.lcustomerid, '') <> ''
      AND LOWER(TRIM(COALESCE(lg.ltype, ''))) = 'debit'
      AND LOWER(TRIM(COALESCE(lg.lref_name, ''))) IN ('invoice', 'order slip', 'order_slip')
    GROUP BY lg.lcustomerid, lg.lmainid, ly.last_active_year, ly.last_active_purchase_at
*/
LEFT JOIN ledger_summary ON ledger_summary.lcustomerid = p.lsessionid
    AND ledger_summary.lmainid = CAST(p.lmain_id AS CHAR)
/* Replaced by the set-based txn_summary CTE above.
LEFT JOIN (
    SELECT
        tr.lcustomerid,
        CAST(tr.lmain_id AS CHAR) AS lmainid,
        DATE(MIN(tr.ldate)) AS first_purchase_date_raw,
        DATE(MAX(tr.ldate)) AS last_purchase_date_raw,
        COUNT(tr.lid) AS purchase_count,
        COUNT(CASE WHEN tr.ldate >= :txn_priority_from_date THEN tr.lid END) AS priority_transaction_count,
        COUNT(tr.lid) AS transaction_count,
        COUNT(CASE WHEN tr.ldate < :txn_historical_before_date THEN tr.lid END) AS historical_transaction_count,
        COUNT(DISTINCT DATE_FORMAT(tr.ldate, '%Y-%m')) AS active_purchase_month_count,
        SUM(COALESCE(NULLIF(tr.lamount, 0), 0)) AS total_sales,
        SUM(CASE WHEN tr.ldate >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) THEN COALESCE(NULLIF(tr.lamount, 0), 0) ELSE 0 END) AS priority_trailing_12_month_sales,
        COUNT(DISTINCT CASE WHEN tr.ldate >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH) AND COALESCE(NULLIF(tr.lamount, 0), 0) > 0 THEN DATE_FORMAT(tr.ldate, '%Y-%m') END) AS priority_trailing_12_month_month_count,
        SUM(CASE
            WHEN COALESCE(NULLIF(tr.lamount, 0), 0) > 0
              AND (
                  SELECT COUNT(DISTINCT DATE_FORMAT(later_txn.ldate, '%Y-%m'))
                  FROM tbltransaction later_txn
                  WHERE later_txn.lmain_id = tr.lmain_id
                    AND later_txn.lcustomerid = tr.lcustomerid
                    AND later_txn.ldate < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
                    AND COALESCE(later_txn.lcancel, 0) = 0
                    AND COALESCE(later_txn.lsubmitstat, '') IN ('Approved', 'Posted', 'Submitted')
                    AND COALESCE(NULLIF(later_txn.lamount, 0), 0) > 0
                    AND DATE_FORMAT(later_txn.ldate, '%Y-%m') > DATE_FORMAT(tr.ldate, '%Y-%m')
              ) < 12
            THEN COALESCE(NULLIF(tr.lamount, 0), 0)
            ELSE 0
        END) AS recovery_trailing_12_month_sales,
        COUNT(DISTINCT CASE
            WHEN COALESCE(NULLIF(tr.lamount, 0), 0) > 0
              AND (
                  SELECT COUNT(DISTINCT DATE_FORMAT(later_txn.ldate, '%Y-%m'))
                  FROM tbltransaction later_txn
                  WHERE later_txn.lmain_id = tr.lmain_id
                    AND later_txn.lcustomerid = tr.lcustomerid
                    AND later_txn.ldate < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
                    AND COALESCE(later_txn.lcancel, 0) = 0
                    AND COALESCE(later_txn.lsubmitstat, '') IN ('Approved', 'Posted', 'Submitted')
                    AND COALESCE(NULLIF(later_txn.lamount, 0), 0) > 0
                    AND DATE_FORMAT(later_txn.ldate, '%Y-%m') > DATE_FORMAT(tr.ldate, '%Y-%m')
              ) < 12
            THEN DATE_FORMAT(tr.ldate, '%Y-%m')
        END) AS recovery_trailing_12_month_month_count,
        ty.last_active_year,
        SUM(CASE WHEN DATE_FORMAT(tr.ldate, '%Y-%m') = :txn_current_month THEN COALESCE(NULLIF(tr.lamount, 0), 0) ELSE 0 END) AS current_month_sales,
        SUM(CASE WHEN DATE_FORMAT(tr.ldate, '%Y-%m') = :txn_last_month THEN COALESCE(NULLIF(tr.lamount, 0), 0) ELSE 0 END) AS last_month_sales,
        SUM(CASE WHEN tr.ldate >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH) THEN COALESCE(NULLIF(tr.lamount, 0), 0) ELSE 0 END) AS recent_three_month_sales,
        SUM(CASE WHEN tr.ldate >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH) AND tr.ldate < DATE_SUB(CURDATE(), INTERVAL 3 MONTH) THEN COALESCE(NULLIF(tr.lamount, 0), 0) ELSE 0 END) AS previous_three_month_sales
    FROM tbltransaction tr
        LEFT JOIN (
            SELECT
                latest_txn.lcustomerid,
                latest_txn.lmain_id,
                MAX(YEAR(latest_txn.ldate)) AS last_active_year,
                MAX(latest_txn.ldate) AS last_active_purchase_at
            FROM tbltransaction latest_txn
            WHERE latest_txn.lmain_id = :txn_latest_active_main_id
              AND latest_txn.ldate < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
              AND COALESCE(latest_txn.lcancel, 0) = 0
              AND COALESCE(latest_txn.lsubmitstat, '') IN ('Approved', 'Posted', 'Submitted')
              AND COALESCE(NULLIF(latest_txn.lamount, 0), 0) > 0
              AND COALESCE(latest_txn.lcustomerid, '') <> ''
            GROUP BY latest_txn.lcustomerid, latest_txn.lmain_id
        ) ty ON ty.lcustomerid = tr.lcustomerid
        AND ty.lmain_id = tr.lmain_id
    WHERE tr.lmain_id = :txn_main_id
      AND tr.ldate < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
      AND COALESCE(tr.lcancel, 0) = 0
      AND COALESCE(tr.lsubmitstat, '') IN ('Approved', 'Posted', 'Submitted')
      AND COALESCE(tr.lcustomerid, '') <> ''
    GROUP BY tr.lcustomerid, tr.lmain_id, ty.last_active_year, ty.last_active_purchase_at
*/
LEFT JOIN txn_summary ON txn_summary.lcustomerid = p.lsessionid
    AND txn_summary.lmainid = CAST(p.lmain_id AS CHAR)
LEFT JOIN sales_report_current_month
    ON sales_report_current_month.customer_id = p.lsessionid
LEFT JOIN sales_report_last_month
    ON sales_report_last_month.customer_id = p.lsessionid
LEFT JOIN latest_sales_report
    ON latest_sales_report.main_id = p.lmain_id
    AND latest_sales_report.contact_id = p.lsessionid
LEFT JOIN (
    SELECT audit.lid, audit.lmain_id, audit.lrefno, audit.luser_id
    FROM tblaudit_trail audit
    INNER JOIN (
        SELECT lmain_id, lrefno, MAX(lid) AS latest_id
        FROM tblaudit_trail
        WHERE lmain_id = :verification_main_id
          AND lpage = 'Daily Call Monitoring Dashboard'
          AND laction = 'Verify Prospect'
        GROUP BY lmain_id, lrefno
    ) latest_audit ON latest_audit.latest_id = audit.lid
        AND latest_audit.lmain_id = audit.lmain_id
        AND latest_audit.lrefno = audit.lrefno
    WHERE audit.lpage = 'Daily Call Monitoring Dashboard'
      AND audit.laction = 'Verify Prospect'
) verification_audit ON verification_audit.lmain_id = p.lmain_id
    AND verification_audit.lrefno = p.lsessionid
LEFT JOIN tblaccount verifier ON verifier.lid = verification_audit.luser_id
WHERE {$whereSql}
ORDER BY
    CASE
        WHEN ledger_summary.last_purchase_date_raw IS NULL AND txn_summary.last_purchase_date_raw IS NULL AND sales_report_current_month.last_sale_date IS NULL THEN 1
        ELSE 0
    END ASC,
    CASE
        WHEN ledger_summary.last_purchase_date_raw IS NULL AND txn_summary.last_purchase_date_raw IS NULL THEN sales_report_current_month.last_sale_date
        WHEN ledger_summary.last_purchase_date_raw IS NULL THEN txn_summary.last_purchase_date_raw
        WHEN txn_summary.last_purchase_date_raw IS NULL THEN ledger_summary.last_purchase_date_raw
        WHEN ledger_summary.last_purchase_date_raw >= txn_summary.last_purchase_date_raw THEN ledger_summary.last_purchase_date_raw
        ELSE txn_summary.last_purchase_date_raw
    END DESC,
    total_sales DESC,
    shop_name ASC
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        $items = array_map(function (array $row) use ($normalizedFromDate): array {
            $firstPurchaseDate = (string) ($row['first_purchase_date_raw'] ?? '');
            $rawDate = (string) ($row['last_purchase_date_raw'] ?? '');
            $daysSinceLastPurchase = max(0, (int) ($row['days_since_last_purchase'] ?? 0));
            $totalSales = (float) ($row['total_sales'] ?? 0);
            $priorityTrailingSales = (float) ($row['priority_trailing_12_month_sales'] ?? 0);
            $priorityTrailingMonthCount = max(0, (int) ($row['priority_trailing_12_month_month_count'] ?? 0));
            $recoveryTrailingSales = (float) ($row['recovery_trailing_12_month_sales'] ?? 0);
            $recoveryTrailingMonthCount = max(0, (int) ($row['recovery_trailing_12_month_month_count'] ?? 0));
            $purchaseCount = (int) ($row['purchase_count'] ?? 0);
            $priorityTransactionCount = (int) ($row['priority_transaction_count'] ?? 0);
            $ledgerTransactionCount = (int) ($row['ledger_transaction_count'] ?? 0);
            $historicalTransactionCount = (int) ($row['historical_transaction_count'] ?? 0);
            // A purchase after the override makes the customer Priority again.
            $lastPurchaseAt = (string) ($row['last_purchase_at_raw'] ?? '');
            $overrideCreatedAt = (string) ($row['override_created_at'] ?? '');
            $isOverridden = (bool) ($row['is_overridden'] ?? false)
                && !($lastPurchaseAt !== '' && $overrideCreatedAt !== '' && $lastPurchaseAt > $overrideCreatedAt);
            $hasPriorityPurchaseDate = $rawDate !== '' && $rawDate >= $normalizedFromDate;
            $listCategory = ($priorityTransactionCount > 0 || $hasPriorityPurchaseDate)
                ? 'priority'
                : ($ledgerTransactionCount > 0 ? 'recovery' : 'no_purchase');
            $isBlocked = ((int) ($row['customer_status'] ?? 1) === 4)
                || strtolower(trim((string) ($row['debt_type'] ?? 'Good'))) === 'bad';
            // Client formula:
            // Priority = avg monthly purchase over the last 12 months
            // Recovery / Blacklisted = avg monthly purchase over the last 12 active months
            // Verified prospect potential is applied in the UI as ₱5,000 each
            // Unverified prospect potential is 0
            $useRecoveryAverage = $listCategory === 'recovery' || $isBlocked;
            $averageMonthlySales = $useRecoveryAverage
                ? ($recoveryTrailingMonthCount > 0 ? $recoveryTrailingSales / $recoveryTrailingMonthCount : 0)
                : ($listCategory === 'priority' && $priorityTrailingMonthCount > 0
                    ? $priorityTrailingSales / $priorityTrailingMonthCount
                    : 0);
            $averageMonthlySalesMonthCount = $useRecoveryAverage
                ? $recoveryTrailingMonthCount
                : ($listCategory === 'priority' ? $priorityTrailingMonthCount : 0);
            $activePurchaseMonthCount = max(0, (int) ($row['active_purchase_month_count'] ?? 0));
            $recentThreeMonthSales = (float) ($row['recent_three_month_sales'] ?? 0);
            $previousThreeMonthSales = (float) ($row['previous_three_month_sales'] ?? 0);
            $salesTrendPercent = $previousThreeMonthSales > 0
                ? (($recentThreeMonthSales - $previousThreeMonthSales) / $previousThreeMonthSales) * 100
                : ($recentThreeMonthSales > 0 ? 100 : 0);
            return [
                'id' => (string) ($row['id'] ?? ''),
                'isOverridden' => $isOverridden,
                'is_overridden' => $isOverridden,
                'overrideReason' => $isOverridden ? $this->cleanDisplayText($row['override_reason'] ?? '', '') : '',
                'override_reason' => $isOverridden ? $this->cleanDisplayText($row['override_reason'] ?? '', '') : '',
                'shopName' => (string) ($row['shop_name'] ?? 'Unnamed Shop'),
                'isStarred' => (bool) ($row['is_starred'] ?? false),
                'is_starred' => (bool) ($row['is_starred'] ?? false),
                'doNotContact' => (bool) ($row['do_not_contact'] ?? false),
                'doNotContactReason' => $this->cleanDisplayText($row['do_not_contact_reason'] ?? '', ''),
                'pastName' => $this->cleanDisplayText($row['past_name'] ?? '', ''),
                'province' => $this->cleanDisplayText($row['province'] ?? '', '—'),
                'city' => $this->cleanDisplayText($row['city'] ?? '', '—'),
                'contactNumber' => $this->cleanDisplayText($row['contact_number'] ?? '', '—'),
                'contactPersonName' => $this->cleanDisplayText($row['contact_person_name'] ?? '', ''),
                'contactPersonNames' => $this->cleanDisplayText($row['contact_person_names'] ?? '', ''),
                'contactNumbers' => $this->cleanDisplayText($row['contact_numbers'] ?? '', ''),
                'assignedTo' => $this->cleanDisplayText($row['assigned_to'] ?? '', 'Unassigned'),
                'assigned_to' => $this->cleanDisplayText($row['assigned_to'] ?? '', 'Unassigned'),
                'assignedDate' => $this->formatDateText($row['assigned_date_raw'] ?? null),
                'assigned_date' => $this->formatDateText($row['assigned_date_raw'] ?? null),
                'assignedAgentId' => trim((string) ($row['assigned_agent_id'] ?? '')),
                'assigned_agent_id' => trim((string) ($row['assigned_agent_id'] ?? '')),
                'assignedTeamId' => trim((string) ($row['assigned_team_id'] ?? '')) === '0' ? '' : trim((string) ($row['assigned_team_id'] ?? '')),
                'assigned_team_id' => trim((string) ($row['assigned_team_id'] ?? '')) === '0' ? '' : trim((string) ($row['assigned_team_id'] ?? '')),
                'assignedTeam' => $this->cleanDisplayText($row['assigned_team'] ?? '', ''),
                'assigned_team' => $this->cleanDisplayText($row['assigned_team'] ?? '', ''),
                'assignedAgentTeam' => $this->cleanDisplayText($row['assigned_agent_team'] ?? '', ''),
                'assigned_agent_team' => $this->cleanDisplayText($row['assigned_agent_team'] ?? '', ''),
                'profileType' => (string) ($row['profile_type'] ?? ''),
                'profile_type' => (string) ($row['profile_type'] ?? ''),
                'verification' => (string) ($row['verification'] ?? ''),
                'customerStatus' => (int) ($row['customer_status'] ?? 1),
                'customer_status' => (int) ($row['customer_status'] ?? 1),
                'debtType' => (string) ($row['debt_type'] ?? 'Good'),
                'debt_type' => (string) ($row['debt_type'] ?? 'Good'),
                'dataIntegrityException' => (bool) ($row['posted_sales_customer_missing'] ?? false),
                'data_integrity_exception' => (bool) ($row['posted_sales_customer_missing'] ?? false),
                'dataIntegrityMessage' => (bool) ($row['posted_sales_customer_missing'] ?? false)
                    ? 'Missing active customer record'
                    : '',
                'data_integrity_message' => (bool) ($row['posted_sales_customer_missing'] ?? false)
                    ? 'Missing active customer record'
                    : '',
                'verifiedBy' => $this->cleanDisplayText($row['verified_by'] ?? '', ''),
                'verified_by' => $this->cleanDisplayText($row['verified_by'] ?? '', ''),
                'prospectSource' => $this->cleanDisplayText($row['prospect_source'] ?? '', ''),
                'prospect_source' => $this->cleanDisplayText($row['prospect_source'] ?? '', ''),
                'prospectCreatedBy' => $this->cleanDisplayText($row['prospect_created_by'] ?? '', ''),
                'prospect_created_by' => $this->cleanDisplayText($row['prospect_created_by'] ?? '', ''),
                'prospectCreatorId' => (string) ($row['prospect_creator_id'] ?? ''),
                'prospect_creator_id' => (string) ($row['prospect_creator_id'] ?? ''),
                'verifiedInSystem' => (bool) ($row['verified_in_system'] ?? false),
                'verified_in_system' => (bool) ($row['verified_in_system'] ?? false),
                'createdAt' => (string) ($row['created_at'] ?? ''),
                'created_at' => (string) ($row['created_at'] ?? ''),
                'latestSalesReportMessage' => $this->cleanDisplayText($row['latest_sales_report_message'] ?? '', ''),
                'latest_sales_report_message' => $this->cleanDisplayText($row['latest_sales_report_message'] ?? '', ''),
                'latestSalesReportAuthor' => $this->cleanDisplayText($row['latest_sales_report_author'] ?? '', ''),
                'latest_sales_report_author' => $this->cleanDisplayText($row['latest_sales_report_author'] ?? '', ''),
                'latestSalesReportSource' => $this->cleanDisplayText($row['latest_sales_report_source'] ?? '', ''),
                'latest_sales_report_source' => $this->cleanDisplayText($row['latest_sales_report_source'] ?? '', ''),
                'latestSalesReportAt' => (string) ($row['latest_sales_report_at'] ?? ''),
                'latest_sales_report_at' => (string) ($row['latest_sales_report_at'] ?? ''),
                'priceGroup' => (string) ($row['price_group'] ?? ''),
                'price_group' => (string) ($row['price_group'] ?? ''),
                'terms' => $this->cleanDisplayText($row['terms'] ?? '', ''),
                'firstPurchaseDate' => $this->formatDateText($firstPurchaseDate),
                'first_purchase_date_raw' => $firstPurchaseDate,
                'lastPurchaseDate' => $this->formatDateText($rawDate),
                'last_purchase_date_raw' => $rawDate,
                'purchaseCount' => $purchaseCount,
                'purchase_count' => $purchaseCount,
                'priorityTransactionCount' => $priorityTransactionCount,
                'priority_transaction_count' => $priorityTransactionCount,
                'ledgerTransactionCount' => $ledgerTransactionCount,
                'ledger_transaction_count' => $ledgerTransactionCount,
                'historicalTransactionCount' => $historicalTransactionCount,
                'historical_transaction_count' => $historicalTransactionCount,
                'listCategory' => $listCategory,
                'list_category' => $listCategory,
                'averageMonthlySalesMonthCount' => $averageMonthlySalesMonthCount,
                'average_monthly_sales_month_count' => $averageMonthlySalesMonthCount,
                'averageMonthlySalesYear' => $useRecoveryAverage ? (int) ($row['last_active_year'] ?? 0) : 0,
                'average_monthly_sales_year' => $useRecoveryAverage ? (int) ($row['last_active_year'] ?? 0) : 0,
                'totalSales' => $totalSales,
                'total_sales' => $totalSales,
                'currentMonthSales' => (float) ($row['current_month_sales'] ?? 0),
                'current_month_sales' => (float) ($row['current_month_sales'] ?? 0),
                'currentMonthVipSpend' => (float) ($row['current_month_vip_spend'] ?? 0),
                'current_month_vip_spend' => (float) ($row['current_month_vip_spend'] ?? 0),
                'lastMonthSales' => (float) ($row['last_month_sales'] ?? 0),
                'last_month_sales' => (float) ($row['last_month_sales'] ?? 0),
                'averageMonthlySales' => $averageMonthlySales,
                'average_monthly_sales' => $averageMonthlySales,
                'recentThreeMonthSales' => $recentThreeMonthSales,
                'recent_three_month_sales' => $recentThreeMonthSales,
                'previousThreeMonthSales' => $previousThreeMonthSales,
                'previous_three_month_sales' => $previousThreeMonthSales,
                'salesTrendPercent' => $salesTrendPercent,
                'sales_trend_percent' => $salesTrendPercent,
                'daysSinceLastPurchase' => $ledgerTransactionCount > 0 ? $daysSinceLastPurchase : 0,
                'days_since_last_purchase' => $ledgerTransactionCount > 0 ? $daysSinceLastPurchase : 0,
                'monthsSinceLastPurchase' => $ledgerTransactionCount > 0 ? max(0, (int) ($row['months_since_last_purchase'] ?? 0)) : 0,
                'months_since_last_purchase' => $ledgerTransactionCount > 0 ? max(0, (int) ($row['months_since_last_purchase'] ?? 0)) : 0,
                'purchaseAgeGroup' => $ledgerTransactionCount > 0
                    ? $this->purchaseAgeGroup($daysSinceLastPurchase)
                    : 'no_purchase',
                'purchase_age_group' => $ledgerTransactionCount > 0
                    ? $this->purchaseAgeGroup($daysSinceLastPurchase)
                    : 'no_purchase',
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));

        $pendingDuplicates = $this->getPendingDuplicateProspectRequests($mainId);

        return [
            'items' => $items,
            'pending_duplicate_prospects' => $pendingDuplicates,
            'meta' => [
                'from_date' => $this->normalizeDateOrDefault($fromDate, '2025-10-01'),
                'to_date' => date('Y-m-d'),
                'count' => count($items),
            ],
        ];
    }

    /**
     * Ledger balance (debit - credit) per customer, using the same read guard
     * as the Customer Database balance so both screens show the same amount.
     * Kept out of the master-list query because the guard adds ~1s; the
     * Daily Call list loads these in parallel. Scoped like the master list:
     * sales agents only receive their own / their team's customers.
     *
     * @return array<string, float>
     */
    public function getOutstandingBalances(int $mainId, ?int $viewerUserId = null): array
    {
        $ledgerGuard = AccountingReadGuard::ledger('l');
        $params = ['main_id' => (string) $mainId];
        $viewerScopeSql = '';
        $viewerAssignmentId = $this->resolveViewerAssignmentId($mainId, $viewerUserId);
        if ($viewerAssignmentId !== null) {
            $viewerScopeSql = "AND l.lcustomerid IN (
    SELECT p.lsessionid
    FROM tblpatient p
    WHERE p.lmain_id = :customer_main_id
      AND COALESCE(p.ldeleted, 0) = 0
      AND (
        CAST(COALESCE(p.lsales_person, 0) AS SIGNED) = :viewer_user_id
        OR (
            CAST(COALESCE(p.lsales_team, 0) AS SIGNED) > 0
            AND CAST(COALESCE(p.lsales_team, 0) AS SIGNED) = (
                SELECT CAST(COALESCE(lteam, 0) AS SIGNED) FROM tblaccount WHERE lid = :viewer_team_user_id LIMIT 1
            )
        )
      )
)";
            $params['customer_main_id'] = $mainId;
            $params['viewer_user_id'] = $viewerAssignmentId;
            $params['viewer_team_user_id'] = $viewerAssignmentId;
        }
        $sql = <<<SQL
SELECT l.lcustomerid AS customer_id,
       SUM(COALESCE(l.ldebit, 0)) - SUM(COALESCE(l.lcredit, 0)) AS balance
FROM tblledger l
WHERE l.lmainid = :main_id
  AND COALESCE(l.lcustomerid, '') <> ''
  {$viewerScopeSql}
  AND {$ledgerGuard}
GROUP BY l.lcustomerid
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        $balances = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $balances[(string) $row['customer_id']] = round((float) ($row['balance'] ?? 0), 2);
        }
        return $balances;
    }

    /** @return array<int, array<string, mixed>> */
    private function getPendingDuplicateProspectRequests(int $mainId): array
    {
        $sql = <<<'SQL'
            SELECT
                cr.id AS request_id,
                cr.contact_id,
                cr.submitted_at,
                cr.submitted_by,
                TRIM(CONCAT(COALESCE(a.lfname, ''), ' ', COALESCE(a.llname, ''))) AS submitted_by_name,
                JSON_UNQUOTE(JSON_EXTRACT(cr.payload, '$.company')) AS company,
                JSON_UNQUOTE(JSON_EXTRACT(cr.payload, '$.mobile')) AS mobile,
                JSON_UNQUOTE(JSON_EXTRACT(cr.payload, '$.phone')) AS phone,
                JSON_UNQUOTE(JSON_EXTRACT(cr.payload, '$.address')) AS address,
                JSON_UNQUOTE(JSON_EXTRACT(cr.payload, '$.refer_by')) AS refer_by,
                JSON_UNQUOTE(JSON_EXTRACT(cr.payload, '$.sales_person_id')) AS sales_person_id,
                JSON_UNQUOTE(JSON_EXTRACT(cr.payload, '$.duplicate_override_reason')) AS duplicate_override_reason,
                cr.payload AS payload_json
            FROM customer_requests cr
            LEFT JOIN tblaccount a ON a.lid = cr.submitted_by
            WHERE cr.main_id = :main_id
              AND cr.kind = 'duplicate_prospect'
              AND cr.status = 'pending'
            ORDER BY cr.submitted_at DESC
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['main_id' => $mainId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $customerRepository = new CustomerDatabaseRepository($this->db);
        $pending = [];
        foreach ($rows as $row) {
            $payload = json_decode((string) ($row['payload_json'] ?? ''), true);
            $payload = is_array($payload) ? $payload : [];
            $matches = $customerRepository->findSimilarCustomers($mainId, $payload);
            $conflicts = array_map(static fn (array $match): array => [
                'session_id' => (string) ($match['session_id'] ?? ''),
                'company' => (string) ($match['company'] ?? ''),
                'mobile' => (string) ($match['mobile'] ?? ''),
                'phone' => (string) ($match['phone'] ?? ''),
                'address' => (string) ($match['address'] ?? ''),
                'verification' => (string) ($match['verification'] ?? ''),
                'profile_type' => (string) ($match['profile_type'] ?? ''),
                'matched_fields' => array_values($match['matched_fields'] ?? []),
            ], $matches);
            $pending[] = [
                'request_id'               => (string) ($row['request_id'] ?? ''),
                'contact_id'               => (string) ($row['contact_id'] ?? ''),
                'submitted_at'             => (string) ($row['submitted_at'] ?? ''),
                'submitted_by'             => (int) ($row['submitted_by'] ?? 0),
                'submitted_by_name'        => trim((string) ($row['submitted_by_name'] ?? '')),
                'company'                  => (string) ($row['company'] ?? ''),
                'mobile'                   => (string) ($row['mobile'] ?? ''),
                'phone'                    => (string) ($row['phone'] ?? ''),
                'address'                  => (string) ($row['address'] ?? ''),
                'refer_by'                 => (string) ($row['refer_by'] ?? ''),
                'sales_person_id'          => (string) ($row['sales_person_id'] ?? ''),
                'duplicate_override_reason'=> (string) ($row['duplicate_override_reason'] ?? ''),
                'conflicting_customers'    => $conflicts,
            ];
        }

        return $pending;
    }

    private function purchaseAgeGroup(int $daysSinceLastPurchase): string
    {
        if ($daysSinceLastPurchase < 15) {
            return 'recent';
        }

        if ($daysSinceLastPurchase <= 30) {
            return 'two_weeks_to_one_month';
        }

        return 'over_one_month';
    }

    public function getAgentSnapshot(int $mainId, int $viewerUserId): array
    {
        // Agents receive only their directly assigned customers and records
        // explicitly assigned to their team. Never hydrate a company-wide list
        // and rely on the browser search to hide records; the snapshot is the
        // access gate.
        $customers = $this->getCustomerBaseRows($mainId, 'all', '', $viewerUserId);
        $masterList = $this->getPurchaseMasterList($mainId, '2025-10-01', '', $viewerUserId);
        $doNotContactCustomers = $this->getCompanyDoNotContactCustomers($mainId);
        $contactIds = array_values(array_filter(array_map(
            static fn(array $row): string => (string) ($row['id'] ?? ''),
            $customers
        )));

        $twelveMonthsAgo = date('Y-m-01', strtotime('-12 months'));
        return [
            'contacts' => $customers,
            'call_logs' => $this->getCallLogRows($mainId, $contactIds),
            'inquiries' => $this->getInquiryRows($mainId, $contactIds),
            'purchases' => $this->getPurchaseRows($mainId, $contactIds, $twelveMonthsAgo),
            'team_messages' => $this->getRecentOwnerMessages($viewerUserId),
            'master_list' => $masterList['items'] ?? [],
            'do_not_contact_customers' => $doNotContactCustomers,
            'bookmarked_contact_id' => $this->getDailyCallBookmark($mainId, $viewerUserId),
        ];
    }

    public function setDoNotContactFlag(int $mainId, string $contactId, int $userId, bool $marked, string $reason = ''): bool
    {
        if ($marked) {
            $statement = $this->db->pdo()->prepare(<<<'SQL'
INSERT INTO daily_call_do_not_contact_flags (main_id, contact_id, marked_by, reason)
VALUES (:main_id, :contact_id, :marked_by, :reason)
ON DUPLICATE KEY UPDATE marked_by = VALUES(marked_by), reason = VALUES(reason), marked_at = CURRENT_TIMESTAMP
SQL);
            $statement->execute(['main_id' => $mainId, 'contact_id' => $contactId, 'marked_by' => $userId, 'reason' => $reason]);
            return true;
        }
        $statement = $this->db->pdo()->prepare(
            'DELETE FROM daily_call_do_not_contact_flags WHERE main_id = :main_id AND contact_id = :contact_id'
        );
        $statement->execute(['main_id' => $mainId, 'contact_id' => $contactId]);
        return false;
    }

    /** @param list<string> $contactIds */
    public function setDoNotContactFlagsBulk(int $mainId, array $contactIds, int $userId, string $reason): int
    {
        $contactIds = array_values(array_unique(array_filter(array_map('strval', $contactIds), static fn(string $id): bool => $id !== '')));
        if ($contactIds === []) {
            return 0;
        }

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $existingIds = [];
            foreach (array_chunk($contactIds, 500) as $chunkIndex => $chunk) {
                $placeholders = [];
                $bindings = ['main_id_' . $chunkIndex => $mainId];
                foreach ($chunk as $index => $contactId) {
                    $key = 'contact_' . $chunkIndex . '_' . $index;
                    $placeholders[] = ':' . $key;
                    $bindings[$key] = $contactId;
                }
                $lookup = $pdo->prepare(
                    'SELECT lsessionid FROM tblpatient
                     WHERE lmain_id = :main_id_' . $chunkIndex . '
                       AND COALESCE(ldeleted, 0) = 0
                       AND lsessionid IN (' . implode(', ', $placeholders) . ')'
                );
                $lookup->execute($bindings);
                foreach ($lookup->fetchAll(PDO::FETCH_COLUMN) as $existingId) {
                    $existingIds[(string) $existingId] = true;
                }
            }
            if (count($existingIds) !== count($contactIds)) {
                throw new HttpException(404, 'One or more selected customers could not be found');
            }

            foreach (array_chunk($contactIds, 100) as $chunkIndex => $chunk) {
                $values = [];
                $bindings = [];
                foreach ($chunk as $index => $contactId) {
                    $prefix = 'row_' . $chunkIndex . '_' . $index . '_';
                    $values[] = sprintf('(:%smain_id, :%scontact_id, :%smarked_by, :%sreason)', $prefix, $prefix, $prefix, $prefix);
                    $bindings[$prefix . 'main_id'] = $mainId;
                    $bindings[$prefix . 'contact_id'] = $contactId;
                    $bindings[$prefix . 'marked_by'] = $userId;
                    $bindings[$prefix . 'reason'] = $reason;
                }
                $statement = $pdo->prepare(
                    'INSERT INTO daily_call_do_not_contact_flags (main_id, contact_id, marked_by, reason) VALUES '
                    . implode(', ', $values)
                    . ' ON DUPLICATE KEY UPDATE marked_by = VALUES(marked_by), reason = VALUES(reason), marked_at = CURRENT_TIMESTAMP'
                );
                $statement->execute($bindings);
            }

            $pdo->commit();
            return count($contactIds);
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    public function isSalesAgentAccount(int $mainId, int $viewerUserId): bool
    {
        $statement = $this->db->pdo()->prepare(<<<'SQL'
SELECT 1
FROM tblaccount a
JOIN tblusertype account_type
    ON account_type.lid = a.ltype
   AND LOWER(TRIM(REGEXP_REPLACE(COALESCE(account_type.ltype_name, ''), '[[:space:]]+', ' '))) IN ('sales agent', 'sales person', 'salesperson')
WHERE a.lid = :viewer_user_id
  AND a.lmother_id = :main_id
  AND COALESCE(a.lstatus, 0) = 1
LIMIT 1
SQL);
        $statement->execute(['viewer_user_id' => $viewerUserId, 'main_id' => $mainId]);
        return $statement->fetchColumn() !== false;
    }

    public function getCompanyDoNotContactCustomersForAgent(int $mainId, int $viewerUserId): array
    {
        if (!$this->isSalesAgentAccount($mainId, $viewerUserId)) {
            throw new \App\Support\Exceptions\HttpException(403, 'Only sales agents can view the company Do Not Contact list.');
        }
        return $this->getCompanyDoNotContactCustomers($mainId);
    }

    /**
     * Every sales agent can see which company customers are off-limits, while
     * the rest of the Daily Call snapshot remains assignment-scoped. Return
     * only the fields needed to identify the customer and their owner.
     */
    private function getCompanyDoNotContactCustomers(int $mainId): array
    {
        $statement = $this->db->pdo()->prepare(<<<'SQL'
SELECT
    p.lsessionid AS id,
    COALESCE(NULLIF(TRIM(p.lcompany), ''), 'Unnamed Shop') AS shop_name,
    COALESCE(NULLIF(TRIM(CONCAT_WS(' ', a.lfname, a.llname)), ''), 'Unassigned') AS assigned_to,
    COALESCE(team.lteamname, '') AS assigned_team
FROM tblpatient p
LEFT JOIN tblaccount a
    ON a.lid = p.lsales_person
    AND a.lmother_id = p.lmain_id
    AND COALESCE(a.lstatus, 0) = 1
LEFT JOIN tblteamstaff team
    ON team.lid = p.lsales_team
    AND team.lmain_id = p.lmain_id
WHERE p.lmain_id = :main_id
  AND COALESCE(p.ldeleted, 0) = 0
  AND (
      COALESCE(p.lstatus, 1) = 4
      OR LOWER(TRIM(COALESCE(p.ldebt_type, ''))) = 'bad'
  )
ORDER BY p.lcompany ASC
SQL);
        $statement->execute(['main_id' => $mainId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getDailyCallBookmark(int $mainId, int $agentUserId): ?string
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT contact_id FROM daily_call_bookmarks WHERE main_id = :main_id AND agent_user_id = :agent_user_id LIMIT 1'
        );
        $statement->execute(['main_id' => $mainId, 'agent_user_id' => $agentUserId]);
        $contactId = $statement->fetchColumn();
        return $contactId === false ? null : (string) $contactId;
    }

    public function setDailyCallBookmark(int $mainId, int $agentUserId, ?string $contactId): ?string
    {
        $pdo = $this->db->pdo();
        if ($contactId === null) {
            $statement = $pdo->prepare('DELETE FROM daily_call_bookmarks WHERE main_id = :main_id AND agent_user_id = :agent_user_id');
            $statement->execute(['main_id' => $mainId, 'agent_user_id' => $agentUserId]);
            return null;
        }

        $statement = $pdo->prepare(
            'INSERT INTO daily_call_bookmarks (main_id, agent_user_id, contact_id, updated_at)
             VALUES (:main_id, :agent_user_id, :contact_id, CURRENT_TIMESTAMP)
             ON DUPLICATE KEY UPDATE contact_id = VALUES(contact_id), updated_at = CURRENT_TIMESTAMP'
        );
        $statement->execute(['main_id' => $mainId, 'agent_user_id' => $agentUserId, 'contact_id' => $contactId]);
        return $contactId;
    }

    public function assertCustomerViewAccess(int $mainId, string $contactId, int $viewerUserId): void
    {
        $assignmentId = $this->resolveViewerAssignmentId($mainId, $viewerUserId);
        if ($assignmentId === null) {
            return;
        }

        $statement = $this->db->pdo()->prepare(
            'SELECT 1 FROM tblpatient
             WHERE lmain_id = :main_id
               AND lsessionid = :contact_id
               AND COALESCE(ldeleted, 0) = 0
               AND (
                    CAST(COALESCE(lsales_person, 0) AS SIGNED) = :viewer_user_id
                    OR (
                        CAST(COALESCE(lsales_team, 0) AS SIGNED) > 0
                        AND CAST(COALESCE(lsales_team, 0) AS SIGNED) = (
                            SELECT CAST(COALESCE(lteam, 0) AS SIGNED)
                            FROM tblaccount
                            WHERE lid = :viewer_team_user_id
                            LIMIT 1
                        )
                    )
               )
             LIMIT 1'
        );
        $statement->execute([
            'main_id' => $mainId,
            'contact_id' => $contactId,
            'viewer_user_id' => $assignmentId,
            'viewer_team_user_id' => $assignmentId,
        ]);
        if (!$statement->fetchColumn()) {
            throw new HttpException(403, 'You can only view customers assigned to you');
        }
    }

    /**
     * Batch form of assertCustomerViewAccess: keep only the contacts this
     * viewer may see (all of them for master / team-wide viewers).
     *
     * @param list<string> $contactIds
     * @return list<string>
     */
    public function filterViewableContactIds(int $mainId, array $contactIds, int $viewerUserId): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($contactId): string => trim((string) $contactId),
            $contactIds
        ))));
        if ($ids === []) {
            return [];
        }

        $assignmentId = $this->resolveViewerAssignmentId($mainId, $viewerUserId);
        if ($assignmentId === null) {
            return $ids;
        }
        if ($assignmentId <= 0) {
            return [];
        }

        $viewable = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $statement = $this->db->pdo()->prepare(
                "SELECT lsessionid FROM tblpatient
                 WHERE lmain_id = ?
                   AND lsessionid IN ($placeholders)
                   AND COALESCE(ldeleted, 0) = 0
                   AND (
                        CAST(COALESCE(lsales_person, 0) AS SIGNED) = ?
                        OR (
                            CAST(COALESCE(lsales_team, 0) AS SIGNED) > 0
                            AND CAST(COALESCE(lsales_team, 0) AS SIGNED) = (
                                SELECT CAST(COALESCE(lteam, 0) AS SIGNED)
                                FROM tblaccount
                                WHERE lid = ?
                                LIMIT 1
                            )
                        )
                   )"
            );
            $statement->execute(array_merge([$mainId], $chunk, [$assignmentId, $assignmentId]));
            foreach ($statement->fetchAll(PDO::FETCH_COLUMN) ?: [] as $contactId) {
                $viewable[] = (string) $contactId;
            }
        }

        return $viewable;
    }

    public function assertCustomerCanBeContacted(int $mainId, string $contactId): void
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT lstatus, ldebt_type
             FROM tblpatient
             WHERE lmain_id = :main_id AND lsessionid = :contact_id AND COALESCE(ldeleted, 0) = 0
             LIMIT 1'
        );
        $statement->execute(['main_id' => $mainId, 'contact_id' => $contactId]);
        $customer = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$customer) {
            throw new HttpException(404, 'Customer not found');
        }
        if ((int) ($customer['lstatus'] ?? 0) === 4 || strtolower(trim((string) ($customer['ldebt_type'] ?? ''))) === 'bad') {
            throw new HttpException(409, 'This customer is Do Not Contact. New sales report messages are disabled.');
        }
    }

    public function assertCustomerIsDoNotContact(int $mainId, string $contactId): void
    {
        $statement = $this->db->pdo()->prepare(
            'SELECT lstatus, ldebt_type
             FROM tblpatient
             WHERE lmain_id = :main_id AND lsessionid = :contact_id AND COALESCE(ldeleted, 0) = 0
             LIMIT 1'
        );
        $statement->execute(['main_id' => $mainId, 'contact_id' => $contactId]);
        $customer = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$customer) {
            throw new HttpException(404, 'Customer not found');
        }
        if ((int) ($customer['lstatus'] ?? 0) !== 4 && strtolower(trim((string) ($customer['ldebt_type'] ?? ''))) !== 'bad') {
            throw new HttpException(409, 'Customer must be marked Do Not Contact before recording its status reason.');
        }
    }

    public function createCallLog(int $mainId, array $data): array
    {
        $occurredAt = (string) ($data['occurred_at'] ?? date('Y-m-d H:i:s'));
        $callDate = substr($occurredAt, 0, 10);
        $refno = 'API-CALL-' . date('YmdHis') . '-' . bin2hex(random_bytes(4));

        $headerSql = <<<SQL
INSERT INTO tblcall_logs (
    lmain_id,
    lrefno,
    lsalesman_id,
    lcall_date,
    lcall_type
) VALUES (
    :main_id,
    :refno,
    :salesman_id,
    :call_date,
    :call_type
)
SQL;
        $pdo = $this->db->pdo();
        $isSalesAgentReport = str_starts_with(trim((string) ($data['notes'] ?? '')), '[Sales Agent Report]');
        if ($isSalesAgentReport) {
            $pdo->beginTransaction();
            $claimStmt = $pdo->prepare(
                'SELECT * FROM daily_call_claims
                 WHERE main_id = :main_id AND contact_id = :contact_id AND claim_date = CURDATE()
                 FOR UPDATE'
            );
            $claimStmt->execute(['main_id' => $mainId, 'contact_id' => (string) ($data['contact_id'] ?? '')]);
            $claim = $claimStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $validClaim = $claim !== null
                && ($claim['status'] ?? '') === 'in_progress'
                && (int) ($claim['agent_user_id'] ?? 0) === (int) ($data['user_id'] ?? 0)
                && new DateTimeImmutable((string) $claim['expires_at']) > new DateTimeImmutable();
            if (!$validClaim) {
                $pdo->rollBack();
                throw new HttpException(409, 'This customer is not reserved for your account. Refresh the list and try again.');
            }
        }

        try {
        $headerStmt = $pdo->prepare($headerSql);
        $headerStmt->execute([
            'main_id' => (string) $mainId,
            'refno' => $refno,
            'salesman_id' => (string) ($data['user_id'] ?? ''),
            'call_date' => $callDate,
            'call_type' => (string) ($data['channel'] ?? 'call'),
        ]);

        $entrySql = <<<SQL
INSERT INTO tblcall_logs_entry (
    lrefno,
    lstatus,
    lcustomer_id,
    lremarks,
    lnotes
) VALUES (
    :refno,
    :status,
    :customer_id,
    :remarks,
    :notes
)
SQL;
        $entryStmt = $pdo->prepare($entrySql);
        $entryStmt->execute([
            'refno' => $refno,
            'status' => (string) ($data['outcome'] ?? 'logged'),
            'customer_id' => (string) ($data['contact_id'] ?? ''),
            'remarks' => (string) ($data['outcome'] ?? 'logged'),
            'notes' => (string) ($data['notes'] ?? ''),
        ]);

        $id = (int) $pdo->lastInsertId();
        if ($isSalesAgentReport) {
            $completeStmt = $pdo->prepare(
                "UPDATE daily_call_claims SET status = 'completed', completed_at = NOW(), expires_at = NOW()
                 WHERE main_id = :main_id AND contact_id = :contact_id AND claim_date = CURDATE() AND agent_user_id = :agent_user_id"
            );
            $completeStmt->execute([
                'main_id' => $mainId,
                'contact_id' => (string) ($data['contact_id'] ?? ''),
                'agent_user_id' => (int) ($data['user_id'] ?? 0),
            ]);
            $pdo->commit();
        }
        } catch (\Throwable $error) {
            if ($isSalesAgentReport && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
        $created = $this->getCallLogById($mainId, $id);
        if ($created === null) {
            throw new \RuntimeException('Failed to load created call log');
        }

        $created['duration_seconds'] = max(0, (int) ($data['duration_seconds'] ?? 0));
        if (!empty($data['occurred_at'])) {
            $created['occurred_at'] = (string) $data['occurred_at'];
        }

        return $created;
    }

    public function claimCustomerCall(int $mainId, string $contactId, int $agentUserId): array
    {
        $pdo = $this->db->pdo();
        $pendingStmt = $pdo->prepare(
            "SELECT contact_id, agent_name FROM daily_call_claims
             WHERE main_id = :main_id AND agent_user_id = :agent_user_id
               AND claim_date = CURDATE() AND status = 'in_progress'
               AND contact_id <> :contact_id
             LIMIT 1"
        );
        $pendingStmt->execute([
            'main_id' => $mainId,
            'agent_user_id' => $agentUserId,
            'contact_id' => $contactId,
        ]);
        $pendingClaim = $pendingStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($pendingClaim !== null) {
            throw new HttpException(
                409,
                'Submit the pending call report for your current customer before starting another call.'
            );
        }

        $agentStmt = $pdo->prepare(
            "SELECT COALESCE(NULLIF(TRIM(CONCAT(COALESCE(lfname, ''), ' ', COALESCE(llname, ''))), ''), lemail, CONCAT('User ', lid))
             FROM tblaccount WHERE lid = :agent_user_id LIMIT 1"
        );
        $agentStmt->execute(['agent_user_id' => $agentUserId]);
        $agentName = trim((string) $agentStmt->fetchColumn());
        if ($agentName === '') {
            throw new HttpException(403, 'Authenticated account was not found');
        }
        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare(
                "INSERT IGNORE INTO daily_call_claims
                 (main_id, contact_id, claim_date, agent_user_id, agent_name, status, claimed_at, expires_at)
                 VALUES (:main_id, :contact_id, CURDATE(), :agent_user_id, :agent_name, 'in_progress', NOW(), DATE_ADD(NOW(), INTERVAL 20 MINUTE))"
            );
            $insert->execute([
                'main_id' => $mainId,
                'contact_id' => $contactId,
                'agent_user_id' => $agentUserId,
                'agent_name' => $agentName,
            ]);

            $select = $pdo->prepare(
                'SELECT * FROM daily_call_claims
                 WHERE main_id = :main_id AND contact_id = :contact_id AND claim_date = CURDATE()
                 FOR UPDATE'
            );
            $select->execute(['main_id' => $mainId, 'contact_id' => $contactId]);
            $claim = $select->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!DailyCallClaimPolicy::canAcquire($claim, $agentUserId, new DateTimeImmutable())) {
                $pdo->rollBack();
                $owner = trim((string) ($claim['agent_name'] ?? 'another sales agent')) ?: 'another sales agent';
                $action = ($claim['status'] ?? '') === 'completed' ? 'was already called today by' : 'is already being called by';
                throw new HttpException(409, "This customer {$action} {$owner}.");
            }

            $update = $pdo->prepare(
                "UPDATE daily_call_claims
                 SET agent_user_id = :agent_user_id, agent_name = :agent_name, status = 'in_progress',
                     claimed_at = NOW(), expires_at = DATE_ADD(NOW(), INTERVAL 20 MINUTE), completed_at = NULL
                 WHERE main_id = :main_id AND contact_id = :contact_id AND claim_date = CURDATE()"
            );
            $update->execute([
                'agent_user_id' => $agentUserId,
                'agent_name' => $agentName,
                'main_id' => $mainId,
                'contact_id' => $contactId,
            ]);
            $select->execute(['main_id' => $mainId, 'contact_id' => $contactId]);
            $result = $select->fetch(PDO::FETCH_ASSOC) ?: [];
            $pdo->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    public function releaseCustomerCall(int $mainId, string $contactId, int $agentUserId): bool
    {
        $claimStmt = $this->db->pdo()->prepare(
            "SELECT status FROM daily_call_claims
             WHERE main_id = :main_id AND contact_id = :contact_id AND claim_date = CURDATE()
               AND agent_user_id = :agent_user_id
             LIMIT 1"
        );
        $claimStmt->execute(['main_id' => $mainId, 'contact_id' => $contactId, 'agent_user_id' => $agentUserId]);
        $claimStatus = trim((string) $claimStmt->fetchColumn());
        if ($claimStatus === 'in_progress') {
            throw new HttpException(
                409,
                'A call report must be submitted before closing this customer call.'
            );
        }

        $stmt = $this->db->pdo()->prepare(
            "DELETE FROM daily_call_claims
             WHERE main_id = :main_id AND contact_id = :contact_id AND claim_date = CURDATE()
               AND agent_user_id = :agent_user_id AND status = 'in_progress'"
        );
        $stmt->execute(['main_id' => $mainId, 'contact_id' => $contactId, 'agent_user_id' => $agentUserId]);
        return $stmt->rowCount() > 0;
    }

    public function getCustomerLogs(int $mainId, string $contactId): array
    {
        $sqlTemplate = <<<'SQL'
SELECT
    CAST(cl.lid AS CHAR) AS id,
    CAST(cl.lcustomer_id AS CHAR) AS contact_id,
    CASE
        WHEN LOWER(COALESCE(cl.ltype, 'note')) = 'status' THEN 'Status'
        ELSE 'Note'
    END AS entry_type,
    CASE
        WHEN TRIM(COALESCE(cl.ltopic, '')) = '' THEN 'Sales'
        ELSE cl.ltopic
    END AS topic,
    COALESCE(NULLIF(cl.lstatus, ''), 'Note') AS status,
    cl.lnotes AS note,
    cl.promisetopay AS promise_to_pay,
    cl.comments AS comments,
    NULLIF(cl.lfile, '') AS attachment,
    cl.ldatetime AS occurred_at,
    CAST(cl.luser AS CHAR) AS created_by,
    COALESCE(
        NULLIF(TRIM(CONCAT(COALESCE(ua.lfname, ''), ' ', COALESCE(ua.llname, ''))), ''),
        CAST(cl.luser AS CHAR)
    ) AS created_by_name
FROM tblcustomer_logs cl
LEFT JOIN tblaccount ua ON CAST(ua.lid AS CHAR) = CAST(cl.luser AS CHAR)
WHERE cl.lmain_id = :main_id
  AND CAST(cl.lcustomer_id AS CHAR) = :contact_id
ORDER BY cl.ldatetime DESC, cl.lid DESC
LIMIT 150
SQL;

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'main_id' => $mainId,
            'contact_id' => $contactId,
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function createCustomerLog(int $mainId, array $data): array
    {
        $entryType = (string) ($data['entry_type'] ?? 'Note');
        $occurredAt = SqlDateTimeNormalizer::normalize($data['occurred_at'] ?? null);
        $topic = $entryType === 'Status'
            ? 'Status'
            : (trim((string) ($data['topic'] ?? '')) ?: 'Sales');

        $sql = <<<SQL
INSERT INTO tblcustomer_logs (
    ltype,
    lmain_id,
    luser,
    lnotes,
    ldatetime,
    lcustomer_id,
    lcustomer_lastnote,
    lstatus,
    lfile,
    ltopic,
    promisetopay,
    comments
) VALUES (
    :entry_type,
    :main_id,
    :user_id,
    :note,
    :occurred_at,
    :contact_id,
    0,
    :status,
    :attachment,
    :topic,
    :promise_to_pay,
    :comments
)
SQL;

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'entry_type' => $entryType,
            'main_id' => $mainId,
            'user_id' => (string) ($data['user_id'] ?? ''),
            'note' => (string) ($data['note'] ?? ''),
            'occurred_at' => $occurredAt,
            'contact_id' => (string) ($data['contact_id'] ?? ''),
            'status' => (string) ($data['status'] ?? 'Note'),
            'attachment' => (string) ($data['attachment'] ?? ''),
            'topic' => $topic,
            'promise_to_pay' => (string) ($data['promise_to_pay'] ?? ''),
            'comments' => (string) ($data['comments'] ?? ''),
        ]);

        $id = (int) $this->db->pdo()->lastInsertId();
        $created = $this->getCustomerLogById($mainId, $id);
        if ($created === null) {
            throw new \RuntimeException('Failed to load created customer log');
        }

        return $created;
    }

    public function getCustomerPurchaseHistory(int $mainId, string $contactId): array
    {
        $sql = <<<SQL
SELECT
    tr.lrefno AS id,
    tr.lcustomerid AS contact_id,
    tr.ldate AS purchase_date,
    tr.invoice_no AS invoice_number,
    tr.lpayment_status AS payment_status,
    tr.lsubmitstat AS submit_status,
    tr.lnote AS notes,
    COALESCE(NULLIF(tr.lamount, 0), (
        SELECT SUM(COALESCE(it.lprice, 0) * COALESCE(it.lqty, 0))
        FROM tbltransaction_item it
        WHERE it.lrefno = tr.lrefno
          AND COALESCE(it.lcancel, 0) = 0
    ), 0) AS total_amount
FROM tbltransaction tr
WHERE tr.lmain_id = :main_id
  AND tr.lcustomerid = :contact_id
  AND COALESCE(tr.lcancel, 0) = 0
ORDER BY tr.ldate DESC, tr.lid DESC
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'main_id' => $mainId,
            'contact_id' => $contactId,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) === 0) {
            return [];
        }

        $refnos = array_values(array_filter(array_map(
            static fn(array $row): string => (string) ($row['id'] ?? ''),
            $rows
        )));
        $itemsByRef = $this->getTransactionItemsByRefnos($refnos);

        foreach ($rows as &$row) {
            $ref = (string) ($row['id'] ?? '');
            $row['payment_status'] = $this->normalizePaymentStatus((string) ($row['payment_status'] ?? ''));
            $row['products'] = $itemsByRef[$ref] ?? [];
        }

        return $rows;
    }

    public function getCustomerSalesReports(int $mainId, string $contactId): array
    {
        $sql = <<<SQL
SELECT
    inq.lrefno AS id,
    COALESCE(inq.linqno, '') AS inquiry_no,
    inq.lcustomerid AS contact_id,
    inq.ldate AS date,
    inq.ltime AS time,
    inq.lsubmitstat AS submit_status,
    COALESCE(NULLIF(TRIM(CONCAT(COALESCE(current_agent.lfname, ''), ' ', COALESCE(current_agent.llname, ''))), ''), 'Unassigned') AS sales_agent,
    inq.lnote AS notes
FROM tblinquiry inq
LEFT JOIN tblpatient current_customer
    ON current_customer.lmain_id = inq.lmain_id
   AND current_customer.lsessionid = inq.lcustomerid
   AND COALESCE(current_customer.ldeleted, 0) = 0
LEFT JOIN tblaccount current_agent
    ON current_agent.lid = current_customer.lsales_person
   AND COALESCE(current_agent.lstatus, 0) = 1
WHERE inq.lmain_id = :main_id
  AND inq.lcustomerid = :contact_id
  AND COALESCE(inq.IsCancel, 0) = 0
ORDER BY inq.ldate DESC, inq.lid DESC
LIMIT 150
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'main_id' => $mainId,
            'contact_id' => $contactId,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) === 0) {
            return [];
        }

        $refnos = array_values(array_filter(array_map(
            static fn(array $row): string => (string) ($row['id'] ?? ''),
            $rows
        )));
        $itemsByRef = $this->getInquiryItemsByRefnos($refnos);

        foreach ($rows as &$row) {
            $ref = (string) ($row['id'] ?? '');
            $items = $itemsByRef[$ref] ?? [];
            $total = 0.0;
            foreach ($items as $item) {
                $total += ((float) ($item['price'] ?? 0)) * ((float) ($item['quantity'] ?? 0));
            }

            $row['products'] = array_map(
                static fn(array $item): array => [
                    'name' => (string) ($item['name'] ?? ''),
                    'quantity' => (float) ($item['quantity'] ?? 0),
                    'price' => (float) ($item['price'] ?? 0),
                    'remark' => (string) ($item['remark'] ?? ''),
                    'partNo' => (string) ($item['partNo'] ?? ''),
                    'itemCode' => (string) ($item['itemCode'] ?? ''),
                    'description' => (string) ($item['description'] ?? ''),
                ],
                $items
            );
            $row['total_amount'] = round($total, 2);
            $row['approval_status'] = $this->mapApprovalStatus((string) ($row['submit_status'] ?? ''));
        }

        return $rows;
    }

    public function getCustomerIncidentReports(int $mainId, string $contactId): array
    {
        $incidentStmt = $this->db->pdo()->prepare(<<<'SQL'
SELECT
    ir.id,
    ir.ir_number,
    'incident_report' AS record_source,
    ir.contact_id,
    ir.report_date,
    ir.report_time,
    ir.incident_date,
    ir.incident_time,
    ir.issue_type,
    ir.subject,
    ir.description,
    ir.reported_by,
    ir.done_by,
    ir.attachments,
    ir.related_transactions,
    ir.approval_status,
    ir.approved_by,
    ir.approval_date,
    ir.decision_note,
    ir.notes,
    (ir.approval_status = 'pending' AND ir.created_at >= NOW() - INTERVAL 24 HOUR) AS message_editable,
    iri.product_id,
    iri.item_code,
    iri.part_no,
    iri.description AS item_description,
    iri.quantity AS affected_quantity,
    iri.supplier_id,
    iri.supplier_name,
    ira.id AS return_action_id,
    ira.disposition AS return_disposition,
    ira.status AS return_action_status,
    ira.authorized_by_name,
    ira.authorized_at,
    (
      SELECT COUNT(*) FROM incident_reports customer_incidents
      WHERE customer_incidents.main_id = ir.main_id
        AND customer_incidents.contact_id = ir.contact_id
    ) AS customer_incident_count,
    (
      SELECT COUNT(DISTINCT matching_items.incident_report_id)
      FROM incident_report_items matching_items
      WHERE matching_items.main_id = ir.main_id
        AND (
          (NULLIF(iri.product_id, '') IS NOT NULL AND matching_items.product_id = iri.product_id)
          OR (NULLIF(iri.part_no, '') IS NOT NULL AND matching_items.part_no = iri.part_no)
          OR (NULLIF(iri.item_code, '') IS NOT NULL AND matching_items.item_code = iri.item_code)
        )
    ) AS item_incident_count
FROM incident_reports ir
LEFT JOIN incident_report_items iri
  ON iri.main_id = ir.main_id AND iri.incident_report_id = ir.id
 AND iri.id = (
    SELECT MIN(first_item.id) FROM incident_report_items first_item
    WHERE first_item.main_id = ir.main_id AND first_item.incident_report_id = ir.id
 )
LEFT JOIN incident_return_actions ira
  ON ira.main_id = ir.main_id AND ira.incident_report_id = ir.id
WHERE ir.main_id = :main_id
  AND ir.contact_id = :contact_id
ORDER BY ir.report_date DESC, ir.created_at DESC
LIMIT 150
SQL);
        $incidentStmt->execute([
            'main_id' => $mainId,
            'contact_id' => $contactId,
        ]);
        $incidentRows = $incidentStmt->fetchAll(PDO::FETCH_ASSOC);
        $itemsByReport = $this->incidentOrders()->itemsForReports($mainId, array_column($incidentRows, 'id'));
        $explanationsByReport = $this->incidentExplanations()->forReports($mainId, array_column($incidentRows, 'id'));
        foreach ($incidentRows as &$incidentRow) {
            $incidentRow['items'] = $itemsByReport[(string) $incidentRow['id']] ?? [];
            $incidentRow['explanations'] = $explanationsByReport[(string) $incidentRow['id']] ?? [];
            $incidentRow['attachments'] = $this->decodeJsonArray($incidentRow['attachments'] ?? null);
            $incidentRow['related_transactions'] = $this->decodeJsonArray($incidentRow['related_transactions'] ?? null);
            $incidentRow['customer_incident_count'] = (int) ($incidentRow['customer_incident_count'] ?? 0);
            $incidentRow['item_incident_count'] = (int) ($incidentRow['item_incident_count'] ?? 0);
            $incidentRow['message_editable'] = (int) ($incidentRow['message_editable'] ?? 0) === 1;
            $incidentRow['return_action'] = !empty($incidentRow['return_action_id']) ? [
                'id' => (string) $incidentRow['return_action_id'],
                'disposition' => (string) ($incidentRow['return_disposition'] ?? ''),
                'status' => (string) ($incidentRow['return_action_status'] ?? ''),
                'authorized_by_name' => (string) ($incidentRow['authorized_by_name'] ?? ''),
                'authorized_at' => (string) ($incidentRow['authorized_at'] ?? ''),
            ] : null;
            unset(
                $incidentRow['return_action_id'],
                $incidentRow['return_disposition'],
                $incidentRow['return_action_status'],
                $incidentRow['authorized_by_name'],
                $incidentRow['authorized_at']
            );
        }
        unset($incidentRow);

        // Keep older customer-log incidents visible while new records use the
        // dedicated table above.
        $sql = <<<SQL
SELECT
    CAST(cl.lid AS CHAR) AS id,
    NULL AS ir_number,
    'customer_log' AS record_source,
    cl.lcustomer_id AS contact_id,
    DATE(cl.ldatetime) AS report_date,
    TIME(cl.ldatetime) AS report_time,
    DATE(cl.ldatetime) AS incident_date,
    TIME(cl.ldatetime) AS incident_time,
    cl.ltype AS issue_type_raw,
    cl.lstatus AS status_raw,
    cl.lnotes AS description,
    CAST(cl.luser AS CHAR) AS reported_by,
    CAST(cl.luser AS CHAR) AS done_by,
    cl.lfile AS attachment,
    cl.comments AS notes
FROM tblcustomer_logs cl
WHERE cl.lmain_id = :main_id
  AND cl.lcustomer_id = :contact_id
ORDER BY cl.ldatetime DESC, cl.lid DESC
LIMIT 150
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'main_id' => $mainId,
            'contact_id' => $contactId,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $attachment = trim((string) ($row['attachment'] ?? ''));
            $row['issue_type'] = $this->mapIssueType((string) ($row['issue_type_raw'] ?? ''), (string) ($row['status_raw'] ?? ''));
            $row['approval_status'] = $this->mapIncidentStatus((string) ($row['status_raw'] ?? ''));
            $row['attachments'] = $attachment === '' ? [] : [$attachment];
            $row['related_transactions'] = [];
            if (trim((string) ($row['description'] ?? '')) === '') {
                $row['description'] = 'Customer activity log entry';
            }
        }
        unset($row);

        $combined = array_merge($incidentRows, $rows);
        $customerIncidentCount = count($combined);
        foreach ($combined as &$combinedRow) {
            $combinedRow['customer_incident_count'] = max(
                $customerIncidentCount,
                (int) ($combinedRow['customer_incident_count'] ?? 0)
            );
            $combinedRow['item_incident_count'] = (int) ($combinedRow['item_incident_count'] ?? 0);
            $combinedRow['return_action'] = $combinedRow['return_action'] ?? null;
        }
        unset($combinedRow);

        return $combined;
    }

    public function createIncidentReport(int $mainId, int $createdByUserId, array $data): array
    {
        $reportDate = $this->normalizeDate($data['report_date'] ?? null, 'report_date');
        $reportTime = $this->normalizeTime($data['report_time'] ?? null, 'report_time');
        $incidentDate = $this->normalizeDate($data['incident_date'] ?? null, 'incident_date');
        $incidentTime = $this->normalizeTime($data['incident_time'] ?? null, 'incident_time');
        $attachments = json_encode(array_values((array) ($data['attachments'] ?? [])), JSON_UNESCAPED_SLASHES);
        // Case 189: the order ref # and its parts are checked before an IR number is taken.
        $orderSelection = null;
        if (is_array($data['order'] ?? null)) {
            $orderSelection = $this->incidentOrders()->validate(
                $mainId,
                (string) $data['contact_id'],
                strtolower(trim((string) ($data['order']['type'] ?? ''))),
                trim((string) ($data['order']['refno'] ?? '')),
                is_array($data['items'] ?? null) ? $data['items'] : []
            );
            $data['related_transactions'] = [IncidentReportOrderStore::relatedTransaction($orderSelection['order'])];
        }
        $relatedTransactions = json_encode(array_values((array) ($data['related_transactions'] ?? [])), JSON_UNESCAPED_SLASHES);
        if ($attachments === false || $relatedTransactions === false) {
            throw new InvalidArgumentException('Incident attachments or related transactions are invalid');
        }

        $reportId = (string) $data['id'];
        $pdo = $this->db->pdo();
        $existingStmt = $pdo->prepare(
            'SELECT id, ir_number FROM incident_reports WHERE main_id = :main_id AND id = :id LIMIT 1'
        );
        $existingStmt->execute(['main_id' => $mainId, 'id' => $reportId]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $irNumber = trim((string) ($existing['ir_number'] ?? ''));
        $allocated = false;
        if ($irNumber === '') {
            $irNumber = $this->nextIncidentReportNumber($pdo);
            $allocated = true;
        }

        $values = [
            'id' => $reportId,
            'ir_number' => $irNumber,
            'main_id' => $mainId,
            'contact_id' => (string) $data['contact_id'],
            'report_date' => $reportDate,
            'report_time' => $reportTime,
            'incident_date' => $incidentDate,
            'incident_time' => $incidentTime,
            'issue_type' => (string) $data['issue_type'],
            'subject' => $data['subject'] ?? null,
            'description' => (string) $data['description'],
            'reported_by' => (string) $data['reported_by'],
            'done_by' => (string) $data['done_by'],
            'attachments' => $attachments,
            'related_transactions' => $relatedTransactions,
            'notes' => $data['notes'] ?? null,
            'created_by_user_id' => $createdByUserId,
        ];

        if ($existing) {
            $stmt = $pdo->prepare(<<<'SQL'
UPDATE incident_reports SET
    ir_number = COALESCE(NULLIF(ir_number, ''), :ir_number),
    contact_id = :contact_id,
    report_date = :report_date,
    report_time = :report_time,
    incident_date = :incident_date,
    incident_time = :incident_time,
    issue_type = :issue_type,
    subject = COALESCE(:subject, subject),
    description = :description,
    reported_by = :reported_by,
    done_by = :done_by,
    attachments = :attachments,
    related_transactions = :related_transactions,
    notes = :notes,
    updated_at = CURRENT_TIMESTAMP(3)
WHERE main_id = :main_id AND id = :id
SQL);
            unset($values['created_by_user_id']);
            $stmt->execute($values);
        } else {
            $stmt = $pdo->prepare(<<<'SQL'
INSERT INTO incident_reports (
    id, ir_number, main_id, contact_id, report_date, report_time, incident_date, incident_time, issue_type, subject,
    description, reported_by, done_by, attachments, related_transactions,
    approval_status, notes, created_by_user_id
) VALUES (
    :id, :ir_number, :main_id, :contact_id, :report_date, :report_time, :incident_date, :incident_time, :issue_type, :subject,
    :description, :reported_by, :done_by, :attachments, :related_transactions,
    'pending', :notes, :created_by_user_id
)
SQL);
            $stmt->execute($values);
        }

        if ($allocated) {
            try {
                $this->incrementIncidentReportSequence($pdo);
            } catch (\Throwable $error) {
                // Some environments have non-transactional tblnumber_generator (MyISAM + GTID).
                // Keep the Incident Report saved and write the running number separately on best effort.
                error_log('Incident Report number generator update failed: ' . $error->getMessage());
            }
        }

        if ($orderSelection !== null) {
            $this->incidentOrders()->replaceItems(
                $pdo,
                $mainId,
                $reportId,
                (string) $data['contact_id'],
                $orderSelection['order'],
                $orderSelection['items'],
                (string) $data['description'],
                $createdByUserId
            );
        }

        $created = $this->getIncidentReportById($mainId, $reportId);
        if ($created === null) {
            throw new \RuntimeException('Failed to load created incident report');
        }
        return $created;
    }

    /**
     * Correction of an incident report's original explanation. Staff: while the
     * report is pending and within 24 hours of filing (database clock, so it
     * agrees with message_editable). The Master User may change it any time.
     */
    public function updateIncidentReportMessage(int $mainId, string $reportId, string $description, ?string $notes, bool $isMaster = false): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT approval_status, created_at >= NOW() - INTERVAL 24 HOUR AS within_edit_window
             FROM incident_reports WHERE main_id = :main_id AND id = :id LIMIT 1'
        );
        $stmt->execute(['main_id' => $mainId, 'id' => $reportId]);
        $report = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($report === false) {
            throw new \RuntimeException('Incident report not found');
        }
        if (!$isMaster && strtolower((string) ($report['approval_status'] ?? 'pending')) !== 'pending') {
            throw new \RuntimeException('This incident report has already been reviewed. Ask the Master User to change it');
        }
        if (!$isMaster && (int) ($report['within_edit_window'] ?? 0) !== 1) {
            throw new \RuntimeException('The explanation can only be changed within 24 hours of filing. Ask the Master User to change it');
        }

        $update = $pdo->prepare(
            'UPDATE incident_reports
             SET description = :description, notes = :notes, updated_at = CURRENT_TIMESTAMP(3)
             WHERE main_id = :main_id AND id = :id'
        );
        $update->execute([
            'description' => $description,
            'notes' => $notes === '' ? null : $notes,
            'main_id' => $mainId,
            'id' => $reportId,
        ]);

        $updated = $this->getIncidentReportById($mainId, $reportId);
        if ($updated === null) {
            throw new \RuntimeException('Failed to load updated incident report');
        }
        return $updated;
    }

    /**
     * Case 189 (owner follow-up 2026-12-14): add another "explain the incident"
     * entry (and optional new evidence) to an incident report, instead of
     * opening a new incident report # for the same issue.
     *
     * @param array<int, string> $attachments
     */
    public function addIncidentReportExplanation(
        int $mainId,
        int $userId,
        string $reportId,
        string $explanation,
        array $attachments
    ): array {
        $this->incidentReportStatus($mainId, $reportId);
        $this->incidentExplanations()->add($mainId, $reportId, $userId, $explanation, $attachments);

        $updated = $this->getIncidentReportById($mainId, $reportId);
        if ($updated === null) {
            throw new \RuntimeException('Failed to load updated incident report');
        }
        return $updated;
    }

    /**
     * Case 189 (owner follow-up 2026-12-14): set the subject (factory defect, ...).
     * It can change while the report is pending; older reports with no subject
     * can always get one so the Product Database factory-defect count is right.
     */
    public function setIncidentReportSubject(int $mainId, string $reportId, string $subject): array
    {
        $current = $this->incidentReportStatus($mainId, $reportId);
        if ($current['approval_status'] !== 'pending' && $current['subject'] !== '') {
            throw new \RuntimeException('This incident report has already been reviewed; its subject can no longer be changed');
        }
        $this->db->pdo()->prepare(
            'UPDATE incident_reports SET subject = :subject, updated_at = CURRENT_TIMESTAMP(3)
             WHERE main_id = :main_id AND id = :id'
        )->execute(['subject' => $subject, 'main_id' => $mainId, 'id' => $reportId]);

        $updated = $this->getIncidentReportById($mainId, $reportId);
        if ($updated === null) {
            throw new \RuntimeException('Failed to load updated incident report');
        }
        return $updated;
    }

    /** @return array{approval_status:string, subject:string} */
    /** Case 189: change one added explanation (staff: own entry within 24 hours; Master User: any). */
    public function updateIncidentReportExplanation(
        int $mainId,
        int $userId,
        bool $isMaster,
        string $reportId,
        int $explanationId,
        string $explanation
    ): array {
        $this->incidentReportStatus($mainId, $reportId);
        $this->incidentExplanations()->update($mainId, $reportId, $explanationId, $userId, $isMaster, $explanation);

        $updated = $this->getIncidentReportById($mainId, $reportId);
        if ($updated === null) {
            throw new \RuntimeException('Failed to load updated incident report');
        }
        return $updated;
    }

    private function incidentReportStatus(int $mainId, string $reportId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT approval_status, COALESCE(subject, '') AS subject FROM incident_reports
             WHERE main_id = :main_id AND id = :id LIMIT 1"
        );
        $stmt->execute(['main_id' => $mainId, 'id' => $reportId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new \RuntimeException('Incident report not found');
        }
        return [
            'approval_status' => strtolower((string) ($row['approval_status'] ?? 'pending')),
            'subject' => (string) $row['subject'],
        ];
    }

    /**
     * Case 189 (owner follow-up): set or correct the order ref # and parts of a
     * pending incident report, e.g. older reports filed without an order ref #.
     *
     * @param array<int, mixed> $items
     */
    public function setIncidentReportOrder(
        int $mainId,
        int $userId,
        string $reportId,
        string $orderType,
        string $orderRefno,
        array $items
    ): array {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT contact_id, approval_status, description FROM incident_reports WHERE main_id = :main_id AND id = :id LIMIT 1'
        );
        $stmt->execute(['main_id' => $mainId, 'id' => $reportId]);
        $report = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($report === false) {
            throw new \RuntimeException('Incident report not found');
        }
        if (strtolower((string) ($report['approval_status'] ?? 'pending')) !== 'pending') {
            throw new \RuntimeException('This incident report has already been reviewed, so its order ref # and parts can no longer be changed');
        }
        if ($this->incidentReportLinkedCreditMemo($pdo, $mainId, $reportId)) {
            throw new \RuntimeException('This incident report is already used by a sales return. Delete that sales return first to change the order ref #.');
        }

        $contactId = (string) $report['contact_id'];
        $selection = $this->incidentOrders()->validate($mainId, $contactId, $orderType, $orderRefno, $items);
        if ($selection['items'] === []) {
            throw new InvalidArgumentException('Select at least one part from the order.');
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'UPDATE incident_reports SET related_transactions = :related_transactions, updated_at = CURRENT_TIMESTAMP(3)
                 WHERE main_id = :main_id AND id = :id'
            )->execute([
                'related_transactions' => json_encode([IncidentReportOrderStore::relatedTransaction($selection['order'])], JSON_UNESCAPED_SLASHES),
                'main_id' => $mainId,
                'id' => $reportId,
            ]);
            $this->incidentOrders()->replaceItems(
                $pdo,
                $mainId,
                $reportId,
                $contactId,
                $selection['order'],
                $selection['items'],
                (string) ($report['description'] ?? ''),
                $userId
            );
            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        return $this->getIncidentReportById($mainId, $reportId) ?? [];
    }

    /** @return array<int, array<string, mixed>> */
    public function incidentReportOrders(int $mainId, string $contactId, string $search): array
    {
        return $this->incidentOrders()->customerOrders($mainId, $contactId, $search, 50);
    }

    /** @return array<int, array<string, mixed>> */
    public function incidentReportOrderLines(int $mainId, string $contactId, string $orderType, string $orderRefno): array
    {
        $order = $this->incidentOrders()->findOrder($mainId, $contactId, $orderType, $orderRefno);
        if ($order === null) {
            throw new \RuntimeException('Order not found for this customer');
        }

        return ['order' => $order, 'lines' => $this->incidentOrders()->orderLines($order['type'], $order['refno'])];
    }

    private function incidentExplanations(): IncidentReportExplanationStore
    {
        return new IncidentReportExplanationStore($this->db);
    }

    private function incidentOrders(): IncidentReportOrderStore
    {
        return new IncidentReportOrderStore($this->db);
    }

    private function incidentReportLinkedCreditMemo(PDO $pdo, int $mainId, string $reportId): bool
    {
        try {
            $stmt = $pdo->prepare(
                'SELECT 1 FROM sales_return_incident_links WHERE main_id = :main_id AND incident_report_id = :id LIMIT 1'
            );
            $stmt->execute(['main_id' => $mainId, 'id' => $reportId]);
            return $stmt->fetchColumn() !== false;
        } catch (\Throwable $error) {
            // The link table is created on first sales return use; no table means no link.
            return false;
        }
    }

    public function backfillMissingIncidentReportNumbers(): int
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->query(
            "SELECT id FROM incident_reports
             WHERE ir_number IS NULL OR ir_number = ''
             ORDER BY created_at ASC, id ASC"
        );
        $ids = $stmt ? array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []) : [];
        if ($ids === []) {
            return 0;
        }

        $assigned = 0;
        $update = $pdo->prepare('UPDATE incident_reports SET ir_number = :ir_number WHERE id = :id AND (ir_number IS NULL OR ir_number = \'\')');
        foreach ($ids as $id) {
            $irNumber = $this->nextIncidentReportNumber($pdo);
            $update->execute(['ir_number' => $irNumber, 'id' => $id]);
            if ($update->rowCount() > 0) {
                try {
                    $this->incrementIncidentReportSequence($pdo);
                } catch (\Throwable $error) {
                    // Some environments have non-transactional tblnumber_generator (MyISAM + GTID).
                    error_log('Incident Report number generator update failed: ' . $error->getMessage());
                }
                $assigned++;
            }
        }

        return $assigned;
    }

    public function reviewIncidentReport(
        int $mainId,
        int $reviewerUserId,
        string $reviewerName,
        string $reportId,
        string $decision,
        ?string $disposition,
        string $note
    ): array {
        $decision = strtolower(trim($decision));
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new InvalidArgumentException('decision must be approved or rejected');
        }
        if ($decision === 'approved' && !in_array($disposition, ['return_to_stock', 'return_to_factory'], true)) {
            throw new InvalidArgumentException('Approved incidents require return_to_stock or return_to_factory');
        }

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $reportStmt = $pdo->prepare(
                'SELECT * FROM incident_reports WHERE main_id = :main_id AND id = :id LIMIT 1 FOR UPDATE'
            );
            $reportStmt->execute(['main_id' => $mainId, 'id' => $reportId]);
            $report = $reportStmt->fetch(PDO::FETCH_ASSOC);
            if ($report === false) {
                throw new \RuntimeException('Incident report not found');
            }
            if (strtolower((string) ($report['approval_status'] ?? 'pending')) !== 'pending') {
                throw new \RuntimeException('This incident has already been reviewed');
            }

            if ($decision === 'approved') {
                // Case 189: a sales return is processed against the order ref #.
                if ($this->decodeJsonArray($report['related_transactions'] ?? null) === []) {
                    throw new \RuntimeException('Set the order ref # and parts of this incident report before approving the sales return');
                }
                $itemStmt = $pdo->prepare(
                    'SELECT * FROM incident_report_items
                     WHERE main_id = :main_id AND incident_report_id = :incident_report_id
                     ORDER BY id ASC'
                );
                $itemStmt->execute(['main_id' => $mainId, 'incident_report_id' => $reportId]);
                $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
                if ($items === []) {
                    throw new \RuntimeException('Add an affected item before approving a sales return');
                }
                if ($disposition === 'return_to_factory') {
                    foreach ($items as $index => $candidate) {
                        if (
                            trim((string) ($candidate['supplier_id'] ?? '')) !== ''
                            || trim((string) ($candidate['supplier_name'] ?? '')) !== ''
                        ) {
                            continue;
                        }
                        // Case 190/192: items picked from purchase history carry no supplier,
                        // so fill it from the product's supplier list. If none is on file the
                        // return still goes ahead with the supplier left unassigned.
                        $supplier = $this->resolveIncidentItemSupplier($pdo, $candidate);
                        if ($supplier === null) {
                            continue;
                        }
                        $pdo->prepare(
                            'UPDATE incident_report_items SET supplier_id = :supplier_id, supplier_name = :supplier_name
                             WHERE main_id = :main_id AND id = :id'
                        )->execute([
                            'supplier_id' => $supplier['supplier_id'],
                            'supplier_name' => $supplier['supplier_name'],
                            'main_id' => $mainId,
                            'id' => $candidate['id'],
                        ]);
                        $items[$index]['supplier_id'] = $supplier['supplier_id'];
                        $items[$index]['supplier_name'] = $supplier['supplier_name'];
                    }
                }
                $item = $items[0];

                $returnActionId = 'IRA-' . bin2hex(random_bytes(12));
                $actionStmt = $pdo->prepare(<<<'SQL'
INSERT INTO incident_return_actions (
    id, main_id, incident_report_id, contact_id, disposition, status,
    product_id, item_code, part_no, description, quantity,
    supplier_id, supplier_name, authorized_by_user_id,
    authorized_by_name, notes
) VALUES (
    :id, :main_id, :incident_report_id, :contact_id, :disposition, 'authorized',
    :product_id, :item_code, :part_no, :description, :quantity,
    :supplier_id, :supplier_name, :authorized_by_user_id,
    :authorized_by_name, :notes
)
SQL);
                $actionStmt->execute([
                    'id' => $returnActionId,
                    'main_id' => $mainId,
                    'incident_report_id' => $reportId,
                    'contact_id' => (string) $report['contact_id'],
                    'disposition' => $disposition,
                    'product_id' => $item['product_id'] ?? null,
                    'item_code' => $item['item_code'] ?? null,
                    'part_no' => $item['part_no'] ?? null,
                    'description' => (string) ($item['description'] ?? $report['description']),
                    'quantity' => $item['quantity'] ?? null,
                    'supplier_id' => $item['supplier_id'] ?? null,
                    'supplier_name' => $item['supplier_name'] ?? null,
                    'authorized_by_user_id' => $reviewerUserId,
                    'authorized_by_name' => $reviewerName,
                    'notes' => $note !== '' ? $note : null,
                ]);
            }

            $updateStmt = $pdo->prepare(<<<'SQL'
UPDATE incident_reports
SET approval_status = :decision,
    approved_by = :approved_by,
    approval_date = CURRENT_TIMESTAMP(3),
    decision_note = :decision_note,
    updated_at = CURRENT_TIMESTAMP(3)
WHERE main_id = :main_id AND id = :id
SQL);
            $updateStmt->execute([
                'decision' => $decision,
                'approved_by' => $reviewerName,
                'decision_note' => $note !== '' ? $note : null,
                'main_id' => $mainId,
                'id' => $reportId,
            ]);

            $pdo->commit();
            return $this->getIncidentReportById($mainId, $reportId) ?? [];
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    /**
     * Preferred supplier for an incident item: the cheapest active supplier in
     * tblsupplier_cost for the item's inventory record (same ranking as the
     * product page's supplier list). Null when nothing is on file.
     *
     * @return array{supplier_id: string, supplier_name: string}|null
     */
    private function resolveIncidentItemSupplier(PDO $pdo, array $item): ?array
    {
        $itemCode = trim((string) ($item['item_code'] ?? ''));
        $partNo = trim((string) ($item['part_no'] ?? ''));
        if ($itemCode === '' && $partNo === '') {
            return null;
        }

        $sessionStmt = $pdo->prepare(
            $itemCode !== ''
                ? 'SELECT CAST(lsession AS CHAR) FROM tblinventory_item WHERE litemcode = :value ORDER BY lstatus = 1 DESC LIMIT 1'
                : 'SELECT CAST(lsession AS CHAR) FROM tblinventory_item WHERE lpartno = :value ORDER BY lstatus = 1 DESC LIMIT 1'
        );
        $sessionStmt->execute(['value' => $itemCode !== '' ? $itemCode : $partNo]);
        $session = trim((string) ($sessionStmt->fetchColumn() ?: ''));
        if ($session === '') {
            return null;
        }

        $supplierStmt = $pdo->prepare(
            "SELECT
                CAST(sc.lsupplier_id AS CHAR) AS supplier_id,
                COALESCE(NULLIF(s.lcompany, ''), NULLIF(s.lsupplier_remark, ''), NULLIF(sc.lsupplier_name, ''), '') AS supplier_name
             FROM tblsupplier_cost sc
             LEFT JOIN tblsupplier s ON CAST(s.lid AS CHAR) = CAST(sc.lsupplier_id AS CHAR)
             WHERE sc.litemsession = :session
             ORDER BY CAST(COALESCE(s.lstatus, 1) AS SIGNED) = 1 DESC, sc.lcost ASC, sc.lid DESC
             LIMIT 1"
        );
        $supplierStmt->execute(['session' => $session]);
        $row = $supplierStmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $supplierId = trim((string) ($row['supplier_id'] ?? ''));
        $supplierName = trim((string) ($row['supplier_name'] ?? ''));
        if ($supplierId === '' && $supplierName === '') {
            return null;
        }

        return ['supplier_id' => $supplierId, 'supplier_name' => $supplierName];
    }

    private function getOwnerContacts(int $mainId): array
    {
        $sql = <<<SQL
SELECT
    p.lsessionid AS id,
    p.lcompany AS company,
    p.lprovince AS province,
    p.lcity AS city,
    COALESCE(NULLIF(TRIM(CONCAT(a.lfname, ' ', a.llname)), ''), 'Unassigned') AS assignedAgent,
    COALESCE(NULLIF(TRIM(CONCAT(a.lfname, ' ', a.llname)), ''), 'Unassigned') AS salesman,
    COALESCE(p.lverification, '') AS verification,
    CASE
        WHEN (LOWER(COALESCE(p.lprofile_type, '')) LIKE '%prospective%' OR COALESCE(p.lstatus, 1) = 3) AND COALESCE(p.lverification, '') = 'Verified' THEN 'verified_prospect'
        WHEN LOWER(COALESCE(p.lprofile_type, '')) LIKE '%prospective%' OR COALESCE(p.lstatus, 1) = 3 THEN 'prospective'
        WHEN LOWER(COALESCE(p.lactive, '')) LIKE '%inactive%' OR COALESCE(p.lstatus, 1) = 0 THEN 'inactive'
        ELSE 'active'
    END AS status,
    p.llast_transaction AS lastContactDate,
    p.ldatetime AS created_at,
    COALESCE(p.lcredit, 0) AS creditLimit,
    COALESCE(lg_bal.balance, 0) AS balance,
    0 AS is_deleted
FROM tblpatient p
LEFT JOIN tblaccount a ON a.lid = p.lsales_person AND COALESCE(a.lstatus, 0) = 1
LEFT JOIN (
    SELECT lg.lcustomerid, SUM(COALESCE(lg.ldebit, 0) - COALESCE(lg.lcredit, 0)) AS balance
    FROM tblledger lg
    GROUP BY lg.lcustomerid
) lg_bal ON lg_bal.lcustomerid = p.lsessionid
WHERE p.lmain_id = :main_id
  AND COALESCE(p.ldeleted, 0) = 0
ORDER BY p.lid DESC
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['main_id' => $mainId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function getCustomerBaseRows(int $mainId, string $status, string $search, ?int $viewerUserId = null): array
    {
        $viewerAssignmentId = $this->resolveViewerAssignmentId($mainId, $viewerUserId);

        $sql = <<<SQL
SELECT
    p.lsessionid AS id,
    EXISTS (SELECT 1 FROM daily_call_do_not_contact_flags dnc WHERE dnc.main_id = p.lmain_id AND dnc.contact_id = p.lsessionid) AS do_not_contact,
    COALESCE((SELECT dnc.reason FROM daily_call_do_not_contact_flags dnc WHERE dnc.main_id = p.lmain_id AND dnc.contact_id = p.lsessionid LIMIT 1), '') AS do_not_contact_reason,
    p.lcompany AS shop_name,
    COALESCE((
        SELECT old_customer.loldname
        FROM tlbCustomer_Details old_customer
        WHERE old_customer.lsessionid = p.lsessionid
          AND COALESCE(TRIM(old_customer.loldname), '') <> ''
        ORDER BY old_customer.ldate DESC, old_customer.lid DESC
        LIMIT 1
    ), '') AS past_name,
    p.lprovince AS province,
    p.lcity AS city,
    p.lmobile AS mobile,
    p.lphone AS phone,
    cp_first.lc_mobile AS cp_mobile,
    cp_first.lc_phone AS cp_phone,
    NULLIF(TRIM(CONCAT_WS(' ', cp_first.lfname, cp_first.lmname, cp_first.llname)), '') AS contact_person_name,
    p.lterms AS mode_of_payment,
    p.ldelivery_address AS courier,
    p.ldealer_quota AS quota,
    p.ldealer_since AS dealer_since,
    p.ldealer_since AS dealer_price_date,
    NULL AS signage_since,
    COALESCE(p.lpreferred_brand, '') AS preferred_brand,
    p.lprice_group AS code_text,
    p.lprice_group AS dealer_price_group,
    p.ldealer_since AS code_date,
    p.lrefer_by AS source,
    COALESCE(a.lfname, '') AS assigned_to_fname,
    COALESCE(a.llname, '') AS assigned_to_lname,
    CAST(COALESCE(a.lteam, 0) AS SIGNED) AS assigned_agent_team_id,
    COALESCE(agent_team.lteamname, '') AS assigned_agent_team,
    p.ldate_assigned AS assigned_date,
    CAST(COALESCE(p.lsales_team, 0) AS CHAR) AS assigned_team_id,
    COALESCE(team.lteamname, '') AS assigned_team,
    p.lsince AS client_since,
    p.llast_transaction AS last_transaction_date,
    p.ldatetime AS status_date,
    COALESCE(p.lverification, '') AS verification,
    COALESCE(p.ldebt_type, 'Good') AS debt_type,
    COALESCE(p.lstatus, 1) AS customer_status,
    CASE
        WHEN (LOWER(COALESCE(p.lprofile_type, '')) LIKE '%prospective%' OR COALESCE(p.lstatus, 1) = 3) AND COALESCE(p.lverification, '') = 'Verified' THEN 'verified_prospect'
        WHEN LOWER(COALESCE(p.lprofile_type, '')) LIKE '%prospective%' OR COALESCE(p.lstatus, 1) = 3 THEN 'prospective'
        WHEN LOWER(COALESCE(p.lactive, '')) LIKE '%inactive%' OR COALESCE(p.lstatus, 1) = 0 THEN 'inactive'
        ELSE 'active'
    END AS status_label
FROM tblpatient p
LEFT JOIN tblaccount a ON a.lid = p.lsales_person AND COALESCE(a.lstatus, 0) = 1
LEFT JOIN tblteamstaff agent_team ON agent_team.lid = a.lteam AND agent_team.lmain_id = p.lmain_id
LEFT JOIN tblteamstaff team ON team.lid = p.lsales_team AND team.lmain_id = p.lmain_id
LEFT JOIN (
    SELECT cp.lrefno, cp.lfname, cp.lmname, cp.llname, cp.lc_mobile, cp.lc_phone
    FROM tblcontact_person cp
    INNER JOIN (
        SELECT lrefno, MIN(lid) AS min_lid FROM tblcontact_person GROUP BY lrefno
    ) cp_min ON cp_min.lrefno = cp.lrefno AND cp_min.min_lid = cp.lid
) cp_first ON cp_first.lrefno = p.lsessionid
LEFT JOIN (
    SELECT 
        lnew_prospect_id,
        lexisting_prospect_id,
        lcompany_name AS existing_company,
        lcontact_person AS existing_contact_person,
        lphone AS existing_phone,
        lmatching_fields,
        lstatus AS duplicate_status
    FROM tblpatient_duplicate_request
    WHERE lstatus = 'pending'
) duplicate_req ON duplicate_req.lnew_prospect_id = p.lsessionid
WHERE p.lmain_id = :main_id
  AND COALESCE(p.ldeleted, 0) = 0
SQL;
        $params = ['main_id' => $mainId];

        if ($viewerAssignmentId !== null) {
            $sql .= ' AND (
                CAST(COALESCE(p.lsales_person, 0) AS SIGNED) = :viewer_user_id
                OR (
                    CAST(COALESCE(p.lsales_team, 0) AS SIGNED) > 0
                    AND CAST(COALESCE(p.lsales_team, 0) AS SIGNED) = (
                    SELECT CAST(COALESCE(lteam, 0) AS SIGNED) FROM tblaccount WHERE lid = :viewer_team_user_id LIMIT 1
                    )
                )
            )';
            $params['viewer_user_id'] = $viewerAssignmentId;
            $params['viewer_team_user_id'] = $viewerAssignmentId;
        }

        $statusLower = strtolower(trim($status));
        if ($statusLower !== '' && $statusLower !== 'all') {
            if ($statusLower === 'active') {
                $sql .= " AND NOT (LOWER(COALESCE(p.lprofile_type, '')) LIKE '%prospective%')
                          AND NOT (LOWER(COALESCE(p.lactive, '')) LIKE '%inactive%' OR COALESCE(p.lstatus, 1) = 0)";
            } elseif ($statusLower === 'inactive') {
                $sql .= " AND (LOWER(COALESCE(p.lactive, '')) LIKE '%inactive%' OR COALESCE(p.lstatus, 1) = 0)";
            } elseif ($statusLower === 'prospective') {
                $sql .= " AND LOWER(COALESCE(p.lprofile_type, '')) LIKE '%prospective%'";
            }
        }

        if (trim($search) !== '') {
            $sql .= " AND (
                p.lcompany LIKE :search_company
                OR EXISTS (
                    SELECT 1
                    FROM tlbCustomer_Details old_customer
                    WHERE old_customer.lsessionid = p.lsessionid
                      AND COALESCE(old_customer.loldname, '') LIKE :search_old_name
                )
                OR p.lcity LIKE :search_city
                OR p.lprovince LIKE :search_province
                OR p.lmobile LIKE :search_mobile
                OR p.lphone LIKE :search_phone
                OR p.lpatient_code LIKE :search_code
            )";
            $searchValue = '%' . trim($search) . '%';
            $params['search_company'] = $searchValue;
            $params['search_old_name'] = $searchValue;
            $params['search_city'] = $searchValue;
            $params['search_province'] = $searchValue;
            $params['search_mobile'] = $searchValue;
            $params['search_phone'] = $searchValue;
            $params['search_code'] = $searchValue;
        }

        $sql .= ' ORDER BY p.lcompany ASC';

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $assigned = trim(($row['assigned_to_fname'] ?? '') . ' ' . ($row['assigned_to_lname'] ?? ''));
            $row['assigned_to'] = $assigned;
            $row['contact_number'] = (string) ($row['mobile'] ?: $row['phone'] ?: $row['cp_mobile'] ?: $row['cp_phone'] ?: '');
        }

        return $rows;
    }

    private function resolveViewerAssignmentId(int $mainId, ?int $viewerUserId): ?int
    {
        // An omitted viewer means this is the shared Daily Call dataset.
        // An invalid authenticated viewer remains denied by returning 0.
        if ($viewerUserId === null) {
            return null;
        }
        if ($viewerUserId <= 0) {
            return 0;
        }

        $statement = $this->db->pdo()->prepare(
            'SELECT
                CAST(COALESCE(a.ltype, 0) AS SIGNED) AS user_type,
                CAST(COALESCE(a.lteam, 0) AS SIGNED) AS team_id
             FROM tblaccount a
             WHERE a.lid = :viewer_id
               AND (a.lid = :main_id_owner OR a.lmother_id = :main_id_staff)
               AND COALESCE(a.lstatus, 0) = 1
             LIMIT 1'
        );
        $statement->execute([
            'viewer_id' => $viewerUserId,
            'main_id_owner' => $mainId,
            'main_id_staff' => $mainId,
        ]);
        $viewer = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$viewer) {
            return 0;
        }

        $userType = (string) ($viewer['user_type'] ?? '');
        $permissions = (new RolePermissionRepository($this->db))
            ->getActionPermissionsForAccount($mainId, $viewerUserId, (int) $userType);
        if (DailyCallAccessPolicy::canViewAll($permissions, $userType === '1')) {
            // Unfiltered ("see everyone") access is granted only to a master
            // user or to a permitted viewer who actually belongs to a team.
            //
            // Previously a non-master with the "See all records" permission was
            // also unfiltered whenever they had at least one assigned customer.
            // That leaked the whole company book to a plain, team-less agent: customers assigned to another
            // agent and on no team surfaced on their account. A team-less agent
            // must always be scoped to their own assignments, so that branch is
            // gone -- team membership is now the only widening path besides the
            // master role.
            if ($userType === '1'
                || (int) ($viewer['team_id'] ?? 0) > 0
            ) {
                return null;
            }
        }

        return $viewerUserId;
    }

    private function resolveViewerTeamContext(?int $viewerUserId): ?array
    {
        if ($viewerUserId === null || $viewerUserId <= 0) {
            return null;
        }

        $viewerStmt = $this->db->pdo()->prepare(
            'SELECT CAST(COALESCE(ltype, 0) AS SIGNED) AS user_type, CAST(COALESCE(lteam, 0) AS SIGNED) AS team_id
             FROM tblaccount
             WHERE lid = :viewer_id
             LIMIT 1'
        );
        $viewerStmt->execute(['viewer_id' => $viewerUserId]);
        $viewer = $viewerStmt->fetch(PDO::FETCH_ASSOC);
        if (!$viewer) {
            return null;
        }

        $userType = (int) ($viewer['user_type'] ?? 0);
        $viewerTeamId = (int) ($viewer['team_id'] ?? 0);
        if ($userType !== 2 || $viewerTeamId <= 0) {
            return null;
        }

        $teamStmt = $this->db->pdo()->query(
            'SELECT CAST(lid AS SIGNED) AS id, LOWER(TRIM(COALESCE(lteamname, \'\'))) AS name
             FROM tblteamstaff
             ORDER BY lid ASC'
        );
        $teamRows = $teamStmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($teamRows) === 0) {
            return null;
        }

        $teamAId = null;
        $teamBId = null;
        foreach ($teamRows as $team) {
            $id = (int) ($team['id'] ?? 0);
            $name = (string) ($team['name'] ?? '');
            if ($id <= 0) {
                continue;
            }
            if ($teamAId === null && ($name === 'a' || str_starts_with($name, 'a') || str_contains($name, 'alpha') || str_contains($name, 'alpha'))) {
                $teamAId = $id;
            }
            if ($teamBId === null && ($name === 'b' || str_starts_with($name, 'b') || str_contains($name, 'bravo'))) {
                $teamBId = $id;
            }
        }

        $teamIds = array_values(array_map(static fn(array $row): int => (int) ($row['id'] ?? 0), $teamRows));
        $teamIds = array_values(array_filter($teamIds, static fn(int $id): bool => $id > 0));
        sort($teamIds);

        if ($teamAId === null && isset($teamIds[0])) {
            $teamAId = $teamIds[0];
        }
        if ($teamBId === null) {
            foreach ($teamIds as $candidateId) {
                if ($candidateId !== $teamAId) {
                    $teamBId = $candidateId;
                    break;
                }
            }
        }

        if ($teamAId === null || $teamBId === null) {
            return null;
        }

        return [
            'viewer_team_id' => $viewerTeamId,
            'team_a_id' => $teamAId,
            'team_b_id' => $teamBId,
        ];
    }

    private function getPurchaseRows(int $mainId, array $contactIds, ?string $dateFrom = null): array
    {
        if (count($contactIds) === 0) {
            return [];
        }

        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $params = [
            'purchase_invoice_main_id' => $mainId,
            'purchase_receipt_main_id' => $mainId,
        ];
        $filters = [];
        foreach (['invoice', 'receipt'] as $type) {
            $ids = [];
            foreach ($contactIds as $index => $contactId) {
                $key = $type . '_customer_' . $index;
                $ids[] = ':' . $key;
                $params[$key] = $contactId;
            }
            $filter = 'l.lcustomerid IN (' . implode(',', $ids) . ') AND l.ldate < :' . $type . '_date_to';
            $params[$type . '_date_to'] = date('Y-m-d', strtotime('tomorrow'));
            if ($dateFrom !== null && trim($dateFrom) !== '') {
                $filter .= ' AND l.ldate >= :' . $type . '_date_from';
                $params[$type . '_date_from'] = $dateFrom;
            }
            $filters[$type] = $filter;
        }
        $sql = PostedSalesDocumentSql::customerPurchaseDocumentsSql($filters['invoice'], $filters['receipt']);
        $sql .= ' ORDER BY purchase_date DESC, id DESC';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function getInquiryRows(int $mainId, array $contactIds): array
    {
        if (count($contactIds) === 0) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($contactIds), '?'));
        $sixMonthsAgo = date('Y-m-d', strtotime('-6 months'));
        $sql = <<<SQL
SELECT
    inq.lrefno AS id,
    inq.lcustomerid AS contact_id,
    COALESCE(NULLIF(TRIM(CONCAT(COALESCE(current_agent.lfname, ''), ' ', COALESCE(current_agent.llname, ''))), ''), 'Unassigned') AS sales_person,
    inq.lsubmitstat AS status,
    inq.ldate AS sales_date,
    COALESCE(inq.IsCancel, 0) AS is_deleted
FROM tblinquiry inq
LEFT JOIN tblpatient current_customer
    ON current_customer.lmain_id = inq.lmain_id
   AND current_customer.lsessionid = inq.lcustomerid
   AND COALESCE(current_customer.ldeleted, 0) = 0
LEFT JOIN tblaccount current_agent
    ON current_agent.lid = current_customer.lsales_person
   AND COALESCE(current_agent.lstatus, 0) = 1
WHERE inq.lmain_id = ?
  AND inq.lcustomerid IN ({$placeholders})
  AND inq.ldate >= ?
ORDER BY inq.ldate DESC, inq.lid DESC
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $params = array_merge([$mainId], $contactIds, [$sixMonthsAgo]);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function getProfileRows(int $mainId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT CAST(lid AS CHAR) AS id, TRIM(CONCAT(COALESCE(lfname, \'\'), \' \', COALESCE(llname, \'\'))) AS full_name
             FROM tblaccount
             WHERE CAST(COALESCE(lmother_id, 0) AS SIGNED) = :main_id_1 OR CAST(lid AS SIGNED) = :main_id_2'
        );
        $stmt->execute(['main_id_1' => $mainId, 'main_id_2' => $mainId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function getCallLogRows(int $mainId, array $contactIds): array
    {
        if (count($contactIds) === 0) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($contactIds), '?'));
        $threeMonthsAgo = date('Y-m-d', strtotime('-3 months'));
        $sql = <<<SQL
SELECT
    CONCAT('legacy_', cle.lid) AS id,
    cle.lcustomer_id AS contact_id,
    COALESCE(
        NULLIF(TRIM(CONCAT(COALESCE(ua.lfname, ''), ' ', COALESCE(ua.llname, ''))), ''),
        CAST(cl.lsalesman_id AS CHAR)
    ) AS agent_name,
    CASE
        WHEN LOWER(COALESCE(cl.lcall_type, '')) LIKE '%text%' OR LOWER(COALESCE(cl.lcall_type, '')) LIKE '%sms%' THEN 'text'
        ELSE 'call'
    END AS channel,
    cle.lnotes AS notes,
    COALESCE(NULLIF(cle.lstatus, ''), NULLIF(cle.lremarks, ''), 'logged') AS outcome,
    CONCAT(cl.lcall_date, ' 00:00:00') AS occurred_at,
    CASE
        WHEN LOWER(COALESCE(cl.lcall_type, '')) LIKE '%inbound%' THEN 'inbound'
        ELSE 'outbound'
    END AS direction,
    0 AS duration_seconds
FROM tblcall_logs_entry cle
INNER JOIN tblcall_logs cl ON cl.lrefno = cle.lrefno
LEFT JOIN tblaccount ua ON ua.lid = cl.lsalesman_id
WHERE cl.lmain_id = ?
  AND cle.lcustomer_id IN ({$placeholders})
  AND cl.lcall_date >= ?

UNION ALL

SELECT
    CAST(nc.lid AS CHAR) AS id,
    nc.lcustomer_id AS contact_id,
    TRIM(CONCAT(COALESCE(na.lfname, ''), ' ', COALESCE(na.llname, ''))) AS agent_name,
    'call' AS channel,
    '' AS notes,
    CASE
        WHEN nc.lduration_seconds > 0 THEN 'logged'
        ELSE 'missed'
    END AS outcome,
    nc.lcall_timestamp AS occurred_at,
    nc.ldirection AS direction,
    nc.lduration_seconds AS duration_seconds
FROM tblcall_logs_v2 nc
INNER JOIN tblaccount na ON na.lid = nc.lagent_id
WHERE (na.lid = ? OR na.lmother_id = ?)
  AND nc.lcustomer_id IN ({$placeholders})
  AND nc.lcall_timestamp >= ?

ORDER BY occurred_at DESC, id DESC
SQL;

        $stmt = $this->db->pdo()->prepare($sql);
        $params = array_merge([$mainId], $contactIds, [$threeMonthsAgo], [$mainId, $mainId], $contactIds, [$threeMonthsAgo . ' 00:00:00']);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function getCustomerMetrics(int $mainId, array $contactIds): array
    {
        $result = [];
        if (count($contactIds) === 0) {
            return $result;
        }

        $placeholders = implode(',', array_fill(0, count($contactIds), '?'));
        $ledgerSql = <<<SQL
SELECT
    lg.lcustomerid AS contact_id,
    SUM(COALESCE(lg.ldebit, 0) - COALESCE(lg.lcredit, 0)) AS outstanding_balance,
    DATE(MIN(CASE
        WHEN LOWER(TRIM(COALESCE(lg.ltype, ''))) = 'debit'
         AND LOWER(TRIM(COALESCE(lg.lref_name, ''))) IN ('invoice', 'order slip', 'order_slip')
        THEN lg.ldatetime
    END)) AS first_purchase_date,
    DATE(MAX(CASE
        WHEN LOWER(TRIM(COALESCE(lg.ltype, ''))) = 'debit'
         AND LOWER(TRIM(COALESCE(lg.lref_name, ''))) IN ('invoice', 'order slip', 'order_slip')
        THEN lg.ldatetime
    END)) AS last_purchase_date
FROM tblledger lg
WHERE lg.lcustomerid IN ({$placeholders})
GROUP BY lg.lcustomerid
SQL;
        $stmt = $this->db->pdo()->prepare($ledgerSql);
        $stmt->execute($contactIds);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $result[(string) $row['contact_id']] = [
                'outstanding_balance' => (float) ($row['outstanding_balance'] ?? 0),
                'average_monthly_purchase' => 0.0,
                'first_purchase_date' => (string) ($row['first_purchase_date'] ?? ''),
                'last_purchase_date' => (string) ($row['last_purchase_date'] ?? ''),
            ];
        }

        $twelveMonthsAgo = date('Y-m-01', strtotime('-12 months'));
        $avgSql = <<<SQL
SELECT
    monthly.customer_id AS contact_id,
    AVG(monthly.month_total) AS average_monthly_purchase
FROM (
    SELECT
        tr.lcustomerid AS customer_id,
        DATE_FORMAT(tr.ldate, '%Y-%m') AS ym,
        SUM(COALESCE(NULLIF(tr.lamount, 0), (
            SELECT SUM(COALESCE(it.lprice, 0) * COALESCE(it.lqty, 0))
            FROM tbltransaction_item it
            WHERE it.lrefno = tr.lrefno AND COALESCE(it.lcancel, 0) = 0
        ), 0)) AS month_total
    FROM tbltransaction tr
    WHERE tr.lmain_id = ?
      AND tr.lcustomerid IN ({$placeholders})
      AND COALESCE(tr.lcancel, 0) = 0
      AND COALESCE(tr.lsubmitstat, '') IN ('Approved', 'Posted', 'Submitted')
      AND tr.ldate >= ?
    GROUP BY tr.lcustomerid, DATE_FORMAT(tr.ldate, '%Y-%m')
) monthly
GROUP BY monthly.customer_id
SQL;
        $avgStmt = $this->db->pdo()->prepare($avgSql);
        $avgStmt->execute(array_merge([$mainId], $contactIds, [$twelveMonthsAgo]));
        $avgRows = $avgStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($avgRows as $row) {
            $contactId = (string) ($row['contact_id'] ?? '');
            if ($contactId === '') {
                continue;
            }
            if (!isset($result[$contactId])) {
                $result[$contactId] = [
                    'outstanding_balance' => 0.0,
                    'average_monthly_purchase' => 0.0,
                    'first_purchase_date' => '',
                    'last_purchase_date' => '',
                ];
            }
            $result[$contactId]['average_monthly_purchase'] = (float) ($row['average_monthly_purchase'] ?? 0);
        }

        return $result;
    }

    private function computeCurrentMonthOrder(array $purchaseRows): float
    {
        return $this->computeMonthOrder($purchaseRows, date('Y-m-01'));
    }

    private function computeMonthOrder(array $purchaseRows, string $monthStart): float
    {
        $month = date('Y-m', strtotime($monthStart));
        $sum = 0.0;
        foreach ($purchaseRows as $row) {
            $date = (string) ($row['purchase_date'] ?? '');
            if ($date === '' || strpos($date, $month) !== 0) {
                continue;
            }
            $sum += (float) ($row['total_amount'] ?? 0);
        }
        return $sum;
    }

    private function resolveDailyCallStatus(float $monthlyOrder, string $legacyStatus): string
    {
        if ($monthlyOrder > 0) {
            return 'active';
        }

        $status = strtolower(trim($legacyStatus));
        if ($status === 'prospective' || $status === 'verified_prospect') {
            return $status;
        }
        return 'inactive';
    }

    private function normalizeDateOrDefault(string $value, string $fallback): string
    {
        $trimmed = trim($value);
        $ts = strtotime($trimmed);
        if ($trimmed === '' || $ts === false) {
            return $fallback;
        }
        return date('Y-m-d', $ts);
    }

    private function cleanDisplayText(mixed $value, string $fallback = ''): string
    {
        $trimmed = trim((string) $value);
        if ($trimmed === '' || strtolower($trimmed) === 'null' || strtolower($trimmed) === 'undefined') {
            return $fallback;
        }
        return $trimmed;
    }

    private function computeWeeklyRangeTotals(array $purchaseRows): array
    {
        $buckets = $this->getWeeklyRangeBuckets();
        $totals = array_fill(0, count($buckets), 0.0);

        foreach ($purchaseRows as $row) {
            $dateText = (string) ($row['purchase_date'] ?? '');
            if ($dateText === '') {
                continue;
            }
            $ts = strtotime($dateText);
            if ($ts === false) {
                continue;
            }
            $year = (int) date('Y', $ts);
            $month = (int) date('n', $ts) - 1;
            $day = (int) date('j', $ts);
            $amt = (float) ($row['total_amount'] ?? 0);

            foreach ($buckets as $index => $bucket) {
                if ($year !== $bucket['year'] || $month !== $bucket['month']) {
                    continue;
                }
                if ($day >= $bucket['startDay'] && $day <= $bucket['endDay']) {
                    $totals[$index] += $amt;
                }
            }
        }

        return array_map(static fn(float $v): float => round($v, 2), $totals);
    }

    private function buildDailyActivity(array $logs): array
    {
        $map = [];
        foreach ($logs as $log) {
            $occurred = (string) ($log['occurred_at'] ?? '');
            if ($occurred === '') {
                continue;
            }
            $ts = strtotime($occurred);
            if ($ts === false) {
                continue;
            }
            $key = date('Y-m-d', $ts);
            $channel = strtolower((string) ($log['channel'] ?? 'call'));
            $activityType = $channel === 'text' ? 'text' : 'call';
            $notes = trim((string) ($log['notes'] ?? ''));
            $isSalesAgentReport = str_starts_with($notes, '[Sales Agent Report]');
            $mapKey = $isSalesAgentReport
                ? $key . '-report-' . (string) ($log['id'] ?? count($map))
                : $key;

            if (!isset($map[$mapKey])) {
                $map[$mapKey] = [
                    'id' => (string) ($log['id'] ?? '') . '-' . $key,
                    'contact_id' => (string) ($log['contact_id'] ?? ''),
                    'activity_date' => $key,
                    'activity_type' => $activityType,
                    'activity_count' => 1,
                    'notes' => $notes !== '' ? $notes : null,
                    'agent_name' => trim((string) ($log['agent_name'] ?? '')),
                ];
                continue;
            }

            $map[$mapKey]['activity_count'] = ((int) $map[$mapKey]['activity_count']) + 1;
            $map[$mapKey]['activity_type'] = ($map[$mapKey]['activity_type'] === 'call' || $activityType === 'call') ? 'call' : 'text';
            if (($map[$mapKey]['notes'] ?? null) === null && $notes !== '') {
                $map[$mapKey]['notes'] = $notes;
            }
            if (($map[$mapKey]['agent_name'] ?? '') === '') {
                $map[$mapKey]['agent_name'] = trim((string) ($log['agent_name'] ?? ''));
            }
        }

        $rows = array_values($map);
        usort($rows, static fn(array $a, array $b) => strcmp((string) $b['activity_date'], (string) $a['activity_date']));
        return $rows;
    }

    private function getWeeklyRangeBuckets(): array
    {
        $year = (int) date('Y');
        $month = (int) date('n') - 1;
        $daysInMonth = (int) date('t');

        $buckets = [];
        $rangeStart = null;

        for ($day = 1; $day <= $daysInMonth; $day++) {
            $ts = strtotime(sprintf('%d-%02d-%02d', $year, $month + 1, $day));
            $dow = (int) date('w', $ts);
            $isSunday = $dow === 0;
            $isSaturday = $dow === 6;

            if ($isSunday) {
                if ($rangeStart !== null) {
                    $buckets[] = [
                        'startDay' => $rangeStart,
                        'endDay' => $day - 1,
                        'month' => $month,
                        'year' => $year,
                    ];
                    $rangeStart = null;
                }
                continue;
            }

            if ($rangeStart === null) {
                $rangeStart = $day;
            }

            if ($isSaturday || $day === $daysInMonth) {
                $buckets[] = [
                    'startDay' => $rangeStart,
                    'endDay' => $day,
                    'month' => $month,
                    'year' => $year,
                ];
                $rangeStart = null;
            }
        }

        return $buckets;
    }

    private function normalizePreferredBrand(string $value): string
    {
        $normalized = strtolower(trim($value));
        if ($normalized === 'ishinomoto') {
            return 'Ishinomoto';
        }
        if ($normalized === 'others' || $normalized === 'other') {
            return 'Others';
        }

        return '';
    }

    private function formatDateText(?string $value): string
    {
        $trimmed = trim((string) $value);
        if ($trimmed === '' || $trimmed === '0000-00-00' || $trimmed === '1970-01-01') {
            return '—';
        }
        $ts = strtotime($trimmed);
        if ($ts === false) {
            return '—';
        }
        return date('M j, Y', $ts);
    }

    private function formatCodeDate(?string $codeText, ?string $codeDate): string
    {
        $trimmedText = trim((string) $codeText);
        $formattedDate = $this->formatDateText($codeDate);

        if ($trimmedText !== '' && $formattedDate !== '—') {
            return $trimmedText . ' (' . $formattedDate . ')';
        }
        if ($trimmedText !== '') {
            return $trimmedText;
        }
        if ($formattedDate !== '—') {
            return $formattedDate;
        }
        return '—';
    }

    private function getTransactionItemsByRefnos(array $refnos): array
    {
        if (count($refnos) === 0) {
            return [];
        }

        $sqlTemplate = <<<'SQL'
SELECT
    it.lrefno AS refno,
    COALESCE(NULLIF(it.ldesc, ''), NULLIF(it.lname, ''), NULLIF(it.lpartno, ''), NULLIF(it.litemcode, ''), 'Item') AS item_name,
    COALESCE(it.lqty, 0) AS qty,
    COALESCE(it.lprice, 0) AS price
FROM tbltransaction_item it
WHERE it.lrefno IN (__REFNO_PLACEHOLDERS__)
  AND COALESCE(it.lcancel, 0) = 0
ORDER BY it.lid ASC
SQL;
        $grouped = [];
        foreach (array_chunk($refnos, 500) as $refnoChunk) {
            $placeholders = implode(',', array_fill(0, count($refnoChunk), '?'));
            $sql = str_replace('__REFNO_PLACEHOLDERS__', $placeholders, $sqlTemplate);
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute($refnoChunk);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $ref = (string) ($row['refno'] ?? '');
                if ($ref === '') {
                    continue;
                }
                if (!isset($grouped[$ref])) {
                    $grouped[$ref] = [];
                }
                $grouped[$ref][] = [
                    'name' => (string) ($row['item_name'] ?? 'Item'),
                    'quantity' => (float) ($row['qty'] ?? 0),
                    'price' => (float) ($row['price'] ?? 0),
                ];
            }
        }

        return $grouped;
    }

    private function getInquiryItemsByRefnos(array $refnos): array
    {
        if (count($refnos) === 0) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($refnos), '?'));
        $sql = <<<SQL
SELECT
    ii.linq_refno AS refno,
    COALESCE(NULLIF(ii.ldesc, ''), NULLIF(ii.lpartno, ''), NULLIF(ii.litem_code, ''), 'Item') AS item_name,
    COALESCE(ii.lqty, 0) AS qty,
    COALESCE(ii.lprice, 0) AS price,
    COALESCE(ii.lremark, '') AS remark,
    COALESCE(ii.lpartno, '') AS part_no,
    COALESCE(ii.litem_code, '') AS item_code,
    COALESCE(ii.ldesc, '') AS description
FROM tblinquiry_item ii
WHERE ii.linq_refno IN ({$placeholders})
ORDER BY ii.lid ASC
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($refnos);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $grouped = [];
        foreach ($rows as $row) {
            $ref = (string) ($row['refno'] ?? '');
            if ($ref === '') {
                continue;
            }
            if (!isset($grouped[$ref])) {
                $grouped[$ref] = [];
            }
            $grouped[$ref][] = [
                'name' => (string) ($row['item_name'] ?? 'Item'),
                'quantity' => (float) ($row['qty'] ?? 0),
                'price' => (float) ($row['price'] ?? 0),
                'remark' => (string) ($row['remark'] ?? ''),
                'partNo' => (string) ($row['part_no'] ?? ''),
                'itemCode' => (string) ($row['item_code'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
            ];
        }

        return $grouped;
    }

    private function normalizePaymentStatus(string $value): string
    {
        $v = strtolower(trim($value));
        if ($v === 'paid' || $v === 'payment' || $v === 'fully paid') {
            return 'paid';
        }
        if ($v === 'overdue' || $v === 'past due') {
            return 'overdue';
        }
        return 'pending';
    }

    private function mapApprovalStatus(string $value): string
    {
        $v = strtolower(trim($value));
        if (str_contains($v, 'approved') || str_contains($v, 'posted') || str_contains($v, 'submit')) {
            return 'approved';
        }
        if (str_contains($v, 'cancel') || str_contains($v, 'reject')) {
            return 'rejected';
        }
        return 'pending';
    }

    private function mapIssueType(string $type, string $status): string
    {
        $v = strtolower(trim($type . ' ' . $status));
        if (str_contains($v, 'product') || str_contains($v, 'item') || str_contains($v, 'quality')) {
            return 'product_quality';
        }
        if (str_contains($v, 'deliver') || str_contains($v, 'ship') || str_contains($v, 'courier')) {
            return 'delivery';
        }
        if (str_contains($v, 'service') || str_contains($v, 'call') || str_contains($v, 'follow')) {
            return 'service_quality';
        }
        return 'other';
    }

    private function mapIncidentStatus(string $value): string
    {
        $v = strtolower(trim($value));
        if (str_contains($v, 'resolved') || str_contains($v, 'approved') || str_contains($v, 'done')) {
            return 'approved';
        }
        if (str_contains($v, 'reject') || str_contains($v, 'cancel')) {
            return 'rejected';
        }
        return 'pending';
    }

    /**
     * Get call logs for a specific contact
     * Replaces Supabase call_logs table queries
     */
    public function getCallLogs(int $mainId, string $contactId, ?string $fromDate = null, ?string $toDate = null): array
    {
        $sql = <<<SQL
SELECT
    CONCAT('legacy_', cle.lid) AS id,
    CAST(cle.lcustomer_id AS CHAR) AS contact_id,
    COALESCE(
        NULLIF(TRIM(CONCAT(COALESCE(ua.lfname, ''), ' ', COALESCE(ua.llname, ''))), ''),
        CAST(cl.lsalesman_id AS CHAR)
    ) AS agent_name,
    CONCAT(cl.lcall_date, ' 00:00:00') AS occurred_at,
    CASE
        WHEN LOWER(COALESCE(cl.lcall_type, '')) LIKE '%text%' OR LOWER(COALESCE(cl.lcall_type, '')) LIKE '%sms%' THEN 'text'
        ELSE 'call'
    END AS channel,
    CASE
        WHEN LOWER(COALESCE(cl.lcall_type, '')) LIKE '%inbound%' THEN 'inbound'
        ELSE 'outbound'
    END AS direction,
    0 AS duration_seconds,
    cle.lnotes AS notes,
    COALESCE(NULLIF(cle.lstatus, ''), NULLIF(cle.lremarks, ''), 'logged') AS outcome,
    NULL AS next_action,
    NULL AS next_action_due
FROM tblcall_logs_entry cle
INNER JOIN tblcall_logs cl ON cl.lrefno = cle.lrefno
LEFT JOIN tblaccount ua ON CAST(ua.lid AS CHAR) = CAST(cl.lsalesman_id AS CHAR)
WHERE CAST(cl.lmain_id AS CHAR) = :main_id
  AND CAST(cle.lcustomer_id AS CHAR) = :contact_id
SQL;

        $params = [
            'main_id' => $mainId,
            'contact_id' => $contactId,
        ];

        if ($fromDate !== null && $fromDate !== '') {
            $sql .= ' AND cl.lcall_date >= :from_date';
            $params['from_date'] = substr($fromDate, 0, 10);
        }

        if ($toDate !== null && $toDate !== '') {
            $sql .= ' AND cl.lcall_date <= :to_date';
            $params['to_date'] = substr($toDate, 0, 10);
        }

        $sql .= <<<SQL

UNION ALL

SELECT
    CAST(nc.lid AS CHAR) AS id,
    CAST(nc.lcustomer_id AS CHAR) AS contact_id,
    TRIM(CONCAT(COALESCE(na.lfname, ''), ' ', COALESCE(na.llname, ''))) AS agent_name,
    nc.lcall_timestamp AS occurred_at,
    'call' AS channel,
    nc.ldirection AS direction,
    nc.lduration_seconds AS duration_seconds,
    '' AS notes,
    CASE
        WHEN nc.lduration_seconds > 0 THEN 'logged'
        ELSE 'missed'
    END AS outcome,
    NULL AS next_action,
    NULL AS next_action_due
FROM tblcall_logs_v2 nc
INNER JOIN tblaccount na ON na.lid = nc.lagent_id
WHERE (na.lid = :main_id_2 OR na.lmother_id = :main_id_3)
  AND CAST(nc.lcustomer_id AS CHAR) = :contact_id_2
SQL;

        $params['main_id_2'] = $mainId;
        $params['main_id_3'] = $mainId;
        $params['contact_id_2'] = $contactId;

        if ($fromDate !== null && $fromDate !== '') {
            $sql .= ' AND nc.lcall_timestamp >= :from_date_2';
            $params['from_date_2'] = substr($fromDate, 0, 10) . ' 00:00:00';
        }

        if ($toDate !== null && $toDate !== '') {
            $sql .= ' AND nc.lcall_timestamp <= :to_date_2';
            $params['to_date_2'] = substr($toDate, 0, 10) . ' 23:59:59';
        }

        $sql .= ' ORDER BY occurred_at DESC, id DESC';

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function getCallLogById(int $mainId, int $logId): ?array
    {
        $sql = <<<SQL
SELECT
    CAST(cle.lid AS CHAR) AS id,
    CAST(cle.lcustomer_id AS CHAR) AS contact_id,
    COALESCE(
        NULLIF(TRIM(CONCAT(COALESCE(ua.lfname, ''), ' ', COALESCE(ua.llname, ''))), ''),
        CAST(cl.lsalesman_id AS CHAR)
    ) AS agent_name,
    CONCAT(cl.lcall_date, ' 00:00:00') AS occurred_at,
    CASE
        WHEN LOWER(COALESCE(cl.lcall_type, '')) LIKE '%text%' OR LOWER(COALESCE(cl.lcall_type, '')) LIKE '%sms%' THEN 'text'
        ELSE 'call'
    END AS channel,
    'outbound' AS direction,
    0 AS duration_seconds,
    cle.lnotes AS notes,
    COALESCE(NULLIF(cle.lstatus, ''), NULLIF(cle.lremarks, ''), 'logged') AS outcome,
    NULL AS next_action,
    NULL AS next_action_due
FROM tblcall_logs_entry cle
INNER JOIN tblcall_logs cl ON cl.lrefno = cle.lrefno
LEFT JOIN tblaccount ua ON CAST(ua.lid AS CHAR) = CAST(cl.lsalesman_id AS CHAR)
WHERE CAST(cl.lmain_id AS CHAR) = :main_id
  AND cle.lid = :log_id
LIMIT 1
SQL;

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'main_id' => $mainId,
            'log_id' => $logId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    private function getCustomerLogById(int $mainId, int $logId): ?array
    {
        $sql = <<<SQL
SELECT
    CAST(cl.lid AS CHAR) AS id,
    CAST(cl.lcustomer_id AS CHAR) AS contact_id,
    CASE
        WHEN LOWER(COALESCE(cl.ltype, 'note')) = 'status' THEN 'Status'
        ELSE 'Note'
    END AS entry_type,
    CASE
        WHEN TRIM(COALESCE(cl.ltopic, '')) = '' THEN 'Sales'
        ELSE cl.ltopic
    END AS topic,
    COALESCE(NULLIF(cl.lstatus, ''), 'Note') AS status,
    cl.lnotes AS note,
    cl.promisetopay AS promise_to_pay,
    cl.comments AS comments,
    NULLIF(cl.lfile, '') AS attachment,
    cl.ldatetime AS occurred_at,
    CAST(cl.luser AS CHAR) AS created_by,
    COALESCE(
        NULLIF(TRIM(CONCAT(COALESCE(ua.lfname, ''), ' ', COALESCE(ua.llname, ''))), ''),
        CAST(cl.luser AS CHAR)
    ) AS created_by_name
FROM tblcustomer_logs cl
LEFT JOIN tblaccount ua ON CAST(ua.lid AS CHAR) = CAST(cl.luser AS CHAR)
WHERE cl.lmain_id = :main_id
  AND cl.lid = :log_id
LIMIT 1
SQL;

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'main_id' => $mainId,
            'log_id' => $logId,
        ]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    private function getIncidentReportById(int $mainId, string $reportId): ?array
    {
        $stmt = $this->db->pdo()->prepare(<<<'SQL'
SELECT
    ir.id,
    ir.ir_number,
    'incident_report' AS record_source,
    ir.contact_id,
    ir.report_date,
    ir.report_time,
    ir.incident_date,
    ir.incident_time,
    ir.issue_type,
    ir.subject,
    ir.description,
    ir.reported_by,
    ir.done_by,
    ir.attachments,
    ir.related_transactions,
    ir.approval_status,
    ir.approved_by,
    ir.approval_date,
    ir.decision_note,
    ir.notes,
    (ir.approval_status = 'pending' AND ir.created_at >= NOW() - INTERVAL 24 HOUR) AS message_editable,
    iri.product_id,
    iri.item_code,
    iri.part_no,
    iri.description AS item_description,
    iri.quantity AS affected_quantity,
    iri.supplier_id,
    iri.supplier_name,
    ira.id AS return_action_id,
    ira.disposition AS return_disposition,
    ira.status AS return_action_status,
    ira.authorized_by_name,
    ira.authorized_at,
    (
      SELECT COUNT(*) FROM incident_reports customer_incidents
      WHERE customer_incidents.main_id = ir.main_id
        AND customer_incidents.contact_id = ir.contact_id
    ) AS customer_incident_count,
    (
      SELECT COUNT(DISTINCT matching_items.incident_report_id)
      FROM incident_report_items matching_items
      WHERE matching_items.main_id = ir.main_id
        AND (
          (NULLIF(iri.product_id, '') IS NOT NULL AND matching_items.product_id = iri.product_id)
          OR (NULLIF(iri.part_no, '') IS NOT NULL AND matching_items.part_no = iri.part_no)
          OR (NULLIF(iri.item_code, '') IS NOT NULL AND matching_items.item_code = iri.item_code)
        )
    ) AS item_incident_count
FROM incident_reports ir
LEFT JOIN incident_report_items iri
  ON iri.main_id = ir.main_id AND iri.incident_report_id = ir.id
 AND iri.id = (
    SELECT MIN(first_item.id) FROM incident_report_items first_item
    WHERE first_item.main_id = ir.main_id AND first_item.incident_report_id = ir.id
 )
LEFT JOIN incident_return_actions ira
  ON ira.main_id = ir.main_id AND ira.incident_report_id = ir.id
WHERE ir.main_id = :main_id AND ir.id = :id
ORDER BY iri.id ASC
LIMIT 1
SQL);
        $stmt->execute(['main_id' => $mainId, 'id' => $reportId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $row['attachments'] = $this->decodeJsonArray($row['attachments'] ?? null);
        $row['related_transactions'] = $this->decodeJsonArray($row['related_transactions'] ?? null);
        $row['customer_incident_count'] = (int) ($row['customer_incident_count'] ?? 0);
        $row['item_incident_count'] = (int) ($row['item_incident_count'] ?? 0);
        $row['message_editable'] = (int) ($row['message_editable'] ?? 0) === 1;
        $row['items'] = $this->incidentOrders()->itemsForReports($mainId, [$reportId])[$reportId] ?? [];
        $row['explanations'] = $this->incidentExplanations()->forReports($mainId, [$reportId])[$reportId] ?? [];
        $row['return_action'] = !empty($row['return_action_id']) ? [
            'id' => (string) $row['return_action_id'],
            'disposition' => (string) ($row['return_disposition'] ?? ''),
            'status' => (string) ($row['return_action_status'] ?? ''),
            'authorized_by_name' => (string) ($row['authorized_by_name'] ?? ''),
            'authorized_at' => (string) ($row['authorized_at'] ?? ''),
        ] : null;
        unset(
            $row['return_action_id'],
            $row['return_disposition'],
            $row['return_action_status'],
            $row['authorized_by_name'],
            $row['authorized_at']
        );
        return $row;
    }

    private function decodeJsonArray(mixed $value): array
    {
        if (is_array($value)) {
            return array_values($value);
        }
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? array_values($decoded) : [];
    }

    private function normalizeDate(mixed $value, string $field): string
    {
        $text = trim((string) $value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidArgumentException("{$field} must use YYYY-MM-DD format");
        }
        return $date->format('Y-m-d');
    }

    private function normalizeTime(mixed $value, string $field): string
    {
        $text = trim((string) $value);
        $time = DateTimeImmutable::createFromFormat('!H:i', $text)
            ?: DateTimeImmutable::createFromFormat('!H:i:s', $text);
        $errors = DateTimeImmutable::getLastErrors();
        if ($time === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new InvalidArgumentException("{$field} must use HH:MM format");
        }
        return $time->format('H:i:s');
    }

    private function incidentReportSequenceMax(?PDO $pdo = null): int
    {
        $conn = $pdo ?? $this->db->pdo();
        $stmt = $conn->prepare(
            'SELECT CAST(COALESCE(MAX(lmax_no), 0) AS SIGNED) AS max_no
             FROM tblnumber_generator
             WHERE ltransaction_type = :type'
        );
        $stmt->execute(['type' => 'Incident Report']);
        return (int) ($stmt->fetchColumn() ?: 0);
    }

    private function nextIncidentReportNumber(?PDO $pdo = null): string
    {
        $seq = $this->incidentReportSequenceMax($pdo) + 1;
        return sprintf('IR-%s%s', date('y'), str_pad((string) $seq, 2, '0', STR_PAD_LEFT));
    }

    private function incrementIncidentReportSequence(?PDO $pdo = null): void
    {
        $conn = $pdo ?? $this->db->pdo();
        $next = $this->incidentReportSequenceMax($conn) + 1;
        $insert = $conn->prepare(
            'INSERT INTO tblnumber_generator (ltransaction_type, lmax_no) VALUES (:type, :max_no)'
        );
        $insert->execute([
            'type' => 'Incident Report',
            'max_no' => $next,
        ]);
    }

    /**
     * Get return/LBC RTO records for a specific contact
     * Replaces Supabase lbc_rto_records and sales_returns table queries
     * Uses tblcredit_memo (sales returns) table
     */
    public function getReturnRecords(int $mainId, string $contactId): array
    {
        // Get from credit_memo (sales returns) table
        $sql = <<<SQL
SELECT
    CAST(cm.lrefno AS CHAR) AS id,
    CAST(cm.lcustomer AS CHAR) AS contact_id,
    cm.ldate AS date,
    COALESCE(cm.ltrackno, CONCAT('RTO-', SUBSTRING(cm.lrefno, 1, 8))) AS tracking_number,
    COALESCE(cm.lremark, 'Return to origin') AS reason,
    CASE
        WHEN cm.lstatus = 'Processed' OR cm.lstatus = 'processed' THEN 'resolved'
        WHEN cm.lstatus = 'Cancelled' OR cm.lstatus = 'cancelled' THEN 'cancelled'
        ELSE 'pending'
    END AS status,
    COALESCE(cm.lnote, '') AS notes
FROM tblcredit_memo cm
WHERE cm.lmainid = :main_id
  AND CAST(cm.lcustomer AS CHAR) = :contact_id
ORDER BY cm.ldate DESC, cm.lid DESC
SQL;

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'main_id' => $mainId,
            'contact_id' => $contactId,
        ]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function getRecentOwnerMessages(int $viewerUserId): array
    {
        return [];
    }

    private function hasTable(string $tableName): bool
    {
        try {
            $stmt = $this->db->pdo()->prepare(
                'SELECT 1 FROM INFORMATION_SCHEMA.TABLES
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name LIMIT 1'
            );
            $stmt->execute(['table_name' => $tableName]);
            return (bool) $stmt->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
    }
}
