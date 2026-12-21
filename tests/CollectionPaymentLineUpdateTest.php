<?php

declare(strict_types=1);

use App\Database;
use App\Repositories\CollectionRepository;

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Support/AuditTrailWriter.php';
require_once __DIR__ . '/../src/Repositories/CollectionRepository.php';

$pdo = class_exists(\Pdo\Sqlite::class)
    ? new \Pdo\Sqlite('sqlite::memory:')
    : new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($pdo instanceof \Pdo\Sqlite) {
    $pdo->createFunction('NOW', static fn (): string => '2026-09-26 10:00:00');
    $pdo->createFunction('CONCAT', static fn (...$values): string => implode('', $values));
} else {
    $pdo->sqliteCreateFunction('NOW', static fn (): string => '2026-09-26 10:00:00');
    $pdo->sqliteCreateFunction('CONCAT', static fn (...$values): string => implode('', $values));
}

$pdo->exec('CREATE TABLE tblaccount (lid INTEGER PRIMARY KEY, lfname TEXT, llname TEXT)');
$pdo->exec('CREATE TABLE tblpatient (lsessionid TEXT, lmain_id INTEGER, lcompany TEXT, lpatient_code TEXT, ldeleted INTEGER DEFAULT 0)');
$pdo->exec('CREATE TABLE tblcollection (
    lrefno TEXT PRIMARY KEY, lmain_id INTEGER, luserid INTEGER, lstatus TEXT,
    lcolection_no TEXT, lamt REAL, ldatetime TEXT
)');
$pdo->exec('CREATE TABLE tblcollection_item (
    lid INTEGER PRIMARY KEY, lrefno TEXT, lmainid INTEGER, luserid INTEGER,
    lcustomer TEXT, lcustomer_fname TEXT, lcustomer_lname TEXT, ltype TEXT,
    lbank TEXT, lchk_no TEXT, lchk_date TEXT, lamt REAL, lstatus TEXT,
    lremarks TEXT, lcollect_date TEXT, lpost INTEGER, lcollection_status TEXT,
    ltransaction_no TEXT
)');
$pdo->exec('CREATE TABLE tblledger (
    lid INTEGER PRIMARY KEY AUTOINCREMENT, lcollection_id INTEGER, lcustomerid TEXT, lmesssage TEXT, lcheck_no TEXT, lcheckdate TEXT, lremarks TEXT,
    lrefno TEXT, lamt REAL, ldatetime TEXT, lmainid INTEGER, ltype TEXT, lcredit REAL, ldebit REAL,
    luserid INTEGER, ldcr TEXT, lpdc REAL, lbalance REAL, lref_name TEXT, created_at TEXT
)');
$pdo->exec('CREATE TABLE tblcollection_item_transactions (
    lid INTEGER PRIMARY KEY AUTOINCREMENT, ldatetime TEXT, lcollection_refno TEXT,
    lcollection_itemid INTEGER, ltransaction_type TEXT, ltransaction_refno TEXT,
    ltransaction_no TEXT, ltransaction_amount REAL, lpaid_amt REAL
)');
$pdo->exec("INSERT INTO tblcollection VALUES ('DCR-REF-1', 1, 10, 'Pending', 'DCR-1001', 100, '2026-09-26')");
$pdo->exec("INSERT INTO tblaccount VALUES (10, 'Test', 'User')");
$pdo->exec("INSERT INTO tblpatient VALUES ('customer-2', 1, 'Correct Customer', 'C-2', 0)");
$pdo->exec("INSERT INTO tblcollection_item VALUES (101, 'DCR-REF-1', 1, 10, 'customer-1', 'Customer One', '', 'Cash', '', '', '2026-09-26', 100, 'Pending', '', '2026-09-26', 1, 'Posted', 'INV-1')");
$pdo->exec("INSERT INTO tblledger (lcollection_id, lcustomerid, lmesssage, lcheck_no, lcheckdate, lremarks, lref_name) VALUES (101, 'customer-1', 'CASH', '', '2026-09-26', '', 'DCR')");
$pdo->exec("INSERT INTO tblcollection_item_transactions (ldatetime, lcollection_refno, lcollection_itemid, ltransaction_type, ltransaction_refno, ltransaction_no, ltransaction_amount, lpaid_amt) VALUES ('2026-09-26', 'DCR-REF-1', 101, 'Invoice', 'INV-REF-1', 'INV-1', 200, 100)");
if ($pdo->query('SELECT COUNT(*) FROM tblcollection_item_transactions WHERE lcollection_itemid = 101')->fetchColumn() != 1) {
    throw new RuntimeException('FAIL: payment-line transaction fixture was not created');
}

$databaseReflection = new ReflectionClass(Database::class);
$database = $databaseReflection->newInstanceWithoutConstructor();
$pdoProperty = $databaseReflection->getProperty('pdo');
$pdoProperty->setValue($database, $pdo);
$repository = new CollectionRepository($database);
$transactionsMethod = (new ReflectionClass(CollectionRepository::class))->getMethod('getCollectionItemTransactions');
$transactionRows = $transactionsMethod->invoke($repository, 101);
if (count($transactionRows) !== 1 || ($transactionRows[0]['ltransaction_no'] ?? null) !== 'INV-1') {
    throw new RuntimeException('FAIL: payment-line transaction fixture cannot be loaded');
}

$result = $repository->updateCollectionPaymentLine(101, [
    'main_id' => 1,
    'user_id' => 20,
    'customer_id' => 'customer-2',
    'type' => 'Check',
    'bank' => 'BDO',
    'check_no' => '123456',
    'check_date' => '2026-09-26',
    'amount' => 150.5,
    'status' => 'Received',
    'remarks' => 'Updated payment',
    'transactions' => [[
        'transaction_type' => 'Invoice',
        'transaction_refno' => 'INV-REF-2',
        'transaction_no' => 'INV-2',
        'transaction_amount' => 200,
    ]],
]);

$saved = $pdo->query('SELECT luserid, lcustomer, lcustomer_fname, lcustomer_lname, ltype, lbank, lchk_no, lchk_date, lamt, lstatus, lremarks, ltransaction_no FROM tblcollection_item WHERE lid = 101')->fetch(PDO::FETCH_ASSOC);
if ($saved === false) {
    throw new RuntimeException('FAIL: updated collection item was not found');
}

foreach ([
    'luserid' => '20',
    'lcustomer' => 'customer-2',
    'lcustomer_fname' => 'Correct Customer',
    'lcustomer_lname' => 'C-2',
    'ltype' => 'Check',
    'lbank' => 'BDO',
    'lchk_no' => '123456',
    'lchk_date' => '2026-09-26',
    'lamt' => '150.5',
    'lstatus' => 'Received',
    'lremarks' => 'Updated payment',
    'ltransaction_no' => 'INV-2',
] as $field => $expected) {
    if ((string) $saved[$field] !== $expected) {
        throw new RuntimeException("FAIL: {$field} was not persisted (stored: " . var_export($saved[$field], true) . ')');
    }
}

if (($result['item']['lremarks'] ?? null) !== 'Updated payment' || (float) ($result['item']['lamt'] ?? 0) !== 150.5) {
    throw new RuntimeException('FAIL: update response did not return the persisted payment line');
}

$ledgerCustomer = $pdo->query('SELECT lcustomerid FROM tblledger WHERE lcollection_id = 101')->fetchColumn();
if ($ledgerCustomer !== 'customer-2') {
    throw new RuntimeException('FAIL: linked ledger customer was not updated');
}

$transaction = $pdo->query('SELECT ltransaction_refno, ltransaction_no, lpaid_amt FROM tblcollection_item_transactions WHERE lcollection_itemid = 101')->fetch(PDO::FETCH_ASSOC);
if ($transaction === false || $transaction['ltransaction_no'] !== 'INV-2' || $transaction['ltransaction_refno'] !== 'INV-REF-2' || (float) $transaction['lpaid_amt'] !== 150.5) {
    throw new RuntimeException('FAIL: linked transaction reference was not replaced');
}

$pdo->exec("UPDATE tblcollection SET lstatus = 'Posted' WHERE lrefno = 'DCR-REF-1'");
$pdo->exec("UPDATE tblcollection_item SET lstatus = 'Received', lcollection_status = 'Posted', lpost = 1 WHERE lid = 101");
$pdo->exec("UPDATE tblledger SET lrefno = 'DCR-REF-1', lamt = 150.5, ldatetime = '2026-09-26', lmainid = 1, ltype = 'Credit', lcredit = 150.5, ldebit = 0, luserid = 20, ldcr = 'DCR-1001', lpdc = 0, lbalance = 0, lref_name = 'DCR', created_at = '2026-09-26' WHERE lcollection_id = 101");
$cancelPayload = [
    'main_id' => 1,
    'user_id' => 20,
    'status' => 'Cancelled',
    'remarks' => 'Cancelled posted payment',
];
$repository->updateCollectionPaymentLine(101, $cancelPayload);
$repository->updateCollectionPaymentLine(101, $cancelPayload);
$reversalCount = (int) $pdo->query("SELECT COUNT(*) FROM tblledger WHERE lcollection_id = 101 AND lremarks LIKE 'Cancelled - %'")->fetchColumn();
if ($reversalCount !== 1) {
    throw new RuntimeException('FAIL: repeated cancellation created more than one ledger reversal');
}

// A bounced posted check is taken back out of the ledger once, like a cancellation.
$pdo->exec("INSERT INTO tblcollection_item VALUES (102, 'DCR-REF-1', 1, 10, 'customer-1', 'Customer One', '', 'Check', 'PBB', '12202', '2026-09-26', 500, 'Cleared', '', '2026-09-26', 1, 'Posted', '')");
$pdo->exec("INSERT INTO tblledger (lcollection_id, lcustomerid, lmesssage, lcheck_no, lcheckdate, lremarks, lrefno, lamt, ldatetime, lmainid, ltype, lcredit, ldebit, luserid, ldcr, lpdc, lbalance, lref_name, created_at) VALUES (102, 'customer-1', 'CHECK', 'PBB 12202', '2026-09-26', '', 'DCR-REF-1', 500, '2026-09-26', 1, 'Credit', 500, 0, 20, 'DCR-1001', 0, 0, 'DCR', '2026-09-26')");
$netCredit = static fn (): float => (float) $pdo->query('SELECT COALESCE(SUM(lcredit), 0) FROM tblledger WHERE lcollection_id = 102')->fetchColumn();

$repository->updateCollectionPaymentLine(102, ['main_id' => 1, 'user_id' => 20, 'status' => '1st Bounce', 'remarks' => 'BOUNCED CHECK']);
if ($netCredit() !== 0.0) {
    throw new RuntimeException('FAIL: 1st Bounce on a posted check did not reverse its ledger credit');
}
$bounceReversal = $pdo->query("SELECT lremarks, lcredit FROM tblledger WHERE lcollection_id = 102 AND lcredit < 0")->fetchAll(PDO::FETCH_ASSOC);
if (count($bounceReversal) !== 1 || $bounceReversal[0]['lremarks'] !== '1st Bounce - BOUNCED CHECK') {
    throw new RuntimeException('FAIL: 1st Bounce reversal row is missing or mislabelled');
}

foreach (['2nd Bounce', 'Cancelled'] as $laterStatus) {
    $repository->updateCollectionPaymentLine(102, ['main_id' => 1, 'user_id' => 20, 'status' => $laterStatus, 'remarks' => 'BOUNCED CHECK']);
    $rows = (int) $pdo->query('SELECT COUNT(*) FROM tblledger WHERE lcollection_id = 102')->fetchColumn();
    if ($rows !== 2 || $netCredit() !== 0.0) {
        throw new RuntimeException("FAIL: moving a bounced check to {$laterStatus} changed the ledger again");
    }
}

$pdo->exec("UPDATE tblcollection_item SET lstatus = '1st Bounce' WHERE lid = 102");
try {
    $repository->updateCollectionPaymentLine(102, ['main_id' => 1, 'user_id' => 20, 'status' => 'Cleared', 'remarks' => '']);
    throw new RuntimeException('FAIL: a bounced posted check was restored without a new payment line');
} catch (RuntimeException $e) {
    if (!str_contains($e->getMessage(), 'bounced posted payment cannot be restored')) {
        throw $e;
    }
}

echo "PASS: collection payment line edits persist customer and payment changes\n";
