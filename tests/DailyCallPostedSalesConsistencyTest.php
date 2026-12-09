<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use App\Config;
use App\Database;
use App\Repositories\DailyCallMonitoringRepository;
use App\Support\PostedSalesDocumentSql;

$db = new Database(new Config('test', true, '*', 'secret', 3600, '127.0.0.1', 3306, 'test_db', 'test', 'test'));
// Run repository SQL against isolated fixtures, translating only MySQL dates.
$pdo = new class('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $today = date('Y-m-d');
        $query = str_replace(
            ["DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 1 MONTH)",
             "DATE_ADD(CURDATE(), INTERVAL 1 DAY)", "DATE_FORMAT(CURDATE(), '%Y-%m-01')",
             "DATE_FORMAT(CURDATE(), '%Y-%m')", "DATE_FORMAT(l.ldatetime, '%Y-%m')",
             'GREATEST(', "CONCAT('invoice:', l.lrefno)", "CONCAT('order_slip:', l.lrefno)"],
            ["date('{$today}', 'start of month', '-1 month')", "date('{$today}', '+1 day')",
             "date('{$today}', 'start of month')", "strftime('%Y-%m', '{$today}')", "strftime('%Y-%m', l.ldatetime)",
             'MAX(', "('invoice:' || l.lrefno)", "('order_slip:' || l.lrefno)"],
            $query
        );
        return parent::prepare($query, $options);
    }
};
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
(new ReflectionProperty($db, 'pdo'))->setValue($db, $pdo);
$pdo->exec('CREATE TABLE tblinvoice_list (lrefno TEXT, lmain_id INTEGER, lcustomerid TEXT, ldate TEXT, ltax_type TEXT, lcancel TEXT, lcancel_invoice INTEGER, lstatus TEXT)');
$pdo->exec('CREATE TABLE tblinvoice_itemrec (linvoice_refno TEXT, lqty REAL, lprice REAL)');
$pdo->exec('CREATE TABLE tbldelivery_receipt (lrefno TEXT, lmain_id INTEGER, lcustomerid TEXT, ldate TEXT, lcancel TEXT)');
$pdo->exec('CREATE TABLE tbldelivery_receipt_items (lor_refno TEXT, lqty REAL, lprice REAL)');
$pdo->exec('CREATE TABLE tblvip_document_discount (lmain_id INTEGER, ldocument_type TEXT, ldocument_refno TEXT, lapplied INTEGER, ldiscount_amount REAL)');
// Deliberately conflicting sales-order prices must never become posted sales.
$pdo->exec('CREATE TABLE tbltransaction (lrefno TEXT, lmain_id INTEGER, lcustomerid TEXT, ldate TEXT, lamount REAL, lcancel INTEGER, lsubmitstat TEXT)');
$pdo->exec('CREATE TABLE tblledger (lcustomerid TEXT, lmainid INTEGER, ldatetime TEXT, ltype TEXT, lref_name TEXT, lrefno TEXT, ldebit REAL)');
$pdo->exec('CREATE TABLE tbltransaction_item (lrefno TEXT, lqty REAL, lprice REAL, lcancel INTEGER)');
$lastMonth = date('Y-m-d', strtotime('first day of last month'));
$thisMonth = date('Y-m-01');
$tomorrow = date('Y-m-d', strtotime('tomorrow'));
$pdo->exec("INSERT INTO tbltransaction VALUES ('SO', 1, 'estancia', '{$lastMonth}', 28620, 0, 'Posted')");
$pdo->exec("INSERT INTO tbldelivery_receipt VALUES
    ('OS', 1, 'estancia', '{$lastMonth}', '0'),
    ('CANCELLED', 1, 'estancia', '{$lastMonth}', '1'),
    ('OTHER-TENANT', 2, 'estancia', '{$lastMonth}', '0'),
    ('CURRENT', 1, 'current-customer', '{$thisMonth}', '0'),
    ('FUTURE', 1, 'estancia', '{$tomorrow}', '0')");
$pdo->exec("INSERT INTO tbldelivery_receipt_items VALUES ('OS', 2, 15900), ('CANCELLED', 1, 99999), ('OTHER-TENANT', 1, 88888), ('CURRENT', 1, 700), ('FUTURE', 1, 99999)");
$pdo->exec("INSERT INTO tblinvoice_list VALUES
    ('INV', 1, 'tax-customer', '{$lastMonth}', 'Exclusive', '0', 0, 'Posted'),
    ('CANCELLED-INV', 1, 'estancia', '{$lastMonth}', 'Inclusive', '0', 1, 'Posted')");
$pdo->exec("INSERT INTO tblinvoice_itemrec VALUES ('INV', 1, 1000), ('INV', 1, 1000), ('CANCELLED-INV', 1, 99999)");
$pdo->exec("INSERT INTO tblvip_document_discount VALUES (1, 'invoice', 'INV', 1, 224)");

// Production guards use source document and ledger posting identities.
foreach (['tblinvoice_list', 'tbldelivery_receipt'] as $table) {
    $pdo->exec("ALTER TABLE {$table} ADD COLUMN lid INTEGER");
    $pdo->exec("UPDATE {$table} SET lid = rowid");
    $pdo->exec("ALTER TABLE {$table} ADD COLUMN lsales_refno TEXT");
}
$pdo->exec('ALTER TABLE tbltransaction ADD COLUMN invoice_refno TEXT');
$pdo->exec('ALTER TABLE tbltransaction ADD COLUMN ldr_refno TEXT');
foreach (['lid INTEGER', 'lcredit REAL', 'lpdc REAL', 'lcollection_id INTEGER', 'lremarks TEXT', 'lcheck_no TEXT', 'lcheckdate TEXT', 'ldcr TEXT'] as $column) {
    $pdo->exec('ALTER TABLE tblledger ADD COLUMN ' . $column);
}

$checks = 0;
$expect = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) throw new RuntimeException('FAIL: ' . $message);
    $checks++;
};
$repo = new DailyCallMonitoringRepository($db);
$method = new ReflectionMethod($repo, 'getPurchaseRows');
$rows = $method->invoke($repo, 1, ['estancia', 'tax-customer', 'current-customer'], $lastMonth);
$byId = array_column($rows, null, 'id');
$expect(count($rows) === 3, 'only uncancelled posted documents within the tenant, customer scope and date window count');
$expect((float) $byId['order_slip:OS']['total_amount'] === 31800.0, 'staff uses the posted Order Slip amount, not the 28620 sales order');
$expect((float) $byId['invoice:INV']['total_amount'] === 2016.0, 'invoice tax and document discount are applied once per invoice');
$expect($method->invoke($repo, 1, [], $lastMonth) === [], 'empty customer scope stays empty');

$cte = str_replace(
    ["DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 1 MONTH)", "DATE_FORMAT(CURDATE(), '%Y-%m-01')"],
    ["'{$lastMonth}'", "'{$thisMonth}'"],
    PostedSalesDocumentSql::lastMonthCustomerSalesCte()
);
$stmt = $pdo->prepare("WITH {$cte} SELECT customer_id, last_month_sales FROM sales_report_last_month");
$stmt->execute(['purchase_invoice_main_id' => 1, 'purchase_receipt_main_id' => 1]);
$totals = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
$expect((float) $totals['estancia'] === 31800.0, 'master last month matches staff posted purchases');
$expect((float) $totals['tax-customer'] === 2240.0, 'last-month VIP standing counts invoice spend before the VIP discount');
$expect(!isset($totals['current-customer']), 'the first day of this month is excluded from last-month standing');
$expect(App\Support\VipStanding::resolveLevel((float) $totals['estancia'], 10000, 30000) === 'gold', '31800 last-month purchases qualify for Gold');
$pdo->exec("ALTER TABLE tblinvoice_list ADD COLUMN lcustomer_name TEXT DEFAULT ''");
$pdo->exec("ALTER TABLE tbldelivery_receipt ADD COLUMN lcustomer_name TEXT DEFAULT ''");
$customerRepo = new App\Repositories\CustomerRepository($db);
$metrics = $customerRepo->getCustomerSalesTotals('estancia', 1);
$expect($metrics['last_month_sales'] === 31800.0, 'staff full-detail metrics agree even before a ledger mirror exists');
$pdo->exec("INSERT INTO tblledger (lcustomerid, lmainid, ldatetime, ltype, lref_name, lrefno, ldebit, lid) VALUES ('estancia', 1, '{$lastMonth}', 'Debit', 'Order Slip', 'OS', 28620, 1)");
$metrics = $customerRepo->getCustomerSalesTotals('estancia', 1);
$expect($metrics['last_month_sales'] === 31800.0, 'a stale ledger amount does not override the posted-document VIP basis');
echo "Daily Call posted sales consistency: {$checks}/{$checks} passed\n";
