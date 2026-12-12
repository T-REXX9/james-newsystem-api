<?php

declare(strict_types=1);

namespace App\Support;

use App\Database;
use InvalidArgumentException;
use PDO;

/**
 * Case 189 (owner follow-up): an incident report is filed against one order
 * ref # (DR / Invoice) of the customer, and lists one or more parts from that
 * order. The order lines are the same rows a sales return reads, so the
 * sales return can be filled in from the incident report later.
 */
final class IncidentReportOrderStore
{
    public const TYPES = ['invoice', 'order_slip'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The customer's DRs / Invoices that are not cancelled, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function customerOrders(int $mainId, string $contactId, string $search = '', int $limit = 50): array
    {
        $limit = max(1, min(100, $limit));
        $needle = trim($search);
        $params = [
            'invoice_main_id' => $mainId,
            'invoice_contact_id' => $contactId,
            'slip_main_id' => $mainId,
            'slip_contact_id' => $contactId,
        ];
        $invoiceSearch = '';
        $slipSearch = '';
        if ($needle !== '') {
            $invoiceSearch = ' AND COALESCE(inv.linvoice_no, \'\') LIKE :invoice_search';
            $slipSearch = ' AND COALESCE(dr.linvoice_no, \'\') LIKE :slip_search';
            $params['invoice_search'] = '%' . $needle . '%';
            $params['slip_search'] = '%' . $needle . '%';
        }
        $invoiceGuard = AccountingReadGuard::document('invoice', 'inv');
        $slipGuard = AccountingReadGuard::document('order_slip', 'dr');

        $stmt = $this->db->pdo()->prepare(<<<SQL
SELECT orders.*
FROM (
    SELECT 'invoice' AS type, COALESCE(inv.lrefno, '') AS refno, COALESCE(inv.linvoice_no, '') AS doc_no,
           COALESCE(inv.ldate, '') AS doc_date
    FROM tblinvoice_list inv
    WHERE inv.lmain_id = :invoice_main_id
      AND inv.lcustomerid = :invoice_contact_id
      AND COALESCE(inv.lcancel_invoice, 0) = 0
      AND LOWER(COALESCE(inv.lstatus, '')) <> 'cancelled'
      AND {$invoiceGuard}
      {$invoiceSearch}
    UNION ALL
    SELECT 'order_slip' AS type, COALESCE(dr.lrefno, '') AS refno, COALESCE(dr.linvoice_no, '') AS doc_no,
           COALESCE(dr.ldate, '') AS doc_date
    FROM tbldelivery_receipt dr
    WHERE dr.lmain_id = :slip_main_id
      AND dr.lcustomerid = :slip_contact_id
      AND COALESCE(dr.lcancel, 0) = 0
      AND LOWER(COALESCE(dr.lstatus, '')) <> 'cancelled'
      AND {$slipGuard}
      {$slipSearch}
) orders
WHERE orders.refno <> '' AND orders.doc_no <> ''
ORDER BY orders.doc_date DESC, orders.refno DESC
LIMIT {$limit}
SQL);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        return array_map(static fn (array $row): array => [
            'type' => (string) $row['type'],
            'refno' => (string) $row['refno'],
            'doc_no' => (string) $row['doc_no'],
            'date' => substr((string) $row['doc_date'], 0, 10),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * One order of the customer, or null when it is not theirs / cancelled.
     *
     * @return array{type:string, refno:string, doc_no:string, date:string}|null
     */
    public function findOrder(int $mainId, string $contactId, string $type, string $refno): ?array
    {
        if (!in_array($type, self::TYPES, true) || trim($refno) === '') {
            return null;
        }
        $sql = $type === 'invoice'
            ? 'SELECT inv.lrefno AS refno, inv.linvoice_no AS doc_no, inv.ldate AS doc_date
               FROM tblinvoice_list inv
               WHERE inv.lmain_id = :main_id AND inv.lcustomerid = :contact_id AND inv.lrefno = :refno
                 AND COALESCE(inv.lcancel_invoice, 0) = 0 AND LOWER(COALESCE(inv.lstatus, \'\')) <> \'cancelled\'
               LIMIT 1'
            : 'SELECT dr.lrefno AS refno, dr.linvoice_no AS doc_no, dr.ldate AS doc_date
               FROM tbldelivery_receipt dr
               WHERE dr.lmain_id = :main_id AND dr.lcustomerid = :contact_id AND dr.lrefno = :refno
                 AND COALESCE(dr.lcancel, 0) = 0 AND LOWER(COALESCE(dr.lstatus, \'\')) <> \'cancelled\'
               LIMIT 1';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('contact_id', $contactId, PDO::PARAM_STR);
        $stmt->bindValue('refno', $refno, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return [
            'type' => $type,
            'refno' => (string) $row['refno'],
            'doc_no' => (string) ($row['doc_no'] ?? ''),
            'date' => substr((string) ($row['doc_date'] ?? ''), 0, 10),
        ];
    }

    /**
     * Item lines of one order. Lines of the same part are combined.
     *
     * @return array<int, array<string, mixed>>
     */
    public function orderLines(string $type, string $refno): array
    {
        [$table, $column] = $type === 'invoice'
            ? ['tblinvoice_itemrec', 'linvoice_refno']
            : ['tbldelivery_receipt_items', 'lor_refno'];
        $stmt = $this->db->pdo()->prepare(<<<SQL
SELECT
    MIN(line.lid) AS source_item_id,
    COALESCE(line.linv_refno, line.litemid, '') AS linv_refno,
    COALESCE(line.litemcode, '') AS item_code,
    COALESCE(MAX(inv_item.lpartno), '') AS part_no,
    COALESCE(MAX(inv_item.lbrand), '') AS brand,
    COALESCE(MAX(line.ldesc), '') AS description,
    COALESCE(MAX(line.lprice), 0) AS unit_price,
    COALESCE(MAX(line.lunit), '') AS unit,
    SUM(COALESCE(line.lqty, 0)) AS qty
FROM {$table} line
LEFT JOIN tblinventory_item inv_item ON inv_item.lsession = COALESCE(line.linv_refno, line.litemid, '')
WHERE line.{$column} = :refno
GROUP BY COALESCE(line.linv_refno, line.litemid, ''), COALESCE(line.litemcode, '')
ORDER BY MIN(line.lid) ASC
SQL);
        $stmt->execute(['refno' => $refno]);

        $lines = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $qty = (float) ($row['qty'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $lines[] = [
                'source_item_id' => (int) $row['source_item_id'],
                'linv_refno' => (string) $row['linv_refno'],
                'item_code' => (string) $row['item_code'],
                'part_no' => (string) $row['part_no'],
                'brand' => (string) $row['brand'],
                'description' => (string) $row['description'],
                'unit_price' => (float) $row['unit_price'],
                'unit' => (string) $row['unit'],
                'qty' => $qty,
            ];
        }

        return $lines;
    }

    /**
     * Checks the order belongs to the customer and every part is on it, with a
     * quantity no higher than the order's. Returns the order and the matched lines.
     *
     * @param array<int, mixed> $items
     * @return array{order: array<string, string>, items: array<int, array<string, mixed>>}
     */
    public function validate(int $mainId, string $contactId, string $type, string $refno, array $items): array
    {
        $order = $this->findOrder($mainId, $contactId, $type, $refno);
        if ($order === null) {
            throw new InvalidArgumentException('Select an order ref # (DR / Invoice) of this customer.');
        }

        $linesByKey = [];
        foreach ($this->orderLines($type, $order['refno']) as $line) {
            $linesByKey[$line['linv_refno'] . '|' . $line['item_code']] = $line;
        }

        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = trim((string) ($item['linv_refno'] ?? '')) . '|' . trim((string) ($item['item_code'] ?? ''));
            $line = $linesByKey[$key] ?? null;
            if ($line === null) {
                throw new InvalidArgumentException('A selected part is not on order ' . $order['doc_no'] . '.');
            }
            if (isset($normalized[$key])) {
                throw new InvalidArgumentException('Part ' . ($line['part_no'] ?: $line['item_code']) . ' is listed twice.');
            }
            $quantity = $item['quantity'] ?? null;
            if (!is_numeric($quantity) || (float) $quantity <= 0) {
                throw new InvalidArgumentException('Enter a quantity for part ' . ($line['part_no'] ?: $line['item_code']) . '.');
            }
            if ((float) $quantity > $line['qty']) {
                throw new InvalidArgumentException(
                    'Quantity for part ' . ($line['part_no'] ?: $line['item_code']) . ' cannot be more than the '
                    . rtrim(rtrim(number_format($line['qty'], 2, '.', ''), '0'), '.') . ' on order ' . $order['doc_no'] . '.'
                );
            }
            $normalized[$key] = $line + ['affected_qty' => (float) $quantity];
        }

        return ['order' => $order, 'items' => array_values($normalized)];
    }

    /** related_transactions entry the rest of the system already reads. */
    public static function relatedTransaction(array $order): array
    {
        return [
            'transaction_type' => $order['type'],
            'transaction_id' => $order['refno'],
            'transaction_number' => $order['doc_no'],
            'transaction_date' => $order['date'],
        ];
    }

    /**
     * Replace the parts of an incident report with the validated order lines.
     * Call inside the caller's transaction when there is one.
     *
     * @param array<int, array<string, mixed>> $items from validate()
     */
    public function replaceItems(
        PDO $pdo,
        int $mainId,
        string $reportId,
        string $contactId,
        array $order,
        array $items,
        string $issueSummary,
        ?int $userId
    ): void {
        $pdo->prepare('DELETE FROM incident_report_items WHERE main_id = :main_id AND incident_report_id = :id')
            ->execute(['main_id' => $mainId, 'id' => $reportId]);
        if ($items === []) {
            return;
        }

        $insert = $pdo->prepare(<<<'SQL'
INSERT INTO incident_report_items (
    main_id, incident_report_id, contact_id, product_id, item_code, part_no, description,
    supplier_id, supplier_name, quantity, issue_summary, match_source, confidence_score, metadata, created_by_user_id
) VALUES (
    :main_id, :incident_report_id, :contact_id, :product_id, :item_code, :part_no, :description,
    NULL, NULL, :quantity, :issue_summary, 'related_transaction', 1.0000, :metadata, :created_by_user_id
)
SQL);
        foreach ($items as $item) {
            $insert->bindValue('main_id', $mainId, PDO::PARAM_INT);
            $insert->bindValue('incident_report_id', $reportId);
            $insert->bindValue('contact_id', $contactId);
            // Same identity the purchase-history picker used, so the Incident Items Report keeps grouping one part together.
            $insert->bindValue('product_id', $item['item_code'] . ':' . $item['part_no']);
            $insert->bindValue('item_code', $item['item_code'] !== '' ? $item['item_code'] : null, $item['item_code'] !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
            $insert->bindValue('part_no', $item['part_no'] !== '' ? $item['part_no'] : null, $item['part_no'] !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
            $insert->bindValue('description', $item['description'] !== '' ? $item['description'] : $issueSummary);
            $insert->bindValue('quantity', (string) $item['affected_qty']);
            $insert->bindValue('issue_summary', $issueSummary);
            $insert->bindValue('metadata', (string) json_encode([
                'order_line' => [
                    'order_type' => $order['type'],
                    'order_refno' => $order['refno'],
                    'order_no' => $order['doc_no'],
                    'source_item_id' => $item['source_item_id'],
                    'linv_refno' => $item['linv_refno'],
                    'brand' => $item['brand'],
                    'unit_price' => $item['unit_price'],
                    'unit' => $item['unit'],
                    'ordered_qty' => $item['qty'],
                ],
            ], JSON_UNESCAPED_SLASHES));
            if ($userId !== null && $userId > 0) {
                $insert->bindValue('created_by_user_id', $userId, PDO::PARAM_INT);
            } else {
                $insert->bindValue('created_by_user_id', null, PDO::PARAM_NULL);
            }
            $insert->execute();
        }
    }

    /**
     * Every part of the given incident reports, keyed by report id.
     *
     * @param array<int, string> $reportIds
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function itemsForReports(int $mainId, array $reportIds): array
    {
        $reportIds = array_values(array_unique(array_filter(array_map('strval', $reportIds))));
        if ($reportIds === []) {
            return [];
        }
        $byReport = [];
        foreach (array_chunk($reportIds, 500) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT id, incident_report_id, COALESCE(product_id, '') AS product_id, COALESCE(item_code, '') AS item_code,
                        COALESCE(part_no, '') AS part_no, COALESCE(description, '') AS description, quantity,
                        COALESCE(supplier_name, '') AS supplier_name, metadata
                 FROM incident_report_items
                 WHERE main_id = ? AND incident_report_id IN ({$placeholders})
                 ORDER BY id ASC"
            );
            $stmt->execute([$mainId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $metadata = json_decode((string) ($row['metadata'] ?? ''), true);
                $line = is_array($metadata['order_line'] ?? null) ? $metadata['order_line'] : [];
                $byReport[(string) $row['incident_report_id']][] = [
                    'id' => (int) $row['id'],
                    'product_id' => (string) $row['product_id'],
                    'item_code' => (string) $row['item_code'],
                    'part_no' => (string) $row['part_no'],
                    'description' => (string) $row['description'],
                    'quantity' => $row['quantity'] === null ? null : (float) $row['quantity'],
                    'supplier_name' => (string) $row['supplier_name'],
                    'linv_refno' => (string) ($line['linv_refno'] ?? ''),
                    'brand' => (string) ($line['brand'] ?? ''),
                    'unit_price' => isset($line['unit_price']) ? (float) $line['unit_price'] : null,
                    'unit' => (string) ($line['unit'] ?? ''),
                    'order_refno' => (string) ($line['order_refno'] ?? ''),
                ];
            }
        }

        return $byReport;
    }
}
