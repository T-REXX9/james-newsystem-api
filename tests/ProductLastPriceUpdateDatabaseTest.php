<?php

declare(strict_types=1);

// Real MySQL regression in a disposable local database; no business rows are changed.
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Config;
use App\Database;
use App\Controllers\ProductController;
use App\Repositories\ProductRepository;

$source = app_config();
if ($source->appEnv !== 'local') {
    throw new RuntimeException('This database regression may run only in local');
}
$databaseName = 'codex_product_price_test_' . bin2hex(random_bytes(5));
$config = new Config('local', true, '*', $source->authSecret, 3600, $source->dbHost, $source->dbPort, $databaseName, $source->dbUser, $source->dbPass);
$admin = (new Database($source))->pdo();
$admin->exec("CREATE DATABASE `{$databaseName}`");
$passed = 0;
$assert = static function (bool $ok, string $label) use (&$passed): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    $passed++;
    echo 'PASS: ', $label, "\n";
};

try {
    $db = new Database($config);
    $pdo = $db->pdo();
    $sourceName = str_replace('`', '``', $source->dbName);
    foreach ([
        'tblinventory_item', 'tblinventory_price', 'tblinventory_price_history',
        'tblinventory_logs', 'tblsupplier_cost', 'tblsupplier', 'tblbranch',
        'tblcategory', 'tblbrand', 'tblitem_location', 'tblinv_pricegroup',
        'tblinvoice_list', 'tblinvoice_itemrec', 'tbldelivery_receipt',
        'tbldelivery_receipt_items', 'tblpurchase_order', 'incident_report_items',
        'tblcredit_memo', 'tblcredit_return_item',
    ] as $table) {
        $pdo->exec("CREATE TABLE `{$table}` LIKE `{$sourceName}`.`{$table}`");
    }
    $insert = static function (string $table, array $values) use ($pdo): void {
        foreach ($pdo->query("SHOW COLUMNS FROM {$table}") as $column) {
            $name = $column['Field'];
            if (array_key_exists($name, $values) || $column['Null'] === 'YES' || $column['Default'] !== null || str_contains($column['Extra'], 'auto_increment')) {
                continue;
            }
            $type = strtolower($column['Type']);
            $values[$name] = preg_match('/int|decimal|float|double|bit/', $type) ? 0 : (str_contains($type, 'date') ? '2026-01-01' : '');
            if (preg_match("/^enum\('([^']+)'/", $type, $match)) {
                $values[$name] = $match[1];
            }
        }
        $sql = 'INSERT INTO ' . $table . ' (`' . implode('`,`', array_keys($values)) . '`) VALUES (' . implode(',', array_fill(0, count($values), '?')) . ')';
        $pdo->prepare($sql)->execute(array_values($values));
    };

    $mainId = 900001;
    $priceDate = '2026-11-15 10:30:00';
    $cases = [
        'NO-SUPPLIER' => [$priceDate, null],
        'OLDER-COST' => [$priceDate, '2026-11-01 09:00:00'],
        'NEWER-COST' => [$priceDate, '2026-11-30 09:00:00'],
        'COST-ONLY' => ['', '2026-11-30 09:00:00'],
        'NO-HISTORY' => ['', null],
    ];
    foreach ($cases as $session => [$expectedDate, $costDate]) {
        $insert('tblinventory_item', [
            'lmain_id' => $mainId, 'lsession' => $session, 'litemcode' => $session,
            'lpartno' => $session, 'lstatus' => 1, 'lnot_inventory' => 0, 'ldeleted' => 0,
        ]);
        $insert('tblinventory_price', ['linv_refno' => $session, 'lprice_name' => 'VIP 1', 'lprice_amt' => 100]);
        if ($expectedDate !== '') {
            foreach (['2026-11-10 08:00:00', $expectedDate] as $historyDate) {
                $insert('tblinventory_price_history', [
                    'lmain_id' => $mainId, 'linv_refno' => $session, 'lprice_name' => 'VIP 1',
                    'lprice_amt_old' => 90, 'lprice_amt_new' => 100, 'lupdated_at' => $historyDate,
                ]);
            }
        }
        if ($costDate !== null) {
            $insert('tblsupplier_cost', [
                'lmainid' => $mainId, 'litemsession' => $session, 'lsupplier_id' => '1',
                'lcost' => 50, 'ldate_created' => $costDate,
            ]);
        }
    }

    $repo = new ProductRepository($db);
    $controller = new ProductController($repo);
    $query = ['main_id' => $mainId];
    $assertDates = static function (string $session, string $expectedDate) use ($controller, $query, $assert): void {
        $params = ['productSession' => $session];
        $assert($controller->show($params, $query)['last_price_update'] === $expectedDate, "{$session}: detail preserves price-history date");
        $list = $controller->list([], $query + ['item_code' => $session]);
        $assert(count($list['items']) === 1 && $list['items'][0]['last_price_update'] === $expectedDate, "{$session}: list preserves price-history date");
        $assert($controller->showForSalesInquiry($params, $query)['last_price_update'] === $expectedDate, "{$session}: Sales Inquiry detail preserves date");
        $picker = $controller->listForSalesInquiry([], $query + ['item_code' => $session]);
        $assert(count($picker['items']) === 1 && $picker['items'][0]['last_price_update'] === $expectedDate, "{$session}: Sales Inquiry picker preserves date");
    };
    foreach ($cases as $session => [$expectedDate]) {
        $assertDates($session, $expectedDate);
    }

    $params = ['productSession' => 'NO-SUPPLIER'];
    $updated = $controller->update($params, [], ['main_id' => $mainId, 'user_id' => 900002, 'price_vip1' => 125]);
    $history = $pdo->query("SELECT * FROM tblinventory_price_history WHERE linv_refno = 'NO-SUPPLIER' ORDER BY lid DESC LIMIT 1")->fetch();
    $assert((float) $updated['price_vip1'] === 125.0 && (float) $updated['price_vip1_old'] === 100.0, 'price save preserves current and previous VIP prices');
    $assert((float) $history['lprice_amt_new'] === 125.0 && (int) $history['lupdated_by'] === 900002, 'price save records amount and editor');
    $assertDates('NO-SUPPLIER', $history['lupdated_at']);

    // Saving the full editor payload rewrites supplier costs even if prices are unchanged.
    $controller->update($params, [], [
        'main_id' => $mainId, 'user_id' => 900002, 'price_vip1' => 125,
        'supplier_costs' => [['supplier_id' => '1', 'cost' => 55]],
    ]);
    $assertDates('NO-SUPPLIER', $history['lupdated_at']);
    $assert((int) $pdo->query("SELECT COUNT(*) FROM tblinventory_price_history WHERE linv_refno = 'NO-SUPPLIER'")->fetchColumn() === 3, 'unchanged price does not create another history entry');

    $controller->update(['productSession' => 'COST-ONLY'], [], [
        'main_id' => $mainId, 'supplier_costs' => [['supplier_id' => '1', 'cost' => 60]],
    ]);
    $assertDates('COST-ONLY', '');

    $bulk = $repo->bulkUpdateProducts($mainId, ['NO-HISTORY'], ['price_vip2' => 150, 'user_id' => 900003]);
    $bulkDate = $pdo->query("SELECT MAX(lupdated_at) FROM tblinventory_price_history WHERE linv_refno = 'NO-HISTORY'")->fetchColumn();
    $assert($bulk['updated_count'] === 1 && is_string($bulkDate) && $bulkDate !== '', 'bulk price change records a date for a newly inserted price group');
    $assertDates('NO-HISTORY', $bulkDate);
    echo "{$passed} checks passed.\n";
} finally {
    $admin->exec("DROP DATABASE `{$databaseName}`");
}
