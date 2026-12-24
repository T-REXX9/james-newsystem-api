<?php

declare(strict_types=1);

// Real MySQL regression in a disposable database. No business records are used.
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Config;
use App\Database;
use App\Repositories\SalesOrderRepository;
use App\Repositories\OrderSlipRepository;
use App\Repositories\InvoiceRepository;
use App\Repositories\CustomerRepository;
use App\Services\SalesDocumentDuplicateRepair;
use App\Support\SalesDocumentGuard;

$source = app_config();
if ($source->appEnv !== 'local') throw new RuntimeException('This database regression may run only in local');
$databaseName = $argv[1] ?? ('codex_sales_duplicate_test_' . bin2hex(random_bytes(5)));
if (!preg_match('/^codex_sales_duplicate_test_[a-f0-9]+$/', $databaseName)) throw new RuntimeException('Invalid test database name');
$config = new Config('local', true, '*', $source->authSecret, 3600, $source->dbHost, $source->dbPort, $databaseName, $source->dbUser, $source->dbPass);
if (isset($argv[1])) {
    echo "READY\n";
    flush();
    $result = (new SalesOrderRepository(new Database($config)))->convertToDocument(900001, 0, 'SO-CONCURRENT', 'orderslip');
    echo json_encode(['created' => $result['created']]), "\n";
    exit;
}

// Discounts are only saved for a signed-in user.
App\Support\ActivityAuditSafetyNet::setActor(['sub' => 1, 'main_userid' => 900001]);
$admin = (new Database($source))->pdo();
$admin->exec("CREATE DATABASE `{$databaseName}`");
$archive = sys_get_temp_dir() . '/' . $databaseName . '.json';
$passed = 0;
$assert = static function (bool $ok, string $label) use (&$passed): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    $passed++;
    echo 'PASS: ', $label, "\n";
};
$reject = static function (callable $fn, string $expected) use ($assert): void {
    try { $fn(); } catch (Throwable $e) {
        $assert(str_contains($e->getMessage(), $expected), 'rejects ' . $expected);
        return;
    }
    throw new RuntimeException('Expected failure: ' . $expected);
};

try {
    $db = new Database($config);
    $pdo = $db->pdo();
    foreach (['tbltransaction', 'tbltransaction_item', 'tblpatient', 'tblaccount', 'tblinventory_item', 'tblinventory_logs', 'tblinvoice_list', 'tblinvoice_itemrec', 'tbldelivery_receipt', 'tbldelivery_receipt_items', 'tblledger', 'tblvip_document_discount', 'tblnumber_generator', 'tbldebit_memo', 'tblcollection_item_transactions', 'tblcredit_return_item', 'tblcontact_person', 'tblpatient_terms', 'tlbCustomer_Details', 'tblinquiry', 'tblinquiry_item', 'sales_inquiry_confirmations', 'sales_inquiry_replacement_links', 'tblusertype', 'tblnotifications', 'tblinventory_price', 'tblaudit_trail'] as $table) {
        $pdo->exec("CREATE TABLE `{$table}` LIKE `{$source->dbName}`.`{$table}`");
    }
    $insert = static function (string $table, array $values) use ($pdo): void {
        foreach ($pdo->query("SHOW COLUMNS FROM {$table}") as $column) {
            $name = $column['Field'];
            if (array_key_exists($name, $values) || $column['Null'] === 'YES' || $column['Default'] !== null || str_contains($column['Extra'], 'auto_increment')) continue;
            $type = strtolower($column['Type']);
            $values[$name] = preg_match('/int|decimal|float|double|bit/', $type) ? 0 : (str_contains($type, 'date') ? '2026-11-05' : '');
            if (preg_match("/^enum\('([^']+)'/", $type, $match)) $values[$name] = $match[1];
        }
        $stmt = $pdo->prepare('INSERT INTO ' . $table . ' (`' . implode('`,`', array_keys($values)) . '`) VALUES (' . implode(',', array_fill(0, count($values), '?')) . ')');
        $stmt->execute(array_values($values));
    };
    $seedOrder = static function (string $ref, string $remembered) use ($insert): void {
        $insert('tbltransaction', ['lmain_id' => 900001, 'lrefno' => $ref, 'lsaleno' => $ref, 'lcustomerid' => 'CUSTOMER', 'ldate' => '2026-11-05', 'ltime' => '12:30:00', 'lsubmitstat' => 'Approved', 'lcancel' => 0, 'limported' => 0, 'llast_refno' => $remembered]);
        $insert('tbltransaction_item', ['lrefno' => $ref, 'litemid' => '1', 'linv_refno' => 'ITEM', 'litem_refno' => 'ITEM', 'litemcode' => 'PART', 'lpartno' => 'PART', 'ldesc' => 'Test part', 'lbrand' => 'Brand', 'lqty' => 2, 'lprice' => 100, 'lremark' => 'OnStock', 'lcancel' => 0]);
    };
    $insert('tblpatient', ['lmain_id' => 900001, 'lsessionid' => 'CUSTOMER', 'lcompany' => 'Test customer', 'ldeleted' => 0]);
    $insert('tblinventory_item', ['lid' => 1, 'lmain_id' => 900001, 'lsession' => 'ITEM', 'litemcode' => 'PART', 'lpartno' => 'PART']);
    $repo = new SalesOrderRepository($db);

    foreach (['orderslip' => 'OS|N-D900001', 'invoice' => 'INV|T-900001'] as $type => $remembered) {
        $ref = 'SO-FAIL-' . $type;
        $seedOrder($ref, $remembered);
        $pdo->exec('ALTER TABLE tbltransaction ADD CONSTRAINT fail_conversion CHECK (COALESCE(limported, 0) = 0)');
        $reject(fn () => $repo->convertToDocument(900001, 0, $ref, $type), 'fail_conversion');
        foreach (['tblinvoice_list', 'tblinvoice_itemrec', 'tbldelivery_receipt', 'tbldelivery_receipt_items', 'tblledger', 'tblinventory_logs'] as $table) {
            $assert((int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn() === 0, $type . ' failure rolls back ' . $table);
        }
        $pdo->exec('ALTER TABLE tbltransaction DROP CHECK fail_conversion');
    }

    $seedOrder('SO-CONCURRENT', 'OS|N-D900002');
    $pdo->beginTransaction();
    SalesDocumentGuard::lockOrder($pdo, 900001, 'SO-CONCURRENT');
    $worker = proc_open([PHP_BINARY, __FILE__, $databaseName], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($worker)) throw new RuntimeException('Could not start concurrency worker');
    $assert(trim((string) fgets($pipes[1])) === 'READY', 'second request starts while source order is locked');
    $created = $repo->convertToDocument(900001, 0, 'SO-CONCURRENT', 'orderslip');
    $assert($pdo->inTransaction(), 'nested conversion leaves caller transaction open');
    $pdo->commit();
    $response = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    foreach ($pipes as $pipe) fclose($pipe);
    $exit = proc_close($worker);
    $assert($exit === 0 && json_decode(trim($response), true)['created'] === false, 'concurrent request reuses committed document: ' . $errors);
    $again = $repo->convertToDocument(900001, 0, 'SO-CONCURRENT', 'orderslip');
    $assert($again['created'] === false, 'repeat conversion returns existing order slip');
    foreach (['tbldelivery_receipt', 'tbldelivery_receipt_items', 'tblledger', 'tblinventory_logs'] as $table) {
        $assert((int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn() === 1, 'one ' . $table . ' record after concurrent/repeated conversion');
    }
    $reject(fn () => $repo->convertToDocument(900001, 0, 'SO-CONCURRENT', 'invoice'), 'already has an invoice or order slip');
    $reject(fn () => (new OrderSlipRepository($db))->createOrderSlip(900001, 0, ['contact_id' => 'CUSTOMER', 'order_id' => 'SO-CONCURRENT', 'slip_no' => 'N-D900003']), 'already has an invoice or order slip');
    $pdo->exec("ALTER TABLE tbltransaction ADD CONSTRAINT fail_unpost CHECK (lrefno <> 'SO-CONCURRENT' OR lsubmitstat = 'Posted')");
    $reject(fn () => $repo->applyAction(900001, 'SO-CONCURRENT', 'unpost'), 'fail_unpost');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM tblledger')->fetchColumn() === 1, 'failed unpost restores ledger and document');
    $pdo->exec('ALTER TABLE tbltransaction DROP CHECK fail_unpost');
    $repo->applyAction(900001, 'SO-CONCURRENT', 'unpost');
    $reposted = $repo->convertToDocument(900001, 0, 'SO-CONCURRENT', 'orderslip');
    $assert($reposted['document']['order_slip']['slip_no'] === 'N-D900002', 'unpost/repost reuses document number');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM tblledger')->fetchColumn() === 1, 'unpost/repost leaves one debit');

    $seedOrder('SO-INVOICE', 'INV|T-900002');
    $invoice = $repo->convertToDocument(900001, 0, 'SO-INVOICE', 'invoice');
    $assert($repo->convertToDocument(900001, 0, 'SO-INVOICE', 'invoice')['created'] === false, 'repeat conversion returns existing invoice');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM tblinvoice_list')->fetchColumn() === 1, 'one invoice header after retry');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM tblledger')->fetchColumn() === 2, 'distinct orders with identical items keep both debits');
    (new InvoiceRepository($db))->applyAction(900001, $invoice['document']['invoice']['invoice_refno'], 'post', []);
    $assert((int) $pdo->query('SELECT COUNT(*) FROM tblledger')->fetchColumn() === 2, 'posting the current invoice again keeps one debit');

    $current = $reposted['document']['order_slip']['order_slip_refno'];
    $clone = static function (string $table, string $column, string $from, string $to) use ($pdo, $insert): void {
        $stmt = $pdo->prepare("SELECT * FROM {$table} WHERE {$column} = ?");
        $stmt->execute([$from]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            unset($row['lid']);
            $row[$column] = $to;
            if ($from === $to && isset($row['ldatetime'])) $row['ldatetime'] = date('Y-m-d H:i:s', strtotime($row['ldatetime'] . ' +1 second'));
            if ($from === $to && $table === 'tbldelivery_receipt_items') $row['lrefno'] = 'TEST-LINE-' . bin2hex(random_bytes(4));
            $insert($table, $row);
        }
    };
    foreach (['DUPLICATE', 'RETURNED', 'DIFFERENT'] as $copy) {
        $clone('tbldelivery_receipt', 'lrefno', $current, $copy);
        $clone('tbldelivery_receipt_items', 'lor_refno', $current, $copy);
    }
    $clone('tblledger', 'lrefno', $current, 'DUPLICATE');
    $insert('tblcredit_return_item', ['ltransaction_item_id' => 'RETURNED']);
    $pdo->exec("UPDATE tbldelivery_receipt_items SET lqty = 3 WHERE lor_refno = 'DIFFERENT'");
    $repair = new SalesDocumentDuplicateRepair($db);
    $preview = $repair->run();
    $assert($preview['documents'] === 1 && $preview['ledger_rows'] === 1 && count($preview['skipped']) === 2, 'repair identifies exact duplicate while preserving returned and different-item documents');
    file_put_contents($archive, 'existing archive');
    $reject(fn () => $repair->run($archive), 'Archive must be a new writable file');
    unlink($archive);
    $assert((int) $pdo->query("SELECT lcancel FROM tbldelivery_receipt WHERE lrefno = 'DUPLICATE'")->fetchColumn() === 0, 'archive failure leaves data untouched');
    $result = $repair->run($archive);
    $assert($result['documents'] === 1 && $result['duplicate_debit'] === 200.0, 'repair cancels duplicate and removes only duplicate debit');
    $assert(count(json_decode(file_get_contents($archive), true)['repairs']) === 1, 'repair archives original header, items, and ledger');
    $assert($repair->run()['documents'] === 0, 'repair is idempotent');
    (new OrderSlipRepository($db))->applyAction(900001, $current, 'post', []);
    $assert((int) $pdo->query('SELECT COUNT(*) FROM tblledger')->fetchColumn() === 2, 'current document can still be posted while historical copies await reconciliation');
    $reject(fn () => (new OrderSlipRepository($db))->applyAction(900001, 'DUPLICATE', 'post', []), 'already has an invoice or order slip');
    $assert((int) $pdo->query("SELECT lcancel FROM tbldelivery_receipt WHERE lrefno = 'DUPLICATE'")->fetchColumn() === 1, 'posting an old copy cannot reactivate the duplicate');
    $invoiceRef = $invoice['document']['invoice']['invoice_refno'];
    $clone('tblinvoice_list', 'lrefno', $invoiceRef, 'OLD-INVOICE');
    $clone('tblinvoice_itemrec', 'linvoice_refno', $invoiceRef, 'OLD-INVOICE');
    $pdo->exec("UPDATE tblinvoice_list SET lcancel = 1, lcancel_invoice = 1, lstatus = 'Cancelled' WHERE lrefno = 'OLD-INVOICE'");
    $reject(fn () => (new InvoiceRepository($db))->applyAction(900001, 'OLD-INVOICE', 'post', []), 'already has an invoice or order slip');
    $assert((int) $pdo->query("SELECT lcancel_invoice FROM tblinvoice_list WHERE lrefno = 'OLD-INVOICE'")->fetchColumn() === 1, 'posting an old invoice cannot reactivate its duplicate');
    $history = (new CustomerRepository($db))->getPurchaseHistory('CUSTOMER', '2026-11-01', '2026-11-30');
    $assert(!in_array('DUPLICATE', array_column($history, 'source_refno'), true), 'purchase history no longer counts repaired duplicate');
    $assert(count($history) === 2, 'read guard also excludes superseded copies with stock/return or edited-item history');

    // Simulate imported duplicates without deleting or changing their originals.
    $clone('tbldelivery_receipt', 'lrefno', $current, $current);
    $clone('tbldelivery_receipt', 'lrefno', $current, 'CROSS-TYPE-OLD');
    $clone('tbldelivery_receipt_items', 'lor_refno', $current, 'CROSS-TYPE-OLD');
    $pdo->exec("UPDATE tbldelivery_receipt SET lsales_refno = 'SO-INVOICE' WHERE lrefno = 'CROSS-TYPE-OLD'");
    $pdo->exec("UPDATE tbltransaction SET ldr_refno = 'MISSING-SLIP' WHERE lrefno = 'SO-INVOICE'");
    $pdo->prepare('UPDATE tblledger SET ldatetime = ? WHERE lrefno = ?')->execute(['2026-10-31 12:30:00', $current]);
    $clone('tblledger', 'lrefno', $current, $current);
    $pdo->prepare('UPDATE tblledger SET ldatetime = ? WHERE lid = (SELECT last_id FROM (SELECT MAX(lid) last_id FROM tblledger) x)')->execute(['2026-11-05 12:30:00']);
    $clone('tblledger', 'lrefno', $current, 'RETURNED');
    foreach ([[101, 50], [102, 50], [101, 50]] as [$allocation, $amount]) {
        $insert('tblledger', ['lmainid' => '900001', 'lcustomerid' => 'CUSTOMER', 'lrefno' => 'SHARED-DCR', 'ltype' => 'Credit', 'lref_name' => 'DCR', 'lcollection_id' => $allocation, 'lamt' => $amount, 'lcredit' => $amount, 'ldebit' => 0, 'ldatetime' => '2026-11-05 00:00:00']);
    }
    foreach ([25, 25, 10] as $amount) {
        $insert('tblledger', ['lmainid' => '900001', 'lcustomerid' => 'CUSTOMER', 'lrefno' => 'FREIGHT', 'ltype' => 'Debit', 'lref_name' => 'Freight Charges', 'lamt' => $amount, 'ldebit' => $amount, 'lcredit' => 0, 'ldatetime' => '2026-11-05 00:00:00']);
    }
    $insert('tblledger', ['lmainid' => '900002', 'lcustomerid' => 'CUSTOMER', 'lrefno' => $current, 'ltype' => 'Debit', 'lref_name' => 'Order Slip', 'lamt' => 200, 'ldebit' => 200, 'lcredit' => 0, 'ldatetime' => '2026-11-05 12:30:00']);
    $customerRepo = new CustomerRepository($db);
    $rawCount = (int) $pdo->query('SELECT COUNT(*) FROM tblledger')->fetchColumn();
    $allLedger = $customerRepo->getCustomerLedger('CUSTOMER', 'detailed', 'all', null, null, 900001);
    $assert($allLedger['totals']['debit'] === 435.0 && $allLedger['totals']['credit'] === 100.0, 'duplicates do not inflate debit/credit; distinct freight amounts and DCR allocations survive');
    $assert($allLedger['metrics']['balance'] === 335.0, 'metrics balance uses the same guarded rows');
    $expectedLastMonthSales = date('Y-m', strtotime('first day of last month')) === '2026-11' ? 400.0 : 0.0;
    $assert($allLedger['metrics']['last_month_sales'] === $expectedLastMonthSales, 'posted purchase metrics exclude duplicate headers and superseded documents');
    $statement = new App\Repositories\StatementOfAccountRepository($db);
    $statementDetailed = $statement->getStatementOfAccount('CUSTOMER', 'detailed', 'all', null, null);
    $statementSummary = $statement->getStatementOfAccount('CUSTOMER', 'summary', 'all', null, null);
    $assert($statementDetailed['totals']['balance'] === 335.0 && $statementSummary['totals']['balance'] === 335.0, 'statement of account excludes the same duplicates and other-tenant rows');
    $receivable = (new App\Repositories\AccountsReceivableRepository($db))->getReport(900001, 'CUSTOMER', 'All', 'all', null, null);
    $assert($receivable['grand_total_balance'] === 335.0, 'receivables agree with guarded ledger balance');
    $detailed = $customerRepo->getCustomerLedger('CUSTOMER', 'detailed', 'custom', '2026-11-01', '2026-11-30', 900001);
    $summary = $customerRepo->getCustomerLedger('CUSTOMER', 'summary', 'custom', '2026-11-01', '2026-11-30', 900001);
    $assert($detailed['rows'][0]['balance'] === 200.0, 'opening balance excludes duplicates before applying period filters');
    foreach (['debit', 'credit', 'balance'] as $field) {
        $assert($detailed['totals'][$field] === $summary['totals'][$field], 'detailed and summary agree on ' . $field);
    }
    $assert($detailed['totals']['debit'] === 235.0 && $detailed['totals']['balance'] === 335.0, 'a later-dated duplicate cannot reappear inside a date filter');
    $yearly = $customerRepo->getCustomerLedger('CUSTOMER', 'yearly', 'all', null, null, 900001);
    $assert($yearly['totals']['debit'] === 400.0, 'yearly sales count each sale once');
    $history = $customerRepo->getPurchaseHistory('CUSTOMER', '2026-11-01', '2026-11-30');
    $assert(count($history) === 2 && array_sum(array_map(static fn(array $r): float => $r['lqty'] * $r['lprice'], $history)) === 400.0, 'duplicate headers and superseded documents cannot multiply purchase totals');
    $page1 = $customerRepo->getPurchaseHistory('CUSTOMER', '2026-11-01', '2026-11-30', 1, 0);
    $page2 = $customerRepo->getPurchaseHistory('CUSTOMER', '2026-11-01', '2026-11-30', 1, 1);
    $assert(count($page1) === 1 && count($page2) === 1 && $page1[0]['source_refno'] !== $page2[0]['source_refno'], 'deduplication happens before pagination');
    $clone('tbldelivery_receipt_items', 'lor_refno', $current, $current);
    $history = $customerRepo->getPurchaseHistory('CUSTOMER', '2026-11-01', '2026-11-30');
    $assert(count($history) === 3, 'legitimate repeated item lines within a document remain visible');
    $assert((int) $pdo->query('SELECT COUNT(*) FROM tblledger')->fetchColumn() === $rawCount, 'read-time guards preserve all stored ledger entries for audit');
    // Real inquiry conversion must exclude the SO it just inserted, even before
    // that SO has a VIP metadata row (the legacy redemption inference path).
    $insert('tblpatient', ['lmain_id' => 900001, 'lsessionid' => 'SILVER-INQUIRY', 'lcompany' => 'Silver inquiry customer', 'ldeleted' => 0]);
    $insert('tblinvoice_list', ['lmain_id' => 900001, 'lrefno' => 'SILVER-QUALIFIER', 'lcustomerid' => 'SILVER-INQUIRY', 'ldate' => '2026-11-15', 'lstatus' => 'Posted', 'lcancel' => 0, 'lcancel_invoice' => 0]);
    // VIP tiers read posted documents (before VIP discounts), so the qualifier needs its item lines.
    $insert('tblinvoice_itemrec', ['linvoice_refno' => 'SILVER-QUALIFIER', 'lqty' => 1, 'lprice' => 15000]);
    $insert('tblledger', ['lmainid' => 900001, 'lcustomerid' => 'SILVER-INQUIRY', 'lrefno' => 'SILVER-QUALIFIER', 'lref_name' => 'Invoice', 'ltype' => 'Debit', 'ldebit' => 15000, 'ldatetime' => '2026-11-15 12:00:00']);
    $insert('tblinventory_logs', ['linvent_id' => 'ITEM', 'linventory_id' => 1, 'lin' => 100, 'lout' => 0, 'lwarehouse' => 'WH1', 'lrefno' => 'QA-STOCK']);
    $insert('tblinquiry', ['lmain_id' => 900001, 'lrefno' => 'SILVER-INQUIRY-REF', 'linqno' => 'INQ-SILVER', 'lcustomerid' => 'SILVER-INQUIRY', 'ldate' => '2026-12-03', 'ltime' => '12:00:00', 'lsubmitstat' => 'Submitted', 'IsCancel' => 0]);
    $insert('tblinquiry_item', ['linq_refno' => 'SILVER-INQUIRY-REF', 'litem_refno' => 'ITEM', 'litem_id' => 'ITEM', 'lqty' => 1, 'lprice' => 1000, 'lapproved' => 1, 'lremark' => 'OnStock']);
    $inquiryRepo = new App\Repositories\SalesInquiryRepository($db);
    $silverOrder = $inquiryRepo->convertToSalesOrder(900001, 0, 'SILVER-INQUIRY-REF');
    $assert((int) $silverOrder['order']['vip_applied'] === 1 && (float) $silverOrder['order']['total_to_pay'] === 900.0, 'inquiry-to-SO preserves the unused Silver discount');
    $markedRef = (string) $pdo->query("SELECT COALESCE(lsorefno, '') FROM tblinquiry_item WHERE linq_refno = 'SILVER-INQUIRY-REF'")->fetchColumn();
    $assert($markedRef === $silverOrder['order']['sales_refno'], 'inquiry-to-SO marks converted inquiry items with the sales order (Sales Development report)');
    $salesDevelopment = (new App\Repositories\SalesDevelopmentReportRepository($db))->report(900001, '2026-12-01', '2026-12-31', 'not_purchase', 1, 50);
    $assert($salesDevelopment['meta']['total'] === 0, 'converted inquiry items are excluded from the Sales Development report');
    $silverSlip = $repo->convertToDocument(900001, 0, $silverOrder['order']['sales_refno'], 'orderslip');
    $silverLedger = $customerRepo->getCustomerLedger('SILVER-INQUIRY', 'detailed', 'all', null, null, 900001);
    $assert($silverLedger['totals']['debit'] === 15900.0, 'full Silver inquiry-to-document flow bills 900 once plus the qualifier');
    $assert(str_contains($silverLedger['rows'][1]['remarks'], '10% SILVER DISCOUNT'), 'full Silver flow displays the posted discount remark');

    // Case 184: an order linked only from the order side still removes the inquiry item, and an
    // unconverted inquiry whose item the customer bought on a separate order slip is left out.
    $insert('tblinquiry', ['lmain_id' => 900001, 'lrefno' => 'SDR-ORDER-SIDE-REF', 'linqno' => 'INQ-SDR-ORDER-SIDE', 'lcustomerid' => 'CUSTOMER', 'ldate' => '2026-12-01', 'lsubmitstat' => 'Pending', 'IsCancel' => 0]);
    $insert('tblinquiry_item', ['linq_refno' => 'SDR-ORDER-SIDE-REF', 'litem_refno' => 'ITEM', 'litem_id' => 'ITEM', 'lqty' => 1, 'lprice' => 100, 'lapproved' => 1, 'lremark' => 'OnStock']);
    $insert('tbltransaction', ['lmain_id' => 900001, 'lrefno' => 'SDR-ORDER-SIDE-SO', 'lsaleno' => 'SDR-ORDER-SIDE-SO', 'lcustomerid' => 'CUSTOMER', 'ldate' => '2026-12-01', 'lcancel' => 0, 'linquiry_refno' => 'SDR-ORDER-SIDE-REF']);
    $insert('tbltransaction_item', ['lrefno' => 'SDR-ORDER-SIDE-SO', 'litem_refno' => 'ITEM', 'linv_refno' => 'ITEM', 'lqty' => 1, 'lprice' => 100, 'lcancel' => 0]);
    $insert('tblinquiry', ['lmain_id' => 900001, 'lrefno' => 'SDR-LATER-REF', 'linqno' => 'INQ-SDR-LATER', 'lcustomerid' => 'SILVER-INQUIRY', 'ldate' => '2026-12-01', 'lsubmitstat' => 'Pending', 'IsCancel' => 0]);
    $insert('tblinquiry_item', ['linq_refno' => 'SDR-LATER-REF', 'litem_refno' => 'ITEM', 'litem_id' => 'ITEM', 'lqty' => 1, 'lprice' => 100, 'lapproved' => 1, 'lremark' => 'OnStock']);
    // Legacy order slip lines keep the item id in linv_refno with a blank litem_refno.
    $insert('tblinquiry', ['lmain_id' => 900001, 'lrefno' => 'SDR-LEGACY-REF', 'linqno' => 'INQ-SDR-LEGACY', 'lcustomerid' => 'SDR-LEGACY-BUYER', 'ldate' => '2026-12-02', 'lsubmitstat' => 'Pending', 'IsCancel' => 0]);
    $insert('tblinquiry_item', ['linq_refno' => 'SDR-LEGACY-REF', 'litem_refno' => 'ITEM', 'litem_id' => 'ITEM', 'lqty' => 1, 'lprice' => 100, 'lapproved' => 1, 'lremark' => 'OnStock']);
    $insert('tbldelivery_receipt', ['lmain_id' => 900001, 'lrefno' => 'SDR-LEGACY-OS', 'linvoice_no' => 'SDR-LEGACY-OS', 'lcustomerid' => 'SDR-LEGACY-BUYER', 'ldate' => '2026-12-05', 'lcancel' => 0]);
    $insert('tbldelivery_receipt_items', ['lor_refno' => 'SDR-LEGACY-OS', 'litem_refno' => '', 'linv_refno' => 'ITEM', 'lqty' => 1, 'lprice' => 100]);
    // Bought before the inquiry only: still a lead.
    $insert('tblinquiry', ['lmain_id' => 900001, 'lrefno' => 'SDR-BEFORE-REF', 'linqno' => 'INQ-SDR-BEFORE', 'lcustomerid' => 'SDR-BEFORE-BUYER', 'ldate' => '2026-12-06', 'lsubmitstat' => 'Pending', 'IsCancel' => 0]);
    $insert('tblinquiry_item', ['linq_refno' => 'SDR-BEFORE-REF', 'litem_refno' => 'ITEM', 'litem_id' => 'ITEM', 'lqty' => 1, 'lprice' => 100, 'lapproved' => 1, 'lremark' => 'OnStock']);
    $insert('tbldelivery_receipt', ['lmain_id' => 900001, 'lrefno' => 'SDR-BEFORE-OS', 'linvoice_no' => 'SDR-BEFORE-OS', 'lcustomerid' => 'SDR-BEFORE-BUYER', 'ldate' => '2026-12-03', 'lcancel' => 0]);
    $insert('tbldelivery_receipt_items', ['lor_refno' => 'SDR-BEFORE-OS', 'litem_refno' => 'ITEM', 'linv_refno' => 'ITEM', 'lqty' => 1, 'lprice' => 100]);
    $insert('tblinquiry', ['lmain_id' => 900001, 'lrefno' => 'SDR-NEVER-REF', 'linqno' => 'INQ-SDR-NEVER', 'lcustomerid' => 'SDR-NEVER-BUYER', 'ldate' => '2026-12-01', 'lsubmitstat' => 'Pending', 'IsCancel' => 0]);
    $insert('tblinquiry_item', ['linq_refno' => 'SDR-NEVER-REF', 'litem_refno' => 'ITEM', 'litem_id' => 'ITEM', 'lqty' => 1, 'lprice' => 100, 'lapproved' => 1, 'lremark' => 'OnStock']);
    $salesDevelopment = (new App\Repositories\SalesDevelopmentReportRepository($db))->report(900001, '2026-12-01', '2026-12-31', 'not_purchase', 1, 50);
    $sdrNumbers = array_column($salesDevelopment['items'], 'inquiry_no');
    $assert(!in_array('INQ-SDR-ORDER-SIDE', $sdrNumbers, true), 'an order linked only by linquiry_refno removes the inquiry item from the Sales Development report');
    $assert(!in_array('INQ-SDR-LATER', $sdrNumbers, true), 'an item bought later on a separate order slip is left out of the Sales Development report');
    $assert(!in_array('INQ-SDR-LEGACY', $sdrNumbers, true), 'an item bought later on a legacy order slip line (linv_refno only) is left out');
    $assert(in_array('INQ-SDR-BEFORE', $sdrNumbers, true), 'an item bought only before the inquiry stays on the Sales Development report');
    $assert(in_array('INQ-SDR-NEVER', $sdrNumbers, true), 'an item the customer never bought stays on the Sales Development report');
    $assert($salesDevelopment['meta']['total'] === count($salesDevelopment['items']), 'the Sales Development total counts only the rows still shown');
    $sdrSummary = (new App\Repositories\SalesDevelopmentReportRepository($db))->summary(900001, '2026-12-01', '2026-12-31', 'not_purchase', 1, 50);
    $assert(array_sum(array_map('intval', array_column($sdrSummary['items'], 'inquiry_count'))) === count($salesDevelopment['items']), 'the demand summary leaves out items bought later too');

    $seedOrder('SO-SILVER-SECOND', '');
    $pdo->exec("UPDATE tbltransaction SET lcustomerid = 'SILVER-INQUIRY', ldate = '2026-12-03' WHERE lrefno = 'SO-SILVER-SECOND'");
    (new App\Repositories\VipDocumentDiscountRepository($db))->upsertFromPayload(900001, 'sales_order', 'SO-SILVER-SECOND', 'SILVER-INQUIRY', '2026-12-03', 200.0, ['vip_applied' => 1, 'vip_tier' => 'silver', 'vip_percentage' => 10]);
    $secondSilver = $repo->convertToDocument(900001, 0, 'SO-SILVER-SECOND', 'invoice');
    $secondSilverVip = (new App\Repositories\VipDocumentDiscountRepository($db))->get('invoice', $secondSilver['document']['invoice']['invoice_refno']);
    $assert($secondSilverVip['vip_applied'] === 0 && $secondSilverVip['total_to_pay'] === 200.0, 'excluding the same conversion never grants a second Silver benefit in the month');

    // Discount annotations describe the saved posting without creating an adjustment.
    $vip = new App\Repositories\VipDocumentDiscountRepository($db);
    foreach (['orderslip' => 'silver', 'invoice' => 'gold'] as $type => $tier) {
        $orderRef = 'SO-DISCOUNT-' . strtoupper($tier);
        $seedOrder($orderRef, '');
        $vip->upsertFromPayload(900001, 'sales_order', $orderRef, 'CUSTOMER', '2026-11-05', 200.0, [
            'vip_applied' => 1, 'vip_tier' => $tier, 'vip_percentage' => 10,
        ]);
        $converted = $repo->convertToDocument(900001, 0, $orderRef, $type);
        $docType = $type === 'invoice' ? 'invoice' : 'order_slip';
        $docRef = (string) $converted['document'][$docType][$docType . '_refno'];
        $table = $type === 'invoice' ? 'tblinvoice_list' : 'tbldelivery_receipt';
        $expected = 'ADJUSTMENT: 10% ' . strtoupper($tier) . ' DISCOUNT AND ORDER REF: ' . $orderRef;
        $findDiscountRow = static function (array $report) use ($docRef): array {
            foreach ($report['rows'] as $row) if ($row['ref_no'] === $docRef) return $row;
            throw new RuntimeException('Discounted debit missing');
        };
        $pdo->prepare("UPDATE tblledger SET lremarks = 'Original note' WHERE lrefno = ?")->execute([$docRef]);
        $report = $customerRepo->getCustomerLedger('CUSTOMER', 'detailed', 'all', null, null, 900001);
        $line = $findDiscountRow($report);
        $assert($line['remarks'] === 'ORIGINAL NOTE; ' . $expected, $tier . ' remarks preserve the existing note and saved SO reference');
        $assert($line['debit'] === 180.0, $tier . ' annotation leaves the already-discounted debit unchanged');
        $assert($repo->convertToDocument(900001, 0, $orderRef, $type)['created'] === false, $tier . ' repeated conversion reuses its document');
        $clone('tblledger', 'lrefno', $docRef, $docRef);
        $clone($table, 'lrefno', $docRef, $docRef);
        $repeated = $customerRepo->getCustomerLedger('CUSTOMER', 'detailed', 'all', null, null, 900001);
        $assert(count(array_filter($repeated['rows'], static fn(array $r): bool => $r['ref_no'] === $docRef)) === 1, $tier . ' duplicate debit and header still yield one annotated row');
        $assert($findDiscountRow($repeated)['remarks'] === $line['remarks'], $tier . ' repeated reads do not append duplicate remarks');
        $assert($repeated['totals'] === $report['totals'], $tier . ' duplicate sources do not change totals during annotation');
        $summaryReport = $customerRepo->getCustomerLedger('CUSTOMER', 'summary', 'all', null, null, 900001);
        $assert($summaryReport['totals']['balance'] === $report['totals']['balance'], $tier . ' annotated detail still agrees with summary');
        $pdo->prepare('UPDATE tblledger SET lremarks = ? WHERE lrefno = ?')->execute([$expected, $docRef]);
        $alreadyAnnotated = $customerRepo->getCustomerLedger('CUSTOMER', 'detailed', 'all', null, null, 900001);
        $assert($findDiscountRow($alreadyAnnotated)['remarks'] === $expected, $tier . ' already stored annotation is not repeated');
        $pdo->prepare("UPDATE {$table} SET lstatus = 'Unposted' WHERE lrefno = ?")->execute([$docRef]);
        $pdo->prepare("UPDATE tblledger SET lremarks = '' WHERE lrefno = ?")->execute([$docRef]);
        $unposted = $customerRepo->getCustomerLedger('CUSTOMER', 'detailed', 'all', null, null, 900001);
        $assert($findDiscountRow($unposted)['remarks'] === '', $tier . ' unposted source receives no discount label');
        $pdo->prepare("UPDATE {$table} SET lstatus = 'Posted' WHERE lrefno = ?")->execute([$docRef]);
        $pdo->prepare('UPDATE tblvip_document_discount SET lapplied = 0 WHERE ldocument_type = ? AND ldocument_refno = ?')->execute([$docType, $docRef]);
        $notApplied = $customerRepo->getCustomerLedger('CUSTOMER', 'detailed', 'all', null, null, 900001);
        $assert($findDiscountRow($notApplied)['remarks'] === '', $tier . ' eligible but unapplied benefit receives no discount label');
        $pdo->prepare('UPDATE tblvip_document_discount SET lapplied = 1, lmain_id = 900002 WHERE ldocument_type = ? AND ldocument_refno = ?')->execute([$docType, $docRef]);
        $foreign = $customerRepo->getCustomerLedger('CUSTOMER', 'detailed', 'all', null, null, 900001);
        $assert($findDiscountRow($foreign)['remarks'] === '', $tier . ' another tenant discount is not disclosed');
        $pdo->prepare('UPDATE tblvip_document_discount SET lmain_id = 900001, lpercentage = 7.50 WHERE ldocument_type = ? AND ldocument_refno = ?')->execute([$docType, $docRef]);
        $custom = $customerRepo->getCustomerLedger('CUSTOMER', 'detailed', 'all', null, null, 900001);
        $assert(str_contains($findDiscountRow($custom)['remarks'], '7.5%'), $tier . ' uses recorded percentage instead of hardcoding ten percent');
        $stored = $pdo->query('SELECT * FROM tblledger ORDER BY lid')->fetchAll(PDO::FETCH_ASSOC);
        $customerRepo->getCustomerLedger('CUSTOMER', 'detailed', 'custom', '2026-11-01', '2026-11-30', 900001);
        $assert($stored === $pdo->query('SELECT * FROM tblledger ORDER BY lid')->fetchAll(PDO::FETCH_ASSOC), $tier . ' annotation reads never modify ledger storage');
    }
    $assert(array_filter($allLedger['rows'], static fn(array $row): bool => str_contains($row['remarks'], 'ADJUSTMENT:')) === [], 'regular and non-sale ledger entries receive no VIP remark');
    $insert('tblpatient', ['lmain_id' => 900001, 'lsessionid' => 'VIP-REPOST', 'lcompany' => 'VIP repost customer', 'ldeleted' => 0]);
    $seedOrder('SO-VIP-REPOST', 'TT-01572');
    $pdo->exec("UPDATE tbltransaction SET lcustomerid = 'VIP-REPOST' WHERE lrefno = 'SO-VIP-REPOST'");
    $pdo->exec("UPDATE tbltransaction_item SET lqty = 6, lprice = 1500 WHERE lrefno = 'SO-VIP-REPOST'");
    $converted = $repo->convertToDocument(900001, 0, 'SO-VIP-REPOST', 'invoice');
    $invoice = $converted['document']['invoice'];
    $invoiceRef = $invoice['invoice_refno'];
    $vip->upsertFromPayload(900001, 'invoice', $invoiceRef, 'VIP-REPOST', '2026-11-05', 0.0, [
        'vip_applied' => 1, 'vip_tier' => 'silver', 'vip_percentage' => 10,
    ]);
    $getDebits = $pdo->prepare("SELECT ldebit FROM tblledger WHERE lrefno = ? AND ltype = 'Debit'");
    $getDebits->execute([$invoiceRef]);
    $assert(array_map('floatval', $getDebits->fetchAll(PDO::FETCH_COLUMN)) === [9000.0], 'fixture starts with an applied percentage and a full-price debit');

    $invoiceRepository = new InvoiceRepository($db);
    $invoiceRepository->applyAction(900001, $invoiceRef, 'post', []);
    $getDebits->execute([$invoiceRef]);
    $assert(array_map('floatval', $getDebits->fetchAll(PDO::FETCH_COLUMN)) === [8100.0], 'posting recalculates a stale saved discount and corrects the existing debit');
    $assert($vip->get('invoice', $invoiceRef)['vip_discount_amount'] === 900.0, 'posting synchronizes the discount amount used in reports');

    $invoiceRepository->applyAction(900001, $invoiceRef, 'unpost', []);
    $getDebits->execute([$invoiceRef]);
    $assert($getDebits->fetchAll(PDO::FETCH_COLUMN) === [], 'unposting the discounted invoice withdraws its debit');
    $reposted = $repo->convertToDocument(900001, 0, 'SO-VIP-REPOST', 'invoice')['document']['invoice'];
    $getDebits->execute([$reposted['invoice_refno']]);
    $assert($reposted['invoice_no'] === $invoice['invoice_no'], 'reposting preserves the invoice number');
    $assert(array_map('floatval', $getDebits->fetchAll(PDO::FETCH_COLUMN)) === [8100.0], 'reposting carries the applied invoice discount onto exactly one net debit');
    $repostedLedger = $customerRepo->getCustomerLedger('VIP-REPOST', 'detailed', 'all', null, null, 900001);
    $assert(count($repostedLedger['rows']) === 1
        && $repostedLedger['totals']['debit'] === 8100.0
        && str_contains($repostedLedger['rows'][0]['remarks'], '10% SILVER DISCOUNT'),
        'customer ledger shows the net invoice and its Silver discount without an adjustment');
    $clone('tblinvoice_list', 'lrefno', $reposted['invoice_refno'], $reposted['invoice_refno']);
    $clone('tblinvoice_itemrec', 'linvoice_refno', $reposted['invoice_refno'], $reposted['invoice_refno']);
    $reject(
        fn() => $invoiceRepository->applyAction(900001, $reposted['invoice_refno'], 'post', []),
        'multiple active headers'
    );
    $getDebits->execute([$reposted['invoice_refno']]);
    $assert(array_map('floatval', $getDebits->fetchAll(PDO::FETCH_COLUMN)) === [8100.0], 'ambiguous legacy duplicates leave the original net debit intact');
    // Imported copies carrying their own stock-out are repaired together with that stock-out.
    $insert('tblpatient', ['lmain_id' => 900001, 'lsessionid' => 'STOCK-CUSTOMER', 'lcompany' => 'Stock customer', 'ldeleted' => 0]);
    $seedOrder('SO-STOCK', '');
    $pdo->exec("UPDATE tbltransaction SET lcustomerid = 'STOCK-CUSTOMER' WHERE lrefno = 'SO-STOCK'");
    $stockRef = (string) $repo->convertToDocument(900001, 0, 'SO-STOCK', 'orderslip')['document']['order_slip']['order_slip_refno'];
    foreach (['STOCK-COPY', 'STOCK-EXTRA'] as $copy) {
        foreach ([['tbldelivery_receipt', 'lrefno'], ['tbldelivery_receipt_items', 'lor_refno'], ['tblledger', 'lrefno'], ['tblinventory_logs', 'lrefno']] as [$table, $column]) {
            $clone($table, $column, $stockRef, $copy);
        }
    }
    $clone('tblinventory_logs', 'lrefno', $stockRef, 'STOCK-EXTRA');
    $stockRepair = new SalesDocumentDuplicateRepair($db);
    $stockPreview = $stockRepair->run(null, 'STOCK-CUSTOMER');
    $assert($stockPreview['documents'] === 1 && $stockPreview['inventory_rows'] === 1, 'repair accepts a copy whose stock-out mirrors its own items');
    $assert(in_array('stock movement does not mirror the document items', array_column($stockPreview['skipped'], 'reason'), true), 'repair preserves a copy with extra stock movement');
    $pdo->exec("UPDATE tbltransaction SET ldr_refno = 'STOCK-COPY' WHERE lrefno = 'SO-STOCK'");
    $laterOnly = $stockRepair->run(null, 'STOCK-CUSTOMER', true);
    $assert($laterOnly['documents'] === 0 && in_array('sales order links to a later copy', array_column($laterOnly['skipped'], 'reason'), true), 'later-only mode keeps the earlier document when the order links to a later copy');
    $pdo->prepare('UPDATE tbltransaction SET ldr_refno = ? WHERE lrefno = ?')->execute([$stockRef, 'SO-STOCK']);
    $stockArchive = $archive . '.stock';
    try {
        $applied = $stockRepair->run($stockArchive, 'STOCK-CUSTOMER', true);
        $count = static fn (string $sql, string $ref): int => (int) (function () use ($pdo, $sql, $ref) { $stmt = $pdo->prepare($sql); $stmt->execute([$ref]); return $stmt->fetchColumn(); })();
        $assert($applied['documents'] === 1 && $count('SELECT lcancel FROM tbldelivery_receipt WHERE lrefno = ?', 'STOCK-COPY') === 1, 'later duplicate copy is cancelled');
        $assert($count('SELECT COUNT(*) FROM tblinventory_logs WHERE lrefno = ?', 'STOCK-COPY') === 0 && $count('SELECT COUNT(*) FROM tblledger WHERE lrefno = ?', 'STOCK-COPY') === 0, 'duplicate stock-out and debit are removed');
        $assert($count('SELECT COUNT(*) FROM tblinventory_logs WHERE lrefno = ?', $stockRef) === 1 && $count('SELECT COUNT(*) FROM tblledger WHERE lrefno = ?', $stockRef) === 1, 'kept document keeps its stock-out and debit');
        $assert(count(json_decode(file_get_contents($stockArchive), true)['repairs'][0]['inventory']) === 1, 'archive includes the removed stock movement');
    } finally {
        if (is_file($stockArchive)) unlink($stockArchive);
    }
    echo "Sales document duplicate regression: {$passed} checks passed.\n";
} finally {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    unset($pdo, $db);
    $admin->exec("DROP DATABASE `{$databaseName}`");
    if (is_file($archive)) unlink($archive);
}
