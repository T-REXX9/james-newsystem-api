<?php

declare(strict_types=1);

// Every way staff can give, change or remove a discount must name the person,
// the document and the amount before and after, or not be saved at all.
// Real MySQL in a disposable database. No business records are used.
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Config;
use App\Controllers\ProfitProtectionController;
use App\Controllers\VipTierSettingsController;
use App\Database;
use App\Repositories\AdjustmentEntryRepository;
use App\Repositories\ContactsRepository;
use App\Repositories\CustomerDatabaseRepository;
use App\Repositories\CustomerRequestRepository;
use App\Repositories\InvoiceRepository;
use App\Repositories\LoyaltyDiscountRepository;
use App\Repositories\OrderSlipRepository;
use App\Repositories\ProfitProtectionRepository;
use App\Repositories\ReferralDiscountRepository;
use App\Repositories\SalesInquiryRepository;
use App\Repositories\SalesOrderRepository;
use App\Repositories\SalesReturnRepository;
use App\Repositories\SpecialPriceRepository;
use App\Repositories\VipTierSettingsRepository;
use App\Support\ActivityAuditSafetyNet;

const MAIN = 900001;
const STAFF = 71;

$source = app_config();
if ($source->appEnv !== 'local') throw new RuntimeException('This database regression may run only in local');
$databaseName = 'codex_discount_audit_test_' . bin2hex(random_bytes(5));
$config = new Config('local', true, '*', $source->authSecret, 3600, $source->dbHost, $source->dbPort, $databaseName, $source->dbUser, $source->dbPass);
$admin = (new Database($source))->pdo();
$admin->exec("CREATE DATABASE `{$databaseName}`");
$rulesFile = sys_get_temp_dir() . '/' . $databaseName . '.json';
ini_set('error_log', '/dev/null');
// Posting an invoice advances this shared counter file; put it back afterwards.
$counterFile = dirname(__DIR__) . '/storage/invoice-number-sequence.json';
$counter = is_file($counterFile) ? file_get_contents($counterFile) : null;

$passed = 0;
$failed = 0;
$check = static function (bool $ok, string $label, mixed $detail = null) use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo $ok ? 'PASS: ' : 'FAIL: ', $label, $ok || $detail === null ? '' : ' => ' . json_encode($detail, JSON_UNESCAPED_SLASHES), "\n";
};

try {
    $db = new Database($config);
    $pdo = $db->pdo();
    foreach ($admin->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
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
    $insert('tblaccount', ['lid' => STAFF, 'lmother_id' => MAIN, 'lfname' => 'Dana', 'llname' => 'Cruz', 'lstatus' => 1]);
    $insert('tblaccount', ['lid' => 72, 'lmother_id' => MAIN, 'lfname' => 'Other', 'llname' => 'Person', 'lstatus' => 1]);
    $insert('tblinventory_item', ['lid' => 1, 'lmain_id' => MAIN, 'lsession' => 'ITEM', 'litemcode' => 'PART', 'lpartno' => 'PART']);
    foreach (['AAA' => 1000, 'VIP 1' => 900, 'VIP2' => 800] as $name => $price) {
        $insert('tblinventory_price', ['linv_refno' => 'ITEM', 'lprice_name' => $name, 'lprice_amt' => $price]);
    }
    $insert('tblinventory_logs', ['linvent_id' => 'ITEM', 'linventory_id' => 1, 'lin' => 1000, 'lout' => 0, 'lwarehouse' => 'WH1', 'lrefno' => 'QA-STOCK']);
    // VIP: bought enough last month to earn 10%. PLAIN: no VIP. FRIEND: a referred buyer.
    $lastMonth = date('Y-m-15', strtotime('first day of last month'));
    foreach (['VIP' => ['VIP Customer', 500000], 'PLAIN' => ['Plain Customer', 0], 'FRIEND' => ['Friend Customer', 500]] as $id => [$name, $bought]) {
        $insert('tblpatient', ['lmain_id' => MAIN, 'lsessionid' => $id, 'lpatient_code' => 'C-' . $id, 'lcompany' => $name, 'lprice_group' => '', 'ldeleted' => 0, 'lstatus' => 1]);
        if ($bought > 0) {
            $insert('tblinvoice_list', ['lmain_id' => MAIN, 'lrefno' => 'OLD-' . $id, 'linvoice_no' => 'T-1' . strlen($id), 'lcustomerid' => $id, 'ldate' => $lastMonth, 'lstatus' => 'Posted', 'lcancel' => 0, 'lcancel_invoice' => 0]);
            $insert('tblinvoice_itemrec', ['linvoice_refno' => 'OLD-' . $id, 'litemcode' => 'PART', 'linv_refno' => 'ITEM', 'lqty' => 1, 'lprice' => $bought]);
            $insert('tblledger', ['lmainid' => MAIN, 'lcustomerid' => $id, 'lrefno' => 'OLD-' . $id, 'lref_name' => 'Invoice', 'ltype' => 'Debit', 'ldebit' => $bought, 'ldatetime' => $lastMonth . ' 12:00:00']);
        }
    }

    $signIn = static fn(int $user = STAFF) => ActivityAuditSafetyNet::setActor(['sub' => $user, 'main_userid' => MAIN]);
    $signIn();
    $lastId = 0;
    /** Discount entries written since the last look. */
    $entries = static function () use ($pdo, &$lastId): array {
        $stmt = $pdo->prepare("SELECT * FROM tblaudit_trail WHERE lid > ? AND (laction LIKE '%Discount%' OR laction LIKE 'Credit %' OR laction LIKE '%Price%' OR laction LIKE 'Referral %' OR laction LIKE '%Override%' OR laction LIKE '%Update%') ORDER BY lid");
        $stmt->execute([$lastId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $lastId = (int) $pdo->query('SELECT COALESCE(MAX(lid), 0) FROM tblaudit_trail')->fetchColumn();
        return $rows;
    };
    /** One path: who, which document, how much, before and after. */
    $expect = static function (string $label, string $action, string $document, string $old, string $new, string $customer = '') use ($entries, $check): array {
        $rows = $entries();
        foreach ($rows as $row) {
            if ($row['laction'] === $action && $row['lrefno'] === $document && str_contains((string) $row['lold_status'], $old) && str_contains((string) $row['lnew_status'], $new)) {
                $check((int) $row['luser_id'] === STAFF && (int) $row['lmain_id'] === MAIN && str_contains((string) $row['lreason'], $customer) && trim((string) $row['lreason']) !== '', $label, $row);
                return $rows;
            }
        }
        $check(false, $label, array_map(static fn(array $row): array => [$row['laction'], $row['lrefno'], $row['lold_status'], $row['lnew_status']], $rows));
        return $rows;
    };
    $quiet = static function (string $label) use ($entries, $check): void {
        $rows = $entries();
        $check($rows === [], $label, array_map(static fn(array $row): array => [$row['laction'], $row['lrefno'], $row['lold_status'], $row['lnew_status']], $rows));
    };
    $remarks = static function (string $table, string $refno) use ($pdo): array {
        $stmt = $pdo->prepare("SELECT ldiscount_remarks FROM {$table} WHERE lrefno = ?");
        $stmt->execute([$refno]);
        return preg_split('/\n/', (string) $stmt->fetchColumn(), -1, PREG_SPLIT_NO_EMPTY);
    };
    $line = static fn(float $price, int $qty = 1): array => ['item_id' => 'ITEM', 'item_refno' => 'ITEM', 'inv_refno' => 'ITEM', 'item_code' => 'PART', 'part_no' => 'PART', 'qty' => $qty, 'unit_price' => $price, 'remark' => 'OnStock', 'location' => 'WH1'];

    $inquiries = new SalesInquiryRepository($db);
    $orders = new SalesOrderRepository($db);
    $slips = new OrderSlipRepository($db);
    $invoices = new InvoiceRepository($db);
    $credits = new AdjustmentEntryRepository($db);

    echo "\n-- Sales Inquiry\n";
    $inquiry = $inquiries->createInquiry(MAIN, STAFF, ['contact_id' => 'VIP', 'inquiry_no' => 'INQ26-1', 'remarks' => 'Staff note', 'discount_remarks' => 'FORGED', 'items' => [$line(1000)]]);
    $ref = $inquiry['inquiry_refno'];
    $expect('inquiry created with the VIP discount', 'Discount Added (Automatic)', 'INQ26-1', 'None', '10% PHP 100.00', 'VIP Customer');
    $lines = $remarks('tblinquiry', $ref);
    $check(count($lines) === 1 && str_contains($lines[0] ?? '', 'Automatic (saved by Dana Cruz)') && str_contains($lines[0] ?? '', 'None to 10% PHP 100.00'), 'automatic discount has its own remark line', $lines);
    $check(!str_contains(implode($lines), 'FORGED') && $inquiry['remarks'] === 'Staff note', 'a value sent by the browser is ignored and staff remarks are kept', $lines);
    $check(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d \| /', $lines[0] ?? '') === 1 && !str_contains($lines[0] ?? '', $ref), 'line starts with date and time and shows no internal id', $lines);
    $inquiries->updateInquiry(MAIN, $ref, ['items' => [$line(1000)], 'discount_remarks' => 'FORGED'], STAFF);
    $quiet('saving again with nothing changed records nothing');
    $check($remarks('tblinquiry', $ref) === $lines, 'saving again adds no line');
    $inquiries->updateInquiry(MAIN, $ref, ['vip_disabled' => true], STAFF);
    $expect('staff switches the VIP discount off', 'Discount Removed', 'INQ26-1', '10% PHP 100.00', 'Switched off', 'VIP Customer');
    $inquiries->updateInquiry(MAIN, $ref, ['vip_disabled' => false], STAFF);
    $expect('staff switches the VIP discount on', 'Discount Added', 'INQ26-1', 'Switched off', '10% PHP 100.00', 'VIP Customer');
    $check(str_contains(implode("\n", $remarks('tblinquiry', $ref)), '| Dana Cruz | VIP'), 'staff change names the person', $remarks('tblinquiry', $ref));
    $item = $inquiries->addItem(MAIN, $ref, $line(700), STAFF);
    $expect('item added below its normal price', 'Discount Added', 'INQ26-1', 'None', 'PHP 300.00', 'VIP Customer');
    $inquiries->updateItem(MAIN, (int) $item['id'], ['unit_price' => 600], STAFF);
    $expect('item price lowered further', 'Discount Changed', 'INQ26-1', 'PHP 300.00', 'PHP 400.00', 'VIP Customer');
    $inquiries->deleteItem(MAIN, (int) $item['id'], STAFF);
    $expect('discounted item removed', 'Discount Removed', 'INQ26-1', 'PHP 400.00', 'None', 'VIP Customer');
    $pdo->exec("UPDATE tblvip_document_discount SET ldiscount_amount = 55 WHERE ldocument_refno = '{$ref}'");
    $inquiries->recheckVipDiscount(MAIN, $ref);
    $expect('VIP discount rechecked', 'Discount Changed (Automatic)', 'INQ26-1', 'PHP 55.00', '10% PHP 100.00', 'VIP Customer');
    $check($pdo->query("SELECT lnote FROM tblinquiry WHERE lrefno = '{$ref}'")->fetchColumn() === 'Staff note', 'staff remarks never change');

    echo "\n-- Referral discount\n";
    $referrals = new ReferralDiscountRepository($db);
    $referrals->saveSettings(MAIN, STAFF, ['name' => 'Referral Discount', 'percentage' => 5, 'validity_months' => 24, 'active' => true]);
    $settings = $entries();
    $referrals->saveSettings(MAIN, STAFF, ['name' => 'Referral Discount', 'percentage' => 7, 'validity_months' => 24, 'active' => true]);
    $expect('referral percentage changed', 'Discount Rule Changed', 'Referral Discount', '5%', '7%');
    $referral = $referrals->addReferral(MAIN, STAFF, 'PLAIN', 'FRIEND');
    $expect('referral added', 'Referral Added', 'Plain Customer', 'None', 'Friend Customer', 'Plain Customer');
    $plain = $inquiries->createInquiry(MAIN, STAFF, ['contact_id' => 'PLAIN', 'inquiry_no' => 'INQ26-2', 'items' => [$line(1000)]]);
    $quiet('an order without a discount records nothing');
    $inquiries->updateInquiry(MAIN, $plain['inquiry_refno'], ['referral_id' => $referral['id']], STAFF);
    $expect('staff applies the referral discount', 'Discount Added', 'INQ26-2', 'None', '7% PHP 70.00', 'Plain Customer');
    $inquiries->updateInquiry(MAIN, $plain['inquiry_refno'], ['referral_id' => null], STAFF);
    $expect('staff removes the referral discount', 'Discount Removed', 'INQ26-2', '7% PHP 70.00', 'None', 'Plain Customer');
    $referrals->deleteReferral(MAIN, $referral['id']);
    $expect('referral deleted', 'Referral Removed', 'Plain Customer', 'Friend Customer', 'None', 'Plain Customer');

    echo "\n-- Inquiry to Sales Order to Order Slip\n";
    $history = $remarks('tblinquiry', $ref);
    $inquiries->submitInquiryForConversion(MAIN, $ref, STAFF);
    $order = $inquiries->convertToSalesOrder(MAIN, STAFF, $ref)['order'];
    $so = $order['sales_refno'];
    $soNo = $order['sales_no'];
    $expect('discount carried to the sales order', 'Discount Carried Over', $soNo, '10% PHP 100.00', '10% PHP 100.00', 'VIP Customer');
    $check($remarks('tbltransaction', $so) === $history, 'sales order starts with the inquiry history, once', $remarks('tbltransaction', $so));
    $inquiries->convertToSalesOrder(MAIN, STAFF, $ref);
    $quiet('converting again records nothing');
    $orders->recalculateVipDiscount(MAIN, STAFF, $so);
    $entries();
    $check($remarks('tbltransaction', $so) === $history, 'recalculating the same discount adds no line');
    $pdo->exec("UPDATE tblvip_document_discount SET ldiscount_amount = 44 WHERE ldocument_refno = '{$so}'");
    $orders->recalculateVipDiscount(MAIN, STAFF, $so);
    $expect('sales order discount recalculated', 'Discount Changed (Automatic)', $soNo, 'PHP 44.00', '10% PHP 100.00', 'VIP Customer');
    $orders->applyAction(MAIN, $so, 'approve', ['user_id' => STAFF]);
    $entries();
    $before = $remarks('tbltransaction', $so);
    $slip = $orders->convertToDocument(MAIN, STAFF, $so, 'orderslip')['document']['order_slip'];
    $slipRef = $slip['order_slip_refno'];
    $rows = $entries();
    $posted = array_values(array_filter($rows, static fn(array $row): bool => $row['lpage'] === 'Order Slip'));
    $check(count($posted) === 1 && in_array($posted[0]['laction'], ['Discount Posted', 'Discount Carried Over'], true) && $posted[0]['lrefno'] === $slip['slip_no'] && str_contains($posted[0]['lnew_status'], 'PHP 100.00') && (int) $posted[0]['luser_id'] === STAFF, 'discount posted with the order slip', $rows);
    $check($remarks('tbldelivery_receipt', $slipRef) === $before && count(array_unique($before)) === count($before), 'order slip shows the full history once', $remarks('tbldelivery_receipt', $slipRef));
    $check(($slip['discount_remarks'] ?? null) === implode("\n", $before) && ($orders->getSalesOrder(MAIN, $so)['order']['discount_remarks'] ?? null) === implode("\n", $before), 'order screens receive the discount remarks');

    echo "\n-- Manual credit against that order\n";
    $credit = $credits->create(MAIN, (string) STAFF, ['customer_id' => 'VIP', 'type' => 'Credit', 'amount' => 90, 'remark' => '10% VIP GOLD DISCOUNT ORDER REF# ' . $slip['slip_no']]);
    $creditRef = $credit['lrefno'] ?? $credit['refno'];
    $creditNo = $credit['lno'] ?? $credit['no'];
    $expect('discount credit added', 'Discount Added', $creditNo, 'None', '10% PHP 90.00', 'order ' . $slip['slip_no']);
    $now = $remarks('tbldelivery_receipt', $slipRef);
    $check(count($now) === count($before) + 1 && str_contains((string) end($now), "Discount credit {$creditNo} added") && str_contains((string) end($now), '10% VIP GOLD DISCOUNT'), 'the credit shows on the order it names, beside the automatic discount', $now);
    $credits->update(MAIN, $creditRef, ['amount' => 90]);
    $quiet('saving the credit unchanged records nothing');
    $credits->update(MAIN, $creditRef, ['amount' => 80]);
    $expect('discount credit changed', 'Discount Changed', $creditNo, 'PHP 90.00', 'PHP 80.00', 'VIP Customer');
    $credits->action(MAIN, (string) STAFF, $creditRef, 'post');
    $expect('discount credit posted', 'Discount Posted', $creditNo, '(Pending)', '(Posted)', 'VIP Customer');
    $credits->action(MAIN, (string) STAFF, $creditRef, 'unpost');
    $expect('discount credit unposted', 'Discount Unposted', $creditNo, '(Posted)', '(Pending)', 'VIP Customer');
    $credits->delete(MAIN, $creditRef);
    $expect('discount credit deleted', 'Discount Removed', $creditNo, 'PHP 80.00', 'None', 'VIP Customer');
    $now = $remarks('tbldelivery_receipt', $slipRef);
    $check(count($now) === count($before) + 5 && $now === array_unique($now), 'the order keeps one line per credit event', $now);
    foreach (['none' => '10% VIP DISCOUNT', 'unknown' => '10% VIP DISCOUNT ORDER REF# N-D999999', 'two' => "10% VIP DISCOUNT #{$slip['slip_no']}, #T-13"] as $case => $text) {
        $made = $credits->create(MAIN, (string) STAFF, ['customer_id' => 'VIP', 'type' => 'Credit', 'amount' => 10, 'remark' => $text]);
        $expect("credit naming {$case} order is still recorded", 'Discount Added', $made['lno'] ?? $made['no'], 'None', 'PHP 10.00', 'no exact order found');
    }
    $other = $credits->create(MAIN, (string) STAFF, ['customer_id' => 'PLAIN', 'type' => 'Credit', 'amount' => 10, 'remark' => '10% DISCOUNT REF#' . $slip['slip_no']]);
    $expect('credit for another customer is not matched', 'Discount Added', $other['lno'] ?? $other['no'], 'None', 'PHP 10.00', 'no exact order found');
    $check($remarks('tbldelivery_receipt', $slipRef) === $now, 'unmatched credits add nothing to any order');

    echo "\n-- Sales return\n";
    $returns = new SalesReturnRepository($db);
    $insert('tblcredit_memo', ['lmainid' => MAIN, 'lrefno' => 'RETURN', 'lcredit_no' => 'CM-1', 'lcustomer' => 'VIP', 'clname' => 'VIP Customer', 'ltype' => 'OR', 'linvoice_refno' => $slipRef, 'lstatus' => 'Pending', 'ldiscount_amt' => 0, 'ldate' => date('Y-m-d'), 'created_at' => date('Y-m-d H:i:s')]);
    try {
        $returns->update(MAIN, 'RETURN', ['discount_amt' => 25], STAFF);
        $expect('return discount entered', 'Return Discount Added', 'CM-1', 'None', 'PHP 25.00', 'VIP Customer');
    } catch (Throwable $e) {
        $check(false, 'return discount entered', $e->getMessage());
        $entries();
    }
    $itemReturned = $returns->addItem(MAIN, 'RETURN', ['item_code' => 'PART', 'part_no' => 'PART', 'linv_refno' => 'ITEM', 'qty' => 1, 'unit_price' => 1000, 'discount' => 50]);
    $expect('returned item with a discount', 'Return Discount Changed', 'CM-1', 'PHP 25.00', 'PHP 50.00', 'VIP Customer');
    $returns->deleteItem(MAIN, (int) $itemReturned['id']);
    $expect('returned item removed', 'Return Discount Changed', 'CM-1', 'items PHP 50.00', 'PHP 25.00', 'VIP Customer');
    $returns->delete(MAIN, 'RETURN');
    $expect('sales return deleted', 'Return Discount Removed', 'CM-1', 'PHP 25.00', 'None', 'VIP Customer');
    $insert('tblcredit_memo', ['lmainid' => MAIN, 'lrefno' => 'RETURN2', 'lcredit_no' => 'CM-2', 'lcustomer' => 'VIP', 'clname' => 'VIP Customer', 'ltype' => 'OR', 'linvoice_refno' => $slipRef, 'lstatus' => 'Posted', 'ldiscount_amt' => 30, 'ldate' => date('Y-m-d')]);
    $returns->unpost(MAIN, STAFF, 'RETURN2');
    $expect('sales return unposted', 'Return Discount Unposted', 'CM-2', '(Posted)', '(Pending)', 'VIP Customer');

    echo "\n-- Order slip and invoice edits, unpost, cancel, restore\n";
    $pdo->exec("UPDATE tblcredit_memo SET lstatus = 'Cancelled', linvoice_refno = ''");
    $slipLines = $remarks('tbldelivery_receipt', $slipRef);
    $added = $slips->addItem(MAIN, STAFF, $slipRef, $line(650));
    $expect('order slip item below its normal price', 'Discount Added', $slip['slip_no'], 'None', 'PHP 350.00', 'VIP Customer');
    $slips->updateItem(MAIN, (int) $added['id'], ['unit_price' => 900]);
    $expect('order slip item price changed', 'Discount Changed', $slip['slip_no'], 'PHP 350.00', 'PHP 100.00', 'VIP Customer');
    $slips->deleteItem(MAIN, (int) $added['id']);
    $expect('order slip item removed', 'Discount Removed', $slip['slip_no'], 'PHP 100.00', 'None', 'VIP Customer');
    $slipLines = $remarks('tbldelivery_receipt', $slipRef);
    $orders->applyAction(MAIN, $so, 'unpost', ['user_id' => STAFF, 'reason' => 'Wrong price']);
    $rows = $expect('unposting removes the slip discount', 'Discount Unposted', $slip['slip_no'], '10% PHP 100.00', 'None', 'Wrong price');
    $soLines = $remarks('tbltransaction', $so);
    $check(array_slice($soLines, 0, count($slipLines)) === $slipLines || array_diff($slipLines, $soLines) === [], 'the slip history goes back to the sales order', $soLines);
    $check(str_contains(implode("\n", $soLines), 'unposted, its discount no longer counts'), 'the unposting has its own line', $soLines);
    $orders->applyAction(MAIN, $so, 'approve', ['user_id' => STAFF]);
    $entries();
    $again = $orders->convertToDocument(MAIN, STAFF, $so, 'orderslip')['document']['order_slip'];
    $entries();
    $soLines = $remarks('tbltransaction', $so);
    $check($remarks('tbldelivery_receipt', $again['order_slip_refno']) === $soLines && $soLines === array_unique($soLines), 'reposting repeats no line', $remarks('tbldelivery_receipt', $again['order_slip_refno']));
    $slips->cancelOrderSlip(MAIN, $again['order_slip_refno'], 'Customer backed out');
    $expect('order slip cancelled', 'Discount Cancelled', $again['slip_no'], '10% PHP 100.00', 'None', 'Customer backed out');

    $direct = $orders->createSalesOrder(MAIN, STAFF, ['contact_id' => 'VIP', 'sales_no' => 'NSO-7', 'remarks' => 'Order note', 'items' => [$line(800)]]);
    $directRef = $direct['order']['sales_refno'] ?? $direct['sales_refno'];
    $rows = $expect('sales order created directly with a price cut', 'Discount Added', 'NSO-7', 'None', 'PHP 200.00', 'VIP Customer');
    $extra = $orders->addItem(MAIN, STAFF, $directRef, $line(500));
    $expect('sales order item below its normal price', 'Discount Changed', 'NSO-7', 'PHP 200.00', 'PHP 700.00', 'VIP Customer');
    $orders->updateItem(MAIN, (int) $extra['id'], ['unit_price' => 1000]);
    $expect('sales order item price restored', 'Discount Changed', 'NSO-7', 'PHP 700.00', 'PHP 200.00', 'VIP Customer');
    $orders->deleteItem(MAIN, (int) $extra['id']);
    $entries();
    $orders->updateSalesOrder(MAIN, $directRef, ['remarks' => 'Order note', 'items' => [$line(750)], 'discount_remarks' => 'FORGED']);
    $expect('sales order saved with a lower price', 'Discount Changed', 'NSO-7', 'PHP 200.00', 'PHP 250.00', 'VIP Customer');
    $check(!str_contains(implode($remarks('tbltransaction', $directRef)), 'FORGED') && $pdo->query("SELECT lnote FROM tbltransaction WHERE lrefno = '{$directRef}'")->fetchColumn() === 'Order note', 'sales order ignores a sent value and keeps staff remarks');
    $orders->cancelSalesOrder(MAIN, $directRef, 'Duplicate order');
    $expect('sales order cancelled', 'Discount Cancelled', 'NSO-7', 'PHP 250.00', 'None', 'Duplicate order');
    $orders->applyAction(MAIN, $directRef, 'submit', ['user_id' => STAFF]);
    $expect('cancelled sales order brought back', 'Discount Restored', 'NSO-7', 'PHP 250.00', 'PHP 250.00', 'VIP Customer');

    $orders->applyAction(MAIN, $directRef, 'approve', ['user_id' => STAFF]);
    $invoice = $orders->convertToDocument(MAIN, STAFF, $directRef, 'invoice')['document']['invoice'];
    $invoiceRef = $invoice['invoice_refno'];
    $expect('discount posted with the invoice', $invoice['status'] === 'Posted' ? 'Discount Posted' : 'Discount Carried Over', $invoice['invoice_no'], 'PHP 250.00', 'PHP 250.00', 'VIP Customer');
    $check($remarks('tblinvoice_list', $invoiceRef) === $remarks('tbltransaction', $directRef) && ($invoice['discount_remarks'] ?? '') !== '', 'invoice shows the full history once', $remarks('tblinvoice_list', $invoiceRef));
    $added = $invoices->addItem(MAIN, STAFF, $invoiceRef, $line(400));
    $expect('invoice item below its normal price', 'Discount Changed', $invoice['invoice_no'], 'PHP 250.00', 'PHP 850.00', 'VIP Customer');
    $invoices->updateItem(MAIN, (int) $added['id'], ['unit_price' => 700]);
    $expect('invoice item price changed', 'Discount Changed', $invoice['invoice_no'], 'PHP 850.00', 'PHP 550.00', 'VIP Customer');
    $invoices->deleteItem(MAIN, (int) $added['id']);
    $expect('invoice item removed', 'Discount Changed', $invoice['invoice_no'], 'PHP 550.00', 'PHP 250.00', 'VIP Customer');
    $invoices->cancelInvoice(MAIN, $invoiceRef, 'Wrong customer');
    $expect('invoice cancelled', 'Discount Cancelled', $invoice['invoice_no'], 'PHP 250.00', 'None', 'Wrong customer');
    $inquiries->createInquiry(MAIN, STAFF, ['contact_id' => 'VIP', 'inquiry_no' => 'INQ26-3', 'inquiry_refno' => 'CANCEL-ME', 'items' => [$line(900)]]);
    $entries();
    $inquiries->cancelInquiry(MAIN, 'CANCEL-ME', STAFF);
    $expect('inquiry cancelled', 'Discount Cancelled', 'INQ26-3', 'PHP 100.00', 'None', 'VIP Customer');

    echo "\n-- VIP 3 customers\n";
    $insert('tblpatient', ['lmain_id' => MAIN, 'lsessionid' => 'THREE', 'lpatient_code' => 'C-THREE', 'lcompany' => 'Third Customer', 'lprice_group' => 'vip 3', 'ldeleted' => 0, 'lstatus' => 1]);
    $pdo->exec("UPDATE tblinventory_price SET lprice_amt = 0 WHERE linv_refno = 'ITEM' AND lprice_name = 'VIP3'");
    $inquiries->createInquiry(MAIN, STAFF, ['contact_id' => 'THREE', 'inquiry_no' => 'INQ26-4', 'items' => [$line(1000)]]);
    $quiet('VIP 3 customer at the regular price records nothing');
    $inquiries->createInquiry(MAIN, STAFF, ['contact_id' => 'THREE', 'inquiry_no' => 'INQ26-5', 'items' => [$line(800)]]);
    $expect('VIP 3 customer below the regular price', 'Discount Added', 'INQ26-5', 'None', '20% PHP 200.00', 'Third Customer');
    $pdo->exec("DELETE FROM tblinventory_price WHERE linv_refno = 'ITEM' AND lprice_name = 'VIP3'");
    $insert('tblinventory_price', ['linv_refno' => 'ITEM', 'lprice_name' => 'VIP3', 'lprice_amt' => 800]);
    $inquiries->createInquiry(MAIN, STAFF, ['contact_id' => 'THREE', 'inquiry_no' => 'INQ26-6', 'items' => [$line(800)]]);
    $quiet('VIP 3 customer at the VIP 3 price records nothing');

    echo "\n-- Rules, settings and customer codes\n";
    $claims = ['sub' => STAFF, 'main_userid' => MAIN, 'user_type' => '1'];
    $vipSettings = new VipTierSettingsRepository($db);
    $vipSettings->setConfig(MAIN, STAFF, ['discount_percentage' => 10, 'one_time_discount_threshold' => 15000, 'unlimited_discount_threshold' => 30000]);
    $entries();
    (new VipTierSettingsController($vipSettings))->update([], [], ['main_id' => MAIN, 'user_id' => 72, '__auth_claims' => $claims, 'discount_percentage' => 12, 'one_time_discount_threshold' => 15000, 'unlimited_discount_threshold' => 30000]);
    $rows = $entries();
    $check(count($rows) === 1 && (int) $rows[0]['luser_id'] === STAFF && str_starts_with($rows[0]['lold_status'], '10%') && str_starts_with($rows[0]['lnew_status'], '12%'), 'VIP settings change names the signed-in user, not the one sent', $rows);
    $loyalty = new LoyaltyDiscountRepository($db, $rulesFile);
    $rule = $loyalty->createRule(['name' => 'Big buyer', 'discount_type' => 'monthly_volume', 'min_purchase_amount' => 5000, 'discount_percentage' => 3], MAIN);
    $expect('loyalty rule added', 'Discount Rule Added', 'Big buyer', 'None', '3%');
    $loyalty->updateRule($rule['id'], ['discount_percentage' => 4], MAIN);
    $expect('loyalty rule changed', 'Discount Rule Changed', 'Big buyer', '3%', '4%');
    $loyalty->updateStatus($rule['id'], false, MAIN);
    $expect('loyalty rule switched off', 'Discount Rule Changed', 'Big buyer', 'on', 'off');
    $loyalty->deleteRule($rule['id'], MAIN);
    $expect('loyalty rule removed', 'Discount Rule Removed', 'Big buyer', '4%', 'None');
    $special = new SpecialPriceRepository($db);
    $special->createSpecialPrice(MAIN, ['item_session' => 'ITEM', 'type' => 'Fix Amount', 'amount' => 500]);
    $expect('special price added', 'Special Price Added', 'PART', 'None', '500.00');
    $special->updateSpecialPrice(MAIN, 'ITEM', ['type' => 'Fix Amount', 'amount' => 450]);
    $expect('special price changed', 'Special Price Changed', 'PART', '500.00', '450.00');
    $special->addCustomer(MAIN, 'ITEM', 'VIP');
    $expect('customer given the special price', 'Special Price Changed', 'PART', '450.00', 'who gets it changed', 'VIP Customer');
    $special->removeCustomer(MAIN, 'ITEM', 'VIP');
    $expect('customer taken off the special price', 'Special Price Changed', 'PART', '450.00', 'who gets it changed', 'VIP Customer');
    $special->deleteSpecialPrice(MAIN, 'ITEM');
    $expect('special price removed', 'Special Price Removed', 'PART', '450.00', 'None');
    $customers = new CustomerDatabaseRepository($db);
    $customers->updateCustomer(MAIN, 'PLAIN', ['price_group' => 'VIP2', 'user_id' => STAFF]);
    $expect('customer price code changed', 'Customer Price Code Changed', 'C-PLAIN', '', 'VIP2', 'Plain Customer');
    $customers->bulkUpdateCustomers(MAIN, ['PLAIN'], ['price_group' => 'VIP1', 'user_id' => STAFF]);
    $expect('customer price code changed in bulk', 'Customer Price Code Changed', 'C-PLAIN', 'VIP2', 'VIP1', 'Plain Customer');
    (new ContactsRepository($db))->update(MAIN, 'PLAIN', ['dealershipTerms' => 'AAA']);
    $expect('customer price code changed from contacts', 'Customer Price Code Changed', 'C-PLAIN', 'VIP1', 'AAA', 'Plain Customer');
    $customers->createCustomer(MAIN, STAFF, ['company' => 'Brand New Shop', 'price_group' => 'VIP1', 'source' => 'Walk-in', 'profile_type' => 'Customer', 'status' => 1]);
    $rows = $entries();
    $check(count($rows) === 1 && $rows[0]['laction'] === 'Customer Price Code Changed' && $rows[0]['lold_status'] === 'None' && stripos($rows[0]['lnew_status'], 'vip') === 0 && str_contains($rows[0]['lreason'], 'Brand New Shop') && (int) $rows[0]['luser_id'] === STAFF, 'new customer starting on a VIP price code', $rows);
    (new ContactsRepository($db))->create(MAIN, STAFF, ['company' => 'Zeta Parts Depot', 'dealershipTerms' => 'VIP2']);
    $rows = $entries();
    $check(count($rows) === 1 && $rows[0]['lnew_status'] === 'VIP2' && str_contains($rows[0]['lreason'], 'Zeta Parts Depot') && (int) $rows[0]['luser_id'] === STAFF, 'new contact starting on a VIP price code', $rows);
    $pdo->exec("INSERT INTO tblpatient_created_at (lmain_id, lsessionid, created_at) SELECT lmain_id, lsessionid, NOW() FROM tblpatient WHERE lsessionid IN ('PLAIN', 'FRIEND')");
    $pdo->exec("UPDATE tblpatient SET lprice_group = '' WHERE lsessionid = 'FRIEND'");
    $merge = new App\Services\CustomerMergeService($db);
    $merge->mergeGroup(MAIN, 'FRIEND', ['PLAIN'], 'Same customer', STAFF);
    $rows = $entries();
    $check(count($rows) === 1 && $rows[0]['laction'] === 'Customer Price Code Changed' && $rows[0]['lnew_status'] === 'AAA' && (int) $rows[0]['luser_id'] === STAFF, 'price code picked up by merging customers', $rows);
    $pdo->exec("UPDATE tblpatient SET ldeleted = 0 WHERE lsessionid = 'PLAIN'");
    $requests = new CustomerRequestRepository($db);
    $request = $requests->create(MAIN, 'PLAIN', STAFF, 'discount', ['discount_percentage' => 15, 'reason' => 'Loyal for ten years']);
    $expect('discount requested', 'Discount Requested', 'C-PLAIN', 'None', '15%', 'Loyal for ten years');
    $requests->review(MAIN, 'PLAIN', $request['id'], STAFF, 'approved', '');
    $expect('discount request approved', 'Discount Approved', 'C-PLAIN', 'Pending', '15%', 'Plain Customer');
    $profit = new ProfitProtectionController(new ProfitProtectionRepository($db));
    $profit->updateThreshold([], [], ['main_id' => MAIN, 'user_id' => 72, '__auth_claims' => $claims, 'percentage' => 33]);
    $rows = $entries();
    $check(count($rows) === 1 && (int) $rows[0]['luser_id'] === STAFF && str_contains($rows[0]['lnew_status'], '33%'), 'profit threshold change names the signed-in user', $rows);
    foreach (['createOverride', 'createAdminOverride'] as $name) {
        $profit->$name([], [], ['main_id' => MAIN, 'user_id' => 72, 'approved_by' => '72', 'performed_by' => '72', '__auth_claims' => $claims, 'item_id' => 'ITEM', 'original_price' => 1000, 'override_price' => 700, 'cost' => 690, 'override_type' => 'price_change', 'entity_type' => 'order', 'entity_id' => 'X', 'original_value' => '1000', 'override_value' => '700']);
        $rows = $entries();
        $check(count($rows) === 1 && (int) $rows[0]['luser_id'] === STAFF && str_contains($rows[0]['lnew_status'], '700') && str_contains($rows[0]['lold_status'], '1') && str_contains($rows[0]['lreason'], 'no reason given'), "{$name} names the signed-in user, not the one sent", $rows);
    }

    echo "\n-- Finding the entries, and where the remarks must not go\n";
    $logs = new App\Repositories\ActivityLogRepository($db);
    foreach (['Discount' => 'the word discount', 'INQ26-1' => 'the document number', 'VIP Customer' => 'the customer name', 'Dana' => 'the staff name'] as $search => $what) {
        $found = json_encode($logs->list(MAIN, $search));
        $check(str_contains($found, 'INQ26-1') && str_contains($found, 'Discount Added') && str_contains($found, 'Dana'), "Activity Logs finds a discount by {$what}");
    }
    $customerLedger = new App\Repositories\CustomerRepository($db);
    $statement = new App\Repositories\StatementOfAccountRepository($db);
    $elsewhere = [
        'customer ledger' => $customerLedger->getCustomerLedger('VIP', 'detailed', 'all', null, null, MAIN),
        'purchase history' => $customerLedger->getPurchaseHistory('VIP', '2026-01-01', '2027-12-31'),
        'statement of account' => $statement->getStatementOfAccount('VIP', 'detailed', 'all', null, null),
        'accounts receivable' => (new App\Repositories\AccountsReceivableRepository($db))->getReport(MAIN, 'VIP', 'All', 'all', null, null),
        'inquiry list' => $inquiries->listInquiries(MAIN),
        'sales order list' => $orders->listSalesOrders(MAIN),
        'order slip list' => $slips->listOrderSlips(MAIN),
        'invoice list' => $invoices->listInvoices(MAIN),
    ];
    foreach ($elsewhere as $name => $data) {
        $json = json_encode($data);
        $check($json !== false && !str_contains($json, 'discount_remarks') && !str_contains($json, 'saved by Dana') && !str_contains($json, '| Dana Cruz |'), "{$name} never carries the discount remarks");
    }

    echo "\n-- Who did it, and no silent loss\n";
    $signIn(72);
    $made = $credits->create(MAIN, (string) STAFF, ['customer_id' => 'PLAIN', 'type' => 'Credit', 'amount' => 5, 'remark' => 'DISCOUNT']);
    $check((int) ($entries()[0]['luser_id'] ?? 0) === 72, 'the verified session wins over any user id passed in');
    $signIn();
    $insert('tblinquiry', ['lmain_id' => MAIN, 'lrefno' => 'GUARD', 'linqno' => 'INQ26-9', 'lcustomerid' => 'PLAIN', 'ldate' => date('Y-m-d'), 'lsubmitstat' => 'Pending', 'IsCancel' => 0]);
    $count = static fn(string $table): int => (int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
    $pdo->exec("ALTER TABLE tblaudit_trail ADD CONSTRAINT audit_down CHECK (lreason IS NULL OR lreason = 'allowed') NOT ENFORCED");
    $pdo->exec("CREATE TRIGGER audit_down BEFORE INSERT ON tblaudit_trail FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit down'");
    $refused = static function (string $label, callable $save, callable $state) use ($check): void {
        $before = $state();
        $thrown = false;
        try { $save(); } catch (Throwable) { $thrown = true; }
        $check($thrown && $state() === $before, 'audit failure keeps out: ' . $label, ['thrown' => $thrown]);
    };
    $all = static fn(string $sql): callable => static fn(): array => $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $refused('discounted inquiry item', fn() => $inquiries->addItem(MAIN, 'GUARD', $line(500), STAFF), $all('SELECT * FROM tblinquiry_item'));
    $refused('discounted inquiry', fn() => $inquiries->createInquiry(MAIN, STAFF, ['contact_id' => 'VIP', 'items' => [$line(1000)]]), $all('SELECT * FROM tblinquiry'));
    $refused('discounted sales order', fn() => $orders->createSalesOrder(MAIN, STAFF, ['contact_id' => 'VIP', 'items' => [$line(500)]]), $all('SELECT * FROM tbltransaction'));
    $refused('discount credit', fn() => $credits->create(MAIN, (string) STAFF, ['customer_id' => 'PLAIN', 'type' => 'Credit', 'amount' => 5, 'remark' => 'DISCOUNT']), $all('SELECT * FROM tbladjustment'));
    $refused('VIP settings', fn() => $vipSettings->setConfig(MAIN, STAFF, ['discount_percentage' => 50, 'one_time_discount_threshold' => 1, 'unlimited_discount_threshold' => 2]), fn() => $vipSettings->getConfig(MAIN));
    $refused('loyalty rule', fn() => $loyalty->createRule(['name' => 'Hidden', 'discount_type' => 'monthly_volume', 'min_purchase_amount' => 1, 'discount_percentage' => 50], MAIN), fn() => $loyalty->listRules());
    $refused('referral settings', fn() => $referrals->saveSettings(MAIN, STAFF, ['name' => 'Referral Discount', 'percentage' => 50, 'validity_months' => 24, 'active' => true]), fn() => $referrals->getSettings(MAIN));
    $refused('special price', fn() => $special->createSpecialPrice(MAIN, ['item_session' => 'ITEM', 'type' => 'Fix Amount', 'amount' => 1]), $all('SELECT * FROM tblspecial_price'));
    $refused('customer price code', fn() => $customers->updateCustomer(MAIN, 'PLAIN', ['price_group' => 'VIP2', 'user_id' => STAFF]), $all("SELECT lprice_group FROM tblpatient WHERE lsessionid = 'PLAIN'"));
    $refused('discount request', fn() => $requests->create(MAIN, 'PLAIN', STAFF, 'discount', ['discount_percentage' => 15, 'reason' => 'Loyal for ten years']), $all('SELECT * FROM customer_requests'));
    $refused('cancelling a discounted order', fn() => $orders->applyAction(MAIN, $so, 'cancel', ['user_id' => STAFF]), $all("SELECT lcancel, ldiscount_remarks FROM tbltransaction WHERE lrefno = '{$so}'"));
    $pdo->exec('DROP TRIGGER audit_down');
    ActivityAuditSafetyNet::setActor([]);
    $refused('a credit with no named person', fn() => $credits->create(MAIN, '0', ['customer_id' => 'PLAIN', 'type' => 'Credit', 'amount' => 5, 'remark' => 'DISCOUNT']), $all('SELECT * FROM tbladjustment'));

    echo "\nDiscount accountability: {$passed} passed, {$failed} failed.\n";
} catch (Throwable $e) {
    $failed++;
    echo "ERROR after {$passed} passed, {$failed} failed: ", $e->getMessage(), "\n", $e->getTraceAsString(), "\n";
} finally {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    unset($pdo, $db);
    $admin->exec("DROP DATABASE `{$databaseName}`");
    if (is_file($rulesFile)) unlink($rulesFile);
    if ($counter !== null) file_put_contents($counterFile, $counter);
}
exit($failed > 0 ? 1 : 0);
