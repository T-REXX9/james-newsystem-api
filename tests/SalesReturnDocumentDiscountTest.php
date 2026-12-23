<?php

declare(strict_types=1);

/**
 * Live MySQL check: a sales return takes off its share of the VIP and referral
 * discount given on the order (case 195), and leaves an amount typed by staff alone.
 *
 * Run with: php tests/SalesReturnDocumentDiscountTest.php
 */

require __DIR__ . '/../src/bootstrap.php';

use App\Database;
use App\Repositories\SalesReturnRepository;
use App\Repositories\VipDocumentDiscountRepository;
use App\Support\ActivityAuditSafetyNet;
use App\Support\SalesReturnIncidentLinkStore;

$db = new Database(app_config());
$pdo = $db->pdo();
(new VipDocumentDiscountRepository($db))->ensureTable();
(new SalesReturnIncidentLinkStore($db))->ensureTable();
$returns = new SalesReturnRepository($db);
$mainId = 1;
ActivityAuditSafetyNet::setActor(['sub' => 1, 'main_userid' => $mainId]);
$stamp = 'SRD' . date('ymdHis') . random_int(100, 999);
$customer = "{$stamp}-C";
$failures = 0;

$check = static function (string $label, mixed $expected, mixed $actual) use (&$failures): void {
    $ok = is_float($expected) ? abs($expected - (float) $actual) < 0.005 : $expected === $actual;
    echo ($ok ? 'PASS' : 'FAIL') . ": {$label}" . ($ok ? '' : ' expected=' . var_export($expected, true) . ' actual=' . var_export($actual, true)) . "\n";
    $failures += $ok ? 0 : 1;
};
$sqlMode = (string) $pdo->query('SELECT @@SESSION.sql_mode')->fetchColumn();
/** The old tables have required columns this test does not need, so only its own inserts skip strict mode. */
$insert = static function (string $table, array $values) use ($pdo, $sqlMode): void {
    $columns = array_keys($values);
    $pdo->exec("SET SESSION sql_mode = ''");
    $pdo->prepare("INSERT INTO {$table} (" . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')->execute($values);
    $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote($sqlMode));
};
/** Posts an order with the given lines and discounts. */
$order = static function (string $name, string $type, float $vip, float $referral, array $lines = [['ITEM', 10, 1000.0]]) use ($insert, $stamp, $mainId, $customer): string {
    $refno = "{$stamp}-{$name}";
    if ($type === 'OR') {
        $insert('tbldelivery_receipt', ['lmain_id' => $mainId, 'lrefno' => $refno, 'linvoice_no' => $refno, 'lcustomerid' => $customer, 'lstatus' => 'Posted', 'ldate' => date('Y-m-d')]);
    } else {
        $insert('tblinvoice_list', ['lmain_id' => $mainId, 'lrefno' => $refno, 'linvoice_no' => $refno, 'lcustomerid' => $customer, 'lstatus' => 'Posted', 'ldate' => date('Y-m-d')]);
    }
    $total = 0.0;
    foreach ($lines as [$item, $qty, $price]) {
        $insert($type === 'OR' ? 'tbldelivery_receipt_items' : 'tblinvoice_itemrec', [
            $type === 'OR' ? 'lor_refno' : 'linvoice_refno' => $refno,
            'linv_refno' => "{$stamp}-{$item}", 'litemcode' => $item, 'lqty' => $qty, 'lprice' => $price,
        ]);
        $total += $qty * $price;
    }
    if ($vip + $referral > 0) {
        $insert('tblvip_document_discount', [
            'lmain_id' => $mainId, 'ldocument_type' => $type === 'OR' ? 'order_slip' : 'invoice', 'ldocument_refno' => $refno,
            'lcustomerid' => $customer, 'lapplied' => $vip > 0 ? 1 : 0, 'ltier' => 'gold', 'lpercentage' => 10, 'ldiscount_amount' => $vip,
            'ltotal_to_pay' => $total - $vip - $referral, 'lreferral_id' => $referral > 0 ? 999999999 : null,
            'lreferral_name' => 'Referral Discount', 'lreferral_percentage' => 10, 'lreferral_amount' => $referral,
        ]);
    }
    return $refno;
};
$return = static function (string $name, string $type, string $orderRefno) use ($insert, $stamp, $mainId, $customer): string {
    $refno = "{$stamp}-{$name}";
    $insert('tblcredit_memo', [
        'lmainid' => $mainId, 'lrefno' => $refno, 'lcredit_no' => $refno, 'lcustomer' => $customer, 'clname' => 'Return Test',
        'ltype' => $type, 'linvoice_refno' => $orderRefno, 'linvoice_no' => $orderRefno, 'lstatus' => 'Pending', 'ldiscount_amt' => 0,
        'ldate' => date('Y-m-d'), 'created_at' => date('Y-m-d H:i:s'),
    ]);
    return $refno;
};
$add = static fn(string $refno, float $qty, float $price = 1000.0, string $item = 'ITEM'): int => (int) $returns->addItem($mainId, $refno, [
    'item_code' => $item, 'part_no' => $item, 'linv_refno' => "{$stamp}-{$item}", 'qty' => $qty, 'unit_price' => $price,
])['id'];
$discount = static fn(string $refno): float => (float) $returns->show($mainId, $refno)['ldiscount_amt'];

try {
    foreach (['Invoice', 'OR'] as $type) {
        $both = $order("BOTH{$type}", $type, 1000, 900);
        $half = $return("HALF{$type}", $type, $both);
        $first = $add($half, 3);
        $check("{$type}: 3 of 10 returned takes off 3/10 of VIP + referral", 570.0, $discount($half));
        $second = $add($half, 2);
        $check("{$type}: adding 2 more follows (5 of 10)", 950.0, $discount($half));
        $returns->deleteItem($mainId, $first);
        $check("{$type}: removing the 3 follows (2 of 10)", 380.0, $discount($half));
        $returns->deleteItem($mainId, $second);
        $check("{$type}: no items, no discount", 0.0, $discount($half));
        $full = $return("FULL{$type}", $type, $both);
        $add($full, 10);
        $check("{$type}: returning everything takes off the whole discount", 1900.0, $discount($full));
    }

    $vipOnly = $return('VIPR', 'Invoice', $order('VIPONLY', 'Invoice', 1000, 0));
    $add($vipOnly, 5);
    $check('VIP only', 500.0, $discount($vipOnly));
    $refOnly = $return('REFR', 'OR', $order('REFONLY', 'OR', 0, 1000));
    $add($refOnly, 5);
    $check('referral only (non-VIP customer)', 500.0, $discount($refOnly));
    $plainOrder = $order('PLAIN', 'Invoice', 0, 0);
    $plain = $return('PLAINR', 'Invoice', $plainOrder);
    $add($plain, 5);
    $check('order without a discount', 0.0, $discount($plain));

    $mixed = $order('MIXED', 'Invoice', 1033.33, 930.0, [['ITEM', 10, 1000.0], ['CHEAP', 1, 333.33]]);
    $cheap = $return('CHEAPR', 'Invoice', $mixed);
    $add($cheap, 1, 333.33, 'CHEAP');
    $check('share follows the value returned, not the quantity', 63.33, $discount($cheap));

    $typed = $return('TYPED', 'Invoice', $vipOrder = $order('TYPEDO', 'Invoice', 1000, 900));
    $item = $add($typed, 5);
    $returns->update($mainId, $typed, ['discount_amt' => 200.0], 1);
    $check('staff can type another amount', 200.0, $discount($typed));
    $add($typed, 1);
    $check('a typed amount stays when an item is added', 200.0, $discount($typed));
    $returns->deleteItem($mainId, $item);
    $check('a typed amount stays when an item is removed', 200.0, $discount($typed));

    $zero = $return('ZERO', 'Invoice', $vipOrder);
    $add($zero, 2);
    $returns->update($mainId, $zero, ['discount_amt' => 0], 1);
    $add($zero, 1);
    $check('a discount removed by staff stays removed', 0.0, $discount($zero));

    $moved = $return('MOVED', 'Invoice', $vipOrder);
    $add($moved, 5);
    $returns->update($mainId, $moved, ['invoice_refno' => $plainOrder, 'type' => 'Invoice', 'discount_amt' => 950], 1);
    $check('changing the order ref # follows the new order', 0.0, $discount($moved));
    $returns->update($mainId, $moved, ['invoice_refno' => $vipOrder, 'type' => 'Invoice', 'discount_amt' => 0], 1);
    $check('and back to the discounted order', 950.0, $discount($moved));
    $returns->update($mainId, $moved, ['remark' => 'Checked'], 1);
    $check('saving other fields keeps it', 950.0, $discount($moved));

    // Post it: the ledger credits what the customer was actually charged.
    $incident = "{$stamp}-IR";
    $insert('incident_reports', [
        'id' => $incident, 'main_id' => $mainId, 'contact_id' => $customer, 'report_date' => date('Y-m-d'), 'incident_date' => date('Y-m-d'),
        'issue_type' => 'product_quality', 'description' => 'Return discount test', 'reported_by' => 'Test', 'approval_status' => 'approved',
    ]);
    $insert('sales_return_incident_links', ['main_id' => $mainId, 'credit_memo_refno' => $moved, 'incident_report_id' => $incident]);
    $returns->post($mainId, 1, $moved);
    $ledger = $pdo->prepare('SELECT lcredit FROM tblledger WHERE lrefno = :refno');
    $ledger->execute(['refno' => $moved]);
    $check('posting 5 of 10 credits 4,050 (half of 8,100)', 4050.0, $ledger->fetchColumn());
    $returns->unpost($mainId, 1, $moved);
    $check('unposting keeps the discount', 950.0, $discount($moved));
} finally {
    $like = "{$stamp}%";
    foreach ([
        'tblledger' => 'lrefno', 'tblinventory_logs' => 'lrefno', 'tblcredit_return_item' => 'lrefno', 'tblcredit_memo' => 'lrefno',
        'tblinvoice_itemrec' => 'linvoice_refno', 'tblinvoice_list' => 'lrefno', 'tbldelivery_receipt_items' => 'lor_refno',
        'tbldelivery_receipt' => 'lrefno', 'tblvip_document_discount' => 'ldocument_refno',
        'sales_return_incident_links' => 'credit_memo_refno', 'incident_reports' => 'id', 'tblaudit_trail' => 'lrefno',
    ] as $table => $column) {
        $pdo->prepare("DELETE FROM {$table} WHERE {$column} LIKE :stamp")->execute(['stamp' => $like]);
    }
}

echo $failures === 0 ? "ALL PASSED\n" : "{$failures} FAILED\n";
exit($failures === 0 ? 0 : 1);
