<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Support\AccountingReadGuard;
use DateTimeImmutable;
use PDO;
use RuntimeException;

final class StatementOfAccountRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    public function listCustomers(int $mainId, string $search = '', int $limit = 100, ?string $userType = null): array
    {
        $loadAllCustomers = $limit === 0 && trim($search) === '';
        // Prospects without sales history have no statement (case 182).
        $customerOnly = CustomerDatabaseRepository::isCustomerSql('p');
        $params = [];
        if (trim((string) $userType) !== '1') {
            $sql = <<<SQL
SELECT
    p.lsessionid AS session_id,
    COALESCE(NULLIF(TRIM(p.lpatient_code), ''), '') AS customer_code,
    COALESCE(NULLIF(TRIM(p.lcompany), ''), '') AS company,
    COALESCE(NULLIF(TRIM(p.lstatus), ''), '') AS status
FROM tblpatient p
WHERE p.lmain_id = :main_id
  AND COALESCE(p.lstatus, 0) IN (0, 1)
  AND COALESCE(p.ldeleted, 0) = 0
  AND {$customerOnly}
SQL;
            $params['main_id'] = $mainId;
        } else {
            $sql = <<<SQL
SELECT
    p.lsessionid AS session_id,
    COALESCE(NULLIF(TRIM(p.lpatient_code), ''), '') AS customer_code,
    COALESCE(NULLIF(TRIM(p.lcompany), ''), '') AS company,
    COALESCE(NULLIF(TRIM(p.lstatus), ''), '') AS status
FROM tblpatient p
WHERE COALESCE(p.lstatus, 0) IN (0, 1)
  AND COALESCE(p.ldeleted, 0) = 0
  AND {$customerOnly}
SQL;
        }

        $trimmedSearch = trim($search);
        if ($trimmedSearch !== '') {
            $sql .= ' AND ('
                . 'p.lcompany LIKE :search_company '
                . 'OR p.lpatient_code LIKE :search_code '
                . 'OR p.lsessionid LIKE :search_session'
                . ')';
            $like = '%' . $trimmedSearch . '%';
            $params['search_company'] = $like;
            $params['search_code'] = $like;
            $params['search_session'] = $like;
        }

        $sql .= ' ORDER BY p.lcompany ASC, p.lid DESC';
        if (!$loadAllCustomers) {
            $sql .= ' LIMIT :limit';
        }
        $stmt = $this->db->pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            if ($key === 'main_id') {
                $stmt->bindValue($key, (int) $value, PDO::PARAM_INT);
                continue;
            }
            $stmt->bindValue($key, (string) $value, PDO::PARAM_STR);
        }
        if (!$loadAllCustomers) {
            $stmt->bindValue('limit', max(1, min(500, $limit)), PDO::PARAM_INT);
        }
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getStatementOfAccount(
        string $customerId,
        string $reportType,
        string $dateType,
        ?string $dateFrom,
        ?string $dateTo,
        ?int $year = null
    ): array {
        $customer = $this->findCustomerBySession($customerId);
        if ($customer === null) {
            throw new RuntimeException('Customer not found');
        }

        if (strtolower(trim($reportType)) === 'yearly') {
            return $this->buildYearlyStatement($customer, $year ?? (int) date('Y'));
        }

        [$normalizedDateType, $fromDate, $toDate] = $this->resolveDateRange($dateType, $dateFrom, $dateTo);
        $normalizedReportType = strtolower(trim($reportType)) === 'summary' ? 'summary' : 'detailed';

        return $normalizedReportType === 'summary'
            ? $this->buildSummaryReport($customer, $normalizedDateType, $fromDate, $toDate)
            : $this->buildDetailedReport($customer, $normalizedDateType, $fromDate, $toDate);
    }

    private function buildDetailedReport(array $customer, string $dateType, ?string $fromDate, ?string $toDate): array
    {
        $customerId = (string) ($customer['lsessionid'] ?? '');

        $dateWhere = '';
        $params = ['customer_id' => $customerId];
        if ($fromDate !== null && $toDate !== null) {
            $dateWhere = ' AND DATE(l.ldatetime) >= :date_from AND DATE(l.ldatetime) <= :date_to';
            $params['date_from'] = $fromDate;
            $params['date_to'] = $toDate;
        }

        $dateWhere .= ' AND l.lmainid = :ledger_main_id AND ' . AccountingReadGuard::ledger('l');
        $params['ledger_main_id'] = (string) ($customer['lmain_id'] ?? '');
        $rowsSql = <<<SQL
SELECT
    l.lid,
    l.lrefno,
    COALESCE(l.lmesssage, '') AS reference,
    COALESCE(l.ldebit, 0) AS amount,
    COALESCE(l.ldatetime, '') AS ldatetime,
    COALESCE(l.created_at, '') AS created_at,
    COALESCE(l.lremarks, '') AS remarks,
    COALESCE(
        (
            SELECT t.lterms
            FROM tbltransaction t
            WHERE t.invoice_refno = l.lrefno OR t.ldr_refno = l.lrefno
            ORDER BY t.lid DESC
            LIMIT 1
        ),
        ''
    ) AS lterms
FROM tblledger l
WHERE l.lcustomerid = :customer_id
  AND l.ltype = 'Debit'
  AND COALESCE(l.lref_name, '') <> 'Debit Memo'
{$dateWhere}
ORDER BY l.ldatetime ASC, l.lid ASC
SQL;

        $rowsStmt = $this->db->pdo()->prepare($rowsSql);
        foreach ($params as $key => $value) {
            $rowsStmt->bindValue($key, (string) $value, PDO::PARAM_STR);
        }
        $rowsStmt->execute();
        $rawRows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);

        $creditSql = <<<SQL
SELECT COALESCE(SUM(l.lcredit), 0)
FROM tblledger l
WHERE l.lcustomerid = :customer_id
  AND l.ltype = 'Credit'
{$dateWhere}
SQL;
        $creditStmt = $this->db->pdo()->prepare($creditSql);
        foreach ($params as $key => $value) {
            $creditStmt->bindValue($key, (string) $value, PDO::PARAM_STR);
        }
        $creditStmt->execute();
        $creditSum = (float) ($creditStmt->fetchColumn() ?: 0);

        $freightSql = <<<SQL
SELECT COALESCE(SUM(l.ldebit), 0)
FROM tblledger l
WHERE l.lcustomerid = :customer_id
  AND l.ltype = 'Debit'
  AND l.lref_name = 'Debit Memo'
{$dateWhere}
SQL;
        $freightStmt = $this->db->pdo()->prepare($freightSql);
        foreach ($params as $key => $value) {
            $freightStmt->bindValue($key, (string) $value, PDO::PARAM_STR);
        }
        $freightStmt->execute();
        $freightSum = (float) ($freightStmt->fetchColumn() ?: 0);

        // Old-system SOA logic: usable credits are total credits minus freight debits.
        $creditPool = max(0.0, $creditSum - $freightSum);
        $totalAmount = 0.0;
        $totalAmountPaid = 0.0;
        $totalBalance = 0.0;
        $rows = [];

        foreach ($rawRows as $row) {
            $amount = (float) ($row['amount'] ?? 0);
            $amountPaid = min($creditPool, $amount);
            $balance = max(0.0, $amount - $amountPaid);
            $creditPool = max(0.0, $creditPool - $amountPaid);

            $totalAmount += $amount;
            $totalAmountPaid += $amountPaid;
            $totalBalance += $balance;

            $rows[] = [
                'id' => (int) ($row['lid'] ?? 0),
                'terms' => (string) ($row['lterms'] ?? ''),
                'date' => $this->normalizeDate((string) ($row['ldatetime'] ?? '')),
                'datetime' => (string) ($row['ldatetime'] ?? ''),
                'created_at' => (string) ($row['created_at'] ?? ''),
                'reference' => (string) ($row['reference'] ?? ''),
                'amount' => $amount,
                'amount_paid' => $amountPaid,
                'balance' => $balance,
                'remarks' => (string) ($row['remarks'] ?? ''),
            ];
        }

        return [
            'customer' => $this->mapCustomer($customer),
            'report_type' => 'detailed',
            'date_type' => $dateType,
            'date_from' => $fromDate,
            'date_to' => $toDate,
            'rows' => $rows,
            'totals' => [
                'amount' => $totalAmount,
                'amount_paid' => $totalAmountPaid,
                'balance' => $totalBalance,
                'row_count' => count($rows),
            ],
            'meta' => [
                'credit_pool' => max(0.0, $creditSum - $freightSum),
                'credit_sum' => $creditSum,
                'freight_sum' => $freightSum,
            ],
        ];
    }

    private function buildSummaryReport(array $customer, string $dateType, ?string $fromDate, ?string $toDate): array
    {
        $customerId = (string) ($customer['lsessionid'] ?? '');

        $dateWhere = '';
        $params = ['customer_id' => $customerId];
        if ($fromDate !== null && $toDate !== null) {
            $dateWhere = ' AND DATE(l.ldatetime) >= :date_from AND DATE(l.ldatetime) <= :date_to';
            $params['date_from'] = $fromDate;
            $params['date_to'] = $toDate;
        }

        $dateWhere .= ' AND l.lmainid = :ledger_main_id AND ' . AccountingReadGuard::ledger('l');
        $params['ledger_main_id'] = (string) ($customer['lmain_id'] ?? '');
        $summarySql = <<<SQL
SELECT
    YEAR(l.ldatetime) AS year,
    MONTH(l.ldatetime) AS month,
    SUM(COALESCE(l.ldebit, 0)) AS total_debit,
    SUM(COALESCE(l.lcredit, 0)) AS total_credit
FROM tblledger l
WHERE l.lcustomerid = :customer_id
{$dateWhere}
GROUP BY YEAR(l.ldatetime), MONTH(l.ldatetime)
ORDER BY YEAR(l.ldatetime) ASC, MONTH(l.ldatetime) ASC
SQL;

        $summaryStmt = $this->db->pdo()->prepare($summarySql);
        foreach ($params as $key => $value) {
            $summaryStmt->bindValue($key, (string) $value, PDO::PARAM_STR);
        }
        $summaryStmt->execute();
        $groups = $summaryStmt->fetchAll(PDO::FETCH_ASSOC);

        $runningBalance = 0.0;
        $totalDebit = 0.0;
        $totalCredit = 0.0;
        $summaryRows = [];

        foreach ($groups as $group) {
            $year = (int) ($group['year'] ?? 0);
            $month = (int) ($group['month'] ?? 0);
            $debit = (float) ($group['total_debit'] ?? 0);
            $credit = (float) ($group['total_credit'] ?? 0);

            $runningBalance += $debit - $credit;
            $totalDebit += $debit;
            $totalCredit += $credit;

            $summaryRows[] = [
                'year' => $year,
                'month' => $month,
                'month_name' => date('F', mktime(0, 0, 0, max(1, $month), 1)),
                'total_debit' => $debit,
                'total_credit' => $credit,
                'balance' => $runningBalance,
            ];
        }

        return [
            'customer' => $this->mapCustomer($customer),
            'report_type' => 'summary',
            'date_type' => $dateType,
            'date_from' => $fromDate,
            'date_to' => $toDate,
            'summary_rows' => $summaryRows,
            'totals' => [
                'amount' => $totalDebit,
                'amount_paid' => $totalCredit,
                'balance' => $runningBalance,
                'row_count' => count($summaryRows),
            ],
        ];
    }

    /**
     * Owner's statement format (case 197): one calendar year of ledger entries,
     * opened by the balance carried in from earlier years. Payments are dated by
     * their check date and keep the DCR posting date in the description.
     */
    private function buildYearlyStatement(array $customer, int $year): array
    {
        $currentYear = (int) date('Y');
        if ($year < 2000 || $year > $currentYear) {
            $year = $currentYear;
        }
        $yearStart = sprintf('%04d-01-01', $year);
        $yearEnd = sprintf('%04d-12-31', $year);
        $statementDate = $year === $currentYear ? date('Y-m-d') : $yearEnd;

        $guard = ' AND l.lmainid = :ledger_main_id AND ' . AccountingReadGuard::ledger('l');
        $baseParams = [
            'customer_id' => (string) ($customer['lsessionid'] ?? ''),
            'ledger_main_id' => (string) ($customer['lmain_id'] ?? ''),
        ];

        $previousStmt = $this->db->pdo()->prepare(<<<SQL
SELECT COALESCE(SUM(COALESCE(l.ldebit, 0)), 0) - COALESCE(SUM(COALESCE(l.lcredit, 0)), 0)
FROM tblledger l
WHERE l.lcustomerid = :customer_id
  AND DATE(l.ldatetime) < :year_start
{$guard}
SQL);
        $previousStmt->execute($baseParams + ['year_start' => $yearStart]);
        $previousBalance = round((float) ($previousStmt->fetchColumn() ?: 0), 2);

        $rowsStmt = $this->db->pdo()->prepare(<<<SQL
SELECT
    l.lid,
    COALESCE(l.ltype, '') AS ltype,
    COALESCE(l.lref_name, '') AS lref_name,
    COALESCE(l.lmesssage, '') AS reference,
    COALESCE(l.ldebit, 0) AS debit,
    COALESCE(l.lcredit, 0) AS credit,
    COALESCE(l.ldatetime, '') AS ldatetime,
    COALESCE(l.lcheckdate, '') AS lcheckdate,
    COALESCE(l.lcheck_no, '') AS lcheck_no,
    COALESCE(l.ldcr, '') AS ldcr,
    COALESCE(l.lremarks, '') AS remarks
FROM tblledger l
WHERE l.lcustomerid = :customer_id
  AND DATE(l.ldatetime) >= :year_start
  AND DATE(l.ldatetime) <= :year_end
  AND (COALESCE(l.ldebit, 0) <> 0 OR COALESCE(l.lcredit, 0) <> 0)
{$guard}
ORDER BY l.ldatetime ASC, l.lid ASC
SQL);
        $rowsStmt->execute($baseParams + ['year_start' => $yearStart, 'year_end' => $yearEnd]);

        $entries = [];
        foreach ($rowsStmt->fetchAll(PDO::FETCH_ASSOC) as $index => $row) {
            $entries[] = $this->mapYearlyEntry($row, $index);
        }
        // Owner's format lists entries by transaction date (check date for payments).
        usort($entries, static fn (array $a, array $b): int => [$a['date'], $a['sort']] <=> [$b['date'], $b['sort']]);

        $totals = ['charges' => 0.0, 'payments' => 0.0, 'discounts' => 0.0, 'other_credits' => 0.0];
        $running = $previousBalance;
        $rows = [];
        foreach ($entries as $entry) {
            $running = round($running + $entry['charge'] - $entry['credit'], 2);
            $totals['charges'] += $entry['charge'];
            $totals[$entry['bucket']] += $entry['credit'];
            unset($entry['sort'], $entry['bucket']);
            $entry['balance'] = $running;
            $rows[] = $entry;
        }
        $totals = array_map(static fn (float $value): float => round($value, 2), $totals);
        $credits = round($totals['payments'] + $totals['discounts'] + $totals['other_credits'], 2);
        $yearBalance = round($totals['charges'] - $credits, 2);

        return [
            'customer' => $this->mapCustomer($customer),
            'report_type' => 'yearly',
            'year' => $year,
            'period_from' => $yearStart,
            'period_to' => $statementDate,
            'statement_date' => date('Y-m-d'),
            'rows' => $rows,
            'totals' => [
                'previous_balance' => $previousBalance,
                'charges' => $totals['charges'],
                'payments' => $totals['payments'],
                'discounts' => $totals['discounts'],
                'other_credits' => $totals['other_credits'],
                'credits' => $credits,
                'year_balance' => $yearBalance,
                'outstanding' => round($previousBalance + $yearBalance, 2),
                'row_count' => count($rows),
            ],
        ];
    }

    private function mapYearlyEntry(array $row, int $sort): array
    {
        $refName = strtolower(trim((string) $row['lref_name']));
        $debit = round((float) $row['debit'], 2);
        $credit = round((float) $row['credit'], 2);
        $reference = trim((string) $row['reference']);
        $remarks = trim((string) $row['remarks']);
        $postedDate = $this->normalizeDate((string) $row['ldatetime']);
        $date = $postedDate;
        $bucket = 'other_credits';

        if ($credit > 0 && $refName === 'dcr') {
            $bucket = 'payments';
            $checkDate = $this->normalizeDate((string) $row['lcheckdate']);
            $date = $checkDate ?? $postedDate;
            $description = 'Payment';
            if ($checkDate !== null && $postedDate !== null && $checkDate !== $postedDate) {
                $description .= ' - posted ' . date('j M', (int) strtotime($postedDate));
            }
            $dcr = preg_replace('/^DCR-?/i', '', trim((string) $row['ldcr'])) ?? '';
            $detail = trim((string) $row['lcheck_no']);
            $parts = array_values(array_filter([$dcr, $detail !== '' ? $detail : $reference], static fn ($v) => $v !== ''));
            $reference = implode(' / ', $parts);
        } elseif ($credit > 0 && $refName === 'adjustment' && stripos($remarks, 'discount') !== false) {
            $bucket = 'discounts';
            $description = preg_match('/(\d+(?:\.\d+)?)\s*%/', $remarks, $pct) ? $pct[1] . '% discount' : 'Discount';
            if (preg_match('/ORDER\s*REF\s*#?\s*:?\s*([A-Z0-9][A-Z0-9-]*\d)/i', $remarks, $order)) {
                $description .= ' - Order ' . strtoupper($order[1]);
            }
        } elseif ($credit > 0) {
            $description = match (true) {
                $refName === 'credit memo' || stripos($remarks, 'return') !== false => 'Sales return',
                $refName === 'adjustment' => 'Adjustment',
                default => 'Credit',
            };
        } else {
            $description = match ($refName) {
                'order slip' => 'Order',
                'invoice' => 'Invoice',
                'freight charges' => 'Freight charges',
                'debit memo' => 'Debit memo',
                'adjustment' => 'Adjustment',
                default => 'Charge',
            };
        }

        return [
            'id' => (int) $row['lid'],
            'date' => $date,
            'posted_date' => $postedDate,
            'description' => $description,
            'reference' => $reference,
            'charge' => $debit,
            'credit' => $credit,
            'sort' => $sort,
            'bucket' => $bucket,
        ];
    }

    private function findCustomerBySession(string $sessionId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM tblpatient WHERE lsessionid = :session_id AND COALESCE(ldeleted, 0) = 0 ORDER BY lid DESC LIMIT 1'
        );
        $stmt->execute(['session_id' => $sessionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    private function mapCustomer(array $customer): array
    {
        return [
            'session_id' => (string) ($customer['lsessionid'] ?? ''),
            'customer_code' => (string) ($customer['lpatient_code'] ?? ''),
            'company' => (string) ($customer['lcompany'] ?? ''),
            'terms' => (string) ($customer['lterms'] ?? ''),
            'credit_limit' => (float) ($customer['lcredit'] ?? 0),
        ];
    }

    /**
     * @return array{0:string,1:?string,2:?string}
     */
    private function resolveDateRange(string $dateType, ?string $dateFrom, ?string $dateTo): array
    {
        $type = strtolower(trim($dateType));
        if ($type === '') {
            $type = 'all';
        }

        $today = new DateTimeImmutable('today');
        return match ($type) {
            'today' => ['today', $today->format('Y-m-d'), $today->format('Y-m-d')],
            'week' => ['week', $today->modify('-1 week')->format('Y-m-d'), $today->format('Y-m-d')],
            'month' => ['month', $today->modify('-1 month')->format('Y-m-d'), $today->format('Y-m-d')],
            'year' => ['year', $today->modify('-1 year')->format('Y-m-d'), $today->format('Y-m-d')],
            'custom' => ['custom', $this->normalizeDate((string) $dateFrom), $this->normalizeDate((string) $dateTo)],
            default => ['all', null, null],
        };
    }

    private function normalizeDate(string $value): ?string
    {
        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed === '0000-00-00' || $trimmed === '0000-00-00 00:00:00') {
            return null;
        }

        $ts = strtotime($trimmed);
        if ($ts === false) {
            return null;
        }

        return date('Y-m-d', $ts);
    }
}
