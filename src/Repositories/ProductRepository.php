<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Support\AuditTrailWriter;
use App\Support\RecordImageValidator;
use App\Support\ReceivingDateSql;
use App\Support\ReferenceDateSql;
use InvalidArgumentException;
use PDO;

final class ProductRepository
{
    /** New item code prefixes start at this running number (e.g. ABC-100). */
    private const FIRST_ITEM_CODE_NUMBER = 100;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array{
     *   data: array<int, array<string, mixed>>,
     *   meta: array<string, mixed>
     * }
     */
    public function listProducts(
        int $mainId,
        string $search = '',
        string $status = 'all',
        int $page = 1,
        int $perPage = 100,
        array $fieldFilters = [],
        bool $reorderOnly = false
    ): array {
        $page = max(1, $page);
        $perPage = min(500, max(1, $perPage));
        $offset = ($page - 1) * $perPage;

        $warehouseLabels = $this->getWarehouseLabels($mainId);
        $params = [
            'main_id' => $mainId,
            'limit' => $perPage,
            'offset' => $offset,
            'warehouse_1' => $warehouseLabels[0],
            'warehouse_2' => $warehouseLabels[1],
            'warehouse_3' => $warehouseLabels[2],
            'warehouse_4' => $warehouseLabels[3],
            'warehouse_5' => $warehouseLabels[4],
            'warehouse_6' => $warehouseLabels[5],
        ];

        $where = [
            'itm.lmain_id = :main_id',
            'COALESCE(itm.lnot_inventory, 0) = 0',
            'COALESCE(itm.ldeleted, 0) = 0',
        ];

        if ($status === 'active') {
            $where[] = 'COALESCE(itm.lstatus, 0) = 1';
        } elseif ($status === 'inactive') {
            $where[] = 'COALESCE(itm.lstatus, 0) <> 1';
        }

        $stockTotalsJoin = '';
        if ($reorderOnly) {
            $stockTotalsJoin = <<<SQL
LEFT JOIN (
    SELECT lg.linvent_id, SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0)) AS current_stock
    FROM tblinventory_logs lg
    GROUP BY lg.linvent_id
) reorder_stock ON reorder_stock.linvent_id = itm.lsession
SQL;
            $reorderLevelExpr = "CAST(COALESCE(NULLIF(itm.lreorder_amt, ''), '0') AS DECIMAL(15,2))";
            $availableStockExpr = 'GREATEST(COALESCE(reorder_stock.current_stock, 0), 0)';
            $where[] = $reorderLevelExpr . ' > 0';
            $where[] = $availableStockExpr . ' < ' . $reorderLevelExpr;
        }

        $trimmedSearch = trim($search);
        if ($trimmedSearch !== '') {
            $params['search'] = '%' . $trimmedSearch . '%';
            $where[] = "CONCAT_WS(' ', itm.lsession, itm.litemcode, itm.lpartno, itm.ldescription, itm.lbrand, itm.lnickname, itm.loem_number, itm.lopn_number, itm.lapplication, itm.lbarcode) LIKE :search";
        }

        $legacyFieldMap = [
            'part_no' => 'itm.lpartno',
            'item_code' => 'itm.litemcode',
            'description' => 'itm.ldescription',
            'application' => 'itm.lapplication',
            'original_pn' => 'itm.lopn_number',
            'category' => 'itm.lproduct_group',
            'oem_no' => 'itm.loem_number',
            'descriptive_inquiry' => 'itm.lnickname',
            'brand' => 'itm.lbrand',
            'size' => 'itm.lsize',
            'holes' => 'itm.lholes',
            'cylinder' => 'itm.lcylinder',
            'barcode' => 'itm.lbarcode',
        ];
        foreach ($legacyFieldMap as $filterName => $column) {
            $value = trim((string) ($fieldFilters[$filterName] ?? ''));
            if ($value === '') {
                continue;
            }
            $paramName = 'filter_' . $filterName;
            $params[$paramName] = '%' . $value . '%';
            $where[] = "{$column} LIKE :{$paramName}";
        }

        $whereSql = implode(' AND ', $where);

        $sql = <<<SQL
SELECT
    CAST(itm.lsession AS CHAR) AS id,
    itm.lsession AS legacy_session,
    COALESCE(itm.lpartno, '') AS part_no,
    COALESCE(itm.loem_number, '') AS oem_no,
    COALESCE(brnd.lname, itm.lbrand, '') AS brand,
    COALESCE(itm.lbarcode, '') AS barcode,
    CAST(COALESCE(itm.lpcsperbox, 0) AS SIGNED) AS no_of_pieces_per_box,
    COALESCE(itm.litemcode, '') AS item_code,
    COALESCE(itm.ldescription, '') AS description,
    COALESCE(itm.lpacking, '') AS packing,
    COALESCE(itm.lspecs, '') AS specifications,
    COALESCE(itm.lsize, '') AS size,
    CAST(COALESCE(itm.lreorder_amt, 0) AS SIGNED) AS reorder_quantity,
    CASE
        WHEN COALESCE(itm.lstatus, 0) = 1 THEN 'Active'
        WHEN COALESCE(itm.lstatus, 0) = 0 THEN 'Inactive'
        ELSE 'Discontinued'
    END AS status,
    COALESCE(cat.lname, itm.lproduct_group, '') AS category,
    COALESCE(itm.lnickname, '') AS descriptive_inquiry,
    COALESCE(itm.lholes, '') AS no_of_holes,
    CAST(COALESCE(itm.lreplenish, 0) AS SIGNED) AS replenish_quantity,
    COALESCE(itm.lopn_number, '') AS original_pn_no,
    COALESCE(itm.lapplication, '') AS application,
    COALESCE((
        SELECT loc.lname
        FROM tblitem_location loc
        WHERE loc.lid = itm.llocation
        LIMIT 1
    ), COALESCE(itm.llocation, '')) AS location,
    COALESCE(itm.lcylinder, '') AS no_of_cylinder,
    CAST(COALESCE(NULLIF(itm.lcog, 0), itm.lcost, 0) AS DECIMAL(15,2)) AS cost,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'AAA'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_aa,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'ABB'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_bb,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'ACC'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_cc,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'ADD'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_dd,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'VIP 1'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_vip1,
    (
        SELECT ip.lprice_amt_old
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'VIP 1'
        ORDER BY ip.lid DESC
        LIMIT 1
    ) AS price_vip1_old,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'VIP2'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_vip2,
    (
        SELECT ip.lprice_amt_old
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'VIP2'
        ORDER BY ip.lid DESC
        LIMIT 1
    ) AS price_vip2_old,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'VIP3'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_vip3,
    (
        SELECT ip.lprice_amt_old
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'VIP3'
        ORDER BY ip.lid DESC
        LIMIT 1
    ) AS price_vip3_old,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'BAA'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_baa,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'BBB'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_bbb,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'BCC'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_bcc,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'BDD'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_bdd,
    COALESCE((
        SELECT MAX(ph.lupdated_at)
        FROM tblinventory_price_history ph
        WHERE ph.linv_refno = itm.lsession
    ), '') AS last_price_update,
    CAST(COALESCE((
        SELECT SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0))
        FROM tblinventory_logs lg
        WHERE lg.linvent_id = itm.lsession
    ), 0) AS DECIMAL(15,2)) AS total_stock,
    CAST(COALESCE((
        SELECT SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0))
        FROM tblinventory_logs lg
        WHERE lg.linvent_id = itm.lsession
          AND lg.lwarehouse = :warehouse_1
    ), 0) AS DECIMAL(15,2)) AS stock_wh1,
    CAST(COALESCE((
        SELECT SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0))
        FROM tblinventory_logs lg
        WHERE lg.linvent_id = itm.lsession
          AND lg.lwarehouse = :warehouse_2
    ), 0) AS DECIMAL(15,2)) AS stock_wh2,
    CAST(COALESCE((
        SELECT SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0))
        FROM tblinventory_logs lg
        WHERE lg.linvent_id = itm.lsession
          AND lg.lwarehouse = :warehouse_3
    ), 0) AS DECIMAL(15,2)) AS stock_wh3,
    CAST(COALESCE((
        SELECT SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0))
        FROM tblinventory_logs lg
        WHERE lg.linvent_id = itm.lsession
          AND lg.lwarehouse = :warehouse_4
    ), 0) AS DECIMAL(15,2)) AS stock_wh4,
    CAST(COALESCE((
        SELECT SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0))
        FROM tblinventory_logs lg
        WHERE lg.linvent_id = itm.lsession
          AND lg.lwarehouse = :warehouse_5
    ), 0) AS DECIMAL(15,2)) AS stock_wh5,
    CAST(COALESCE((
        SELECT SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0))
        FROM tblinventory_logs lg
        WHERE lg.linvent_id = itm.lsession
          AND lg.lwarehouse = :warehouse_6
    ), 0) AS DECIMAL(15,2)) AS stock_wh6,
    CAST(COALESCE(itm.lstatus, 0) AS SIGNED) AS legacy_status,
    CAST(COALESCE((
        SELECT COUNT(*)
        FROM tblinventory_logs tx
        WHERE tx.linvent_id = itm.lsession
    ), 0) AS SIGNED) AS transaction_count,
    COALESCE(itm.lrecord_image, '') AS record_image,
    COALESCE(itm.lrecord_image_position, '50,50') AS record_image_position,
    CAST(COALESCE(itm.lnot_inventory, 0) AS SIGNED) AS is_deleted
FROM tblinventory_item itm
{$stockTotalsJoin}
LEFT JOIN tblcategory cat ON cat.lid = itm.lcategory
LEFT JOIN tblbrand brnd ON brnd.lid = itm.lbrand
WHERE {$whereSql}
ORDER BY itm.lpartno ASC, itm.litemcode ASC, itm.lid DESC
LIMIT :limit OFFSET :offset
SQL;

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue('main_id', $params['main_id'], PDO::PARAM_INT);
        $stmt->bindValue('warehouse_1', $params['warehouse_1'], PDO::PARAM_STR);
        $stmt->bindValue('warehouse_2', $params['warehouse_2'], PDO::PARAM_STR);
        $stmt->bindValue('warehouse_3', $params['warehouse_3'], PDO::PARAM_STR);
        $stmt->bindValue('warehouse_4', $params['warehouse_4'], PDO::PARAM_STR);
        $stmt->bindValue('warehouse_5', $params['warehouse_5'], PDO::PARAM_STR);
        $stmt->bindValue('warehouse_6', $params['warehouse_6'], PDO::PARAM_STR);
        if (isset($params['search'])) {
            $stmt->bindValue('search', $params['search'], PDO::PARAM_STR);
        }
        foreach ($legacyFieldMap as $filterName => $_column) {
            $paramName = 'filter_' . $filterName;
            if (isset($params[$paramName])) {
                $stmt->bindValue($paramName, $params[$paramName], PDO::PARAM_STR);
            }
        }
        $stmt->bindValue('limit', $params['limit'], PDO::PARAM_INT);
        $stmt->bindValue('offset', $params['offset'], PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $rows = $this->attachSalesByYear($rows);
        $rows = $this->attachSupplierCosts($rows);
        $rows = $this->attachInventoryBlueprintMetrics($rows);

        $countSql = <<<SQL
SELECT COUNT(*) AS total
FROM tblinventory_item itm
{$stockTotalsJoin}
WHERE {$whereSql}
SQL;
        $countStmt = $this->db->pdo()->prepare($countSql);
        $countStmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        if (isset($params['search'])) {
            $countStmt->bindValue('search', $params['search'], PDO::PARAM_STR);
        }
        foreach ($legacyFieldMap as $filterName => $_column) {
            $paramName = 'filter_' . $filterName;
            if (isset($params[$paramName])) {
                $countStmt->bindValue($paramName, $params[$paramName], PDO::PARAM_STR);
            }
        }
        $countStmt->execute();
        $total = (int) ($countStmt->fetchColumn() ?: 0);

        return [
            'items' => $rows,
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'total_pages' => (int) ceil($total / max(1, $perPage)),
                'warehouse_labels' => [
                    'wh1' => $warehouseLabels[0],
                    'wh2' => $warehouseLabels[1],
                    'wh3' => $warehouseLabels[2],
                    'wh4' => $warehouseLabels[3],
                    'wh5' => $warehouseLabels[4],
                    'wh6' => $warehouseLabels[5],
                ],
            ],
        ];
    }

    public function getProductBySession(int $mainId, string $productSession): ?array
    {
        $warehouseLabels = $this->getWarehouseLabels($mainId);

        $sql = <<<SQL
SELECT
    CAST(itm.lsession AS CHAR) AS id,
    itm.lsession AS legacy_session,
    COALESCE(itm.lpartno, '') AS part_no,
    COALESCE(itm.loem_number, '') AS oem_no,
    COALESCE(brnd.lname, itm.lbrand, '') AS brand,
    COALESCE(itm.lbarcode, '') AS barcode,
    CAST(COALESCE(itm.lpcsperbox, 0) AS SIGNED) AS no_of_pieces_per_box,
    COALESCE(itm.litemcode, '') AS item_code,
    COALESCE(itm.ldescription, '') AS description,
    COALESCE(itm.lpacking, '') AS packing,
    COALESCE(itm.lspecs, '') AS specifications,
    COALESCE(itm.lsize, '') AS size,
    CAST(COALESCE(itm.lreorder_amt, 0) AS SIGNED) AS reorder_quantity,
    CASE
        WHEN COALESCE(itm.lstatus, 0) = 1 THEN 'Active'
        WHEN COALESCE(itm.lstatus, 0) = 0 THEN 'Inactive'
        ELSE 'Discontinued'
    END AS status,
    COALESCE(cat.lname, itm.lproduct_group, '') AS category,
    COALESCE(itm.lnickname, '') AS descriptive_inquiry,
    COALESCE(itm.lholes, '') AS no_of_holes,
    CAST(COALESCE(itm.lreplenish, 0) AS SIGNED) AS replenish_quantity,
    COALESCE(itm.lopn_number, '') AS original_pn_no,
    COALESCE(itm.lapplication, '') AS application,
    COALESCE((
        SELECT loc.lname
        FROM tblitem_location loc
        WHERE loc.lid = itm.llocation
        LIMIT 1
    ), COALESCE(itm.llocation, '')) AS location,
    COALESCE(itm.lcylinder, '') AS no_of_cylinder,
    CAST(COALESCE(NULLIF(itm.lcog, 0), itm.lcost, 0) AS DECIMAL(15,2)) AS cost,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'AAA'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_aa,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'ABB'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_bb,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'ACC'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_cc,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'ADD'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_dd,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'VIP 1'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_vip1,
    (
        SELECT ip.lprice_amt_old
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'VIP 1'
        ORDER BY ip.lid DESC
        LIMIT 1
    ) AS price_vip1_old,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'VIP2'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_vip2,
    (
        SELECT ip.lprice_amt_old
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'VIP2'
        ORDER BY ip.lid DESC
        LIMIT 1
    ) AS price_vip2_old,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'VIP3'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_vip3,
    (
        SELECT ip.lprice_amt_old
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'VIP3'
        ORDER BY ip.lid DESC
        LIMIT 1
    ) AS price_vip3_old,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'BAA'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_baa,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'BBB'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_bbb,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'BCC'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_bcc,
    CAST(COALESCE((
        SELECT ip.lprice_amt
        FROM tblinventory_price ip
        WHERE ip.linv_refno = itm.lsession AND ip.lprice_name = 'BDD'
        ORDER BY ip.lid DESC
        LIMIT 1
    ), 0) AS DECIMAL(15,2)) AS price_bdd,
    COALESCE((
        SELECT MAX(ph.lupdated_at)
        FROM tblinventory_price_history ph
        WHERE ph.linv_refno = itm.lsession
    ), '') AS last_price_update,
    CAST(COALESCE((
        SELECT SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0))
        FROM tblinventory_logs lg
        WHERE lg.linvent_id = itm.lsession
          AND lg.lwarehouse = :warehouse_1
    ), 0) AS DECIMAL(15,2)) AS stock_wh1,
    CAST(COALESCE((
        SELECT SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0))
        FROM tblinventory_logs lg
        WHERE lg.linvent_id = itm.lsession
          AND lg.lwarehouse = :warehouse_2
    ), 0) AS DECIMAL(15,2)) AS stock_wh2,
    CAST(COALESCE((
        SELECT SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0))
        FROM tblinventory_logs lg
        WHERE lg.linvent_id = itm.lsession
          AND lg.lwarehouse = :warehouse_3
    ), 0) AS DECIMAL(15,2)) AS stock_wh3,
    CAST(COALESCE((
        SELECT SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0))
        FROM tblinventory_logs lg
        WHERE lg.linvent_id = itm.lsession
          AND lg.lwarehouse = :warehouse_4
    ), 0) AS DECIMAL(15,2)) AS stock_wh4,
    CAST(COALESCE((
        SELECT SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0))
        FROM tblinventory_logs lg
        WHERE lg.linvent_id = itm.lsession
          AND lg.lwarehouse = :warehouse_5
    ), 0) AS DECIMAL(15,2)) AS stock_wh5,
    CAST(COALESCE((
        SELECT SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0))
        FROM tblinventory_logs lg
        WHERE lg.linvent_id = itm.lsession
          AND lg.lwarehouse = :warehouse_6
    ), 0) AS DECIMAL(15,2)) AS stock_wh6,
    CAST(COALESCE(itm.lstatus, 0) AS SIGNED) AS legacy_status,
    CAST(COALESCE((
        SELECT COUNT(*)
        FROM tblinventory_logs tx
        WHERE tx.linvent_id = itm.lsession
    ), 0) AS SIGNED) AS transaction_count,
    COALESCE(itm.lrecord_image, '') AS record_image,
    COALESCE(itm.lrecord_image_position, '50,50') AS record_image_position,
    CAST(COALESCE(itm.lnot_inventory, 0) AS SIGNED) AS is_deleted
FROM tblinventory_item itm
LEFT JOIN tblcategory cat ON cat.lid = itm.lcategory
LEFT JOIN tblbrand brnd ON brnd.lid = itm.lbrand
WHERE itm.lmain_id = :main_id
  AND itm.lsession = :session
  AND COALESCE(itm.lnot_inventory, 0) = 0
  AND COALESCE(itm.ldeleted, 0) = 0
LIMIT 1
SQL;

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue('main_id', $mainId, PDO::PARAM_INT);
        $stmt->bindValue('session', $productSession, PDO::PARAM_STR);
        $stmt->bindValue('warehouse_1', $warehouseLabels[0], PDO::PARAM_STR);
        $stmt->bindValue('warehouse_2', $warehouseLabels[1], PDO::PARAM_STR);
        $stmt->bindValue('warehouse_3', $warehouseLabels[2], PDO::PARAM_STR);
        $stmt->bindValue('warehouse_4', $warehouseLabels[3], PDO::PARAM_STR);
        $stmt->bindValue('warehouse_5', $warehouseLabels[4], PDO::PARAM_STR);
        $stmt->bindValue('warehouse_6', $warehouseLabels[5], PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return null;
        }

        $items = $this->attachSalesByYear([$row]);
        $items = $this->attachSupplierCosts($items);
        $items = $this->attachInventoryBlueprintMetrics($items);
        return $items[0] ?? null;
    }

    public function createProduct(int $mainId, int $userId, array $payload): array
    {
        $session = $this->generateSessionId();
        $status = $this->mapStatusToLegacy($payload['status'] ?? 'Active');
        $partNo = $this->strVal($payload['part_no'] ?? '');
        $category = $this->strVal($payload['category'] ?? '');
        $pdo = $this->db->pdo();
        $prefix = $this->strVal($payload['product_code_prefix'] ?? '');
        if ($prefix !== '') {
            // "Add New Code" with an existing prefix continues that prefix.
            $prefix = $this->findItemCodePrefix($prefix) ?? $prefix;
        } else {
            // A bare prefix sent as the item code still needs a running number.
            $prefix = $this->findItemCodePrefix($this->strVal($payload['item_code'] ?? '')) ?? '';
        }
        $lockName = null;

        // Reserve the prefix before opening a transaction. With MySQL's default
        // REPEATABLE READ isolation, a transaction that waits for GET_LOCK after
        // its first SELECT can retain a stale snapshot and reuse the last number.
        if ($prefix !== '') {
            $lockName = 'product-code:' . sha1($prefix);
            $lock = $pdo->prepare('SELECT GET_LOCK(:lock_name, 10)');
            $lock->execute(['lock_name' => $lockName]);
            if ((int) $lock->fetchColumn() !== 1) {
                throw new InvalidArgumentException('Could not reserve the next item code. Please try again.');
            }
        }

        try {
        $pdo->beginTransaction();
        if (!empty($payload['create_category'])) {
            if ($category === '') {
                throw new InvalidArgumentException('Enter a category name');
            }
            $insertCategory = $pdo->prepare('INSERT INTO tblproduct_group (lname, lstatus) VALUES (:name, 1)');
            $insertCategory->execute(['name' => $category]);
        }

        if ($prefix !== '') {
            $findPrefix = $pdo->prepare('SELECT lid FROM tblproduct_code WHERE lname = :name LIMIT 1');
            $findPrefix->execute(['name' => $prefix]);
            if ($findPrefix->fetchColumn() === false) {
                if (empty($payload['create_product_code_prefix'])) {
                    throw new InvalidArgumentException('Select a valid item code prefix');
                }
                $createPrefix = $pdo->prepare('INSERT INTO tblproduct_code (lname) VALUES (:name)');
                $createPrefix->execute(['name' => $prefix]);
            }

        }

            if ($prefix !== '') {
                $counter = $this->nextProductCodeNumber($pdo, $prefix);
                $itemCode = $prefix . $counter;
                $insertCounter = $pdo->prepare('INSERT INTO tblproduct_code_generator (lcode, lctr) VALUES (:code, :counter)');
                $insertCounter->execute(['code' => $prefix, 'counter' => $counter]);
            } else {
                // Keep compatibility for existing API clients that still send a complete item code.
                $itemCode = trim((string) ($payload['item_code'] ?? ''));
                if ($itemCode === '') {
                    throw new InvalidArgumentException('Select an item code prefix');
                }
            }

            $this->assertNoDuplicateCatalogProduct($mainId, $itemCode);

        $sql = <<<SQL
INSERT INTO tblinventory_item (
    lsession, lmain_id, litemcode, lproduct_code, ldescription, lpartno, loem_number, lbrand, lbarcode,
    lpcsperbox, lsize, lreorder_amt, lstatus, lproduct_group, lnickname, lholes, lreplenish,
    lopn_number, lapplication, llocation, lcylinder, lcog, lrecord_image, lrecord_image_position, lnot_inventory, linv_stat, ltrackable, ldateadded, laddedby
) VALUES (
    :lsession, :lmain_id, :litemcode, :lproduct_code, :ldescription, :lpartno, :loem_number, :lbrand, :lbarcode,
    :lpcsperbox, :lsize, :lreorder_amt, :lstatus, :lproduct_group, :lnickname, :lholes, :lreplenish,
    :lopn_number, :lapplication, :llocation, :lcylinder, :lcog, :lrecord_image, :lrecord_image_position, 0, 'On Stock', 'Yes', CURDATE(), :laddedby
)
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            'lsession' => $session,
            'lmain_id' => $mainId,
            'litemcode' => $itemCode,
            'lproduct_code' => $prefix !== '' ? $prefix : $this->strVal($payload['product_code'] ?? ''),
            'ldescription' => $this->strVal($payload['description'] ?? ''),
            'lpartno' => $partNo,
            'loem_number' => $this->strVal($payload['oem_no'] ?? ''),
            'lbrand' => $this->strVal($payload['brand'] ?? ''),
            'lbarcode' => $this->strVal($payload['barcode'] ?? ''),
            'lpcsperbox' => (int) ($payload['no_of_pieces_per_box'] ?? 0),
            'lsize' => $this->strVal($payload['size'] ?? ''),
            'lreorder_amt' => (int) ($payload['reorder_quantity'] ?? 0),
            'lstatus' => $status,
            'lproduct_group' => $category,
            'lnickname' => $this->strVal($payload['descriptive_inquiry'] ?? ''),
            'lholes' => $this->strVal($payload['no_of_holes'] ?? ''),
            'lreplenish' => (int) ($payload['replenish_quantity'] ?? 0),
            'lopn_number' => $this->strVal($payload['original_pn_no'] ?? ''),
            'lapplication' => $this->strVal($payload['application'] ?? ''),
            'llocation' => $this->strVal($payload['location'] ?? ''),
            'lcylinder' => $this->strVal($payload['no_of_cylinder'] ?? ''),
            'lcog' => (float) ($payload['cost'] ?? 0),
            'lrecord_image' => RecordImageValidator::normalize((string) ($payload['record_image'] ?? '')),
            'lrecord_image_position' => (string) ($payload['record_image_position'] ?? '50,50'),
            'laddedby' => $userId > 0 ? $userId : null,
        ]);

            $this->insertVipPrices($session, $payload);

            $suggestedItemId = (int) ($payload['suggested_inquiry_item_id'] ?? 0);
            $suggestedPartNo = $this->strVal($payload['suggested_part_no'] ?? '');
            if ($suggestedItemId > 0) {
                $linkInquiry = $pdo->prepare(<<<SQL
UPDATE tblinquiry_item i
INNER JOIN tblinquiry tr ON tr.lrefno = i.linq_refno
SET i.lpartno = :part_no
WHERE i.lid = :item_id AND tr.lmain_id = :main_id
SQL);
                $linkInquiry->execute(['part_no' => $partNo, 'item_id' => $suggestedItemId, 'main_id' => $mainId]);
            } elseif ($suggestedPartNo !== '') {
                $linkInquiry = $pdo->prepare(<<<SQL
UPDATE tblinquiry_item i
INNER JOIN tblinquiry tr ON tr.lrefno = i.linq_refno
SET i.lpartno = :part_no
WHERE i.lpartno = :suggested_part_no AND tr.lmain_id = :main_id
SQL);
                $linkInquiry->execute(['part_no' => $partNo, 'suggested_part_no' => $suggestedPartNo, 'main_id' => $mainId]);
            }

        $this->syncWarehouseStocks($mainId, $session, $payload, $userId);

            $pdo->commit();
            // tblsupplier_cost is a legacy MyISAM table in production. GTID
            // consistency rejects writes to it while this transaction has
            // already changed InnoDB tables, so persist supplier costs after
            // the transactional product row has committed.
            $this->syncSupplierCosts($mainId, $session, $itemCode, $partNo, $payload, $userId);
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        } finally {
            if ($lockName !== null) {
                $release = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
                $release->execute(['lock_name' => $lockName]);
            }
        }

        (new AuditTrailWriter($pdo))->write(
            $mainId,
            $userId,
            'Product Database',
            'Added product in inventory: Part No. ' . $partNo . ' Item Code ' . $itemCode,
            $session
        );

        $item = $this->getProductBySession($mainId, $session);
        return $item ?? ['id' => $session];
    }

    /**
     * Matches a typed value to a saved prefix, allowing the trailing dash to be
     * left out ("qk3" finds "QK3-").
     */
    private function findItemCodePrefix(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT lname FROM tblproduct_code WHERE lname IN (:exact, :dashed)
             ORDER BY CHAR_LENGTH(lname) ASC, lid ASC LIMIT 1'
        );
        $stmt->execute(['exact' => $value, 'dashed' => $value . '-']);
        $prefix = $stmt->fetchColumn();
        return $prefix === false ? null : (string) $prefix;
    }

    /** Finds the saved prefix of a complete, numbered item code such as QK3-216 or QKM2-001A. */
    private function findNumberedItemCodePrefix(string $itemCode): ?string
    {
        $stmt = $this->db->pdo()->prepare(<<<'SQL'
SELECT lname
FROM tblproduct_code
WHERE COALESCE(lname, '') <> ''
  AND LEFT(:item_code, CHAR_LENGTH(lname)) = lname
  AND SUBSTRING(:item_code_suffix, CHAR_LENGTH(lname) + 1) REGEXP '^[0-9]+[A-Za-z]*$'
ORDER BY CHAR_LENGTH(lname) DESC, lid ASC
LIMIT 1
SQL);
        $stmt->execute(['item_code' => $itemCode, 'item_code_suffix' => $itemCode]);
        $prefix = $stmt->fetchColumn();
        return $prefix === false ? null : (string) $prefix;
    }

    private function nextProductCodeNumber(PDO $pdo, string $prefix): int
    {
        // Legacy prefixes may have item codes before the generator table had rows.
        $counterStmt = $pdo->prepare(<<<'SQL'
SELECT COALESCE(NULLIF(GREATEST(
    COALESCE((SELECT MAX(lctr) FROM tblproduct_code_generator WHERE lcode = :generator_code), 0),
    COALESCE((
        SELECT MAX(CAST(SUBSTRING(litemcode, CHAR_LENGTH(lproduct_code) + 1) AS UNSIGNED))
        FROM tblinventory_item
        WHERE lproduct_code = :item_prefix
          AND LEFT(litemcode, CHAR_LENGTH(lproduct_code)) = lproduct_code
          AND SUBSTRING(litemcode, CHAR_LENGTH(lproduct_code) + 1) REGEXP '^[0-9]+$'
    ), 0)
), 0) + 1, :first_number)
SQL);
        $counterStmt->execute([
            'generator_code' => $prefix,
            'item_prefix' => $prefix,
            'first_number' => self::FIRST_ITEM_CODE_NUMBER,
        ]);
        return (int) $counterStmt->fetchColumn();
    }

    /** @return array{code_prefixes: array<int, array{id: int, name: string, next_item_code: string}>, price_groups: array<int, array{name: string, type: string}>} */
    public function getProductCreateOptions(int $mainId): array
    {
        $firstNumber = self::FIRST_ITEM_CODE_NUMBER;
        $stmt = $this->db->pdo()->query(<<<SQL
SELECT
    codes.lid AS id,
    COALESCE(codes.lname, '') AS name,
    CONCAT(codes.lname, COALESCE(NULLIF(GREATEST(
        COALESCE((
            SELECT MAX(generator.lctr)
            FROM tblproduct_code_generator generator
            WHERE generator.lcode = codes.lname
        ), 0),
        COALESCE((
            SELECT MAX(CAST(SUBSTRING(item.litemcode, CHAR_LENGTH(item.lproduct_code) + 1) AS UNSIGNED))
            FROM tblinventory_item item
            WHERE item.lproduct_code = codes.lname
              AND LEFT(item.litemcode, CHAR_LENGTH(item.lproduct_code)) = item.lproduct_code
              AND SUBSTRING(item.litemcode, CHAR_LENGTH(item.lproduct_code) + 1) REGEXP '^[0-9]+\$'
        ), 0)
    ), 0) + 1, {$firstNumber})) AS next_item_code
FROM tblproduct_code codes
WHERE COALESCE(codes.lname, '') <> ''
ORDER BY codes.lname ASC, codes.lid ASC
SQL);
        $groups = $this->db->pdo()->prepare(<<<'SQL'
SELECT lname AS name, COALESCE(ltype, 'Regular') AS type
FROM tblinv_pricegroup
WHERE lmainid = :main_id
ORDER BY lid ASC
SQL);
        $groups->execute(['main_id' => $mainId]);

        return [
            'code_prefixes' => $stmt->fetchAll(PDO::FETCH_ASSOC),
            'price_groups' => $groups->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    /**
     * Item codes identify catalog rows; part numbers may be shared by variants.
     */
    private function assertNoDuplicateCatalogProduct(int $mainId, string $itemCode): void
    {
        $conditions = [];
        $params = ['main_id' => $mainId];
        if ($itemCode !== '') {
            $conditions[] = 'litemcode = :item_code';
            $params['item_code'] = $itemCode;
        }
        if ($conditions === []) {
            return;
        }

        $matchSql = implode(' OR ', $conditions);
        $sql = <<<SQL
SELECT litemcode
FROM tblinventory_item
WHERE lmain_id = :main_id
  AND COALESCE(lnot_inventory, 0) = 0
  AND COALESCE(ldeleted, 0) = 0
  AND ({$matchSql})
LIMIT 1
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($existing === false) {
            return;
        }

        $existingCode = trim((string) ($existing['litemcode'] ?? ''));
        if ($itemCode !== '' && strcasecmp($existingCode, $itemCode) === 0) {
            throw new InvalidArgumentException(
                sprintf('A product with item code "%s" is already listed. Open the existing product instead of creating a duplicate.', $itemCode)
            );
        }
    }

    /**
     * @return array{item_code: string, product_code_prefix: string}|null
     */
    public function regenerateProductItemCode(int $mainId, string $productSession, string $prefix, int $userId): ?array
    {
        $prefix = trim($prefix);
        if ($prefix === '') {
            throw new InvalidArgumentException('Select an item code prefix');
        }

        $pdo = $this->db->pdo();
        $lockName = 'product-code:' . sha1($prefix);
        $lock = $pdo->prepare('SELECT GET_LOCK(:lock_name, 10)');
        $lock->execute(['lock_name' => $lockName]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new InvalidArgumentException('Could not reserve the next item code. Please try again.');
        }

        try {
            $pdo->beginTransaction();

            $prefixStmt = $pdo->prepare('SELECT lid FROM tblproduct_code WHERE lname = :name LIMIT 1');
            $prefixStmt->execute(['name' => $prefix]);
            if ($prefixStmt->fetchColumn() === false) {
                throw new InvalidArgumentException('Select a valid item code prefix');
            }

            $productStmt = $pdo->prepare(<<<'SQL'
SELECT litemcode
FROM tblinventory_item
WHERE lmain_id = :main_id
  AND lsession = :session
  AND COALESCE(lnot_inventory, 0) = 0
  AND COALESCE(ldeleted, 0) = 0
LIMIT 1
FOR UPDATE
SQL);
            $productStmt->execute(['main_id' => $mainId, 'session' => $productSession]);
            $currentItemCode = $productStmt->fetchColumn();
            if ($currentItemCode === false) {
                $pdo->rollBack();
                return null;
            }

            $counter = $this->nextProductCodeNumber($pdo, $prefix);
            $itemCode = $prefix . $counter;
            $duplicateStmt = $pdo->prepare(<<<'SQL'
SELECT 1
FROM tblinventory_item
WHERE lmain_id = :main_id
  AND lsession <> :session
  AND COALESCE(lnot_inventory, 0) = 0
  AND COALESCE(ldeleted, 0) = 0
  AND litemcode = :item_code
LIMIT 1
SQL);
            $duplicateStmt->execute([
                'main_id' => $mainId,
                'session' => $productSession,
                'item_code' => $itemCode,
            ]);
            if ($duplicateStmt->fetchColumn() !== false) {
                throw new InvalidArgumentException(sprintf('The generated item code "%s" is already in use. Please try again.', $itemCode));
            }

            $counterStmt = $pdo->prepare('INSERT INTO tblproduct_code_generator (lcode, lctr) VALUES (:code, :counter)');
            $counterStmt->execute(['code' => $prefix, 'counter' => $counter]);
            $update = $pdo->prepare(<<<'SQL'
UPDATE tblinventory_item
SET litemcode = :item_code,
    lproduct_code = :product_code
WHERE lmain_id = :main_id
  AND lsession = :session
  AND COALESCE(lnot_inventory, 0) = 0
  AND COALESCE(ldeleted, 0) = 0
LIMIT 1
SQL);
            $update->execute([
                'item_code' => $itemCode,
                'product_code' => $prefix,
                'main_id' => $mainId,
                'session' => $productSession,
            ]);
            if ($update->rowCount() !== 1) {
                throw new InvalidArgumentException('Product could not be updated. Please refresh and try again.');
            }

            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        } finally {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => $lockName]);
        }

        (new AuditTrailWriter($pdo))->write(
            $mainId,
            $userId,
            'Product Database',
            'Regenerated item code from ' . (string) $currentItemCode . ' to ' . $itemCode,
            $productSession
        );

        return ['item_code' => $itemCode, 'product_code_prefix' => $prefix];
    }

    public function updateProduct(int $mainId, string $productSession, array $payload): ?array
    {
        $existing = $this->getProductBySession($mainId, $productSession);
        if ($existing === null) {
            return null;
        }

        // Item codes always carry a running number: an unchanged code is left
        // alone, a prefix gets its next number, anything unnumbered is refused.
        $newCodePrefix = null;
        if (array_key_exists('item_code', $payload)) {
            $itemCode = $this->strVal($payload['item_code']);
            $currentCode = $this->strVal($existing['item_code'] ?? '');
            if ($itemCode === $currentCode) {
                unset($payload['item_code']);
            } elseif (($typedPrefix = $this->findItemCodePrefix($itemCode)) !== null) {
                // As in the old system, choosing the product's current prefix keeps its number.
                if ($this->findNumberedItemCodePrefix($currentCode) !== $typedPrefix) {
                    $newCodePrefix = $typedPrefix;
                }
                unset($payload['item_code']);
            } else {
                $codePrefix = $this->findNumberedItemCodePrefix($itemCode);
                if ($codePrefix === null) {
                    throw new InvalidArgumentException('Clear the item code and select an item code prefix to assign the next number.');
                }
                if (strcasecmp($itemCode, $currentCode) !== 0) {
                    $this->assertNoDuplicateCatalogProduct($mainId, $itemCode);
                }
            }
        }

        $sets = [];
        $params = [
            'main_id' => $mainId,
            'session' => $productSession,
        ];
        $map = [
            'part_no' => 'lpartno',
            'oem_no' => 'loem_number',
            'brand' => 'lbrand',
            'barcode' => 'lbarcode',
            'no_of_pieces_per_box' => 'lpcsperbox',
            'item_code' => 'litemcode',
            'description' => 'ldescription',
            'size' => 'lsize',
            'reorder_quantity' => 'lreorder_amt',
            'replenish_quantity' => 'lreplenish',
            'category' => 'lproduct_group',
            'descriptive_inquiry' => 'lnickname',
            'no_of_holes' => 'lholes',
            'original_pn_no' => 'lopn_number',
            'application' => 'lapplication',
            'location' => 'llocation',
            'no_of_cylinder' => 'lcylinder',
            'cost' => 'lcog',
            'record_image' => 'lrecord_image',
            'record_image_position' => 'lrecord_image_position',
        ];

        foreach ($map as $apiField => $dbField) {
            if (!array_key_exists($apiField, $payload)) {
                continue;
            }
            $paramName = 'p_' . $dbField;
            $sets[] = "{$dbField} = :{$paramName}";
            if (in_array($apiField, ['no_of_pieces_per_box', 'reorder_quantity', 'replenish_quantity'], true)) {
                $params[$paramName] = (int) $payload[$apiField];
            } elseif ($apiField === 'cost') {
                $params[$paramName] = (float) $payload[$apiField];
            } else {
                $params[$paramName] = $apiField === 'record_image'
                    ? RecordImageValidator::normalize((string) $payload[$apiField])
                    : $this->strVal($payload[$apiField]);
            }
        }

        if (array_key_exists('status', $payload)) {
            $sets[] = 'lstatus = :p_lstatus';
            $params['p_lstatus'] = $this->mapStatusToLegacy($payload['status']);
        }

        if (isset($codePrefix)) {
            $sets[] = 'lproduct_code = :p_lproduct_code';
            $params['p_lproduct_code'] = $codePrefix;
        }

        if ($newCodePrefix !== null) {
            $assigned = $this->regenerateProductItemCode($mainId, $productSession, $newCodePrefix, (int) ($payload['user_id'] ?? 0));
            if ($assigned === null) {
                return null;
            }
            $payload['item_code'] = $assigned['item_code'];
        }

        if (count($sets) > 0) {
            $sql = 'UPDATE tblinventory_item SET ' . implode(', ', $sets) . ' WHERE lmain_id = :main_id AND lsession = :session AND COALESCE(ldeleted, 0) = 0 LIMIT 1';
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute($params);
        }

        $userId = (int) ($payload['user_id'] ?? 0);
        if (array_key_exists('record_image', $payload) && (string) ($payload['record_image'] ?? '') !== (string) ($existing['record_image'] ?? '')) {
            (new AuditTrailWriter($this->db->pdo()))->write(
                $mainId,
                $userId,
                'Product Database',
                trim((string) ($payload['record_image'] ?? '')) === '' ? 'Remove Record Image' : 'Update Record Image',
                $productSession
            );
        }
        $this->syncPrices($mainId, $productSession, $payload, $userId);
        $this->syncSupplierCosts(
            $mainId,
            $productSession,
            $this->strVal($payload['item_code'] ?? $existing['item_code'] ?? ''),
            $this->strVal($payload['part_no'] ?? $existing['part_no'] ?? ''),
            $payload,
            $userId
        );
        $this->syncWarehouseStocks($mainId, $productSession, $payload, $userId);

        return $this->getProductBySession($mainId, $productSession);
    }

    public function bulkUpdateProducts(int $mainId, array $ids, array $updates): array
    {
        $updated = 0;
        foreach ($ids as $id) {
            $session = trim((string) $id);
            if ($session === '') {
                continue;
            }
            $row = $this->updateProduct($mainId, $session, $updates);
            if ($row !== null) {
                $updated++;
            }
        }

        return [
            'updated_count' => $updated,
            'requested_count' => count($ids),
        ];
    }

    public function deleteProduct(int $mainId, string $productSession): bool
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'UPDATE tblinventory_item
                 SET lstatus = 0,
                     lnot_inventory = 1,
                     ldeleted = 1,
                     ldeleted_at = NOW(),
                     ldeleted_by = NULL,
                     ldelete_reason = ""
                 WHERE lmain_id = ? AND lsession = ? AND COALESCE(ldeleted, 0) = 0 LIMIT 1'
            );
            $stmt->execute([$mainId, $productSession]);
            $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * @return string[]
     */
    private function getWarehouseLabels(int $mainId): array
    {
        $sql = <<<SQL
SELECT b.lname, MIN(b.lid) AS min_lid
FROM tblbranch b
WHERE COALESCE(b.lstatus, 1) = 1
  AND (
      CAST(COALESCE(b.lmain_id, '') AS CHAR) = CAST(:main_id AS CHAR)
      OR COALESCE(b.lmain_id, '') = ''
  )
GROUP BY b.lname
ORDER BY min_lid ASC
LIMIT 6
SQL;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(['main_id' => $mainId]);
        $names = array_values(array_filter(array_map(
            static fn(array $row): string => trim((string) ($row['lname'] ?? '')),
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        )));

        $defaults = ['WH1', 'WH2', 'WH3', 'WH4', 'WH5', 'WH6'];
        $labels = [];
        for ($i = 0; $i < 6; $i++) {
            $labels[] = $names[$i] ?? $defaults[$i];
        }
        return $labels;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function attachSalesByYear(array $rows): array
    {
        if (count($rows) === 0) {
            return $rows;
        }

        $sessions = [];
        foreach ($rows as $row) {
            $session = trim((string) ($row['legacy_session'] ?? $row['id'] ?? ''));
            if ($session !== '') {
                $sessions[] = $session;
            }
        }

        if (count($sessions) === 0) {
            return $rows;
        }

        $salesMap = $this->getSalesByYearForSessions(array_values(array_unique($sessions)));
        foreach ($rows as &$row) {
            $session = trim((string) ($row['legacy_session'] ?? $row['id'] ?? ''));
            $row['sales_by_year'] = $salesMap[$session] ?? [];
        }
        unset($row);

        return $rows;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function attachSupplierCosts(array $rows): array
    {
        if (count($rows) === 0) {
            return $rows;
        }

        $sessions = array_values(array_unique(array_filter(array_map(
            static fn(array $row): string => trim((string) ($row['legacy_session'] ?? $row['id'] ?? '')),
            $rows
        ))));
        if (count($sessions) === 0) {
            return $rows;
        }

        $placeholders = implode(',', array_fill(0, count($sessions), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT
                CAST(sc.litemsession AS CHAR) AS item_session,
                CAST(sc.lsupplier_id AS CHAR) AS supplier_id,
                COALESCE(NULLIF(s.lname, ''), NULLIF(sc.lsupplier_name, ''), '-') AS supplier_code,
                COALESCE(NULLIF(s.lcompany, ''), NULLIF(s.lsupplier_remark, ''), NULLIF(sc.lsupplier_name, ''), '-') AS supplier_name,
                CAST(COALESCE(sc.lcost, 0) AS DECIMAL(15,2)) AS cost,
                CAST(COALESCE(s.lstatus, 1) AS SIGNED) AS supplier_status,
                sc.ldate_created AS cost_updated_at
             FROM tblsupplier_cost sc
             LEFT JOIN tblsupplier s ON CAST(s.lid AS CHAR) = CAST(sc.lsupplier_id AS CHAR)
             WHERE sc.litemsession IN ({$placeholders})
             ORDER BY sc.litemsession ASC, sc.lcost ASC, sc.lid DESC"
        );
        $stmt->execute($sessions);

        $costsBySession = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cost) {
            $session = trim((string) ($cost['item_session'] ?? ''));
            if ($session === '') {
                continue;
            }
            $rank = count($costsBySession[$session] ?? []) + 1;
            $isBlacklisted = (int) ($cost['supplier_status'] ?? 1) !== 1;
            $costsBySession[$session][] = [
                'supplier_id' => (string) ($cost['supplier_id'] ?? ''),
                'supplier_code' => (string) ($cost['supplier_code'] ?? ''),
                'supplier_name' => (string) ($cost['supplier_name'] ?? ''),
                'cost' => (float) ($cost['cost'] ?? 0),
                'rank' => $rank,
                'status' => $isBlacklisted
                    ? 'Recommended for Blacklisted'
                    : ($rank <= 2 ? "Preferred Supplier {$rank}" : ''),
                'is_blacklisted' => $isBlacklisted,
                'cost_updated_at' => (string) ($cost['cost_updated_at'] ?? ''),
            ];
        }

        foreach ($rows as &$row) {
            $session = trim((string) ($row['legacy_session'] ?? $row['id'] ?? ''));
            $row['supplier_costs'] = $costsBySession[$session] ?? [];
        }
        unset($row);

        return $rows;
    }

    /**
     * Adds the non-editable operational values used by the Parts Inventory blueprint.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function attachInventoryBlueprintMetrics(array $rows): array
    {
        if (count($rows) === 0) {
            return $rows;
        }

        $sessions = array_values(array_unique(array_filter(array_map(
            static fn(array $row): string => trim((string) ($row['legacy_session'] ?? $row['id'] ?? '')),
            $rows
        ))));
        if (count($sessions) === 0) {
            return $rows;
        }

        $placeholders = implode(',', array_fill(0, count($sessions), '?'));
        $pdo = $this->db->pdo();
        $receiveCreatedAtSql = ReferenceDateSql::createdAt('lg.lrefno');
        $receiveCreatedAtSourceSql = ReferenceDateSql::createdAtSource('lg.lrefno');
        $receiveDocumentDateSql = ReceivingDateSql::documentDate('rr');
        $receiveBackdatedSql = ReferenceDateSql::isBackdated($receiveDocumentDateSql, $receiveCreatedAtSql);

        $receiveStmt = $pdo->prepare(
            "SELECT CAST(lg.linvent_id AS CHAR) AS item_session,
                    CAST(COALESCE(lg.lin, 0) AS DECIMAL(15,2)) AS receive_quantity,
                    " . ReceivingDateSql::effectiveDate('lg', 'rr') . " AS receive_date,
                    COALESCE(rr.lpurchaseno, '') AS receive_reference,
                    COALESCE(lg.lrefno, '') AS receive_reference_id,
                    " . $receiveCreatedAtSql . " AS receive_created_at,
                    " . $receiveCreatedAtSourceSql . " AS receive_created_at_source,
                    " . $receiveBackdatedSql . " AS receive_is_backdated,
                    COALESCE(rr.ltransaction_status, '') AS receive_status
             FROM tblinventory_logs lg
             LEFT JOIN tblinventory_item receive_item ON receive_item.lsession = lg.linvent_id
             LEFT JOIN tblpurchase_order rr
               ON rr.lrefno = lg.lrefno
              AND CAST(COALESCE(rr.lmain_id, 0) AS SIGNED) = CAST(COALESCE(receive_item.lmain_id, 0) AS SIGNED)
             WHERE lg.linvent_id IN ({$placeholders})
               AND lg.ltransaction_type = 'Receiving'
               AND COALESCE(lg.lin, 0) > 0
             ORDER BY lg.linvent_id ASC, receive_date IS NULL ASC, receive_date DESC, lg.lid DESC"
        );
        $receiveStmt->execute($sessions);
        $receives = [];
        foreach ($receiveStmt->fetchAll(PDO::FETCH_ASSOC) as $receive) {
            $session = trim((string) ($receive['item_session'] ?? ''));
            if ($session === '' || isset($receives[$session])) {
                continue;
            }
            $receives[$session] = [
                'quantity' => (float) ($receive['receive_quantity'] ?? 0),
                'date' => (string) ($receive['receive_date'] ?? ''),
                'reference' => (string) ($receive['receive_reference'] ?? ''),
                'reference_id' => (string) ($receive['receive_reference_id'] ?? ''),
                'created_at' => (string) ($receive['receive_created_at'] ?? ''),
                'created_at_source' => (string) ($receive['receive_created_at_source'] ?? ''),
                'is_backdated' => $receive['receive_is_backdated'] === null ? null : (int) $receive['receive_is_backdated'],
                'status' => (string) ($receive['receive_status'] ?? ''),
            ];
        }

        $incidentStmt = $pdo->prepare(
            "SELECT CAST(itm.lsession AS CHAR) AS item_session, COUNT(DISTINCT iri.id) AS report_count,
                    COUNT(DISTINCT CASE WHEN ir.subject = 'factory_defect' AND ir.approval_status <> 'rejected'
                                        THEN ir.id END) AS factory_defect_count
             FROM tblinventory_item itm
             LEFT JOIN incident_report_items iri
               ON iri.main_id = itm.lmain_id
              AND iri.created_at >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
              AND (
                    iri.product_id = itm.lsession
                 OR (COALESCE(iri.item_code, '') <> '' AND iri.item_code = itm.litemcode)
                 OR (COALESCE(iri.part_no, '') <> '' AND iri.part_no = itm.lpartno)
              )
             LEFT JOIN incident_reports ir
               ON ir.main_id = iri.main_id AND ir.id = iri.incident_report_id
             WHERE itm.lsession IN ({$placeholders})
             GROUP BY itm.lsession"
        );
        $incidentStmt->execute($sessions);
        $incidents = [];
        $factoryDefects = [];
        foreach ($incidentStmt->fetchAll(PDO::FETCH_ASSOC) as $incident) {
            $incidents[(string) $incident['item_session']] = (int) ($incident['report_count'] ?? 0);
            // Case 189: incident reports with the "Factory defect" subject (disapproved ones excluded).
            $factoryDefects[(string) $incident['item_session']] = (int) ($incident['factory_defect_count'] ?? 0);
        }

        $returnStmt = $pdo->prepare(
            "SELECT CAST(itm.lsession AS CHAR) AS item_session,
                    COUNT(DISTINCT CASE WHEN cm.lid IS NOT NULL THEN cri.lid END) AS report_count
             FROM tblinventory_item itm
             LEFT JOIN tblcredit_return_item cri
               ON cri.linv_refno = itm.lsession
               OR cri.litem_refno = itm.lsession
               OR (COALESCE(cri.litemcode, '') <> '' AND cri.litemcode = itm.litemcode)
             LEFT JOIN tblcredit_memo cm
               ON cm.lrefno = cri.lrefno
              AND cm.ldatetime >= DATE_SUB(NOW(), INTERVAL 12 MONTH)
             WHERE itm.lsession IN ({$placeholders})
             GROUP BY itm.lsession"
        );
        $returnStmt->execute($sessions);
        $returns = [];
        foreach ($returnStmt->fetchAll(PDO::FETCH_ASSOC) as $return) {
            $returns[(string) $return['item_session']] = (int) ($return['report_count'] ?? 0);
        }

        foreach ($rows as &$row) {
            $session = trim((string) ($row['legacy_session'] ?? $row['id'] ?? ''));
            $lastReceive = $receives[$session] ?? ['quantity' => 0, 'date' => ''];

            $row['last_receive_quantity'] = (float) ($lastReceive['quantity'] ?? 0);
            $row['last_receive_date'] = (string) ($lastReceive['date'] ?? '');
            $row['last_receive_reference'] = (string) ($lastReceive['reference'] ?? '');
            $row['last_receive_reference_id'] = (string) ($lastReceive['reference_id'] ?? '');
            $row['last_receive_created_at'] = (string) ($lastReceive['created_at'] ?? '');
            $row['last_receive_created_at_source'] = (string) ($lastReceive['created_at_source'] ?? '');
            $row['last_receive_is_backdated'] = $lastReceive['is_backdated'] ?? null;
            $row['last_receive_status'] = (string) ($lastReceive['status'] ?? '');
            $row['incident_report_count'] = $incidents[$session] ?? 0;
            $row['factory_defect_count'] = $factoryDefects[$session] ?? 0;
            $row['return_report_count'] = $returns[$session] ?? 0;
        }
        unset($row);

        return $rows;
    }

    /**
     * @param array<int, string> $itemSessions
     * @return array<string, array<string, int>>
     */
    private function getSalesByYearForSessions(array $itemSessions): array
    {
        if (count($itemSessions) === 0) {
            return [];
        }

        $years = $this->getProductDatabaseSalesYears();
        $emptyYearMap = array_fill_keys($years, 0);
        $map = [];
        foreach ($itemSessions as $session) {
            $trimmed = trim((string) $session);
            if ($trimmed === '') {
                continue;
            }
            $map[$trimmed] = $emptyYearMap;
        }

        $placeholders = implode(',', array_fill(0, count($itemSessions), '?'));
        $sql = <<<SQL
SELECT
    sales.item_session,
    sales.sales_year,
    SUM(sales.sold_quantity) AS total_sold
FROM (
    SELECT
        COALESCE(inv_session.lsession, inv_item_ref.lsession, inv_item_id.lsession, inv_code.lsession) AS item_session,
        YEAR(inv.ldate) AS sales_year,
        SUM(COALESCE(ii.lqty, 0)) AS sold_quantity
    FROM tblinvoice_list inv
    INNER JOIN tblinvoice_itemrec ii
      ON ii.linvoice_refno = inv.lrefno
    LEFT JOIN tblinventory_item inv_session
      ON inv_session.lmain_id = inv.lmain_id
     AND COALESCE(ii.linv_refno, '') <> ''
     AND ii.linv_refno = CAST(inv_session.lsession AS CHAR)
    LEFT JOIN tblinventory_item inv_item_ref
      ON inv_session.lsession IS NULL
     AND inv_item_ref.lmain_id = inv.lmain_id
     AND COALESCE(ii.litem_refno, '') <> ''
     AND ii.litem_refno = CAST(inv_item_ref.lsession AS CHAR)
    LEFT JOIN tblinventory_item inv_item_id
      ON inv_session.lsession IS NULL
     AND inv_item_ref.lsession IS NULL
     AND inv_item_id.lmain_id = inv.lmain_id
     AND COALESCE(ii.litemid, '') <> ''
     AND ii.litemid = CAST(inv_item_id.lid AS CHAR)
    LEFT JOIN tblinventory_item inv_code
      ON inv_session.lsession IS NULL
     AND inv_item_ref.lsession IS NULL
     AND inv_item_id.lsession IS NULL
     AND inv_code.lmain_id = inv.lmain_id
     AND COALESCE(TRIM(ii.litemcode), '') <> ''
     AND ii.litemcode = inv_code.litemcode
    WHERE inv.lstatus IS NOT NULL
      AND LOWER(inv.lstatus) NOT IN ('cancelled', 'canceled')
      AND YEAR(inv.ldate) BETWEEN 2013 AND YEAR(CURRENT_DATE())
      AND COALESCE(inv_session.lsession, inv_item_ref.lsession, inv_item_id.lsession, inv_code.lsession) IN ({$placeholders})
    GROUP BY item_session, YEAR(inv.ldate)

    UNION ALL

    SELECT
        COALESCE(dr_session.lsession, dr_item_ref.lsession, dr_item_id.lsession, dr_code.lsession) AS item_session,
        YEAR(dr.ldate) AS sales_year,
        SUM(COALESCE(dri.lqty, 0)) AS sold_quantity
    FROM tbldelivery_receipt dr
    INNER JOIN tbldelivery_receipt_items dri
      ON dri.lor_refno = dr.lrefno
    LEFT JOIN tblinventory_item dr_session
      ON dr_session.lmain_id = dr.lmain_id
     AND COALESCE(dri.linv_refno, '') <> ''
     AND dri.linv_refno = CAST(dr_session.lsession AS CHAR)
    LEFT JOIN tblinventory_item dr_item_ref
      ON dr_session.lsession IS NULL
     AND dr_item_ref.lmain_id = dr.lmain_id
     AND COALESCE(dri.litem_refno, '') <> ''
     AND dri.litem_refno = CAST(dr_item_ref.lsession AS CHAR)
    LEFT JOIN tblinventory_item dr_item_id
      ON dr_session.lsession IS NULL
     AND dr_item_ref.lsession IS NULL
     AND dr_item_id.lmain_id = dr.lmain_id
     AND COALESCE(dri.litemid, '') <> ''
     AND dri.litemid = CAST(dr_item_id.lid AS CHAR)
    LEFT JOIN tblinventory_item dr_code
      ON dr_session.lsession IS NULL
     AND dr_item_ref.lsession IS NULL
     AND dr_item_id.lsession IS NULL
     AND dr_code.lmain_id = dr.lmain_id
     AND COALESCE(TRIM(dri.litemcode), '') <> ''
     AND dri.litemcode = dr_code.litemcode
    WHERE dr.lstatus IS NOT NULL
      AND LOWER(dr.lstatus) NOT IN ('cancelled', 'canceled')
      AND YEAR(dr.ldate) BETWEEN 2013 AND YEAR(CURRENT_DATE())
      AND COALESCE(dr.lcustomer_name, '') NOT IN ('TRANSFER TO ITALY A', 'MISSING STOCKS', 'TRANSR')
      AND COALESCE(dr.lcustomer_name, '') NOT LIKE '%TRANSFER%'
      AND COALESCE(dr_session.lsession, dr_item_ref.lsession, dr_item_id.lsession, dr_code.lsession) IN ({$placeholders})
    GROUP BY item_session, YEAR(dr.ldate)
) sales
GROUP BY sales.item_session, sales.sales_year
ORDER BY sales.sales_year DESC
SQL;

        $sessions = array_values($itemSessions);
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(array_merge($sessions, $sessions));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $session = trim((string) ($row['item_session'] ?? ''));
            $year = trim((string) ($row['sales_year'] ?? ''));
            if ($session === '' || $year === '' || $year === '0' || !isset($map[$session][$year])) {
                continue;
            }

            $map[$session][$year] = (int) ($row['total_sold'] ?? 0);
        }

        return $map;
    }

    /**
     * @return array<int, string>
     */
    private function getProductDatabaseSalesYears(): array
    {
        $currentYear = (int) date('Y');
        $years = [];

        for ($year = $currentYear; $year >= 2013; $year--) {
            $years[] = (string) $year;
        }

        return $years;
    }

    private function mapStatusToLegacy(mixed $status): int
    {
        $value = strtolower(trim((string) $status));
        return match ($value) {
            'active' => 1,
            'inactive' => 0,
            'discontinued' => 2,
            default => 1,
        };
    }

    private function syncPrices(int $mainId, string $productSession, array $payload, int $userId): void
    {
        $mapping = [
            'price_aa' => 'AAA',
            'price_bb' => 'ABB',
            'price_cc' => 'ACC',
            'price_dd' => 'ADD',
            'price_baa' => 'BAA',
            'price_bbb' => 'BBB',
            'price_bcc' => 'BCC',
            'price_bdd' => 'BDD',
            'price_vip1' => 'VIP 1',
            'price_vip2' => 'VIP2',
            'price_vip3' => 'VIP3',
        ];

        if (!array_key_exists('price_group_amounts', $payload)) {
            foreach ($mapping as $field => $groupName) {
                if (!array_key_exists($field, $payload)) {
                    continue;
                }
                $amount = (float) ($payload[$field] ?? 0);
                $this->upsertPriceGroup($mainId, $productSession, $groupName, $amount, $userId);
            }
        }

        $customPrices = is_array($payload['price_group_amounts'] ?? null) ? $payload['price_group_amounts'] : [];
        if ($customPrices !== []) {
            $configured = $this->db->pdo()->prepare(
                'SELECT lname FROM tblinv_pricegroup WHERE lmainid = :main_id'
            );
            $configured->execute(['main_id' => $mainId]);
            $allowedNames = array_fill_keys(array_map('strval', $configured->fetchAll(PDO::FETCH_COLUMN)), true);
            foreach ($customPrices as $name => $amount) {
                $groupName = trim((string) $name);
                if ($groupName === '' || !isset($allowedNames[$groupName])) {
                    continue;
                }
                $this->upsertPriceGroup($mainId, $productSession, $groupName, (float) $amount, $userId);
            }
        }
    }

    /** Store the three supported VIP prices for a newly created catalog product. */
    private function insertVipPrices(string $productSession, array $payload): void
    {
        $insert = $this->db->pdo()->prepare(
            'INSERT INTO tblinventory_price (linv_refno, lprice_name, lprice_amt) VALUES (:session, :name, :amount)'
        );
        foreach ([
            'price_vip1' => 'VIP 1',
            'price_vip2' => 'VIP2',
            'price_vip3' => 'VIP3',
        ] as $field => $groupName) {
            $insert->execute([
                'session' => $productSession,
                'name' => $groupName,
                'amount' => (float) ($payload[$field] ?? 0),
            ]);
        }
    }

    private function syncSupplierCosts(
        int $mainId,
        string $productSession,
        string $itemCode,
        string $partNo,
        array $payload,
        int $userId
    ): void {
        if (!array_key_exists('supplier_costs', $payload) || !is_array($payload['supplier_costs'])) {
            return;
        }

        $pdo = $this->db->pdo();
        $targetProducts = [[
            'session' => $productSession,
            'item_code' => $itemCode,
            'part_no' => $partNo,
        ]];
        if (!empty($payload['apply_cost_to_all_part_no']) && $partNo !== '') {
            $targets = $pdo->prepare(
                'SELECT CAST(lsession AS CHAR) AS session, litemcode AS item_code, lpartno AS part_no
                 FROM tblinventory_item
                 WHERE lmain_id = :main_id AND lpartno = :part_no AND COALESCE(lnot_inventory, 0) = 0 AND COALESCE(ldeleted, 0) = 0'
            );
            $targets->execute([
                'main_id' => $mainId,
                'part_no' => $partNo,
            ]);
            $targetProducts = $targets->fetchAll(PDO::FETCH_ASSOC);
        }

        $delete = $pdo->prepare(
            'DELETE FROM tblsupplier_cost WHERE lmainid = :main_id AND litemsession = :session'
        );
        $insert = $pdo->prepare(
            'INSERT INTO tblsupplier_cost
                (lmainid, luserid, ldate_created, lsupplier_id, lsupplier_name, litemsession, litemcode, lpartno, lcost)
             VALUES
                (:main_id, :user_id, NOW(), :supplier_id, :supplier_name, :session, :item_code, :part_no, :cost)'
        );

        foreach ($targetProducts as $targetProduct) {
            $targetSession = trim((string) ($targetProduct['session'] ?? ''));
            if ($targetSession === '') {
                continue;
            }
            $delete->execute([
                'main_id' => $mainId,
                'session' => $targetSession,
            ]);

            foreach ($payload['supplier_costs'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $supplierId = trim((string) ($row['supplier_id'] ?? ''));
                if ($supplierId === '') {
                    continue;
                }
                $insert->execute([
                    'main_id' => $mainId,
                    'user_id' => $userId > 0 ? $userId : null,
                    'supplier_id' => $supplierId,
                    'supplier_name' => trim((string) ($row['supplier_name'] ?? '')),
                    'session' => $targetSession,
                    'item_code' => trim((string) ($targetProduct['item_code'] ?? '')),
                    'part_no' => trim((string) ($targetProduct['part_no'] ?? '')),
                    'cost' => (float) ($row['cost'] ?? 0),
                ]);
            }
        }
    }

    private function upsertPriceGroup(int $mainId, string $productSession, string $groupName, float $amount, int $userId): void
    {
        $pdo = $this->db->pdo();
        $find = $pdo->prepare(
            'SELECT lid, lprice_amt FROM tblinventory_price WHERE linv_refno = :session AND lprice_name = :group_name ORDER BY lid DESC LIMIT 1'
        );
        $find->execute([
            'session' => $productSession,
            'group_name' => $groupName,
        ]);
        $row = $find->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            $oldAmount = (float) ($row['lprice_amt'] ?? 0);
            if (abs($oldAmount - $amount) < 0.00001) {
                return;
            }

            $update = $pdo->prepare(
                'UPDATE tblinventory_price SET lprice_amt_old = :old, lprice_amt = :new WHERE lid = :id'
            );
            $update->execute([
                'old' => (string) $oldAmount,
                'new' => (string) $amount,
                'id' => (int) $row['lid'],
            ]);
            $this->recordPriceHistory($mainId, $productSession, $groupName, $oldAmount, $amount, $userId);
            return;
        }

        $insert = $pdo->prepare(
            'INSERT INTO tblinventory_price (lrefno, linv_refno, lprice_name, lprice_amt, lprice_amt_old) VALUES (:refno, :session, :group_name, :amount, :old)'
        );
        $insert->execute([
            'refno' => $this->generateSessionId(),
            'session' => $productSession,
            'group_name' => $groupName,
            'amount' => (string) $amount,
            'old' => '0',
        ]);
        if (abs($amount) >= 0.00001) {
            $this->recordPriceHistory($mainId, $productSession, $groupName, 0, $amount, $userId);
        }
    }

    private function recordPriceHistory(int $mainId, string $productSession, string $groupName, float $oldAmount, float $newAmount, int $userId): void
    {
        $history = $this->db->pdo()->prepare(
            'INSERT INTO tblinventory_price_history
             (lmain_id, linv_refno, lprice_name, lprice_amt_old, lprice_amt_new, lupdated_at, lupdated_by)
             VALUES (:main_id, :session, :group_name, :old_amount, :new_amount, NOW(), :updated_by)'
        );
        $history->execute([
            'main_id' => $mainId,
            'session' => $productSession,
            'group_name' => $groupName,
            'old_amount' => $oldAmount,
            'new_amount' => $newAmount,
            'updated_by' => $userId > 0 ? $userId : null,
        ]);
    }

    private function syncWarehouseStocks(int $mainId, string $productSession, array $payload, int $userId): void
    {
        $labels = $this->getWarehouseLabels($mainId);
        $fieldMap = [
            'stock_wh1' => $labels[0],
            'stock_wh2' => $labels[1],
            'stock_wh3' => $labels[2],
            'stock_wh4' => $labels[3],
            'stock_wh5' => $labels[4],
            'stock_wh6' => $labels[5],
        ];

        foreach ($fieldMap as $field => $warehouse) {
            if (!array_key_exists($field, $payload)) {
                continue;
            }
            $target = (float) ($payload[$field] ?? 0);
            $this->syncSingleWarehouseStock($productSession, $warehouse, $target, $userId);
        }
    }

    private function syncSingleWarehouseStock(string $productSession, string $warehouse, float $targetStock, int $userId): void
    {
        $pdo = $this->db->pdo();

        $currStmt = $pdo->prepare(
            'SELECT COALESCE(SUM(COALESCE(lin,0) - COALESCE(lout,0)), 0) AS qty FROM tblinventory_logs WHERE linvent_id = :session AND lwarehouse = :warehouse'
        );
        $currStmt->execute([
            'session' => $productSession,
            'warehouse' => $warehouse,
        ]);
        $current = (float) ($currStmt->fetchColumn() ?: 0);
        $diff = $targetStock - $current;

        if (abs($diff) < 0.0001) {
            return;
        }

        $itemStmt = $pdo->prepare(
            'SELECT litemcode, lpartno FROM tblinventory_item WHERE lsession = :session LIMIT 1'
        );
        $itemStmt->execute(['session' => $productSession]);
        $item = $itemStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $in = $diff > 0 ? (int) round(abs($diff)) : 0;
        $out = $diff < 0 ? (int) round(abs($diff)) : 0;
        $statusLog = $diff >= 0 ? '+' : '-';

        $insert = $pdo->prepare(
            'INSERT INTO tblinventory_logs (linvent_id, lin, lout, ltotal, ldateadded, lprocess_by, lstatus_logs, lnote, linventory_id, lrefno, lwarehouse, ltransaction_type, litemcode, lpartno)
             VALUES (:session, :lin, :lout, :ltotal, NOW(), :process_by, :status_logs, :note, :inventory_id, :refno, :warehouse, :transaction_type, :itemcode, :partno)'
        );
        $insert->execute([
            'session' => $productSession,
            'lin' => $in,
            'lout' => $out,
            'ltotal' => (int) round(abs($diff)),
            'process_by' => $userId > 0 ? (string) $userId : '',
            'status_logs' => $statusLog,
            'note' => 'API Product Stock Sync',
            'inventory_id' => $productSession,
            'refno' => $this->generateSessionId(),
            'warehouse' => $warehouse,
            'transaction_type' => 'API Product Sync',
            'itemcode' => (string) ($item['litemcode'] ?? ''),
            'partno' => (string) ($item['lpartno'] ?? ''),
        ]);
    }

    private function generateSessionId(): string
    {
        return (string) (time() . random_int(100000, 999999));
    }

    private function strVal(mixed $value): string
    {
        return trim((string) ($value ?? ''));
    }
}
