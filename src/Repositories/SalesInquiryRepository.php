<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Repositories\NotificationsRepository;
use App\Support\AuditTrailWriter;
use App\Support\DiscountTrail;
use App\Support\PostedSalesDocumentSql;
use App\Support\SalesDocumentDateCascade;
use App\Support\SalesInquiryNoSaleReasonStore;
use App\Support\Exceptions\HttpException;
use App\Support\VipStanding;
use PDO;
use RuntimeException;

final class SalesInquiryRepository
{
    private const INVOICE_ITEM_LIMIT = 16;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function listInquiries(
        int $mainId,
        string $search = '',
        string $status = 'active',
        int $page = 1,
        int $perPage = 50,
        string $contactId = '',
        string $dateFrom = '',
        string $dateTo = ''
    ): array {
        $page = max(1, $page);
        $perPage = min(200, max(1, $perPage));
        $offset = ($page - 1) * $perPage;

        $params = [
            'main_id' => (string) $mainId,
            'limit' => $perPage,
            'offset' => $offset,
        ];
        $where = ['iq.lmain_id = :main_id'];
        $where[] = "NOT EXISTS (SELECT 1 FROM tblpatient deleted_customer WHERE deleted_customer.lmain_id = iq.lmain_id AND deleted_customer.lsessionid = iq.lcustomerid AND COALESCE(deleted_customer.ldeleted, 0) = 1)";
        if ($contactId !== '') {
            $where[] = 'iq.lcustomerid = :contact_id';
            $params['contact_id'] = $contactId;
        }

        // Mirrors the list's "Created At" date: confirmation date when confirmed, otherwise the sales date.
        if ($dateFrom !== '' && $dateTo !== '') {
            $where[] = 'COALESCE((SELECT DATE(date_sic.confirmed_at) FROM sales_inquiry_confirmations date_sic WHERE date_sic.main_id = iq.lmain_id AND date_sic.inquiry_refno = iq.lrefno LIMIT 1), iq.ldate) BETWEEN :date_from AND :date_to';
            $params['date_from'] = $dateFrom;
            $params['date_to'] = $dateTo;
        }

        $normalizedStatus = strtolower(trim($status));
        if ($normalizedStatus === '' || $normalizedStatus === 'active') {
            $where[] = 'COALESCE(iq.IsCancel, 0) = 0';
        } elseif ($normalizedStatus === 'cancelled') {
            $where[] = "(COALESCE(iq.IsCancel, 0) = 1 OR COALESCE(iq.lsubmitstat, '') = 'Cancelled')";
        } elseif ($normalizedStatus === 'pending' || $normalizedStatus === 'draft') {
            $where[] = 'COALESCE(iq.IsCancel, 0) = 0';
            $where[] = "COALESCE(iq.lsubmitstat, 'Pending') = 'Pending'";
        } elseif ($normalizedStatus === 'submitted' || $normalizedStatus === 'approved') {
            $where[] = 'COALESCE(iq.IsCancel, 0) = 0';
            $where[] = "COALESCE(iq.lsubmitstat, '') = 'Submitted'";
        } elseif ($normalizedStatus !== 'all') {
            $where[] = 'COALESCE(iq.IsCancel, 0) = 0';
        }

        $trimmedSearch = trim($search);
        if ($trimmedSearch !== '') {
            $params['search_no'] = '%' . $trimmedSearch . '%';
            $params['search_ref'] = '%' . $trimmedSearch . '%';
            $params['search_company'] = '%' . $trimmedSearch . '%';
            $params['search_sales'] = '%' . $trimmedSearch . '%';
            $params['search_customer'] = '%' . $trimmedSearch . '%';
            $where[] = <<<SQL
(
    COALESCE(iq.linqno, '') LIKE :search_no
    OR COALESCE(iq.lrefno, '') LIKE :search_ref
    OR COALESCE(iq.lcompany, '') LIKE :search_company
    OR EXISTS (
        SELECT 1
        FROM tblpatient search_customer
        LEFT JOIN tblaccount search_agent
          ON search_agent.lid = search_customer.lsales_person
         AND COALESCE(search_agent.lstatus, 0) = 1
        WHERE search_customer.lmain_id = iq.lmain_id
          AND search_customer.lsessionid = iq.lcustomerid
          AND COALESCE(search_customer.ldeleted, 0) = 0
          AND TRIM(CONCAT(COALESCE(search_agent.lfname, ''), ' ', COALESCE(search_agent.llname, ''))) LIKE :search_sales
    )
    OR COALESCE(iq.lcustomerid, '') LIKE :search_customer
)
SQL;
        }

        $whereSql = implode(' AND ', $where);

        $countSql = "SELECT COUNT(*) FROM tblinquiry iq WHERE {$whereSql}";
        $countStmt = $this->db->pdo()->prepare($countSql);
        $this->bindParams($countStmt, $params, false);
        $countStmt->execute();
        $total = (int) ($countStmt->fetchColumn() ?: 0);

        $sql = <<<SQL
SELECT
    iq.lid AS id,
    COALESCE(iq.linqno, '') AS inquiry_no,
    COALESCE(iq.lrefno, '') AS inquiry_refno,
    COALESCE(iq.ldate, '') AS sales_date,
    COALESCE(iq.ltime, '') AS sales_time,
    COALESCE(sic.confirmed_at, '') AS confirmed_at,
    COALESCE(iq.lcustomerid, '') AS contact_id,
    COALESCE(iq.lcompany, '') AS customer_company,
    '' AS sales_person,
    '' AS sales_person_id,
    COALESCE(iq.luser, '') AS created_by,
    COALESCE(CAST(assigned_customer.lsales_person AS CHAR), '') AS assigned_agent_id,
    '' AS created_by_name,
    COALESCE(iq.lsales_address, '') AS delivery_address,
    COALESCE(iq.linqno, '') AS reference_no,
    COALESCE(iq.lyour_refno, '') AS customer_reference,
    COALESCE(iq.lshipped, '') AS send_by,
    COALESCE(iq.lprice_group, '') AS price_group,
    COALESCE(iq.lcredit_limit, 0) AS credit_limit,
    COALESCE(iq.lterms, '') AS terms,
    COALESCE(iq.lpromissory_note, '') AS promise_to_pay,
    COALESCE(iq.lpo_no, '') AS po_number,
    COALESCE(iq.lnote, '') AS remarks,
    COALESCE(iq.lsource, '') AS inquiry_type,
    COALESCE(iq.lurgency, '') AS urgency,
    COALESCE(iq.lurgency_date, NULL) AS urgency_date,
    COALESCE(iq.lsubmitstat, 'Pending') AS status,
    COALESCE(iq.IsCancel, 0) AS is_cancelled,
    COALESCE((SELECT link.replacement_refno FROM sales_inquiry_replacement_links link WHERE link.main_id = iq.lmain_id AND link.source_refno = iq.lrefno LIMIT 1), '') AS replaced_by_refno,
    COALESCE((SELECT link.source_refno FROM sales_inquiry_replacement_links link WHERE link.main_id = iq.lmain_id AND link.replacement_refno = iq.lrefno LIMIT 1), '') AS replacement_of_refno,
    COALESCE((SELECT child.linqno FROM sales_inquiry_replacement_links link JOIN tblinquiry child ON child.lmain_id = link.main_id AND child.lrefno = link.replacement_refno WHERE link.main_id = iq.lmain_id AND link.source_refno = iq.lrefno LIMIT 1), '') AS replaced_by_inquiry_no,
    COALESCE((SELECT parent.linqno FROM sales_inquiry_replacement_links link JOIN tblinquiry parent ON parent.lmain_id = link.main_id AND parent.lrefno = link.source_refno WHERE link.main_id = iq.lmain_id AND link.replacement_refno = iq.lrefno LIMIT 1), '') AS replacement_of_inquiry_no,
    COALESCE(iq.lso_no, '') AS so_no,
    COALESCE(iq.lso_refno, '') AS so_refno,
    (SELECT COALESCE(t.invoice_no, '') FROM tbltransaction t WHERE t.lrefno = iq.lso_refno LIMIT 1) AS invoice_no,
    (SELECT COALESCE(t.ldr_no, '') FROM tbltransaction t WHERE t.lrefno = iq.lso_refno LIMIT 1) AS dr_no,
    CASE
        WHEN EXISTS (
            SELECT 1
            FROM tbltransaction t
            WHERE t.lmain_id = iq.lmain_id
              AND t.linquiry_refno = iq.lrefno
              AND COALESCE(t.lcancel, 0) = 0
              AND (
                  COALESCE(t.invoice_refno, '') <> ''
                  OR COALESCE(t.invoice_no, '') <> ''
                  OR COALESCE(t.ldr_refno, '') <> ''
                  OR COALESCE(t.ldr_no, '') <> ''
              )
            LIMIT 1
        ) OR EXISTS (
            SELECT 1
            FROM tbltransaction t
            WHERE t.lmain_id = iq.lmain_id
              AND t.lrefno = iq.lso_refno
              AND COALESCE(t.lcancel, 0) = 0
              AND (
                  COALESCE(t.invoice_refno, '') <> ''
                  OR COALESCE(t.invoice_no, '') <> ''
                  OR COALESCE(t.ldr_refno, '') <> ''
                  OR COALESCE(t.ldr_no, '') <> ''
              )
            LIMIT 1
        ) THEN 0
        ELSE 1
    END AS is_editable
FROM tblinquiry iq
LEFT JOIN sales_inquiry_confirmations sic
    ON sic.main_id = iq.lmain_id
   AND sic.inquiry_refno = iq.lrefno
LEFT JOIN tblpatient assigned_customer
    ON assigned_customer.lmain_id = iq.lmain_id
   AND assigned_customer.lsessionid = iq.lcustomerid
   AND COALESCE(assigned_customer.ldeleted, 0) = 0
WHERE {$whereSql}
ORDER BY iq.lid DESC
LIMIT :limit OFFSET :offset
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $this->bindParams($stmt, $params, true);
        $stmt->execute();
        $items = $this->attachInquiryAccountAttribution($stmt->fetchAll(PDO::FETCH_ASSOC));

        $refnos = array_values(array_filter(array_map(
            static fn(array $row): string => (string) ($row['inquiry_refno'] ?? ''),
            $items
        )));

        $aggregateByRef = $this->fetchListAggregatesByRefnos($refnos);
        $vipByRef = (new VipDocumentDiscountRepository($this->db))->mapForType('sales_inquiry', $refnos);
        $noSaleByRef = (new SalesInquiryNoSaleReasonStore($this->db))->mapForRefnos($mainId, $refnos);
        foreach ($items as &$row) {
            $ref = (string) ($row['inquiry_refno'] ?? '');
            $row['no_sale_reason'] = $noSaleByRef[$ref]['reason'] ?? '';
            $row['no_sale_reason_note'] = $noSaleByRef[$ref]['note'] ?? '';
            $agg = $aggregateByRef[$ref] ?? ['item_count' => 0, 'grand_total' => 0.0];
            $row['item_count'] = (int) ($agg['item_count'] ?? 0);
            $row['grand_total'] = (float) ($agg['grand_total'] ?? 0);
            $row = $this->withVipFields($row, $vipByRef[$ref] ?? null, (float) $row['grand_total']);
        }
        unset($row);

        return [
            'items' => $items,
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => (int) ceil($total / max(1, $perPage)),
                'filters' => [
                    'search' => $trimmedSearch,
                    'status' => $normalizedStatus === '' ? 'active' : $normalizedStatus,
                ],
            ],
        ];
    }

    /**
     * @param array<int, string> $refnos
     * @return array<string, array{item_count:int, grand_total:float}>
     */
    private function fetchListAggregatesByRefnos(array $refnos): array
    {
        if ($refnos === []) {
            return [];
        }

        $placeholders = [];
        $bindings = [];
        foreach ($refnos as $idx => $refno) {
            $key = 'ref' . $idx;
            $placeholders[] = ':' . $key;
            $bindings[$key] = $refno;
        }

        $sql = <<<SQL
SELECT
    i.linq_refno AS inquiry_refno,
    COUNT(*) AS item_count,
    SUM(COALESCE(i.lqty, 0) * COALESCE(i.lprice, 0)) AS grand_total
FROM tblinquiry_item i
WHERE i.linq_refno IN (
    %s
)
GROUP BY i.linq_refno
SQL;
        $stmt = $this->db->pdo()->prepare(sprintf($sql, implode(', ', $placeholders)));
        foreach ($bindings as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $mapped = [];
        foreach ($rows as $row) {
            $ref = (string) ($row['inquiry_refno'] ?? '');
            if ($ref === '') {
                continue;
            }
            $mapped[$ref] = [
                'item_count' => (int) ($row['item_count'] ?? 0),
                'grand_total' => (float) ($row['grand_total'] ?? 0),
            ];
        }

        return $mapped;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getInquiry(int $mainId, string $inquiryRefno): ?array
    {
        $sql = <<<SQL
SELECT
    iq.lid AS id,
    COALESCE(iq.linqno, '') AS inquiry_no,
    COALESCE(iq.lrefno, '') AS inquiry_refno,
    COALESCE(iq.ldate, '') AS sales_date,
    COALESCE(iq.ltime, '') AS sales_time,
    COALESCE(sic.confirmed_at, '') AS confirmed_at,
    COALESCE(iq.lcustomerid, '') AS contact_id,
    COALESCE(iq.lcompany, '') AS customer_company,
    '' AS sales_person,
    '' AS sales_person_id,
    COALESCE(iq.luser, '') AS created_by,
    COALESCE(CAST(assigned_customer.lsales_person AS CHAR), '') AS assigned_agent_id,
    '' AS created_by_name,
    COALESCE(iq.lsales_address, '') AS delivery_address,
    COALESCE(iq.linqno, '') AS reference_no,
    COALESCE(iq.lyour_refno, '') AS customer_reference,
    COALESCE(iq.lshipped, '') AS send_by,
    COALESCE(iq.lprice_group, '') AS price_group,
    COALESCE(iq.lcredit_limit, 0) AS credit_limit,
    COALESCE(iq.lterms, '') AS terms,
    COALESCE(iq.lpromissory_note, '') AS promise_to_pay,
    COALESCE(iq.lpo_no, '') AS po_number,
    COALESCE(iq.lnote, '') AS remarks,
    COALESCE(iq.lsource, '') AS inquiry_type,
    COALESCE(iq.lurgency, '') AS urgency,
    COALESCE(iq.lurgency_date, NULL) AS urgency_date,
    COALESCE(iq.lsubmitstat, 'Pending') AS status,
    COALESCE(iq.IsCancel, 0) AS is_cancelled,
    COALESCE((SELECT link.replacement_refno FROM sales_inquiry_replacement_links link WHERE link.main_id = iq.lmain_id AND link.source_refno = iq.lrefno LIMIT 1), '') AS replaced_by_refno,
    COALESCE((SELECT link.source_refno FROM sales_inquiry_replacement_links link WHERE link.main_id = iq.lmain_id AND link.replacement_refno = iq.lrefno LIMIT 1), '') AS replacement_of_refno,
    COALESCE((SELECT child.linqno FROM sales_inquiry_replacement_links link JOIN tblinquiry child ON child.lmain_id = link.main_id AND child.lrefno = link.replacement_refno WHERE link.main_id = iq.lmain_id AND link.source_refno = iq.lrefno LIMIT 1), '') AS replaced_by_inquiry_no,
    COALESCE((SELECT parent.linqno FROM sales_inquiry_replacement_links link JOIN tblinquiry parent ON parent.lmain_id = link.main_id AND parent.lrefno = link.source_refno WHERE link.main_id = iq.lmain_id AND link.replacement_refno = iq.lrefno LIMIT 1), '') AS replacement_of_inquiry_no,
    COALESCE(iq.ltransaction_status, '') AS transaction_status,
    COALESCE(iq.lvat_type, '') AS vat_type,
    COALESCE(iq.lvat_percent, 0) AS vat_percent,
    COALESCE(iq.lso_no, '') AS so_no,
    COALESCE(iq.lso_refno, '') AS so_refno,
    (SELECT COALESCE(t.invoice_no, '') FROM tbltransaction t WHERE t.lrefno = iq.lso_refno LIMIT 1) AS invoice_no,
    (SELECT COALESCE(t.ldr_no, '') FROM tbltransaction t WHERE t.lrefno = iq.lso_refno LIMIT 1) AS dr_no,
    CASE
        WHEN EXISTS (
            SELECT 1
            FROM tbltransaction t
            WHERE t.lmain_id = iq.lmain_id
              AND t.linquiry_refno = iq.lrefno
              AND COALESCE(t.lcancel, 0) = 0
              AND (
                  COALESCE(t.invoice_refno, '') <> ''
                  OR COALESCE(t.invoice_no, '') <> ''
                  OR COALESCE(t.ldr_refno, '') <> ''
                  OR COALESCE(t.ldr_no, '') <> ''
              )
            LIMIT 1
        ) OR EXISTS (
            SELECT 1
            FROM tbltransaction t
            WHERE t.lmain_id = iq.lmain_id
              AND t.lrefno = iq.lso_refno
              AND COALESCE(t.lcancel, 0) = 0
              AND (
                  COALESCE(t.invoice_refno, '') <> ''
                  OR COALESCE(t.invoice_no, '') <> ''
                  OR COALESCE(t.ldr_refno, '') <> ''
                  OR COALESCE(t.ldr_no, '') <> ''
              )
            LIMIT 1
        ) THEN 0
        ELSE 1
    END AS is_editable
FROM tblinquiry iq
LEFT JOIN sales_inquiry_confirmations sic
    ON sic.main_id = iq.lmain_id
   AND sic.inquiry_refno = iq.lrefno
LEFT JOIN tblpatient assigned_customer
    ON assigned_customer.lmain_id = iq.lmain_id
   AND assigned_customer.lsessionid = iq.lcustomerid
   AND COALESCE(assigned_customer.ldeleted, 0) = 0
WHERE iq.lmain_id = :main_id
  AND iq.lrefno = :inquiry_refno
  AND NOT EXISTS (
      SELECT 1 FROM tblpatient deleted_customer
      WHERE deleted_customer.lmain_id = iq.lmain_id
        AND deleted_customer.lsessionid = iq.lcustomerid
        AND COALESCE(deleted_customer.ldeleted, 0) = 1
  )
LIMIT 1
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue('main_id', (string) $mainId, PDO::PARAM_STR);
        $stmt->bindValue('inquiry_refno', $inquiryRefno, PDO::PARAM_STR);
        $stmt->execute();
        $record = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($record === false) {
            return null;
        }
        $record = $this->attachInquiryAccountAttribution([$record])[0];
        $noSale = (new SalesInquiryNoSaleReasonStore($this->db))->mapForRefnos($mainId, [$inquiryRefno])[$inquiryRefno] ?? null;
        $record['no_sale_reason'] = $noSale['reason'] ?? '';
        $record['no_sale_reason_note'] = $noSale['note'] ?? '';

        $record['discount_remarks'] = DiscountTrail::remarksOf($this->db, $mainId, 'sales_inquiry', $inquiryRefno);
        $record['items'] = $this->listItems($inquiryRefno);
        $record['item_count'] = count($record['items']);
        $record['grand_total'] = array_reduce(
            $record['items'],
            static fn(float $sum, array $item): float => $sum + (float) ($item['amount'] ?? 0),
            0.0
        );

        return (new VipDocumentDiscountRepository($this->db))->attach(
            $record,
            'sales_inquiry',
            $inquiryRefno,
            (float) $record['grand_total']
        );
    }

    /** Recalculate VIP eligibility for an existing inquiry without replacing its number or items. */
    public function recheckVipDiscount(int $mainId, string $inquiryRefno): array
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $lockSuffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
            $lock = $pdo->prepare(
                'SELECT 1 FROM tblinquiry
                 WHERE lmain_id = :main_id AND lrefno = :inquiry_refno
                   AND COALESCE(IsCancel, 0) = 0' . $lockSuffix
            );
            $lock->execute(['main_id' => (string) $mainId, 'inquiry_refno' => $inquiryRefno]);
            if ($lock->fetchColumn() === false) {
                throw new RuntimeException('Active sales inquiry not found');
            }

            $inquiry = $this->getInquiry($mainId, $inquiryRefno);
            if ($inquiry === null || (string) ($inquiry['replaced_by_refno'] ?? '') !== '') {
                throw new RuntimeException('Active sales inquiry not found');
            }
            if (
                trim((string) ($inquiry['so_refno'] ?? '')) !== ''
                || trim((string) ($inquiry['invoice_no'] ?? '')) !== ''
                || trim((string) ($inquiry['dr_no'] ?? '')) !== ''
                || (int) ($inquiry['is_editable'] ?? 1) !== 1
            ) {
                throw new RuntimeException('VIP discount can only be rechecked before the inquiry is converted to a sales document');
            }

            $trail = (new DiscountTrail($this->db, $mainId))->watch('sales_inquiry', $inquiryRefno);
            $vipRepository = new VipDocumentDiscountRepository($this->db);
            $payload = $this->resolveVipPayloadForInquiry($mainId, $inquiryRefno, $inquiry);
            $vipRepository->upsertFromPayload(
                $mainId,
                'sales_inquiry',
                $inquiryRefno,
                (string) ($inquiry['contact_id'] ?? ''),
                (string) ($inquiry['sales_date'] ?? ''),
                (float) ($inquiry['grand_total'] ?? 0),
                $payload
            );
            $trail->close();
            $pdo->commit();

            return $this->getInquiry($mainId, $inquiryRefno) ?? throw new RuntimeException('Sales inquiry not found after VIP recheck');
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Resolve creator and current assigned-agent names with one account-table read.
     * MySQL cannot reopen a connection-local TEMPORARY TABLE under multiple aliases
     * in one statement, so hydrate both attributions from the already-fetched rows.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function attachInquiryAccountAttribution(array $rows): array
    {
        $accountIds = [];
        foreach ($rows as $row) {
            foreach ([$row['created_by'] ?? '', $row['assigned_agent_id'] ?? ''] as $rawId) {
                $id = (int) $rawId;
                if ($id > 0) {
                    $accountIds[$id] = $id;
                }
            }
        }

        $accountsById = [];
        if ($accountIds !== []) {
            $placeholders = implode(', ', array_fill(0, count($accountIds), '?'));
            $statement = $this->db->pdo()->prepare(
                "SELECT CAST(lid AS CHAR) AS id,
                        TRIM(CONCAT(COALESCE(lfname, ''), ' ', COALESCE(llname, ''))) AS full_name,
                        COALESCE(lstatus, 0) AS status
                 FROM tblaccount
                 WHERE lid IN ({$placeholders})"
            );
            $statement->execute(array_values($accountIds));
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $account) {
                $accountsById[(int) ($account['id'] ?? 0)] = $account;
            }
        }

        foreach ($rows as &$row) {
            $creator = $accountsById[(int) ($row['created_by'] ?? 0)] ?? null;
            $assignedAgentId = (int) ($row['assigned_agent_id'] ?? 0);
            $assignedAgent = $accountsById[$assignedAgentId] ?? null;
            $row['created_by_name'] = trim((string) ($creator['full_name'] ?? ''));

            if ($assignedAgent !== null && (int) ($assignedAgent['status'] ?? 0) === 1) {
                $row['sales_person'] = trim((string) ($assignedAgent['full_name'] ?? ''));
                $row['sales_person_id'] = (string) $assignedAgentId;
            } else {
                $row['sales_person'] = '';
                $row['sales_person_id'] = '';
            }
            unset($row['assigned_agent_id']);
        }
        unset($row);

        return $rows;
    }

    public function createInquiry(int $mainId, int $userId, array $payload): array
    {
        $contactId = trim((string) ($payload['contact_id'] ?? ''));
        if ($contactId === '') {
            throw new RuntimeException('contact_id is required');
        }

        $customer = $this->getCustomerSnapshot($mainId, $contactId);
        if ($customer === null) {
            throw new RuntimeException('Customer not found for contact_id');
        }

        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $this->assertInvoiceItemLimit($customer, $items);

        $pdo = $this->db->pdo();
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $pdo->beginTransaction();
        try {
            $inquiryRefno = trim((string) ($payload['inquiry_refno'] ?? ''));
            if ($inquiryRefno === '') {
                $inquiryRefno = $this->generateInquiryRefno();
            }

            $trail = (new DiscountTrail($this->db, $mainId, $userId))->watch('sales_inquiry', $inquiryRefno);

            $inquiryNo = trim((string) ($payload['inquiry_no'] ?? ''));
            if ($inquiryNo === '') {
                $inquiryNo = $this->generateInquiryNumber($pdo);
            }

            $salesDate = $this->normalizeDate((string) ($payload['sales_date'] ?? date('Y-m-d')));
            $salesTime = $this->normalizeTime((string) ($payload['sales_time'] ?? date('H:i:s')));
            $salesAttribution = $this->resolveCustomerSalesAttribution($customer);

            $insert = $pdo->prepare(
                'INSERT INTO tblinquiry
                (linqno, ldate, ltime, lcustomerid, lmain_id, luser, lrefno, lcompany, lsalesperson, lsales_person_id, lsales_address, lterms, lterms_condition, lmy_refno, lyour_refno, lprice_group, lcredit_limit, lpromissory_note, lpo_no, lnote, lsource, lsubmitstat, IsCancel, ltransaction_status, lurgency, lurgency_date, lvat_type, lvat_percent, lcity, lshipped)
                VALUES
                (:linqno, :ldate, :ltime, :lcustomerid, :lmain_id, :luser, :lrefno, :lcompany, :lsalesperson, :lsales_person_id, :lsales_address, :lterms, :lterms_condition, :lmy_refno, :lyour_refno, :lprice_group, :lcredit_limit, :lpromissory_note, :lpo_no, :lnote, :lsource, :lsubmitstat, 0, "Unposted", :lurgency, :lurgency_date, :lvat_type, :lvat_percent, :lcity, :lshipped)'
            );
            $insert->execute([
                'linqno' => $inquiryNo,
                'ldate' => $salesDate,
                'ltime' => $salesTime,
                'lcustomerid' => $contactId,
                'lmain_id' => (string) $mainId,
                'luser' => (string) $userId,
                'lrefno' => $inquiryRefno,
                'lcompany' => $this->stringOrFallback($payload['customer_company'] ?? null, $customer['lcompany'] ?? ''),
                'lsalesperson' => $salesAttribution['name'],
                'lsales_person_id' => $salesAttribution['id'],
                'lsales_address' => $this->stringOrFallback($payload['delivery_address'] ?? null, $customer['ldelivery_address'] ?? ''),
                'lterms' => (string) ($payload['terms'] ?? ($customer['lterms'] ?? '')),
                'lterms_condition' => (string) ($payload['terms'] ?? ($customer['lterms'] ?? '')),
                'lmy_refno' => trim($inquiryNo),
                'lyour_refno' => (string) ($payload['customer_reference'] ?? ''),
                'lprice_group' => (string) ($payload['price_group'] ?? ($customer['lprice_group'] ?? '')),
                'lcredit_limit' => isset($payload['credit_limit']) ? (float) $payload['credit_limit'] : (float) ($customer['lcredit'] ?? 0),
                'lpromissory_note' => (string) ($payload['promise_to_pay'] ?? ''),
                'lpo_no' => (string) ($payload['po_number'] ?? ''),
                'lnote' => (string) ($payload['remarks'] ?? ''),
                'lsource' => (string) ($payload['inquiry_type'] ?? ''),
                'lsubmitstat' => $this->normalizeStatus((string) ($payload['status'] ?? 'Pending')),
                'lurgency' => (string) ($payload['urgency'] ?? ''),
                'lurgency_date' => $this->normalizeNullableDate((string) ($payload['urgency_date'] ?? '')),
                'lvat_type' => (string) ($payload['vat_type'] ?? ($customer['lvat_type'] ?? '')),
                'lvat_percent' => isset($payload['vat_percent']) ? (float) $payload['vat_percent'] : (float) ($customer['lvat_percent'] ?? 0),
                'lcity' => (string) ($customer['lcity'] ?? ''),
                'lshipped' => (string) ($payload['send_by'] ?? ''),
            ]);

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $this->insertItem($pdo, $inquiryRefno, $inquiryNo, $salesDate, $item);
            }

            $this->syncInquiryInventoryLogs($pdo, $mainId, $inquiryRefno);
            (new AuditTrailWriter($pdo))->write($mainId, $userId, 'Sales Inquiry', 'Create', $inquiryRefno);
            $created = $this->getInquiry($mainId, $inquiryRefno) ?? [];
            $this->persistResolvedVipForInquiry($mainId, $inquiryRefno, $created, self::discountTogglesFromPayload($payload));
            $trail->close();
            $pdo->commit();
            return $this->getInquiry($mainId, $inquiryRefno) ?? $created;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Create a confirmed copy and link it to its source without cancelling the source. */
    public function replaceInquiry(int $mainId, int $userId, string $sourceRefno, array $payload): array
    {
        $pdo = $this->db->pdo();
        $customerId = trim((string) ($payload['contact_id'] ?? ''));
        $customer = $this->getCustomerSnapshot($mainId, $customerId);
        if ($customerId === '' || $customer === null) {
            throw new RuntimeException('A valid customer is required');
        }
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        if ($items === []) throw new RuntimeException('At least one inquiry item is required');
        $this->assertInvoiceItemLimit($customer, $items);
        $vipRepository = new VipDocumentDiscountRepository($this->db);
        $vipRepository->ensureTable();

        $pdo->beginTransaction();
        try {
            $lockSuffix = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
            $sourceStmt = $pdo->prepare('SELECT * FROM tblinquiry WHERE lmain_id = :main_id AND lrefno = :refno' . $lockSuffix);
            $sourceStmt->execute(['main_id' => (string) $mainId, 'refno' => $sourceRefno]);
            $source = $sourceStmt->fetch(PDO::FETCH_ASSOC);
            if (!$source) throw new RuntimeException('Source inquiry was not found');
            if ((int) ($source['IsCancel'] ?? 0) === 1 || strtolower((string) ($source['lsubmitstat'] ?? '')) === 'cancelled') {
                throw new RuntimeException('Only an active inquiry can be replaced');
            }
            if (trim((string) ($source['lso_refno'] ?? '')) !== '') throw new RuntimeException('An inquiry linked to a sales order cannot be replaced');
            if (trim((string) ($source['lcustomerid'] ?? '')) !== $customerId) throw new RuntimeException('Replacement must keep the same customer');
            $existingLink = $pdo->prepare('SELECT replacement_refno FROM sales_inquiry_replacement_links WHERE main_id = :main_id AND source_refno = :source_ref LIMIT 1');
            $existingLink->execute(['main_id' => $mainId, 'source_ref' => $sourceRefno]);
            if ($existingLink->fetchColumn()) throw new RuntimeException('This inquiry has already been replaced');
            $confirmation = $pdo->prepare('SELECT 1 FROM sales_inquiry_confirmations WHERE main_id = :main_id AND inquiry_refno = :refno LIMIT 1');
            $confirmation->execute(['main_id' => $mainId, 'refno' => $sourceRefno]);
            if (!$confirmation->fetchColumn()) throw new RuntimeException('Only a confirmed inquiry can be replaced');

            $inquiryRefno = trim((string) ($payload['inquiry_refno'] ?? '')) ?: $this->generateInquiryRefno();
            $trail = (new DiscountTrail($this->db, $mainId, $userId))
                ->watch('sales_inquiry', $sourceRefno)
                ->watch('sales_inquiry', $inquiryRefno)
                ->copiedFrom('sales_inquiry', $inquiryRefno, 'sales_inquiry', $sourceRefno);
            $inquiryNo = $this->generateInquiryNumber($pdo);
            $salesDate = $this->normalizeDate((string) ($payload['sales_date'] ?? date('Y-m-d')));
            $salesTime = $this->normalizeTime((string) ($payload['sales_time'] ?? date('H:i:s')));
            $salesAttribution = $this->resolveCustomerSalesAttribution($customer);
            $insert = $pdo->prepare('INSERT INTO tblinquiry
                (linqno, ldate, ltime, lcustomerid, lmain_id, luser, lrefno, lcompany, lsalesperson, lsales_person_id, lsales_address, lterms, lterms_condition, lmy_refno, lyour_refno, lprice_group, lcredit_limit, lpromissory_note, lpo_no, lnote, lsource, lsubmitstat, IsCancel, ltransaction_status, lurgency, lurgency_date, lvat_type, lvat_percent, lcity, lshipped)
                VALUES (:no, :date, :time, :customer, :main_id, :user_id, :refno, :company, :salesperson, :salesperson_id, :address, :terms, :terms_condition, :my_ref, :your_ref, :price_group, :credit_limit, :promise, :po_no, :note, :source, :status, 0, "Unposted", :urgency, :urgency_date, :vat_type, :vat_percent, :city, :shipped)');
            $insert->execute([
                'no' => $inquiryNo, 'date' => $salesDate, 'time' => $salesTime, 'customer' => $customerId,
                'main_id' => (string) $mainId, 'user_id' => (string) $userId, 'refno' => $inquiryRefno,
                'company' => (string) ($customer['lcompany'] ?? ''), 'salesperson' => $salesAttribution['name'],
                'salesperson_id' => $salesAttribution['id'], 'address' => (string) ($payload['delivery_address'] ?? ''),
                'terms' => (string) ($payload['terms'] ?? ''), 'terms_condition' => (string) ($payload['terms'] ?? ''),
                'my_ref' => $inquiryNo, 'your_ref' => (string) ($payload['customer_reference'] ?? ''),
                'price_group' => (string) ($payload['price_group'] ?? ''), 'credit_limit' => (float) ($payload['credit_limit'] ?? 0),
                'promise' => (string) ($payload['promise_to_pay'] ?? ''), 'po_no' => (string) ($payload['po_number'] ?? ''),
                'note' => (string) ($payload['remarks'] ?? ''), 'source' => (string) ($payload['inquiry_type'] ?? ''),
                'status' => 'Pending', 'urgency' => (string) ($payload['urgency'] ?? ''),
                'urgency_date' => $this->normalizeNullableDate((string) ($payload['urgency_date'] ?? '')),
                'vat_type' => (string) ($customer['lvat_type'] ?? ''), 'vat_percent' => (float) ($customer['lvat_percent'] ?? 0),
                'city' => (string) ($customer['lcity'] ?? ''), 'shipped' => (string) ($payload['send_by'] ?? ''),
            ]);
            foreach ($items as $item) if (is_array($item)) $this->insertItem($pdo, $inquiryRefno, $inquiryNo, $salesDate, $item);

            $link = $pdo->prepare('INSERT INTO sales_inquiry_replacement_links (main_id, source_refno, replacement_refno) VALUES (:main_id, :source_ref, :replacement_ref)');
            $link->execute(['main_id' => $mainId, 'source_ref' => $sourceRefno, 'replacement_ref' => $inquiryRefno]);
            $pdo->prepare('INSERT INTO sales_inquiry_confirmations (main_id, inquiry_refno, confirmed_at) VALUES (:main_id, :refno, NOW())')->execute(['main_id' => $mainId, 'refno' => $inquiryRefno]);
            $this->syncInquiryInventoryLogs($pdo, $mainId, $inquiryRefno);
            $replacementTotal = array_reduce($items, static fn(float $sum, array $item): float => $sum + ((float) ($item['qty'] ?? 0) * (float) ($item['unit_price'] ?? 0)), 0.0);
            $this->persistResolvedVipForInquiry($mainId, $inquiryRefno, [
                'contact_id' => $customerId,
                'sales_date' => $salesDate,
                'grand_total' => $replacementTotal,
            ], self::discountTogglesFromPayload($payload));
            $sourceTotalStmt = $pdo->prepare('SELECT COALESCE(SUM(COALESCE(lqty, 0) * COALESCE(lprice, 0)), 0) FROM tblinquiry_item WHERE linq_refno = :source_ref');
            $sourceTotalStmt->execute(['source_ref' => $sourceRefno]);
            $sourceTotal = (float) $sourceTotalStmt->fetchColumn();
            $pdo->prepare('UPDATE tblvip_document_discount SET lapplied = 0, ldiscount_amount = 0, ltotal_to_pay = :total WHERE lmain_id = :main_id AND ldocument_type = "sales_inquiry" AND ldocument_refno = :source_ref AND ltier = "silver" AND lapplied = 1')
                ->execute(['total' => $sourceTotal, 'main_id' => $mainId, 'source_ref' => $sourceRefno]);
            (new AuditTrailWriter($pdo))->write($mainId, $userId, 'Sales Inquiry', 'Replace', $inquiryRefno, '', $sourceRefno, $inquiryRefno);
            $trail->close();
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return $this->getInquiry($mainId, $inquiryRefno) ?? [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function submitInquiryForConversion(int $mainId, string $inquiryRefno, int $actorId): ?array
    {
        $existing = $this->getInquiry($mainId, $inquiryRefno);
        if ($existing === null) {
            return null;
        }

        $currentStatus = strtolower(trim((string) ($existing['status'] ?? '')));
        if (in_array($currentStatus, ['submitted', 'approved'], true)) {
            return $existing;
        }
        if (!in_array($currentStatus, ['pending', 'draft'], true)) {
            throw new RuntimeException('Only a draft inquiry can be submitted for conversion');
        }

        $this->assertInquiryEditable($mainId, $inquiryRefno);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "UPDATE tblinquiry
                 SET lsubmitstat = 'Submitted'
                 WHERE lmain_id = :main_id
                   AND lrefno = :refno
                   AND LOWER(TRIM(COALESCE(lsubmitstat, 'Pending'))) IN ('draft', 'pending')"
            );
            $stmt->execute([
                'main_id' => (string) $mainId,
                'refno' => $inquiryRefno,
            ]);

            if ($stmt->rowCount() !== 1) {
                $current = $this->getInquiry($mainId, $inquiryRefno);
                if (strtolower(trim((string) ($current['status'] ?? ''))) !== 'submitted') {
                    throw new RuntimeException('Sales inquiry status changed before it could be submitted');
                }
                $pdo->commit();
                return $current;
            }

            (new AuditTrailWriter($pdo))->write($mainId, $actorId, 'Sales Inquiry', 'Approve', $inquiryRefno, '', (string) ($existing['status'] ?? ''), 'Submitted');
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->getInquiry($mainId, $inquiryRefno);
    }

    public function updateInquiry(int $mainId, string $inquiryRefno, array $payload, int $actorId = 0, bool $isMasterUser = false): ?array
    {
        $existing = $this->getInquiry($mainId, $inquiryRefno);
        if ($existing === null) {
            return null;
        }
        $this->assertInquiryEditable($mainId, $inquiryRefno);

        $contactId = (string) ($payload['contact_id'] ?? $existing['contact_id'] ?? '');
        $customer = $this->getCustomerSnapshot($mainId, $contactId);
        if ($customer === null) {
            throw new RuntimeException('Customer not found for contact_id');
        }
        $itemsForLimit = is_array($payload['items'] ?? null) ? $payload['items'] : (array) ($existing['items'] ?? []);
        $this->assertInvoiceItemLimit($customer, $itemsForLimit);
        $salesAttribution = $this->resolveCustomerSalesAttribution($customer);

        $salesDate = $this->normalizeDate((string) ($payload['sales_date'] ?? (string) ($existing['sales_date'] ?? date('Y-m-d'))));
        $status = $this->normalizeStatus((string) ($payload['status'] ?? (string) ($existing['status'] ?? 'Pending')));
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $trail = (new DiscountTrail($this->db, $mainId, $actorId))->watch('sales_inquiry', $inquiryRefno);
            if (array_key_exists('referral_id', $payload)) {
                $trail->setByStaff('referral');
            }
            $stmt = $pdo->prepare(
                'UPDATE tblinquiry
                 SET
                    ldate = :ldate,
                    ltime = :ltime,
                    lcustomerid = :lcustomerid,
                    lcompany = :lcompany,
                    lsalesperson = :lsalesperson,
                    lsales_person_id = :lsales_person_id,
                    lsales_address = :lsales_address,
                    lterms = :lterms,
                    lterms_condition = :lterms_condition,
                    lmy_refno = :lmy_refno,
                    lyour_refno = :lyour_refno,
                    lprice_group = :lprice_group,
                    lcredit_limit = :lcredit_limit,
                    lpromissory_note = :lpromissory_note,
                    lpo_no = :lpo_no,
                    lnote = :lnote,
                    lsource = :lsource,
                    lsubmitstat = :lsubmitstat,
                    lurgency = :lurgency,
                    lurgency_date = :lurgency_date,
                    lshipped = :lshipped
                 WHERE lmain_id = :lmain_id
                   AND lrefno = :lrefno'
            );
            $stmt->execute([
                'ldate' => $salesDate,
                'ltime' => $this->normalizeTime((string) ($payload['sales_time'] ?? (string) ($existing['sales_time'] ?? date('H:i:s')))),
                'lcustomerid' => (string) ($payload['contact_id'] ?? $existing['contact_id'] ?? ''),
                'lcompany' => (string) ($payload['customer_company'] ?? $existing['customer_company'] ?? ''),
                'lsalesperson' => $salesAttribution['name'],
                'lsales_person_id' => $salesAttribution['id'],
                'lsales_address' => (string) ($payload['delivery_address'] ?? $existing['delivery_address'] ?? ''),
                'lterms' => (string) ($payload['terms'] ?? $existing['terms'] ?? ''),
                'lterms_condition' => (string) ($payload['terms'] ?? $existing['terms'] ?? ''),
                'lmy_refno' => (string) ($existing['inquiry_no'] ?? ''),
                'lyour_refno' => (string) ($payload['customer_reference'] ?? $existing['customer_reference'] ?? ''),
                'lprice_group' => (string) ($payload['price_group'] ?? $existing['price_group'] ?? ''),
                'lcredit_limit' => isset($payload['credit_limit']) ? (float) $payload['credit_limit'] : (float) ($existing['credit_limit'] ?? 0),
                'lpromissory_note' => (string) ($payload['promise_to_pay'] ?? $existing['promise_to_pay'] ?? ''),
                'lpo_no' => (string) ($payload['po_number'] ?? $existing['po_number'] ?? ''),
                'lnote' => (string) ($payload['remarks'] ?? $existing['remarks'] ?? ''),
                'lsource' => (string) ($payload['inquiry_type'] ?? $existing['inquiry_type'] ?? ''),
                'lsubmitstat' => $status,
                'lurgency' => (string) ($payload['urgency'] ?? $existing['urgency'] ?? ''),
                'lurgency_date' => $this->normalizeNullableDate((string) ($payload['urgency_date'] ?? $existing['urgency_date'] ?? '')),
                'lshipped' => (string) ($payload['send_by'] ?? $existing['send_by'] ?? ''),
                'lmain_id' => (string) $mainId,
                'lrefno' => $inquiryRefno,
            ]);

            $syncItems = is_array($payload['items'] ?? null);
            if ($syncItems) {
                $deleteStmt = $pdo->prepare('DELETE FROM tblinquiry_item WHERE linq_refno = :linq_refno');
                $deleteStmt->execute(['linq_refno' => $inquiryRefno]);
                foreach ($payload['items'] as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $this->insertItem($pdo, $inquiryRefno, (string) ($existing['inquiry_no'] ?? ''), $salesDate, $item);
                }
            }

            $this->syncLinkedSalesOrderFromInquiry($pdo, $mainId, $inquiryRefno, true, $syncItems);
            $previousDate = $this->normalizeDate((string) ($existing['sales_date'] ?? ''));
            if ($salesDate !== $previousDate) {
                SalesDocumentDateCascade::apply($pdo, $mainId, $salesDate, [
                    'inquiry_refno' => $inquiryRefno,
                ]);
            }
            $this->syncInquiryInventoryLogs($pdo, $mainId, $inquiryRefno);
            $auditUserId = isset($payload['user_id']) ? (int) $payload['user_id'] : 0;
            (new AuditTrailWriter($pdo))->write($mainId, $auditUserId, 'Sales Inquiry', 'Update', $inquiryRefno);
            // Save the discount and its record together with the inquiry.
            $updated = $this->getInquiry($mainId, $inquiryRefno);
            if ($updated !== null) {
                $toggles = self::discountTogglesFromPayload($payload);
                $this->persistResolvedVipForInquiry($mainId, $inquiryRefno, $updated, $toggles);
                if ($toggles !== []) {
                    $this->syncVipToLinkedSalesOrder($mainId, $inquiryRefno, $updated);
                }
            }
            $trail->close();
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->getInquiry($mainId, $inquiryRefno) ?? $updated;
    }

    /**
     * Case 195: the Sales Inquiry VIP on/off toggle and referral discount toggle.
     * A missing key keeps the saved choice.
     *
     * @return array{vip_disabled?:bool,referral_id?:int|null}
     */
    private static function discountTogglesFromPayload(array $payload): array
    {
        $toggles = [];
        if (array_key_exists('vip_disabled', $payload)) {
            $toggles['vip_disabled'] = filter_var($payload['vip_disabled'], FILTER_VALIDATE_BOOL);
        }
        if (array_key_exists('referral_id', $payload)) {
            $referralId = (int) $payload['referral_id'];
            $toggles['referral_id'] = $referralId > 0 ? $referralId : null;
        }
        return $toggles;
    }

    /**
     * Case 195: keep the linked Sales Order's VIP discount matching the inquiry.
     * Order Slip / Invoice copy it from the Sales Order when they are generated.
     */
    private function syncVipToLinkedSalesOrder(int $mainId, string $inquiryRefno, array $inquiry): void
    {
        $salesRefno = $this->findLinkedSalesRefno($mainId, $inquiryRefno);
        if ($salesRefno === '') {
            return;
        }
        $order = (new SalesOrderRepository($this->db))->getSalesOrder($mainId, $salesRefno);
        if ($order === null) {
            return;
        }
        (new VipDocumentDiscountRepository($this->db))->copyTo(
            $mainId,
            'sales_inquiry',
            $inquiryRefno,
            'sales_order',
            $salesRefno,
            (string) ($inquiry['contact_id'] ?? ''),
            (string) ($order['order']['sales_date'] ?? $inquiry['sales_date'] ?? ''),
            (float) ($order['summary']['grand_total'] ?? $inquiry['grand_total'] ?? 0)
        );
    }

    /** Recalculate from posted sales before saving, ignoring client VIP fields except vip_disabled. */
    private function persistResolvedVipForInquiry(int $mainId, string $inquiryRefno, array $record, array $toggles = []): void
    {
        $record['contact_id'] = (string) ($record['contact_id'] ?? $record['customer_id'] ?? '');
        $payload = array_merge($this->resolveVipPayloadForInquiry($mainId, $inquiryRefno, $record), $toggles);
        (new VipDocumentDiscountRepository($this->db))->upsertFromPayload(
            $mainId,
            'sales_inquiry',
            $inquiryRefno,
            (string) ($record['contact_id'] ?? ''),
            (string) ($record['sales_date'] ?? ''),
            (float) ($record['grand_total'] ?? 0),
            $payload
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $vip
     * @return array<string, mixed>
     */
    private function withVipFields(array $row, ?array $vip, float $grandTotal): array
    {
        if ($vip === null) {
            $row['vip_applied'] = 0;
            $row['vip_tier'] = 'regular';
            $row['vip_percentage'] = 0.0;
            $row['vip_discount_amount'] = 0.0;
            $row['total_to_pay'] = $grandTotal;
            $row['vip_disabled'] = 0;
            $row['referral_id'] = null;
            $row['referral_name'] = '';
            $row['referral_percentage'] = 0.0;
            $row['referral_discount_amount'] = 0.0;
            return $row;
        }
        return array_merge($row, $vip);
    }

    /** Case 183: record why an inquiry did not push through. Allowed until it becomes a sales order. */
    public function setNoSaleReason(int $mainId, string $inquiryRefno, string $reason, string $note, int $actorId): ?array
    {
        $existing = $this->getInquiry($mainId, $inquiryRefno);
        if ($existing === null) {
            return null;
        }
        $soRefno = trim((string) ($existing['so_refno'] ?? ''));
        $activeHeaderOrder = false;
        if ($soRefno !== '') {
            $soStmt = $this->db->pdo()->prepare(
                'SELECT 1 FROM tbltransaction WHERE lmain_id = :main_id AND lrefno = :refno AND COALESCE(lcancel, 0) = 0 LIMIT 1'
            );
            $soStmt->execute(['main_id' => (string) $mainId, 'refno' => $soRefno]);
            $activeHeaderOrder = $soStmt->fetchColumn() !== false;
        }
        if ($activeHeaderOrder || $this->findLinkedSalesRefno($mainId, $inquiryRefno) !== '') {
            throw new RuntimeException('This inquiry already became a sales order, so it has no "did not push through" reason.');
        }

        (new SalesInquiryNoSaleReasonStore($this->db))->save($mainId, $inquiryRefno, $reason, $note, $actorId);
        (new AuditTrailWriter($this->db->pdo()))->write($mainId, $actorId, 'Sales Inquiry', 'Update', $inquiryRefno);

        return $this->getInquiry($mainId, $inquiryRefno);
    }

    public function cancelInquiry(int $mainId, string $inquiryRefno, int $actorId = 0, bool $isMasterUser = false): bool
    {
        $linkedSalesOrder = $this->getLinkedSalesOrderRow($this->db->pdo(), $mainId, $inquiryRefno);
        if ($linkedSalesOrder !== null && !$this->canSyncLinkedSalesOrder($linkedSalesOrder)) {
            return false;
        }

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $trail = (new DiscountTrail($this->db, $mainId, $actorId))->watch('sales_inquiry', $inquiryRefno);
            $stmt = $pdo->prepare(
                'UPDATE tblinquiry
                 SET IsCancel = 1, lsubmitstat = "Cancelled"
                 WHERE lmain_id = :lmain_id
                   AND lrefno = :lrefno'
            );
            $stmt->execute([
                'lmain_id' => (string) $mainId,
                'lrefno' => $inquiryRefno,
            ]);

            $updated = $stmt->rowCount() > 0;
            if ($updated) {
                $linkedSalesOrder = $this->getLinkedSalesOrderRow($pdo, $mainId, $inquiryRefno);
                if ($linkedSalesOrder !== null && $this->canSyncLinkedSalesOrder($linkedSalesOrder)) {
                    $pdo->prepare(
                        'UPDATE tbltransaction
                         SET lcancel = 1,
                             lsubmitstat = "Cancelled",
                             ltransaction_status = "Cancelled"
                         WHERE lmain_id = :main_id
                           AND lrefno = :sales_refno'
                    )->execute([
                        'main_id' => (string) $mainId,
                        'sales_refno' => (string) ($linkedSalesOrder['lrefno'] ?? ''),
                    ]);
                }
                $this->syncInquiryInventoryLogs($pdo, $mainId, $inquiryRefno);
            }

            $trail->close();
            $pdo->commit();
            return $updated;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function addItem(int $mainId, string $inquiryRefno, array $payload, int $actorId = 0, bool $isMasterUser = false): array
    {
        $inquiry = $this->getInquiry($mainId, $inquiryRefno);
        if ($inquiry === null) {
            throw new RuntimeException('Sales inquiry not found');
        }
        $this->assertInquiryEditable($mainId, $inquiryRefno);

        $customer = $this->getCustomerSnapshot($mainId, (string) ($inquiry['contact_id'] ?? ''));
        if ($customer !== null) {
            $this->assertInvoiceItemLimit($customer, [...$this->listItems($inquiryRefno), $payload]);
        }

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $trail = (new DiscountTrail($this->db, $mainId, $actorId))->watch('sales_inquiry', $inquiryRefno);
            $this->insertItem(
                $pdo,
                $inquiryRefno,
                (string) ($inquiry['inquiry_no'] ?? ''),
                (string) ($inquiry['sales_date'] ?? date('Y-m-d')),
                $payload
            );
            $itemId = (int) $pdo->lastInsertId();
            $this->syncLinkedSalesOrderFromInquiry($pdo, $mainId, $inquiryRefno, false, true);
            $this->syncInquiryInventoryLogs($pdo, $mainId, $inquiryRefno);
            $trail->close();
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $item = $this->getItemById($itemId);
        if ($item === null) {
            throw new RuntimeException('Unable to load created sales inquiry item');
        }

        return $item;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function updateItem(int $mainId, int $itemId, array $payload, int $actorId = 0, bool $isMasterUser = false): ?array
    {
        $existing = $this->getItemById($itemId);
        if ($existing === null || !$this->itemBelongsToMain($mainId, $itemId)) {
            return null;
        }
        $this->assertInquiryEditable($mainId, (string) ($existing['inquiry_refno'] ?? ''));

        $fields = [];
        $params = ['item_id' => $itemId];

        if (array_key_exists('item_id', $payload)) {
            $fields[] = 'litem_id = :litem_id';
            $params['litem_id'] = (string) $payload['item_id'];
        }
        if (array_key_exists('item_refno', $payload)) {
            $fields[] = 'litem_refno = :litem_refno';
            $params['litem_refno'] = (string) $payload['item_refno'];
        }
        if (array_key_exists('part_no', $payload)) {
            $fields[] = 'lpartno = :lpartno';
            $params['lpartno'] = (string) $payload['part_no'];
        }
        if (array_key_exists('item_code', $payload)) {
            $fields[] = 'litem_code = :litem_code';
            $params['litem_code'] = (string) $payload['item_code'];
        }
        if (array_key_exists('brand', $payload)) {
            $fields[] = 'lbrand = :lbrand';
            $params['lbrand'] = (string) $payload['brand'];
        }
        if (array_key_exists('description', $payload)) {
            $fields[] = 'ldesc = :ldesc';
            $params['ldesc'] = (string) $payload['description'];
        }
        if (array_key_exists('location', $payload)) {
            $fields[] = 'llocation = :llocation';
            $params['llocation'] = (string) $payload['location'];
        }
        if (array_key_exists('remark', $payload)) {
            $fields[] = 'lremark = :lremark';
            $params['lremark'] = (string) $payload['remark'];
        }
        if (array_key_exists('approved', $payload)) {
            $fields[] = 'lapproved = :lapproved';
            $params['lapproved'] = ((int) $payload['approved']) > 0 ? 1 : 0;
        }

        $hasQty = array_key_exists('qty', $payload);
        $hasPrice = array_key_exists('unit_price', $payload);
        if ($hasQty) {
            $fields[] = 'lqty = :lqty';
            $params['lqty'] = (int) $payload['qty'];
        }
        if ($hasPrice) {
            $fields[] = 'lprice = :lprice';
            $params['lprice'] = (float) $payload['unit_price'];
        }

        if ($fields === []) {
            return $existing;
        }

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $trail = (new DiscountTrail($this->db, $mainId, $actorId))->watch('sales_inquiry', (string) ($existing['inquiry_refno'] ?? ''));
            $sql = 'UPDATE tblinquiry_item SET ' . implode(', ', $fields) . ' WHERE lid = :item_id';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $inquiryRefno = (string) ($existing['inquiry_refno'] ?? '');
            $this->syncLinkedSalesOrderFromInquiry($pdo, $mainId, $inquiryRefno, false, true);
            $this->syncInquiryInventoryLogs($pdo, $mainId, $inquiryRefno);
            $trail->close();
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->getItemById($itemId);
    }

    public function deleteItem(int $mainId, int $itemId, int $actorId = 0, bool $isMasterUser = false): bool
    {
        $existing = $this->getItemById($itemId);
        if ($existing === null || !$this->itemBelongsToMain($mainId, $itemId)) {
            return false;
        }
        $this->assertInquiryEditable($mainId, (string) ($existing['inquiry_refno'] ?? ''));

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $trail = (new DiscountTrail($this->db, $mainId, $actorId))->watch('sales_inquiry', (string) ($existing['inquiry_refno'] ?? ''));
            $stmt = $pdo->prepare('DELETE FROM tblinquiry_item WHERE lid = :item_id');
            $stmt->execute(['item_id' => $itemId]);
            $deleted = $stmt->rowCount() > 0;
            if ($deleted) {
                $inquiryRefno = (string) ($existing['inquiry_refno'] ?? '');
                $this->syncLinkedSalesOrderFromInquiry($pdo, $mainId, $inquiryRefno, false, true);
                $this->syncInquiryInventoryLogs($pdo, $mainId, $inquiryRefno);
            }
            $trail->close();
            $pdo->commit();
            return $deleted;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Convert an approved inquiry into a sales order using old-system flow semantics:
     * - reuses an existing linked sales order if found
     * - otherwise creates a new sales order with status Submitted
     * - copies inquiry items to sales order items
     * - stores linkage back to inquiry (lso_refno/lso_no)
     *
     * @return array<string, mixed>
     */
    public function convertToSalesOrder(int $mainId, int $userId, string $inquiryRefno): array
    {
        $inquiry = $this->getInquiry($mainId, $inquiryRefno);
        if ($inquiry === null) {
            throw new RuntimeException('Sales inquiry not found');
        }

        $status = strtolower(trim((string) ($inquiry['status'] ?? '')));
        if ($status !== 'submitted') {
            throw new RuntimeException('Inquiry must be finalized/submitted before conversion');
        }

        $existingLinkedRef = $this->findLinkedSalesRefno($mainId, $inquiryRefno);
        if ($existingLinkedRef !== '') {
            $salesRepo = new SalesOrderRepository($this->db);
            $existing = $salesRepo->getSalesOrder($mainId, $existingLinkedRef);
            if ($existing !== null) {
                $vipRepository = new VipDocumentDiscountRepository($this->db);
                if ($vipRepository->get('sales_order', $existingLinkedRef) === null) {
                    $pdo = $this->db->pdo();
                    $pdo->beginTransaction();
                    try {
                        $trail = (new DiscountTrail($this->db, $mainId, $userId))->watch('sales_inquiry', $inquiryRefno);
                        $this->ensureInquiryVipDiscount($mainId, $inquiryRefno, $inquiry, $vipRepository);
                        $vipRepository->copyTo(
                            $mainId,
                            'sales_inquiry',
                            $inquiryRefno,
                            'sales_order',
                            $existingLinkedRef,
                            (string) ($inquiry['contact_id'] ?? ''),
                            (string) ($inquiry['sales_date'] ?? ''),
                            (float) ($existing['summary']['grand_total'] ?? $inquiry['grand_total'] ?? 0)
                        );
                        $trail->close();
                        $pdo->commit();
                    } catch (\Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        throw $e;
                    }
                    $existing = $salesRepo->getSalesOrder($mainId, $existingLinkedRef) ?? $existing;
                }
                return $existing;
            }
        }

        $items = is_array($inquiry['items'] ?? null) ? $inquiry['items'] : [];
        $approvedItems = array_values(array_filter(
            $items,
            static function (mixed $item): bool {
                if (!is_array($item)) {
                    return false;
                }

                return (int) ($item['approved'] ?? 0) > 0
                    && strcasecmp(trim((string) ($item['remark'] ?? '')), 'NotListed') !== 0;
            }
        ));
        if ($approvedItems === []) {
            throw new RuntimeException('Inquiry has no approved items to convert');
        }

        $this->assertApprovedItemsHaveSufficientStock($mainId, $approvedItems);

        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $trail = (new DiscountTrail($this->db, $mainId, $userId))->watch('sales_inquiry', $inquiryRefno);
            $salesRefno = date('YmdHis') . random_int(10000, 99999);
            $salesNo = $this->generateSalesNumber($pdo);
            $salesDate = $this->normalizeDate((string) ($inquiry['sales_date'] ?? date('Y-m-d')));
            $salesTime = $this->normalizeTime((string) ($inquiry['sales_time'] ?? date('H:i:s')));

            $insert = $pdo->prepare(
                'INSERT INTO tbltransaction
                (lsaleno, ldate, ltime, lcustomerid, lmain_id, luser, lrefno, lcompany, lsales_address, lmy_refno, lyour_refno, lshipped, lprice_group, lcredit_limit, lterms, lterm_condition, lpromissory_note, lpo_no, lnote, lsales_person, lsales_person_id, lsubmitstat, ltransaction_status, lcancel, linquiry_refno, linquiry_no, IsInquiry, lurgency, lurgency_date, lcity)
                VALUES
                (:lsaleno, :ldate, :ltime, :lcustomerid, :lmain_id, :luser, :lrefno, :lcompany, :lsales_address, :lmy_refno, :lyour_refno, :lshipped, :lprice_group, :lcredit_limit, :lterms, :lterm_condition, :lpromissory_note, :lpo_no, :lnote, :lsales_person, :lsales_person_id, :lsubmitstat, :ltransaction_status, 0, :linquiry_refno, :linquiry_no, 0, :lurgency, :lurgency_date, :lcity)'
            );
            $insert->execute([
                'lsaleno' => $salesNo,
                'ldate' => $salesDate,
                'ltime' => $salesTime,
                'lcustomerid' => (string) ($inquiry['contact_id'] ?? ''),
                'lmain_id' => (string) $mainId,
                'luser' => (string) $userId,
                'lrefno' => $salesRefno,
                'lcompany' => (string) ($inquiry['customer_company'] ?? ''),
                'lsales_address' => (string) ($inquiry['delivery_address'] ?? ''),
                'lmy_refno' => (string) ($inquiry['inquiry_no'] ?? ''),
                'lyour_refno' => (string) ($inquiry['customer_reference'] ?? ''),
                'lshipped' => (string) ($inquiry['send_by'] ?? ''),
                'lprice_group' => (string) ($inquiry['price_group'] ?? ''),
                'lcredit_limit' => (float) ($inquiry['credit_limit'] ?? 0),
                'lterms' => (string) ($inquiry['terms'] ?? ''),
                'lterm_condition' => (string) ($inquiry['terms'] ?? ''),
                'lpromissory_note' => (string) ($inquiry['promise_to_pay'] ?? ''),
                'lpo_no' => (string) ($inquiry['po_number'] ?? ''),
                'lnote' => (string) ($inquiry['remarks'] ?? ''),
                'lsales_person' => (string) ($inquiry['sales_person'] ?? ''),
                'lsales_person_id' => (string) ($inquiry['sales_person_id'] ?? ''),
                'lsubmitstat' => 'Submitted',
                'ltransaction_status' => 'Unposted',
                'linquiry_refno' => $inquiryRefno,
                'linquiry_no' => (string) ($inquiry['inquiry_no'] ?? ''),
                'lurgency' => (string) ($inquiry['urgency'] ?? ''),
                'lurgency_date' => $this->normalizeNullableDate((string) ($inquiry['urgency_date'] ?? '')),
                'lcity' => (string) ($inquiry['city'] ?? ''),
            ]);

            $insertItem = $pdo->prepare(
                'INSERT INTO tbltransaction_item
                (lrefno, ltype, litemid, lname, ldesc, lprice, lqty, luser, linv_refno, litem_refno, litemcode, lpartno, lbrand, llocation, lremark, ltransaction_date, lcancel)
                VALUES
                (:lrefno, :ltype, :litemid, :lname, :ldesc, :lprice, :lqty, :luser, :linv_refno, :litem_refno, :litemcode, :lpartno, :lbrand, :llocation, :lremark, :ltransaction_date, 0)'
            );
            foreach ($approvedItems as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $itemRef = (string) ($item['item_refno'] ?? $item['item_id'] ?? '');
                $insertItem->execute([
                    'lrefno' => $salesRefno,
                    'ltype' => 'Sales Order',
                    'litemid' => (string) ($item['item_id'] ?? $itemRef),
                    'lname' => (string) ($item['description'] ?? ''),
                    'ldesc' => (string) ($item['description'] ?? ''),
                    'lprice' => (float) ($item['unit_price'] ?? 0),
                    'lqty' => max(0, (int) ($item['qty'] ?? 0)),
                    'luser' => (string) $userId,
                    'linv_refno' => $itemRef,
                    'litem_refno' => $itemRef,
                    'litemcode' => (string) ($item['item_code'] ?? ''),
                    'lpartno' => (string) ($item['part_no'] ?? ''),
                    'lbrand' => (string) ($item['brand'] ?? ''),
                    'llocation' => (string) ($item['location'] ?? ''),
                    'lremark' => (string) ($item['remark'] ?? 'OnStock'),
                    'ltransaction_date' => $salesDate,
                ]);
            }

            // Mark converted inquiry items, as the old system did (reports rely on lsorefno).
            $markItem = $pdo->prepare(
                'UPDATE tblinquiry_item
                 SET lsono = :lsono,
                     lsorefno = :lsorefno
                 WHERE lid = :lid
                   AND linq_refno = :inquiry_refno'
            );
            foreach ($approvedItems as $item) {
                $itemLid = (int) ($item['id'] ?? 0);
                if ($itemLid <= 0) {
                    continue;
                }
                $markItem->execute([
                    'lsono' => $salesNo,
                    'lsorefno' => $salesRefno,
                    'lid' => $itemLid,
                    'inquiry_refno' => $inquiryRefno,
                ]);
            }

            $updateInquiry = $pdo->prepare(
                'UPDATE tblinquiry
                 SET lso_refno = :lso_refno,
                     lso_no = :lso_no
                 WHERE lmain_id = :main_id
                   AND lrefno = :inquiry_refno'
            );
            $updateInquiry->execute([
                'lso_refno' => $salesRefno,
                'lso_no' => $salesNo,
                'main_id' => (string) $mainId,
                'inquiry_refno' => $inquiryRefno,
            ]);

            $vipRepository = new VipDocumentDiscountRepository($this->db);
            // Exclude the order just inserted above from its own Silver redemption.
            $this->ensureInquiryVipDiscount(
                $mainId, $inquiryRefno, array_replace($inquiry, ['so_refno' => $salesRefno]), $vipRepository
            );
            $approvedGrandTotal = array_reduce(
                $approvedItems,
                static fn(float $total, array $item): float => $total
                    + ((float) ($item['qty'] ?? 0) * (float) ($item['unit_price'] ?? 0)),
                0.0
            );
            $vipRepository->copyTo(
                $mainId,
                'sales_inquiry',
                $inquiryRefno,
                'sales_order',
                $salesRefno,
                (string) ($inquiry['contact_id'] ?? ''),
                (string) ($inquiry['sales_date'] ?? ''),
                $approvedGrandTotal
            );

            $trail->close();
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        $salesRepo = new SalesOrderRepository($this->db);
        $converted = $salesRepo->getSalesOrder($mainId, $salesRefno);
        if ($converted === null) {
            throw new RuntimeException('Failed to load converted sales order');
        }
        $finalConverted = $converted;

        try {
            $salesPersonId = trim((string) ($inquiry['sales_person_id'] ?? ''));
            $targetUserIds = [];
            if ($salesPersonId !== '' && $salesPersonId !== '0') {
                $targetUserIds[] = $salesPersonId;
            }
            $notifications = new NotificationsRepository($this->db);
            $notifications->dispatchWorkflow([
                'targetRoles' => ['Owner'],
                'targetUserIds' => $targetUserIds,
                'title' => 'Sales Inquiry Converted to Sales Order',
                // Only the SO number (e.g. NSO-49506) may reach the UI, never the internal refno.
                'message' => trim(sprintf(
                    'Sales Inquiry %s has been converted to Sales Order %s',
                    (string) ($inquiry['inquiry_no'] ?? ''),
                    trim((string) ($finalConverted['order']['sales_no'] ?? ''))
                )) . '.',
                'type' => 'info',
                'category' => 'notification',
                'main_id' => (string) $mainId,
                'metadata' => [
                    'entity_type' => 'sales_order',
                    'entity_id' => $salesRefno,
                    'action' => 'converted_from_inquiry',
                    'status' => 'Submitted',
                    'action_url' => 'sales-transaction-sales-order',
                    'refno' => 'sales_order:' . $salesRefno . ':converted_from_inquiry',
                    'idempotency_key' => 'sales_order:' . $salesRefno . ':converted_from_inquiry',
                    'category' => 'notification',
                    'actor_id' => (string) $userId,
                    'actor_role' => 'Sales Agent',
                ],
            ]);
        } catch (\Throwable $e) {
            error_log('SI→SO conversion notification failed: ' . $e->getMessage());
        }

        return $finalConverted;
    }

    /** @param array<string, mixed> $inquiry */
    private function ensureInquiryVipDiscount(
        int $mainId,
        string $inquiryRefno,
        array $inquiry,
        VipDocumentDiscountRepository $vipRepository
    ): void {
        $vipRepository->upsertFromPayload(
            $mainId,
            'sales_inquiry',
            $inquiryRefno,
            (string) ($inquiry['contact_id'] ?? ''),
            (string) ($inquiry['sales_date'] ?? ''),
            (float) ($inquiry['grand_total'] ?? 0),
            $this->resolveVipPayloadForInquiry($mainId, $inquiryRefno, $inquiry)
        );
    }

    /**
     * Resolve inquiry VIP data from posted sales and actual Silver redemptions.
     * Pending inquiries never reserve the one-time benefit. Conversion must
     * not trust client data or stale inquiry VIP data.
     * @param array<string, mixed> $inquiry
     * @return array{vip_applied:int,vip_tier:string,vip_percentage:float}
     */
    public function resolveVipPayloadForInquiry(int $mainId, string $inquiryRefno, array $inquiry): array
    {
        $salesDate = $this->normalizeDate((string) ($inquiry['sales_date'] ?? date('Y-m-d')));
        $salesMonth = new \DateTimeImmutable(substr($salesDate, 0, 7) . '-01');
        $benefitMonthStart = $salesMonth->modify('-1 month')->format('Y-m-01');
        $benefitMonthEnd = $salesMonth->format('Y-m-01');
        // VIP tiers count last month's posted sales before VIP discounts, so a
        // discount the customer received never lowers their next tier.
        $invoiceFilter = 'l.lcustomerid = :invoice_customer_id AND l.ldate >= :invoice_month_start AND l.ldate < :invoice_month_end';
        $receiptFilter = 'l.lcustomerid = :receipt_customer_id AND l.ldate >= :receipt_month_start AND l.ldate < :receipt_month_end';
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $spend = $this->db->pdo()->prepare(
            'SELECT COALESCE(SUM(total_amount), 0) FROM ('
            . PostedSalesDocumentSql::customerPurchaseDocumentsSql($invoiceFilter, $receiptFilter, true)
            . ') vip_spend_documents'
        );
        $customerId = (string) ($inquiry['contact_id'] ?? '');
        $spend->execute([
            'purchase_invoice_main_id' => $mainId,
            'purchase_receipt_main_id' => $mainId,
            'invoice_customer_id' => $customerId,
            'invoice_month_start' => $benefitMonthStart,
            'invoice_month_end' => $benefitMonthEnd,
            'receipt_customer_id' => $customerId,
            'receipt_month_start' => $benefitMonthStart,
            'receipt_month_end' => $benefitMonthEnd,
        ]);

        $config = (new VipTierSettingsRepository($this->db))->getConfig($mainId);
        $tier = VipStanding::resolveLevel(
            (float) $spend->fetchColumn(),
            (float) $config['one_time_discount_threshold'],
            (float) $config['unlimited_discount_threshold']
        );
        $applied = $tier === 'gold';
        if ($tier === 'silver') {
            $redeemedMonths = (new VipDocumentDiscountRepository($this->db))
                ->redeemedSilverBenefitMonths(
                    $mainId,
                    (string) ($inquiry['contact_id'] ?? ''),
                    'sales_order',
                    trim((string) ($inquiry['so_refno'] ?? ''))
                );
            $applied = !in_array($salesMonth->format('Y-m'), $redeemedMonths, true);
        }

        return [
            'vip_applied' => $applied ? 1 : 0,
            'vip_tier' => $tier,
            'vip_percentage' => (float) $config['discount_percentage'],
        ];
    }

    /**
     * @param array<int, mixed> $items
     */
    private function assertApprovedItemsHaveSufficientStock(int $mainId, array $items): void
    {
        $requiredByItem = [];
        foreach ($items as $item) {
            if (!is_array($item) || strcasecmp(trim((string) ($item['remark'] ?? '')), 'NotListed') === 0) {
                continue;
            }
            $itemId = trim((string) ($item['item_id'] ?? ''));
            if ($itemId === '') {
                $itemId = trim((string) ($item['item_refno'] ?? ''));
            }
            if ($itemId === '') {
                throw new RuntimeException('Insufficient stock: an approved inventory item has no product reference. Transfer stock before generating the sales order.');
            }
            $requiredByItem[$itemId] = ($requiredByItem[$itemId] ?? 0.0) + max(0.0, (float) ($item['qty'] ?? 0));
        }
        if ($requiredByItem === []) {
            return;
        }

        $placeholders = [];
        $params = ['main_id' => $mainId];
        foreach (array_keys($requiredByItem) as $index => $itemId) {
            $key = 'item_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $itemId;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT CAST(itm.lsession AS CHAR) AS item_id,
                    CASE WHEN COALESCE(SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0)), 0) > 0
                         THEN COALESCE(SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0)), 0)
                         ELSE 0 END AS available_stock
             FROM tblinventory_item itm
             LEFT JOIN tblinventory_logs lg ON lg.linvent_id = itm.lsession
             WHERE itm.lmain_id = :main_id
               AND itm.lsession IN (' . implode(', ', $placeholders) . ')
             GROUP BY itm.lsession'
        );
        $stmt->execute($params);
        $availableByItem = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $availableByItem[(string) $row['item_id']] = (float) $row['available_stock'];
        }

        $shortages = [];
        foreach ($requiredByItem as $itemId => $required) {
            $available = $availableByItem[$itemId] ?? 0.0;
            if ($required > $available) {
                $shortages[] = sprintf('%s (available %s, requested %s)', $itemId, $available, $required);
            }
        }
        if ($shortages !== []) {
            throw new RuntimeException(
                'Insufficient stock for ' . implode('; ', $shortages)
                . '. Transfer stock to the required warehouse before generating the sales order.'
            );
        }
    }

    private function findLinkedSalesRefno(int $mainId, string $inquiryRefno): string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT lrefno
             FROM tbltransaction
             WHERE lmain_id = :main_id
               AND linquiry_refno = :inquiry_refno
               AND COALESCE(lcancel, 0) = 0
             ORDER BY lid DESC
             LIMIT 1'
        );
        $stmt->execute([
            'main_id' => (string) $mainId,
            'inquiry_refno' => $inquiryRefno,
        ]);
        return (string) ($stmt->fetchColumn() ?: '');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getLinkedSalesOrderRow(PDO $pdo, int $mainId, string $inquiryRefno): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT
                lrefno,
                luser,
                COALESCE(invoice_refno, "") AS invoice_refno,
                COALESCE(invoice_no, "") AS invoice_no,
                COALESCE(ldr_refno, "") AS ldr_refno,
                COALESCE(ldr_no, "") AS ldr_no,
                COALESCE(lcancel, 0) AS lcancel
             FROM tbltransaction
             WHERE lmain_id = :main_id
               AND (
                   linquiry_refno = :linked_inquiry_refno
                   OR lrefno = (
                       SELECT lso_refno
                       FROM tblinquiry
                       WHERE lmain_id = :inquiry_main_id
                         AND lrefno = :inquiry_refno_for_link
                       LIMIT 1
                   )
               )
             ORDER BY lid DESC
             LIMIT 1'
        );
        $stmt->execute([
            'main_id' => (string) $mainId,
            'linked_inquiry_refno' => $inquiryRefno,
            'inquiry_main_id' => (string) $mainId,
            'inquiry_refno_for_link' => $inquiryRefno,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getInquiryForSalesSync(PDO $pdo, int $mainId, string $inquiryRefno): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT
                COALESCE(linqno, "") AS inquiry_no,
                COALESCE(lrefno, "") AS inquiry_refno,
                COALESCE(ldate, "") AS sales_date,
                COALESCE(ltime, "") AS sales_time,
                COALESCE(lcustomerid, "") AS contact_id,
                COALESCE(lcompany, "") AS customer_company,
                COALESCE(lsalesperson, "") AS sales_person,
                COALESCE(lsales_person_id, "") AS sales_person_id,
                COALESCE(lsales_address, "") AS delivery_address,
                COALESCE(linqno, "") AS reference_no,
                COALESCE(lyour_refno, "") AS customer_reference,
                COALESCE(lshipped, "") AS send_by,
                COALESCE(lprice_group, "") AS price_group,
                COALESCE(lcredit_limit, 0) AS credit_limit,
                COALESCE(lterms, "") AS terms,
                COALESCE(lpromissory_note, "") AS promise_to_pay,
                COALESCE(lpo_no, "") AS po_number,
                COALESCE(lnote, "") AS remarks,
                COALESCE(lurgency, "") AS urgency,
                COALESCE(lurgency_date, NULL) AS urgency_date,
                COALESCE(lcity, "") AS city
             FROM tblinquiry
             WHERE lmain_id = :main_id
               AND lrefno = :inquiry_refno
             LIMIT 1'
        );
        $stmt->execute([
            'main_id' => (string) $mainId,
            'inquiry_refno' => $inquiryRefno,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function canSyncLinkedSalesOrder(array $salesOrder): bool
    {
        if ((int) ($salesOrder['lcancel'] ?? 0) > 0) {
            return false;
        }

        if (
            trim((string) ($salesOrder['invoice_refno'] ?? '')) !== ''
            || trim((string) ($salesOrder['invoice_no'] ?? '')) !== ''
        ) {
            return false;
        }

        return trim((string) ($salesOrder['ldr_refno'] ?? '')) === ''
            && trim((string) ($salesOrder['ldr_no'] ?? '')) === '';
    }

    private function isInquiryEditable(int $mainId, string $inquiryRefno): bool
    {
        $inquiryRefno = trim($inquiryRefno);
        if ($inquiryRefno === '') {
            return false;
        }

        $salesOrder = $this->getLinkedSalesOrderRow($this->db->pdo(), $mainId, $inquiryRefno);
        if ($salesOrder === null) {
            return true;
        }

        return $this->canSyncLinkedSalesOrder($salesOrder);
    }

    private function assertInquiryEditable(int $mainId, string $inquiryRefno): void
    {
        if ($this->isInquiryEditable($mainId, $inquiryRefno)) {
            return;
        }

        throw new RuntimeException('Sales inquiry can no longer be edited after it has been converted to an invoice or order slip');
    }

    private function syncLinkedSalesOrderFromInquiry(PDO $pdo, int $mainId, string $inquiryRefno, bool $syncHeader, bool $syncItems): void
    {
        $inquiryRefno = trim($inquiryRefno);
        if ($inquiryRefno === '' || (!$syncHeader && !$syncItems)) {
            return;
        }

        $salesOrder = $this->getLinkedSalesOrderRow($pdo, $mainId, $inquiryRefno);
        if ($salesOrder === null || !$this->canSyncLinkedSalesOrder($salesOrder)) {
            return;
        }

        $inquiry = $this->getInquiryForSalesSync($pdo, $mainId, $inquiryRefno);
        if ($inquiry === null) {
            return;
        }

        $salesRefno = (string) ($salesOrder['lrefno'] ?? '');
        if ($salesRefno === '') {
            return;
        }

        if ($syncHeader) {
            $update = $pdo->prepare(
                'UPDATE tbltransaction
                 SET
                    ldate = :ldate,
                    ltime = :ltime,
                    lcustomerid = :lcustomerid,
                    lcompany = :lcompany,
                    lsales_address = :lsales_address,
                    lmy_refno = :lmy_refno,
                    lyour_refno = :lyour_refno,
                    lshipped = :lshipped,
                    lprice_group = :lprice_group,
                    lcredit_limit = :lcredit_limit,
                    lterms = :lterms,
                    lterm_condition = :lterm_condition,
                    lpromissory_note = :lpromissory_note,
                    lpo_no = :lpo_no,
                    lnote = :lnote,
                    lsales_person = :lsales_person,
                    lsales_person_id = :lsales_person_id,
                    lurgency = :lurgency,
                    lurgency_date = :lurgency_date,
                    lcity = :lcity
                 WHERE lmain_id = :main_id
                   AND lrefno = :sales_refno'
            );
            $update->execute([
                'ldate' => $this->normalizeDate((string) ($inquiry['sales_date'] ?? '')),
                'ltime' => $this->normalizeTime((string) ($inquiry['sales_time'] ?? '')),
                'lcustomerid' => (string) ($inquiry['contact_id'] ?? ''),
                'lcompany' => (string) ($inquiry['customer_company'] ?? ''),
                'lsales_address' => (string) ($inquiry['delivery_address'] ?? ''),
                'lmy_refno' => (string) ($inquiry['inquiry_no'] ?? ''),
                'lyour_refno' => (string) ($inquiry['customer_reference'] ?? ''),
                'lshipped' => (string) ($inquiry['send_by'] ?? ''),
                'lprice_group' => (string) ($inquiry['price_group'] ?? ''),
                'lcredit_limit' => (float) ($inquiry['credit_limit'] ?? 0),
                'lterms' => (string) ($inquiry['terms'] ?? ''),
                'lterm_condition' => (string) ($inquiry['terms'] ?? ''),
                'lpromissory_note' => (string) ($inquiry['promise_to_pay'] ?? ''),
                'lpo_no' => (string) ($inquiry['po_number'] ?? ''),
                'lnote' => (string) ($inquiry['remarks'] ?? ''),
                'lsales_person' => (string) ($inquiry['sales_person'] ?? ''),
                'lsales_person_id' => (string) ($inquiry['sales_person_id'] ?? ''),
                'lurgency' => (string) ($inquiry['urgency'] ?? ''),
                'lurgency_date' => $this->normalizeNullableDate((string) ($inquiry['urgency_date'] ?? '')),
                'lcity' => (string) ($inquiry['city'] ?? ''),
                'main_id' => (string) $mainId,
                'sales_refno' => $salesRefno,
            ]);
        }

        if ($syncItems) {
            $delete = $pdo->prepare('DELETE FROM tbltransaction_item WHERE lrefno = :sales_refno');
            $delete->execute(['sales_refno' => $salesRefno]);

            foreach ($this->listItems($inquiryRefno) as $item) {
                if (!$this->isConvertibleInquiryItem($item)) {
                    continue;
                }

                $insert = $pdo->prepare(
                    'INSERT INTO tbltransaction_item
                    (lrefno, ltype, litemid, lname, ldesc, lprice, lqty, luser, linv_refno, litem_refno, litemcode, lpartno, lbrand, llocation, lremark, ltransaction_date, lcancel)
                    VALUES
                    (:lrefno, :ltype, :litemid, :lname, :ldesc, :lprice, :lqty, :luser, :linv_refno, :litem_refno, :litemcode, :lpartno, :lbrand, :llocation, :lremark, :ltransaction_date, 0)'
                );
                $itemRef = (string) ($item['item_refno'] ?? $item['item_id'] ?? '');
                $insert->execute([
                    'lrefno' => $salesRefno,
                    'ltype' => 'Sales Order',
                    'litemid' => (string) ($item['item_id'] ?? $itemRef),
                    'lname' => (string) ($item['description'] ?? ''),
                    'ldesc' => (string) ($item['description'] ?? ''),
                    'lprice' => (float) ($item['unit_price'] ?? 0),
                    'lqty' => max(0, (int) ($item['qty'] ?? 0)),
                    'luser' => (string) ((int) ($salesOrder['luser'] ?? 0) > 0 ? (int) ($salesOrder['luser'] ?? 0) : 1),
                    'linv_refno' => $itemRef,
                    'litem_refno' => $itemRef,
                    'litemcode' => (string) ($item['item_code'] ?? ''),
                    'lpartno' => (string) ($item['part_no'] ?? ''),
                    'lbrand' => (string) ($item['brand'] ?? ''),
                    'llocation' => (string) ($item['location'] ?? ''),
                    'lremark' => (string) ($item['remark'] ?? 'OnStock'),
                    'ltransaction_date' => $this->normalizeDate((string) ($inquiry['sales_date'] ?? '')),
                ]);
            }
        }
    }

    private function isConvertibleInquiryItem(array $item): bool
    {
        if ((int) ($item['approved'] ?? 0) <= 0) {
            return false;
        }

        return strcasecmp(trim((string) ($item['remark'] ?? '')), 'NotListed') !== 0;
    }

    public function syncInquiryInventoryLogs(PDO $pdo, int $mainId, string $inquiryRefno): void
    {
        $inquiryRefno = trim($inquiryRefno);
        if ($inquiryRefno === '') {
            return;
        }

        $delete = $pdo->prepare(
            'DELETE FROM tblinventory_logs
             WHERE lrefno = :refno
               AND ltransaction_type = :transaction_type'
        );
        $delete->execute([
            'refno' => $inquiryRefno,
            'transaction_type' => 'Inquiry',
        ]);
    }

    private function generateSalesNumber(PDO $pdo): string
    {
        $stmt = $pdo->prepare(
            'SELECT COALESCE(MAX(lmax_no), 0) AS max_no
             FROM tblnumber_generator
             WHERE ltransaction_type = :type'
        );
        $stmt->execute(['type' => 'Sales Order']);
        $next = (int) ($stmt->fetchColumn() ?: 0) + 1;

        $insert = $pdo->prepare(
            'INSERT INTO tblnumber_generator (ltransaction_type, lmax_no)
             VALUES (:type, :max_no)'
        );
        $insert->execute([
            'type' => 'Sales Order',
            'max_no' => $next,
        ]);

        $prefixStmt = $pdo->query(
            "SELECT lsaleno
             FROM tbltransaction
             WHERE COALESCE(lsaleno, '') <> ''
             ORDER BY lid DESC
             LIMIT 1"
        );
        $latest = (string) ($prefixStmt->fetchColumn() ?: '');
        $prefix = 'NSO-';
        if ($latest !== '' && preg_match('/^([A-Za-z\\-]+)\\d+$/', $latest, $matches) === 1) {
            $prefix = (string) ($matches[1] ?? 'NSO-');
        }

        return $prefix . $next;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getCustomerSnapshot(int $mainId, string $contactId): ?array
    {
        $sql = <<<SQL
SELECT
    p.lsessionid,
    p.lcompany,
    p.ldelivery_address,
    p.lprice_group,
    p.lterms,
    p.lcredit,
    p.lsales_person,
    p.lvat_type,
    p.lvat_percent,
    p.lcity,
    p.ltransaction_type,
    TRIM(CONCAT(COALESCE(acc.lfname, ''), ' ', COALESCE(acc.llname, ''))) AS sales_person_name
FROM tblpatient p
LEFT JOIN tblaccount acc ON acc.lid = p.lsales_person AND COALESCE(acc.lstatus, 0) = 1
WHERE p.lmain_id = :main_id
  AND p.lsessionid = :contact_id
  AND COALESCE(p.ldeleted, 0) = 0
LIMIT 1
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'main_id' => (string) $mainId,
            'contact_id' => $contactId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $customer @param array<int, mixed> $items */
    private function assertInvoiceItemLimit(array $customer, array $items): void
    {
        if (strcasecmp(trim((string) ($customer['ltransaction_type'] ?? '')), 'Invoice') !== 0) {
            return;
        }

        $entryCount = count(array_filter($items, 'is_array'));
        if ($entryCount > self::INVOICE_ITEM_LIMIT) {
            throw new RuntimeException('Invoice-sale customers are limited to 16 entries per Sales Inquiry.');
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listItems(string $inquiryRefno): array
    {
        $sql = <<<SQL
SELECT
    i.lid AS id,
    COALESCE(i.linq_refno, '') AS inquiry_refno,
    COALESCE(i.linq_no, '') AS inquiry_no,
    COALESCE(i.litem_id, '') AS item_id,
    COALESCE(i.litem_refno, '') AS item_refno,
    COALESCE(i.lpartno, '') AS part_no,
    COALESCE(i.litem_code, '') AS item_code,
    COALESCE(i.lbrand, '') AS brand,
    COALESCE(i.ldesc, '') AS description,
    COALESCE(i.llocation, '') AS location,
    COALESCE(i.lqty, 0) AS qty,
    COALESCE(i.lprice, 0) AS unit_price,
    COALESCE(i.lqty, 0) * COALESCE(i.lprice, 0) AS amount,
    COALESCE(i.lremark, '') AS remark,
    COALESCE(i.lapproved, 1) AS approved,
    COALESCE(i.linquiry_date, NULL) AS inquiry_date
FROM tblinquiry_item i
WHERE i.linq_refno = :inquiry_refno
ORDER BY i.lid ASC
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue('inquiry_refno', $inquiryRefno, PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findItemById(int $itemId): ?array
    {
        return $this->getItemById($itemId);
    }

    /**
     * Product Database list unit price for a catalog item under the inquiry Price Code.
     */
    public function resolveCatalogListUnitPrice(string $itemRefno, string $priceGroup): ?float
    {
        $itemRefno = trim($itemRefno);
        if ($itemRefno === '') {
            return null;
        }

        $key = strtolower(preg_replace('/[\s_-]+/', '', $priceGroup) ?? '');
        $names = match (true) {
            in_array($key, ['vip1', 'vip'], true) => ['VIP 1', 'AAA'],
            $key === 'vip2' => ['VIP2', 'AAA'],
            $key === 'vip3' => ['VIP3'],
            default => ['AAA'],
        };

        $pdo = $this->db->pdo();
        foreach ($names as $name) {
            $stmt = $pdo->prepare(
                'SELECT lprice_amt
                 FROM tblinventory_price
                 WHERE linv_refno = :session
                   AND lprice_name = :name
                 ORDER BY lid DESC
                 LIMIT 1'
            );
            $stmt->execute([
                'session' => $itemRefno,
                'name' => $name,
            ]);
            $amount = $stmt->fetchColumn();
            if ($amount === false) {
                continue;
            }
            $price = (float) $amount;
            if ($name === 'VIP3') {
                return $price;
            }
            if ($price > 0 || $name === 'AAA') {
                return $price;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getItemById(int $itemId): ?array
    {
        $sql = <<<SQL
SELECT
    i.lid AS id,
    COALESCE(i.linq_refno, '') AS inquiry_refno,
    COALESCE(i.linq_no, '') AS inquiry_no,
    COALESCE(i.litem_id, '') AS item_id,
    COALESCE(i.litem_refno, '') AS item_refno,
    COALESCE(i.lpartno, '') AS part_no,
    COALESCE(i.litem_code, '') AS item_code,
    COALESCE(i.lbrand, '') AS brand,
    COALESCE(i.ldesc, '') AS description,
    COALESCE(i.llocation, '') AS location,
    COALESCE(i.lqty, 0) AS qty,
    COALESCE(i.lprice, 0) AS unit_price,
    COALESCE(i.lqty, 0) * COALESCE(i.lprice, 0) AS amount,
    COALESCE(i.lremark, '') AS remark,
    COALESCE(i.lapproved, 1) AS approved,
    COALESCE(i.linquiry_date, NULL) AS inquiry_date
FROM tblinquiry_item i
WHERE i.lid = :item_id
LIMIT 1
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue('item_id', $itemId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function itemBelongsToMain(int $mainId, int $itemId): bool
    {
        $sql = <<<SQL
SELECT 1
FROM tblinquiry_item i
INNER JOIN tblinquiry iq ON iq.lrefno = i.linq_refno
WHERE iq.lmain_id = :main_id
  AND i.lid = :item_id
LIMIT 1
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'main_id' => (string) $mainId,
            'item_id' => $itemId,
        ]);
        return (bool) $stmt->fetchColumn();
    }

    private function insertItem(PDO $pdo, string $inquiryRefno, string $inquiryNo, string $inquiryDate, array $item): void
    {
        $rawQty = $item['qty'] ?? null;
        $qty = trim((string) $rawQty) === '' ? 1 : max(1, (int) $rawQty);
        $unitPrice = (float) ($item['unit_price'] ?? 0);

        $stmt = $pdo->prepare(
            'INSERT INTO tblinquiry_item
            (linq_no, linq_refno, litem_id, litem_refno, lqty, lprice, litem_code, lpartno, lbrand, ldesc, llocation, lremark, linquiry_date, lapproved)
            VALUES
            (:linq_no, :linq_refno, :litem_id, :litem_refno, :lqty, :lprice, :litem_code, :lpartno, :lbrand, :ldesc, :llocation, :lremark, :linquiry_date, :lapproved)'
        );
        $stmt->execute([
            'linq_no' => $inquiryNo,
            'linq_refno' => $inquiryRefno,
            'litem_id' => (string) ($item['item_id'] ?? ''),
            'litem_refno' => (string) ($item['item_refno'] ?? ''),
            'lqty' => $qty,
            'lprice' => $unitPrice,
            'litem_code' => (string) ($item['item_code'] ?? ''),
            'lpartno' => (string) ($item['part_no'] ?? ''),
            'lbrand' => (string) ($item['brand'] ?? ''),
            'ldesc' => (string) ($item['description'] ?? ''),
            'llocation' => (string) ($item['location'] ?? ''),
            'lremark' => (string) ($item['remark'] ?? ''),
            'linquiry_date' => $this->normalizeDate((string) ($item['inquiry_date'] ?? $inquiryDate)),
            'lapproved' => isset($item['approved']) ? ((((int) $item['approved']) > 0) ? 1 : 0) : 1,
        ]);
    }

    private function generateInquiryNumber(PDO $pdo): string
    {
        $stmt = $pdo->prepare(
            "SELECT COALESCE(MAX(lmax_no), 0) AS max_no FROM tblnumber_generator WHERE ltransaction_type = 'Inquiry'"
        );
        $stmt->execute();
        $next = (int) ($stmt->fetchColumn() ?: 0) + 1;

        $insert = $pdo->prepare(
            'INSERT INTO tblnumber_generator (ltransaction_type, lmax_no) VALUES ("Inquiry", :lmax_no)'
        );
        $insert->execute(['lmax_no' => $next]);

        return $this->legacyInquiryPrefix() . $next;
    }

    private function generateInquiryRefno(): string
    {
        return date('ymdhis') . random_int(1, 10000) . random_int(1, 100000000);
    }

    private function legacyInquiryPrefix(): string
    {
        return 'INQ' . date('y') . '-';
    }

    private function normalizeStatus(string $status): string
    {
        $normalized = strtolower(trim($status));
        return match ($normalized) {
            'submitted', 'approved' => 'Submitted',
            'cancelled', 'canceled' => 'Cancelled',
            default => 'Pending',
        };
    }

    private function normalizeDate(string $date): string
    {
        $trimmed = trim($date);
        if ($trimmed === '') {
            return date('Y-m-d');
        }

        $timestamp = strtotime($trimmed);
        if ($timestamp === false) {
            return date('Y-m-d');
        }

        return date('Y-m-d', $timestamp);
    }

    private function normalizeNullableDate(string $date): ?string
    {
        $trimmed = trim($date);
        if ($trimmed === '') {
            return null;
        }

        $timestamp = strtotime($trimmed);
        if ($timestamp === false) {
            return null;
        }

        return date('Y-m-d', $timestamp);
    }

    private function normalizeTime(string $time): string
    {
        $trimmed = trim($time);
        if ($trimmed === '') {
            return date('H:i:s');
        }

        $timestamp = strtotime($trimmed);
        if ($timestamp === false) {
            return date('H:i:s');
        }

        return date('H:i:s', $timestamp);
    }

    private function stringOrFallback(mixed $value, string $fallback): string
    {
        $candidate = trim((string) ($value ?? ''));
        return $candidate === '' ? $fallback : $candidate;
    }

    /**
     * Sales Person belongs to the selected customer's assigned agent. The inquiry
     * creator is stored separately in luser and exposed as Prepared By.
     *
     * @param array<string, mixed> $customer
     * @return array{id: string, name: string}
     */
    private function resolveCustomerSalesAttribution(array $customer): array
    {
        return [
            'id' => trim((string) ($customer['lsales_person'] ?? '')),
            'name' => trim((string) ($customer['sales_person_name'] ?? '')),
        ];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function bindParams(\PDOStatement $stmt, array $params, bool $withLimit): void
    {
        foreach ($params as $key => $value) {
            if ($key === 'limit' || $key === 'offset') {
                continue;
            }
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        if ($withLimit) {
            $stmt->bindValue('limit', (int) $params['limit'], PDO::PARAM_INT);
            $stmt->bindValue('offset', (int) $params['offset'], PDO::PARAM_INT);
        }
    }
}
