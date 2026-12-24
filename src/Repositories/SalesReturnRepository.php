<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Support\AccountingReadGuard;
use App\Support\AuditTrailWriter;
use App\Support\DiscountTrail;
use App\Support\IncidentReportOrderStore;
use App\Support\SalesReturnIncidentLinkStore;
use PDO;
use RuntimeException;

final class SalesReturnRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function generateRefno(): string
    {
        return date('YmdHis') . random_int(12345, 99999);
    }

    private function getNextCreditMemoNumber(\PDO $pdo): array
    {
        $stmt = $pdo->query("SELECT COALESCE(MAX(lmax_no), 0) AS max_no FROM tblnumber_generator WHERE ltransaction_type = 'Credit Memo'");
        $maxNo = (int) ($stmt->fetchColumn() ?: 0);
        $nextNo = $maxNo + 1;
        $creditNo = 'CM' . date('y') . '-' . $nextNo;

        $insert = $pdo->prepare("INSERT INTO tblnumber_generator (ltransaction_type, lmax_no) VALUES ('Credit Memo', :max_no)");
        $insert->execute(['max_no' => $nextNo]);

        return ['counter' => $nextNo, 'credit_no' => $creditNo];
    }

    private function getCustomerName(\PDO $pdo, string $customerId): string
    {
        $stmt = $pdo->prepare('SELECT COALESCE(lcompany, "") FROM tblpatient WHERE lsessionid = :sid AND COALESCE(ldeleted, 0) = 0 LIMIT 1');
        $stmt->execute(['sid' => $customerId]);
        return (string) ($stmt->fetchColumn() ?: 'Unknown Customer');
    }

    private function getCustomerTaxType(\PDO $pdo, int $mainId, string $customerId): string
    {
        if (trim($customerId) === '') {
            throw new RuntimeException('Select a valid customer to determine tax type.');
        }
        $stmt = $pdo->prepare('SELECT COALESCE(lvat_type, "") FROM tblpatient WHERE lsessionid = :sid AND CAST(COALESCE(lmain_id, 0) AS SIGNED) = :main_id AND COALESCE(ldeleted, 0) = 0 LIMIT 1');
        $stmt->execute(['sid' => $customerId, 'main_id' => $mainId]);
        $storedVatType = $stmt->fetchColumn();
        if ($storedVatType === false) {
            throw new RuntimeException('Select a valid customer to determine tax type.');
        }
        $vatType = strtolower(trim((string) $storedVatType));
        return match ($vatType) {
            'exclusive' => 'Exclusive',
            'inclusive' => 'Inclusive',
            'zero-rated', 'zero rated', 'zerorated' => 'None',
            // Customer records without a recognized VAT value use the
            // customer database default, Zero-Rated.
            default => 'None',
        };
    }

    /**
     * @return array{type:string,refno:string,doc_no:string,sales_refno:string,is_cancelled:bool,status:string}|null
     */
    private function getSourceDocumentState(\PDO $pdo, int $mainId, string $type, string $refno): ?array
    {
        $normalizedType = strtoupper(trim($type));
        $refno = trim($refno);
        if ($refno === '') {
            return null;
        }

        if ($normalizedType === 'OR') {
            $stmt = $pdo->prepare(
                'SELECT
                    COALESCE(lrefno, "") AS refno,
                    COALESCE(linvoice_no, "") AS doc_no,
                    COALESCE(lsales_refno, "") AS sales_refno,
                    COALESCE(lcancel, 0) AS cancel_flag,
                    COALESCE(lstatus, "") AS status,
                    COALESCE(lcustomerid, "") AS contact_id
                 FROM tbldelivery_receipt
                 WHERE lrefno = :refno
                   AND lmain_id = :main_id
                 LIMIT 1'
            );
        } else {
            $stmt = $pdo->prepare(
                'SELECT
                    COALESCE(lrefno, "") AS refno,
                    COALESCE(linvoice_no, "") AS doc_no,
                    COALESCE(lsales_refno, "") AS sales_refno,
                    COALESCE(lcancel_invoice, 0) AS cancel_flag,
                    COALESCE(lstatus, "") AS status,
                    COALESCE(lcustomerid, "") AS contact_id
                 FROM tblinvoice_list
                 WHERE lrefno = :refno
                   AND lmain_id = :main_id
                 LIMIT 1'
            );
        }

        $stmt->bindValue('refno', $refno, PDO::PARAM_STR);
        $stmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $status = trim((string) ($row['status'] ?? ''));

        return [
            'type' => $normalizedType === 'OR' ? 'OR' : 'INVOICE',
            'refno' => (string) ($row['refno'] ?? ''),
            'doc_no' => (string) ($row['doc_no'] ?? ''),
            'sales_refno' => (string) ($row['sales_refno'] ?? ''),
            'is_cancelled' => (int) ($row['cancel_flag'] ?? 0) === 1 || strtolower($status) === 'cancelled',
            'status' => $status,
            'contact_id' => trim((string) ($row['contact_id'] ?? '')),
        ];
    }

    /**
     * Case 189: a sales return needs an order ref # (DR/Invoice) of the same
     * customer. Checked before a credit memo number is taken.
     */
    private function assertOrderReference(\PDO $pdo, int $mainId, string $type, string $refno, string $customerId): array
    {
        $refno = trim($refno);
        $typeKey = strtolower(trim($type));
        if ($refno === '' || $typeKey === '' || $typeKey === 'no reference') {
            throw new RuntimeException('Select the order ref # (DR/Invoice) for this sales return. A sales return cannot be accepted without an order ref #.');
        }
        $source = $this->getSourceDocumentState($pdo, $mainId, $type, $refno);
        if ($source === null) {
            throw new RuntimeException('The selected order ref # was not found.');
        }
        $customerId = trim($customerId);
        if ($source['contact_id'] !== '' && $customerId !== '' && $source['contact_id'] !== $customerId) {
            throw new RuntimeException('The customer must be the same as the customer of order ref # ' . ($source['doc_no'] ?: $refno) . '.');
        }

        return $source;
    }

    private function assertSourceDocumentAllowsStockReturn(\PDO $pdo, int $mainId, string $type, string $refno): void
    {
        $source = $this->getSourceDocumentState($pdo, $mainId, $type, $refno);
        if ($source === null) {
            throw new RuntimeException('Linked source document was not found');
        }

        if ($source['is_cancelled']) {
            $label = $source['type'] === 'OR' ? 'order slip' : 'invoice';
            throw new RuntimeException(
                'Cannot process a sales return from a cancelled ' . $label . ' because its stock was already restored during cancellation.'
            );
        }
    }

    /** Case 190: Remark, Comment / Instruction and Customer Complaint (payload key => column). */
    private const MESSAGE_FIELDS = ['remark' => 'lremark', 'note' => 'lnote', 'complaint_note' => 'lcomplaintnote'];

    private const MESSAGE_LOCKED_ERROR = 'Remarks can only be edited on the day the sales return was created.';

    /** Case 190: the message fields stay editable only on the creation day (app clock, same as created_at). */
    private function isCreatedToday(string $createdAt): bool
    {
        $createdAt = trim($createdAt);
        return $createdAt !== '' && substr($createdAt, 0, 10) === date('Y-m-d');
    }

    private function ensurePendingStatus(int $mainId, string $refno): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT * FROM tblcredit_memo WHERE lrefno = :refno AND CAST(COALESCE(lmainid, 0) AS SIGNED) = :main_id LIMIT 1'
        );
        $stmt->bindValue('refno', $refno, PDO::PARAM_STR);
        $stmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new RuntimeException('Credit memo not found');
        }
        if (strtolower(trim((string) ($row['lstatus'] ?? ''))) === 'posted') {
            throw new RuntimeException('Cannot modify a posted credit memo');
        }
        return $row;
    }

    /**
     * Case 195: the part of the order's VIP and referral discount that belongs to
     * the items on this return, by value, so the credit matches what was charged.
     */
    private function returnedDocumentDiscount(string $refno): float
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT ltype, linvoice_refno,
                    (SELECT COALESCE(SUM(COALESCE(lqty, 0) * COALESCE(lprice, 0)), 0) FROM tblcredit_return_item WHERE lrefno = :item_refno) AS returned
             FROM tblcredit_memo WHERE lrefno = :refno LIMIT 1'
        );
        $stmt->execute(['item_refno' => $refno, 'refno' => $refno]);
        $return = $stmt->fetch(PDO::FETCH_ASSOC);
        $orderRefno = trim((string) ($return['linvoice_refno'] ?? ''));
        if ($orderRefno === '') {
            return 0.0;
        }
        $type = strtoupper(trim((string) ($return['ltype'] ?? ''))) === 'OR' ? 'order_slip' : 'invoice';
        $order = (new VipDocumentDiscountRepository($this->db))->get($type, $orderRefno);
        $discount = $order === null ? 0.0 : $order['vip_discount_amount'] + $order['referral_discount_amount'];
        if ($discount <= 0) {
            return 0.0;
        }
        $orderTotal = $order['total_to_pay'] + $discount;

        return round(min((float) $return['returned'], $orderTotal) * $discount / $orderTotal, 2);
    }

    /** Case 195: moves the return's discount from $previous to its current share. An amount typed by staff is kept. */
    private function refreshDocumentDiscount(string $refno, float $previous): void
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT COALESCE(ldiscount_amt, 0) FROM tblcredit_memo WHERE lrefno = :refno LIMIT 1');
        $stmt->execute(['refno' => $refno]);
        if (abs((float) $stmt->fetchColumn() - $previous) >= 0.005) {
            return;
        }
        $current = $this->returnedDocumentDiscount($refno);
        if (abs($current - $previous) >= 0.005) {
            $pdo->prepare('UPDATE tblcredit_memo SET ldiscount_amt = :discount WHERE lrefno = :refno')
                ->execute(['discount' => $current, 'refno' => $refno]);
        }
    }

    /**
     * Fast lookup used by the Sales Return "With Reference" picker.
     *
     * The generic Invoice and Order Slip report searches also inspect every
     * historical item row. That is useful for report screens but is too broad
     * for a document-number picker and can time out on the legacy dataset.
     *
     * @return array{items: array<int, array<string, mixed>>}
     */
    public function sourceDocuments(int $mainId, string $search = '', int $limit = 50): array
    {
        $pdo = $this->db->pdo();
        $limit = max(1, min(100, $limit));
        $needle = trim($search);
        $invoiceSearchSql = '';
        $orderSlipSearchSql = '';
        $params = [
            'invoice_main_id' => $mainId,
            'order_slip_main_id' => $mainId,
        ];

        if ($needle !== '') {
            $like = '%' . $needle . '%';
            $invoiceSearchSql = <<<'SQL'
 AND (
    COALESCE(inv.linvoice_no, '') LIKE :invoice_doc_no
    OR COALESCE(inv.lrefno, '') LIKE :invoice_refno
    OR COALESCE(inv.lcustomer_name, '') LIKE :invoice_customer
 )
SQL;
            $orderSlipSearchSql = <<<'SQL'
 AND (
    COALESCE(dr.linvoice_no, '') LIKE :order_slip_doc_no
    OR COALESCE(dr.lrefno, '') LIKE :order_slip_refno
    OR COALESCE(dr.lcustomer_name, '') LIKE :order_slip_customer
 )
SQL;
            $params += [
                'invoice_doc_no' => $like,
                'invoice_refno' => $like,
                'invoice_customer' => $like,
                'order_slip_doc_no' => $like,
                'order_slip_refno' => $like,
                'order_slip_customer' => $like,
            ];
        }

        // Hide superseded duplicate copies the same way the ledger does.
        $invoiceGuard = AccountingReadGuard::document('invoice', 'inv');
        $orderSlipGuard = AccountingReadGuard::document('order_slip', 'dr');
        $sql = <<<SQL
SELECT source_docs.*
FROM (
    SELECT
        'Invoice' AS type,
        COALESCE(inv.lrefno, '') AS id,
        COALESCE(inv.linvoice_no, '') AS doc_no,
        COALESCE(inv.lcustomerid, '') AS contact_id,
        COALESCE(inv.lcustomer_name, '') AS customer_name,
        COALESCE(NULLIF(TRIM(CONCAT(COALESCE(invoice_agent.lfname, ''), ' ', COALESCE(invoice_agent.llname, ''))), ''), 'Unassigned') AS sales_person,
        COALESCE(inv.ldate, '') AS sales_date,
        COALESCE(inv.lstatus, '') AS status
    FROM tblinvoice_list inv
    LEFT JOIN tblpatient invoice_customer
      ON invoice_customer.lmain_id = inv.lmain_id
     AND invoice_customer.lsessionid = inv.lcustomerid
     AND COALESCE(invoice_customer.ldeleted, 0) = 0
    LEFT JOIN tblaccount invoice_agent
      ON invoice_agent.lid = invoice_customer.lsales_person
     AND COALESCE(invoice_agent.lstatus, 0) = 1
    WHERE inv.lmain_id = :invoice_main_id
      AND COALESCE(inv.lcancel_invoice, 0) = 0
      AND LOWER(COALESCE(inv.lstatus, '')) <> 'cancelled'
      AND {$invoiceGuard}
      {$invoiceSearchSql}

    UNION ALL

    SELECT
        'OR' AS type,
        COALESCE(dr.lrefno, '') AS id,
        COALESCE(dr.linvoice_no, '') AS doc_no,
        COALESCE(dr.lcustomerid, '') AS contact_id,
        COALESCE(dr.lcustomer_name, '') AS customer_name,
        COALESCE(NULLIF(TRIM(CONCAT(COALESCE(slip_agent.lfname, ''), ' ', COALESCE(slip_agent.llname, ''))), ''), 'Unassigned') AS sales_person,
        COALESCE(dr.ldate, '') AS sales_date,
        COALESCE(dr.lstatus, '') AS status
    FROM tbldelivery_receipt dr
    LEFT JOIN tblpatient slip_customer
      ON slip_customer.lmain_id = dr.lmain_id
     AND slip_customer.lsessionid = dr.lcustomerid
     AND COALESCE(slip_customer.ldeleted, 0) = 0
    LEFT JOIN tblaccount slip_agent
      ON slip_agent.lid = slip_customer.lsales_person
     AND COALESCE(slip_agent.lstatus, 0) = 1
    WHERE dr.lmain_id = :order_slip_main_id
      AND COALESCE(dr.lcancel, 0) = 0
      AND LOWER(COALESCE(dr.lstatus, '')) <> 'cancelled'
      AND {$orderSlipGuard}
      {$orderSlipSearchSql}
) source_docs
WHERE source_docs.id <> ''
  AND source_docs.doc_no <> ''
ORDER BY source_docs.sales_date DESC, source_docs.id DESC
LIMIT :limit
SQL;
        $stmt = $pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue(':' . $key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $invoiceRefs = [];
        $orderSlipRefs = [];
        foreach ($rows as $row) {
            if (($row['type'] ?? '') === 'OR') {
                $orderSlipRefs[] = (string) ($row['id'] ?? '');
            } else {
                $invoiceRefs[] = (string) ($row['id'] ?? '');
            }
        }

        $invoiceTotals = $this->sourceDocumentTotals('tblinvoice_itemrec', 'linvoice_refno', $invoiceRefs);
        $orderSlipTotals = $this->sourceDocumentTotals('tbldelivery_receipt_items', 'lor_refno', $orderSlipRefs);
        foreach ($rows as &$row) {
            $refno = (string) ($row['id'] ?? '');
            $totals = ($row['type'] ?? '') === 'OR'
                ? ($orderSlipTotals[$refno] ?? null)
                : ($invoiceTotals[$refno] ?? null);
            $row['grand_total'] = (float) ($totals['grand_total'] ?? 0);
            $row['item_count'] = (int) ($totals['item_count'] ?? 0);
        }
        unset($row);

        return ['items' => $rows];
    }

    /**
     * @param array<int, string> $refnos
     * @return array<string, array{grand_total:float,item_count:int}>
     */
    private function sourceDocumentTotals(string $table, string $referenceColumn, array $refnos): array
    {
        $refnos = array_values(array_unique(array_filter($refnos, static fn(string $value): bool => $value !== '')));
        if ($refnos === []) {
            return [];
        }

        $placeholders = [];
        foreach ($refnos as $index => $_refno) {
            $placeholders[] = ':ref_' . $index;
        }
        $sql = sprintf(
            'SELECT %1$s AS refno, COUNT(*) AS item_count, '
            . 'SUM(COALESCE(lqty, 0) * COALESCE(lprice, 0)) AS grand_total '
            . 'FROM %2$s WHERE %1$s IN (%3$s) GROUP BY %1$s',
            $referenceColumn,
            $table,
            implode(', ', $placeholders)
        );
        $stmt = $this->db->pdo()->prepare($sql);
        foreach ($refnos as $index => $refno) {
            $stmt->bindValue(':ref_' . $index, $refno, PDO::PARAM_STR);
        }
        $stmt->execute();

        $totals = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $refno = (string) ($row['refno'] ?? '');
            if ($refno === '') {
                continue;
            }
            $totals[$refno] = [
                'grand_total' => (float) ($row['grand_total'] ?? 0),
                'item_count' => (int) ($row['item_count'] ?? 0),
            ];
        }
        return $totals;
    }

    // -----------------------------------------------------------------------
    // Create
    // -----------------------------------------------------------------------

    public function create(int $mainId, int $userId, array $payload): array
    {
        $pdo = $this->db->pdo();
        $incidentLinks = $this->incidentLinks();
        $incidentLinks->ensureTable();
        DiscountTrail::ensureColumns($this->db);
        $pdo->beginTransaction();
        try {
            $refno = $this->generateRefno();
            // Case 189: check the order ref # and incident report before a credit memo number is taken.
            $this->assertOrderReference(
                $pdo,
                $mainId,
                trim((string) ($payload['type'] ?? '')),
                (string) ($payload['invoice_refno'] ?? ''),
                trim((string) ($payload['customer_id'] ?? ''))
            );
            $incidentLinks->assertCanLink(
                $pdo,
                $mainId,
                $refno,
                trim((string) ($payload['customer_id'] ?? '')),
                (string) ($payload['incident_report_id'] ?? '')
            );
            $numbering = $this->getNextCreditMemoNumber($pdo);
            $creditNo = $numbering['credit_no'];

            $customerId = trim((string) ($payload['customer_id'] ?? ''));
            $customerName = $customerId !== '' ? $this->getCustomerName($pdo, $customerId) : '';
            $invoiceRefno = trim((string) ($payload['invoice_refno'] ?? ''));
            $invoiceNo = trim((string) ($payload['invoice_no'] ?? ''));
            $type = trim((string) ($payload['type'] ?? ''));
            $transactionRefno = trim((string) ($payload['transaction_refno'] ?? ''));
            $discountAmt = (float) ($payload['discount_amt'] ?? 0);
            $taxType = $this->getCustomerTaxType($pdo, $mainId, $customerId);

            // If a source document refno is provided, resolve its display number and linked sales refno.
            if ($invoiceRefno !== '') {
                $source = $this->getSourceDocumentState($pdo, $mainId, $type, $invoiceRefno);
                if ($source !== null) {
                    if ($source['is_cancelled']) {
                        $label = $source['type'] === 'OR' ? 'order slip' : 'invoice';
                        throw new RuntimeException(
                            'Cannot create a sales return from a cancelled ' . $label . ' because its stock was already restored during cancellation.'
                        );
                    }

                    if ($invoiceNo === '') {
                        $invoiceNo = $source['doc_no'];
                    }
                    if ($transactionRefno === '') {
                        $transactionRefno = $source['sales_refno'];
                    }
                }
            }

            $insert = $pdo->prepare(<<<'SQL'
INSERT INTO tblcredit_memo (
    lrefno, lmainid, luserid, lcredit_no, lcustomer, clname, lstatus, lprestatus,
    linvoice_refno, linvoice_no, ltype, ldate, ldaterec, ldatetime, created_at,
    lsalesman, lshipvia, ltrackno, lremark, lnote, lcomplaintnote,
    ltransaction_refno, ldiscount_amt, ltax_type
) VALUES (
    :lrefno, :lmainid, :luserid, :lcredit_no, :lcustomer, :clname, 'Pending', '',
    :linvoice_refno, :linvoice_no, :ltype, :ldate, :ldaterec, :ldatetime, :created_at,
    :lsalesman, :lshipvia, :ltrackno, :lremark, :lnote, :lcomplaintnote,
    :ltransaction_refno, :ldiscount_amt, :ltax_type
)
SQL);
            $now = date('Y-m-d H:i:s');
            $insert->execute([
                'lrefno' => $refno,
                'lmainid' => (string) $mainId,
                'luserid' => (string) $userId,
                'lcredit_no' => $creditNo,
                'lcustomer' => $customerId,
                'clname' => $customerName,
                'linvoice_refno' => $invoiceRefno,
                'linvoice_no' => $invoiceNo,
                'ltype' => $type,
                'ldate' => trim((string) ($payload['date'] ?? date('Y-m-d'))),
                'ldaterec' => $now,
                'ldatetime' => $now,
                'created_at' => $now,
                'lsalesman' => trim((string) ($payload['salesman'] ?? '')),
                'lshipvia' => trim((string) ($payload['ship_via'] ?? '')),
                'ltrackno' => trim((string) ($payload['tracking_no'] ?? '')),
                'lremark' => trim((string) ($payload['remark'] ?? '')),
                'lnote' => trim((string) ($payload['note'] ?? '')),
                'lcomplaintnote' => trim((string) ($payload['complaint_note'] ?? '')),
                'ltransaction_refno' => $transactionRefno,
                'ldiscount_amt' => $discountAmt,
                'ltax_type' => $taxType,
            ]);

            // Case 189: every sales return must reference the customer's incident report.
            $incidentLinks->link($pdo, $mainId, $refno, $customerId, (string) ($payload['incident_report_id'] ?? ''), $userId);

            $trail = (new DiscountTrail($this->db, $mainId, $userId));
            $trail->salesReturn(null, $trail->returnState($refno));
            $pdo->commit();
            (new AuditTrailWriter($pdo))->write($mainId, $userId, 'Sales Return Entry', 'Create Sales Return Entry', $refno);
            $this->fillItemsFromIncidentReport($mainId, $userId, $refno, (string) ($payload['incident_report_id'] ?? ''));
            return $this->show($mainId, $refno) ?? ['lrefno' => $refno, 'lcredit_no' => $creditNo];
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Case 189 (owner follow-up): the parts and quantities recorded on the
     * incident report become the sales return's items when the incident report
     * was filed against the same order ref #. Best effort: anything that does
     * not fit (already returned, order changed) is left for the user to add.
     */
    private function fillItemsFromIncidentReport(int $mainId, int $userId, string $refno, string $incidentReportId): void
    {
        $incidentReportId = trim($incidentReportId);
        if ($incidentReportId === '') {
            return;
        }
        try {
            $cmStmt = $this->db->pdo()->prepare(
                'SELECT linvoice_refno FROM tblcredit_memo WHERE lrefno = :refno AND CAST(COALESCE(lmainid, 0) AS SIGNED) = :main_id LIMIT 1'
            );
            $cmStmt->bindValue('refno', $refno, PDO::PARAM_STR);
            $cmStmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
            $cmStmt->execute();
            $orderRefno = trim((string) ($cmStmt->fetchColumn() ?: ''));
            if ($orderRefno === '') {
                return;
            }

            $items = (new IncidentReportOrderStore($this->db))->itemsForReports($mainId, [$incidentReportId])[$incidentReportId] ?? [];
            $remainingByLine = [];
            $linesByKey = [];
            foreach ($this->sourceItems($mainId, $refno)['items'] as $line) {
                $key = $line['linv_refno'] . '|' . $line['item_code'];
                $remainingByLine[$key] = ($remainingByLine[$key] ?? 0) + max(0, (float) $line['remaining_qty']);
                $linesByKey[$key] ??= $line;
            }
            $link = $this->incidentLinks()->findForRefno($mainId, $refno);
            $remark = match ($link['disposition'] ?? '') {
                'return_to_stock' => 'Return to stock',
                'return_to_factory' => 'Return to factory',
                default => '',
            };
            $remark = trim(($link['ir_number'] ?? '') . ($remark !== '' ? ' - ' . $remark : ''));

            foreach ($items as $item) {
                if ($item['order_refno'] !== $orderRefno || $item['linv_refno'] === '') {
                    continue;
                }
                $key = $item['linv_refno'] . '|' . $item['item_code'];
                $line = $linesByKey[$key] ?? null;
                $qty = min((float) ($item['quantity'] ?? 0), $remainingByLine[$key] ?? 0);
                if ($line === null || $qty <= 0) {
                    continue;
                }
                $this->addItem($mainId, $refno, [
                    'item_code' => $line['item_code'],
                    'part_no' => $line['part_no'],
                    'brand' => $line['brand'],
                    'description' => $line['description'],
                    'unit_price' => $line['unit_price'],
                    'qty' => $qty,
                    'linv_refno' => $line['linv_refno'],
                    'unit' => $line['unit'],
                    'original_qty' => $line['original_qty'],
                    'discount' => $line['discount'],
                    'remark' => $remark,
                    'user_id' => $userId,
                ]);
                $remainingByLine[$key] -= $qty;
            }
        } catch (\Throwable $error) {
            error_log('Sales return auto-fill from incident report failed: ' . $error->getMessage());
        }
    }

    // -----------------------------------------------------------------------
    // Update
    // -----------------------------------------------------------------------

    public function update(int $mainId, string $refno, array $payload, int $userId = 0): array
    {
        $current = $this->ensurePendingStatus($mainId, $refno);

        // Case 190: after the creation day, the message fields can no longer change.
        if (!$this->isCreatedToday((string) ($current['created_at'] ?? ''))) {
            foreach (self::MESSAGE_FIELDS as $payloadKey => $dbCol) {
                if (array_key_exists($payloadKey, $payload)
                    && trim((string) $payload[$payloadKey]) !== trim((string) ($current[$dbCol] ?? ''))) {
                    throw new RuntimeException(self::MESSAGE_LOCKED_ERROR);
                }
            }
        }

        // Case 189: the order ref # cannot be removed, and the customer must match it.
        if (array_intersect(['type', 'invoice_refno', 'customer_id'], array_keys($payload)) !== []) {
            $nextType = array_key_exists('type', $payload) ? trim((string) $payload['type']) : trim((string) ($current['ltype'] ?? ''));
            $nextRefno = array_key_exists('invoice_refno', $payload) ? trim((string) $payload['invoice_refno']) : trim((string) ($current['linvoice_refno'] ?? ''));
            $hadReference = trim((string) ($current['linvoice_refno'] ?? '')) !== ''
                && strcasecmp(trim((string) ($current['ltype'] ?? '')), 'No Reference') !== 0;
            if ($hadReference || ($nextRefno !== '' && strcasecmp($nextType, 'No Reference') !== 0)) {
                $this->assertOrderReference(
                    $this->db->pdo(),
                    $mainId,
                    $nextType,
                    $nextRefno,
                    array_key_exists('customer_id', $payload) ? trim((string) $payload['customer_id']) : trim((string) ($current['lcustomer'] ?? ''))
                );
            }
        }

        // Case 189: an empty value keeps the current link (older returns have none yet).
        if (trim((string) ($payload['incident_report_id'] ?? '')) !== '') {
            $customerId = array_key_exists('customer_id', $payload)
                ? trim((string) $payload['customer_id'])
                : trim((string) ($current['lcustomer'] ?? ''));
            $incidentLinks = $this->incidentLinks();
            $incidentLinks->ensureTable();
            $incidentLinks->link($this->db->pdo(), $mainId, $refno, $customerId, (string) $payload['incident_report_id'], $userId);
        }

        $sets = [];
        $params = ['refno' => $refno, 'main_id' => $mainId];
        $fieldMap = [
            'date' => 'ldate',
            'salesman' => 'lsalesman',
            'ship_via' => 'lshipvia',
            'tracking_no' => 'ltrackno',
            'remark' => 'lremark',
            'note' => 'lnote',
            'complaint_note' => 'lcomplaintnote',
            'customer_id' => 'lcustomer',
            'invoice_refno' => 'linvoice_refno',
            'invoice_no' => 'linvoice_no',
            'type' => 'ltype',
            'transaction_refno' => 'ltransaction_refno',
            'discount_amt' => 'ldiscount_amt',
        ];

        foreach ($fieldMap as $payloadKey => $dbCol) {
            if (array_key_exists($payloadKey, $payload)) {
                $paramKey = 'set_' . $payloadKey;
                $sets[] = "{$dbCol} = :{$paramKey}";
                $params[$paramKey] = in_array($payloadKey, ['discount_amt'], true)
                    ? (float) $payload[$payloadKey]
                    : trim((string) $payload[$payloadKey]);
            }
        }

        // If customer_id changed, also update clname
        if (array_key_exists('customer_id', $payload)) {
            $pdo = $this->db->pdo();
            $newCustomerId = trim((string) $payload['customer_id']);
            $newName = $this->getCustomerName($pdo, $newCustomerId);
            $sets[] = 'clname = :set_clname';
            $params['set_clname'] = $newName;
            $sets[] = 'ltax_type = :set_tax_type';
            $params['set_tax_type'] = $this->getCustomerTaxType($pdo, $mainId, $newCustomerId);
        }

        if ($sets === []) {
            return $this->show($mainId, $refno) ?? [];
        }

        $setSql = implode(', ', $sets);
        $sql = "UPDATE tblcredit_memo SET {$setSql} WHERE lrefno = :refno AND CAST(COALESCE(lmainid, 0) AS SIGNED) = :main_id";
        $pdo = $this->db->pdo();
        DiscountTrail::ensureColumns($this->db);
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $currentDiscount = (float) ($current['ldiscount_amt'] ?? 0);
        $discountTyped = array_key_exists('discount_amt', $payload)
            && abs((float) $payload['discount_amt'] - $currentDiscount) >= 0.005;
        $pdo->beginTransaction();
        try {
            $trail = (new DiscountTrail($this->db, $mainId, $userId));
            $before = $trail->returnState($refno);
            $discountBefore = $this->returnedDocumentDiscount($refno);
            $stmt = $pdo->prepare($sql);
            foreach ($params as $key => $value) {
                if ($key === 'main_id') {
                    $stmt->bindValue($key, (int) $value, PDO::PARAM_INT);
                } else {
                    $stmt->bindValue($key, (string) $value, PDO::PARAM_STR);
                }
            }
            $stmt->execute();
            if (!$discountTyped) {
                $this->refreshDocumentDiscount($refno, $discountBefore);
            }
            $trail->salesReturn($before, $trail->returnState($refno));
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return $this->show($mainId, $refno) ?? [];
    }

    /**
     * Case 190: correct the message fields on the day the return was created,
     * even after posting. A posted return's ledger remark follows the new Remark.
     */
    public function updateMessage(int $mainId, string $refno, array $payload, int $userId = 0): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT * FROM tblcredit_memo WHERE lrefno = :refno AND CAST(COALESCE(lmainid, 0) AS SIGNED) = :main_id LIMIT 1'
        );
        $stmt->bindValue('refno', $refno, PDO::PARAM_STR);
        $stmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $stmt->execute();
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($current === false) {
            throw new RuntimeException('Credit memo not found');
        }
        if (!$this->isCreatedToday((string) ($current['created_at'] ?? ''))) {
            throw new RuntimeException(self::MESSAGE_LOCKED_ERROR);
        }

        $sets = [];
        $params = ['refno' => $refno, 'main_id' => $mainId];
        foreach (self::MESSAGE_FIELDS as $payloadKey => $dbCol) {
            if (array_key_exists($payloadKey, $payload)) {
                $sets[] = "{$dbCol} = :set_{$payloadKey}";
                $params['set_' . $payloadKey] = trim((string) $payload[$payloadKey]);
            }
        }
        if ($sets === []) {
            return $this->show($mainId, $refno) ?? [];
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'UPDATE tblcredit_memo SET ' . implode(', ', $sets)
                . ' WHERE lrefno = :refno AND CAST(COALESCE(lmainid, 0) AS SIGNED) = :main_id'
            )->execute($params);

            $isPosted = strtolower(trim((string) ($current['lstatus'] ?? ''))) === 'posted';
            if ($isPosted && array_key_exists('remark', $payload)) {
                $pdo->prepare(
                    "UPDATE tblledger SET lremarks = :remarks WHERE lrefno = :refno AND CAST(COALESCE(lmainid, 0) AS SIGNED) = :main_id AND lref_name = 'Credit Memo'"
                )->execute([
                    'remarks' => 'Sales Return:' . $params['set_remark'],
                    'refno' => $refno,
                    'main_id' => $mainId,
                ]);
            }

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        (new AuditTrailWriter($pdo))->write($mainId, $userId, 'Sales Return Entry', 'Edit Sales Return Remarks', $refno);

        return $this->show($mainId, $refno) ?? [];
    }

    // -----------------------------------------------------------------------
    // Source Items (available items from the linked Invoice/OR)
    // -----------------------------------------------------------------------

    public function sourceItems(int $mainId, string $refno): array
    {
        $pdo = $this->db->pdo();
        $cmStmt = $pdo->prepare(
            'SELECT ltype, linvoice_refno, ltransaction_refno FROM tblcredit_memo WHERE lrefno = :refno AND CAST(COALESCE(lmainid, 0) AS SIGNED) = :main_id LIMIT 1'
        );
        $cmStmt->bindValue('refno', $refno, PDO::PARAM_STR);
        $cmStmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $cmStmt->execute();
        $cm = $cmStmt->fetch(PDO::FETCH_ASSOC);
        if (!$cm) {
            throw new RuntimeException('Credit memo not found');
        }

        $type = strtoupper(trim((string) ($cm['ltype'] ?? '')));
        $invoiceRefno = trim((string) ($cm['linvoice_refno'] ?? ''));
        $transactionRefno = trim((string) ($cm['ltransaction_refno'] ?? ''));
        $sourceRef = $invoiceRefno !== '' ? $invoiceRefno : $transactionRefno;

        if ($sourceRef === '') {
            return ['items' => []];
        }

        $sourceType = $type === 'OR' ? 'OR' : 'INVOICE';
        if ($invoiceRefno !== '') {
            $this->assertSourceDocumentAllowsStockReturn($pdo, $mainId, $sourceType, $invoiceRefno);
        }

        // Get source items depending on type
        if ($type === 'INVOICE' || $type === '') {
            $sql = <<<'SQL'
SELECT
    ii.lid AS source_item_id,
    COALESCE(ii.linv_refno, ii.litemid, '') AS linv_refno,
    COALESCE(ii.litemcode, '') AS item_code,
    COALESCE(inv_item.lpartno, '') AS part_no,
    COALESCE(inv_item.lbrand, '') AS brand,
    COALESCE(ii.ldesc, '') AS description,
    COALESCE(ii.lprice, 0) AS unit_price,
    COALESCE(ii.lqty, 0) AS original_qty,
    COALESCE(ii.lunit, '') AS unit,
    COALESCE(ii.ldiscount, 0) AS discount,
    COALESCE(
        (SELECT SUM(COALESCE(cri.lqty, 0)) FROM tblcredit_return_item cri
         WHERE cri.linv_refno = COALESCE(ii.linv_refno, ii.litemid, '')
           AND cri.lrefno IN (
               SELECT cm2.lrefno
               FROM tblcredit_memo cm2
               WHERE cm2.linvoice_refno = :src_ref
                 AND CAST(COALESCE(cm2.lmainid, 0) AS SIGNED) = :main_id
           )),
        0
    ) AS already_returned_qty
FROM tblinvoice_itemrec ii
LEFT JOIN tblinventory_item inv_item ON inv_item.lsession = COALESCE(ii.linv_refno, ii.litemid, '')
WHERE ii.linvoice_refno = :src_ref2
ORDER BY ii.lid ASC
SQL;
            $stmt = $pdo->prepare($sql);
            $stmt->execute(['src_ref' => $sourceRef, 'src_ref2' => $sourceRef, 'main_id' => $mainId]);
        } else {
            // OR (delivery receipt)
            $sql = <<<'SQL'
SELECT
    dri.lid AS source_item_id,
    COALESCE(dri.linv_refno, dri.litemid, '') AS linv_refno,
    COALESCE(dri.litemcode, '') AS item_code,
    COALESCE(inv_item.lpartno, '') AS part_no,
    COALESCE(inv_item.lbrand, '') AS brand,
    COALESCE(dri.ldesc, '') AS description,
    COALESCE(dri.lprice, 0) AS unit_price,
    COALESCE(dri.lqty, 0) AS original_qty,
    COALESCE(dri.lunit, '') AS unit,
    COALESCE(dri.ldiscount, 0) AS discount,
    COALESCE(
        (SELECT SUM(COALESCE(cri.lqty, 0)) FROM tblcredit_return_item cri
         WHERE cri.linv_refno = COALESCE(dri.linv_refno, dri.litemid, '')
           AND cri.lrefno IN (
               SELECT cm2.lrefno
               FROM tblcredit_memo cm2
               WHERE cm2.linvoice_refno = :src_ref
                 AND CAST(COALESCE(cm2.lmainid, 0) AS SIGNED) = :main_id
           )),
        0
    ) AS already_returned_qty
FROM tbldelivery_receipt_items dri
LEFT JOIN tblinventory_item inv_item ON inv_item.lsession = COALESCE(dri.linv_refno, dri.litemid, '')
WHERE dri.lor_refno = :src_ref2
ORDER BY dri.lid ASC
SQL;
            $stmt = $pdo->prepare($sql);
            $stmt->execute(['src_ref' => $sourceRef, 'src_ref2' => $sourceRef, 'main_id' => $mainId]);
        }

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $items = [];
        foreach ($rows as $row) {
            $originalQty = (int) ($row['original_qty'] ?? 0);
            $alreadyReturned = (int) ($row['already_returned_qty'] ?? 0);
            $remainingQty = $originalQty - $alreadyReturned;
            $items[] = [
                'source_item_id' => (int) ($row['source_item_id'] ?? 0),
                'linv_refno' => (string) ($row['linv_refno'] ?? ''),
                'item_code' => (string) ($row['item_code'] ?? ''),
                'part_no' => (string) ($row['part_no'] ?? ''),
                'brand' => (string) ($row['brand'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
                'unit_price' => (float) ($row['unit_price'] ?? 0),
                'original_qty' => $originalQty,
                'remaining_qty' => $remainingQty,
                'unit' => (string) ($row['unit'] ?? ''),
                'discount' => (float) ($row['discount'] ?? 0),
            ];
        }

        return ['items' => $items];
    }

    // -----------------------------------------------------------------------
    // Add Item
    // -----------------------------------------------------------------------

    public function addItem(int $mainId, string $refno, array $payload): array
    {
        $cm = $this->ensurePendingStatus($mainId, $refno);
        $pdo = $this->db->pdo();

        $sourceType = strtoupper(trim((string) ($cm['ltype'] ?? ''))) === 'OR' ? 'OR' : 'INVOICE';
        $sourceRefno = trim((string) ($cm['linvoice_refno'] ?? ''));
        if ($sourceRefno !== '') {
            $this->assertSourceDocumentAllowsStockReturn($pdo, $mainId, $sourceType, $sourceRefno);
        }

        $itemCode = trim((string) ($payload['item_code'] ?? ''));
        $partNo = trim((string) ($payload['part_no'] ?? ''));
        $brand = trim((string) ($payload['brand'] ?? ''));
        $description = trim((string) ($payload['description'] ?? ''));
        $price = (float) ($payload['unit_price'] ?? $payload['price'] ?? 0);
        $qty = (float) ($payload['qty'] ?? 0);
        $invRefno = trim((string) ($payload['linv_refno'] ?? $payload['item_session_id'] ?? ''));
        $location = trim((string) ($payload['location'] ?? ''));
        $remark = trim((string) ($payload['remark'] ?? ''));
        $unit = trim((string) ($payload['unit'] ?? ''));
        $originalQty = (float) ($payload['original_qty'] ?? 0);
        $discount = (float) ($payload['discount'] ?? 0);
        $transactionItemId = trim((string) ($payload['transaction_item_id'] ?? ''));
        $createdAt = date('Y-m-d H:i:s');

        if ($qty <= 0) {
            throw new RuntimeException('Quantity must be greater than 0');
        }

        $customerId = trim((string) ($cm['lcustomer'] ?? ''));
        $isNoReference = $sourceRefno === ''
            || strcasecmp(trim((string) ($cm['ltype'] ?? '')), 'No Reference') === 0;
        if ($isNoReference) {
            (new CustomerRepository($this->db))->assertCustomerPurchasedItem($customerId, $itemCode, $partNo);
        } else {
            $sourceItemsTable = $sourceType === 'OR' ? 'tbldelivery_receipt_items' : 'tblinvoice_itemrec';
            $sourceReferenceColumn = $sourceType === 'OR' ? 'lor_refno' : 'linvoice_refno';
            $sourceQtyStmt = $pdo->prepare(sprintf(
                'SELECT COALESCE(SUM(COALESCE(lqty, 0)), 0) FROM %s '
                . 'WHERE %s = :source_refno '
                . "AND COALESCE(linv_refno, litemid, '') = :inventory_refno",
                $sourceItemsTable,
                $sourceReferenceColumn
            ));
            $sourceQtyStmt->execute([
                'source_refno' => $sourceRefno,
                'inventory_refno' => $invRefno,
            ]);
            $sourceQty = (float) $sourceQtyStmt->fetchColumn();
            if ($sourceQty <= 0) {
                throw new RuntimeException('Selected item is not part of the linked source document.');
            }
            if ($qty > $sourceQty) {
                throw new RuntimeException('Quantity cannot exceed the quantity on the linked source document.');
            }
        }

        $insert = $pdo->prepare(<<<'SQL'
INSERT INTO tblcredit_return_item (
    lrefno, litemcode, lpartno, lbrand, ldesc, lprice, lqty,
    luser, linv_refno, lunit, llocation, loriginal_qty,
    ltransaction_item_id, ldiscount, lremark, created_at
) VALUES (
    :lrefno, :litemcode, :lpartno, :lbrand, :ldesc, :lprice, :lqty,
    :luser, :linv_refno, :lunit, :llocation, :loriginal_qty,
    :ltransaction_item_id, :ldiscount, :lremark, :created_at
)
SQL);
        DiscountTrail::ensureColumns($this->db);
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $pdo->beginTransaction();
        try {
            $trail = (new DiscountTrail($this->db, $mainId, (int) ($payload['user_id'] ?? 0)));
            $before = $trail->returnState($refno);
            $discountBefore = $this->returnedDocumentDiscount($refno);
            $insert->execute([
                'lrefno' => $refno,
                'litemcode' => $itemCode,
                'lpartno' => $partNo,
                'lbrand' => $brand,
                'ldesc' => $description,
                'lprice' => $price,
                'lqty' => $qty,
                'luser' => (string) ($payload['user_id'] ?? ''),
                'linv_refno' => $invRefno,
                'lunit' => $unit,
                'llocation' => $location,
                'loriginal_qty' => $originalQty,
                'ltransaction_item_id' => $transactionItemId,
                'ldiscount' => $discount,
                'lremark' => $remark,
                'created_at' => $createdAt,
            ]);
            $newId = (int) $pdo->lastInsertId();
            $this->refreshDocumentDiscount($refno, $discountBefore);
            $trail->salesReturn($before, $trail->returnState($refno));
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return [
            'id' => $newId,
            'created_at' => $createdAt,
            'item_code' => $itemCode,
            'part_no' => $partNo,
            'brand' => $brand,
            'description' => $description,
            'qty' => $qty,
            'unit_price' => $price,
            'amount' => $qty * $price,
            'remark' => $remark,
        ];
    }

    // -----------------------------------------------------------------------
    // Delete Item
    // -----------------------------------------------------------------------

    public function deleteItem(int $mainId, int $itemId): bool
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(<<<'SQL'
SELECT cri.lid, cm.lstatus, cm.lrefno
FROM tblcredit_return_item cri
INNER JOIN tblcredit_memo cm ON cm.lrefno = cri.lrefno
WHERE cri.lid = :item_id AND CAST(COALESCE(cm.lmainid, 0) AS SIGNED) = :main_id
LIMIT 1
SQL);
        $stmt->bindValue('item_id', $itemId, PDO::PARAM_INT);
        $stmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            throw new RuntimeException('Item not found');
        }
        if (strtolower(trim((string) ($row['lstatus'] ?? ''))) === 'posted') {
            throw new RuntimeException('Cannot delete item from a posted credit memo');
        }

        DiscountTrail::ensureColumns($this->db);
        (new VipDocumentDiscountRepository($this->db))->ensureTable();
        $pdo->beginTransaction();
        try {
            $trail = (new DiscountTrail($this->db, $mainId, 0));
            $before = $trail->returnState((string) $row['lrefno']);
            $discountBefore = $this->returnedDocumentDiscount((string) $row['lrefno']);
            $del = $pdo->prepare('DELETE FROM tblcredit_return_item WHERE lid = :item_id');
            $del->execute(['item_id' => $itemId]);
            $this->refreshDocumentDiscount((string) $row['lrefno'], $discountBefore);
            $trail->salesReturn($before, $trail->returnState((string) $row['lrefno']));
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return true;
    }

    public function delete(int $mainId, string $refno): bool
    {
        $pdo = $this->db->pdo();
        $incidentLinks = $this->incidentLinks();
        $incidentLinks->ensureTable();
        DiscountTrail::ensureColumns($this->db);
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT lmainid, lstatus FROM tblcredit_memo WHERE lrefno = :refno FOR UPDATE');
            $stmt->bindValue('refno', $refno, PDO::PARAM_STR);
            $stmt->execute();
            $matchingHeaders = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($matchingHeaders) !== 1) {
                throw new RuntimeException('Credit memo not found');
            }
            $row = $matchingHeaders[0];
            if ((int) ($row['lmainid'] ?? 0) !== $mainId) {
                throw new RuntimeException('Credit memo not found');
            }
            if (strtolower(trim((string) ($row['lstatus'] ?? ''))) !== 'pending') {
                throw new RuntimeException('Only pending credit memos can be deleted');
            }

            $trail = (new DiscountTrail($this->db, $mainId, 0));
            $before = $trail->returnState($refno);
            $items = $pdo->prepare(<<<'SQL'
DELETE cri
FROM tblcredit_return_item cri
INNER JOIN tblcredit_memo cm ON cm.lrefno = cri.lrefno
WHERE cm.lrefno = :refno
  AND CAST(COALESCE(cm.lmainid, 0) AS SIGNED) = :main_id
SQL);
            $items->execute(['refno' => $refno, 'main_id' => $mainId]);

            $ledger = $pdo->prepare(
                'DELETE FROM tblledger WHERE lrefno = :refno AND CAST(COALESCE(lmainid, 0) AS SIGNED) = :main_id'
            );
            $ledger->execute(['refno' => $refno, 'main_id' => $mainId]);

            $inventoryLogs = $pdo->prepare("DELETE FROM tblinventory_logs WHERE lrefno = :refno AND ltransaction_type = 'Credit Memo'");
            $inventoryLogs->execute(['refno' => $refno]);

            $header = $pdo->prepare(
                'DELETE FROM tblcredit_memo WHERE lrefno = :refno AND CAST(COALESCE(lmainid, 0) AS SIGNED) = :main_id'
            );
            $header->execute(['refno' => $refno, 'main_id' => $mainId]);
            if ($header->rowCount() !== 1) {
                throw new RuntimeException('Credit memo could not be deleted');
            }

            // Free the incident report so another sales return can use it.
            $incidentLinks->unlink($pdo, $mainId, $refno);

            $trail->salesReturn($before, null);
            $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // -----------------------------------------------------------------------
    // Post — sets Posted, creates ledger credit entry, restores inventory
    // -----------------------------------------------------------------------

    public function post(int $mainId, int $userId, string $refno): array
    {
        $pdo = $this->db->pdo();
        $incidentLinks = $this->incidentLinks();
        $incidentLinks->ensureTable();
        DiscountTrail::ensureColumns($this->db);
        $pdo->beginTransaction();
        try {
            $trail = (new DiscountTrail($this->db, $mainId, $userId));
            $before = $trail->returnState($refno);
            // 1. Load CM header
            $cmStmt = $pdo->prepare(
                'SELECT * FROM tblcredit_memo WHERE lrefno = :refno AND CAST(COALESCE(lmainid, 0) AS SIGNED) = :main_id LIMIT 1'
            );
            $cmStmt->bindValue('refno', $refno, PDO::PARAM_STR);
            $cmStmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
            $cmStmt->execute();
            $cm = $cmStmt->fetch(PDO::FETCH_ASSOC);
            if (!$cm) {
                throw new RuntimeException('Credit memo not found');
            }
            if (strtolower(trim((string) ($cm['lstatus'] ?? ''))) === 'posted') {
                throw new RuntimeException('Credit memo is already posted');
            }
            // Case 189: no sales return without an order ref # and an incident report.
            $this->assertOrderReference(
                $pdo,
                $mainId,
                trim((string) ($cm['ltype'] ?? '')),
                (string) ($cm['linvoice_refno'] ?? ''),
                trim((string) ($cm['lcustomer'] ?? ''))
            );
            $incidentLinks->assertLinkedForPosting($pdo, $mainId, $refno, trim((string) ($cm['lcustomer'] ?? '')));

            $sourceType = strtoupper(trim((string) ($cm['ltype'] ?? ''))) === 'OR' ? 'OR' : 'INVOICE';
            $sourceRefno = trim((string) ($cm['linvoice_refno'] ?? ''));
            if ($sourceRefno !== '') {
                $this->assertSourceDocumentAllowsStockReturn($pdo, $mainId, $sourceType, $sourceRefno);
            }

            // 2. Load items
            $itemStmt = $pdo->prepare('SELECT * FROM tblcredit_return_item WHERE lrefno = :refno');
            $itemStmt->execute(['refno' => $refno]);
            $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($items) === 0) {
                throw new RuntimeException('Cannot post a credit memo with no items');
            }

            // 3. Calculate grand total
            $grandTotal = 0.0;
            $totalReturnQty = 0.0;
            foreach ($items as $item) {
                $qty = (float) ($item['lqty'] ?? 0);
                $price = (float) ($item['lprice'] ?? 0);
                $grandTotal += $qty * $price;
                $totalReturnQty += $qty;
            }

            // 4. Apply discount proration (matching old system)
            $discountAmt = (float) ($cm['ldiscount_amt'] ?? 0);
            $grandPrice = $grandTotal - $discountAmt;
            if ($grandPrice < 0) {
                $grandPrice = 0;
            }

            // Returned item prices already include VAT, so the credit memo does not add VAT.

            // 6. Update status to Posted
            $updateStmt = $pdo->prepare("UPDATE tblcredit_memo SET lstatus = 'Posted' WHERE lrefno = :refno");
            $updateStmt->execute(['refno' => $refno]);

            // 7. Insert ledger CREDIT entry (customer owes less)
            $creditNo = (string) ($cm['lcredit_no'] ?? '');
            $customerId = (string) ($cm['lcustomer'] ?? '');
            $cmDate = (string) ($cm['ldate'] ?? date('Y-m-d'));
            $remarkMsg = 'Sales Return:' . (string) ($cm['lremark'] ?? '');
            $postedAt = date('Y-m-d H:i:s');

            $ledgerInsert = $pdo->prepare(<<<'SQL'
INSERT INTO tblledger (
    lcustomerid, lrefno, lamt, lmesssage, ldatetime, lmainid, ltype,
    lcredit, ldebit, luserid, lcheckdate, lcheck_no, ldcr, lpdc,
    lremarks, lref_name, created_at
) VALUES (
    :lcustomerid, :lrefno, :lamt, :lmesssage, :ldatetime, :lmainid, 'Credit',
    :lcredit, 0, :luserid, '', '', '', 0,
    :lremarks, 'Credit Memo', :created_at
)
SQL);
            $ledgerInsert->execute([
                'lcustomerid' => $customerId,
                'lrefno' => $refno,
                'lamt' => $grandPrice,
                'lmesssage' => $creditNo,
                'ldatetime' => $cmDate,
                'lmainid' => (string) $mainId,
                'lcredit' => $grandPrice,
                'luserid' => (string) $userId,
                'lremarks' => $remarkMsg,
                'created_at' => $postedAt,
            ]);

            // 8. Insert inventory logs for each item (stock back in)
            $customerName = (string) ($cm['clname'] ?? '');
            $note = 'SALES RETURN - ' . $customerName;
            $source = 'RS ' . $creditNo;

            $invLogInsert = $pdo->prepare(<<<'SQL'
INSERT INTO tblinventory_logs (
    linvent_id, lin, lout, ltotal, ldateadded, lprocess_by,
    lstatus_logs, lnote, lprice, lrefno, llocation, ltransaction_type
) VALUES (
    :linvent_id, :lin, 0, :ltotal, :ldateadded, :lprocess_by,
    '+', :lnote, :lprice, :lrefno, :llocation, 'Credit Memo'
)
SQL);
            // Check existence to avoid duplicate logs
            $existCheck = $pdo->prepare(
                'SELECT lid FROM tblinventory_logs WHERE lrefno = :refno AND linvent_id = :inv_id LIMIT 1'
            );

            foreach ($items as $item) {
                $invRefno = trim((string) ($item['linv_refno'] ?? ''));
                if ($invRefno === '') {
                    continue;
                }

                $existCheck->execute(['refno' => $refno, 'inv_id' => $invRefno]);
                if ($existCheck->fetch() !== false) {
                    continue; // already logged
                }

                $invLogInsert->execute([
                    'linvent_id' => $invRefno,
                    'lin' => (int) ($item['lqty'] ?? 0),
                    'ltotal' => (int) ($item['lqty'] ?? 0),
                    'ldateadded' => $cmDate,
                    'lprocess_by' => $source,
                    'lnote' => $note,
                    'lprice' => (float) ($item['lprice'] ?? 0),
                    'lrefno' => $refno,
                    'llocation' => trim((string) ($item['llocation'] ?? '')),
                ]);
            }

            $trail->salesReturn($before, $trail->returnState($refno));
            $pdo->commit();
            (new AuditTrailWriter($pdo))->write($mainId, $userId, 'Sales Return Entry', 'Post Sales Return Entry', $refno);
            return $this->show($mainId, $refno) ?? [];
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // -----------------------------------------------------------------------
    // Unpost — revert to Pending, delete ledger + inventory log entries
    // -----------------------------------------------------------------------

    public function unpost(int $mainId, int $userId, string $refno): array
    {
        $pdo = $this->db->pdo();
        DiscountTrail::ensureColumns($this->db);
        $pdo->beginTransaction();
        try {
            $trail = (new DiscountTrail($this->db, $mainId, $userId));
            $before = $trail->returnState($refno);
            $cmStmt = $pdo->prepare(
                'SELECT lstatus FROM tblcredit_memo WHERE lrefno = :refno AND CAST(COALESCE(lmainid, 0) AS SIGNED) = :main_id LIMIT 1'
            );
            $cmStmt->bindValue('refno', $refno, PDO::PARAM_STR);
            $cmStmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
            $cmStmt->execute();
            $cm = $cmStmt->fetch(PDO::FETCH_ASSOC);
            if (!$cm) {
                throw new RuntimeException('Credit memo not found');
            }
            if (strtolower(trim((string) ($cm['lstatus'] ?? ''))) !== 'posted') {
                throw new RuntimeException('Credit memo is not posted');
            }

            // Revert status
            $pdo->prepare("UPDATE tblcredit_memo SET lstatus = 'Pending' WHERE lrefno = :refno")
                ->execute(['refno' => $refno]);

            // Delete ledger entries
            $pdo->prepare('DELETE FROM tblledger WHERE lrefno = :refno')
                ->execute(['refno' => $refno]);

            // Delete inventory logs
            $pdo->prepare('DELETE FROM tblinventory_logs WHERE lrefno = :refno')
                ->execute(['refno' => $refno]);

            $trail->salesReturn($before, $trail->returnState($refno));
            $pdo->commit();
            return $this->show($mainId, $refno) ?? [];
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public function list(
        int $mainId,
        string $search = '',
        string $status = '',
        string $month = '',
        string $year = '',
        int $page = 1,
        int $perPage = 50,
        string $contactId = ''
    ): array {
        $page = max(1, $page);
        $perPage = min(200, max(1, $perPage));
        $offset = ($page - 1) * $perPage;

        $where = ['CAST(COALESCE(cm.lmainid, 0) AS SIGNED) = :main_id'];
        $params = ['main_id' => $mainId];
        if ($contactId !== '') {
            $where[] = 'cm.lcustomer = :contact_id';
            $params['contact_id'] = $contactId;
        }

        $month = trim($month) !== '' ? trim($month) : date('m');
        $year = trim($year) !== '' ? trim($year) : date('Y');
        if ($contactId === '' && preg_match('/^\d{2}$/', $month) === 1 && preg_match('/^\d{4}$/', $year) === 1) {
            $params['month_filter'] = sprintf('%s-%s', $year, $month);
            $where[] = 'DATE_FORMAT(COALESCE(cm.ldate, cm.ldaterec, cm.ldatetime), "%Y-%m") = :month_filter';
        }

        $search = trim($search);
        if ($search !== '') {
            $searchLike = '%' . $search . '%';
            $params['search_credit'] = $searchLike;
            $params['search_invoice'] = $searchLike;
            $params['search_customer'] = $searchLike;
            $params['search_salesman'] = $searchLike;
            $params['search_remark'] = $searchLike;
            $where[] = '(
                COALESCE(cm.lcredit_no, "") LIKE :search_credit OR
                COALESCE(cm.linvoice_no, "") LIKE :search_invoice OR
                COALESCE(cm.clname, "") LIKE :search_customer OR
                COALESCE(cm.lsalesman, "") LIKE :search_salesman OR
                COALESCE(cm.lremark, "") LIKE :search_remark
            )';
        }

        $status = trim($status);
        if ($status !== '' && strtolower($status) !== 'all') {
            $params['status'] = $status;
            $where[] = 'COALESCE(cm.lstatus, "Pending") = :status';
        }

        $whereSql = implode(' AND ', $where);

        $countSql = <<<SQL
SELECT COUNT(*)
FROM tblcredit_memo cm
WHERE {$whereSql}
SQL;
        $countStmt = $this->db->pdo()->prepare($countSql);
        foreach ($params as $key => $value) {
            if ($key === 'main_id') {
                $countStmt->bindValue($key, (int) $value, PDO::PARAM_INT);
                continue;
            }
            $countStmt->bindValue($key, (string) $value, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) ($countStmt->fetchColumn() ?: 0);

        $sql = <<<SQL
SELECT
    MAX(cm.lid) AS sort_id,
    COALESCE(cm.lrefno, '') AS lrefno,
    COALESCE(cm.lcredit_no, '') AS lcredit_no,
    COALESCE(cm.linvoice_no, '') AS linvoice_no,
    COALESCE(cm.linvoice_refno, '') AS linvoice_refno,
    COALESCE(cm.ldate, '') AS ldate,
    COALESCE(cm.created_at, '') AS created_at,
    COALESCE(cm.lstatus, 'Pending') AS lstatus,
    COALESCE(cm.ltype, '') AS ltype,
    COALESCE(cm.lcustomer, '') AS lcustomer,
    TRIM(
        COALESCE(NULLIF(cm.clname, ''), NULLIF(pt.lcompany, ''), 'Unknown Customer')
    ) AS customer_name,
    COALESCE(NULLIF(TRIM(CONCAT(COALESCE(current_agent.lfname, ''), ' ', COALESCE(current_agent.llname, ''))), ''), 'Unassigned') AS sales_person,
    COALESCE(cm.ltrackno, '') AS tracking_no,
    COALESCE(cm.lshipvia, '') AS ship_via,
    COALESCE(cm.lremark, '') AS lremark,
    CAST(COALESCE(SUM(COALESCE(itm.lqty, 0)), 0) AS DECIMAL(15,2)) AS total_qty,
    CAST(COALESCE(SUM(COALESCE(itm.lqty, 0) * COALESCE(itm.lprice, 0)), 0) AS DECIMAL(15,2)) AS total_amount
FROM tblcredit_memo cm
LEFT JOIN tblpatient pt
  ON CAST(pt.lsessionid AS CHAR) = CAST(cm.lcustomer AS CHAR)
 AND pt.lmain_id = cm.lmainid
 AND COALESCE(pt.ldeleted, 0) = 0
LEFT JOIN tblaccount current_agent ON current_agent.lid = pt.lsales_person AND COALESCE(current_agent.lstatus, 0) = 1
LEFT JOIN tblcredit_return_item itm ON itm.lrefno = cm.lrefno
WHERE {$whereSql}
GROUP BY
    cm.lrefno, cm.lcredit_no, cm.linvoice_no, cm.linvoice_refno, cm.ldate, cm.created_at, cm.lstatus,
    cm.ltype, cm.lcustomer, cm.clname, pt.lcompany, current_agent.lid, current_agent.lfname, current_agent.llname, cm.ltrackno, cm.lshipvia, cm.lremark
ORDER BY sort_id DESC
LIMIT :limit OFFSET :offset
SQL;

        $stmt = $this->db->pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            if ($key === 'main_id') {
                $stmt->bindValue($key, (int) $value, PDO::PARAM_INT);
                continue;
            }
            $stmt->bindValue($key, (string) $value, PDO::PARAM_STR);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return [
            'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => max(1, (int) ceil($total / max(1, $perPage))),
                'filters' => [
                    'search' => $search,
                    'status' => $status,
                    'month' => $month,
                    'year' => $year,
                ],
            ],
        ];
    }

    public function show(int $mainId, string $refno): ?array
    {
        $sql = <<<SQL
SELECT
    COALESCE(cm.lrefno, '') AS lrefno,
    COALESCE(cm.lcredit_no, '') AS lcredit_no,
    COALESCE(cm.linvoice_no, '') AS linvoice_no,
    COALESCE(cm.linvoice_refno, '') AS linvoice_refno,
    COALESCE(cm.ldate, '') AS ldate,
    COALESCE(cm.ldaterec, '') AS ldaterec,
    COALESCE(cm.lmy_refno, '') AS lmy_refno,
    COALESCE(cm.lsales_address, '') AS lsales_address,
    COALESCE(cm.created_at, '') AS created_at,
    COALESCE(cm.lstatus, 'Pending') AS lstatus,
    COALESCE(cm.ltype, '') AS ltype,
    COALESCE(cm.lcustomer, '') AS lcustomer,
    TRIM(
        COALESCE(NULLIF(cm.clname, ''), NULLIF(pt.lcompany, ''), 'Unknown Customer')
    ) AS customer_name,
    COALESCE(NULLIF(TRIM(CONCAT(COALESCE(current_agent.lfname, ''), ' ', COALESCE(current_agent.llname, ''))), ''), 'Unassigned') AS sales_person,
    COALESCE(cm.ltrackno, '') AS tracking_no,
    COALESCE(cm.lshipvia, '') AS ship_via,
    COALESCE(cm.lremark, '') AS lremark,
    COALESCE(cm.lsalesman, '') AS salesman,
    COALESCE(cm.lnote, '') AS lnote,
    COALESCE(cm.lcomplaintnote, '') AS lcomplaintnote,
    COALESCE(cm.ltransaction_refno, '') AS ltransaction_refno,
    CAST(COALESCE(cm.ldiscount_amt, 0) AS DECIMAL(15,2)) AS ldiscount_amt,
    COALESCE(cm.ltax_type, 'Exclusive') AS ltax_type,
    COALESCE(cm.lmy_remarks, '') AS internal_remarks,
    CAST(COALESCE(SUM(COALESCE(itm.lqty, 0)), 0) AS DECIMAL(15,2)) AS total_qty,
    CAST(COALESCE(SUM(COALESCE(itm.lqty, 0) * COALESCE(itm.lprice, 0)), 0) AS DECIMAL(15,2)) AS total_amount
FROM tblcredit_memo cm
LEFT JOIN tblpatient pt
  ON CAST(pt.lsessionid AS CHAR) = CAST(cm.lcustomer AS CHAR)
 AND pt.lmain_id = cm.lmainid
 AND COALESCE(pt.ldeleted, 0) = 0
LEFT JOIN tblaccount current_agent ON current_agent.lid = pt.lsales_person AND COALESCE(current_agent.lstatus, 0) = 1
LEFT JOIN tblcredit_return_item itm ON itm.lrefno = cm.lrefno
WHERE CAST(COALESCE(cm.lmainid, 0) AS SIGNED) = :main_id
  AND cm.lrefno = :refno
GROUP BY
    cm.lrefno, cm.lcredit_no, cm.linvoice_no, cm.linvoice_refno, cm.ldate, cm.ldaterec, cm.lmy_refno, cm.lsales_address, cm.created_at, cm.lstatus, cm.ltype,
    cm.lcustomer, cm.clname, pt.lcompany, current_agent.lid, current_agent.lfname, current_agent.llname, cm.ltrackno, cm.lshipvia, cm.lremark, cm.lsalesman, cm.lnote, cm.lcomplaintnote, cm.ltransaction_refno, cm.ldiscount_amt, cm.ltax_type, cm.lmy_remarks
LIMIT 1
SQL;

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('refno', $refno, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $link = $this->incidentLinks()->findForRefno($mainId, $refno);
        $row['incident_report_id'] = $link['incident_report_id'] ?? '';
        $row['incident_report_number'] = $link['ir_number'] ?? '';
        $row['incident_approval_status'] = $link['approval_status'] ?? '';
        $row['incident_disposition'] = $link['disposition'] ?? '';
        $row['incident_decision_note'] = $link['decision_note'] ?? '';
        $row['remarks_editable'] = $this->isCreatedToday((string) ($row['created_at'] ?? ''));

        return $row;
    }

    /** Case 189: incident reports of a customer that can still be used for a sales return. */
    public function pendingIncidentReports(int $mainId, string $customerId, string $currentRefno = ''): array
    {
        return $this->incidentLinks()->pendingForCustomer($mainId, $customerId, $currentRefno);
    }

    /** Case 189: every customer's incident reports still waiting for a sales return. */
    public function pendingIncidentReportsForAllCustomers(int $mainId, int $limit = 300): array
    {
        return $this->incidentLinks()->pendingForAllCustomers($mainId, $limit);
    }

    private function incidentLinks(): SalesReturnIncidentLinkStore
    {
        return new SalesReturnIncidentLinkStore($this->db);
    }

    public function items(int $mainId, string $refno): array
    {
        $sql = <<<SQL
SELECT
    COALESCE(itm.lid, 0) AS id,
    COALESCE(itm.litemcode, '') AS item_code,
    COALESCE(itm.lpartno, '') AS part_no,
    COALESCE(itm.lbrand, '') AS brand,
    COALESCE(itm.llocation, '') AS location,
    COALESCE(itm.ldesc, '') AS description,
    CAST(COALESCE(itm.lqty, 0) AS DECIMAL(15,2)) AS qty,
    CAST(COALESCE(itm.loriginal_qty, itm.lqty, 0) AS DECIMAL(15,2)) AS original_qty,
    CAST(COALESCE(itm.lprice, 0) AS DECIMAL(15,2)) AS unit_price,
    CAST(COALESCE(itm.lqty, 0) * COALESCE(itm.lprice, 0) AS DECIMAL(15,2)) AS amount,
    COALESCE(itm.lremark, '') AS remark,
    COALESCE(itm.created_at, '') AS created_at
FROM tblcredit_return_item itm
INNER JOIN tblcredit_memo cm ON cm.lrefno = itm.lrefno
WHERE CAST(COALESCE(cm.lmainid, 0) AS SIGNED) = :main_id
  AND itm.lrefno = :refno
ORDER BY itm.lid DESC
SQL;

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('refno', $refno, PDO::PARAM_STR);
        $stmt->execute();

        return [
            'items' => $stmt->fetchAll(PDO::FETCH_ASSOC),
        ];
    }
}
