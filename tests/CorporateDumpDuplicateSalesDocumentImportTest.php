<?php

declare(strict_types=1);

/**
 * Integration test (local/test database only): a corporate dump must not add
 * a second copy of an invoice or order slip the system already has (case 173).
 * Imports a small dump with four order slips, checks what was merged, then
 * removes every test row and restores the auto-increment counters.
 *
 * Run: php tests/CorporateDumpDuplicateSalesDocumentImportTest.php
 */

require_once __DIR__ . '/../src/bootstrap.php';

use App\Database;
use App\Services\CorporateDumpImportService;

$config = app_config();
$pdo = (new Database($config))->pdo();
$failures = [];
$check = static function (string $label, bool $passed) use (&$failures): void {
    echo ($passed ? 'PASS' : 'FAIL') . ": {$label}\n";
    if (!$passed) $failures[] = $label;
};

$tables = [
    'tbldelivery_receipt' => [9100001, 9100004],
    'tbldelivery_receipt_items' => [9200001, 9200004],
    'tblinventory_logs' => [9300001, 9300004],
    'tblledger' => [9400001, 9400004],
    'tblcollection_item_transactions' => [9500001, 9500001],
];
$cleanup = static function () use ($pdo, $tables): void {
    foreach ($tables as $table => [$from, $to]) {
        $pdo->exec("DELETE FROM {$table} WHERE lid BETWEEN {$from} AND {$to}");
        $pdo->exec("ALTER TABLE {$table} AUTO_INCREMENT = 1");
    }
};

// Two existing posted order slips: one for the duplicate sale, one for the reused reference.
$existing = $pdo->query(
    "SELECT lrefno, lmain_id, lsales_refno, lcustomerid FROM tbldelivery_receipt
      WHERE COALESCE(NULLIF(TRIM(lcancel), ''), '0') = '0' AND COALESCE(lsales_refno, '') <> '' AND lid < 9100001
      ORDER BY lid DESC LIMIT 2"
)->fetchAll(PDO::FETCH_ASSOC);
if (count($existing) !== 2) {
    fwrite(STDERR, "SKIP: needs two posted order slips in the local database\n");
    exit(0);
}
[$sale, $reference] = $existing;
$q = static fn (?string $value): string => $pdo->quote((string) $value);

$schema = [];
foreach (array_keys($tables) as $table) {
    $schema[] = $pdo->query("SHOW CREATE TABLE {$table}")->fetch(PDO::FETCH_NUM)[1] . ';';
}
$dr = static fn (int $lid, string $ref, array $source, string $number): string => sprintf(
    "(%d,%s,%s,%s,%s,%s,'0','Posted')", $lid, $q($ref), $q($source['lmain_id']), $q($source['lsales_refno']), $q($source['lcustomerid']), $q($number)
);
$refs = ['ZZTEST-A', $reference['lrefno'], 'ZZTEST-C', 'ZZTEST-D'];
$new = ['lmain_id' => $sale['lmain_id'], 'lsales_refno' => 'ZZTEST-SO-C', 'lcustomerid' => $sale['lcustomerid']];
$rows = static fn (int $base, string $columns, string $values): string => implode(',', array_map(
    static fn (int $i, string $ref): string => sprintf('(%d,%s,%s)', $base + $i, $q($ref), $values), array_keys($refs), $refs
));
$dump = implode("\n", $schema) . "\nSET SESSION sql_mode='';\n"
    . 'INSERT INTO tbldelivery_receipt (lid,lrefno,lmain_id,lsales_refno,lcustomerid,linvoice_no,lcancel,lstatus) VALUES '
    . implode(',', [
        $dr(9100001, 'ZZTEST-A', $sale, 'ZZ-DUP-SALE'),        // second posted copy for an existing sale
        $dr(9100002, $reference['lrefno'], $reference, 'ZZ-DUP-REF'), // existing reference under a new lid
        $dr(9100003, 'ZZTEST-C', $new, 'ZZ-NEW'),                // genuinely new document
        $dr(9100004, 'ZZTEST-D', $sale, 'ZZ-DUP-PAID'),          // duplicate that carries a payment
    ]) . ";\n"
    . 'INSERT INTO tbldelivery_receipt_items (lid,lor_refno,litemcode,lqty,lprice) VALUES ' . $rows(9200001, '', "'ZZ',1,100") . ";\n"
    . 'INSERT INTO tblinventory_logs (lid,lrefno,lout,lin,lprice,ltransaction_type) VALUES ' . $rows(9300001, '', "1,0,100,'Order Slip'") . ";\n"
    . 'INSERT INTO tblledger (lid,lrefno,lmainid,ldebit,ltype) VALUES ' . $rows(9400001, '', "'1',100,'Debit'") . ";\n"
    . "INSERT INTO tblcollection_item_transactions (lid,ltransaction_refno) VALUES (9500001,'ZZTEST-D');\n";
$dumpPath = tempnam(sys_get_temp_dir(), 'dupdump') . '.sql';
file_put_contents($dumpPath, $dump);

$cleanup();
try {
    $report = (new CorporateDumpImportService($config))->importDumpFile($dumpPath);
    $present = static fn (string $table, int $from, int $to): array => array_map('intval', $pdo->query(
        "SELECT lid FROM {$table} WHERE lid BETWEEN {$from} AND {$to} ORDER BY lid"
    )->fetchAll(PDO::FETCH_COLUMN));
    $skipped = array_column($report['duplicate_sales_documents_skipped'], 'number');
    sort($skipped);

    $check('skips the second posted copy and the reused reference', $skipped === ['ZZ-DUP-REF', 'ZZ-DUP-SALE']);
    $check('flags the paid duplicate for review', array_column($report['duplicate_sales_documents_review'], 'number') === ['ZZ-DUP-PAID']);
    $check('imports only the new and the paid documents', $present('tbldelivery_receipt', 9100001, 9100004) === [9100003, 9100004]);
    $check('drops skipped document items', $present('tbldelivery_receipt_items', 9200001, 9200004) === [9200003, 9200004]);
    $check('drops skipped stock-out rows', $present('tblinventory_logs', 9300001, 9300004) === [9300003, 9300004]);
    $check('drops skipped ledger debits', $present('tblledger', 9400001, 9400004) === [9400003, 9400004]);
    $check('keeps the payment row', $present('tblcollection_item_transactions', 9500001, 9500001) === [9500001]);
    $check('reports skipped documents as not inserted', str_contains(implode(' ', $report['tables_with_uninserted_rows']), 'duplicate sales documents'));
} finally {
    $cleanup();
    @unlink($dumpPath);
}

echo $failures === [] ? "Corporate dump duplicate sales documents: all checks passed\n" : '';
exit($failures === [] ? 0 : 1);
