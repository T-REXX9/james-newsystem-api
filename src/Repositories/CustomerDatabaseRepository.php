<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Support\AccountingReadGuard;
use App\Support\AuditTrailWriter;
use App\Support\DiscountTrail;
use App\Support\CustomerLedgerCalculator;
use App\Support\PhoneNumberNormalizer;
use App\Support\RecordImageValidator;
use DateTimeImmutable;
use PDO;
use RuntimeException;

final class CustomerDatabaseRepository
{
    private const DEFAULT_VAT_TYPE = 'Zero-Rated';
    private const CUSTOMER_PHONE_MAX_LENGTH = 15;
    private ?bool $hasCustomerDiscountCodeColumn = null;
    private ?bool $hasCustomerDeliveryAddressesTable = null;

    public function setCustomerStar(int $mainId, int $userId, string $sessionId, bool $isStarred): array
    {
        $sessionId = trim($sessionId);
        if ($mainId <= 0 || $userId <= 0 || $sessionId === '') {
            throw new RuntimeException('Customer and user are required');
        }
        $pdo = $this->db->pdo();
        $exists = $pdo->prepare('SELECT 1 FROM tblpatient WHERE lmain_id = :main_id AND lsessionid = :session_id AND COALESCE(ldeleted, 0) = 0 LIMIT 1');
        $exists->execute(['main_id' => $mainId, 'session_id' => $sessionId]);
        if (!$exists->fetchColumn()) {
            throw new RuntimeException('Customer not found');
        }
        $stmt = $pdo->prepare(
            'INSERT INTO tblpatient_stars (lmain_id, lsessionid, lis_starred, lupdated_by)
             VALUES (:main_id, :session_id, :is_starred, :updated_by)
             ON DUPLICATE KEY UPDATE lis_starred = VALUES(lis_starred), lupdated_by = VALUES(lupdated_by)'
        );
        $stmt->execute(['main_id' => $mainId, 'session_id' => $sessionId, 'is_starred' => $isStarred ? 1 : 0, 'updated_by' => $userId]);
        return ['session_id' => $sessionId, 'is_starred' => $isStarred];
    }

    /** @return array<int, string> */
    public function listStarredCustomerIds(int $mainId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT s.lsessionid
             FROM tblpatient_stars s
             INNER JOIN tblpatient p ON p.lmain_id = s.lmain_id AND p.lsessionid = s.lsessionid
             WHERE s.lmain_id = :main_id AND s.lis_starred = 1 AND COALESCE(p.ldeleted, 0) = 0
             ORDER BY s.lsessionid ASC'
        );
        $stmt->execute(['main_id' => $mainId]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return array<int, array{customer_id: string, identifiers: list<string>}> */
    public function listCustomerIdentifiers(int $mainId): array
    {
        $stmt = $this->db->pdo()->prepare(<<<'SQL'
SELECT
    p.lsessionid AS customer_id,
    COALESCE(p.lstatus, 1) AS customer_status,
    COALESCE(p.lprofile_type, '') AS profile_type,
    COALESCE(p.lverification, '') AS verification,
    COALESCE(p.ldebt_type, 'Good') AS debt_type,
    NULLIF(LEAST(
        COALESCE(ledger.first_purchase_date, '9999-12-31'),
        COALESCE(transaction_sales.first_purchase_date, '9999-12-31'),
        COALESCE(sales_report.first_purchase_date, '9999-12-31')
    ), '9999-12-31') AS first_purchase_date,
    EXISTS (
        SELECT 1 FROM daily_call_do_not_contact_flags dnc
        WHERE dnc.main_id = p.lmain_id AND dnc.contact_id = p.lsessionid
    ) AS do_not_call
FROM tblpatient p
LEFT JOIN (
    SELECT lmainid, lcustomerid, MIN(DATE(ldatetime)) AS first_purchase_date
    FROM tblledger
    WHERE lmainid = :ledger_main_id
      AND LOWER(TRIM(COALESCE(ltype, ''))) = 'debit'
      AND LOWER(TRIM(COALESCE(lref_name, ''))) IN ('invoice', 'order slip', 'order_slip')
      AND COALESCE(ldebit, 0) > 0
      AND ldatetime < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
    GROUP BY lmainid, lcustomerid
) ledger ON ledger.lmainid = p.lmain_id AND ledger.lcustomerid = p.lsessionid
LEFT JOIN (
    SELECT lmain_id, lcustomerid, MIN(DATE(ldate)) AS first_purchase_date
    FROM tbltransaction
    WHERE lmain_id = :transaction_main_id
      AND ldate < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
      AND COALESCE(lcancel, 0) = 0
      AND COALESCE(lsubmitstat, '') IN ('Approved', 'Posted', 'Submitted')
      AND COALESCE(invoice_refno, '') = ''
      AND COALESCE(ldr_refno, '') = ''
      AND COALESCE(NULLIF(lamount, 0), 0) > 0
    GROUP BY lmain_id, lcustomerid
) transaction_sales ON transaction_sales.lmain_id = p.lmain_id AND transaction_sales.lcustomerid = p.lsessionid
LEFT JOIN (
    SELECT lmain_id, customer_id, MIN(sale_date) AS first_purchase_date
    FROM (
        SELECT lmain_id, lcustomerid AS customer_id, DATE(ldate) AS sale_date
        FROM tblinvoice_list
        WHERE lmain_id = :invoice_main_id
          AND COALESCE(NULLIF(TRIM(lcancel), ''), '0') = '0'
          AND COALESCE(lcancel_invoice, 0) = 0
          AND LOWER(COALESCE(lstatus, '')) <> 'cancelled'
          AND ldate < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
          AND COALESCE(lcustomerid, '') <> ''
        UNION ALL
        SELECT lmain_id, lcustomerid AS customer_id, DATE(ldate) AS sale_date
        FROM tbldelivery_receipt
        WHERE lmain_id = :delivery_receipt_main_id
          AND COALESCE(NULLIF(TRIM(lcancel), ''), '0') = '0'
          AND ldate < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
          AND COALESCE(lcustomerid, '') <> ''
    ) posted_sales
    GROUP BY lmain_id, customer_id
) sales_report ON sales_report.lmain_id = p.lmain_id AND sales_report.customer_id = p.lsessionid
WHERE p.lmain_id = :main_id AND COALESCE(p.ldeleted, 0) = 0
SQL);
        $stmt->execute([
            'main_id' => $mainId,
            'ledger_main_id' => $mainId,
            'transaction_main_id' => $mainId,
            'invoice_main_id' => $mainId,
            'delivery_receipt_main_id' => $mainId,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $identifiers = [];
        foreach ($rows as $row) {
            $customerId = trim((string) ($row['customer_id'] ?? ''));
            if ($customerId === '') {
                continue;
            }
            $identifiers[] = [
                'customer_id' => $customerId,
                'identifiers' => self::resolveCustomerIdentifierLabels($row),
            ];
        }
        return $identifiers;
    }

    /** @return list<string> */
    public static function resolveCustomerIdentifierLabels(array $row): array
    {
        $profileType = strtolower(trim((string) ($row['profile_type'] ?? '')));
        $firstPurchaseDate = trim((string) ($row['first_purchase_date'] ?? ''));
        $parsedFirstPurchaseDate = $firstPurchaseDate === ''
            ? false
            : DateTimeImmutable::createFromFormat('!Y-m-d', substr($firstPurchaseDate, 0, 10));
        $hasPurchaseHistory = $parsedFirstPurchaseDate instanceof DateTimeImmutable
            && $parsedFirstPurchaseDate->format('Y-m-d') === substr($firstPurchaseDate, 0, 10);
        $isProspect = !$hasPurchaseHistory
            && (str_contains($profileType, 'prospect') || (int) ($row['customer_status'] ?? 1) === 3);
        $isBlacklisted = (int) ($row['customer_status'] ?? 1) === 4
            || strtolower(trim((string) ($row['debt_type'] ?? ''))) === 'bad';
        $identifiers = [];

        if ($isBlacklisted) {
            $identifiers[] = 'Blacklisted';
        }
        if ((bool) ($row['do_not_call'] ?? false)) {
            $identifiers[] = 'Do Not Call';
        }

        if ($isProspect) {
            $identifiers[] = strtolower(trim((string) ($row['verification'] ?? ''))) === 'verified'
                ? 'Verified Prospective'
                : 'Unverified Prospective';
            return $identifiers;
        }

        $identifiers[] = self::isNewCustomerFromFirstPurchase(
            $row['first_purchase_date'] ?? null,
            $row['as_of_date'] ?? null
        ) ? 'New Customer' : 'Existing Customer';
        return $identifiers;
    }

    public static function isNewCustomerFromFirstPurchase(?string $firstPurchaseDate, ?string $asOfDate = null): bool
    {
        $firstPurchase = DateTimeImmutable::createFromFormat('!Y-m-d', substr(trim((string) $firstPurchaseDate), 0, 10));
        if (!$firstPurchase) {
            return false;
        }
        $today = DateTimeImmutable::createFromFormat('!Y-m-d', substr(trim((string) ($asOfDate ?: date('Y-m-d'))), 0, 10));
        if (!$today) {
            return false;
        }
        $cutoff = $today->modify('-30 days');
        return $firstPurchase >= $cutoff && $firstPurchase <= $today;
    }

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Lazily create the agent-assignment history table. Follows the codebase
     * convention of CREATE TABLE IF NOT EXISTS via exec() wrapped in a swallowed
     * catch (the table may already exist). Records every time a customer is
     * assigned to an agent so the reassign UI can show the full history.
     */
    private function ensureAssignmentHistoryTable(): void
    {
        // Even CREATE TABLE IF NOT EXISTS commits an active MySQL transaction.
        // Customer-request reviews own the transaction and must remain atomic.
        if ($this->db->pdo()->inTransaction()) {
            return;
        }
        try {
            $this->db->pdo()->exec(
                'CREATE TABLE IF NOT EXISTS tblpatient_assignment_history (
                    lid INT AUTO_INCREMENT PRIMARY KEY,
                    lmain_id INT NOT NULL,
                    lsessionid VARCHAR(64) NOT NULL,
                    lsales_person INT NOT NULL,
                    lagent_name VARCHAR(255) NOT NULL DEFAULT \'\',
                    lassigned_by INT NOT NULL DEFAULT 0,
                    lassigned_by_name VARCHAR(255) NOT NULL DEFAULT \'\',
                    lassigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_assignment_history_customer (lmain_id, lsessionid)
                )'
            );
        } catch (\Throwable $e) {
            // Table may already exist or cannot be created here - continue.
        }
    }

    /**
     * Resolve a staff account id to a display name (first + last), for snapshotting
     * into the assignment history so it survives a later rename/deletion.
     */
    private function resolveAccountName(PDO $pdo, int $accountId): string
    {
        if ($accountId <= 0) {
            return '';
        }
        $stmt = $pdo->prepare(
            "SELECT TRIM(CONCAT(COALESCE(lfname, ''), ' ', COALESCE(llname, ''))) AS name
             FROM tblaccount WHERE lid = :id LIMIT 1"
        );
        $stmt->execute(['id' => $accountId]);
        $name = $stmt->fetchColumn();
        return $name === false ? '' : trim((string) $name);
    }

    /**
     * Append one assignment-history row when a customer is assigned to an agent.
     * A no-op when there is no agent (unassignment is not a history event).
     */
    private function recordAssignmentHistory(
        PDO $pdo,
        int $mainId,
        string $sessionId,
        string $salesPersonId,
        int $assignedBy
    ): void {
        $salesPersonId = trim($salesPersonId);
        if ($sessionId === '' || $salesPersonId === '' || !ctype_digit($salesPersonId)) {
            return;
        }
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO tblpatient_assignment_history
                 (lmain_id, lsessionid, lsales_person, lagent_name, lassigned_by, lassigned_by_name)
                 VALUES (:main_id, :session_id, :sales_person, :agent_name, :assigned_by, :assigned_by_name)'
            );
            $stmt->execute([
                'main_id' => $mainId,
                'session_id' => $sessionId,
                'sales_person' => (int) $salesPersonId,
                'agent_name' => $this->resolveAccountName($pdo, (int) $salesPersonId),
                'assigned_by' => $assignedBy,
                'assigned_by_name' => $this->resolveAccountName($pdo, $assignedBy),
            ]);
        } catch (\Throwable $e) {
            // History is auxiliary; never fail the assignment because of it.
        }
    }

    /**
     * Read a customer's agent-assignment history, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAssignmentHistory(int $mainId, string $sessionId): array
    {
        $sessionId = trim($sessionId);
        if ($sessionId === '') {
            return [];
        }
        $this->ensureAssignmentHistoryTable();
        try {
            $stmt = $this->db->pdo()->prepare(
                'SELECT lsales_person AS agent_id,
                        lagent_name AS agent_name,
                        lassigned_by AS assigned_by_id,
                        lassigned_by_name AS assigned_by_name,
                        lassigned_at AS assigned_at
                 FROM tblpatient_assignment_history
                 WHERE lmain_id = :main_id AND lsessionid = :session_id
                 ORDER BY lassigned_at DESC, lid DESC'
            );
            $stmt->execute(['main_id' => $mainId, 'session_id' => $sessionId]);
        } catch (\Throwable $e) {
            return [];
        }

        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $items[] = [
                'agent_id' => (string) ($row['agent_id'] ?? ''),
                'agent_name' => (string) ($row['agent_name'] ?? ''),
                'assigned_by_id' => (string) ($row['assigned_by_id'] ?? ''),
                'assigned_by_name' => (string) ($row['assigned_by_name'] ?? ''),
                'assigned_at' => (string) ($row['assigned_at'] ?? ''),
            ];
        }
        return $items;
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    /** A record marked Prospect (profile type or status 3). */
    private static function prospectSql(string $alias = 'p'): string
    {
        return "(COALESCE({$alias}.lprofile_type, 'Old') = 'Prospect' OR COALESCE({$alias}.lstatus, 1) = 3)";
    }

    /**
     * Customers are every record except prospects with no ledger history.
     * A prospect that already has sales (any ledger entry) is a customer.
     */
    public static function isCustomerSql(string $alias = 'p'): string
    {
        $prospect = self::prospectSql($alias);
        return "(NOT {$prospect} OR EXISTS (
            SELECT 1 FROM tblledger customer_history
            WHERE customer_history.lcustomerid = {$alias}.lsessionid
              AND customer_history.lmainid = {$alias}.lmain_id
        ))";
    }

    public function listCustomers(
        int $mainId,
        string $search = '',
        string $status = 'all',
        int $page = 1,
        int $perPage = 100,
        string $mode = 'full'
    ): array {
        $ledgerGuard = AccountingReadGuard::ledger('l');
        $page = max(1, $page);
        $normalizedMode = strtolower(trim($mode));
        $isPickerMode = $normalizedMode === 'picker' || $normalizedMode === 'minimal';
        $loadAllPickerCustomers = $isPickerMode && $perPage === 0;
        $perPage = $loadAllPickerCustomers ? 0 : min(500, max(1, $perPage));
        $offset = $loadAllPickerCustomers ? 0 : ($page - 1) * $perPage;

        $params = ['main_id' => $mainId];
        if (!$loadAllPickerCustomers) {
            $params['limit'] = $perPage;
            $params['offset'] = $offset;
        }
        $where = ['p.lmain_id = :main_id', 'COALESCE(p.ldeleted, 0) = 0'];

        $normalizedStatus = strtolower(trim($status));
        if ($normalizedStatus !== '' && $normalizedStatus !== 'all') {
            if ($normalizedStatus === 'active') {
                $where[] = 'COALESCE(p.lstatus, 1) = 1';
                $where[] = "COALESCE(p.lprofile_type, 'Old') <> 'Prospect'";
            } elseif ($normalizedStatus === 'inactive') {
                $where[] = 'COALESCE(p.lstatus, 1) = 0';
                $where[] = "COALESCE(p.lprofile_type, 'Old') <> 'Prospect'";
            } elseif ($normalizedStatus === 'prospect' || $normalizedStatus === 'prospective') {
                $where[] = "(COALESCE(p.lprofile_type, 'Old') = 'Prospect' OR COALESCE(p.lstatus, 1) = 3)";
            } elseif ($normalizedStatus === 'blacklisted') {
                $where[] = "COALESCE(p.ldebt_type, 'Good') = 'Bad'";
            } elseif ($normalizedStatus === 'customers') {
                $where[] = self::isCustomerSql('p');
            } elseif ($normalizedStatus === 'prospects') {
                $where[] = 'NOT ' . self::isCustomerSql('p');
            }
        }

        $trimmedSearch = trim($search);
        if ($trimmedSearch !== '') {
            $params['search_code'] = '%' . $trimmedSearch . '%';
            $params['search_company'] = '%' . $trimmedSearch . '%';
            $params['search_mobile'] = '%' . $trimmedSearch . '%';
            $params['search_old_name'] = '%' . $trimmedSearch . '%';
            if ($isPickerMode) {
                $where[] = <<<SQL
(
    COALESCE(p.lpatient_code, '') LIKE :search_code
    OR COALESCE(p.lcompany, '') LIKE :search_company
    OR COALESCE(p.lmobile, '') LIKE :search_mobile
    OR EXISTS (
        SELECT 1
        FROM tlbCustomer_Details old_customer
        WHERE old_customer.lsessionid = p.lsessionid
          AND COALESCE(old_customer.loldname, '') LIKE :search_old_name
    )
)
SQL;
            } else {
                $params['search_sales'] = '%' . $trimmedSearch . '%';
                $params['search_area'] = '%' . $trimmedSearch . '%';
                $params['search_tin'] = '%' . $trimmedSearch . '%';
                $params['search_contact'] = '%' . $trimmedSearch . '%';
                $where[] = <<<SQL
(
    COALESCE(p.lpatient_code, '') LIKE :search_code
    OR COALESCE(p.lcompany, '') LIKE :search_company
    OR TRIM(CONCAT(COALESCE(acc.lfname, ''), ' ', COALESCE(acc.llname, ''))) LIKE :search_sales
    OR COALESCE(p.larea, '') LIKE :search_area
    OR COALESCE(p.lmobile, '') LIKE :search_mobile
    OR COALESCE(p.ltin, '') LIKE :search_tin
    OR EXISTS (
        SELECT 1
        FROM tlbCustomer_Details old_customer
        WHERE old_customer.lsessionid = p.lsessionid
          AND COALESCE(old_customer.loldname, '') LIKE :search_old_name
    )
    OR EXISTS (
        SELECT 1
        FROM tblcontact_person cp
        WHERE cp.lrefno = p.lsessionid
          AND CONCAT_WS(' ', COALESCE(cp.lfname, ''), COALESCE(cp.lmname, ''), COALESCE(cp.llname, ''), COALESCE(cp.lc_mobile, ''), COALESCE(cp.lemail, '')) LIKE :search_contact
    )
)
SQL;
            }
        }

        $whereSql = implode(' AND ', $where);
        $total = 0;
        if (!$isPickerMode) {
            $countSql = "SELECT COUNT(*) AS total FROM tblpatient p LEFT JOIN tblaccount acc ON acc.lid = p.lsales_person AND COALESCE(acc.lstatus, 0) = 1 WHERE {$whereSql}";
            $countStmt = $this->db->pdo()->prepare($countSql);
            $this->bindParams($countStmt, $params, false);
            $countStmt->execute();
            $total = (int) ($countStmt->fetchColumn() ?: 0);
        }

        $discountCodeSelect = $this->hasCustomerDiscountCodeColumn()
            ? "COALESCE(p.ldiscount_code, '') AS discount_code,"
            : "'' AS discount_code,";

        $paginationSql = $loadAllPickerCustomers ? '' : ' LIMIT :limit OFFSET :offset';
        $isCustomerSql = self::isCustomerSql('p');
        $sql = $isPickerMode ? <<<SQL
SELECT
    p.lid AS id,
    COALESCE(p.lsessionid, '') AS session_id,
    COALESCE((SELECT s.lis_starred FROM tblpatient_stars s WHERE s.lmain_id = p.lmain_id AND s.lsessionid = p.lsessionid), 0) AS is_starred,
    COALESCE(p.lpatient_code, '') AS customer_code,
    COALESCE(p.lcompany, '') AS company,
    COALESCE(p.lemail, '') AS email,
    COALESCE(p.lphone, '') AS phone,
    COALESCE(p.lmobile, '') AS mobile,
    COALESCE(p.lsales_person, '') AS sales_person_id,
    TRIM(CONCAT(COALESCE(acc.lfname, ''), ' ', COALESCE(acc.llname, ''))) AS sales_person_name,
    COALESCE(p.laddress, '') AS address,
    COALESCE(p.ldelivery_address, '') AS delivery_address,
    COALESCE(p.larea, '') AS area,
    COALESCE(p.lcity, '') AS city,
    COALESCE(p.lprovince, '') AS province,
    COALESCE(p.ltin, '') AS tin,
    COALESCE(p.lprice_group, '') AS price_group,
    COALESCE(p.lprice_group, '') AS price_code,
    COALESCE(p.lbusiness_line, '') AS business_line,
    COALESCE(p.lterms, '') AS terms,
    COALESCE(p.ltransaction_type, '') AS transaction_type,
    COALESCE(p.lvat_type, '') AS vat_type,
    COALESCE(p.lvat_percent, 0) AS vat_percent,
    COALESCE(p.lsince, '') AS since,
    COALESCE(p.ldealer_since, '') AS dealer_since,
    COALESCE(p.ldealer_quota, 0) AS dealer_quota,
    COALESCE(p.lcredit, 0) AS credit_limit,
    COALESCE(p.ldebt_type, 'Good') AS debt_type,
    COALESCE(p.lpreferred_brand, '') AS preferred_brand,
    COALESCE(p.lstatus, 1) AS status,
    COALESCE(p.lprofile_type, 'Old') AS profile_type,
    CASE WHEN {$isCustomerSql} THEN 1 ELSE 0 END AS is_customer,
    COALESCE((
        SELECT old_customer.loldname
        FROM tlbCustomer_Details old_customer
        WHERE old_customer.lsessionid = p.lsessionid
          AND COALESCE(TRIM(old_customer.loldname), '') <> ''
        ORDER BY old_customer.ldate DESC, old_customer.lid DESC
        LIMIT 1
    ), '') AS old_name
FROM tblpatient p
LEFT JOIN tblaccount acc
    ON acc.lid = p.lsales_person
   AND COALESCE(acc.lstatus, 0) = 1
WHERE {$whereSql}
ORDER BY p.lcompany ASC, p.lid ASC
{$paginationSql}
SQL
        : <<<SQL
SELECT
    p.lid AS id,
    COALESCE(p.lsessionid, '') AS session_id,
    COALESCE((SELECT s.lis_starred FROM tblpatient_stars s WHERE s.lmain_id = p.lmain_id AND s.lsessionid = p.lsessionid), 0) AS is_starred,
    COALESCE(p.lpatient_code, '') AS customer_code,
    COALESCE(p.lcompany, '') AS company,
    COALESCE((
        SELECT old_customer.loldname
        FROM tlbCustomer_Details old_customer
        WHERE old_customer.lsessionid = p.lsessionid
          AND COALESCE(TRIM(old_customer.loldname), '') <> ''
        ORDER BY old_customer.ldate DESC, old_customer.lid DESC
        LIMIT 1
    ), '') AS old_name,
    COALESCE(p.lemail, '') AS email,
    COALESCE(p.lphone, '') AS phone,
    COALESCE(p.lmobile, '') AS mobile,
    COALESCE(p.lprofile_type, 'Old') AS profile_type,
    CASE WHEN {$isCustomerSql} THEN 1 ELSE 0 END AS is_customer,
    COALESCE(p.lverification, '') AS verification,
    COALESCE(p.lencoded_by, 0) AS prospect_creator_id,
    EXISTS (
        SELECT 1 FROM tblaudit_trail verification_audit
        WHERE verification_audit.lmain_id = p.lmain_id
          AND verification_audit.lrefno = p.lsessionid
          AND verification_audit.lpage = 'Daily Call Monitoring Dashboard'
          AND verification_audit.laction = 'Verify Prospect'
    ) AS verified_in_system,
    COALESCE(p.lstatus, 1) AS status,
    COALESCE(p.ltransaction_type, '') AS transaction_type,
    COALESCE(p.lsales_person, '') AS sales_person_id,
    CAST(COALESCE(p.lsales_team, 0) AS CHAR) AS sales_team_id,
    COALESCE((SELECT t.lteamname FROM tblteamstaff t WHERE t.lid = p.lsales_team AND t.lmain_id = p.lmain_id LIMIT 1), '') AS team,
    TRIM(CONCAT(COALESCE(acc.lfname, ''), ' ', COALESCE(acc.llname, ''))) AS sales_person_name,
    CASE
        WHEN TRIM(COALESCE(p.lrefer_by, '')) = ''
             AND LOWER(TRIM(COALESCE(p.lprofile_type, 'Old'))) <> 'prospect'
        THEN 'QBP'
        ELSE COALESCE(p.lrefer_by, '')
    END AS refer_by,
    COALESCE(p.laddress, '') AS address,
    COALESCE(p.ldelivery_address, '') AS delivery_address,
    COALESCE(p.larea, '') AS area,
    COALESCE(p.lcity, '') AS city,
    COALESCE(p.lprovince, '') AS province,
    COALESCE(p.ltin, '') AS tin,
    COALESCE(p.lprice_group, '') AS price_group,
    COALESCE(p.lprice_group, '') AS price_code,
    {$discountCodeSelect}
    COALESCE(p.lbusiness_line, '') AS business_line,
    COALESCE(p.lterms, '') AS terms,
    COALESCE(p.lvat_type, '') AS vat_type,
    COALESCE(p.lvat_percent, 0) AS vat_percent,
    NULLIF(NULLIF(NULLIF(CAST(p.lsince AS CHAR), '1970-01-01'), '0000-00-00'), '') AS since,
    NULLIF(NULLIF(NULLIF(CAST(p.ldealer_since AS CHAR), '1970-01-01'), '0000-00-00'), '') AS dealer_since,
    COALESCE(p.ldealer_terms, '') AS dealer_terms,
    COALESCE(p.ldealer_quota, 0) AS dealer_quota,
    COALESCE(p.lcredit, 0) AS credit_limit,
    COALESCE(p.ldebt_type, 'Good') AS debt_type,
    COALESCE(p.lpreferred_brand, '') AS preferred_brand,
    COALESCE(p.lnotes, '') AS notes,
    COALESCE(p.lduplicate_override_reason, '') AS duplicate_override_reason,
    COALESCE(p.lrecord_image, '') AS record_image,
    COALESCE(p.lrecord_image_position, '50,50') AS record_image_position,
    COALESCE(p.ldatereg, '') AS date_registered,
    (SELECT COUNT(*) FROM tblcontact_person cp WHERE cp.lrefno = p.lsessionid) AS contact_count,
    (SELECT COUNT(*) FROM tblpatient_terms pt WHERE pt.lpatient = p.lsessionid) AS term_count,
    COALESCE(
        (SELECT SUM(COALESCE(l.ldebit, 0)) - SUM(COALESCE(l.lcredit, 0))
         FROM tblledger l
         WHERE l.lcustomerid = p.lsessionid AND l.lmainid = p.lmain_id AND {$ledgerGuard}),
        0
    ) AS latest_balance
FROM tblpatient p
LEFT JOIN tblaccount acc
    ON acc.lid = p.lsales_person
   AND COALESCE(acc.lstatus, 0) = 1
WHERE {$whereSql}
ORDER BY p.lcompany ASC, p.lid ASC
{$paginationSql}
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $this->bindParams($stmt, $params, true);
        $stmt->execute();
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if ($isPickerMode) {
            $existingSessionIds = array_fill_keys(array_map(
                static fn(array $item): string => trim((string) ($item['session_id'] ?? '')),
                $items
            ), true);
            $orphans = $this->listPostedSalesWithoutCustomerMaster($mainId, $trimmedSearch);
            foreach ($orphans as $orphan) {
                $sessionId = trim((string) ($orphan['session_id'] ?? ''));
                if ($sessionId === '' || isset($existingSessionIds[$sessionId])) {
                    continue;
                }
                $items[] = [
                    'id' => 'unlinked:' . $sessionId,
                    'session_id' => $sessionId,
                    'is_starred' => 0,
                    'customer_code' => '',
                    'company' => 'Unlinked: ' . trim((string) ($orphan['company'] ?? '')),
                    'old_name' => '',
                ];
                $existingSessionIds[$sessionId] = true;
            }
            usort($items, static fn(array $left, array $right): int =>
                strcasecmp((string) ($left['company'] ?? ''), (string) ($right['company'] ?? ''))
                ?: strcmp((string) ($left['session_id'] ?? ''), (string) ($right['session_id'] ?? ''))
            );
        }

        if (!$isPickerMode && $items !== []) {
            // Resolve the customer's province the same way the province-summary
            // endpoint does (lprovince, falling back to refprovince text match
            // against laddress), then map it to the GeoJSON canonical name so
            // the Sales Map sidebar matches the map's colour counts.
            $items = $this->applyProvinceResolution($items);
            $contactsBySession = $this->listContactsForSessions(array_column($items, 'session_id'));
            foreach ($items as &$item) {
                $sessionId = trim((string) ($item['session_id'] ?? ''));
                $item['contacts'] = $contactsBySession[$sessionId] ?? [];
            }
            unset($item);
        }

        if ($isPickerMode) {
            $total = $loadAllPickerCustomers ? count($items) : $offset + count($items);
        }

        return [
            'items' => $items,
            'meta' => [
                'page' => $page,
                'per_page' => $loadAllPickerCustomers ? count($items) : $perPage,
                'total' => $total,
                'total_pages' => $loadAllPickerCustomers ? 1 : ($isPickerMode ? $page : (int) ceil($total / max(1, $perPage))),
                'filters' => [
                    'search' => $trimmedSearch,
                    'status' => $normalizedStatus === '' ? 'all' : $normalizedStatus,
                ],
            ],
        ];
    }

    /**
     * Keep posted sales documents with a nonblank customer ID but no live
     * customer master row reachable from the read-only Customer Ledger picker.
     * These synthetic entries are clearly labeled and never create customer
     * records or alter financial rows.
     *
     * @return list<array{session_id:string,company:string}>
     */
    private function listPostedSalesWithoutCustomerMaster(int $mainId, string $search): array
    {
        $invoicePosted = \App\Support\PostedSalesDocumentSql::invoiceIsPosted('inv');
        $receiptPosted = \App\Support\PostedSalesDocumentSql::deliveryReceiptIsPosted('dr');
        $searchSql = '';
        $params = [
            'invoice_main_id' => $mainId,
            'receipt_main_id' => $mainId,
            'master_main_id' => $mainId,
        ];
        if ($search !== '') {
            $searchSql = ' AND (docs.customer_id LIKE :search_id OR docs.customer_name LIKE :search_name)';
            $params['search_id'] = '%' . $search . '%';
            $params['search_name'] = '%' . $search . '%';
        }

        $sql = <<<SQL
SELECT docs.customer_id AS session_id,
       COALESCE(MAX(NULLIF(TRIM(docs.customer_name), '')), docs.customer_id) AS company
FROM (
    SELECT inv.lcustomerid AS customer_id, inv.lcustomer_name AS customer_name
    FROM tblinvoice_list inv
    INNER JOIN tblinvoice_itemrec ii ON ii.linvoice_refno = inv.lrefno
    WHERE inv.lmain_id = :invoice_main_id
      AND {$invoicePosted}
      AND COALESCE(TRIM(inv.lcustomerid), '') <> ''

    UNION ALL

    SELECT dr.lcustomerid AS customer_id, dr.lcustomer_name AS customer_name
    FROM tbldelivery_receipt dr
    INNER JOIN tbldelivery_receipt_items dri ON dri.lor_refno = dr.lrefno
    WHERE dr.lmain_id = :receipt_main_id
      AND {$receiptPosted}
      AND COALESCE(TRIM(dr.lcustomerid), '') <> ''
) docs
LEFT JOIN tblpatient p
  ON p.lmain_id = :master_main_id
 AND p.lsessionid = docs.customer_id
 AND COALESCE(p.ldeleted, 0) = 0
WHERE p.lid IS NULL
{$searchSql}
GROUP BY docs.customer_id
ORDER BY company ASC, docs.customer_id ASC
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCustomer(int $mainId, string $sessionId): ?array
    {
        $ledgerGuard = AccountingReadGuard::ledger('l');
        $isCustomerSql = self::isCustomerSql('p');
        $discountCodeSelect = $this->hasCustomerDiscountCodeColumn()
            ? "COALESCE(p.ldiscount_code, '') AS discount_code,"
            : "'' AS discount_code,";

        $sql = <<<SQL
SELECT
    p.lid AS id,
    COALESCE(p.lsessionid, '') AS session_id,
    COALESCE((SELECT s.lis_starred FROM tblpatient_stars s WHERE s.lmain_id = p.lmain_id AND s.lsessionid = p.lsessionid), 0) AS is_starred,
    COALESCE(p.lpatient_code, '') AS customer_code,
    COALESCE(p.lcompany, '') AS company,
    COALESCE((
        SELECT old_customer.loldname
        FROM tlbCustomer_Details old_customer
        WHERE old_customer.lsessionid = p.lsessionid
          AND COALESCE(TRIM(old_customer.loldname), '') <> ''
        ORDER BY old_customer.ldate DESC, old_customer.lid DESC
        LIMIT 1
    ), '') AS old_name,
    COALESCE(p.lemail, '') AS email,
    COALESCE(p.lphone, '') AS phone,
    COALESCE(p.lmobile, '') AS mobile,
    COALESCE(p.lprofile_type, 'Old') AS profile_type,
    CASE WHEN {$isCustomerSql} THEN 1 ELSE 0 END AS is_customer,
    COALESCE(p.lverification, '') AS verification,
    COALESCE(p.lstatus, 1) AS status,
    COALESCE(p.ltransaction_type, '') AS transaction_type,
    COALESCE(p.lsales_person, '') AS sales_person_id,
    CAST(COALESCE(p.lsales_team, 0) AS CHAR) AS sales_team_id,
    COALESCE((SELECT t.lteamname FROM tblteamstaff t WHERE t.lid = p.lsales_team AND t.lmain_id = p.lmain_id LIMIT 1), '') AS team,
    TRIM(CONCAT(COALESCE(acc.lfname, ''), ' ', COALESCE(acc.llname, ''))) AS sales_person_name,
    CASE
        WHEN TRIM(COALESCE(p.lrefer_by, '')) = ''
             AND LOWER(TRIM(COALESCE(p.lprofile_type, 'Old'))) <> 'prospect'
        THEN 'QBP'
        ELSE COALESCE(p.lrefer_by, '')
    END AS refer_by,
    COALESCE(p.laddress, '') AS address,
    COALESCE(p.ldelivery_address, '') AS delivery_address,
    COALESCE(p.larea, '') AS area,
    COALESCE(p.lcity, '') AS city,
    COALESCE(p.lprovince, '') AS province,
    COALESCE(p.ltin, '') AS tin,
    COALESCE(p.lprice_group, '') AS price_group,
    COALESCE(p.lprice_group, '') AS price_code,
    {$discountCodeSelect}
    COALESCE(p.lbusiness_line, '') AS business_line,
    COALESCE(p.lterms, '') AS terms,
    COALESCE(p.lvat_type, '') AS vat_type,
    COALESCE(p.lvat_percent, 0) AS vat_percent,
    NULLIF(NULLIF(NULLIF(CAST(p.lsince AS CHAR), '1970-01-01'), '0000-00-00'), '') AS since,
    NULLIF(NULLIF(NULLIF(CAST(p.ldealer_since AS CHAR), '1970-01-01'), '0000-00-00'), '') AS dealer_since,
    COALESCE(p.ldealer_terms, '') AS dealer_terms,
    COALESCE(p.ldealer_quota, 0) AS dealer_quota,
    COALESCE(p.lcredit, 0) AS credit_limit,
    COALESCE(p.ldebt_type, 'Good') AS debt_type,
    COALESCE(p.lpreferred_brand, '') AS preferred_brand,
    COALESCE(p.lnotes, '') AS notes,
    COALESCE(p.lduplicate_override_reason, '') AS duplicate_override_reason,
    COALESCE(p.lrecord_image, '') AS record_image,
    COALESCE(p.lrecord_image_position, '50,50') AS record_image_position,
    COALESCE(p.ldatereg, '') AS date_registered,
    COALESCE(
        (SELECT SUM(COALESCE(l.ldebit, 0)) - SUM(COALESCE(l.lcredit, 0))
         FROM tblledger l
         WHERE l.lcustomerid = p.lsessionid AND l.lmainid = p.lmain_id AND {$ledgerGuard}),
        0
    ) AS latest_balance
FROM tblpatient p
LEFT JOIN tblaccount acc
    ON acc.lid = p.lsales_person
   AND COALESCE(acc.lstatus, 0) = 1
WHERE p.lmain_id = :main_id
  AND p.lsessionid = :session_id
  AND COALESCE(p.ldeleted, 0) = 0
LIMIT 1
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('session_id', $sessionId, PDO::PARAM_STR);
        $stmt->execute();
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($customer === false) {
            return null;
        }

        $customer['contacts'] = $this->listContacts($sessionId);
        $customer['terms_history'] = $this->listTerms($sessionId);
        $customer['delivery_addresses'] = $this->listDeliveryAddresses(
            $mainId,
            $sessionId,
            (string) ($customer['delivery_address'] ?? '')
        );

        return $customer;
    }

    /**
     * @param bool $masterApprovedDuplicate True only when a Master User approves a
     *        duplicate-prospect request; lets an identical company name through.
     */
    public function createCustomer(int $mainId, int $userId, array $payload, bool $masterApprovedDuplicate = false): array
    {
        if (array_key_exists('sales_person_id', $payload)) {
            $payload['sales_person_id'] = $this->normalizeSalesPersonIdForAssignment($mainId, $payload['sales_person_id']);
        }
        $company = trim((string) ($payload['company'] ?? ''));
        if ($company === '') {
            throw new RuntimeException('company is required');
        }

        $this->assertProspectSource($payload);
        if ($this->isProspectPayload($payload)) {
            $payload['refer_by'] = $this->formatProspectSource(
                $userId,
                (string) ($payload['refer_by'] ?? '')
            );
        }

        $overrideReason = trim((string) ($payload['duplicate_override_reason'] ?? ''));
        $overrideConfirmed = filter_var($payload['duplicate_override_confirmed'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $matches = $this->findSimilarCustomers($mainId, $payload);
        $usesDuplicateWorkflow = array_key_exists('duplicate_override_confirmed', $payload)
            || array_key_exists('duplicate_override_reason', $payload);
        if ($matches !== [] && $usesDuplicateWorkflow && (!$overrideConfirmed || $overrideReason === '')) {
            // Keep TASK-13's stable exact-identity error for callers that have
            // not explicitly entered the override flow.
            $this->assertUniqueCustomerIdentity($mainId, $company, (string) ($payload['tin'] ?? ''));
            throw new RuntimeException('A matching or similar customer already exists. Review the matches and provide a reason to continue.');
        }
        $this->assertUniqueCustomerIdentity(
            $mainId,
            $company,
            (string) ($payload['tin'] ?? ''),
            '',
            $overrideConfirmed && $overrideReason !== '',
            $masterApprovedDuplicate && $overrideConfirmed && $overrideReason !== ''
        );
        $this->assertCustomerPhoneLengths($payload);

        $sessionId = trim((string) ($payload['session_id'] ?? ''));
        if ($sessionId === '') {
            $sessionId = $this->newSessionId($mainId);
        }

        $pdo = $this->db->pdo();
        $deliveryAddresses = $this->normalizeDeliveryAddresses(
            $payload['delivery_addresses'] ?? null,
            (string) ($payload['delivery_address'] ?? $payload['address'] ?? '')
        );
        $salesTeamId = ($payload['sales_team_id'] ?? null) === '' || ($payload['sales_team_id'] ?? null) === null
            ? null
            : (int) $payload['sales_team_id'];
        if ($salesTeamId !== null) {
            $team = $pdo->prepare(
                'SELECT 1 FROM tblteamstaff
                 WHERE lid = :team_id AND lmain_id = :main_id AND COALESCE(lstatus, 1) = 1
                 LIMIT 1'
            );
            $team->execute(['team_id' => $salesTeamId, 'main_id' => $mainId]);
            if (!$team->fetchColumn()) {
                throw new RuntimeException('Selected team is invalid or inactive');
            }
        }
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $this->ensureAssignmentHistoryTable();
            $pdo->beginTransaction();
        }
        try {
            $discountCodeInsertColumn = $this->hasCustomerDiscountCodeColumn() ? ', ldiscount_code' : '';
            $discountCodeInsertValue = $this->hasCustomerDiscountCodeColumn() ? ', :discount_code' : '';
            $insert = $pdo->prepare(
                'INSERT INTO tblpatient
                (lmain_id, lencoded_by, lremarks, ldatereg, ldatetime, lpatient_today, lsessionid, lcompany, lemail, lphone, lmobile, lsales_person, ldate_assigned, lsales_team, lrefer_by, laddress, ldelivery_address, larea, ltin, lprice_group' . $discountCodeInsertColumn . ', lbusiness_line, lterms, ltransaction_type, lvat_type, lvat_percent, ldealer_since, ldealer_terms, ldealer_quota, lcredit, lstatus, lnotes, lduplicate_override_reason, lrecord_image, lrecord_image_position, lprovince, lcity, ldebt_type, lpreferred_brand, lprofile_type, lverification, lsince)
                VALUES
                (:main_id, :encoded_by, "New Patient", :datereg, NOW(), CURDATE(), :session_id, :company, :email, :phone, :mobile, :sales_person, :date_assigned, :sales_team, :refer_by, :address, :delivery_address, :area, :tin, :price_group' . $discountCodeInsertValue . ', :business_line, :terms, :transaction_type, :vat_type, :vat_percent, :dealer_since, :dealer_terms, :dealer_quota, :credit, :status, :notes, :duplicate_override_reason, :record_image, :record_image_position, :province, :city, :debt_type, :preferred_brand, :profile_type, :verification, :since_date)'
            );
            $insertParams = [
                'main_id' => $mainId,
                'encoded_by' => $userId,
                'datereg' => date('Y-m-d H:i:s'),
                'session_id' => $sessionId,
                'company' => $company,
                'email' => (string) ($payload['email'] ?? ''),
                'phone' => (string) ($payload['phone'] ?? ''),
                'mobile' => (string) ($payload['mobile'] ?? ''),
                'sales_person' => (string) ($payload['sales_person_id'] ?? ''),
                'date_assigned' => trim((string) ($payload['sales_person_id'] ?? '')) !== '' ? date('Y-m-d') : null,
                'sales_team' => $salesTeamId,
                'refer_by' => (string) ($payload['refer_by'] ?? ''),
                'address' => (string) ($payload['address'] ?? ''),
                'delivery_address' => $deliveryAddresses[0] ?? (string) ($payload['address'] ?? ''),
                'area' => (string) ($payload['area'] ?? ''),
                'tin' => (string) ($payload['tin'] ?? ''),
                'price_group' => (string) ($payload['price_group'] ?? ''),
                'business_line' => (string) ($payload['business_line'] ?? ''),
                'terms' => (string) ($payload['terms'] ?? ''),
                'transaction_type' => (string) (($payload['transaction_type'] ?? '') !== '' ? $payload['transaction_type'] : 'Order Slip'),
                'vat_type' => (string) (($payload['vat_type'] ?? '') !== '' ? $payload['vat_type'] : self::DEFAULT_VAT_TYPE),
                'vat_percent' => isset($payload['vat_percent']) ? ((float) $payload['vat_percent']) : 0.12,
                'dealer_since' => $this->normalizeDateNullable((string) ($payload['dealer_since'] ?? ''), 'dealer_since'),
                'dealer_terms' => (string) ($payload['dealer_terms'] ?? ''),
                'dealer_quota' => isset($payload['dealer_quota']) ? (float) $payload['dealer_quota'] : 0,
                'credit' => isset($payload['credit_limit']) ? (float) $payload['credit_limit'] : 0,
                'status' => isset($payload['status']) ? (int) $payload['status'] : 1,
                'notes' => (string) ($payload['notes'] ?? ''),
                'duplicate_override_reason' => $matches !== [] ? $overrideReason : null,
                'record_image' => RecordImageValidator::normalize((string) ($payload['record_image'] ?? '')),
                'record_image_position' => (string) ($payload['record_image_position'] ?? '50,50'),
                'province' => (string) ($payload['province'] ?? ''),
                'city' => (string) ($payload['city'] ?? ''),
                'debt_type' => (string) (($payload['debt_type'] ?? '') !== '' ? $payload['debt_type'] : 'Good'),
                'preferred_brand' => $this->normalizePreferredBrand((string) ($payload['preferred_brand'] ?? '')),
                'profile_type' => (string) (($payload['profile_type'] ?? '') !== '' ? $payload['profile_type'] : 'Old'),
                'verification' => (string) ($payload['verification'] ?? ''),
                'since_date' => $this->normalizeDateNullable((string) ($payload['since'] ?? ''), 'since_date') ?? date('Y-m-d'),
            ];
            if ($this->hasCustomerDiscountCodeColumn()) {
                $insertParams['discount_code'] = $this->normalizeDiscountCode((string) ($payload['discount_code'] ?? ''));
            }
            $insert->execute($insertParams);
            $createdAt = $pdo->prepare('INSERT INTO tblpatient_created_at (lmain_id, lsessionid, created_at) VALUES (:main_id, :session_id, :created_at) ON DUPLICATE KEY UPDATE created_at = VALUES(created_at)');
            $createdAt->execute(['main_id' => $mainId, 'session_id' => $sessionId, 'created_at' => $insertParams['datereg']]);
            $this->recordAssignmentHistory(
                $pdo,
                $mainId,
                $sessionId,
                (string) ($payload['sales_person_id'] ?? ''),
                $userId
            );
            $this->syncDeliveryAddresses($pdo, $mainId, $sessionId, $deliveryAddresses);

            $initialTerms = trim((string) ($payload['terms'] ?? ''));
            if ($initialTerms !== '') {
                $this->insertTerm($pdo, $sessionId, [
                    'name' => $initialTerms,
                    'class_code' => (string) ($payload['price_group'] ?? ''),
                    'since' => date('Y-m-d'),
                    'quota' => 0,
                ]);
            }

            $contacts = is_array($payload['contacts'] ?? null) ? $payload['contacts'] : [];
            foreach ($contacts as $contact) {
                if (!is_array($contact)) {
                    continue;
                }
                $name = trim((string) ($contact['name'] ?? $contact['first_name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $this->insertContact($pdo, $mainId, $sessionId, $contact);
            }

            $audit = new AuditTrailWriter($pdo);
            $audit->write(
                $mainId,
                $userId,
                'Customer Database',
                $matches !== [] ? 'Create - Duplicate Override' : 'Create',
                $sessionId,
                $matches !== [] ? $overrideReason : ''
            );
            if ((int) $insertParams['status'] === 3
                && strcasecmp(trim($insertParams['verification']), 'Verified') === 0) {
                $audit->write($mainId, $userId, 'Daily Call Monitoring Dashboard', 'Verify Prospect', $sessionId);
            }
            $trail = new DiscountTrail($this->db, $mainId, $userId);
            $trail->customerCodesChanged(null, $trail->customerCodes($sessionId));
            $customer = $this->getCustomer($mainId, $sessionId) ?? [];
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $customer;
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->rethrowAsFriendlyValidation($e);
        }
    }

    /**
     * Find live customer names that are exact matches or contain the proposed name
     * (or are contained by it). This is intentionally a lightweight pre-save check
     * used to warn staff about possible existing/do-not-contact customers.
     *
     * @return array<int, array{company: string, is_blacklisted: bool, is_exact: bool}>
     */
    public function findSimilarCustomerNames(int $mainId, string $company, string $excludeSessionId = ''): array
    {
        $normalizedCompany = strtolower(trim($company));
        if ($normalizedCompany === '') {
            return [];
        }

        $where = [
            'p.lmain_id = :main_id',
            'COALESCE(p.ldeleted, 0) = 0',
            "TRIM(COALESCE(p.lcompany, '')) <> ''",
            "(
                LOWER(TRIM(p.lcompany)) LIKE :contains_company
                OR :company_contains_existing LIKE CONCAT('%', LOWER(TRIM(p.lcompany)), '%')
            )",
        ];
        $params = [
            'main_id' => $mainId,
            'contains_company' => '%' . $normalizedCompany . '%',
            'company_contains_existing' => $normalizedCompany,
        ];
        if ($excludeSessionId !== '') {
            $where[] = 'p.lsessionid <> :exclude_session_id';
            $params['exclude_session_id'] = $excludeSessionId;
        }

        $sql = 'SELECT TRIM(p.lcompany) AS company,
                       COALESCE(p.ldebt_type, \'Good\') AS debt_type
                FROM tblpatient p
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY CASE WHEN LOWER(TRIM(p.lcompany)) = :exact_company THEN 0 ELSE 1 END,
                         CASE WHEN COALESCE(p.ldebt_type, \'Good\') = \'Bad\' THEN 0 ELSE 1 END,
                         p.lcompany ASC
                LIMIT 10';
        $params['exact_company'] = $normalizedCompany;

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $matches = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $existingCompany = trim((string) ($row['company'] ?? ''));
            $matches[] = [
                'company' => $existingCompany,
                'is_blacklisted' => strtolower(trim((string) ($row['debt_type'] ?? 'Good'))) === 'bad',
                'is_exact' => strtolower($existingCompany) === $normalizedCompany,
            ];
        }

        return $matches;
    }

    /** @return array<int, array<string, mixed>> */
    public function findSimilarCustomers(int $mainId, array $payload, string $excludeSessionId = ''): array
    {
        $company = strtolower(trim((string) ($payload['company'] ?? '')));
        $tin = preg_replace('/[\s-]+/', '', strtolower((string) ($payload['tin'] ?? ''))) ?? '';
        $phones = array_values(array_unique(array_merge(
            PhoneNumberNormalizer::candidates((string) ($payload['phone'] ?? '')),
            PhoneNumberNormalizer::candidates((string) ($payload['mobile'] ?? ''))
        )));
        $address = $this->normalizeIdentityText(implode(' ', [
            (string) ($payload['address'] ?? ''),
            (string) ($payload['delivery_address'] ?? ''),
            (string) ($payload['city'] ?? ''),
            (string) ($payload['province'] ?? ''),
        ]));
        // Extract contact person name from either contact_person or contactPersons[0]?.name
        $contactPerson = trim((string) ($payload['contact_person'] ?? ''));
        if ($contactPerson === '' && isset($payload['contactPersons']) && is_array($payload['contactPersons']) && count($payload['contactPersons']) > 0) {
            $contactPerson = trim((string) ($payload['contactPersons'][0]['name'] ?? ''));
        }
        if ($contactPerson === '' && isset($payload['contacts'][0]) && is_array($payload['contacts'][0])) {
            $firstContact = $payload['contacts'][0];
            $contactPerson = trim(implode(' ', array_filter([
                (string) ($firstContact['first_name'] ?? ''),
                (string) ($firstContact['middle_name'] ?? ''),
                (string) ($firstContact['last_name'] ?? ''),
            ], static fn (string $part): bool => trim($part) !== '')));
        }
        if ($company === '' && $tin === '' && $phones === [] && $address === '' && $contactPerson === '') return [];

        $sql = "SELECT p.lsessionid AS session_id, TRIM(COALESCE(p.lcompany, '')) AS company,
                       COALESCE(p.lstatus, 1) AS status, COALESCE(p.lprofile_type, 'Old') AS profile_type,
                       COALESCE(p.lverification, '') AS verification,
                       COALESCE(p.ldebt_type, 'Good') AS debt_type, COALESCE(p.ltin, '') AS tin,
                       COALESCE(p.lphone, '') AS phone, COALESCE(p.lmobile, '') AS mobile,
                       COALESCE(p.laddress, '') AS address, COALESCE(p.ldelivery_address, '') AS delivery_address,
                       COALESCE(p.lcity, '') AS city, COALESCE(p.lprovince, '') AS province
                FROM tblpatient p
                WHERE p.lmain_id = :main_id AND COALESCE(p.ldeleted, 0) = 0";
        $params = ['main_id' => $mainId];
        if ($excludeSessionId !== '') { $sql .= ' AND p.lsessionid <> :exclude_session_id'; $params['exclude_session_id'] = $excludeSessionId; }
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $allRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Batch-fetch contact person names instead of N+1 queries
        $sessionIds = array_map(static fn (array $row): string => (string) $row['session_id'], $allRows);
        $contactPersonsBySessionId = $this->batchGetContactPersonNames($mainId, $sessionIds);
        
        $matches = [];
        foreach ($allRows as $row) {
            $existingCompany = strtolower(trim((string) $row['company']));
            $existingTin = preg_replace('/[\s-]+/', '', strtolower((string) $row['tin'])) ?? '';
            $existingPhones = array_values(array_unique(array_merge(PhoneNumberNormalizer::candidates((string) $row['phone']), PhoneNumberNormalizer::candidates((string) $row['mobile']))));
            $existingAddress = $this->normalizeIdentityText(implode(' ', [$row['address'], $row['delivery_address'], $row['city'], $row['province']]));
            $sessionId = (string) $row['session_id'];
            $existingContactPerson = $contactPersonsBySessionId[$sessionId] ?? '';
            $fields = [];
            $companyMatch = $this->companyNameMatchField($company, $existingCompany);
            if ($companyMatch !== null) {
                $fields[] = $companyMatch;
            }
            if ($tin !== '' && $existingTin !== '' && $tin === $existingTin) $fields[] = 'tin';
            if ($phones !== [] && array_intersect($phones, $existingPhones) !== []) $fields[] = 'phone';
            if ($address !== '' && $existingAddress !== '' && $address === $existingAddress) $fields[] = 'address';
            if ($contactPerson !== '' && $existingContactPerson !== '' && ($this->normalizeIdentityText($contactPerson) === $this->normalizeIdentityText($existingContactPerson) || str_contains($this->normalizeIdentityText($existingContactPerson), $this->normalizeIdentityText($contactPerson)) || str_contains($this->normalizeIdentityText($contactPerson), $this->normalizeIdentityText($existingContactPerson)))) $fields[] = 'contact_person';
            if ($fields === []) continue;
            $matches[] = [
                'session_id' => $sessionId,
                'company' => (string) $row['company'],
                'status' => (string) $row['status'],
                'profile_type' => (string) $row['profile_type'],
                'verification' => (string) $row['verification'],
                'mobile' => (string) $row['mobile'],
                'phone' => (string) $row['phone'],
                'address' => (string) $row['address'],
                'delivery_address' => (string) $row['delivery_address'],
                'city' => (string) $row['city'],
                'province' => (string) $row['province'],
                'is_blacklisted' => strtolower((string) $row['debt_type']) === 'bad',
                'matched_fields' => $fields,
            ];
        }
        usort($matches, static fn (array $a, array $b): int => count($b['matched_fields']) <=> count($a['matched_fields']));
        return array_slice($matches, 0, 10);
    }

    /** @return array<int, array{session_ids: array<int, string>, matched_fields: array<int, string>}> */
    public function findDuplicateCustomerGroups(int $mainId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT p.lsessionid AS session_id, TRIM(COALESCE(p.lcompany, '')) AS company,
                    COALESCE(p.ltin, '') AS tin, COALESCE(p.lphone, '') AS phone,
                    COALESCE(p.lmobile, '') AS mobile, COALESCE(p.laddress, '') AS address,
                    COALESCE(p.ldelivery_address, '') AS delivery_address,
                    COALESCE(p.lcity, '') AS city, COALESCE(p.lprovince, '') AS province
             FROM tblpatient p
             WHERE p.lmain_id = :main_id AND COALESCE(p.ldeleted, 0) = 0
             ORDER BY p.lcompany ASC, p.lsessionid ASC"
        );
        $stmt->execute(['main_id' => $mainId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) < 2) {
            return [];
        }

        $sessionIds = array_map(static fn (array $row): string => (string) $row['session_id'], $rows);
        $contactNames = $this->batchGetContactPersonNames($mainId, $sessionIds);
        $normalized = [];
        foreach ($rows as $index => $row) {
            $normalized[$index] = [
                'company' => strtolower(trim((string) $row['company'])),
                'tin' => preg_replace('/[\s-]+/', '', strtolower((string) $row['tin'])) ?? '',
                'phones' => array_values(array_unique(array_merge(
                    PhoneNumberNormalizer::candidates((string) $row['phone']),
                    PhoneNumberNormalizer::candidates((string) $row['mobile'])
                ))),
                'address' => $this->normalizeIdentityText(implode(' ', [
                    (string) $row['address'], (string) $row['delivery_address'],
                    (string) $row['city'], (string) $row['province'],
                ])),
                'contact_person' => $this->normalizeIdentityText($contactNames[(string) $row['session_id']] ?? ''),
            ];
        }

        $parents = array_keys($rows);
        $findRoot = static function (int $index) use (&$parents): int {
            $root = $index;
            while ($parents[$root] !== $root) {
                $root = $parents[$root];
            }
            while ($parents[$index] !== $index) {
                $next = $parents[$index];
                $parents[$index] = $root;
                $index = $next;
            }
            return $root;
        };
        $pairMatches = [];

        for ($left = 0; $left < count($rows); $left++) {
            for ($right = $left + 1; $right < count($rows); $right++) {
                $leftIdentity = $normalized[$left];
                $rightIdentity = $normalized[$right];
                $fields = [];
                $companyMatch = $this->companyNameMatchField(
                    $leftIdentity['company'],
                    $rightIdentity['company'],
                );
                if ($companyMatch !== null) {
                    $fields[] = $companyMatch;
                }
                if ($leftIdentity['tin'] !== '' && $leftIdentity['tin'] === $rightIdentity['tin']) {
                    $fields[] = 'tin';
                }
                if (array_intersect($leftIdentity['phones'], $rightIdentity['phones']) !== []) {
                    $fields[] = 'phone';
                }
                if ($leftIdentity['address'] !== '' && $leftIdentity['address'] === $rightIdentity['address']) {
                    $fields[] = 'address';
                }
                $leftPerson = $leftIdentity['contact_person'];
                $rightPerson = $rightIdentity['contact_person'];
                if ($leftPerson !== '' && $rightPerson !== '' && (
                    $leftPerson === $rightPerson || str_contains($leftPerson, $rightPerson) || str_contains($rightPerson, $leftPerson)
                )) {
                    $fields[] = 'contact_person';
                }
                if ($fields === []) {
                    continue;
                }

                $parents[$findRoot($right)] = $findRoot($left);
                $pairMatches[] = [$left, $right, $fields];
            }
        }

        $groups = [];
        foreach ($pairMatches as [$left, $right, $fields]) {
            $root = $findRoot($left);
            $groups[$root] ??= ['session_ids' => [], 'matched_fields' => []];
            foreach ([$left, $right] as $index) {
                $sessionId = (string) $rows[$index]['session_id'];
                if (!in_array($sessionId, $groups[$root]['session_ids'], true)) {
                    $groups[$root]['session_ids'][] = $sessionId;
                }
            }
            $groups[$root]['matched_fields'] = array_values(array_unique([
                ...$groups[$root]['matched_fields'], ...$fields,
            ]));
        }

        $groups = array_values($groups);
        usort($groups, static fn (array $left, array $right): int => strcmp($left['session_ids'][0] ?? '', $right['session_ids'][0] ?? ''));
        return $groups;
    }

    /**
     * Customer pairs that are likely the same business: same or similar
     * company name, same TIN, same phone, same street address, or same
     * contact person. Unlike the duplicate groups,
     * pairs are not chained together, so each one can be reviewed and merged.
     *
     * @return array<int, array{session_ids: array{0: string, 1: string}, matched_fields: array<int, string>}>
     */
    public function findDuplicateCustomerPairs(int $mainId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT p.lsessionid AS session_id, TRIM(COALESCE(p.lcompany, '')) AS company,
                    COALESCE(p.ltin, '') AS tin, COALESCE(p.lphone, '') AS phone, COALESCE(p.lmobile, '') AS mobile,
                    COALESCE(p.laddress, '') AS address
             FROM tblpatient p
             WHERE p.lmain_id = :main_id AND COALESCE(p.ldeleted, 0) = 0
             ORDER BY p.lcompany ASC, p.lsessionid ASC"
        );
        $stmt->execute(['main_id' => $mainId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $contactPeople = $this->allContactPersonNames($mainId);

        $pairs = [];
        $add = static function (int $left, int $right, string $field) use (&$pairs): void {
            if ($left === $right) {
                return;
            }
            $key = min($left, $right) . ':' . max($left, $right);
            $pairs[$key] ??= [min($left, $right), max($left, $right), []];
            $pairs[$key][2][$field] = true;
        };
        $addBuckets = static function (array $buckets, string $field) use ($add): void {
            foreach ($buckets as $members) {
                // Very common values (shared office numbers, placeholder TINs) are not evidence.
                if (count($members) < 2 || count($members) > 6) {
                    continue;
                }
                for ($i = 0; $i < count($members); $i++) {
                    for ($j = $i + 1; $j < count($members); $j++) {
                        $add($members[$i], $members[$j], $field);
                    }
                }
            }
        };

        $exact = [];
        $cores = [];
        $longCores = [];
        $tins = [];
        $phones = [];
        $addresses = [];
        $people = [];
        foreach ($rows as $index => $row) {
            // A town alone ("City of Tabuk, Kalinga") is not evidence: the
            // address needs a number or a street / barangay detail.
            $address = $this->normalizeIdentityText((string) $row['address']);
            if (strlen($address) >= 12 && preg_match(
                '/\d|\b(st|street|road|rd|ave|avenue|highway|hiway|hi-way|blvd|purok|brgy|bgy|barangay|sitio|blk|block|lot|zone|subd|village)\b/i',
                (string) $row['address']
            ) === 1) {
                $addresses[$address][] = $index;
            }
            foreach ($contactPeople[(string) $row['session_id']] ?? [] as $person) {
                $people[$person][] = $index;
            }
            $company = strtolower(trim((string) $row['company']));
            if ($company !== '') {
                $exact[$company][] = $index;
                $core = $this->distinctiveCompanyCore($company);
                if (strlen($core) >= 2) {
                    $cores[$core][] = $index;
                }
                if (strlen($core) >= 8) {
                    $longCores[$index] = $core;
                }
            }
            $tin = preg_replace('/[^0-9a-z]+/', '', strtolower((string) $row['tin'])) ?? '';
            if (strlen($tin) >= 9 && trim($tin, '0') !== '') {
                $tins[$tin][] = $index;
            }
            $numbers = array_unique(array_merge(
                PhoneNumberNormalizer::candidates((string) $row['phone']),
                PhoneNumberNormalizer::candidates((string) $row['mobile'])
            ));
            foreach ($numbers as $number) {
                if (strlen(preg_replace('/\D+/', '', (string) $number) ?? '') >= 7) {
                    $phones[(string) $number][] = $index;
                }
            }
        }
        foreach ($exact as $members) {
            for ($i = 0; $i < count($members); $i++) {
                for ($j = $i + 1; $j < count($members); $j++) {
                    $add($members[$i], $members[$j], 'company_exact');
                }
            }
        }
        foreach ($cores as $core => $members) {
            // A short core such as "jm" shared by many shops is not evidence.
            if (count($members) > (strlen((string) $core) < 5 ? 3 : 6)) {
                continue;
            }
            for ($i = 0; $i < count($members); $i++) {
                for ($j = $i + 1; $j < count($members); $j++) {
                    $add($members[$i], $members[$j], 'company_similar');
                }
            }
        }
        // Longer names: one mostly contains the other, or they are 88% similar.
        $long = array_keys($longCores);
        for ($i = 0; $i < count($long); $i++) {
            $left = $longCores[$long[$i]];
            $leftLength = strlen($left);
            for ($j = $i + 1; $j < count($long); $j++) {
                $right = $longCores[$long[$j]];
                if ($left === $right) {
                    continue;
                }
                $rightLength = strlen($right);
                $shorter = min($leftLength, $rightLength);
                $similar = $shorter >= 6 && $shorter * 5 >= max($leftLength, $rightLength) * 3
                    && (str_contains($left, $right) || str_contains($right, $left));
                if (!$similar && abs($leftLength - $rightLength) * 4 <= max($leftLength, $rightLength)) {
                    similar_text($left, $right, $percent);
                    $similar = $percent >= 88.0;
                }
                if ($similar) {
                    $add($long[$i], $long[$j], 'company_similar');
                }
            }
        }
        $addBuckets($tins, 'tin');
        $addBuckets($phones, 'phone');
        $addBuckets(array_map(static fn (array $members): array => array_values(array_unique($members)), $people), 'contact_person');
        $addBuckets($addresses, 'address');

        $result = [];
        foreach ($pairs as [$left, $right, $fields]) {
            if (isset($fields['company_exact'])) {
                unset($fields['company_similar']);
            }
            $result[] = [
                'session_ids' => [(string) $rows[$left]['session_id'], (string) $rows[$right]['session_id']],
                'matched_fields' => array_keys($fields),
            ];
        }
        // Strongest evidence first: exact name, then several matches, then the rest.
        usort($result, static function (array $a, array $b): int {
            $score = static fn (array $pair): int => (in_array('company_exact', $pair['matched_fields'], true) ? 10 : 0)
                + count($pair['matched_fields']);
            return $score($b) <=> $score($a);
        });
        return $result;
    }

    /**
     * Batch-fetch contact person names for multiple session IDs.
     * Reduces N+1 queries to 1 batch query.
     *
     * @param int $mainId
     * @param array<int, string> $sessionIds
     * @return array<string, string> Map of session_id -> full_name
     */
    /**
     * Every contact person's normalized full name, by customer. Names with no
     * surname-length detail or generic titles ("Owner", "Manager") are skipped.
     *
     * @return array<string, array<int, string>>
     */
    private function allContactPersonNames(int $mainId): array
    {
        try {
            $stmt = $this->db->pdo()->prepare(
                "SELECT cp.lrefno AS session_id,
                        TRIM(CONCAT_WS(' ', COALESCE(cp.lfname, ''), COALESCE(cp.llname, ''))) AS full_name
                 FROM tblcontact_person cp
                 WHERE cp.lmainid = :main_id"
            );
            $stmt->execute(['main_id' => $mainId]);
        } catch (\Throwable) {
            return [];
        }
        $generic = ['owner', 'manager', 'purchasing', 'secretary', 'accounting', 'admin', 'none', 'na', 'sir', 'maam', 'madam'];
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = $this->normalizeIdentityText((string) $row['full_name']);
            if (strlen($name) < 6 || in_array($name, $generic, true)) {
                continue;
            }
            $sessionId = trim((string) $row['session_id']);
            if ($sessionId !== '' && !in_array($name, $result[$sessionId] ?? [], true)) {
                $result[$sessionId][] = $name;
            }
        }
        return $result;
    }

    private function batchGetContactPersonNames(int $mainId, array $sessionIds): array
    {
        if ($sessionIds === []) {
            return [];
        }

        $sessionIds = array_values(array_unique(array_filter(array_map(
            static fn (mixed $id): string => trim((string) $id),
            $sessionIds
        ), static fn (string $id): bool => $id !== '')));

        if ($sessionIds === []) {
            return [];
        }

        try {
            $placeholders = implode(',', array_fill(0, count($sessionIds), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT cp.lrefno AS session_id,
                        TRIM(CONCAT_WS(' ', COALESCE(cp.lfname, ''), COALESCE(cp.llname, ''))) AS full_name
                 FROM tblcontact_person cp
                 WHERE cp.lmainid = ? AND cp.lrefno IN ($placeholders)
                 GROUP BY cp.lrefno
                 ORDER BY cp.lid ASC"
            );
            $params = [$mainId, ...$sessionIds];
            $stmt->execute($params);
            
            $result = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $sessionId = trim((string) ($row['session_id'] ?? ''));
                $fullName = trim((string) ($row['full_name'] ?? ''));
                if ($sessionId !== '' && $fullName !== '') {
                    $result[$sessionId] = $fullName;
                }
            }
            return $result;
        } catch (\Throwable $e) {
            // Fallback: return empty map, matching will fail for contact_person field but won't crash
            return [];
        }
    }

    /** @return array<int, string> */
    private function getContactPersonName(int $mainId, string $sessionId): string
    {
        try {
            $stmt = $this->db->pdo()->prepare(
                "SELECT TRIM(COALESCE(cp.lfname, '')) AS first_name,
                        TRIM(COALESCE(cp.llname, '')) AS last_name
                 FROM tblcontact_person cp
                 WHERE cp.lrefno = :session_id AND cp.lmainid = :main_id
                 ORDER BY cp.lid ASC LIMIT 1"
            );
            $stmt->execute(['session_id' => $sessionId, 'main_id' => $mainId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) return '';
            $firstName = trim((string) ($row['first_name'] ?? ''));
            $lastName = trim((string) ($row['last_name'] ?? ''));
            return $firstName !== '' || $lastName !== '' ? $firstName . ' ' . $lastName : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function normalizeIdentityText(string $value): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower(trim($value))) ?? '';
    }

    private function isSimilarCompanyName(string $left, string $right): bool
    {
        $normalizedLeft = $this->normalizeCompanyNameForDuplicateDetection($left);
        $normalizedRight = $this->normalizeCompanyNameForDuplicateDetection($right);
        if (strlen($normalizedLeft) < 8 || strlen($normalizedRight) < 8) {
            return false;
        }

        similar_text($normalizedLeft, $normalizedRight, $percent);
        return $percent >= 88.0;
    }

    private function companyNameMatchField(string $left, string $right): ?string
    {
        $left = strtolower(trim($left));
        $right = strtolower(trim($right));
        if ($left === '' || $right === '') {
            return null;
        }
        if ($left === $right) {
            return 'company_exact';
        }

        $normalizedLeft = $this->normalizeCompanyNameForDuplicateDetection($left);
        $normalizedRight = $this->normalizeCompanyNameForDuplicateDetection($right);
        // Same core name once generic words are removed, e.g. "Albert Diesel
        // Calibration" and "ALBERT DIESEL" both reduce to "albert".
        if (strlen($normalizedLeft) >= 2 && $normalizedLeft === $normalizedRight) {
            return 'company_similar';
        }
        if (strlen($normalizedLeft) < 8 || strlen($normalizedRight) < 8) {
            return null;
        }
        if (
            str_contains($normalizedLeft, $normalizedRight)
            || str_contains($normalizedRight, $normalizedLeft)
            || $this->isSimilarCompanyName($normalizedLeft, $normalizedRight)
        ) {
            return 'company_similar';
        }

        return null;
    }

    /**
     * Company name without generic trade words, e.g. "4S Motorcycle Parts and
     * Accessories Shop" -> "4s". Used for the duplicate pairs list, where
     * matching on the shared trade words would pair unrelated shops.
     */
    private function distinctiveCompanyCore(string $company): string
    {
        $generic = [
            'motorcycle', 'motor', 'motors', 'moto', 'parts', 'part', 'accessories', 'accessory', 'spare', 'spares',
            'auto', 'automotive', 'repair', 'repairs', 'supply', 'supplies', 'hardware', 'trading', 'enterprise',
            'enterprises', 'ent', 'store', 'dealer', 'dealers', 'general', 'merchandise', 'marketing', 'industrial',
            'engineering', 'works', 'garage', 'center', 'centre', 'shop', 'service', 'services', 'calibration',
            'calib', 'diesel', 'injection', 'pump', 'pumps', 'and', 'the', 'of', 'co', 'company', 'inc', 'corp',
            'corporation', 'ltd', 'opc', 'svc', 'ctr', 's', 'specialist', 'specialists', 'branch', 'motorshop',
            'motoshop', 'autoparts', 'autoshop', 'autosupply', 'motorparts', 'genuine', 'products', 'truck', 'trucks',
            'mechanics', 'incorporated', 'calibrate',
            // Common misspellings and short forms of the words above.
            'accesories', 'accesory', 'accessores', 'accesorries', 'acessories', 'accessorie', 'acc', 'accs',
            'motorpart', 'autopart', 'mc', 'cycle', 'cycles', 'motorcycles', 'repairshop', 'carshop', 'machine',
            'machineshop', 'machining', 'underchassis', 'cal',
        ];
        $tokens = preg_split('/[^a-z0-9]+/', strtolower(trim($company))) ?: [];
        return implode('', array_filter(
            $tokens,
            static fn (string $token): bool => $token !== '' && !in_array($token, $generic, true),
        ));
    }

    private function normalizeCompanyNameForDuplicateDetection(string $company): string
    {
        $tokens = preg_split('/[^a-z0-9]+/', strtolower(trim($company))) ?: [];
        // Generic business words do not identify a customer.
        $ignoredTokens = [
            'calibration', 'calib', 'diesel', 'service', 'services', 'svc', 'center', 'centre', 'ctr',
            'shop', 'co', 'company', 'inc', 'corp', 'corporation', 'and', 'the',
        ];
        $tokens = array_filter(
            $tokens,
            static fn (string $token): bool => $token !== '' && !in_array($token, $ignoredTokens, true),
        );
        return implode('', $tokens);
    }

    /** @return array<int, string> */
    private function listDeliveryAddresses(int $mainId, string $sessionId, string $legacyAddress): array
    {
        if (!$this->hasCustomerDeliveryAddressesTable()) {
            return $legacyAddress === '' ? [] : [$legacyAddress];
        }

        $stmt = $this->db->pdo()->prepare(
            'SELECT laddress FROM tblpatient_delivery_address
             WHERE lmain_id = :main_id AND lsessionid = :session_id
             ORDER BY lsequence ASC, lid ASC'
        );
        $stmt->execute(['main_id' => $mainId, 'session_id' => $sessionId]);
        $addresses = array_map(
            static fn (array $row): string => trim((string) ($row['laddress'] ?? '')),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );
        $addresses = array_values(array_filter($addresses, static fn (string $address): bool => $address !== ''));

        return $addresses !== [] ? $addresses : ($legacyAddress === '' ? [] : [$legacyAddress]);
    }

    /** @return array<int, string> */
    private function normalizeDeliveryAddresses(mixed $value, string $fallback): array
    {
        $raw = is_array($value) ? $value : [];
        if ($raw === [] && trim($fallback) !== '') {
            $raw[] = $fallback;
        }

        $addresses = [];
        $seen = [];
        foreach ($raw as $address) {
            $normalized = trim((string) $address);
            $key = strtolower($normalized);
            if ($normalized === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $addresses[] = $normalized;
        }

        return $addresses;
    }

    /** @param array<int, string> $addresses */
    private function syncDeliveryAddresses(PDO $pdo, int $mainId, string $sessionId, array $addresses): void
    {
        if (!$this->hasCustomerDeliveryAddressesTable()) {
            throw new RuntimeException(
                'Customer delivery addresses are not available yet. Apply migrations/051_create_customer_delivery_addresses.sql and try again.'
            );
        }

        $delete = $pdo->prepare('DELETE FROM tblpatient_delivery_address WHERE lmain_id = :main_id AND lsessionid = :session_id');
        $delete->execute(['main_id' => $mainId, 'session_id' => $sessionId]);
        if ($addresses === []) {
            return;
        }

        $insert = $pdo->prepare(
            'INSERT INTO tblpatient_delivery_address (lmain_id, lsessionid, laddress, lsequence)
             VALUES (:main_id, :session_id, :address, :sequence)'
        );
        foreach ($addresses as $sequence => $address) {
            $insert->execute([
                'main_id' => $mainId,
                'session_id' => $sessionId,
                'address' => $address,
                'sequence' => $sequence,
            ]);
        }
    }

    /**
     * New Prospects must retain how the lead reached James. Existing customer
     * records predate this rule, so their blank values are represented as QBP
     * on read rather than being changed in-place.
     *
     * @param array<string, mixed> $payload
     */
    private function assertProspectSource(array $payload): void
    {
        if ($this->isProspectPayload($payload) && trim((string) ($payload['refer_by'] ?? '')) === '') {
            throw new RuntimeException('source is required when creating a Prospect');
        }
    }

    /** @param array<string, mixed> $payload */
    private function isProspectPayload(array $payload): bool
    {
        return (int) ($payload['status'] ?? 1) === 3
            || str_contains(strtolower((string) ($payload['profile_type'] ?? '')), 'prospect');
    }

    private function formatProspectSource(int $userId, string $source): string
    {
        $source = trim($source);
        $staffName = $this->getAccountDisplayName($userId);
        if ($staffName === '') {
            throw new RuntimeException('unable to identify the staff member creating this Prospect');
        }

        return $staffName . ' - ' . $source;
    }

    public function getAccountDisplayName(int $accountId): string
    {
        if ($accountId <= 0) {
            return '';
        }

        $stmt = $this->db->pdo()->prepare(
            "SELECT TRIM(CONCAT(COALESCE(lfname, ''), ' ', COALESCE(llname, ''))) AS full_name
             FROM tblaccount
             WHERE lid = :id
             LIMIT 1"
        );
        $stmt->bindValue('id', $accountId, PDO::PARAM_INT);
        $stmt->execute();

        return trim((string) ($stmt->fetchColumn() ?: ''));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function updateCustomer(int $mainId, string $sessionId, array $payload): ?array
    {
        $save = fn(): ?array => $this->saveCustomer($mainId, $sessionId, $payload);
        if (!array_key_exists('price_group', $payload) && !array_key_exists('discount_code', $payload)) {
            return $save();
        }
        return $this->withCodesRecorded($mainId, [$sessionId], (int) ($payload['user_id'] ?? 0), $save);
    }

    /**
     * A customer's price code and discount code lead to lower prices, so a change
     * is saved together with its audit entry or not at all.
     *
     * @param list<string> $sessionIds
     */
    private function withCodesRecorded(int $mainId, array $sessionIds, int $userId, callable $save): mixed
    {
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $this->ensureAssignmentHistoryTable();
            $pdo->beginTransaction();
        }
        try {
            $trail = new DiscountTrail($this->db, $mainId, $userId);
            $before = [];
            foreach ($sessionIds as $sessionId) {
                $before[(string) $sessionId] = $trail->customerCodes((string) $sessionId);
            }
            $result = $save();
            foreach ($before as $sessionId => $codes) {
                $trail->customerCodesChanged($codes, $trail->customerCodes((string) $sessionId));
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $result;
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function saveCustomer(int $mainId, string $sessionId, array $payload): ?array
    {
        $existing = $this->getCustomer($mainId, $sessionId);
        if ($existing === null) {
            return null;
        }

        $this->assertCustomerPhoneLengths(
            [
                'phone' => (string) ($payload['phone'] ?? $existing['phone'] ?? ''),
                'mobile' => (string) ($payload['mobile'] ?? $existing['mobile'] ?? ''),
            ],
            $existing
        );

        // Reassignment does not alter the customer's identity. Legacy imports contain
        // some duplicate company names/TINs, so validating an unchanged identity here
        // would prevent otherwise valid Daily Call agent assignments. Keep the guard
        // for an actual company or TIN change.
        $currentCompany = (string) ($existing['company'] ?? '');
        $currentTin = (string) ($existing['tin'] ?? '');
        $nextCompany = (string) ($payload['company'] ?? $currentCompany);
        $nextTin = (string) ($payload['tin'] ?? $currentTin);
        $identityChanged = strtolower(trim($nextCompany)) !== strtolower(trim($currentCompany))
            || $this->normalizeCustomerTin($nextTin) !== $this->normalizeCustomerTin($currentTin);
        if ($identityChanged) {
            $this->assertUniqueCustomerIdentity($mainId, $nextCompany, $nextTin, $sessionId);
        }

        if (array_key_exists('sales_person_id', $payload)) {
            $payload['sales_person_id'] = $this->normalizeSalesPersonIdForAssignment($mainId, $payload['sales_person_id']);
        }
        $salesTeamId = array_key_exists('sales_team_id', $payload)
            ? (($payload['sales_team_id'] === '' || $payload['sales_team_id'] === null) ? null : (int) $payload['sales_team_id'])
            : (isset($existing['sales_team_id']) ? (int) $existing['sales_team_id'] : null);
        $currentSalesTeamId = isset($existing['sales_team_id']) ? (int) $existing['sales_team_id'] : null;
        $salesTeamChanged = array_key_exists('sales_team_id', $payload) && $salesTeamId !== $currentSalesTeamId;
        if ($salesTeamChanged && $salesTeamId !== null) {
            $team = $this->db->pdo()->prepare(
                'SELECT 1 FROM tblteamstaff
                 WHERE lid = :team_id AND lmain_id = :main_id AND COALESCE(lstatus, 1) = 1
                 LIMIT 1'
            );
            $team->execute(['team_id' => $salesTeamId, 'main_id' => $mainId]);
            if (!$team->fetchColumn()) {
                throw new RuntimeException('Selected sales team is unavailable. Refresh the team list and try again.');
            }
        }
        $nextSalesPerson = (string) ($payload['sales_person_id'] ?? $existing['sales_person_id'] ?? '');
        $currentSalesPerson = (string) ($existing['sales_person_id'] ?? '');
        $salesPersonChanged = array_key_exists('sales_person_id', $payload)
            && $nextSalesPerson !== $currentSalesPerson;
        $hasAssignedSalesPerson = trim($nextSalesPerson) !== '';
        if ($salesPersonChanged && $hasAssignedSalesPerson) {
            $this->ensureAssignmentHistoryTable();
        }
        $assignmentDateMissing = empty($existing['assigned_date']);
        $assignmentDateClause = $salesPersonChanged
            ? ",\n    ldate_assigned = " . ($hasAssignedSalesPerson ? 'CURDATE()' : 'NULL')
            : (array_key_exists('sales_person_id', $payload) && $hasAssignedSalesPerson && $assignmentDateMissing
                ? ",\n    ldate_assigned = CURDATE()"
                : '');

        $discountCodeAssignment = $this->hasCustomerDiscountCodeColumn() ? ",\n    ldiscount_code = :discount_code" : '';
        $deliveryAddresses = array_key_exists('delivery_addresses', $payload)
            ? $this->normalizeDeliveryAddresses($payload['delivery_addresses'], (string) ($payload['delivery_address'] ?? $existing['delivery_address'] ?? ''))
            : null;

        $sql = <<<SQL
UPDATE tblpatient
SET
    lcompany = :company,
    lemail = :email,
    lphone = :phone,
    lmobile = :mobile,
    lsales_person = :sales_person{$assignmentDateClause},
    lsales_team = :sales_team,
    lrefer_by = :refer_by,
    laddress = :address,
    ldelivery_address = :delivery_address,
    larea = :area,
    ltin = :tin,
    lprice_group = :price_group{$discountCodeAssignment},
    lbusiness_line = :business_line,
    lterms = :terms,
    ltransaction_type = :transaction_type,
    lvat_type = :vat_type,
    lvat_percent = :vat_percent,
    ldealer_since = :dealer_since,
    ldealer_terms = :dealer_terms,
    lsince = :since_date,
    ldealer_quota = :dealer_quota,
    lcredit = :credit,
    lstatus = :status,
    lnotes = :notes,
    lrecord_image = :record_image,
    lrecord_image_position = :record_image_position,
    lprovince = :province,
    lcity = :city,
    ldebt_type = :debt_type,
    lpreferred_brand = :preferred_brand,
    lprofile_type = :profile_type,
    lverification = :verification
WHERE lmain_id = :main_id
  AND lsessionid = :session_id
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        try {
            $updateParams = [
                'company' => (string) ($payload['company'] ?? $existing['company'] ?? ''),
                'email' => (string) ($payload['email'] ?? $existing['email'] ?? ''),
                'phone' => (string) ($payload['phone'] ?? $existing['phone'] ?? ''),
                'mobile' => (string) ($payload['mobile'] ?? $existing['mobile'] ?? ''),
                'sales_person' => (string) ($payload['sales_person_id'] ?? $existing['sales_person_id'] ?? ''),
                'sales_team' => $salesTeamId,
                'refer_by' => (string) ($payload['refer_by'] ?? $existing['refer_by'] ?? ''),
                'address' => (string) ($payload['address'] ?? $existing['address'] ?? ''),
                'delivery_address' => $deliveryAddresses[0] ?? (string) ($payload['delivery_address'] ?? $existing['delivery_address'] ?? ''),
                'area' => (string) ($payload['area'] ?? $existing['area'] ?? ''),
                'tin' => (string) ($payload['tin'] ?? $existing['tin'] ?? ''),
                'price_group' => (string) ($payload['price_group'] ?? $existing['price_group'] ?? ''),
                'business_line' => (string) ($payload['business_line'] ?? $existing['business_line'] ?? ''),
                'terms' => (string) ($payload['terms'] ?? $existing['terms'] ?? ''),
                'transaction_type' => (string) ($payload['transaction_type'] ?? $existing['transaction_type'] ?? ''),
                'vat_type' => (string) ($payload['vat_type'] ?? $existing['vat_type'] ?? ''),
                'vat_percent' => isset($payload['vat_percent']) ? ((float) $payload['vat_percent']) : (float) ($existing['vat_percent'] ?? 0),
                'dealer_since' => $this->normalizeDateNullable((string) ($payload['dealer_since'] ?? $existing['dealer_since'] ?? ''), 'dealer_since'),
                'dealer_terms' => (string) ($payload['dealer_terms'] ?? $existing['dealer_terms'] ?? ''),
                'since_date' => $this->normalizeDateNullable((string) ($payload['since'] ?? $existing['since'] ?? ''), 'since_date'),
                'dealer_quota' => isset($payload['dealer_quota']) ? (float) $payload['dealer_quota'] : (float) ($existing['dealer_quota'] ?? 0),
                'credit' => isset($payload['credit_limit']) ? (float) $payload['credit_limit'] : (float) ($existing['credit_limit'] ?? 0),
                'status' => isset($payload['status']) ? (int) $payload['status'] : (int) ($existing['status'] ?? 1),
                'notes' => (string) ($payload['notes'] ?? $existing['notes'] ?? ''),
                'record_image' => array_key_exists('record_image', $payload)
                    ? RecordImageValidator::normalize((string) $payload['record_image'])
                    : (string) ($existing['record_image'] ?? ''),
                'record_image_position' => (string) ($payload['record_image_position'] ?? $existing['record_image_position'] ?? '50,50'),
                'province' => (string) ($payload['province'] ?? $existing['province'] ?? ''),
                'city' => (string) ($payload['city'] ?? $existing['city'] ?? ''),
                'debt_type' => (string) ($payload['debt_type'] ?? $existing['debt_type'] ?? 'Good'),
                'preferred_brand' => $this->normalizePreferredBrand((string) ($payload['preferred_brand'] ?? $existing['preferred_brand'] ?? '')),
                'profile_type' => (string) ($payload['profile_type'] ?? $existing['profile_type'] ?? 'Old'),
                'verification' => (string) ($payload['verification'] ?? $existing['verification'] ?? ''),
                'main_id' => $mainId,
                'session_id' => $sessionId,
            ];
            if ($this->hasCustomerDiscountCodeColumn()) {
                $updateParams['discount_code'] = $this->normalizeDiscountCode((string) ($payload['discount_code'] ?? $existing['discount_code'] ?? ''));
            }
            $stmt->execute($updateParams);
            if ($salesPersonChanged && $hasAssignedSalesPerson) {
                $this->recordAssignmentHistory(
                    $this->db->pdo(),
                    $mainId,
                    $sessionId,
                    $nextSalesPerson,
                    isset($payload['user_id']) ? (int) $payload['user_id'] : 0
                );
            }
            $this->savePreviousCustomerName(
                $this->db->pdo(),
                $sessionId,
                (string) ($existing['company'] ?? ''),
                (string) $updateParams['company']
            );
            if ($deliveryAddresses !== null) {
                $this->syncDeliveryAddresses($this->db->pdo(), $mainId, $sessionId, $deliveryAddresses);
            }
        } catch (\Throwable $e) {
            $this->rethrowAsFriendlyValidation($e);
        }

        $auditUserId = isset($payload['user_id']) ? (int) $payload['user_id'] : 0;
        $auditPage = 'Customer Database';
        $auditAction = 'Update';
        $oldVerification = strtolower(trim((string) ($existing['verification'] ?? '')));
        $newVerification = strtolower(trim((string) ($payload['verification'] ?? $existing['verification'] ?? '')));
        $newStatus = isset($payload['status']) ? (int) $payload['status'] : (int) ($existing['status'] ?? 1);
        // Write the verification audit whenever the record ends up Verified but has no
        // 'Verify Prospect' audit yet. Keying on a text transition alone (old != verified)
        // left legacy/imported rows already labelled 'Verified' — but with no audit —
        // stuck: verified_in_system stays 0, so the Daily Call list keeps them Unverified
        // and the Verify button appears to do nothing (row flickers out then returns).
        if ($newVerification === 'verified'
            && ($oldVerification !== 'verified' || !$this->hasVerifyProspectAudit($mainId, $sessionId))) {
            $auditPage = 'Daily Call Monitoring Dashboard';
            $auditAction = 'Verify Prospect';
        } elseif ($newStatus === 4 || $newVerification === 'rejected') {
            $auditPage = 'Daily Call Monitoring Dashboard';
            $auditAction = 'Reject Prospect - Blacklisted';
        }
        (new AuditTrailWriter($this->db->pdo()))->write($mainId, $auditUserId, $auditPage, $auditAction, $sessionId);
        if (array_key_exists('record_image', $payload) && (string) ($payload['record_image'] ?? '') !== (string) ($existing['record_image'] ?? '')) {
            (new AuditTrailWriter($this->db->pdo()))->write(
                $mainId,
                $auditUserId,
                'Customer Database',
                trim((string) ($payload['record_image'] ?? '')) === '' ? 'Remove Record Image' : 'Update Record Image',
                $sessionId
            );
        }

        return $this->getCustomer($mainId, $sessionId);
    }

    /**
     * True when a 'Verify Prospect' audit row already exists for this customer.
     * This is the same signal the Daily Call master list reads as verified_in_system,
     * so if it is missing we must (re)write the audit even when lverification is
     * already 'Verified' (legacy/imported rows), otherwise the row never leaves the
     * Unverified bucket.
     */
    private function hasVerifyProspectAudit(int $mainId, string $sessionId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM tblaudit_trail
             WHERE lmain_id = :main_id
               AND lrefno = :refno
               AND lpage = 'Daily Call Monitoring Dashboard'
               AND laction = 'Verify Prospect'
             LIMIT 1"
        );
        $stmt->execute(['main_id' => $mainId, 'refno' => $sessionId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Keep the one previous company name used by the legacy Customer Database.
     * The current name remains in tblpatient.lcompany; a later rename replaces
     * this value rather than creating a rename-history list.
     */
    private function savePreviousCustomerName(PDO $pdo, string $sessionId, string $currentName, string $nextName): void
    {
        if ($currentName === $nextName) {
            return;
        }

        $existingStmt = $pdo->prepare(
            'SELECT lid
             FROM tlbCustomer_Details
             WHERE lsessionid = :session_id
             ORDER BY lid ASC
             LIMIT 1'
        );
        $existingStmt->execute(['session_id' => $sessionId]);
        $detailId = $existingStmt->fetchColumn();

        if ($detailId === false) {
            $insertStmt = $pdo->prepare(
                'INSERT INTO tlbCustomer_Details (lsessionid, loldname)
                 VALUES (:session_id, :old_name)'
            );
            $insertStmt->execute([
                'session_id' => $sessionId,
                'old_name' => $currentName,
            ]);
            return;
        }

        $updateStmt = $pdo->prepare(
            'UPDATE tlbCustomer_Details
             SET loldname = :old_name
             WHERE lid = :id'
        );
        $updateStmt->execute([
            'old_name' => $currentName,
            'id' => (int) $detailId,
        ]);
    }

    public function bulkUpdateCustomers(int $mainId, array $sessionIds, array $payload): array
    {
        $save = fn(): array => $this->saveCustomersInBulk($mainId, $sessionIds, $payload);
        if (!array_key_exists('price_group', $payload) && !array_key_exists('discount_code', $payload)) {
            return $save();
        }
        $ids = array_values(array_unique(array_filter(array_map(static fn($id): string => trim((string) $id), $sessionIds))));
        return $this->withCodesRecorded($mainId, $ids, (int) ($payload['user_id'] ?? 0), $save);
    }

    private function saveCustomersInBulk(int $mainId, array $sessionIds, array $payload): array
    {
        $normalizedSessionIds = array_values(array_unique(array_filter(array_map(
            static fn ($sessionId): string => trim((string) $sessionId),
            $sessionIds
        ), static fn (string $sessionId): bool => $sessionId !== '')));

        if ($normalizedSessionIds === []) {
            throw new RuntimeException('session_ids must include at least one valid session ID');
        }
        if (array_key_exists('sales_person_id', $payload)) {
            $payload['sales_person_id'] = $this->normalizeSalesPersonIdForAssignment($mainId, $payload['sales_person_id']);
        }

        $fieldMap = [
            'company' => ['column' => 'lcompany', 'value' => static fn ($value): string => (string) $value],
            'email' => ['column' => 'lemail', 'value' => static fn ($value): string => (string) $value],
            'phone' => ['column' => 'lphone', 'value' => static fn ($value): string => (string) $value],
            'mobile' => ['column' => 'lmobile', 'value' => static fn ($value): string => (string) $value],
            'sales_person_id' => ['column' => 'lsales_person', 'value' => static fn ($value): string => (string) $value],
            'sales_team_id' => ['column' => 'lsales_team', 'value' => static fn ($value): ?int => ($value === '' || $value === null) ? null : (int) $value],
            'refer_by' => ['column' => 'lrefer_by', 'value' => static fn ($value): string => (string) $value],
            'address' => ['column' => 'laddress', 'value' => static fn ($value): string => (string) $value],
            'delivery_address' => ['column' => 'ldelivery_address', 'value' => static fn ($value): string => (string) $value],
            'area' => ['column' => 'larea', 'value' => static fn ($value): string => (string) $value],
            'city' => ['column' => 'lcity', 'value' => static fn ($value): string => (string) $value],
            'province' => ['column' => 'lprovince', 'value' => static fn ($value): string => (string) $value],
            'tin' => ['column' => 'ltin', 'value' => static fn ($value): string => (string) $value],
            'price_group' => ['column' => 'lprice_group', 'value' => static fn ($value): string => (string) $value],
            'business_line' => ['column' => 'lbusiness_line', 'value' => static fn ($value): string => (string) $value],
            'terms' => ['column' => 'lterms', 'value' => static fn ($value): string => (string) $value],
            'transaction_type' => ['column' => 'ltransaction_type', 'value' => static fn ($value): string => (string) $value],
            'vat_type' => ['column' => 'lvat_type', 'value' => static fn ($value): string => (string) $value],
            'vat_percent' => ['column' => 'lvat_percent', 'value' => static fn ($value): float => (float) $value],
            'dealer_since' => ['column' => 'ldealer_since', 'value' => fn ($value): ?string => $this->normalizeDateNullable((string) $value, 'dealer_since')],
            'since' => ['column' => 'lsince', 'value' => fn ($value): ?string => $this->normalizeDateNullable((string) $value, 'since')],
            'dealer_quota' => ['column' => 'ldealer_quota', 'value' => static fn ($value): float => (float) $value],
            'credit_limit' => ['column' => 'lcredit', 'value' => static fn ($value): float => (float) $value],
            'status' => ['column' => 'lstatus', 'value' => static fn ($value): int => (int) $value],
            'notes' => ['column' => 'lnotes', 'value' => static fn ($value): string => (string) $value],
            'debt_type' => ['column' => 'ldebt_type', 'value' => static fn ($value): string => (string) $value],
            'preferred_brand' => ['column' => 'lpreferred_brand', 'value' => fn ($value): string => $this->normalizePreferredBrand((string) $value)],
            'profile_type' => ['column' => 'lprofile_type', 'value' => static fn ($value): string => (string) $value],
        ];
        if ($this->hasCustomerDiscountCodeColumn()) {
            $fieldMap['discount_code'] = ['column' => 'ldiscount_code', 'value' => fn ($value): string => $this->normalizeDiscountCode((string) $value)];
        }

        $assignments = [];
        $params = ['main_id' => $mainId];

        foreach ($fieldMap as $apiField => $config) {
            if (!array_key_exists($apiField, $payload)) {
                continue;
            }

            $paramKey = 'set_' . $apiField;
            $assignments[] = sprintf('%s = :%s', $config['column'], $paramKey);
            $params[$paramKey] = $config['value']($payload[$apiField]);
        }

        if (array_key_exists('sales_person_id', $payload)) {
            $params['assignment_date_sales_person_id'] = $params['set_sales_person_id'];
            $assignments[] = "ldate_assigned = CASE
                WHEN NULLIF(TRIM(:assignment_date_sales_person_id), '') IS NULL THEN NULL
                ELSE CURDATE()
            END";
        }

        if ($assignments === []) {
            throw new RuntimeException('No supported fields provided for bulk update');
        }

        $this->assertCustomerPhoneLengths($payload);

        $sessionPlaceholders = [];
        foreach ($normalizedSessionIds as $index => $sessionId) {
            $paramKey = 'session_id_' . $index;
            $sessionPlaceholders[] = ':' . $paramKey;
            $params[$paramKey] = $sessionId;
        }

        $countParams = ['main_id' => $mainId];
        foreach ($normalizedSessionIds as $index => $sessionId) {
            $countParams['session_id_' . $index] = $sessionId;
        }
        $countSql = sprintf(
            'SELECT COUNT(DISTINCT lsessionid) FROM tblpatient WHERE lmain_id = :main_id AND lsessionid IN (%s)',
            implode(', ', $sessionPlaceholders)
        );
        $countStmt = $this->db->pdo()->prepare($countSql);
        $countStmt->execute($countParams);
        if ((int) $countStmt->fetchColumn() !== count($normalizedSessionIds)) {
            throw new RuntimeException('Not all selected customers belong to this account; no customers were reassigned');
        }

        $sql = sprintf(
            'UPDATE tblpatient SET %s WHERE lmain_id = :main_id AND lsessionid IN (%s)',
            implode(', ', $assignments),
            implode(', ', $sessionPlaceholders)
        );

        $stmt = $this->db->pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            if (is_int($value)) {
                $stmt->bindValue($key, $value, PDO::PARAM_INT);
                continue;
            }

            if ($value === null) {
                $stmt->bindValue($key, null, PDO::PARAM_NULL);
                continue;
            }

            $stmt->bindValue($key, (string) $value, PDO::PARAM_STR);
        }
        try {
            $stmt->execute();
        } catch (\Throwable $e) {
            $this->rethrowAsFriendlyValidation($e);
        }

        // Record one assignment-history row per customer when the bulk update
        // assigns a (non-empty) agent. Unassignment is not a history event.
        $bulkSalesPersonId = trim((string) ($payload['sales_person_id'] ?? ''));
        if ($bulkSalesPersonId !== '') {
            $this->ensureAssignmentHistoryTable();
            $bulkAssignedBy = (int) ($payload['user_id'] ?? 0);
            foreach ($normalizedSessionIds as $historySessionId) {
                $this->recordAssignmentHistory(
                    $this->db->pdo(),
                    $mainId,
                    $historySessionId,
                    $bulkSalesPersonId,
                    $bulkAssignedBy
                );
            }
        }

        return [
            'updated' => true,
            'updated_count' => count($normalizedSessionIds),
            'changed_count' => $stmt->rowCount(),
            'session_ids' => $normalizedSessionIds,
        ];
    }

    private function normalizeSalesPersonIdForAssignment(int $mainId, mixed $value): string
    {
        $salesPersonId = trim((string) $value);
        if ($salesPersonId === '') {
            return '';
        }
        if (!ctype_digit($salesPersonId) || (int) $salesPersonId <= 0) {
            throw new RuntimeException('Sales agent assignment must use a valid staff account ID');
        }

        $statement = $this->db->pdo()->prepare(
            'SELECT 1 FROM tblaccount
             WHERE lid = :sales_person_id
               AND (lid = :main_id_owner OR lmother_id = :main_id_staff)
               AND COALESCE(lstatus, 0) = 1
             LIMIT 1'
        );
        $statement->execute([
            'sales_person_id' => (int) $salesPersonId,
            'main_id_owner' => $mainId,
            'main_id_staff' => $mainId,
        ]);
        if (!$statement->fetchColumn()) {
            throw new RuntimeException('Sales agent assignment must use a valid staff account ID');
        }

        return (string) ((int) $salesPersonId);
    }

    public function deleteCustomer(int $mainId, string $sessionId): bool
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $check = $pdo->prepare('SELECT lid FROM tblpatient WHERE lmain_id = :main_id AND lsessionid = :session_id LIMIT 1');
            $check->execute([
                'main_id' => $mainId,
                'session_id' => $sessionId,
            ]);
            if ($check->fetch(PDO::FETCH_ASSOC) === false) {
                $pdo->rollBack();
                return false;
            }

            $deleteCustomer = $pdo->prepare(
                'UPDATE tblpatient
                 SET ldeleted = 1,
                     ldeleted_at = NOW(),
                     ldeleted_by = NULL,
                     ldelete_reason = "",
                     lstatus = 0
                 WHERE lmain_id = :main_id AND lsessionid = :session_id'
            );
            $deleteCustomer->execute([
                'main_id' => $mainId,
                'session_id' => $sessionId,
            ]);

            $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public function addContact(int $mainId, string $sessionId, array $payload): array
    {
        $exists = $this->getCustomer($mainId, $sessionId);
        if ($exists === null) {
            throw new RuntimeException('Customer not found');
        }

        $pdo = $this->db->pdo();
        $id = $this->insertContact($pdo, $mainId, $sessionId, $payload);

        $stmt = $pdo->prepare('SELECT * FROM tblcontact_person WHERE lid = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function updateContact(int $mainId, int $contactId, array $payload): ?array
    {
        $existing = $this->getContactById($mainId, $contactId);
        if ($existing === null) {
            return null;
        }

        $sql = <<<SQL
UPDATE tblcontact_person
SET
    lfname = :first_name,
    lmname = :middle_name,
    llname = :last_name,
    lposition = :position,
    lc_phone = :phone,
    lc_mobile = :mobile,
    lemail = :email,
    laddress = :address,
    lbday = :birthday
WHERE lid = :id
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'first_name' => (string) ($payload['first_name'] ?? $existing['lfname'] ?? ''),
            'middle_name' => (string) ($payload['middle_name'] ?? $existing['lmname'] ?? ''),
            'last_name' => (string) ($payload['last_name'] ?? $existing['llname'] ?? ''),
            'position' => (string) ($payload['position'] ?? $existing['lposition'] ?? ''),
            'phone' => (string) ($payload['phone'] ?? $existing['lc_phone'] ?? ''),
            'mobile' => (string) ($payload['mobile'] ?? $existing['lc_mobile'] ?? ''),
            'email' => (string) ($payload['email'] ?? $existing['lemail'] ?? ''),
            'address' => (string) ($payload['address'] ?? $existing['laddress'] ?? ''),
            'birthday' => $this->normalizeDateNullable((string) ($payload['birthday'] ?? $existing['lbday'] ?? ''), 'birthday'),
            'id' => $contactId,
        ]);

        return $this->getContactById($mainId, $contactId);
    }

    public function deleteContact(int $mainId, int $contactId): bool
    {
        $existing = $this->getContactById($mainId, $contactId);
        if ($existing === null) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare('DELETE FROM tblcontact_person WHERE lid = :id');
        $stmt->execute(['id' => $contactId]);
        return true;
    }

    public function addTerm(int $mainId, string $sessionId, array $payload): array
    {
        $exists = $this->getCustomer($mainId, $sessionId);
        if ($exists === null) {
            throw new RuntimeException('Customer not found');
        }

        $pdo = $this->db->pdo();
        $id = $this->insertTerm($pdo, $sessionId, $payload);
        $stmt = $pdo->prepare('SELECT * FROM tblpatient_terms WHERE lid = :id LIMIT 1');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : [];
    }

    /**
     * @return array{items: array<int, array<string, mixed>>}
     */
    public function getTermsHistory(int $mainId, string $sessionId): array
    {
        $exists = $this->getCustomer($mainId, $sessionId);
        if ($exists === null) {
            throw new RuntimeException('Customer not found');
        }

        return [
            'items' => $this->listTerms($sessionId),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function updateTerm(int $mainId, int $termId, array $payload): ?array
    {
        $existing = $this->getTermById($mainId, $termId);
        if ($existing === null) {
            return null;
        }

        $sql = <<<SQL
UPDATE tblpatient_terms
SET
    lname = :name,
    lclass_code = :class_code,
    lsince = :since_date,
    lquota = :quota
WHERE lid = :id
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'name' => (string) ($payload['name'] ?? $existing['lname'] ?? ''),
            'class_code' => (string) ($payload['class_code'] ?? $existing['lclass_code'] ?? ''),
            'since_date' => $this->normalizeDateNullable((string) ($payload['since'] ?? $existing['lsince'] ?? ''), 'since_date'),
            'quota' => isset($payload['quota']) ? (float) $payload['quota'] : (float) ($existing['lquota'] ?? 0),
            'id' => $termId,
        ]);

        return $this->getTermById($mainId, $termId);
    }

    public function deleteTerm(int $mainId, int $termId): bool
    {
        $existing = $this->getTermById($mainId, $termId);
        if ($existing === null) {
            return false;
        }
        $stmt = $this->db->pdo()->prepare('DELETE FROM tblpatient_terms WHERE lid = :id');
        $stmt->execute(['id' => $termId]);
        return true;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listContacts(string $sessionId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT lid AS id, lsessionid AS session_id, lfname, lmname, llname, lposition, lc_phone, lc_mobile, lemail, laddress, lbday
             FROM tblcontact_person
             WHERE lrefno = :session_id
             ORDER BY lid ASC'
        );
        $stmt->execute(['session_id' => $sessionId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Fetch contact people for a customer page in one query instead of one
     * query per customer. Customer list pages are capped at 500 rows.
     *
     * @param array<int, mixed> $sessionIds
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function listContactsForSessions(array $sessionIds): array
    {
        $sessionIds = array_values(array_unique(array_filter(
            array_map(static fn ($id): string => trim((string) $id), $sessionIds),
            static fn (string $id): bool => $id !== ''
        )));
        if ($sessionIds === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($sessionIds as $index => $sessionId) {
            $placeholder = ':session_' . $index;
            $placeholders[] = $placeholder;
            $params[$placeholder] = $sessionId;
        }

        $stmt = $this->db->pdo()->prepare(
            'SELECT lid AS id, lsessionid AS session_id, lfname, lmname, llname, lposition, lc_phone, lc_mobile, lemail, laddress, lbday
             FROM tblcontact_person
             WHERE lrefno IN (' . implode(',', $placeholders) . ')
             ORDER BY lrefno ASC, lid ASC'
        );
        foreach ($params as $placeholder => $value) {
            $stmt->bindValue($placeholder, $value, PDO::PARAM_STR);
        }
        $stmt->execute();

        $contactsBySession = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $contact) {
            $sessionId = trim((string) ($contact['session_id'] ?? ''));
            if ($sessionId !== '') {
                $contactsBySession[$sessionId][] = $contact;
            }
        }
        return $contactsBySession;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listTerms(string $sessionId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT lid AS id, lrefno AS term_refno, lmonth, lname, lsince, lclass_code, lquota, lstatus
             FROM tblpatient_terms
             WHERE lpatient = :session_id
             ORDER BY lsince DESC, lid DESC'
        );
        $stmt->execute(['session_id' => $sessionId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getContactById(int $mainId, int $contactId): ?array
    {
        $sql = <<<SQL
SELECT cp.*
FROM tblcontact_person cp
INNER JOIN tblpatient p ON p.lsessionid = cp.lrefno
WHERE p.lmain_id = :main_id
  AND cp.lid = :id
LIMIT 1
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'main_id' => $mainId,
            'id' => $contactId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getTermById(int $mainId, int $termId): ?array
    {
        $sql = <<<SQL
SELECT t.*
FROM tblpatient_terms t
INNER JOIN tblpatient p ON p.lsessionid = t.lpatient
WHERE p.lmain_id = :main_id
  AND t.lid = :id
LIMIT 1
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'main_id' => $mainId,
            'id' => $termId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    private function insertContact(PDO $pdo, int $mainId, string $sessionId, array $payload): int
    {
        $firstName = trim((string) ($payload['first_name'] ?? $payload['name'] ?? ''));
        if ($firstName === '') {
            throw new RuntimeException('contact first_name is required');
        }

        $contactSession = date('ymdhis') . random_int(1000, 99999999);
        $stmt = $pdo->prepare(
            'INSERT INTO tblcontact_person
             (lmainid, lrefno, lfname, lmname, llname, lgender, lbday, laddress, lc_mobile, lc_phone, lemail, lposition, lsessionid)
             VALUES
             (:main_id, :refno, :first_name, :middle_name, :last_name, :gender, :birthday, :address, :mobile, :phone, :email, :position, :session_id)'
        );
        $stmt->execute([
            'main_id' => (string) $mainId,
            'refno' => $sessionId,
            'first_name' => $firstName,
            'middle_name' => (string) ($payload['middle_name'] ?? ''),
            'last_name' => (string) ($payload['last_name'] ?? ''),
            'gender' => (string) ($payload['gender'] ?? ''),
            'birthday' => $this->normalizeDateNullable((string) ($payload['birthday'] ?? ''), 'birthday'),
            'address' => (string) ($payload['address'] ?? ''),
            'mobile' => (string) ($payload['mobile'] ?? ''),
            'phone' => (string) ($payload['phone'] ?? ''),
            'email' => (string) ($payload['email'] ?? ''),
            'position' => (string) ($payload['position'] ?? ''),
            'session_id' => $contactSession,
        ]);
        return (int) $pdo->lastInsertId();
    }

    private function insertTerm(PDO $pdo, string $sessionId, array $payload): int
    {
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('term name is required');
        }

        $termRefno = date('ymdhis') . random_int(1000, 99999999);
        $stmt = $pdo->prepare(
            'INSERT INTO tblpatient_terms
             (lpatient, lrefno, lmonth, lname, lstatus, lsince, lclass_code, lquota)
             VALUES
             (:patient, :refno, :months, :name, :status, :since_date, :class_code, :quota)'
        );
        $stmt->execute([
            'patient' => $sessionId,
            'refno' => $termRefno,
            'months' => (string) ($payload['months'] ?? ''),
            'name' => $name,
            'status' => isset($payload['status']) ? (int) $payload['status'] : 0,
            'since_date' => $this->normalizeDateNullable((string) ($payload['since'] ?? date('Y-m-d')), 'since_date'),
            'class_code' => (string) ($payload['class_code'] ?? ''),
            'quota' => isset($payload['quota']) ? (float) $payload['quota'] : 0,
        ]);
        return (int) $pdo->lastInsertId();
    }

    /** An ID for a new customer that no other customer has, including deleted ones. */
    public function newSessionId(int $mainId): string
    {
        return $this->firstUnusedSessionId(
            static fn(): string => (string) random_int(10, 15) . date('YmdHis') . (string) random_int(1, 10000) . (string) $mainId
        );
    }

    /** @param callable(): string $candidate */
    private function firstUnusedSessionId(callable $candidate): string
    {
        $taken = $this->db->pdo()->prepare('SELECT 1 FROM tblpatient WHERE lsessionid = :session_id LIMIT 1');
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $sessionId = $candidate();
            $taken->execute(['session_id' => $sessionId]);
            if ($taken->fetchColumn() === false) {
                return $sessionId;
            }
        }
        throw new RuntimeException('Could not create a customer ID. Please try again.');
    }

    private function normalizeCustomerTin(string $tin): string
    {
        return strtoupper(str_replace([' ', '-'], '', trim($tin)));
    }

    private function assertUniqueCustomerIdentity(
        int $mainId,
        string $company,
        string $tin,
        string $excludeSessionId = '',
        bool $allowOverride = false,
        bool $allowExactName = false
    ): void {
        $company = trim($company);
        $tinNormalized = $this->normalizeCustomerTin($tin);

        $sql = <<<SQL
SELECT COALESCE(p.lcompany, '') AS company,
       LOWER(TRIM(p.lcompany)) = LOWER(:company_match) AS company_matches
FROM tblpatient p
WHERE p.lmain_id = :main_id
  AND COALESCE(p.ldeleted, 0) = 0
  AND (
    LOWER(TRIM(p.lcompany)) = LOWER(:company)
    OR (
      :tin_present = 1
      AND REPLACE(REPLACE(UPPER(TRIM(p.ltin)), ' ', ''), '-', '') = :tin_normalized
    )
  )
SQL;
        $params = [
            'main_id' => $mainId,
            'company' => $company,
            'company_match' => $company,
            'tin_present' => $tinNormalized === '' ? 0 : 1,
            'tin_normalized' => $tinNormalized,
        ];
        if ($excludeSessionId !== '') {
            $sql .= ' AND p.lsessionid <> :exclude_session_id';
            $params['exclude_session_id'] = $excludeSessionId;
        }
        $sql .= ' ORDER BY company_matches DESC LIMIT 1';

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return;
        }

        $existingCompany = trim((string) ($row['company'] ?? ''));
        // A reason may override a shared TIN. An identical company name needs a
        // Master User's approval of the duplicate request; the owner decides.
        if ((int) ($row['company_matches'] ?? 0) === 1 && !$allowExactName) {
            throw new RuntimeException(
                'This customer is already recorded: ' . $existingCompany
                . '. Use the existing record, or add the branch or location to the name if this is a different business.'
            );
        }
        if ($allowOverride) {
            return;
        }

        throw new RuntimeException('This customer is already recorded: ' . $existingCompany . '.');
    }

    private function assertCustomerPhoneLengths(array $payload, ?array $existing = null): void
    {
        $phone = trim((string) ($payload['phone'] ?? ''));
        $mobile = trim((string) ($payload['mobile'] ?? ''));
        $existingPhone = $existing !== null ? trim((string) ($existing['phone'] ?? '')) : null;
        $existingMobile = $existing !== null ? trim((string) ($existing['mobile'] ?? '')) : null;

        // Allow unchanged legacy oversize values through on update; only reject newly introduced ones.
        // Keep customer save available on PHP deployments without ext-mbstring.
        if (
            $phone !== ''
            && strlen($phone) > self::CUSTOMER_PHONE_MAX_LENGTH
            && $phone !== $existingPhone
        ) {
            throw new RuntimeException('Please enter a valid telephone number. The customer telephone field allows up to 15 characters only.');
        }

        if (
            $mobile !== ''
            && strlen($mobile) > self::CUSTOMER_PHONE_MAX_LENGTH
            && $mobile !== $existingMobile
        ) {
            throw new RuntimeException('Please enter a valid phone number. The customer mobile field allows up to 15 characters only.');
        }
    }

    private function rethrowAsFriendlyValidation(\Throwable $e): never
    {
        $message = trim($e->getMessage());

        if (stripos($message, "Data too long for column 'lphone'") !== false) {
            throw new RuntimeException('Please enter a valid telephone number. The customer telephone field allows up to 15 characters only.', 0, $e);
        }

        if (stripos($message, "Data too long for column 'lmobile'") !== false) {
            throw new RuntimeException('Please enter a valid phone number. The customer mobile field allows up to 15 characters only.', 0, $e);
        }

        throw $e;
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

    private function normalizeDiscountCode(string $value): string
    {
        $normalized = preg_replace('/[\s_-]+/', ' ', strtolower(trim($value))) ?? '';
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? '';

        return in_array($normalized, ['regular', 'vip silver', 'vip gold', 'vip platinum'], true)
            ? $normalized
            : 'regular';
    }

    private function hasCustomerDiscountCodeColumn(): bool
    {
        if ($this->hasCustomerDiscountCodeColumn !== null) {
            return $this->hasCustomerDiscountCodeColumn;
        }

        try {
            $stmt = $this->db->pdo()->query('SHOW COLUMNS FROM tblpatient LIKE "ldiscount_code"');
            $this->hasCustomerDiscountCodeColumn = $stmt !== false && $stmt->fetch(PDO::FETCH_ASSOC) !== false;
        } catch (\Throwable) {
            $this->hasCustomerDiscountCodeColumn = false;
        }

        return $this->hasCustomerDiscountCodeColumn;
    }

    private function hasCustomerDeliveryAddressesTable(): bool
    {
        if ($this->hasCustomerDeliveryAddressesTable !== null) {
            return $this->hasCustomerDeliveryAddressesTable;
        }

        try {
            $stmt = $this->db->pdo()->query("SHOW TABLES LIKE 'tblpatient_delivery_address'");
            $this->hasCustomerDeliveryAddressesTable = $stmt !== false && $stmt->fetch(PDO::FETCH_NUM) !== false;
        } catch (\Throwable) {
            $this->hasCustomerDeliveryAddressesTable = false;
        }

        return $this->hasCustomerDeliveryAddressesTable;
    }

    private function normalizeDateNullable(string $value, string $fieldName = 'date'): ?string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }
        $normalized = CustomerLedgerCalculator::normalizeDate($trimmed);
        if ($normalized === null) {
            if (str_starts_with($trimmed, '1970-01-01') || str_starts_with($trimmed, '0000-00-00')) {
                return null;
            }
            throw new RuntimeException("Invalid date format for field '{$fieldName}'. Please use YYYY-MM-DD.");
        }
        return $normalized;
    }

    private function bindParams(\PDOStatement $stmt, array $params, bool $bindLimitOffset): void
    {
        foreach ($params as $key => $value) {
            if (($key === 'limit' || $key === 'offset') && !$bindLimitOffset) {
                continue;
            }

            if (($key === 'limit' || $key === 'offset') && $bindLimitOffset) {
                $stmt->bindValue($key, (int) $value, PDO::PARAM_INT);
                continue;
            }

            if (is_int($value)) {
                $stmt->bindValue($key, $value, PDO::PARAM_INT);
                continue;
            }

            $stmt->bindValue($key, (string) $value, PDO::PARAM_STR);
        }
    }

    /**
     * Lightweight query for the Sales Map: returns customer counts per province.
     *
     * Resolution order for province:
     *   1. tblpatient.lprovince  (if filled)
     *   2. Match the last part of tblpatient.laddress against refprovince.provDesc
     *
     * @return array<int, array{province: string, customer_count: int}>
     */
    /**
     * Mapping from DB province names (UPPER) to GeoJSON PROVINCE values.
     * The GeoJSON source is macoymejia/geojsonph Province/Provinces.json.
     */
    /**
     * Single source of truth for resolving a customer's province from
     * the raw DB row. Mirrors the logic used by getCustomerCountsByProvince
     * and the list endpoint so all three consumers stay in sync.
     *
     * Returns the SQL fragment (without alias) that produces a column
     * containing the resolved province name as stored in DB (not yet
     * mapped to the GeoJSON canonical name). Use resolveGeoJsonProvince()
     * to normalize to the GeoJSON form used by the Sales Map.
     */
    private function provinceResolutionSqlExpression(): string
    {
        return <<<SQL
CASE
    WHEN COALESCE(TRIM(p.lprovince), '') <> ''
        THEN TRIM(p.lprovince)
    ELSE (
        SELECT rp.provDesc
        FROM refprovince rp
        WHERE UPPER(p.laddress) LIKE CONCAT('%', UPPER(rp.provDesc), '%')
        ORDER BY CHAR_LENGTH(rp.provDesc) DESC
        LIMIT 1
    )
END
SQL;
    }

    /**
     * Apply the province resolution to a list of fetched customer rows in-place.
     * Each row's `province` field is overwritten with the GeoJSON-canonical
     * name (or '' when no resolution is possible).
     *
     * @param array<int, array<string, mixed>> $items
     */
    private function applyProvinceResolution(array $items): array
    {
        if ($items === []) {
            return $items;
        }

        // Fetch (session_id → resolved_province) for the whole page in one
        // round trip instead of N correlated subqueries.
        $sessionIds = [];
        foreach ($items as $row) {
            $sid = trim((string) ($row['session_id'] ?? ''));
            if ($sid !== '') {
                $sessionIds[$sid] = true;
            }
        }
        if ($sessionIds === []) {
            return $items;
        }

        $placeholders = [];
        $params = [];
        $i = 0;
        foreach (array_keys($sessionIds) as $sid) {
            $key = ':sid' . $i++;
            $placeholders[] = $key;
            $params[$key] = $sid;
        }
        $in = implode(',', $placeholders);

        $expr = $this->provinceResolutionSqlExpression();
        $sql = "SELECT p.lsessionid, {$expr} AS resolved_province
                FROM tblpatient p
                WHERE p.lsessionid IN ({$in})";

        $stmt = $this->db->pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }
        $stmt->execute();

        $resolved = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sid = (string) ($row['lsessionid'] ?? '');
            $raw = $row['resolved_province'] ?? null;
            $rawStr = $raw === null ? '' : trim((string) $raw);
            $resolved[$sid] = $rawStr === '' ? '' : (string) (self::resolveGeoJsonProvince($rawStr) ?? '');
        }

        foreach ($items as &$item) {
            $sid = trim((string) ($item['session_id'] ?? ''));
            $item['province'] = $resolved[$sid] ?? '';
        }
        unset($item);

        return $items;
    }

    private const GEOJSON_PROVINCE_MAP = [
        'ABRA' => 'Abra',
        'AGUSAN DEL NORTE' => 'Agusan del Norte',
        'AGUSAN DEL SUR' => 'Agusan del Sur',
        'AKLAN' => 'Aklan',
        'ALBAY' => 'Albay',
        'ANTIQUE' => 'Antique',
        'APAYAO' => 'Apayao',
        'AURORA' => 'Aurora',
        'BASILAN' => 'Basilan',
        'BATAAN' => 'Bataan',
        'BATANES' => 'Batanes',
        'BATANGAS' => 'Batangas',
        'BENGUET' => 'Benguet',
        'BILIRAN' => 'Biliran',
        'BOHOL' => 'Bohol',
        'BUKIDNON' => 'Bukidnon',
        'BULACAN' => 'Bulacan',
        'CAGAYAN' => 'Cagayan',
        'CAMARINES NORTE' => 'Camarines Norte',
        'CAMARINES SUR' => 'Camarines Sur',
        'CAMIGUIN' => 'Camiguin',
        'CAPIZ' => 'Capiz',
        'CATANDUANES' => 'Catanduanes',
        'CAVITE' => 'Cavite',
        'CEBU' => 'Cebu',
        'COMPOSTELA VALLEY' => 'Compostela Valley',
        'DAVAO DE ORO' => 'Compostela Valley',
        'DAVAO DEL NORTE' => 'Davao del Norte',
        'DAVAO DEL SUR' => 'Davao del Sur',
        'DAVAO OCCIDENTAL' => 'Davao del Sur',
        'DAVAO ORIENTAL' => 'Davao Oriental',
        'DINAGAT ISLANDS' => 'Dinagat Islands',
        'EASTERN SAMAR' => 'Eastern Samar',
        'GUIMARAS' => 'Guimaras',
        'IFUGAO' => 'Ifugao',
        'ILOCOS NORTE' => 'Ilocos Norte',
        'ILOCOS SUR' => 'Ilocos Sur',
        'ILOILO' => 'Iloilo',
        'ISABELA' => 'Isabela',
        'CITY OF ISABELA' => 'Isabela',
        'KALINGA' => 'Kalinga',
        'LA UNION' => 'La Union',
        'LAGUNA' => 'Laguna',
        'LANAO DEL NORTE' => 'Lanao del Norte',
        'LANAO DEL SUR' => 'Lanao del Sur',
        'LEYTE' => 'Leyte',
        'MAGUINDANAO' => 'Maguindanao',
        'MARINDUQUE' => 'Marinduque',
        'MASBATE' => 'Masbate',
        'MOUNTAIN PROVINCE' => 'Mountain Province',
        'MISAMIS OCCIDENTAL' => 'Misamis Occidental',
        'MISAMIS ORIENTAL' => 'Misamis Oriental',
        'NEGROS OCCIDENTAL' => 'Negros Occidental',
        'NEGROS ORIENTAL' => 'Negros Oriental',
        'COTABATO (NORTH COTABATO)' => 'North Cotabato',
        'NORTH COTABATO' => 'North Cotabato',
        'NORTHERN SAMAR' => 'Northern Samar',
        'NUEVA ECIJA' => 'Nueva Ecija',
        'NUEVA VIZCAYA' => 'Nueva Vizcaya',
        'OCCIDENTAL MINDORO' => 'Occidental Mindoro',
        'ORIENTAL MINDORO' => 'Oriental Mindoro',
        'PALAWAN' => 'Palawan',
        'PAMPANGA' => 'Pampanga',
        'PANGASINAN' => 'Pangasinan',
        'QUEZON' => 'Quezon',
        'QUIRINO' => 'Quirino',
        'RIZAL' => 'Rizal',
        'ROMBLON' => 'Romblon',
        'SAMAR (WESTERN SAMAR)' => 'Samar',
        'SAMAR' => 'Samar',
        'SARANGANI' => 'Sarangani',
        'SIQUIJOR' => 'Siquijor',
        'SORSOGON' => 'Sorsogon',
        'SOUTH COTABATO' => 'South Cotabato',
        'SOUTHERN LEYTE' => 'Southern Leyte',
        'SULTAN KUDARAT' => 'Sultan Kudarat',
        'SULU' => 'Sulu',
        'SURIGAO DEL NORTE' => 'Surigao del Norte',
        'SURIGAO DEL SUR' => 'Surigao del Sur',
        'TARLAC' => 'Tarlac',
        'TAWI-TAWI' => 'Tawi-Tawi',
        'ZAMBALES' => 'Zambales',
        'ZAMBOANGA DEL NORTE' => 'Zamboanga del Norte',
        'ZAMBOANGA DEL SUR' => 'Zamboanga del Sur',
        'ZAMBOANGA SIBUGAY' => 'Zamboanga Sibugay',
        // Canonical names must round-trip to themselves. These rows are added
        // because the summary endpoint already emits GeoJSON-canonical names
        // for some records (e.g. when lprovince is filled with the canonical
        // form). Without these, resolveGeoJsonProvince() would return null and
        // the matching list rows would lose their province.
        'COMPOSTELA VALLEY' => 'Compostela Valley',
        'NORTH COTABATO' => 'North Cotabato', // already present, kept for self-round-trip
        'METROPOLITAN MANILA' => 'Metropolitan Manila',
        'MAGUINDANAO' => 'Maguindanao', // self-round-trip
        // NCR districts all map to Metropolitan Manila
        'NCR, CITY OF MANILA, FIRST DISTRICT' => 'Metropolitan Manila',
        'CITY OF MANILA' => 'Metropolitan Manila',
        'NCR, SECOND DISTRICT' => 'Metropolitan Manila',
        'NCR, THIRD DISTRICT' => 'Metropolitan Manila',
        'NCR, FOURTH DISTRICT' => 'Metropolitan Manila',
        'COTABATO CITY' => 'Maguindanao',
        'METRO MANILA' => 'Metropolitan Manila',
        'MANILA' => 'Metropolitan Manila',
    ];

    /**
     * Map a raw DB province name to its GeoJSON equivalent.
     * Public so it can be unit-tested without a database.
     */
    public static function resolveGeoJsonProvince(string $raw): ?string
    {
        $upper = strtoupper(trim($raw));
        return self::GEOJSON_PROVINCE_MAP[$upper] ?? null;
    }

    public function getCustomerCountsByProvince(int $mainId): array
    {
        $expr = $this->provinceResolutionSqlExpression();
        $sql = <<<SQL
SELECT
    UPPER(TRIM(resolved_province)) AS province,
    COUNT(*) AS customer_count
FROM (
    SELECT
        {$expr} AS resolved_province
    FROM tblpatient p
    WHERE p.lmain_id = :main_id
      AND COALESCE(p.lstatus, 1) = 1
      AND COALESCE(p.lprofile_type, 'Old') <> 'Prospect'
) sub
WHERE resolved_province IS NOT NULL
  AND resolved_province <> ''
GROUP BY UPPER(TRIM(resolved_province))
ORDER BY customer_count DESC
SQL;

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Re-key by GeoJSON province name and merge counts for aliases
        $merged = [];
        foreach ($rows as $row) {
            $geoName = self::resolveGeoJsonProvince((string) $row['province']);
            if ($geoName === null) {
                continue; // skip unrecognised values
            }
            if (!isset($merged[$geoName])) {
                $merged[$geoName] = 0;
            }
            $merged[$geoName] += (int) $row['customer_count'];
        }

        $result = [];
        foreach ($merged as $province => $count) {
            $result[] = ['province' => $province, 'customer_count' => $count];
        }

        usort($result, static fn ($a, $b) => $b['customer_count'] <=> $a['customer_count']);

        return $result;
    }
}
