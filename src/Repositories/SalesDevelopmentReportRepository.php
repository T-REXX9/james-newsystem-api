<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Support\SalesInquiryNoSaleReasonStore;
use PDO;

final class SalesDevelopmentReportRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function report(
        int $mainId,
        string $dateFrom,
        string $dateTo,
        string $category,
        int $page,
        int $perPage
    ): array {
        $offset = ($page - 1) * $perPage;

        [$whereSql, $params] = $this->buildFilters($mainId, $dateFrom, $dateTo, $category);

        $countSql = <<<SQL
SELECT COUNT(*)
FROM tblinquiry_item i
INNER JOIN tblinquiry tr ON tr.lrefno = i.linq_refno
WHERE {$whereSql}
SQL;

        $countStmt = $this->db->pdo()->prepare($countSql);
        foreach ($params as $key => $value) {
            $countStmt->bindValue($key, $value, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) ($countStmt->fetchColumn() ?: 0);

        $sql = <<<SQL
SELECT
    CAST(i.lid AS CHAR) AS id,
    COALESCE(tr.lrefno, '') AS inquiry_id,
    COALESCE(tr.linqno, '') AS inquiry_no,
    COALESCE(tr.ldate, '') AS sales_date,
    COALESCE(tr.lcustomerid, '') AS customer_id,
    TRIM(COALESCE(tr.lcompany, '')) AS customer_company,
    COALESCE(NULLIF(TRIM(CONCAT(COALESCE(current_agent.lfname, ''), ' ', COALESCE(current_agent.llname, ''))), ''), '') AS sales_person,
    COALESCE(i.lpartno, '') AS part_no,
    COALESCE(i.litem_code, '') AS item_code,
    COALESCE(i.ldesc, '') AS description,
    CAST(COALESCE(i.lqty, 0) AS DECIMAL(15,2)) AS qty,
    CAST(COALESCE(i.lprice, 0) AS DECIMAL(15,2)) AS unit_price,
    CAST(COALESCE(i.lqty, 0) * COALESCE(i.lprice, 0) AS DECIMAL(15,2)) AS amount,
    COALESCE(i.lremark, '') AS remark,
    COALESCE(i.litem_refno, '') AS item_refno
FROM tblinquiry_item i
INNER JOIN tblinquiry tr ON tr.lrefno = i.linq_refno
LEFT JOIN tblpatient current_customer
    ON current_customer.lmain_id = tr.lmain_id
   AND current_customer.lsessionid = tr.lcustomerid
   AND COALESCE(current_customer.ldeleted, 0) = 0
LEFT JOIN tblaccount current_agent
    ON current_agent.lid = current_customer.lsales_person
   AND COALESCE(current_agent.lstatus, 0) = 1
WHERE {$whereSql}
ORDER BY tr.ldate DESC, i.lid DESC
LIMIT :limit OFFSET :offset
SQL;

        $stmt = $this->db->pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
        }
        $stmt->bindValue('limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Case 183: show why each inquiry did not push through.
        $reasons = (new SalesInquiryNoSaleReasonStore($this->db))->mapForRefnos(
            $mainId,
            array_map(static fn (array $row): string => (string) ($row['inquiry_id'] ?? ''), $items)
        );
        foreach ($items as &$row) {
            $reason = $reasons[(string) ($row['inquiry_id'] ?? '')] ?? null;
            $row['no_sale_reason'] = $reason['reason'] ?? '';
            $row['no_sale_reason_note'] = $reason['note'] ?? '';
        }
        unset($row);

        $items = $this->attachLaterPurchases($mainId, $items);

        return [
            'items' => $items,
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => (int) ceil($total / max(1, $perPage)),
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'category' => $category,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(
        int $mainId,
        string $dateFrom,
        string $dateTo,
        string $category,
        int $page,
        int $perPage
    ): array {
        $offset = ($page - 1) * $perPage;

        [$whereSql, $params] = $this->buildFilters($mainId, $dateFrom, $dateTo, $category);

        $countSql = <<<SQL
SELECT COUNT(*)
FROM (
    SELECT i.lpartno, i.litem_code, i.ldesc
    FROM tblinquiry_item i
    INNER JOIN tblinquiry tr ON tr.lrefno = i.linq_refno
    WHERE {$whereSql}
    GROUP BY i.lpartno, i.litem_code, i.ldesc
) x
SQL;

        $countStmt = $this->db->pdo()->prepare($countSql);
        foreach ($params as $key => $value) {
            $countStmt->bindValue($key, $value, PDO::PARAM_STR);
        }
        $countStmt->execute();
        $total = (int) ($countStmt->fetchColumn() ?: 0);

        $sql = <<<SQL
SELECT
    COALESCE(i.lpartno, '') AS part_no,
    COALESCE(i.litem_code, '') AS item_code,
    COALESCE(i.ldesc, '') AS description,
    CAST(COALESCE(SUM(COALESCE(i.lqty, 0)), 0) AS DECIMAL(15,2)) AS total_quantity,
    COUNT(*) AS inquiry_count,
    COUNT(DISTINCT COALESCE(tr.lcustomerid, '')) AS customer_count,
    CAST(COALESCE(AVG(COALESCE(i.lprice, 0)), 0) AS DECIMAL(15,2)) AS average_price
FROM tblinquiry_item i
INNER JOIN tblinquiry tr ON tr.lrefno = i.linq_refno
WHERE {$whereSql}
GROUP BY i.lpartno, i.litem_code, i.ldesc
ORDER BY total_quantity DESC, inquiry_count DESC, part_no ASC
LIMIT :limit OFFSET :offset
SQL;

        $stmt = $this->db->pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_STR);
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
                'total_pages' => (int) ceil($total / max(1, $perPage)),
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'category' => $category,
            ],
        ];
    }

    /**
     * Case 184: flag inquiry items the customer bought later on a separate (non-cancelled)
     * invoice or order slip, dated on or after the inquiry. Same sources as Purchase History.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private function attachLaterPurchases(int $mainId, array $items): array
    {
        $customerIds = [];
        $itemRefnos = [];
        $earliestDate = '';
        foreach ($items as $row) {
            $customerId = trim((string) ($row['customer_id'] ?? ''));
            $itemRefno = trim((string) ($row['item_refno'] ?? ''));
            if ($customerId === '' || $itemRefno === '') {
                continue;
            }
            $customerIds[$customerId] = true;
            $itemRefnos[$itemRefno] = true;
            $date = (string) ($row['sales_date'] ?? '');
            if ($earliestDate === '' || ($date !== '' && $date < $earliestDate)) {
                $earliestDate = $date;
            }
        }

        // customer|item => purchases sorted by date
        $purchases = [];
        if ($customerIds !== [] && $earliestDate !== '') {
            // Native prepares: each UNION branch needs its own placeholder names.
            $params = [
                'inv_main_id' => (string) $mainId,
                'inv_date_from' => $earliestDate,
                'os_main_id' => (string) $mainId,
                'os_date_from' => $earliestDate,
            ];
            $invCustomerIn = $this->inPlaceholders('inv_cust', array_keys($customerIds), $params);
            $invItemIn = $this->inPlaceholders('inv_item', array_keys($itemRefnos), $params);
            $osCustomerIn = $this->inPlaceholders('os_cust', array_keys($customerIds), $params);
            $osItemIn = $this->inPlaceholders('os_item', array_keys($itemRefnos), $params);

            $sql = <<<SQL
SELECT 'Invoice' AS doc_type, inv.lcustomerid AS customer_id, it.litem_refno AS item_refno,
       COALESCE(inv.ldate, '') AS doc_date, COALESCE(inv.linvoice_no, '') AS doc_no, COALESCE(inv.lrefno, '') AS doc_refno
FROM tblinvoice_list inv
INNER JOIN tblinvoice_itemrec it ON it.linvoice_refno = inv.lrefno
WHERE inv.lmain_id = :inv_main_id
  AND inv.lcustomerid IN ({$invCustomerIn})
  AND it.litem_refno IN ({$invItemIn})
  AND inv.ldate >= :inv_date_from
  AND (inv.lcancel IS NULL OR inv.lcancel = 0)
UNION ALL
SELECT 'Order Slip' AS doc_type, dr.lcustomerid AS customer_id, di.litem_refno AS item_refno,
       COALESCE(dr.ldate, '') AS doc_date, COALESCE(dr.linvoice_no, '') AS doc_no, COALESCE(dr.lrefno, '') AS doc_refno
FROM tbldelivery_receipt dr
INNER JOIN tbldelivery_receipt_items di ON di.lor_refno = dr.lrefno
WHERE dr.lmain_id = :os_main_id
  AND dr.lcustomerid IN ({$osCustomerIn})
  AND di.litem_refno IN ({$osItemIn})
  AND dr.ldate >= :os_date_from
  AND (dr.lcancel IS NULL OR dr.lcancel = 0)
ORDER BY doc_date ASC, doc_no ASC
SQL;
            $stmt = $this->db->pdo()->prepare($sql);
            foreach ($params as $key => $value) {
                $stmt->bindValue($key, $value, PDO::PARAM_STR);
            }
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $purchase) {
                $key = (string) $purchase['customer_id'] . '|' . (string) $purchase['item_refno'];
                $purchases[$key][] = $purchase;
            }
        }

        foreach ($items as &$row) {
            $key = trim((string) ($row['customer_id'] ?? '')) . '|' . trim((string) ($row['item_refno'] ?? ''));
            $inquiryDate = (string) ($row['sales_date'] ?? '');
            $match = null;
            foreach ($purchases[$key] ?? [] as $purchase) {
                if ((string) $purchase['doc_date'] >= $inquiryDate) {
                    $match = $purchase;
                    break;
                }
            }
            $row['purchase_status'] = $match === null ? 'never_bought' : 'bought_later';
            $row['bought_later_doc_type'] = $match['doc_type'] ?? '';
            $row['bought_later_doc_no'] = $match['doc_no'] ?? '';
            $row['bought_later_doc_refno'] = $match['doc_refno'] ?? '';
            $row['bought_later_date'] = $match['doc_date'] ?? '';
        }
        unset($row);

        return $items;
    }

    /**
     * @param array<int, string> $values
     * @param array<string, string> $params
     */
    private function inPlaceholders(string $prefix, array $values, array &$params): string
    {
        $names = [];
        foreach (array_values($values) as $index => $value) {
            $name = $prefix . '_' . $index;
            $params[$name] = $value;
            $names[] = ':' . $name;
        }

        return implode(', ', $names);
    }

    /**
     * @return array{0:string,1:array<string,string>}
     */
    private function buildFilters(int $mainId, string $dateFrom, string $dateTo, string $category): array
    {
        $where = [
            'tr.lmain_id = :main_id',
            'tr.ldate >= :date_from',
            'tr.ldate <= :date_to',
        ];

        $params = [
            'main_id' => (string) $mainId,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ];

        if ($category === 'no_stock') {
            $where[] = 'COALESCE(i.lremark, "") = "OutStock"';
        } else {
            $where[] = 'COALESCE(i.lremark, "") = "OnStock"';
        }

        // Exclude items that became a sales order. Item-level lsorefno is the old-system marker;
        // newer orders may be linked only from the inquiry header (lso_refno) or only from the
        // order side (linquiry_refno), so match the item in an active order linked either way.
        $where[] = '(i.lsorefno IS NULL OR TRIM(COALESCE(i.lsorefno, "")) = "")';
        $where[] = 'NOT EXISTS (
            SELECT 1
            FROM tbltransaction so_head
            INNER JOIN tbltransaction_item so_item ON so_item.lrefno = so_head.lrefno
            WHERE TRIM(COALESCE(tr.lso_refno, "")) <> ""
              AND so_head.lrefno = tr.lso_refno
              AND so_head.lmain_id = tr.lmain_id
              AND COALESCE(so_head.lcancel, 0) = 0
              AND so_item.litem_refno = i.litem_refno
        )';
        $where[] = 'NOT EXISTS (
            SELECT 1
            FROM tbltransaction so_head
            INNER JOIN tbltransaction_item so_item ON so_item.lrefno = so_head.lrefno
            WHERE so_head.linquiry_refno = tr.lrefno
              AND so_head.lmain_id = tr.lmain_id
              AND COALESCE(so_head.lcancel, 0) = 0
              AND so_item.litem_refno = i.litem_refno
        )';

        return [implode(' AND ', $where), $params];
    }
}
