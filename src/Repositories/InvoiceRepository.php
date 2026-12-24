<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Services\InvoiceNumberSequenceStore;
use App\Support\AuditTrailWriter;
use App\Support\DiscountTrail;
use App\Support\InvoiceNumberSequence;
use App\Support\PostedSalesDocumentSql;
use App\Support\VipDocumentDiscount;
use InvalidArgumentException;
use PDO;
use RuntimeException;

final class InvoiceRepository
{
    public function __construct(
        private readonly Database $db,
        private readonly ?InvoiceNumberSequenceStore $sequenceStore = null,
    ) {
    }

    private function sequenceStore(): InvoiceNumberSequenceStore
    {
        return $this->sequenceStore ?? new InvoiceNumberSequenceStore(
            dirname(__DIR__, 2) . '/storage/invoice-number-sequence.json'
        );
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, meta: array<string, mixed>}
     */
    public function listInvoices(
        int $mainId,
        ?int $month = null,
        ?int $year = null,
        string $status = 'all',
        string $search = '',
        string $dateFrom = '',
        string $dateTo = '',
        int $page = 1,
        int $perPage = 100
    ): array {
        $page = max(1, $page);
        $perPage = min(500, max(1, $perPage));
        $offset = ($page - 1) * $perPage;

        $params = [
            'main_id' => (string) $mainId,
            'limit' => $perPage,
            'offset' => $offset,
        ];
        $where = [
            'inv.lmain_id = :main_id',
        ];

        if ($month !== null && $year !== null) {
            $params['month'] = $month;
            $params['year'] = $year;
            $where[] = 'MONTH(inv.ldate) = :month';
            $where[] = 'YEAR(inv.ldate) = :year';
        }

        if ($dateFrom !== '') {
            $where[] = 'inv.ldate >= :date_from';
            $params['date_from'] = $dateFrom;
        }
        if ($dateTo !== '') {
            $where[] = 'inv.ldate <= :date_to';
            $params['date_to'] = $dateTo;
        }

        $normalizedStatus = strtolower(trim($status));
        if ($normalizedStatus === '' || $normalizedStatus === 'active') {
            $where[] = "(COALESCE(inv.lcancel_invoice, 0) = 0 AND LOWER(COALESCE(inv.lstatus, '')) <> 'cancelled')";
        } elseif ($normalizedStatus === 'cancelled' || $normalizedStatus === 'canceled') {
            $where[] = "(COALESCE(inv.lcancel_invoice, 0) = 1 OR LOWER(COALESCE(inv.lstatus, '')) = 'cancelled')";
        } elseif ($normalizedStatus === 'pending') {
            $where[] = "(LOWER(COALESCE(inv.lstatus, '')) = 'pending')";
        } elseif ($normalizedStatus === 'posted') {
            $where[] = "(LOWER(COALESCE(inv.lstatus, '')) = 'posted')";
        } elseif ($normalizedStatus !== 'all') {
            $where[] = "(COALESCE(inv.lcancel_invoice, 0) = 0 AND LOWER(COALESCE(inv.lstatus, '')) <> 'cancelled')";
        }

        $trimmedSearch = trim($search);
        if ($trimmedSearch !== '') {
            $params['search_no'] = '%' . $trimmedSearch . '%';
            $params['search_ref'] = '%' . $trimmedSearch . '%';
            $params['search_cust'] = '%' . $trimmedSearch . '%';
            $params['search_contact'] = '%' . $trimmedSearch . '%';
            $params['search_so'] = '%' . $trimmedSearch . '%';
            $params['search_item'] = '%' . $trimmedSearch . '%';
            $where[] = <<<SQL
(
    COALESCE(inv.linvoice_no, '') LIKE :search_no
    OR COALESCE(inv.lrefno, '') LIKE :search_ref
    OR COALESCE(inv.lcustomer_name, '') LIKE :search_cust
    OR COALESCE(inv.lcustomerid, '') LIKE :search_contact
    OR COALESCE(inv.lsales_no, '') LIKE :search_so
    OR EXISTS (
        SELECT 1
        FROM tblinvoice_itemrec ii_search
        WHERE ii_search.linvoice_refno = inv.lrefno
          AND CONCAT_WS(' ', COALESCE(ii_search.lpartno, ''), COALESCE(ii_search.litemcode, ''), COALESCE(ii_search.ldesc, '')) LIKE :search_item
    )
)
SQL;
        }

        $whereSql = implode(' AND ', $where);
        $countStmt = $this->db->pdo()->prepare("SELECT COUNT(*) AS total FROM tblinvoice_list inv WHERE {$whereSql}");
        $this->bindParams($countStmt, $params, false);
        $countStmt->execute();
        $total = (int) ($countStmt->fetchColumn() ?: 0);

        $sql = <<<SQL
SELECT
    inv.lid AS id,
    COALESCE(inv.lrefno, '') AS invoice_refno,
    COALESCE(inv.linvoice_no, '') AS invoice_no,
    COALESCE(inv.lsales_refno, '') AS order_id,
    COALESCE(inv.lsales_no, '') AS sales_no,
    COALESCE(inv.lcustomerid, '') AS contact_id,
    COALESCE(inv.lcustomer_name, '') AS customer_name,
    COALESCE(inv.ldate, '') AS sales_date,
    COALESCE(NULLIF(TRIM(CONCAT(COALESCE(current_agent.lfname, ''), ' ', COALESCE(current_agent.llname, ''))), ''), '') AS sales_person,
    COALESCE(CAST(current_agent.lid AS CHAR), '') AS sales_person_id,
    COALESCE(inv.lsales_address, '') AS delivery_address,
    COALESCE(inv.lmy_refno, '') AS reference_no,
    COALESCE(inv.lyour_refno, '') AS customer_reference,
    COALESCE(inv.lshipped, '') AS send_by,
    COALESCE(inv.lprice_group, '') AS price_group,
    COALESCE(inv.lcredit_limit, 0) AS credit_limit,
    COALESCE(inv.lterms, '') AS terms,
    COALESCE(inv.lpromisorry_note, '') AS promise_to_pay,
    COALESCE(inv.lpo_no, '') AS po_number,
    COALESCE(inv.lnote, '') AS remarks,
    COALESCE(
        NULLIF(inv.ldm_no, ''),
        (SELECT dm.ldm_no FROM tbldebit_memo dm WHERE dm.ltrans_refno = inv.lrefno ORDER BY dm.lid DESC LIMIT 1),
        ''
    ) AS debit_memo_no,
    COALESCE(
        NULLIF(inv.ldm_trackingno, ''),
        (SELECT dm.ltrackingno FROM tbldebit_memo dm WHERE dm.ltrans_refno = inv.lrefno ORDER BY dm.lid DESC LIMIT 1),
        ''
    ) AS tracking_no,
    COALESCE(inv.lstatus, 'Pending') AS status,
    COALESCE(inv.IsPrinted, 0) AS is_printed,
    COALESCE(inv.lcancel_invoice, 0) AS is_cancelled,
    COALESCE(inv.lcancel_reason, '') AS cancel_reason,
    COALESCE(inv.ldatetime, '') AS created_at,
    TRIM(CONCAT(COALESCE(acc.lfname, ''), ' ', COALESCE(acc.llname, ''))) AS created_by
FROM tblinvoice_list inv
LEFT JOIN tblaccount acc
    ON acc.lid = inv.luser
LEFT JOIN tblpatient current_customer
    ON current_customer.lmain_id = inv.lmain_id
   AND current_customer.lsessionid = inv.lcustomerid
   AND COALESCE(current_customer.ldeleted, 0) = 0
LEFT JOIN tblaccount current_agent
    ON current_agent.lid = current_customer.lsales_person
   AND COALESCE(current_agent.lstatus, 0) = 1
WHERE {$whereSql}
ORDER BY inv.lid DESC
LIMIT :limit OFFSET :offset
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $this->bindParams($stmt, $params, true);
        $stmt->execute();
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $refnos = array_values(array_filter(array_map(
            static fn(array $row): string => (string) ($row['invoice_refno'] ?? ''),
            $items
        )));
        $aggregateByRef = $this->fetchListAggregatesByRefnos($refnos);
        foreach ($items as &$row) {
            $ref = (string) ($row['invoice_refno'] ?? '');
            $agg = $aggregateByRef[$ref] ?? ['item_count' => 0, 'grand_total' => 0.0];
            $row['item_count'] = (int) ($agg['item_count'] ?? 0);
            $row['grand_total'] = (float) ($agg['grand_total'] ?? 0);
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
                    'month' => $month,
                    'year' => $year,
                    'date_from' => $dateFrom !== '' ? $dateFrom : null,
                    'date_to' => $dateTo !== '' ? $dateTo : null,
                    'status' => $normalizedStatus === '' ? 'all' : $normalizedStatus,
                    'search' => $trimmedSearch,
                ],
            ],
        ];
    }

    /**
     * @return array{month:int, year:int}
     */
    private function resolveLatestPeriod(int $mainId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT
                YEAR(ldate) AS y,
                MONTH(ldate) AS m,
                COUNT(*) AS cnt
             FROM tblinvoice_list
             WHERE lmain_id = :main_id
               AND ldate IS NOT NULL
             GROUP BY YEAR(ldate), MONTH(ldate)
             ORDER BY (COUNT(*) >= 10) DESC, YEAR(ldate) DESC, MONTH(ldate) DESC
             LIMIT 1'
        );
        $stmt->execute(['main_id' => (string) $mainId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return [
                'month' => (int) date('m'),
                'year' => (int) date('Y'),
            ];
        }

        return [
            'month' => max(1, min(12, (int) ($row['m'] ?? date('m')))),
            'year' => (int) ($row['y'] ?? date('Y')),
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
    ii.linvoice_refno AS invoice_refno,
    COUNT(*) AS item_count,
    SUM(COALESCE(ii.lqty, 0) * COALESCE(ii.lprice, 0)) AS grand_total
FROM tblinvoice_itemrec ii
WHERE ii.linvoice_refno IN (
    %s
)
GROUP BY ii.linvoice_refno
SQL;
        $stmt = $this->db->pdo()->prepare(sprintf($sql, implode(', ', $placeholders)));
        foreach ($bindings as $key => $value) {
            $stmt->bindValue(':' . $key, $value, PDO::PARAM_STR);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $mapped = [];
        foreach ($rows as $row) {
            $ref = (string) ($row['invoice_refno'] ?? '');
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
    public function getInvoice(int $mainId, string $invoiceRefno): ?array
    {
        $sql = <<<SQL
SELECT
    inv.lid AS id,
    COALESCE(inv.lrefno, '') AS invoice_refno,
    COALESCE(inv.linvoice_no, '') AS invoice_no,
    COALESCE(inv.lsales_refno, '') AS order_id,
    COALESCE(inv.lsales_no, '') AS sales_no,
    COALESCE(inv.lcustomerid, '') AS contact_id,
    COALESCE(inv.lcustomer_name, '') AS customer_name,
    COALESCE(inv.ldate, '') AS sales_date,
    COALESCE(NULLIF(TRIM(CONCAT(COALESCE(current_agent.lfname, ''), ' ', COALESCE(current_agent.llname, ''))), ''), '') AS sales_person,
    COALESCE(CAST(current_agent.lid AS CHAR), '') AS sales_person_id,
    COALESCE(inv.lsales_address, '') AS delivery_address,
    COALESCE(inv.lmy_refno, '') AS reference_no,
    COALESCE(inv.lyour_refno, '') AS customer_reference,
    COALESCE(inv.lshipped, '') AS send_by,
    COALESCE(inv.lprice_group, '') AS price_group,
    COALESCE(inv.lcredit_limit, 0) AS credit_limit,
    COALESCE(inv.lterms, '') AS terms,
    COALESCE(inv.lpromisorry_note, '') AS promise_to_pay,
    COALESCE(inv.lpo_no, '') AS po_number,
    COALESCE(inv.lnote, '') AS remarks,
    COALESCE(
        NULLIF(inv.ldm_no, ''),
        (SELECT dm.ldm_no FROM tbldebit_memo dm WHERE dm.ltrans_refno = inv.lrefno ORDER BY dm.lid DESC LIMIT 1),
        ''
    ) AS debit_memo_no,
    COALESCE(
        NULLIF(inv.ldm_trackingno, ''),
        (SELECT dm.ltrackingno FROM tbldebit_memo dm WHERE dm.ltrans_refno = inv.lrefno ORDER BY dm.lid DESC LIMIT 1),
        ''
    ) AS tracking_no,
    COALESCE(inv.lstatus, 'Pending') AS status,
    COALESCE(inv.IsPrinted, 0) AS is_printed,
    COALESCE(inv.lcancel_invoice, 0) AS is_cancelled,
    COALESCE(inv.lcancel_reason, '') AS cancel_reason,
    COALESCE(inv.ldatetime, '') AS created_at,
    TRIM(CONCAT(COALESCE(acc.lfname, ''), ' ', COALESCE(acc.llname, ''))) AS created_by
FROM tblinvoice_list inv
LEFT JOIN tblaccount acc
    ON acc.lid = inv.luser
LEFT JOIN tblpatient current_customer
    ON current_customer.lmain_id = inv.lmain_id
   AND current_customer.lsessionid = inv.lcustomerid
   AND COALESCE(current_customer.ldeleted, 0) = 0
LEFT JOIN tblaccount current_agent
    ON current_agent.lid = current_customer.lsales_person
   AND COALESCE(current_agent.lstatus, 0) = 1
WHERE inv.lmain_id = :main_id
  AND inv.lrefno = :invoice_refno
LIMIT 1
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'main_id' => (string) $mainId,
            'invoice_refno' => $invoiceRefno,
        ]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($invoice === false) {
            return null;
        }

        $items = $this->listItems($mainId, $invoiceRefno);
        $invoice['discount_remarks'] = DiscountTrail::remarksOf($this->db, $mainId, 'invoice', $invoiceRefno);
        $summary = [
            'item_count' => count($items),
            'total_qty' => 0,
            'grand_total' => 0.0,
        ];
        foreach ($items as $item) {
            $summary['total_qty'] += (int) ($item['qty'] ?? 0);
            $summary['grand_total'] += (float) ($item['amount'] ?? 0);
        }

        return [
            'invoice' => (new VipDocumentDiscountRepository($this->db))->attach(
                $invoice,
                'invoice',
                $invoiceRefno,
                (float) $summary['grand_total']
            ),
            'items' => $items,
            'summary' => $summary,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function createInvoice(int $mainId, int $userId, array $payload): array
    {
        $contactId = trim((string) ($payload['contact_id'] ?? ''));
        if ($contactId === '') {
            throw new RuntimeException('contact_id is required');
        }

        $pdo = $this->db->pdo();
        $invoiceRefno = trim((string) ($payload['invoice_refno'] ?? ''));
        if ($invoiceRefno === '') {
            $invoiceRefno = date('YmdHis') . random_int(10000, 99999);
        }

        $invoiceNo = trim((string) ($payload['invoice_no'] ?? ''));
        if ($invoiceNo === '') {
            // Keep the legacy MyISAM number-generator write outside the
            // document transaction so it cannot implicitly commit the invoice.
            $allocated = $this->allocateNextInvoiceNumber($mainId);
            $invoiceNo = $allocated['invoice_no'];
        }

        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {

            $salesRefno = trim((string) ($payload['order_id'] ?? $payload['sales_refno'] ?? ''));
            \App\Support\SalesDocumentGuard::assertCanActivate($pdo, $mainId, $salesRefno);
            $trail = (new DiscountTrail($this->db, $mainId, $userId))
                ->watch('sales_order', $salesRefno)
                ->watch('invoice', $invoiceRefno);
            if ($salesRefno === '') {
                $trail->setByStaff('vip', 'referral');
            }
            $salesNo = trim((string) ($payload['sales_no'] ?? ''));
            $salesDate = trim((string) ($payload['sales_date'] ?? date('Y-m-d')));
            $status = $this->normalizeStatus((string) ($payload['status'] ?? 'Posted'));
            $customerName = $this->resolveCustomerCompany($mainId, $contactId);
            $createdAt = date('Y-m-d H:i:s');

            $stmt = $pdo->prepare(
                'INSERT INTO tblinvoice_list (
                    linvoice_no, lmain_id, luser, lrefno, lstatus,
                    lsales_refno, lsales_no, lcustomerid, lcustomer_name,
                    ldate, ldatetime, created_at, lsales_person, lsales_person_id,
                    lsales_address, lmy_refno, lyour_refno, lshipped,
                    lprice_group, lcredit_limit, lterms, lpromisorry_note,
                    lpo_no, lnote, IsPrinted, lcancel_invoice
                ) VALUES (
                    :linvoice_no, :lmain_id, :luser, :lrefno, :lstatus,
                    :lsales_refno, :lsales_no, :lcustomerid, :lcustomer_name,
                    :ldate, :ldatetime, :created_at, :lsales_person, :lsales_person_id,
                    :lsales_address, :lmy_refno, :lyour_refno, :lshipped,
                    :lprice_group, :lcredit_limit, :lterms, :lpromisorry_note,
                    :lpo_no, :lnote, :is_printed, 0
                )'
            );
            $stmt->execute([
                'linvoice_no' => $invoiceNo,
                'lmain_id' => (string) $mainId,
                'luser' => (string) $userId,
                'lrefno' => $invoiceRefno,
                'lstatus' => $status,
                'lsales_refno' => $salesRefno,
                'lsales_no' => $salesNo,
                'lcustomerid' => $contactId,
                'lcustomer_name' => $customerName,
                'ldate' => $salesDate,
                'ldatetime' => $salesDate . ' ' . date('H:i:s'),
                'created_at' => $createdAt,
                'lsales_person' => (string) ($payload['sales_person'] ?? ''),
                'lsales_person_id' => (string) ($payload['sales_person_id'] ?? ''),
                'lsales_address' => (string) ($payload['delivery_address'] ?? ''),
                'lmy_refno' => (string) ($payload['reference_no'] ?? ''),
                'lyour_refno' => (string) ($payload['customer_reference'] ?? ''),
                'lshipped' => (string) ($payload['send_by'] ?? ''),
                'lprice_group' => (string) ($payload['price_group'] ?? ''),
                'lcredit_limit' => (float) ($payload['credit_limit'] ?? 0),
                'lterms' => (string) ($payload['terms'] ?? ''),
                'lpromisorry_note' => (string) ($payload['promise_to_pay'] ?? ''),
                'lpo_no' => (string) ($payload['po_number'] ?? ''),
                'lnote' => (string) ($payload['remarks'] ?? ''),
                'is_printed' => (int) ($payload['is_printed'] ?? 0),
            ]);

            $this->replaceItems($invoiceRefno, $userId, $salesRefno, $payload['items'] ?? []);

            $created = $this->getInvoice($mainId, $invoiceRefno);
            if ($created === null) {
                throw new RuntimeException('Failed to load created invoice');
            }
            $this->syncInventoryStockLogs($pdo, $created['invoice'], $created['items']);

            $grandTotal = (float) ($created['summary']['grand_total'] ?? 0);
            $orderId = trim((string) ($payload['order_id'] ?? $payload['sales_refno'] ?? ''));
            if ($orderId !== '') {
                (new VipDocumentDiscountRepository($this->db))->copyTo(
                    $mainId,
                    'sales_order',
                    $orderId,
                    'invoice',
                    $invoiceRefno,
                    $contactId,
                    (string) ($created['invoice']['sales_date'] ?? $salesDate),
                    $grandTotal
                );
            } elseif (array_key_exists('vip_applied', $payload) || array_key_exists('vip_tier', $payload)) {
                (new VipDocumentDiscountRepository($this->db))->upsertFromPayload(
                    $mainId,
                    'invoice',
                    $invoiceRefno,
                    $contactId,
                    (string) ($created['invoice']['sales_date'] ?? $salesDate),
                    $grandTotal,
                    $payload
                );
            }

            $this->syncPostedInvoiceLedgerDebit($mainId, $invoiceRefno, $userId);
            (new AuditTrailWriter($pdo))->write($mainId, $userId, 'Invoice', 'Create', $invoiceRefno);
            $trail->close();
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->getInvoice($mainId, $invoiceRefno) ?? $created;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function updateInvoice(int $mainId, string $invoiceRefno, array $payload): ?array
    {
        $existing = $this->getInvoice($mainId, $invoiceRefno);
        if ($existing === null) {
            return null;
        }

        $pdo = $this->db->pdo();
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $pdo->beginTransaction();
        try {
            $trail = (new DiscountTrail($this->db, $mainId, (int) ($payload['user_id'] ?? 0)))->watch('invoice', $invoiceRefno);
            $fields = [];
            $params = [
                'main_id' => (string) $mainId,
                'invoice_refno' => $invoiceRefno,
            ];

            $fieldMap = [
                'sales_date' => 'ldate',
                'sales_person' => 'lsales_person',
                'sales_person_id' => 'lsales_person_id',
                'delivery_address' => 'lsales_address',
                'reference_no' => 'lmy_refno',
                'customer_reference' => 'lyour_refno',
                'send_by' => 'lshipped',
                'price_group' => 'lprice_group',
                'credit_limit' => 'lcredit_limit',
                'terms' => 'lterms',
                'promise_to_pay' => 'lpromisorry_note',
                'po_number' => 'lpo_no',
                'remarks' => 'lnote',
                'status' => 'lstatus',
                'is_printed' => 'IsPrinted',
            ];

            foreach ($fieldMap as $inputKey => $column) {
                if (!array_key_exists($inputKey, $payload)) {
                    continue;
                }

                $value = $payload[$inputKey];
                if ($inputKey === 'status') {
                    $value = $this->normalizeStatus((string) $value);
                }
                $paramKey = 'v_' . $column;
                $fields[] = "{$column} = :{$paramKey}";
                $params[$paramKey] = $value;
            }

            if (array_key_exists('contact_id', $payload)) {
                $contactId = trim((string) $payload['contact_id']);
                if ($contactId === '') {
                    throw new RuntimeException('contact_id cannot be empty');
                }
                $fields[] = 'lcustomerid = :v_contact';
                $fields[] = 'lcustomer_name = :v_contact_name';
                $params['v_contact'] = $contactId;
                $params['v_contact_name'] = $this->resolveCustomerCompany($mainId, $contactId);
            }

            if ($fields !== []) {
                $sql = 'UPDATE tblinvoice_list SET ' . implode(', ', $fields) . ' WHERE lmain_id = :main_id AND lrefno = :invoice_refno LIMIT 1';
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
            }

            if (array_key_exists('items', $payload) && is_array($payload['items'])) {
                $salesRefno = (string) ($payload['order_id'] ?? $existing['invoice']['order_id'] ?? '');
                $userId = (int) ($payload['user_id'] ?? 1);
                $this->replaceItems($invoiceRefno, $userId, $salesRefno, $payload['items']);
            }

            $updatedInvoice = $this->getInvoice($mainId, $invoiceRefno);
            if ($updatedInvoice !== null) {
                $this->syncInventoryStockLogs($pdo, $updatedInvoice['invoice'], $updatedInvoice['items']);
            }

            $this->syncPostedInvoiceLedgerDebit(
                $mainId,
                $invoiceRefno,
                (int) ($payload['user_id'] ?? 0)
            );

            $auditUserId = isset($payload['user_id']) ? (int) $payload['user_id'] : 0;
            (new AuditTrailWriter($pdo))->write($mainId, $auditUserId, 'Invoice', 'Update', $invoiceRefno);
            $trail->close();
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->getInvoice($mainId, $invoiceRefno);
    }

    public function cancelInvoice(int $mainId, string $invoiceRefno, string $reason = ''): bool
    {
        $existing = $this->getInvoice($mainId, $invoiceRefno);
        if ($existing === null) {
            return false;
        }

        $invoice = is_array($existing['invoice'] ?? null) ? $existing['invoice'] : [];
        if ((int) ($invoice['is_cancelled'] ?? 0) === 1 || strtolower(trim((string) ($invoice['status'] ?? ''))) === 'cancelled') {
            return true;
        }

        $pdo = $this->db->pdo();
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $pdo->beginTransaction();
        try {
            $trail = (new DiscountTrail($this->db, $mainId, 0))->watch('invoice', $invoiceRefno);
            $stmt = $pdo->prepare(
                'UPDATE tblinvoice_list
                 SET lcancel_invoice = 1, lstatus = :status, lcancel_reason = :reason
                 WHERE lmain_id = :main_id AND lrefno = :invoice_refno
                 LIMIT 1'
            );
            $stmt->execute([
                'status' => 'Cancelled',
                'reason' => trim($reason),
                'main_id' => (string) $mainId,
                'invoice_refno' => $invoiceRefno,
            ]);

            if ($stmt->rowCount() === 0) {
                $pdo->rollBack();
                return false;
            }

            $this->insertCancellationInventoryRestoreLogs($pdo, $invoice, $existing['items'], $reason);
            $this->syncLinkedSalesCancellation($pdo, $mainId, (string) ($invoice['order_id'] ?? ''), trim($reason));
            $trail->close($reason);
            $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function addItem(int $mainId, int $userId, string $invoiceRefno, array $payload): array
    {
        $invoice = $this->getInvoice($mainId, $invoiceRefno);
        if ($invoice === null) {
            throw new RuntimeException('Invoice not found');
        }

        $data = $this->normalizeItemPayload($payload);
        $salesRefno = trim((string) ($payload['sales_refno'] ?? ''));

        $pdo = $this->db->pdo();
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $pdo->beginTransaction();
        try {
        $trail = (new DiscountTrail($this->db, $mainId, $userId))->watch('invoice', $invoiceRefno);
        $stmt = $pdo->prepare(
            'INSERT INTO tblinvoice_itemrec (
                lrefno, linvoice_refno, litemid, litem_refno, linv_refno,
                litemcode, lpartno, lbrand, ldesc, llocation, lqty, lprice, lremark, luser
             ) VALUES (
                :lrefno, :linvoice_refno, :litemid, :litem_refno, :linv_refno,
                :litemcode, :lpartno, :lbrand, :ldesc, :llocation, :lqty, :lprice, :lremark, :luser
             )'
        );
        $stmt->execute([
            'lrefno' => $salesRefno,
            'linvoice_refno' => $invoiceRefno,
            'litemid' => $data['item_id'],
            'litem_refno' => $data['item_refno'],
            'linv_refno' => $data['inv_refno'],
            'litemcode' => $data['item_code'],
            'lpartno' => $data['part_no'],
            'lbrand' => $data['brand'],
            'ldesc' => $data['description'],
            'llocation' => $data['location'],
            'lqty' => $data['qty'],
            'lprice' => $data['unit_price'],
            'lremark' => $data['remark'],
            'luser' => (string) $userId,
        ]);

        $itemId = (int) $this->db->pdo()->lastInsertId();
        $item = $this->findItem($mainId, $itemId);
        if ($item === null) {
            throw new RuntimeException('Failed to load created invoice item');
        }
        $invoice = $this->getInvoice($mainId, $invoiceRefno);
        if ($invoice !== null) {
            $this->syncInventoryStockLogs($pdo, $invoice['invoice'], $invoice['items']);
        }
        $this->syncPostedInvoiceLedgerDebit($mainId, $invoiceRefno, $userId);
        $trail->close();
        $pdo->commit();
        return $item;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function updateItem(int $mainId, int $itemId, array $payload): ?array
    {
        $existing = $this->findItem($mainId, $itemId);
        if ($existing === null) {
            return null;
        }

        $invoiceRefno = trim((string) ($existing['invoice_refno'] ?? ''));
        $pdo = $this->db->pdo();
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $pdo->beginTransaction();
        try {
        $trail = (new DiscountTrail($this->db, $mainId, (int) ($payload['user_id'] ?? 0)))->watch('invoice', $invoiceRefno);
        $set = [];
        $params = ['item_id' => $itemId, 'main_id' => (string) $mainId];
        $map = [
            'item_code' => 'litemcode',
            'part_no' => 'lpartno',
            'brand' => 'lbrand',
            'description' => 'ldesc',
            'location' => 'llocation',
            'qty' => 'lqty',
            'unit_price' => 'lprice',
            'remark' => 'lremark',
        ];
        foreach ($map as $input => $col) {
            if (!array_key_exists($input, $payload)) {
                continue;
            }
            $key = 'v_' . $col;
            $set[] = "{$col} = :{$key}";
            $params[$key] = $payload[$input];
        }

        if (array_key_exists('item_id', $payload)) {
            $set[] = 'litemid = :v_litemid';
            $set[] = 'litem_refno = :v_litemref';
            $set[] = 'linv_refno = :v_linvref';
            $params['v_litemid'] = (string) $payload['item_id'];
            $params['v_litemref'] = (string) $payload['item_id'];
            $params['v_linvref'] = (string) $payload['item_id'];
        }

        if ($set !== []) {
            $sql = <<<SQL
UPDATE tblinvoice_itemrec ii
INNER JOIN tblinvoice_list inv
    ON inv.lrefno = ii.linvoice_refno
SET %s
WHERE ii.lid = :item_id
  AND inv.lmain_id = :main_id
SQL;
            $stmt = $pdo->prepare(sprintf($sql, implode(', ', $set)));
            $stmt->execute($params);
        }

        $item = $this->findItem($mainId, $itemId);
        if ($invoiceRefno !== '') {
            $invoice = $this->getInvoice($mainId, $invoiceRefno);
            if ($invoice !== null) {
                $this->syncInventoryStockLogs($pdo, $invoice['invoice'], $invoice['items']);
            }
            $this->syncPostedInvoiceLedgerDebit($mainId, $invoiceRefno);
        }
        $trail->close();
        $pdo->commit();
        return $item;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function deleteItem(int $mainId, int $itemId): bool
    {
        $pdo = $this->db->pdo();
        $invoiceRefStmt = $pdo->prepare(
            'SELECT inv.lrefno
             FROM tblinvoice_itemrec ii
             INNER JOIN tblinvoice_list inv ON inv.lrefno = ii.linvoice_refno
             WHERE ii.lid = :item_id AND inv.lmain_id = :main_id
             LIMIT 1'
        );
        $invoiceRefStmt->execute(['item_id' => $itemId, 'main_id' => (string) $mainId]);
        $invoiceRefno = trim((string) ($invoiceRefStmt->fetchColumn() ?: ''));
        if ($invoiceRefno === '') {
            return false;
        }

        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $pdo->beginTransaction();
        try {
        $trail = (new DiscountTrail($this->db, $mainId, 0))->watch('invoice', $invoiceRefno);
        $stmt = $pdo->prepare(
            'DELETE ii
             FROM tblinvoice_itemrec ii
             INNER JOIN tblinvoice_list inv
                 ON inv.lrefno = ii.linvoice_refno
             WHERE ii.lid = :item_id
               AND inv.lmain_id = :main_id'
        );
        $stmt->execute([
            'item_id' => $itemId,
            'main_id' => (string) $mainId,
        ]);
        $deleted = $stmt->rowCount() > 0;
        if ($deleted) {
            $invoice = $this->getInvoice($mainId, $invoiceRefno);
            if ($invoice !== null) {
                $this->syncInventoryStockLogs($pdo, $invoice['invoice'], $invoice['items']);
            }
            $this->syncPostedInvoiceLedgerDebit($mainId, $invoiceRefno);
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

    private function syncPostedInvoiceLedgerDebit(int $mainId, string $invoiceRefno, int $actorId = 0): void
    {
        $invoiceRefno = trim($invoiceRefno);
        if ($invoiceRefno === '') {
            return;
        }

        $pdo = $this->db->pdo();
        $postedCondition = PostedSalesDocumentSql::invoiceIsPosted('inv');
        $invoiceStmt = $pdo->prepare(<<<SQL
SELECT inv.lcustomerid AS customer_id,
       inv.linvoice_no AS invoice_no,
       inv.ldate AS sales_date,
       inv.ltax_type AS tax_type,
       inv.luser AS created_by
FROM tblinvoice_list inv
WHERE inv.lmain_id = :main_id
  AND inv.lrefno = :invoice_refno
  AND {$postedCondition}
LIMIT 2
SQL);
        $invoiceStmt->execute([
            'main_id' => (string) $mainId,
            'invoice_refno' => $invoiceRefno,
        ]);
        $invoices = $invoiceStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($invoices === []) {
            return;
        }
        if (count($invoices) > 1) {
            throw new RuntimeException('Invoice has multiple active headers for the same reference; reconcile them before posting or editing');
        }
        $invoice = $invoices[0];

        $totalStmt = $pdo->prepare(<<<'SQL'
SELECT COALESCE(SUM(COALESCE(ii.lqty, 0) * COALESCE(ii.lprice, 0)), 0)
FROM tblinvoice_itemrec ii
WHERE ii.linvoice_refno = :invoice_refno
SQL);
        $totalStmt->execute(['invoice_refno' => $invoiceRefno]);
        $subtotal = round((float) $totalStmt->fetchColumn(), 2);
        $amount = strtolower(trim((string) $invoice['tax_type'])) === 'exclusive'
            ? round($subtotal * 1.12, 2)
            : $subtotal;
        $vip = (new VipDocumentDiscountRepository($this->db))->get('invoice', $invoiceRefno);
        $hasReferral = $vip !== null && $vip['referral_id'] !== null && $vip['referral_percentage'] > 0;
        if ($vip !== null && ($vip['vip_applied'] > 0 || $hasReferral)) {
            // Match the invoice total, which calculates the approved discount
            // from the current lines and the saved percentage. The case 195
            // referral discount applies to the balance after VIP.
            $discount = VipDocumentDiscount::compute($subtotal, $vip['vip_tier'], $vip['vip_percentage'], $vip['vip_applied'] > 0);
            $referralAmount = $hasReferral
                ? round($discount['total_to_pay'] * ($vip['referral_percentage'] / 100), 2)
                : 0.0;
            $totalToPay = round($discount['total_to_pay'] - $referralAmount, 2);
            $amount = VipDocumentDiscount::billedAmount($amount, $discount['discount_amount'] + $referralAmount);
            if ($vip['vip_discount_amount'] !== $discount['discount_amount']
                || $vip['referral_discount_amount'] !== $referralAmount
                || $vip['total_to_pay'] !== $totalToPay) {
                $refresh = $pdo->prepare(<<<'SQL'
UPDATE tblvip_document_discount
SET ldiscount_amount = :discount_amount, lreferral_amount = :referral_amount, ltotal_to_pay = :total_to_pay
WHERE lmain_id = :main_id AND ldocument_type = 'invoice'
  AND ldocument_refno = :invoice_refno
SQL);
                $refresh->execute([
                    'discount_amount' => $discount['discount_amount'],
                    'referral_amount' => $referralAmount,
                    'total_to_pay' => $totalToPay,
                    'main_id' => $mainId,
                    'invoice_refno' => $invoiceRefno,
                ]);
            }
        }

        $ledgerStmt = $pdo->prepare(<<<'SQL'
SELECT lid
FROM tblledger
WHERE CAST(COALESCE(lmainid, 0) AS SIGNED) = :main_id
  AND lrefno = :invoice_refno
  AND LOWER(TRIM(COALESCE(lref_name, ''))) = 'invoice'
  AND LOWER(TRIM(COALESCE(ltype, ''))) = 'debit'
ORDER BY lid ASC
SQL);
        $ledgerStmt->execute([
            'main_id' => $mainId,
            'invoice_refno' => $invoiceRefno,
        ]);
        $ledgerIds = array_map('intval', $ledgerStmt->fetchAll(PDO::FETCH_COLUMN));
        if (count($ledgerIds) > 1) {
            throw new RuntimeException('Invoice has multiple customer-ledger debit entries; reconcile them before editing this invoice');
        }

        $customerId = trim((string) ($invoice['customer_id'] ?? ''));
        if ($customerId === '') {
            throw new RuntimeException('Posted invoice has no customer ID; its ledger entry cannot be synchronized');
        }

        if ($ledgerIds !== []) {
            $update = $pdo->prepare(<<<'SQL'
UPDATE tblledger
SET lcustomerid = :customer_id,
    lamt = :ledger_amount,
    ldebit = :debit_amount,
    ldatetime = :sales_datetime
WHERE lid = :ledger_id
SQL);
            $update->execute([
                'customer_id' => $customerId,
                'ledger_amount' => $amount,
                'debit_amount' => $amount,
                'sales_datetime' => (string) ($invoice['sales_date'] ?? date('Y-m-d')),
                'ledger_id' => $ledgerIds[0],
            ]);
            return;
        }

        if ($amount <= 0) {
            return;
        }
        $insert = $pdo->prepare(<<<'SQL'
INSERT INTO tblledger
    (lcustomerid, lrefno, lamt, lmesssage, ldatetime, lmainid, ltype, lcredit, ldebit,
     luserid, lcheckdate, lcheck_no, ldcr, lpdc, lremarks, lref_name, ldebit_refno, created_at)
VALUES
    (:customer_id, :invoice_refno, :ledger_amount, :invoice_no, :sales_datetime, :main_id, 'Debit',
     0, :debit_amount, :user_id, '', '', '', 0, '', 'Invoice', :debit_refno, :created_at)
SQL);
        $insert->execute([
            'customer_id' => $customerId,
            'invoice_refno' => $invoiceRefno,
            'ledger_amount' => $amount,
            'debit_amount' => $amount,
            'invoice_no' => (string) ($invoice['invoice_no'] ?? ''),
            'sales_datetime' => (string) ($invoice['sales_date'] ?? date('Y-m-d')),
            'main_id' => (string) $mainId,
            'user_id' => $actorId > 0 ? $actorId : (int) ($invoice['created_by'] ?? 0),
            'debit_refno' => date('Ymd') . random_int(1, 1000000) . random_int(1, 1000000),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function applyAction(int $mainId, string $invoiceRefno, string $action, array $payload): ?array
    {
        $normalized = strtolower(trim($action));
        if ($normalized === 'cancel' || $normalized === 'cancelled') {
            $this->cancelInvoice($mainId, $invoiceRefno, (string) ($payload['reason'] ?? ''));
            (new AuditTrailWriter($this->db->pdo()))->write($mainId, (int) ($payload['user_id'] ?? 0), 'Invoice', 'Cancel Invoice', $invoiceRefno, (string) ($payload['reason'] ?? ''), 'Posted', 'Cancelled');
            return $this->getInvoice($mainId, $invoiceRefno);
        }

        if ($normalized === 'post' || $normalized === 'send' || $normalized === 'record_payment' || $normalized === 'mark_overdue') {
            $existingInvoice = $this->getInvoice($mainId, $invoiceRefno);
            if ($existingInvoice === null) return null;
            $pdo = $this->db->pdo();
            (new VipDocumentDiscountRepository($this->db))->ensureTable();
            $pdo->beginTransaction();
            try {
                $trail = (new DiscountTrail($this->db, $mainId, (int) ($payload['user_id'] ?? 0)))->watch('invoice', $invoiceRefno);
                \App\Support\SalesDocumentGuard::assertCanActivate(
                    $pdo, $mainId, (string) ($existingInvoice['invoice']['order_id'] ?? ''), 'invoice', $invoiceRefno
                );
                $stmt = $pdo->prepare(
                    'UPDATE tblinvoice_list
                     SET lstatus = :status, lcancel_invoice = 0
                     WHERE lmain_id = :main_id AND lrefno = :invoice_refno
                     LIMIT 1'
                );
                $stmt->execute([
                    'status' => 'Posted',
                    'main_id' => (string) $mainId,
                    'invoice_refno' => $invoiceRefno,
                ]);
                $postedInvoice = $this->getInvoice($mainId, $invoiceRefno);
                if ($postedInvoice === null) {
                    $pdo->rollBack();
                    return null;
                }
                $this->syncInventoryStockLogs($pdo, $postedInvoice['invoice'], $postedInvoice['items']);
                $this->syncPostedInvoiceLedgerDebit(
                    $mainId,
                    $invoiceRefno,
                    (int) ($payload['user_id'] ?? 0)
                );
                (new AuditTrailWriter($pdo))->write($mainId, (int) ($payload['user_id'] ?? 0), 'Invoice', 'Post Invoice', $invoiceRefno, '', 'Pending', 'Posted');
                $trail->close((string) ($payload['reason'] ?? ''));
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            return $this->getInvoice($mainId, $invoiceRefno);
        }

        if ($normalized === 'print' || $normalized === 'printed') {
            $stmt = $this->db->pdo()->prepare(
                'UPDATE tblinvoice_list
                 SET IsPrinted = 1
                 WHERE lmain_id = :main_id AND lrefno = :invoice_refno
                 LIMIT 1'
            );
            $stmt->execute([
                'main_id' => (string) $mainId,
                'invoice_refno' => $invoiceRefno,
            ]);
            return $this->getInvoice($mainId, $invoiceRefno);
        }

        if ($normalized === 'unpost') {
            $record = $this->getInvoice($mainId, $invoiceRefno);
            if ($record === null) {
                return null;
            }

            $salesRefno = trim((string) (($record['invoice']['order_id'] ?? '')));
            if ($salesRefno === '') {
                throw new RuntimeException('Unpost action is unavailable for invoices without a linked sales order');
            }

            $salesOrderRepo = new SalesOrderRepository($this->db);
            $result = $salesOrderRepo->applyAction(
                $mainId,
                $salesRefno,
                'unpost',
                [
                    'user_id' => (int) ($payload['user_id'] ?? 0),
                    'last_document_no' => (string) ($record['invoice']['invoice_no'] ?? ''),
                    'last_document_type' => 'Invoice',
                ]
            );
            if ($result === null) {
                throw new RuntimeException('Linked sales order not found');
            }

            return $result;
        }

        if ($normalized === 'update_number') {
            return $this->updateInvoiceNumber($mainId, $invoiceRefno, $payload);
        }

        throw new RuntimeException('Unsupported action: ' . $action);
    }

    /**
     * @return array{prefix: string, pad_width: int, next_number: int, next_invoice_no: string}
     */
    public function getNumberSequence(int $mainId): array
    {
        return $this->resolveNumberSequence($mainId);
    }

    /**
     * @return array{prefix: string, pad_width: int, next_number: int, next_invoice_no: string}
     */
    public function setNumberSequenceStart(int $mainId, string $startValue): array
    {
        try {
            $settings = InvoiceNumberSequence::fromStartValue($startValue);
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException($e->getMessage());
        }

        $settings = $this->nextAvailableInvoiceNumber($mainId, $settings);

        $saved = $this->sequenceStore()->saveForMain($mainId, $settings);
        $generatorNext = $this->nextNumber('Invoice');
        if ($saved['next_number'] > $generatorNext) {
            $this->insertNumberGenerator('Invoice', $saved['next_number'] - 1);
        }

        return $saved;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listItems(int $mainId, string $invoiceRefno): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT
                ii.lid AS id,
                COALESCE(ii.linvoice_refno, \'\') AS invoice_refno,
                COALESCE(ii.litemid, \'\') AS item_id,
                COALESCE(ii.litem_refno, \'\') AS item_refno,
                COALESCE(ii.linv_refno, \'\') AS inv_refno,
                COALESCE(ii.litemcode, \'\') AS item_code,
                COALESCE(ii.lpartno, \'\') AS part_no,
                COALESCE(
                    NULLIF(TRIM(ii.lbrand), \'\'),
                    (
                        SELECT soi.lbrand
                        FROM tbltransaction_item soi
                        WHERE soi.lrefno = so.lrefno
                          AND NULLIF(TRIM(soi.lbrand), \'\') IS NOT NULL
                          AND (
                              (NULLIF(ii.litem_refno, \'\') IS NOT NULL AND (soi.linv_refno = ii.litem_refno OR soi.litem_refno = ii.litem_refno))
                              OR (NULLIF(ii.linv_refno, \'\') IS NOT NULL AND (soi.linv_refno = ii.linv_refno OR soi.litem_refno = ii.linv_refno))
                              OR (NULLIF(ii.litemid, \'\') IS NOT NULL AND soi.litemid = ii.litemid)
                              OR (NULLIF(ii.litemcode, \'\') IS NOT NULL AND NULLIF(ii.lpartno, \'\') IS NOT NULL AND soi.litemcode = ii.litemcode AND soi.lpartno = ii.lpartno)
                          )
                        ORDER BY CASE
                            WHEN NULLIF(ii.litem_refno, \'\') IS NOT NULL AND (soi.linv_refno = ii.litem_refno OR soi.litem_refno = ii.litem_refno) THEN 0
                            WHEN NULLIF(ii.linv_refno, \'\') IS NOT NULL AND (soi.linv_refno = ii.linv_refno OR soi.litem_refno = ii.linv_refno) THEN 0
                            WHEN NULLIF(ii.litemid, \'\') IS NOT NULL AND soi.litemid = ii.litemid THEN 1
                            ELSE 2
                        END, soi.lid ASC
                        LIMIT 1
                    ),
                    \'\'
                ) AS brand,
                COALESCE(ii.ldesc, \'\') AS description,
                COALESCE(ii.llocation, \'\') AS location,
                COALESCE(ii.lqty, 0) AS qty,
                COALESCE(ii.lprice, 0) AS unit_price,
                (COALESCE(ii.lqty, 0) * COALESCE(ii.lprice, 0)) AS amount,
                COALESCE(ii.lremark, \'\') AS remark
             FROM tblinvoice_itemrec ii
             INNER JOIN tblinvoice_list inv
                 ON inv.lrefno = ii.linvoice_refno
             LEFT JOIN tbltransaction so
                 ON so.lrefno = inv.lsales_refno
                AND so.lmain_id = inv.lmain_id
             WHERE inv.lmain_id = :main_id
               AND inv.lrefno = :invoice_refno
             ORDER BY ii.lid ASC'
        );
        $stmt->execute(['main_id' => $mainId, 'invoice_refno' => $invoiceRefno]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed> $invoice
     * @param array<int, array<string, mixed>> $items
     */
    private function insertCancellationInventoryRestoreLogs(PDO $pdo, array $invoice, array $items, string $reason = ''): void
    {
        if ($items === []) {
            return;
        }

        $invoiceRefno = trim((string) ($invoice['invoice_refno'] ?? ''));
        if ($invoiceRefno === '') {
            return;
        }

        $check = $pdo->prepare(
            'SELECT COUNT(*) FROM tblinventory_logs
             WHERE lrefno = :refno
               AND ltransaction_type = :transaction_type
               AND lstatus_logs = "+"
               AND lout = 0'
        );
        $check->execute([
            'refno' => $invoiceRefno,
            'transaction_type' => 'Invoice',
        ]);
        if ((int) ($check->fetchColumn() ?: 0) > 0) {
            return;
        }

        $outgoing = $pdo->prepare(
            'SELECT COUNT(*) FROM tblinventory_logs
             WHERE lrefno = :refno
               AND ltransaction_type = :transaction_type
               AND lstatus_logs = "-"
               AND lout > 0'
        );
        $outgoing->execute([
            'refno' => $invoiceRefno,
            'transaction_type' => 'Invoice',
        ]);
        if ((int) ($outgoing->fetchColumn() ?: 0) === 0) {
            return;
        }

        $note = trim($reason) !== '' ? 'CANCELLED ' . trim($reason) : (string) ($invoice['customer_name'] ?? '');
        $createdAt = trim((string) ($invoice['created_at'] ?? ''));
        if ($createdAt === '') {
            $createdAt = date('Y-m-d H:i:s');
        }

        $insert = $pdo->prepare(
            'INSERT INTO tblinventory_logs
            (linvent_id, lin, lout, ltotal, ldateadded, lprocess_by, lstatus_logs, lnote, linventory_id, lprice, lrefno, lcustomer_id, llocation, lwarehouse, ltransaction_type)
            VALUES
            (:linvent_id, :lin, :lout, :ltotal, :ldateadded, :lprocess_by, :lstatus_logs, :lnote, :linventory_id, :lprice, :lrefno, :lcustomer_id, :llocation, :lwarehouse, :ltransaction_type)'
        );

        foreach ($items as $item) {
            if (strcasecmp(trim((string) ($item['remark'] ?? '')), 'OnStock') !== 0) {
                continue;
            }
            $inventoryLogRef = trim((string) ($item['inv_refno'] ?? ''));
            if ($inventoryLogRef === '') {
                $inventoryLogRef = trim((string) ($item['item_refno'] ?? ''));
            }

            $inventoryItemId = trim((string) ($item['item_id'] ?? ''));
            if ($inventoryLogRef === '' || $inventoryItemId === '') {
                continue;
            }

            $qty = max(0, (int) ($item['qty'] ?? 0));
            if ($qty <= 0) {
                continue;
            }

            $insert->execute([
                'linvent_id' => $inventoryLogRef,
                'lin' => $qty,
                'lout' => 0,
                'ltotal' => $qty,
                'ldateadded' => $createdAt,
                'lprocess_by' => 'INV ' . (string) ($invoice['invoice_no'] ?? ''),
                'lstatus_logs' => '+',
                'lnote' => $note,
                'linventory_id' => $inventoryItemId,
                'lprice' => (float) ($item['unit_price'] ?? 0),
                'lrefno' => $invoiceRefno,
                'lcustomer_id' => (string) ($invoice['contact_id'] ?? ''),
                'llocation' => (string) ($item['location'] ?? ''),
                'lwarehouse' => 'WH1',
                'ltransaction_type' => 'Invoice',
            ]);
        }
    }

    private function syncLinkedSalesCancellation(PDO $pdo, int $mainId, string $salesRefno, string $reason = ''): void
    {
        $salesRefno = trim($salesRefno);
        if ($salesRefno === '') {
            return;
        }

        $pdo->prepare(
            'UPDATE tbltransaction
             SET lcancel = 1,
                 lsubmitstat = "Cancelled",
                 ltransaction_status = "Cancelled",
                 lcancel_reason = :reason
             WHERE lrefno = :sales_refno'
        )->execute([
            'reason' => $reason,
            'sales_refno' => $salesRefno,
        ]);

        $stmt = $pdo->prepare('SELECT linquiry_refno FROM tbltransaction WHERE lrefno = :sales_refno LIMIT 1');
        $stmt->execute(['sales_refno' => $salesRefno]);
        $inquiryRefno = trim((string) ($stmt->fetchColumn() ?: ''));
        if ($inquiryRefno === '') {
            return;
        }

        $pdo->prepare(
            'UPDATE tblinquiry
             SET IsCancel = 1, lsubmitstat = "Cancelled"
             WHERE lrefno = :inquiry_refno'
        )->execute([
            'inquiry_refno' => $inquiryRefno,
        ]);

        (new SalesInquiryRepository($this->db))->syncInquiryInventoryLogs($pdo, $mainId, $inquiryRefno);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findItem(int $mainId, int $itemId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT
                ii.lid AS id,
                COALESCE(ii.linvoice_refno, \'\') AS invoice_refno,
                COALESCE(ii.litemid, \'\') AS item_id,
                COALESCE(ii.litem_refno, \'\') AS item_refno,
                COALESCE(ii.linv_refno, \'\') AS inv_refno,
                COALESCE(ii.litemcode, \'\') AS item_code,
                COALESCE(ii.lpartno, \'\') AS part_no,
                COALESCE(
                    NULLIF(TRIM(ii.lbrand), \'\'),
                    (
                        SELECT soi.lbrand
                        FROM tbltransaction_item soi
                        WHERE soi.lrefno = so.lrefno
                          AND NULLIF(TRIM(soi.lbrand), \'\') IS NOT NULL
                          AND (
                              (NULLIF(ii.litem_refno, \'\') IS NOT NULL AND (soi.linv_refno = ii.litem_refno OR soi.litem_refno = ii.litem_refno))
                              OR (NULLIF(ii.linv_refno, \'\') IS NOT NULL AND (soi.linv_refno = ii.linv_refno OR soi.litem_refno = ii.linv_refno))
                              OR (NULLIF(ii.litemid, \'\') IS NOT NULL AND soi.litemid = ii.litemid)
                              OR (NULLIF(ii.litemcode, \'\') IS NOT NULL AND NULLIF(ii.lpartno, \'\') IS NOT NULL AND soi.litemcode = ii.litemcode AND soi.lpartno = ii.lpartno)
                          )
                        ORDER BY CASE
                            WHEN NULLIF(ii.litem_refno, \'\') IS NOT NULL AND (soi.linv_refno = ii.litem_refno OR soi.litem_refno = ii.litem_refno) THEN 0
                            WHEN NULLIF(ii.linv_refno, \'\') IS NOT NULL AND (soi.linv_refno = ii.linv_refno OR soi.litem_refno = ii.linv_refno) THEN 0
                            WHEN NULLIF(ii.litemid, \'\') IS NOT NULL AND soi.litemid = ii.litemid THEN 1
                            ELSE 2
                        END, soi.lid ASC
                        LIMIT 1
                    ),
                    \'\'
                ) AS brand,
                COALESCE(ii.ldesc, \'\') AS description,
                COALESCE(ii.llocation, \'\') AS location,
                COALESCE(ii.lqty, 0) AS qty,
                COALESCE(ii.lprice, 0) AS unit_price,
                (COALESCE(ii.lqty, 0) * COALESCE(ii.lprice, 0)) AS amount,
                COALESCE(ii.lremark, \'\') AS remark
             FROM tblinvoice_itemrec ii
             INNER JOIN tblinvoice_list inv
                 ON inv.lrefno = ii.linvoice_refno
             LEFT JOIN tbltransaction so
                 ON so.lrefno = inv.lsales_refno
                AND so.lmain_id = inv.lmain_id
             WHERE ii.lid = :item_id
               AND inv.lmain_id = :main_id
             LIMIT 1'
        );
        $stmt->execute([
            'item_id' => $itemId,
            'main_id' => (string) $mainId,
        ]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        return $item === false ? null : $item;
    }

    /**
     * @param array<int, mixed> $items
     */
    private function replaceItems(string $invoiceRefno, int $userId, string $salesRefno, array $items): void
    {
        $deleteStmt = $this->db->pdo()->prepare('DELETE FROM tblinvoice_itemrec WHERE linvoice_refno = :invoice_refno');
        $deleteStmt->execute(['invoice_refno' => $invoiceRefno]);

        if ($items === []) {
            return;
        }

        $insert = $this->db->pdo()->prepare(
            'INSERT INTO tblinvoice_itemrec (
                lrefno, linvoice_refno, litemid, litem_refno, linv_refno,
                litemcode, lpartno, lbrand, ldesc, llocation, lqty, lprice, lremark, luser
             ) VALUES (
                :lrefno, :linvoice_refno, :litemid, :litem_refno, :linv_refno,
                :litemcode, :lpartno, :lbrand, :ldesc, :llocation, :lqty, :lprice, :lremark, :luser
             )'
        );
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $data = $this->normalizeItemPayload($row);
            $insert->execute([
                'lrefno' => $salesRefno,
                'linvoice_refno' => $invoiceRefno,
                'litemid' => $data['item_id'],
                'litem_refno' => $data['item_refno'],
                'linv_refno' => $data['inv_refno'],
                'litemcode' => $data['item_code'],
                'lpartno' => $data['part_no'],
                'lbrand' => $data['brand'],
                'ldesc' => $data['description'],
                'llocation' => $data['location'],
                'lqty' => $data['qty'],
                'lprice' => $data['unit_price'],
                'lremark' => $data['remark'],
                'luser' => (string) $userId,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $invoice
     * @param array<int, array<string, mixed>> $items
     */
    private function syncInventoryStockLogs(PDO $pdo, array $invoice, array $items): void
    {
        $invoiceRefno = trim((string) ($invoice['invoice_refno'] ?? ''));
        if ($invoiceRefno === '') {
            return;
        }

        $delete = $pdo->prepare(
            'DELETE FROM tblinventory_logs
             WHERE lrefno = :refno
               AND ltransaction_type = :transaction_type
               AND lstatus_logs = "-"'
        );
        $delete->execute([
            'refno' => $invoiceRefno,
            'transaction_type' => 'Invoice',
        ]);

        if ((int) ($invoice['is_cancelled'] ?? 0) === 1) {
            return;
        }

        $status = strtolower(trim((string) ($invoice['status'] ?? 'Posted')));
        if ($status === 'cancelled' || $status === 'canceled') {
            return;
        }

        $pdo->prepare(
            'DELETE FROM tblinventory_logs
             WHERE lrefno = :refno
               AND ltransaction_type = :transaction_type
               AND lstatus_logs = "+"
               AND lout = 0'
        )->execute([
            'refno' => $invoiceRefno,
            'transaction_type' => 'Invoice',
        ]);

        if ($items === []) {
            return;
        }

        $salesDate = trim((string) ($invoice['sales_date'] ?? ''));
        if ($salesDate === '') {
            $salesDate = date('Y-m-d');
        }
        $createdAt = trim((string) ($invoice['created_at'] ?? ''));
        if ($createdAt === '') {
            $createdAt = $salesDate . ' ' . date('H:i:s');
        } elseif (strlen($createdAt) <= 10) {
            $createdAt .= ' ' . date('H:i:s');
        }

        $insert = $pdo->prepare(
            'INSERT INTO tblinventory_logs
            (linvent_id, lin, lout, ltotal, ldateadded, lprocess_by, lstatus_logs, lnote, linventory_id, lprice, lrefno, lcustomer_id, llocation, lwarehouse, ltransaction_type)
            VALUES
            (:linvent_id, :lin, :lout, :ltotal, :ldateadded, :lprocess_by, :lstatus_logs, :lnote, :linventory_id, :lprice, :lrefno, :lcustomer_id, :llocation, :lwarehouse, :ltransaction_type)'
        );

        foreach ($items as $item) {
            if (strcasecmp(trim((string) ($item['remark'] ?? '')), 'OnStock') !== 0) {
                continue;
            }
            $inventoryLogRef = trim((string) ($item['inv_refno'] ?? ''));
            if ($inventoryLogRef === '') {
                $inventoryLogRef = trim((string) ($item['item_refno'] ?? ''));
            }
            $inventoryItemId = trim((string) ($item['item_id'] ?? ''));
            $qty = max(0, (int) ($item['qty'] ?? 0));
            if ($inventoryLogRef === '' || $inventoryItemId === '' || $qty <= 0) {
                continue;
            }

            $insert->execute([
                'linvent_id' => $inventoryLogRef,
                'lin' => 0,
                'lout' => $qty,
                'ltotal' => $qty,
                'ldateadded' => $createdAt,
                'lprocess_by' => 'INV ' . (string) ($invoice['invoice_no'] ?? ''),
                'lstatus_logs' => '-',
                'lnote' => (string) ($invoice['customer_name'] ?? ''),
                'linventory_id' => $inventoryItemId,
                'lprice' => (float) ($item['unit_price'] ?? 0),
                'lrefno' => $invoiceRefno,
                'lcustomer_id' => (string) ($invoice['contact_id'] ?? ''),
                'llocation' => (string) ($item['location'] ?? ''),
                'lwarehouse' => 'WH1',
                'ltransaction_type' => 'Invoice',
            ]);
        }
    }

    /**
     * @return array{item_id:string,item_refno:string,inv_refno:string,item_code:string,part_no:string,brand:string,description:string,location:string,qty:int,unit_price:float,remark:string}
     */
    private function normalizeItemPayload(array $payload): array
    {
        $itemId = trim((string) ($payload['item_id'] ?? ''));
        $itemRefno = trim((string) ($payload['item_refno'] ?? $payload['inv_refno'] ?? $itemId));
        $invRefno = trim((string) ($payload['inv_refno'] ?? $payload['item_refno'] ?? $itemRefno));

        if ($itemId === '') {
            $itemId = $itemRefno !== '' ? $itemRefno : $invRefno;
        }

        return [
            'item_id' => $itemId,
            'item_refno' => $itemRefno,
            'inv_refno' => $invRefno,
            'item_code' => trim((string) ($payload['item_code'] ?? '')),
            'part_no' => trim((string) ($payload['part_no'] ?? '')),
            'brand' => trim((string) ($payload['brand'] ?? '')),
            'description' => trim((string) ($payload['description'] ?? '')),
            'location' => trim((string) ($payload['location'] ?? '')),
            'qty' => max(0, (int) ($payload['qty'] ?? 0)),
            'unit_price' => (float) ($payload['unit_price'] ?? 0),
            'remark' => trim((string) ($payload['remark'] ?? 'OnStock')),
        ];
    }

    private function normalizeStatus(string $status): string
    {
        $normalized = strtolower(trim($status));
        if ($normalized === 'cancelled' || $normalized === 'canceled') {
            return 'Cancelled';
        }
        if ($normalized === 'posted' || $normalized === 'sent' || $normalized === 'paid' || $normalized === 'overdue') {
            return 'Posted';
        }
        return 'Pending';
    }

    private function resolveCustomerCompany(int $mainId, string $contactId): string
    {
        if ($contactId === '') {
            return '';
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT COALESCE(lcompany, \'\') AS lcompany
             FROM tblpatient
             WHERE lmain_id = :main_id
               AND lsessionid = :contact_id
               AND COALESCE(ldeleted, 0) = 0
             LIMIT 1'
        );
        $stmt->execute([
            'main_id' => (string) $mainId,
            'contact_id' => $contactId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return '';
        }
        return (string) ($row['lcompany'] ?? '');
    }

    private function nextNumber(string $type): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COALESCE(MAX(lmax_no), 0) AS max_no
             FROM tblnumber_generator
             WHERE ltransaction_type = :type'
        );
        $stmt->execute(['type' => $type]);
        $max = (int) ($stmt->fetchColumn() ?: 0);
        return $max + 1;
    }

    /**
     * @return array{invoice_no: string, number: int}
     */
    private function allocateNextInvoiceNumber(int $mainId): array
    {
        $sequence = $this->nextAvailableInvoiceNumber($mainId, $this->resolveNumberSequence($mainId));
        $invoiceNo = $sequence['next_invoice_no'];

        $this->insertNumberGenerator('Invoice', $sequence['next_number']);
        $this->sequenceStore()->saveForMain($mainId, [
            'prefix' => $sequence['prefix'],
            'pad_width' => $sequence['pad_width'],
            'next_number' => $sequence['next_number'] + 1,
        ]);

        return [
            'invoice_no' => $invoiceNo,
            'number' => $sequence['next_number'],
        ];
    }

    /**
     * @return array{prefix: string, pad_width: int, next_number: int, next_invoice_no: string}
     */
    private function resolveNumberSequence(int $mainId): array
    {
        $store = $this->sequenceStore();
        if ($store->hasMain($mainId)) {
            return $store->loadForMain($mainId);
        }

        return InvoiceNumberSequence::normalize([
            'prefix' => 'T-',
            'pad_width' => 0,
            'next_number' => $this->nextNumber('Invoice'),
        ]);
    }

    /**
     * @param array{prefix: string, pad_width: int, next_number: int, next_invoice_no: string} $sequence
     * @return array{prefix: string, pad_width: int, next_number: int, next_invoice_no: string}
     */
    private function nextAvailableInvoiceNumber(int $mainId, array $sequence): array
    {
        return InvoiceNumberSequence::nextAvailable(
            $sequence,
            fn (string $invoiceNo): bool => $this->invoiceNumberExists($mainId, $invoiceNo)
        );
    }

    private function invoiceNumberExists(int $mainId, string $invoiceNo, ?string $exceptRefno = null): bool
    {
        $sql = 'SELECT 1
             FROM tblinvoice_list
             WHERE lmain_id = :main_id
               AND linvoice_no = :invoice_no';
        $params = [
            'main_id' => (string) $mainId,
            'invoice_no' => $invoiceNo,
        ];
        if ($exceptRefno !== null && $exceptRefno !== '') {
            $sql .= ' AND lrefno <> :except_refno';
            $params['except_refno'] = $exceptRefno;
        }
        $sql .= ' LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private function updateInvoiceNumber(int $mainId, string $invoiceRefno, array $payload): ?array
    {
        $existing = $this->getInvoice($mainId, $invoiceRefno);
        if ($existing === null) {
            return null;
        }

        $invoiceNo = trim((string) ($payload['invoice_no'] ?? ''));
        if ($invoiceNo === '') {
            throw new RuntimeException('invoice_no is required');
        }

        // Optional audit note; number-only edits do not require staff to fill a reason form.
        $reason = trim((string) ($payload['reason'] ?? ''));
        if ($reason === '') {
            $reason = 'Updated invoice number';
        }

        if ($this->invoiceNumberExists($mainId, $invoiceNo, $invoiceRefno)) {
            throw new RuntimeException('Invoice number already exists: ' . $invoiceNo);
        }

        $salesDate = trim((string) ($payload['sales_date'] ?? ''));
        $trackingNo = trim((string) ($payload['tracking_no'] ?? ''));
        $userId = (int) ($payload['user_id'] ?? 0);

        $pdo = $this->db->pdo();
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $pdo->beginTransaction();
        try {
            $fields = ['linvoice_no = :invoice_no'];
            $params = [
                'invoice_no' => $invoiceNo,
                'main_id' => (string) $mainId,
                'invoice_refno' => $invoiceRefno,
            ];

            if ($salesDate !== '') {
                $fields[] = 'ldate = :sales_date';
                $fields[] = 'ldatetime = CONCAT(:sales_date, \' \', TIME(COALESCE(ldatetime, NOW())))';
                $params['sales_date'] = $salesDate;
            }

            if (array_key_exists('tracking_no', $payload)) {
                $fields[] = 'ldm_trackingno = :tracking_no';
                $params['tracking_no'] = $trackingNo;
            }

            $stmt = $pdo->prepare(
                'UPDATE tblinvoice_list
                 SET ' . implode(', ', $fields) . '
                 WHERE lmain_id = :main_id AND lrefno = :invoice_refno
                 LIMIT 1'
            );
            $stmt->execute($params);
            if ($stmt->rowCount() === 0) {
                $pdo->rollBack();
                return null;
            }

            $salesRefno = trim((string) ($existing['invoice']['order_id'] ?? ''));
            if ($salesRefno !== '') {
                $sync = $pdo->prepare(
                    'UPDATE tbltransaction
                     SET invoice_no = :invoice_no
                     WHERE lmain_id = :main_id
                       AND lrefno = :sales_refno
                     LIMIT 1'
                );
                $sync->execute([
                    'invoice_no' => $invoiceNo,
                    'main_id' => (string) $mainId,
                    'sales_refno' => $salesRefno,
                ]);
            }

            (new AuditTrailWriter($pdo))->write(
                $mainId,
                $userId > 0 ? $userId : (int) ($existing['invoice']['user_id'] ?? 0),
                'Invoice',
                'Update Number',
                $invoiceRefno,
                $reason
            );

            try {
                $parsed = InvoiceNumberSequence::parse($invoiceNo);
                $sequence = $this->resolveNumberSequence($mainId);
                if ($parsed['number'] >= $sequence['next_number']) {
                    $this->sequenceStore()->saveForMain($mainId, [
                        'prefix' => $sequence['prefix'],
                        'pad_width' => $sequence['pad_width'],
                        'next_number' => $parsed['number'] + 1,
                    ]);
                    $this->insertNumberGenerator('Invoice', $parsed['number']);
                }
            } catch (InvalidArgumentException) {
                // Manual numbers that do not end in digits still save; sequence is unchanged.
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->getInvoice($mainId, $invoiceRefno);
    }

    private function insertNumberGenerator(string $type, int $number): void
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO tblnumber_generator (ltransaction_type, lmax_no)
             VALUES (:type, :number)'
        );
        $stmt->execute([
            'type' => $type,
            'number' => $number,
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function bindParams(\PDOStatement $stmt, array $params, bool $includeLimit): void
    {
        foreach ($params as $key => $value) {
            if (($key === 'limit' || $key === 'offset') && !$includeLimit) {
                continue;
            }
            if (($key === 'limit' || $key === 'offset') && $includeLimit) {
                $stmt->bindValue(':' . $key, (int) $value, PDO::PARAM_INT);
                continue;
            }

            if (is_int($value)) {
                $stmt->bindValue(':' . $key, $value, PDO::PARAM_INT);
            } else {
                $stmt->bindValue(':' . $key, (string) $value, PDO::PARAM_STR);
            }
        }
    }
}
