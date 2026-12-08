<?php

declare(strict_types=1);

/**
 * Contract test for the case 173 duplicate sales document cleanup migration.
 * The data behavior is the same as SalesDocumentDuplicateRepair --later-only.
 *
 * Run: php tests/SalesDocumentDuplicateCleanupMigrationTest.php
 */

$migration = file_get_contents(__DIR__ . '/../migrations/085_cancel_later_duplicate_sales_documents.sql');
if ($migration === false) {
    fwrite(STDERR, "FAIL: migration file could not be read\n");
    exit(1);
}
$sql = strtolower($migration);

$assertions = [
    'keeps the copy the sales order links to and only cancels later copies' => str_contains($migration, 'keep_lid IS NULL OR doc_lid < keep_lid'),
    'requires matching items between the copy and the kept document' => str_contains($migration, 'NOT (oi.sig <=> ki.sig)'),
    'requires stock-out logs to mirror the copy items' => str_contains($migration, 'iv.cnt <> oi.cnt OR iv.bad > 0 OR NOT (iv.sig <=> oi.sig2)'),
    'requires one ledger debit equal to the kept copy' => str_contains($migration, 'lo.cnt <> 1 OR COALESCE(lk.cnt, 0) <> 1'),
    'skips copies with payments, returns, or debit memos' => str_contains($migration, 'JOIN tblcollection_item_transactions t')
        && str_contains($migration, 'JOIN tblcredit_return_item t') && str_contains($migration, 'JOIN tbldebit_memo t'),
    'archives rows before changing them' => strpos($migration, "CALL archive_sales_document_duplicates_085('tblledger'")
        < strpos($migration, 'DELETE l FROM tblledger l'),
    'cancels instead of deleting documents' => !str_contains($sql, 'delete d from tbldelivery_receipt')
        && !str_contains($sql, 'delete from tbldelivery_receipt') && !str_contains($sql, 'delete from tblinvoice_list'),
    'rolls back on any error' => str_contains($migration, 'DECLARE EXIT HANDLER FOR SQLEXCEPTION') && str_contains($migration, 'ROLLBACK;'),
    'verifies affected row counts' => substr_count($migration, 'ROW_COUNT() <>') === 4,
    'restores the session sql_mode' => str_contains($migration, 'SET SESSION sql_mode = @sales_document_duplicates_085_mode;'),
];

$failed = [];
foreach ($assertions as $label => $passed) {
    if ($passed) {
        echo "PASS: {$label}\n";
    } else {
        echo "FAIL: {$label}\n";
        $failed[] = $label;
    }
}

exit($failed === [] ? 0 : 1);
