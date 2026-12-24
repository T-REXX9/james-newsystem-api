<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Repositories\NotificationsRepository;
use App\Support\AuditTrailWriter;
use App\Support\DiscountTrail;
use App\Support\SalesDocumentNumberReuse;
use App\Support\SalesDocumentGuard;
use App\Support\VipDocumentDiscount;
use PDO;
use RuntimeException;

final class SalesOrderRepository
{
    private const INVOICE_ITEM_LIMIT = 16;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array{
     *   items: array<int, array<string, mixed>>,
     *   meta: array<string, mixed>
     * }
     */
    public function listSalesOrders(
        int $mainId,
        ?int $month = null,
        ?int $year = null,
        string $status = 'all',
        string $search = '',
        int $page = 1,
        int $perPage = 100,
        int $viewerUserId = 0,
        string $dateField = 'created'
    ): array {
        if ($month === null || $year === null) {
            $period = $this->resolveLatestPeriod($mainId);
            $month = $period['month'];
            $year = $period['year'];
        }

        $page = max(1, $page);
        $perPage = min(500, max(1, $perPage));
        $offset = ($page - 1) * $perPage;

        // Use ldate (sales_date) for 'sales' filter, default to ldate (creation date in legacy)
        $dateColumn = $dateField === 'sales' ? 'so.ldate' : 'so.ldate';

        $params = [
            'main_id' => (string) $mainId,
            'month' => $month,
            'year' => $year,
            'limit' => $perPage,
            'offset' => $offset,
        ];
        $where = [
            'so.lmain_id = :main_id',
            "MONTH({$dateColumn}) = :month",
            "YEAR({$dateColumn}) = :year",
        ];

        $normalizedStatus = strtolower(trim($status));
        if ($normalizedStatus === '' || $normalizedStatus === 'active') {
            $where[] = 'COALESCE(so.lcancel, 0) = 0';
        } elseif ($normalizedStatus === 'cancelled' || $normalizedStatus === 'canceled') {
            $where[] = "(COALESCE(so.lcancel, 0) = 1 OR LOWER(COALESCE(so.lsubmitstat, '')) = 'cancelled' OR LOWER(COALESCE(so.ltransaction_status, '')) = 'cancelled')";
        } elseif ($normalizedStatus === 'pending' || $normalizedStatus === 'draft' || $normalizedStatus === 'unposted') {
            $where[] = 'COALESCE(so.lcancel, 0) = 0';
            $where[] = "LOWER(COALESCE(so.lsubmitstat, 'pending')) = 'pending'";
        } elseif ($normalizedStatus === 'submitted') {
            $where[] = 'COALESCE(so.lcancel, 0) = 0';
            $where[] = "LOWER(COALESCE(so.lsubmitstat, '')) = 'submitted'";
        } elseif ($normalizedStatus === 'approved') {
            $where[] = 'COALESCE(so.lcancel, 0) = 0';
            $where[] = "LOWER(COALESCE(so.lsubmitstat, '')) = 'approved'";
        } elseif ($normalizedStatus === 'posted') {
            $where[] = 'COALESCE(so.lcancel, 0) = 0';
            $where[] = "(LOWER(COALESCE(so.lsubmitstat, '')) = 'posted' OR LOWER(COALESCE(so.ltransaction_status, '')) = 'posted')";
        } elseif ($normalizedStatus !== 'all') {
            $where[] = 'COALESCE(so.lcancel, 0) = 0';
        }

        $trimmedSearch = trim($search);
        if ($trimmedSearch !== '') {
            $params['search_so'] = '%' . $trimmedSearch . '%';
            $params['search_ref'] = '%' . $trimmedSearch . '%';
            $params['search_customer'] = '%' . $trimmedSearch . '%';
            $params['search_contact'] = '%' . $trimmedSearch . '%';
            $params['search_inquiry'] = '%' . $trimmedSearch . '%';
            $params['search_item'] = '%' . $trimmedSearch . '%';
            $where[] = <<<SQL
(
    COALESCE(so.lsaleno, '') LIKE :search_so
    OR COALESCE(so.lrefno, '') LIKE :search_ref
    OR COALESCE(so.lcompany, '') LIKE :search_customer
    OR COALESCE(so.lcustomerid, '') LIKE :search_contact
    OR COALESCE(so.linquiry_no, '') LIKE :search_inquiry
    OR EXISTS (
        SELECT 1
        FROM tbltransaction_item soi_search
        WHERE soi_search.lrefno = so.lrefno
          AND COALESCE(soi_search.lcancel, 0) = 0
          AND CONCAT_WS(' ', COALESCE(soi_search.lpartno, ''), COALESCE(soi_search.litemcode, ''), COALESCE(soi_search.ldesc, '')) LIKE :search_item
    )
)
SQL;
        }

        $whereSql = implode(' AND ', $where);

        $countStmt = $this->db->pdo()->prepare("SELECT COUNT(*) AS total FROM tbltransaction so WHERE {$whereSql}");
        $this->bindParams($countStmt, $params, false);
        $countStmt->execute();
        $total = (int) ($countStmt->fetchColumn() ?: 0);

        $sql = <<<SQL
SELECT
    so.lid AS id,
    COALESCE(so.luser, '') AS user_id,
    COALESCE(so.luser, '') AS created_by_id,
    COALESCE(so.lrefno, '') AS sales_refno,
    COALESCE(so.lsaleno, '') AS sales_no,
    COALESCE(so.ldate, '') AS sales_date,
    COALESCE(so.ltime, '') AS sales_time,
    COALESCE(so.lcustomerid, '') AS contact_id,
    COALESCE(so.lcompany, '') AS customer_company,
    COALESCE(NULLIF(TRIM(CONCAT(COALESCE(current_agent.lfname, ''), ' ', COALESCE(current_agent.llname, ''))), ''), '') AS sales_person,
    COALESCE(CAST(current_agent.lid AS CHAR), '') AS sales_person_id,
    COALESCE(so.lsales_address, '') AS delivery_address,
    COALESCE(so.lmy_refno, '') AS reference_no,
    COALESCE(so.lyour_refno, '') AS customer_reference,
    COALESCE(so.lshipped, '') AS send_by,
    COALESCE(so.lprice_group, '') AS price_group,
    COALESCE(so.lcredit_limit, 0) AS credit_limit,
    COALESCE(so.lterms, '') AS terms,
    COALESCE(so.lpromissory_note, '') AS promise_to_pay,
    COALESCE(so.lpo_no, '') AS po_number,
    COALESCE(so.lnote, '') AS remarks,
    COALESCE(so.lsubmitstat, 'Pending') AS status,
    COALESCE(so.ltransaction_status, 'Pending') AS transaction_status,
    COALESCE(so.lcancel, 0) AS is_cancelled,
    COALESCE(so.linquiry_refno, '') AS inquiry_refno,
    COALESCE(so.linquiry_no, '') AS inquiry_no,
    COALESCE(so.ldr_refno, '') AS order_slip_refno,
    COALESCE(so.ldr_no, '') AS order_slip_no,
    COALESCE(so.invoice_refno, '') AS invoice_refno,
    COALESCE(so.invoice_no, '') AS invoice_no,
    CASE WHEN COALESCE(so.ldr_refno, '') = '' AND COALESCE(so.invoice_refno, '') = '' THEN 1 ELSE 0 END AS is_editable,
    TRIM(CONCAT(COALESCE(acc.lfname, ''), ' ', COALESCE(acc.llname, ''))) AS created_by
FROM tbltransaction so
LEFT JOIN tblaccount acc
    ON acc.lid = so.luser
LEFT JOIN tblpatient current_customer
    ON current_customer.lmain_id = so.lmain_id
   AND current_customer.lsessionid = so.lcustomerid
   AND COALESCE(current_customer.ldeleted, 0) = 0
LEFT JOIN tblaccount current_agent
    ON current_agent.lid = current_customer.lsales_person
   AND COALESCE(current_agent.lstatus, 0) = 1
WHERE {$whereSql}
ORDER BY so.lid DESC
LIMIT :limit OFFSET :offset
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $this->bindParams($stmt, $params, true);
        $stmt->execute();
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $refnos = array_values(array_filter(array_map(
            static fn(array $row): string => (string) ($row['sales_refno'] ?? ''),
            $items
        )));

        $aggregateByRef = $this->fetchListAggregatesByRefnos($refnos);
        $vipByRef = (new VipDocumentDiscountRepository($this->db))->mapForType('sales_order', $refnos);
        $viewerIsApprover = $viewerUserId > 0 ? $this->isApprover($mainId, $viewerUserId, 'SO') : false;
        foreach ($items as &$row) {
            $ref = (string) ($row['sales_refno'] ?? '');
            $agg = $aggregateByRef[$ref] ?? ['item_count' => 0, 'grand_total' => 0.0];
            $row['item_count'] = (int) ($agg['item_count'] ?? 0);
            $row['grand_total'] = (float) ($agg['grand_total'] ?? 0);
            $row = array_merge($row, $vipByRef[$ref] ?? [
                'vip_applied' => 0,
                'vip_tier' => 'regular',
                'vip_percentage' => 0.0,
                'vip_discount_amount' => 0.0,
                'total_to_pay' => (float) $row['grand_total'],
            ]);
            $row['viewer_is_approver'] = $viewerIsApprover;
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
             FROM tbltransaction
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
    soi.lrefno AS sales_refno,
    COUNT(*) AS item_count,
    SUM(COALESCE(soi.lqty, 0) * COALESCE(soi.lprice, 0)) AS grand_total
FROM tbltransaction_item soi
WHERE COALESCE(soi.lcancel, 0) = 0
  AND soi.lrefno IN (
    %s
  )
GROUP BY soi.lrefno
SQL;
        $stmt = $this->db->pdo()->prepare(sprintf($sql, implode(', ', $placeholders)));
        foreach ($bindings as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $mapped = [];
        foreach ($rows as $row) {
            $ref = (string) ($row['sales_refno'] ?? '');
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
    public function getSalesOrder(int $mainId, string $salesRefno, int $viewerUserId = 0): ?array
    {
        $orderSql = <<<SQL
SELECT
    so.lid AS id,
    COALESCE(so.luser, '') AS created_by_id,
    COALESCE(so.lrefno, '') AS sales_refno,
    COALESCE(so.lsaleno, '') AS sales_no,
    COALESCE(so.ldate, '') AS sales_date,
    COALESCE(so.ltime, '') AS sales_time,
    COALESCE(so.lcustomerid, '') AS contact_id,
    COALESCE(so.lcompany, '') AS customer_company,
    COALESCE(NULLIF(TRIM(CONCAT(COALESCE(current_agent.lfname, ''), ' ', COALESCE(current_agent.llname, ''))), ''), '') AS sales_person,
    COALESCE(CAST(current_agent.lid AS CHAR), '') AS sales_person_id,
    COALESCE(so.lsales_address, '') AS delivery_address,
    COALESCE(so.lmy_refno, '') AS reference_no,
    COALESCE(so.lyour_refno, '') AS customer_reference,
    COALESCE(so.lshipped, '') AS send_by,
    COALESCE(so.lprice_group, '') AS price_group,
    COALESCE(so.lcredit_limit, 0) AS credit_limit,
    COALESCE(so.lterms, '') AS terms,
    COALESCE(so.lterm_condition, '') AS terms_condition,
    COALESCE(so.lpromissory_note, '') AS promise_to_pay,
    COALESCE(so.lpo_no, '') AS po_number,
    COALESCE(so.lnote, '') AS remarks,
    COALESCE(so.lsubmitstat, 'Pending') AS status,
    COALESCE(so.ltransaction_status, 'Pending') AS transaction_status,
    COALESCE(so.lcancel, 0) AS is_cancelled,
    COALESCE(so.lcancel_reason, '') AS cancel_reason,
    COALESCE(so.linquiry_refno, '') AS inquiry_refno,
    COALESCE(so.linquiry_no, '') AS inquiry_no,
    COALESCE(so.ldr_refno, '') AS order_slip_refno,
    COALESCE(so.ldr_no, '') AS order_slip_no,
    COALESCE(so.invoice_refno, '') AS invoice_refno,
    COALESCE(so.invoice_no, '') AS invoice_no,
    COALESCE(so.lurgency, '') AS urgency,
    COALESCE(so.lurgency_date, NULL) AS urgency_date,
    TRIM(CONCAT(COALESCE(acc.lfname, ''), ' ', COALESCE(acc.llname, ''))) AS created_by
FROM tbltransaction so
LEFT JOIN tblaccount acc
    ON acc.lid = so.luser
LEFT JOIN tblpatient current_customer
    ON current_customer.lmain_id = so.lmain_id
   AND current_customer.lsessionid = so.lcustomerid
   AND COALESCE(current_customer.ldeleted, 0) = 0
LEFT JOIN tblaccount current_agent
    ON current_agent.lid = current_customer.lsales_person
   AND COALESCE(current_agent.lstatus, 0) = 1
WHERE so.lmain_id = :main_id
  AND (so.lrefno = :sales_refno_by_ref OR so.lid = CAST(:sales_refno_by_id AS UNSIGNED))
LIMIT 1
SQL;
        $orderStmt = $this->db->pdo()->prepare($orderSql);
        $orderStmt->execute([
            'main_id' => (string) $mainId,
            'sales_refno_by_ref' => $salesRefno,
            'sales_refno_by_id' => $salesRefno,
        ]);
        $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
        if ($order === false) {
            return null;
        }

        $items = $this->listItems($salesRefno);
        $order['is_editable'] = trim((string) ($order['order_slip_refno'] ?? '')) === ''
            && trim((string) ($order['invoice_refno'] ?? '')) === '';
        $order['viewer_is_approver'] = $viewerUserId > 0 ? $this->isApprover($mainId, $viewerUserId, 'SO') : false;
        $summary = [
            'item_count' => count($items),
            'total_qty' => 0,
            'grand_total' => 0.0,
        ];
        foreach ($items as $item) {
            $summary['total_qty'] += (int) ($item['qty'] ?? 0);
            $summary['grand_total'] += (float) ($item['amount'] ?? 0);
        }

        $order['discount_remarks'] = DiscountTrail::remarksOf($this->db, $mainId, 'sales_order', (string) ($order['sales_refno'] ?? ''));
        $order = (new VipDocumentDiscountRepository($this->db))->attach(
            $order,
            'sales_order',
            $salesRefno,
            (float) $summary['grand_total']
        );
        $summary['vip_applied'] = (int) ($order['vip_applied'] ?? 0);
        $summary['vip_tier'] = (string) ($order['vip_tier'] ?? 'regular');
        $summary['vip_percentage'] = (float) ($order['vip_percentage'] ?? 0);
        $summary['vip_discount_amount'] = (float) ($order['vip_discount_amount'] ?? 0);
        $summary['total_to_pay'] = (float) ($order['total_to_pay'] ?? $summary['grand_total']);

        return [
            'order' => $order,
            'items' => $items,
            'summary' => $summary,
        ];
    }

    /**
     * Recalculate VIP values for an inquiry-linked order that has not yet
     * generated an order slip or invoice.
     *
     * @return array<string, mixed>|null
     */
    public function recalculateVipDiscount(int $mainId, int $userId, string $salesRefno): ?array
    {
        $vipRepository = new VipDocumentDiscountRepository($this->db);
        $vipRepository->ensureTable();
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare(
                'SELECT so.lrefno, so.lcustomerid, so.lcancel, so.lsubmitstat, so.ltransaction_status, so.linquiry_refno,
                        COALESCE(so.ldr_refno, \'\') AS order_slip_refno,
                        COALESCE(so.invoice_refno, \'\') AS invoice_refno,
                        EXISTS (SELECT 1 FROM tbldelivery_receipt dr
                                WHERE dr.lmain_id = so.lmain_id AND dr.lsales_refno = so.lrefno) AS has_order_slip,
                        EXISTS (SELECT 1 FROM tblinvoice_list inv
                                WHERE inv.lmain_id = so.lmain_id AND inv.lsales_refno = so.lrefno) AS has_invoice
                 FROM tbltransaction so
                 WHERE so.lmain_id = :main_id
                   AND (so.lrefno = :refno OR so.lid = CAST(:refno_id AS UNSIGNED))
                 LIMIT 1 FOR UPDATE'
            );
            $lock->execute([
                'main_id' => $mainId,
                'refno' => $salesRefno,
                'refno_id' => $salesRefno,
            ]);
            $orderRow = $lock->fetch(PDO::FETCH_ASSOC);
            if ($orderRow === false) {
                $pdo->rollBack();
                return null;
            }

            if ((int) ($orderRow['lcancel'] ?? 0) > 0
                || strtolower(trim((string) ($orderRow['lsubmitstat'] ?? ''))) === 'cancelled') {
                throw new RuntimeException('Cancelled sales orders cannot have their VIP discount recalculated');
            }
            if (trim((string) ($orderRow['order_slip_refno'] ?? '')) !== ''
                || trim((string) ($orderRow['invoice_refno'] ?? '')) !== ''
                || (int) ($orderRow['has_order_slip'] ?? 0) > 0
                || (int) ($orderRow['has_invoice'] ?? 0) > 0
                || strtolower(trim((string) ($orderRow['ltransaction_status'] ?? ''))) === 'posted') {
                throw new RuntimeException('Unpost the linked order slip or invoice before recalculating the VIP discount');
            }

            $inquiryRefno = trim((string) ($orderRow['linquiry_refno'] ?? ''));
            if ($inquiryRefno === '') {
                throw new RuntimeException('VIP recalculation is available only for sales orders linked to a sales inquiry');
            }

            $inquiryRepository = new SalesInquiryRepository($this->db);
            $inquiry = $inquiryRepository->getInquiry($mainId, $inquiryRefno);
            if ($inquiry === null) {
                throw new RuntimeException('The linked sales inquiry could not be found');
            }
            if ((string) ($inquiry['contact_id'] ?? '') !== (string) ($orderRow['lcustomerid'] ?? '')) {
                throw new RuntimeException('The linked sales inquiry customer does not match this sales order');
            }

            $orderRefno = (string) ($orderRow['lrefno'] ?? '');
            $order = $this->getSalesOrder($mainId, $orderRefno);
            if ($order === null) {
                throw new RuntimeException('Sales order not found');
            }

            $trail = (new DiscountTrail($this->db, $mainId, $userId))->watch('sales_order', $orderRefno);
            $vipPayload = $inquiryRepository->resolveVipPayloadForInquiry($mainId, $inquiryRefno, $inquiry);
            $previous = $vipRepository->get('sales_order', $orderRefno);
            $orderTotal = (float) ($order['summary']['grand_total'] ?? 0);
            $vipRepository->upsertFromPayload(
                $mainId,
                'sales_inquiry',
                $inquiryRefno,
                (string) ($inquiry['contact_id'] ?? ''),
                (string) ($inquiry['sales_date'] ?? ''),
                (float) ($inquiry['grand_total'] ?? 0),
                $vipPayload
            );
            $vipRepository->upsertFromPayload(
                $mainId,
                'sales_order',
                $orderRefno,
                (string) ($orderRow['lcustomerid'] ?? ''),
                (string) ($order['order']['sales_date'] ?? ''),
                $orderTotal,
                $vipPayload
            );
            $current = $vipRepository->get('sales_order', $orderRefno);
            $trail->close();
            $pdo->commit();

            (new AuditTrailWriter($pdo))->write(
                $mainId,
                $userId,
                'Sales Order',
                'Recalculate VIP Discount',
                $orderRefno,
                '',
                sprintf(
                    '%s:%s%%:%s:discount=%s:total=%s',
                    $previous['vip_tier'] ?? 'regular',
                    $previous['vip_percentage'] ?? 0,
                    ((int) ($previous['vip_applied'] ?? 0)) === 1 ? 'applied' : 'not-applied',
                    number_format((float) ($previous['vip_discount_amount'] ?? 0), 2, '.', ''),
                    number_format((float) ($previous['total_to_pay'] ?? 0), 2, '.', '')
                ),
                sprintf(
                    '%s:%s%%:%s:discount=%s:total=%s',
                    $current['vip_tier'] ?? 'regular',
                    $current['vip_percentage'] ?? 0,
                    ((int) ($current['vip_applied'] ?? 0)) === 1 ? 'applied' : 'not-applied',
                    number_format((float) ($current['vip_discount_amount'] ?? 0), 2, '.', ''),
                    number_format((float) ($current['total_to_pay'] ?? 0), 2, '.', '')
                )
            );

            return $this->getSalesOrder($mainId, $orderRefno);
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    public function createSalesOrder(int $mainId, int $userId, array $payload): array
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
            $salesRefno = trim((string) ($payload['sales_refno'] ?? ''));
            if ($salesRefno === '') {
                $salesRefno = date('YmdHis') . random_int(10000, 99999);
            }

            $inquiryRef = trim((string) ($payload['inquiry_refno'] ?? $payload['inquiry_id'] ?? ''));
            $trail = (new DiscountTrail($this->db, $mainId, $userId))
                ->watch('sales_inquiry', $inquiryRef)
                ->watch('sales_order', $salesRefno);
            if ($inquiryRef !== '') {
                $trail->copiedFrom('sales_order', $salesRefno, 'sales_inquiry', $inquiryRef);
            } else {
                $trail->setByStaff('vip', 'referral');
            }

            $salesNo = trim((string) ($payload['sales_no'] ?? ''));
            if ($salesNo === '') {
                $salesNo = $this->generateSalesNumber($pdo);
            }

            $salesDate = $this->normalizeDate((string) ($payload['sales_date'] ?? date('Y-m-d')));
            $salesTime = $this->normalizeTime((string) ($payload['sales_time'] ?? date('H:i:s')));
            $status = $this->normalizeSubmitStatus((string) ($payload['status'] ?? 'Pending'));
            $transactionStatus = $this->normalizeTransactionStatus((string) ($payload['transaction_status'] ?? $status));

            $terms = trim((string) ($payload['terms'] ?? ''));
            $termCondition = trim((string) ($payload['terms_condition'] ?? ''));
            if ($terms === '' || $termCondition === '') {
                $latestTerms = $this->getLatestTerms($contactId);
                if ($terms === '') {
                    $terms = (string) ($latestTerms['lclass_code'] ?? ($customer['lterms'] ?? ''));
                }
                if ($termCondition === '') {
                    $termCondition = (string) ($latestTerms['lname'] ?? ($customer['lterms'] ?? ''));
                }
            }

            $salesAttribution = $this->resolveCreatingUserSalesAttribution($userId, $payload);

            $insert = $pdo->prepare(
                'INSERT INTO tbltransaction
                (lsaleno, ldate, ltime, lcustomerid, lmain_id, luser, lrefno, lbranch, lt_lfname, lt_llname, lcompany, lsales_address, lmy_refno, lyour_refno, lshipped, lprice_group, lcredit_limit, lpromissory_note, lpo_no, lnote, lterms, lterm_condition, lsales_person, lsales_person_id, lsubmitstat, ltransaction_status, lcancel, linquiry_refno, linquiry_no, IsInquiry, lurgency, lurgency_date)
                VALUES
                (:lsaleno, :ldate, :ltime, :lcustomerid, :lmain_id, :luser, :lrefno, :lbranch, :lt_lfname, :lt_llname, :lcompany, :lsales_address, :lmy_refno, :lyour_refno, :lshipped, :lprice_group, :lcredit_limit, :lpromissory_note, :lpo_no, :lnote, :lterms, :lterm_condition, :lsales_person, :lsales_person_id, :lsubmitstat, :ltransaction_status, :lcancel, :linquiry_refno, :linquiry_no, 0, :lurgency, :lurgency_date)'
            );
            $insert->execute([
                'lsaleno' => $salesNo,
                'ldate' => $salesDate,
                'ltime' => $salesTime,
                'lcustomerid' => $contactId,
                'lmain_id' => (string) $mainId,
                'luser' => (string) $userId,
                'lrefno' => $salesRefno,
                'lbranch' => (string) ($payload['branch'] ?? 'mainbranch'),
                'lt_lfname' => (string) ($customer['lfname'] ?? ''),
                'lt_llname' => (string) ($customer['llname'] ?? ''),
                'lcompany' => $this->stringOrFallback($payload['customer_company'] ?? null, (string) ($customer['lcompany'] ?? '')),
                'lsales_address' => $this->stringOrFallback($payload['delivery_address'] ?? null, (string) ($customer['ldelivery_address'] ?? '')),
                'lmy_refno' => (string) ($payload['reference_no'] ?? $salesNo),
                'lyour_refno' => (string) ($payload['customer_reference'] ?? ''),
                'lshipped' => (string) ($payload['send_by'] ?? ''),
                'lprice_group' => (string) ($payload['price_group'] ?? ($customer['lprice_group'] ?? '')),
                'lcredit_limit' => isset($payload['credit_limit']) ? (float) $payload['credit_limit'] : (float) ($customer['lcredit'] ?? 0),
                'lpromissory_note' => (string) ($payload['promise_to_pay'] ?? ''),
                'lpo_no' => (string) ($payload['po_number'] ?? ''),
                'lnote' => (string) ($payload['remarks'] ?? ''),
                'lterms' => $terms,
                'lterm_condition' => $termCondition,
                'lsales_person' => $salesAttribution['name'],
                'lsales_person_id' => $salesAttribution['id'],
                'lsubmitstat' => $status,
                'ltransaction_status' => $transactionStatus,
                'lcancel' => $status === 'Cancelled' ? 1 : 0,
                'linquiry_refno' => (string) ($payload['inquiry_refno'] ?? ''),
                'linquiry_no' => (string) ($payload['inquiry_no'] ?? ''),
                'lurgency' => (string) ($payload['urgency'] ?? ''),
                'lurgency_date' => $this->normalizeNullableDate((string) ($payload['urgency_date'] ?? '')),
            ]);

            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $this->insertItem($pdo, $mainId, $userId, $salesRefno, $salesDate, $item);
            }

            (new AuditTrailWriter($pdo))->write($mainId, $userId, 'Sales Order', 'Create', $salesRefno);
            // Save the discount and its record together with the order.
            $record = $this->getSalesOrder($mainId, $salesRefno);
            if ($record === null) {
                throw new RuntimeException('Failed to create sales order');
            }

            $grandTotal = (float) ($record['summary']['grand_total'] ?? 0);
            if ($inquiryRef !== '') {
                (new VipDocumentDiscountRepository($this->db))->copyTo(
                    $mainId,
                    'sales_inquiry',
                    $inquiryRef,
                    'sales_order',
                    $salesRefno,
                    $contactId,
                    (string) ($record['order']['sales_date'] ?? ''),
                    $grandTotal
                );
            } elseif (array_key_exists('vip_applied', $payload) || array_key_exists('vip_tier', $payload)) {
                (new VipDocumentDiscountRepository($this->db))->upsertFromPayload(
                    $mainId,
                    'sales_order',
                    $salesRefno,
                    $contactId,
                    (string) ($record['order']['sales_date'] ?? ''),
                    $grandTotal,
                    $payload
                );
            }
            $trail->close();
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return $this->getSalesOrder($mainId, $salesRefno) ?? $record;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function updateSalesOrder(int $mainId, string $salesRefno, array $payload): ?array
    {
        $existing = $this->getSalesOrder($mainId, $salesRefno);
        if ($existing === null) {
            return null;
        }

        $order = $existing['order'];
        if (trim((string) ($order['inquiry_refno'] ?? '')) !== '') {
            throw new RuntimeException('Edit this Sales Order from its linked Sales Inquiry');
        }
        if (trim((string) ($order['order_slip_refno'] ?? '')) !== '' || trim((string) ($order['invoice_refno'] ?? '')) !== '') {
            throw new RuntimeException('Unpost the linked Order Slip or Invoice before editing this Sales Order');
        }
        $contactId = (string) ($payload['contact_id'] ?? $order['contact_id'] ?? '');
        $customer = $this->getCustomerSnapshot($mainId, $contactId);
        if ($customer === null) {
            throw new RuntimeException('Customer not found for contact_id');
        }
        $itemsForLimit = is_array($payload['items'] ?? null) ? $payload['items'] : (array) ($existing['items'] ?? []);
        $this->assertInvoiceItemLimit($customer, $itemsForLimit);
        $salesDate = $this->normalizeDate((string) ($payload['sales_date'] ?? (string) ($order['sales_date'] ?? date('Y-m-d'))));
        $status = $this->normalizeSubmitStatus((string) ($payload['status'] ?? (string) ($order['status'] ?? 'Pending')));
        $transactionStatus = $this->normalizeTransactionStatus((string) ($payload['transaction_status'] ?? (string) ($order['transaction_status'] ?? $status)));

        $pdo = $this->db->pdo();
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $trail = (new DiscountTrail($this->db, $mainId, (int) ($payload['user_id'] ?? 0)))->watch('sales_order', (string) $order['sales_refno']);
            $sql = <<<SQL
    UPDATE tbltransaction
    SET
        ldate = :ldate,
        ltime = :ltime,
        lcustomerid = :lcustomerid,
        lcompany = :lcompany,
        lsales_person = :lsales_person,
        lsales_person_id = :lsales_person_id,
        lsales_address = :lsales_address,
        lmy_refno = :lmy_refno,
        lyour_refno = :lyour_refno,
        lshipped = :lshipped,
        lprice_group = :lprice_group,
        lcredit_limit = :lcredit_limit,
        lpromissory_note = :lpromissory_note,
        lpo_no = :lpo_no,
        lnote = :lnote,
        lterms = :lterms,
        lterm_condition = :lterm_condition,
        lsubmitstat = :lsubmitstat,
        ltransaction_status = :ltransaction_status,
        lcancel = :lcancel,
        linquiry_refno = :linquiry_refno,
        linquiry_no = :linquiry_no,
        lurgency = :lurgency,
        lurgency_date = :lurgency_date
    WHERE lmain_id = :lmain_id
      AND (lrefno = :lrefno_by_ref OR lid = CAST(:lrefno_by_id AS UNSIGNED))
    SQL;
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute([
                'ldate' => $salesDate,
                'ltime' => $this->normalizeTime((string) ($payload['sales_time'] ?? (string) ($order['sales_time'] ?? date('H:i:s')))),
                'lcustomerid' => (string) ($payload['contact_id'] ?? $order['contact_id'] ?? ''),
                'lcompany' => (string) ($payload['customer_company'] ?? $order['customer_company'] ?? ''),
                'lsales_person' => (string) ($payload['sales_person'] ?? $order['sales_person'] ?? ''),
                'lsales_person_id' => (string) ($payload['sales_person_id'] ?? $order['sales_person_id'] ?? ''),
                'lsales_address' => (string) ($payload['delivery_address'] ?? $order['delivery_address'] ?? ''),
                'lmy_refno' => (string) ($payload['reference_no'] ?? $order['reference_no'] ?? ''),
                'lyour_refno' => (string) ($payload['customer_reference'] ?? $order['customer_reference'] ?? ''),
                'lshipped' => (string) ($payload['send_by'] ?? $order['send_by'] ?? ''),
                'lprice_group' => (string) ($payload['price_group'] ?? $order['price_group'] ?? ''),
                'lcredit_limit' => isset($payload['credit_limit']) ? (float) $payload['credit_limit'] : (float) ($order['credit_limit'] ?? 0),
                'lpromissory_note' => (string) ($payload['promise_to_pay'] ?? $order['promise_to_pay'] ?? ''),
                'lpo_no' => (string) ($payload['po_number'] ?? $order['po_number'] ?? ''),
                'lnote' => (string) ($payload['remarks'] ?? $order['remarks'] ?? ''),
                'lterms' => (string) ($payload['terms'] ?? $order['terms'] ?? ''),
                'lterm_condition' => (string) ($payload['terms_condition'] ?? $order['terms_condition'] ?? ''),
                'lsubmitstat' => $status,
                'ltransaction_status' => $transactionStatus,
                'lcancel' => $status === 'Cancelled' ? 1 : 0,
                'linquiry_refno' => (string) ($payload['inquiry_refno'] ?? $order['inquiry_refno'] ?? ''),
                'linquiry_no' => (string) ($payload['inquiry_no'] ?? $order['inquiry_no'] ?? ''),
                'lurgency' => (string) ($payload['urgency'] ?? $order['urgency'] ?? ''),
                'lurgency_date' => $this->normalizeNullableDate((string) ($payload['urgency_date'] ?? $order['urgency_date'] ?? '')),
                'lmain_id' => (string) $mainId,
                'lrefno_by_ref' => $salesRefno,
                'lrefno_by_id' => $salesRefno,
            ]);

            if (is_array($payload['items'] ?? null)) {
                $deleteStmt = $this->db->pdo()->prepare('DELETE FROM tbltransaction_item WHERE lrefno = :lrefno');
                $deleteStmt->execute(['lrefno' => $order['sales_refno']]);

                $items = $payload['items'];
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $itemUserId = isset($payload['user_id'])
                        ? (int) $payload['user_id']
                        : (int) ($order['user_id'] ?? 0);
                    if ($itemUserId <= 0) {
                        $itemUserId = 1;
                    }
                    $this->insertItem($this->db->pdo(), $mainId, $itemUserId, $salesRefno, $salesDate, $item);
                }
            }

            $auditUserId = isset($payload['user_id']) ? (int) $payload['user_id'] : 0;
            (new AuditTrailWriter($this->db->pdo()))->write($mainId, $auditUserId, 'Sales Order', 'Update', $salesRefno);

            $trail->close();
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $this->getSalesOrder($mainId, $salesRefno);
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function cancelSalesOrder(int $mainId, string $salesRefno, string $reason = ''): bool
    {
        $pdo = $this->db->pdo();
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $trail = (new DiscountTrail($this->db, $mainId, 0))->watch('sales_order', $salesRefno);
            $stmt = $this->db->pdo()->prepare(
                'UPDATE tbltransaction
                 SET lcancel = 1, lsubmitstat = "Cancelled", ltransaction_status = "Cancelled", lcancel_reason = :reason
                 WHERE lmain_id = :lmain_id
                   AND lrefno = :lrefno'
            );
            $stmt->execute([
                'reason' => trim($reason),
                'lmain_id' => (string) $mainId,
                'lrefno' => $salesRefno,
            ]);

            if ($stmt->rowCount() <= 0) {
                if ($ownsTransaction) {
                    $pdo->commit();
                }
                return false;
            }

            $this->syncInquiryOnSalesCancel($mainId, $salesRefno);
            $trail->close($reason);
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return true;
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function addItem(int $mainId, int $userId, string $salesRefno, array $payload): array
    {
        $so = $this->getSalesOrder($mainId, $salesRefno);
        if ($so === null) {
            throw new RuntimeException('Sales order not found');
        }
        $this->assertDirectSalesOrderItemEditingAllowed($so);

        $customer = $this->getCustomerSnapshot($mainId, (string) ($so['order']['contact_id'] ?? ''));
        if ($customer !== null) {
            $this->assertInvoiceItemLimit($customer, [...(array) ($so['items'] ?? []), $payload]);
        }

        $pdo = $this->db->pdo();
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $trail = (new DiscountTrail($this->db, $mainId, $userId))->watch('sales_order', $salesRefno);
            $salesDate = (string) ($so['order']['sales_date'] ?? date('Y-m-d'));
            $this->insertItem($this->db->pdo(), $mainId, $userId, $salesRefno, $salesDate, $payload);
            $itemId = (int) $this->db->pdo()->lastInsertId();

            $item = $this->getItemById($mainId, $itemId);
            if ($item === null) {
                throw new RuntimeException('Unable to load created sales order item');
            }

            $trail->close();
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $item;
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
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
        $existing = $this->getItemById($mainId, $itemId);
        if ($existing === null) {
            return null;
        }
        $salesOrder = $this->getSalesOrder($mainId, (string) ($existing['sales_refno'] ?? ''));
        if ($salesOrder === null) {
            return null;
        }
        $this->assertDirectSalesOrderItemEditingAllowed($salesOrder);

        $fields = [];
        $params = ['item_id' => $itemId];

        if (array_key_exists('qty', $payload)) {
            $fields[] = 'lqty = :lqty';
            $params['lqty'] = max(0, (int) $payload['qty']);
        }
        if (array_key_exists('unit_price', $payload)) {
            $fields[] = 'lprice = :lprice';
            $params['lprice'] = (float) $payload['unit_price'];
        }
        if (array_key_exists('description', $payload)) {
            $fields[] = 'ldesc = :ldesc';
            $params['ldesc'] = (string) $payload['description'];
        }
        if (array_key_exists('remark', $payload)) {
            $fields[] = 'lremark = :lremark';
            $params['lremark'] = (string) $payload['remark'];
        }
        if (array_key_exists('location', $payload)) {
            $fields[] = 'llocation = :llocation';
            $params['llocation'] = (string) $payload['location'];
        }
        if (array_key_exists('item_code', $payload)) {
            $fields[] = 'litemcode = :litemcode';
            $params['litemcode'] = (string) $payload['item_code'];
        }
        if (array_key_exists('part_no', $payload)) {
            $fields[] = 'lpartno = :lpartno';
            $params['lpartno'] = (string) $payload['part_no'];
        }

        if ($fields === []) {
            return $existing;
        }

        $pdo = $this->db->pdo();
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $trail = (new DiscountTrail($this->db, $mainId, (int) ($payload['user_id'] ?? 0)))->watch('sales_order', (string) ($existing['sales_refno'] ?? ''));
            $sql = 'UPDATE tbltransaction_item SET ' . implode(', ', $fields) . ' WHERE lid = :item_id';
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute($params);

            $trail->close();
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $this->getItemById($mainId, $itemId);
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function deleteItem(int $mainId, int $itemId): bool
    {
        $existing = $this->getItemById($mainId, $itemId);
        if ($existing === null) {
            return false;
        }
        $salesOrder = $this->getSalesOrder($mainId, (string) ($existing['sales_refno'] ?? ''));
        if ($salesOrder === null) {
            return false;
        }
        $this->assertDirectSalesOrderItemEditingAllowed($salesOrder);

        $pdo = $this->db->pdo();
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            $trail = (new DiscountTrail($this->db, $mainId, 0))->watch('sales_order', (string) ($existing['sales_refno'] ?? ''));
            $stmt = $this->db->pdo()->prepare('DELETE FROM tbltransaction_item WHERE lid = :item_id');
            $stmt->execute(['item_id' => $itemId]);
            $trail->close();
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $stmt->rowCount() > 0;
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function applyAction(int $mainId, string $salesRefno, string $action, array $payload = []): ?array
    {
        if (!in_array(strtolower(trim($action)), ['submit', 'submitsales', 'approve', 'approvesales', 'unpost', 'cancel', 'cancel_so', 'cancelled', 'canceled'], true)) {
            return $this->applyActionLocked($mainId, $salesRefno, $action, $payload);
        }

        $pdo = $this->db->pdo();
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            if (!SalesDocumentGuard::lockOrder($pdo, $mainId, $salesRefno)) {
                if ($ownsTransaction) $pdo->commit();
                return null;
            }
            $trail = (new DiscountTrail($this->db, $mainId, (int) ($payload['user_id'] ?? 0)))->watch('sales_order', $salesRefno);
            $result = $this->applyActionLocked($mainId, $salesRefno, $action, $payload);
            $trail->close((string) ($payload['reason'] ?? ''));
            if ($result !== null) {
                $result['order']['discount_remarks'] = DiscountTrail::remarksOf($this->db, $mainId, 'sales_order', $salesRefno);
            }
            if ($ownsTransaction) $pdo->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    private function applyActionLocked(int $mainId, string $salesRefno, string $action, array $payload): ?array
    {
        $viewerUserId = max(0, (int) ($payload['user_id'] ?? 0));
        $existing = $this->getSalesOrder($mainId, $salesRefno, $viewerUserId);
        if ($existing === null) {
            return null;
        }

        $normalizedAction = strtolower(trim($action));
        $set = [];
        $params = [
            'main_id' => (string) $mainId,
            'refno' => $salesRefno,
        ];

        if ($normalizedAction === 'submit' || $normalizedAction === 'submitsales') {
            $set[] = "lsubmitstat = 'Submitted'";
            $set[] = 'lcancel = 0';
        } elseif ($normalizedAction === 'approve' || $normalizedAction === 'approvesales') {
            $set[] = "lsubmitstat = 'Approved'";
            $set[] = 'lcancel = 0';
        } elseif ($normalizedAction === 'unpost') {
            $lastLinkedDocumentNo = trim((string) ($payload['last_document_no'] ?? ''));
            $lastLinkedDocumentType = trim((string) ($payload['last_document_type'] ?? ''));
            if ($lastLinkedDocumentNo === '') {
                $lastLinkedDocumentNo = trim((string) ($existing['order']['order_slip_no'] ?? ''));
                if ($lastLinkedDocumentNo !== '') {
                    $lastLinkedDocumentType = 'Order Slip';
                }
            }
            if ($lastLinkedDocumentNo === '') {
                $lastLinkedDocumentNo = trim((string) ($existing['order']['invoice_no'] ?? ''));
                if ($lastLinkedDocumentNo !== '') {
                    $lastLinkedDocumentType = 'Invoice';
                }
            }
            $lastLinkedDocumentType = $lastLinkedDocumentType !== ''
                ? $lastLinkedDocumentType
                : SalesDocumentNumberReuse::inferLegacyType($lastLinkedDocumentNo);

            $order = $existing['order'];
            $invoiceRef = trim((string) ($order['invoice_refno'] ?? ''));
            if ($invoiceRef !== '') {
                $invoice = (new InvoiceRepository($this->db))->getInvoice($mainId, $invoiceRef)['invoice'] ?? [];
                $customerId = (string) $order['contact_id'];
                if ((int) ($invoice['vip_applied'] ?? 0) === 1
                    && ($invoice['contact_id'] ?? '') === $customerId
                    && ($invoice['order_id'] ?? '') === $salesRefno) {
                    // Unposting deletes the invoice. Keep its applied benefit
                    // on the same sale so the replacement can inherit it.
                    (new VipDocumentDiscountRepository($this->db))->copyTo(
                        $mainId,
                        'invoice',
                        $invoiceRef,
                        'sales_order',
                        $salesRefno,
                        $customerId,
                        (string) $order['sales_date'],
                        (float) $existing['summary']['grand_total']
                    );
                }
            }
            $this->cleanupLinkedDocumentsForSalesOrder($salesRefno);
            $set[] = "lsubmitstat = 'Pending'";
            $set[] = "ltransaction_status = 'Pending'";
            $set[] = 'lcancel = 0';
            $set[] = 'invoice_refno = NULL';
            $set[] = 'invoice_no = NULL';
            $set[] = 'ldr_refno = NULL';
            $set[] = 'ldr_no = NULL';
            $set[] = 'llast_refno = :last_refno';
            $params['last_refno'] = $lastLinkedDocumentNo !== ''
                ? SalesDocumentNumberReuse::remember($lastLinkedDocumentNo, $lastLinkedDocumentType)
                : null;
            $this->syncInquiryOnSalesUnpost($mainId, $salesRefno);
        } elseif ($normalizedAction === 'cancel' || $normalizedAction === 'cancel_so' || $normalizedAction === 'cancelled' || $normalizedAction === 'canceled') {
            $this->cleanupLinkedDocumentsForSalesOrder($salesRefno);
            $set[] = "lsubmitstat = 'Cancelled'";
            $set[] = "ltransaction_status = 'Cancelled'";
            $set[] = 'lcancel = 1';
            $set[] = 'lcancel_reason = :cancel_reason';
            $set[] = 'invoice_refno = NULL';
            $set[] = 'invoice_no = NULL';
            $set[] = 'ldr_refno = NULL';
            $set[] = 'ldr_no = NULL';
            $params['cancel_reason'] = trim((string) ($payload['reason'] ?? ''));
            $this->syncInquiryOnSalesCancel($mainId, $salesRefno);
        } else {
            throw new RuntimeException('Unsupported action: ' . $action);
        }

        if ($set !== []) {
            $sql = 'UPDATE tbltransaction SET ' . implode(', ', $set) . ' WHERE lmain_id = :main_id AND lrefno = :refno';
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute($params);
        }

        $result = $this->getSalesOrder($mainId, $salesRefno, $viewerUserId);

        if ($normalizedAction === 'approve' || $normalizedAction === 'approvesales') {
            try {
                $submitterUserId = trim((string) ($existing['order']['created_by_id'] ?? ''));
                $salesNo = trim((string) ($existing['order']['sales_no'] ?? ''));
                $targetUserIds = ($submitterUserId !== '' && $submitterUserId !== '0') ? [$submitterUserId] : [];
                $notifications = new NotificationsRepository($this->db);
                $notifications->dispatchWorkflow([
                    'targetUserIds' => $targetUserIds,
                    'title' => 'Sales Order Approved',
                    'message' => $salesNo !== '' ? sprintf('Sales Order %s has been approved.', $salesNo) : 'Sales Order has been approved.',
                    'type' => 'success',
                    'category' => 'notification',
                    'main_id' => (string) $mainId,
                    'metadata' => [
                        'entity_type' => 'sales_order',
                        'entity_id' => $salesRefno,
                        'action' => 'approved',
                        'status' => 'Approved',
                        'action_url' => 'sales-transaction-sales-order',
                        'refno' => 'sales_order:' . $salesRefno . ':approved',
                        'idempotency_key' => 'sales_order:' . $salesRefno . ':approved',
                        'category' => 'notification',
                        'actor_id' => (string) $viewerUserId,
                        'actor_role' => 'Owner',
                    ],
                ]);
            } catch (\Throwable $e) {
                error_log('SO approval notification failed: ' . $e->getMessage());
            }
        }

        return $result;
    }

    private function cleanupLinkedDocumentsForSalesOrder(string $salesRefno): void
    {
        $pdo = $this->db->pdo();

        $invoiceRefStmt = $pdo->prepare('SELECT lrefno FROM tblinvoice_list WHERE lsales_refno = :sales_refno');
        $invoiceRefStmt->execute(['sales_refno' => $salesRefno]);
        $invoiceRefnos = $invoiceRefStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        foreach ($invoiceRefnos as $invoiceRefno) {
            $invoiceRef = trim((string) $invoiceRefno);
            if ($invoiceRef === '') {
                continue;
            }
            $pdo->prepare('DELETE FROM tblinvoice_itemrec WHERE linvoice_refno = :refno')->execute(['refno' => $invoiceRef]);
            $pdo->prepare('DELETE FROM tblledger WHERE lrefno = :refno')->execute(['refno' => $invoiceRef]);
            $pdo->prepare('DELETE FROM tblinventory_logs WHERE lrefno = :refno')->execute(['refno' => $invoiceRef]);
            $pdo->prepare('DELETE FROM tblinvoice_list WHERE lrefno = :refno')->execute(['refno' => $invoiceRef]);
        }

        $orderSlipRefStmt = $pdo->prepare('SELECT lrefno FROM tbldelivery_receipt WHERE lsales_refno = :sales_refno');
        $orderSlipRefStmt->execute(['sales_refno' => $salesRefno]);
        $orderSlipRefnos = $orderSlipRefStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        foreach ($orderSlipRefnos as $orderSlipRefno) {
            $orderSlipRef = trim((string) $orderSlipRefno);
            if ($orderSlipRef === '') {
                continue;
            }
            $pdo->prepare('DELETE FROM tbldelivery_receipt_items WHERE lor_refno = :refno')->execute(['refno' => $orderSlipRef]);
            $pdo->prepare('DELETE FROM tblledger WHERE lrefno = :refno')->execute(['refno' => $orderSlipRef]);
            $pdo->prepare('DELETE FROM tblinventory_logs WHERE lrefno = :refno')->execute(['refno' => $orderSlipRef]);
            $pdo->prepare('DELETE FROM tbldelivery_receipt WHERE lrefno = :refno')->execute(['refno' => $orderSlipRef]);
        }
    }

    /**
     * Convert a sales order to either an order slip or invoice.
     * Mirrors old-system import flow by:
     * - reusing existing linked documents when present
     * - creating target document from SO header/items when absent
     * - updating SO linkage fields and posted status
     *
     * @return array<string, mixed>
     */
    public function convertToDocument(
        int $mainId,
        int $userId,
        string $salesRefno,
        string $documentType,
        array $payload = []
    ): array {
        $pdo = $this->db->pdo();
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            if (!SalesDocumentGuard::lockOrder($pdo, $mainId, $salesRefno)) {
                throw new RuntimeException('Sales order not found');
            }
            $result = $this->convertToDocumentLocked($mainId, $userId, $salesRefno, $documentType, $payload);
            if ($ownsTransaction) $pdo->commit();
            return $result;
        } catch (\Throwable $error) {
            if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
    }

    private function convertToDocumentLocked(
        int $mainId,
        int $userId,
        string $salesRefno,
        string $documentType,
        array $payload
    ): array {
        $sales = $this->getSalesOrder($mainId, $salesRefno);
        if ($sales === null) {
            throw new RuntimeException('Sales order not found');
        }

        $order = $sales['order'] ?? [];
        $lastDocumentStmt = $this->db->pdo()->prepare(
            'SELECT COALESCE(llast_refno, "")
             FROM tbltransaction
             WHERE lmain_id = :main_id AND lrefno = :sales_refno
             LIMIT 1'
        );
        $lastDocumentStmt->execute([
            'main_id' => (string) $mainId,
            'sales_refno' => $salesRefno,
        ]);
        $order['last_document_no'] = trim((string) ($lastDocumentStmt->fetchColumn() ?: ''));
        $items = is_array($sales['items'] ?? null) ? $sales['items'] : [];
        $status = strtolower(trim((string) ($order['status'] ?? '')));
        if (!in_array($status, ['pending', 'submitted', 'approved', 'posted'], true)) {
            throw new RuntimeException('Sales order is not available for conversion');
        }
        if ((int) ($order['is_cancelled'] ?? 0) > 0) {
            throw new RuntimeException('Cancelled sales orders cannot be converted');
        }

        $normalizedType = strtolower(trim($documentType));
        if (in_array($normalizedType, ['orderslip', 'order-slip', 'order_slip', 'converttoor'], true)) {
            if (trim((string) ($order['order_slip_refno'] ?? '')) === '') {
                SalesDocumentGuard::assertCanActivate($this->db->pdo(), $mainId, $salesRefno);
            }
            return $this->convertToOrderSlip($mainId, $userId, $salesRefno, $order, $items);
        }
        if (in_array($normalizedType, ['invoice', 'converttoinclusive', 'converttoexclusive'], true)) {
            if (trim((string) ($order['invoice_refno'] ?? '')) === '') {
                SalesDocumentGuard::assertCanActivate($this->db->pdo(), $mainId, $salesRefno);
            }
            return $this->convertToInvoice($mainId, $userId, $salesRefno, $order, $items, $payload);
        }

        throw new RuntimeException('Unsupported documentType: ' . $documentType);
    }

    /**
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function convertToOrderSlip(
        int $mainId,
        int $userId,
        string $salesRefno,
        array $order,
        array $items
    ): array {
        $orderSlipRepo = new OrderSlipRepository($this->db);
        $existingRef = trim((string) ($order['order_slip_refno'] ?? ''));
        if ($existingRef !== '') {
            $existing = $orderSlipRepo->getOrderSlip($mainId, $existingRef);
            if ($existing !== null) {
                return [
                    'type' => 'orderslip',
                    'created' => false,
                    'document' => $existing,
                ];
            }
        }

        $createPayload = [
            'main_id' => $mainId,
            'user_id' => $userId,
            'order_id' => $salesRefno,
            'sales_no' => (string) ($order['sales_no'] ?? ''),
            'contact_id' => (string) ($order['contact_id'] ?? ''),
            'sales_date' => (string) ($order['sales_date'] ?? date('Y-m-d')),
            'sales_person' => (string) ($order['sales_person'] ?? ''),
            'sales_person_id' => (string) ($order['sales_person_id'] ?? ''),
            'delivery_address' => (string) ($order['delivery_address'] ?? ''),
            'reference_no' => (string) ($order['reference_no'] ?? ''),
            'customer_reference' => (string) ($order['customer_reference'] ?? ''),
            'send_by' => (string) ($order['send_by'] ?? ''),
            'price_group' => (string) ($order['price_group'] ?? ''),
            'credit_limit' => (float) ($order['credit_limit'] ?? 0),
            'terms' => (string) ($order['terms'] ?? ''),
            'promise_to_pay' => (string) ($order['promise_to_pay'] ?? ''),
            'po_number' => (string) ($order['po_number'] ?? ''),
            'remarks' => (string) ($order['remarks'] ?? ''),
            'status' => 'Posted',
            'slip_no' => SalesDocumentNumberReuse::forTarget(
                (string) ($order['last_document_no'] ?? ''),
                'Order Slip'
            ),
            'items' => array_map(
                static fn(array $item): array => [
                    'item_id' => (string) ($item['item_refno'] ?? $item['item_id'] ?? ''),
                    'part_no' => (string) ($item['part_no'] ?? ''),
                    'brand' => (string) ($item['brand'] ?? ''),
                    'item_code' => (string) ($item['item_code'] ?? ''),
                    'description' => (string) ($item['description'] ?? ''),
                    'location' => (string) ($item['location'] ?? ''),
                    'qty' => (int) ($item['qty'] ?? 0),
                    'unit_price' => (float) ($item['unit_price'] ?? 0),
                    'remark' => (string) ($item['remark'] ?? 'OnStock'),
                ],
                $items
            ),
        ];

        $created = $orderSlipRepo->createOrderSlip($mainId, $userId, $createPayload);
        $doc = $created['order_slip'] ?? [];
        $docRef = (string) ($doc['order_slip_refno'] ?? '');
        $docNo = (string) ($doc['slip_no'] ?? '');
        $grandTotal = (float) (($created['summary']['grand_total'] ?? 0));
        (new VipDocumentDiscountRepository($this->db))->copyTo(
            $mainId,
            'sales_order',
            $salesRefno,
            'order_slip',
            $docRef,
            (string) ($order['contact_id'] ?? ''),
            (string) ($order['sales_date'] ?? ''),
            $grandTotal
        );
        $this->insertDocumentLedgerDebit(
            $mainId,
            $userId,
            $order,
            $items,
            $docRef,
            $docNo,
            'Order Slip'
        );

        $update = $this->db->pdo()->prepare(
            'UPDATE tbltransaction
             SET ldr_refno = :doc_ref,
                 ldr_no = :doc_no,
                 llast_refno = NULL,
                 lsubmitstat = "Posted",
                 ltransaction_status = "Posted",
                 limported = 1
             WHERE lmain_id = :main_id
               AND lrefno = :sales_refno'
        );
        $update->execute([
            'doc_ref' => $docRef,
            'doc_no' => $docNo,
            'main_id' => (string) $mainId,
            'sales_refno' => $salesRefno,
        ]);

        return [
            'type' => 'orderslip',
            'created' => true,
            'document' => $created,
        ];
    }

    /**
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function convertToInvoice(
        int $mainId,
        int $userId,
        string $salesRefno,
        array $order,
        array $items,
        array $payload = []
    ): array {
        $invoiceRepo = new InvoiceRepository($this->db);
        $existingRef = trim((string) ($order['invoice_refno'] ?? ''));
        if ($existingRef !== '') {
            $existing = $invoiceRepo->getInvoice($mainId, $existingRef);
            if ($existing !== null) {
                return [
                    'type' => 'invoice',
                    'created' => false,
                    'document' => $existing,
                ];
            }
        }

        $createPayload = [
            'main_id' => $mainId,
            'user_id' => $userId,
            'order_id' => $salesRefno,
            'sales_no' => (string) ($order['sales_no'] ?? ''),
            'contact_id' => (string) ($order['contact_id'] ?? ''),
            'sales_date' => (string) ($order['sales_date'] ?? date('Y-m-d')),
            'sales_person' => (string) ($order['sales_person'] ?? ''),
            'sales_person_id' => (string) ($order['sales_person_id'] ?? ''),
            'delivery_address' => (string) ($order['delivery_address'] ?? ''),
            'reference_no' => (string) ($order['reference_no'] ?? ''),
            'customer_reference' => (string) ($order['customer_reference'] ?? ''),
            'send_by' => (string) ($order['send_by'] ?? ''),
            'price_group' => (string) ($order['price_group'] ?? ''),
            'credit_limit' => (float) ($order['credit_limit'] ?? 0),
            'terms' => (string) ($order['terms'] ?? ''),
            'promise_to_pay' => (string) ($order['promise_to_pay'] ?? ''),
            'po_number' => (string) ($order['po_number'] ?? ''),
            'remarks' => (string) ($order['remarks'] ?? ''),
            'status' => 'Posted',
            'invoice_no' => SalesDocumentNumberReuse::forTarget(
                (string) ($order['last_document_no'] ?? ''),
                'Invoice'
            ),
            'tax_type' => (string) ($payload['tax_type'] ?? ''),
            'items' => array_map(
                static fn(array $item): array => [
                    'item_id' => (string) ($item['item_refno'] ?? $item['item_id'] ?? ''),
                    'part_no' => (string) ($item['part_no'] ?? ''),
                    'brand' => (string) ($item['brand'] ?? ''),
                    'item_code' => (string) ($item['item_code'] ?? ''),
                    'description' => (string) ($item['description'] ?? ''),
                    'location' => (string) ($item['location'] ?? ''),
                    'qty' => (int) ($item['qty'] ?? 0),
                    'unit_price' => (float) ($item['unit_price'] ?? 0),
                    'remark' => (string) ($item['remark'] ?? 'OnStock'),
                ],
                $items
            ),
        ];

        $created = $invoiceRepo->createInvoice($mainId, $userId, $createPayload);
        $doc = $created['invoice'] ?? [];
        $docRef = (string) ($doc['invoice_refno'] ?? '');
        $docNo = (string) ($doc['invoice_no'] ?? '');
        $this->insertDocumentLedgerDebit(
            $mainId,
            $userId,
            $order,
            $items,
            $docRef,
            $docNo,
            'Invoice',
            (string) ($payload['tax_type'] ?? '')
        );

        $update = $this->db->pdo()->prepare(
            'UPDATE tbltransaction
             SET invoice_refno = :doc_ref,
                 invoice_no = :doc_no,
                 llast_refno = NULL,
                 lsubmitstat = "Posted",
                 ltransaction_status = "Posted",
                 limported = 1
             WHERE lmain_id = :main_id
               AND lrefno = :sales_refno'
        );
        $update->execute([
            'doc_ref' => $docRef,
            'doc_no' => $docNo,
            'main_id' => (string) $mainId,
            'sales_refno' => $salesRefno,
        ]);

        return [
            'type' => 'invoice',
            'created' => true,
            'document' => $created,
        ];
    }

    private function syncInquiryOnSalesCancel(int $mainId, string $salesRefno): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT linquiry_refno FROM tbltransaction WHERE lrefno = :refno LIMIT 1');
        $stmt->execute(['refno' => $salesRefno]);
        $inquiryRefno = (string) ($stmt->fetchColumn() ?: '');
        if ($inquiryRefno === '') {
            return;
        }

        $update = $this->db->pdo()->prepare(
            'UPDATE tblinquiry
             SET IsCancel = 1, lsubmitstat = "Cancelled"
             WHERE lrefno = :refno'
        );
        $update->execute(['refno' => $inquiryRefno]);

        (new SalesInquiryRepository($this->db))->syncInquiryInventoryLogs($this->db->pdo(), $mainId, $inquiryRefno);
    }

    private function syncInquiryOnSalesUnpost(int $mainId, string $salesRefno): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT linquiry_refno FROM tbltransaction WHERE lrefno = :refno LIMIT 1');
        $stmt->execute(['refno' => $salesRefno]);
        $inquiryRefno = (string) ($stmt->fetchColumn() ?: '');
        if ($inquiryRefno === '') {
            return;
        }

        $update = $this->db->pdo()->prepare(
            'UPDATE tblinquiry
             SET IsCancel = 0, lsubmitstat = "Submitted"
             WHERE lrefno = :refno'
        );
        $update->execute(['refno' => $inquiryRefno]);

        (new SalesInquiryRepository($this->db))->syncInquiryInventoryLogs($this->db->pdo(), $mainId, $inquiryRefno);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getCustomerSnapshot(int $mainId, string $contactId): ?array
    {
        $sql = <<<SQL
SELECT
    p.lsessionid,
    p.lfname,
    p.llname,
    p.lcompany,
    p.ldelivery_address,
    p.lprice_group,
    p.lcredit,
    p.lterms,
    p.lsales_person,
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
            throw new RuntimeException('Invoice-sale customers are limited to 16 entries per Sales Order.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getLatestTerms(string $contactId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT lclass_code, lname
             FROM tblpatient_terms
             WHERE lpatient = :contact_id
             ORDER BY lsince DESC, lid DESC
             LIMIT 1'
        );
        $stmt->execute(['contact_id' => $contactId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? [] : $row;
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

        $prefix = $this->detectSalesNumberPrefix($pdo);
        return $prefix . $next;
    }

    private function detectSalesNumberPrefix(PDO $pdo): string
    {
        $stmt = $pdo->query(
            "SELECT lsaleno
             FROM tbltransaction
             WHERE COALESCE(lsaleno, '') <> ''
             ORDER BY lid DESC
             LIMIT 1"
        );
        $latest = (string) ($stmt->fetchColumn() ?: '');
        if ($latest !== '' && preg_match('/^([A-Za-z\\-]+)\\d+$/', $latest, $matches) === 1) {
            return (string) ($matches[1] ?? 'NSO-');
        }
        return 'NSO-';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listItems(string $salesRefno): array
    {
        $sql = <<<SQL
SELECT
    soi.lid AS id,
    COALESCE(soi.lrefno, '') AS sales_refno,
    COALESCE(soi.litemid, '') AS item_id,
    COALESCE(soi.linv_refno, '') AS item_refno,
    COALESCE(soi.lpartno, '') AS part_no,
    COALESCE(soi.litemcode, '') AS item_code,
    COALESCE(soi.ldesc, '') AS description,
    COALESCE(soi.llocation, '') AS location,
    COALESCE(soi.lqty, 0) AS qty,
    COALESCE(soi.lprice, 0) AS unit_price,
    COALESCE(soi.lqty, 0) * COALESCE(soi.lprice, 0) AS amount,
    COALESCE(soi.lremark, '') AS remark,
    COALESCE(soi.lbrand, '') AS brand,
    COALESCE(soi.lcancel, 0) AS is_cancelled
FROM tbltransaction_item soi
WHERE soi.lrefno = :sales_refno
  AND COALESCE(soi.lcancel, 0) = 0
ORDER BY soi.lid ASC
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue('sales_refno', $salesRefno, PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Linked Sales Orders mirror their Sales Inquiry; accepting edits here would
     * make the two records diverge. This matches the legacy Edit → Inquiry flow.
     *
     * @param array<string, mixed> $salesOrder
     */
    private function assertDirectSalesOrderItemEditingAllowed(array $salesOrder): void
    {
        $order = is_array($salesOrder['order'] ?? null) ? $salesOrder['order'] : [];
        if (trim((string) ($order['inquiry_refno'] ?? '')) !== '') {
            throw new RuntimeException('Edit this Sales Order from its linked Sales Inquiry');
        }
        if (trim((string) ($order['order_slip_refno'] ?? '')) !== '' || trim((string) ($order['invoice_refno'] ?? '')) !== '') {
            throw new RuntimeException('Unpost the linked Order Slip or Invoice before editing this Sales Order');
        }
    }

    private function getItemById(int $mainId, int $itemId): ?array
    {
        $sql = <<<SQL
SELECT
    soi.lid AS id,
    COALESCE(soi.lrefno, '') AS sales_refno,
    COALESCE(soi.litemid, '') AS item_id,
    COALESCE(soi.linv_refno, '') AS item_refno,
    COALESCE(soi.lpartno, '') AS part_no,
    COALESCE(soi.litemcode, '') AS item_code,
    COALESCE(soi.ldesc, '') AS description,
    COALESCE(soi.llocation, '') AS location,
    COALESCE(soi.lqty, 0) AS qty,
    COALESCE(soi.lprice, 0) AS unit_price,
    COALESCE(soi.lqty, 0) * COALESCE(soi.lprice, 0) AS amount,
    COALESCE(soi.lremark, '') AS remark,
    COALESCE(soi.lbrand, '') AS brand,
    COALESCE(soi.lcancel, 0) AS is_cancelled
FROM tbltransaction_item soi
INNER JOIN tbltransaction so
    ON so.lrefno = soi.lrefno
WHERE so.lmain_id = :main_id
  AND soi.lid = :item_id
LIMIT 1
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'main_id' => (string) $mainId,
            'item_id' => $itemId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function insertItem(PDO $pdo, int $mainId, int $userId, string $salesRefno, string $salesDate, array $item): void
    {
        $resolved = $this->resolveInventoryItem($mainId, $item);
        $qty = max(0, (int) ($item['qty'] ?? 0));
        if ($qty <= 0) {
            throw new RuntimeException('qty must be greater than 0');
        }
        $unitPrice = isset($item['unit_price'])
            ? (float) $item['unit_price']
            : (float) ($resolved['price'] ?? 0);

        $stmt = $pdo->prepare(
            'INSERT INTO tbltransaction_item
            (lrefno, ltype, litemid, lname, ldesc, lprice, lqty, luser, linv_refno, litem_refno, litemcode, lpartno, lbrand, llocation, lremark, ltransaction_date, lcancel)
            VALUES
            (:lrefno, :ltype, :litemid, :lname, :ldesc, :lprice, :lqty, :luser, :linv_refno, :litem_refno, :litemcode, :lpartno, :lbrand, :llocation, :lremark, :ltransaction_date, 0)'
        );
        $stmt->execute([
            'lrefno' => $salesRefno,
            'ltype' => (string) ($item['type'] ?? 'Sales Order'),
            'litemid' => (string) ($resolved['id'] ?? ''),
            'lname' => (string) ($resolved['description'] ?? ''),
            'ldesc' => (string) ($item['description'] ?? $resolved['description'] ?? ''),
            'lprice' => $unitPrice,
            'lqty' => $qty,
            'luser' => (string) $userId,
            'linv_refno' => (string) ($resolved['session'] ?? ''),
            'litem_refno' => (string) ($resolved['session'] ?? ''),
            'litemcode' => (string) ($item['item_code'] ?? $resolved['item_code'] ?? ''),
            'lpartno' => (string) ($item['part_no'] ?? $resolved['part_no'] ?? ''),
            'lbrand' => (string) ($item['brand'] ?? $resolved['brand'] ?? ''),
            'llocation' => (string) ($item['location'] ?? $resolved['location'] ?? ''),
            'lremark' => (string) ($item['remark'] ?? 'OnStock'),
            'ltransaction_date' => $salesDate,
        ]);
    }

    /**
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $items
     */
    private function insertDocumentStockLogs(
        string $salesRefno,
        array $order,
        array $items,
        string $documentRefno,
        string $documentNo,
        string $transactionType
    ): void {
        $documentRefno = trim($documentRefno);
        if ($documentRefno === '' || $items === []) {
            return;
        }

        $pdo = $this->db->pdo();
        $check = $pdo->prepare(
            'SELECT COUNT(*) FROM tblinventory_logs
             WHERE lrefno = :refno
               AND ltransaction_type = :transaction_type'
        );
        $check->execute([
            'refno' => $documentRefno,
            'transaction_type' => $transactionType,
        ]);
        if ((int) ($check->fetchColumn() ?: 0) > 0) {
            return;
        }

        $salesDate = trim((string) ($order['sales_date'] ?? ''));
        $salesTime = trim((string) ($order['sales_time'] ?? ''));
        if ($salesDate === '') {
            $salesDate = date('Y-m-d');
        }
        if ($salesTime === '') {
            $salesTime = date('H:i:s');
        }

        $processPrefix = $transactionType === 'Order Slip' ? 'DR ' : 'INV ';
        $insert = $pdo->prepare(
            'INSERT INTO tblinventory_logs
            (linvent_id, lin, lout, ltotal, ldateadded, lprocess_by, lstatus_logs, lnote, linventory_id, lprice, lrefno, lcustomer_id, llocation, lwarehouse, ltransaction_type)
            VALUES
            (:linvent_id, :lin, :lout, :ltotal, :ldateadded, :lprocess_by, :lstatus_logs, :lnote, :linventory_id, :lprice, :lrefno, :lcustomer_id, :llocation, :lwarehouse, :ltransaction_type)'
        );

        foreach ($items as $item) {
            $qty = max(0, (int) ($item['qty'] ?? 0));
            if ($qty <= 0) {
                continue;
            }
            $insert->execute([
                'linvent_id' => (string) ($item['item_refno'] ?? ''),
                'lin' => 0,
                'lout' => $qty,
                'ltotal' => $qty,
                'ldateadded' => $salesDate . ' ' . $salesTime,
                'lprocess_by' => $processPrefix . $documentNo,
                'lstatus_logs' => '-',
                'lnote' => (string) ($order['customer_company'] ?? ''),
                'linventory_id' => (string) ($item['item_id'] ?? ''),
                'lprice' => (float) ($item['unit_price'] ?? 0),
                'lrefno' => $documentRefno,
                'lcustomer_id' => (string) ($order['contact_id'] ?? ''),
                'llocation' => (string) ($item['location'] ?? ''),
                'lwarehouse' => 'WH1',
                'ltransaction_type' => $transactionType,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $items
     */
    private function insertDocumentLedgerDebit(
        int $mainId,
        int $userId,
        array $order,
        array $items,
        string $documentRefno,
        string $documentNo,
        string $referenceName,
        string $taxType = ''
    ): void {
        $documentRefno = trim($documentRefno);
        $customerId = trim((string) ($order['contact_id'] ?? ''));
        if ($documentRefno === '' || $customerId === '') {
            return;
        }

        $pdo = $this->db->pdo();
        $exists = $pdo->prepare(
            'SELECT lid FROM tblledger WHERE lrefno = :refno AND lcustomerid = :customer_id LIMIT 1'
        );
        $exists->execute([
            'refno' => $documentRefno,
            'customer_id' => $customerId,
        ]);
        if ($exists->fetch(PDO::FETCH_ASSOC) !== false) {
            return;
        }

        $amount = $this->calculateLedgerDebitAmount($items, $referenceName, $taxType);
        $vipDocumentType = match ($referenceName) {
            'Invoice' => 'invoice',
            'Order Slip' => 'order_slip',
            default => '',
        };
        if ($vipDocumentType !== '') {
            $vip = (new VipDocumentDiscountRepository($this->db))->get($vipDocumentType, $documentRefno);
            if ($vip !== null) {
                // VIP first, then the case 195 referral discount on the balance.
                $discount = ((int) ($vip['vip_applied'] ?? 0) > 0 ? (float) ($vip['vip_discount_amount'] ?? 0) : 0.0)
                    + (float) ($vip['referral_discount_amount'] ?? 0);
                if ($discount > 0) {
                    $amount = VipDocumentDiscount::billedAmount($amount, $discount);
                }
            }
        }
        if ($amount <= 0) {
            return;
        }

        $salesDate = trim((string) ($order['sales_date'] ?? ''));
        $salesTime = trim((string) ($order['sales_time'] ?? ''));
        if ($salesDate === '') {
            $salesDate = date('Y-m-d');
        }
        if ($salesTime === '') {
            $salesTime = date('H:i:s');
        }

        $createdAt = date('Y-m-d H:i:s');
        $insert = $pdo->prepare(
            'INSERT INTO tblledger
            (lcustomerid, lrefno, lamt, lmesssage, ldatetime, lmainid, ltype, lcredit, ldebit, luserid, lcheckdate, lcheck_no, ldcr, lpdc, lremarks, lref_name, ldebit_refno, created_at)
            VALUES
            (:lcustomerid, :lrefno, :lamt, :lmesssage, :ldatetime, :lmainid, :ltype, 0, :ldebit, :luserid, :lcheckdate, :lcheck_no, :ldcr, :lpdc, :lremarks, :lref_name, :ldebit_refno, :created_at)'
        );
        $insert->execute([
            'lcustomerid' => $customerId,
            'lrefno' => $documentRefno,
            'lamt' => $amount,
            'lmesssage' => $documentNo,
            'ldatetime' => $salesDate . ' ' . $salesTime,
            'lmainid' => (string) $mainId,
            'ltype' => 'Debit',
            'ldebit' => $amount,
            'luserid' => $userId,
            'lcheckdate' => '',
            'lcheck_no' => '',
            'ldcr' => '',
            'lpdc' => 0,
            'lremarks' => (string) ($order['remarks'] ?? ''),
            'lref_name' => $referenceName,
            'ldebit_refno' => date('Ymd') . random_int(1, 1000000) . random_int(1, 1000000),
            'created_at' => $createdAt,
        ]);

        $this->syncCustomerSalesActivity($mainId, $customerId, $salesDate);
    }

    private function syncCustomerSalesActivity(int $mainId, string $customerId, string $activityDate): void
    {
        $customerId = trim($customerId);
        $activityDate = trim($activityDate);
        if ($customerId === '' || $activityDate === '') {
            return;
        }

        $stmt = $this->db->pdo()->prepare(
            'UPDATE tblpatient
             SET llast_transaction = :activity_date_tx,
                 lsince = COALESCE(
                     NULLIF(CAST(lsince AS CHAR), "0000-00-00"),
                     NULLIF(CAST(lsince AS CHAR), "0000-00-00 00:00:00"),
                     NULLIF(CAST(lsince AS CHAR), ""),
                     :activity_date_since
                 )
             WHERE lmain_id = :main_id
               AND lsessionid = :customer_id'
        );
        $stmt->execute([
            'activity_date_tx' => $activityDate,
            'activity_date_since' => $activityDate,
            'main_id' => $mainId,
            'customer_id' => $customerId,
        ]);
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function calculateLedgerDebitAmount(array $items, string $referenceName, string $taxType = ''): float
    {
        $totalSales = 0.0;
        foreach ($items as $item) {
            $qty = (float) ($item['qty'] ?? 0);
            $unitPrice = (float) ($item['unit_price'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $totalSales += $qty * $unitPrice;
        }

        if ($referenceName !== 'Invoice') {
            return $totalSales;
        }

        $normalizedTaxType = strtolower(trim($taxType));
        if ($normalizedTaxType === 'exclusive') {
            return $totalSales * 1.12;
        }

        return $totalSales;
    }

    /**
     * @return array{id:string, session:string, item_code:string, part_no:string, description:string, brand:string, location:string, price:float}
     */
    private function resolveInventoryItem(int $mainId, array $payload): array
    {
        $itemRefno = trim((string) ($payload['item_refno'] ?? $payload['product_session'] ?? ''));
        $itemId = trim((string) ($payload['item_id'] ?? $payload['product_id'] ?? ''));

        if ($itemRefno === '' && $itemId === '') {
            throw new RuntimeException('item_refno or item_id is required');
        }

        if ($itemRefno !== '') {
            $stmt = $this->db->pdo()->prepare(
                'SELECT lid, lsession, litemcode, lpartno, ldescription, lbrand, llocation, COALESCE(lunit_price, lcog, 0) AS unit_price
                 FROM tblinventory_item
                 WHERE lmain_id = :main_id
                   AND lsession = :session
                 LIMIT 1'
            );
            $stmt->execute([
                'main_id' => $mainId,
                'session' => $itemRefno,
            ]);
        } else {
            $stmt = $this->db->pdo()->prepare(
                'SELECT lid, lsession, litemcode, lpartno, ldescription, lbrand, llocation, COALESCE(lunit_price, lcog, 0) AS unit_price
                 FROM tblinventory_item
                 WHERE lmain_id = :main_id
                   AND lid = :id
                 LIMIT 1'
            );
            $stmt->execute([
                'main_id' => $mainId,
                'id' => $itemId,
            ]);
        }

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new RuntimeException('Inventory item not found');
        }

        return [
            'id' => (string) ($row['lid'] ?? ''),
            'session' => (string) ($row['lsession'] ?? ''),
            'item_code' => (string) ($row['litemcode'] ?? ''),
            'part_no' => (string) ($row['lpartno'] ?? ''),
            'description' => (string) ($row['ldescription'] ?? ''),
            'brand' => (string) ($row['lbrand'] ?? ''),
            'location' => (string) ($row['llocation'] ?? ''),
            'price' => (float) ($row['unit_price'] ?? 0),
        ];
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

    private function normalizeSubmitStatus(string $status): string
    {
        $normalized = strtolower(trim($status));
        return match ($normalized) {
            'submitted', 'approve', 'approved' => $normalized === 'approved' ? 'Approved' : 'Submitted',
            'posted' => 'Posted',
            'cancelled', 'canceled', 'cancel' => 'Cancelled',
            default => 'Pending',
        };
    }

    private function normalizeTransactionStatus(string $status): string
    {
        $normalized = strtolower(trim($status));
        return match ($normalized) {
            'submitted' => 'Submitted',
            'approved' => 'Approved',
            'posted' => 'Posted',
            'cancelled', 'canceled', 'cancel' => 'Cancelled',
            default => 'Pending',
        };
    }

    private function stringOrFallback(mixed $value, string $fallback): string
    {
        $candidate = trim((string) ($value ?? ''));
        return $candidate === '' ? $fallback : $candidate;
    }

    /**
     * New documents belong to the creating account, not the customer's default agent.
     *
     * @param array<string, mixed> $payload
     * @return array{id: string, name: string}
     */
    private function resolveCreatingUserSalesAttribution(int $userId, array $payload): array
    {
        $creatorId = $userId > 0 ? (string) $userId : '';
        $creatorName = $creatorId !== '' ? $this->getAccountDisplayName((int) $creatorId) : '';
        $explicitName = trim((string) ($payload['sales_person'] ?? ''));

        return [
            'id' => $creatorId,
            'name' => $creatorName !== '' ? $creatorName : $explicitName,
        ];
    }

    private function getAccountDisplayName(int $accountId): string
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
        $stmt->bindValue('id', $accountId, \PDO::PARAM_INT);
        $stmt->execute();

        return trim((string) ($stmt->fetchColumn() ?: ''));
    }

    private function isApprover(int $mainId, int $userId, string $module): bool
    {
        if ($mainId <= 0 || $userId <= 0) {
            return false;
        }

        $ownerStmt = $this->db->pdo()->prepare(
            'SELECT 1
             FROM tblaccount
             WHERE lid = :user_id
               AND COALESCE(lstatus, 0) = 1
               AND CAST(COALESCE(ltype, 0) AS SIGNED) = 1
             LIMIT 1'
        );
        $ownerStmt->execute(['user_id' => $userId]);
        if ($ownerStmt->fetchColumn() !== false) {
            return true;
        }

        $aliases = $this->approverModuleAliases($module);
        $placeholders = [];
        $params = [
            'main_id' => (string) $mainId,
            'user_id' => (string) $userId,
        ];
        foreach ($aliases as $index => $alias) {
            $key = 'module_' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $alias;
        }

        $stmt = $this->db->pdo()->prepare(
            'SELECT 1
             FROM tblapprover
             WHERE lmain_id = :main_id
               AND lstaff_id = :user_id
               AND COALESCE(ltrans_type, \'\') IN (' . implode(', ', $placeholders) . ')
             LIMIT 1'
        );
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * @return array<int, string>
     */
    private function approverModuleAliases(string $module): array
    {
        $normalized = strtolower(trim($module));

        return match ($normalized) {
            'so', 'sales order', 'sales-order' => ['SO', 'Sales Order'],
            'po', 'purchase order', 'purchase-order' => ['PO', 'Purchase Order'],
            'pr', 'purchase request', 'purchase-request' => ['PR', 'Purchase Request'],
            default => [strtoupper(trim($module)), trim($module)],
        };
    }

    /**
     * @param array<string, mixed> $params
     */
    private function bindParams(\PDOStatement $stmt, array $params, bool $withPagination): void
    {
        foreach ($params as $key => $value) {
            if (!$withPagination && ($key === 'limit' || $key === 'offset')) {
                continue;
            }
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
    }
}
