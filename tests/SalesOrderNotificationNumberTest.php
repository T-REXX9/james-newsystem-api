<?php

declare(strict_types=1);

// Notifications must show the Sales Order number (NSO-…), never the internal refno.
// getSalesOrder() exposes the number as `sales_no`; reading a missing `order_no`
// silently fell back to the refno ("…converted to Sales Order 2026120516314759293").

require __DIR__ . '/../src/bootstrap.php';

use App\Database;
use App\Repositories\SalesOrderRepository;

$passed = 0;
$failed = 0;
$check = static function (string $name, bool $ok) use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
};

$db = new Database(app_config());
$row = $db->pdo()->query("SELECT CAST(lmain_id AS UNSIGNED) AS main_id, lrefno FROM tbltransaction WHERE COALESCE(lsaleno, '') <> '' AND COALESCE(lrefno, '') <> '' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if ($row) {
    $order = (new SalesOrderRepository($db))->getSalesOrder((int) $row['main_id'], (string) $row['lrefno'])['order'] ?? [];
    $check('sales_order_exposes_sales_no', trim((string) ($order['sales_no'] ?? '')) !== '');
    $check('sales_order_has_no_order_no_key', !array_key_exists('order_no', $order));
} else {
    echo "SKIP no sales order with a number in this database" . PHP_EOL;
}

foreach (['SalesInquiryRepository.php', 'SalesOrderRepository.php'] as $file) {
    $source = (string) file_get_contents(__DIR__ . '/../src/Repositories/' . $file);
    $check("$file reads sales_no, not order_no", strpos($source, "['order']['order_no']") === false);
}

echo "SalesOrderNotificationNumberTest: $passed passed, $failed failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
