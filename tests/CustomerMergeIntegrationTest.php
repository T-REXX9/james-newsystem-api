<?php

declare(strict_types=1);

/**
 * Live MySQL verification for the Phase 2 customer merge workflow.
 *
 * Run with: php tests/CustomerMergeIntegrationTest.php
 */

require __DIR__ . '/../src/bootstrap.php';

use App\Database;
use App\Services\CustomerMergeService;

$db = new Database(app_config());
$pdo = $db->pdo();
$callReports = new App\Repositories\CallReportRepository($db);
$service = new CustomerMergeService($db);
$mainId = 1;
$stamp = date('YmdHis') . '-' . random_int(1000, 9999);
$survivor = "MERGE-S-{$stamp}";
$duplicate = "MERGE-D-{$stamp}";
$invoiceRef = "MERGE-I-{$stamp}";
$ledgerRef = "MERGE-L-{$stamp}";
$transactionRef = "MERGE-T-{$stamp}";
$collectionRef = "MERGE-C-{$stamp}";
$adjustmentRef = "MERGE-A-{$stamp}";
$vipDocumentRef = "MERGE-VIP-{$stamp}";
$customerLogNote = "Merge integration {$stamp}";
$idempotencyKey = "merge-integration-{$stamp}";
$mergeId = null;
$facebookPsid = '99' . random_int(1000000000, 9999999999);
(new App\Repositories\MessengerInboxRepository($db))->ensureTables();

$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException("FAIL: {$label}");
    }
    echo "PASS: {$label}\n";
};

foreach (['tbladjustment', 'tblcustomer_logs'] as $table) {
    $engine = $pdo->prepare('SELECT ENGINE FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table');
    $engine->execute(['table' => $table]);
    $assert((string) $engine->fetchColumn() === 'InnoDB', "{$table} is transactional for customer merges");
}

$count = static function (string $table, string $column, string $value) use ($pdo): int {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM `{$table}` WHERE `{$column}` = :value");
    $stmt->execute(['value' => $value]);
    return (int) $stmt->fetchColumn();
};

try {
    $insertCustomer = $pdo->prepare(
        'INSERT INTO tblpatient
            (lmain_id, lsessionid, lcompany, lstatus, lprofile_type, lverification,
             lvat_type, lterms, lprice_group, lsales_person, ldeleted)
         VALUES (:main_id, :session_id, :company, 1, \'Old\', \'Verified\',
                 :vat_type, :terms, :price_group, \'1\', 0)'
    );
    foreach ([[$survivor, "Survivor {$stamp}"], [$duplicate, "Duplicate {$stamp}"]] as [$sessionId, $company]) {
        $insertCustomer->execute([
            'main_id' => $mainId,
            'session_id' => $sessionId,
            'company' => $company,
            'vat_type' => 'VAT',
            'terms' => '30 days',
            'price_group' => 'Retail',
        ]);
    }
    $pdo->prepare("INSERT INTO messenger_conversations (page_id, psid, customer_name, customer_id, created_at) VALUES ('1', :psid, 'Merge Test', :customer_id, UTC_TIMESTAMP())")
        ->execute(['psid' => $facebookPsid, 'customer_id' => $duplicate]);
    // Details only the duplicate has, and a star only the duplicate has.
    $pdo->prepare('UPDATE tblpatient SET lmobile = :mobile, ltin = :tin, lsince = \'2020-05-01\' WHERE lmain_id = :main_id AND lsessionid = :session_id')
        ->execute(['mobile' => '09170001234', 'tin' => '999-888-777-000', 'main_id' => $mainId, 'session_id' => $duplicate]);
    $pdo->prepare('UPDATE tblpatient SET lsince = \'2024-01-01\' WHERE lmain_id = :main_id AND lsessionid = :session_id')
        ->execute(['main_id' => $mainId, 'session_id' => $survivor]);
    $pdo->prepare('INSERT INTO tblpatient_stars (lmain_id, lsessionid, lis_starred, lupdated_by) VALUES (:main_id, :session_id, 1, 1)')
        ->execute(['main_id' => $mainId, 'session_id' => $duplicate]);
    $createdAtTable = $pdo->prepare(
        'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'tblpatient_created_at\''
    );
    $createdAtTable->execute();
    if ((int) $createdAtTable->fetchColumn() !== 1) {
        throw new RuntimeException('tblpatient_created_at must exist to verify customer creation timestamp transfers.');
    }
    $pdo->prepare(
        'INSERT INTO tblpatient_created_at (lmain_id, lsessionid, created_at)
         VALUES (:main_id, :session_id, :created_at)'
    )->execute(['main_id' => $mainId, 'session_id' => $survivor, 'created_at' => '2025-10-01 00:00:00']);
    $pdo->prepare(
        'INSERT INTO tblpatient_created_at (lmain_id, lsessionid, created_at)
         VALUES (:main_id, :session_id, :created_at)'
    )->execute(['main_id' => $mainId, 'session_id' => $duplicate, 'created_at' => '2025-11-01 00:00:00']);

    $pdo->prepare(
        'INSERT INTO tblinvoice_list (linvoice_no, lmain_id, lrefno, lstatus, lcustomerid)
         VALUES (:invoice_no, :main_id, :refno, \'Posted\', :customer_id)'
    )->execute(['invoice_no' => $invoiceRef, 'refno' => $invoiceRef, 'main_id' => (string) $mainId, 'customer_id' => $duplicate]);
    $pdo->prepare(
        'INSERT INTO tblinvoice_itemrec (lrefno, lprice, lqty, luser, lpatient_id, linvoice_refno)
         VALUES (:refno, 25.50, 2, \'merge-test\', :patient_id, :invoice_refno)'
    )->execute(['refno' => $invoiceRef, 'patient_id' => $duplicate, 'invoice_refno' => $invoiceRef]);
    $pdo->prepare(
        'INSERT INTO tblledger (lcustomerid, lrefno, lmainid, ldebit, lcredit, ltype)
         VALUES (:customer_id, :refno, :main_id, 51.00, 0.00, \'Merge test\')'
    )->execute(['customer_id' => $duplicate, 'refno' => $ledgerRef, 'main_id' => (string) $mainId]);
    $pdo->prepare(
        'INSERT INTO tbltransaction (lcustomerid, lmain_id, lrefno, lpayment_status)
         VALUES (:customer_id, :main_id, :refno, \'Unpaid\')'
    )->execute(['customer_id' => $duplicate, 'main_id' => (string) $mainId, 'refno' => $transactionRef]);
    $pdo->prepare(
        'INSERT INTO tbltransaction_item (lrefno, luser, lpatient_id, lprice, lqty)
         VALUES (:refno, \'merge-test\', :patient_id, 51.00, 1)'
    )->execute(['refno' => $transactionRef, 'patient_id' => $duplicate]);
    $pdo->prepare(
        'INSERT INTO tblcollection_item (lcustomer, lrefno, lamt, lmainid)
         VALUES (:customer_id, :refno, \'51.00\', :main_id)'
    )->execute(['customer_id' => $duplicate, 'refno' => $collectionRef, 'main_id' => (string) $mainId]);
    $pdo->prepare(
        'INSERT INTO tbladjustment (lcustomerid, lcustomername, lno, ldate, ltype, lamount, lremark, luserid, lrefno, lstatus)
         VALUES (:customer_id, :customer_name, :number, NOW(), \'Merge test\', 0, :remark, \'1\', :refno, \'Posted\')'
    )->execute(['customer_id' => $duplicate, 'customer_name' => "Duplicate {$stamp}", 'number' => $adjustmentRef, 'remark' => 'Integration test', 'refno' => $adjustmentRef]);
    $pdo->prepare(
        'INSERT INTO tblcustomer_logs (ltype, lmain_id, luser, lnotes, ldatetime, lcustomer_id)
         VALUES (\'Note\', :main_id, \'merge-test\', :notes, NOW(), :customer_id)'
    )->execute(['main_id' => (string) $mainId, 'notes' => $customerLogNote, 'customer_id' => $duplicate]);
    $pdo->prepare(
        'INSERT INTO call_report_contact_read_states (main_id, contact_id, user_id, last_read_at)
         VALUES (:main_id, :contact_id, :user_id, :last_read_at)'
    )->execute(['main_id' => $mainId, 'contact_id' => $survivor, 'user_id' => 1, 'last_read_at' => '2026-01-01 00:00:00']);
    $pdo->prepare(
        'INSERT INTO call_report_contact_read_states (main_id, contact_id, user_id, last_read_at)
         VALUES (:main_id, :contact_id, :user_id, :last_read_at)'
    )->execute(['main_id' => $mainId, 'contact_id' => $duplicate, 'user_id' => 1, 'last_read_at' => '2026-01-02 00:00:00']);
    $pdo->prepare(
        'INSERT INTO daily_call_do_not_contact_flags (main_id, contact_id, marked_by, reason)
         VALUES (:main_id, :contact_id, :marked_by, :reason)'
    )->execute(['main_id' => $mainId, 'contact_id' => $survivor, 'marked_by' => 1, 'reason' => 'Existing survivor marker']);
    $pdo->prepare(
        'INSERT INTO daily_call_do_not_contact_flags (main_id, contact_id, marked_by, reason)
         VALUES (:main_id, :contact_id, :marked_by, :reason)'
    )->execute(['main_id' => $mainId, 'contact_id' => $duplicate, 'marked_by' => 1, 'reason' => 'Duplicate marker']);
    $pdo->prepare(
        'INSERT INTO tblvip_document_discount
            (lmain_id, ldocument_type, ldocument_refno, lcustomerid, lsales_date, lapplied, ltier,
             lpercentage, ldiscount_amount, ltotal_to_pay)
         VALUES (:main_id, \'invoice\', :refno, :customer_id, \'2026-01-01\', 1, \'vip\', 5, 2.55, 48.45)'
    )->execute(['main_id' => $mainId, 'refno' => $vipDocumentRef, 'customer_id' => $duplicate]);

    $preview = $service->preview($mainId, $survivor, $duplicate, "Merged {$stamp}", 'Integration test merge', 1, $idempotencyKey);
    $assert($preview['executable'] === true, 'live preview is executable');
    $assert(($preview['financial_totals']['invoice_value'] ?? null) === 51.0, 'preview includes invoice value');
    $assert(($preview['financial_totals']['ledger_debit'] ?? null) === 51.0, 'preview includes ledger debit');

    $result = $service->execute($mainId, $survivor, $duplicate, "Merged {$stamp}", 'Integration test merge', 'MERGE CUSTOMER RECORDS', $idempotencyKey, 1);
    $mergeId = (int) $result['merge_id'];
    $assert($result['status'] === 'completed', 'live merge completes');
    $conversation = $callReports->getUnifiedConversation($mainId, $survivor, 1);
    $visibleMergeMessage = array_filter(
        $conversation['messages'] ?? [],
        static fn(array $message): bool => str_contains((string) ($message['body'] ?? ''), 'Customer merge completed.')
    );
    $mergeMessage = array_values($visibleMergeMessage)[0] ?? [];
    $assert(
        count($visibleMergeMessage) === 1
            && str_contains((string) ($mergeMessage['body'] ?? ''), "Duplicate {$stamp}")
            && str_contains((string) ($mergeMessage['body'] ?? ''), "Merged {$stamp}")
            && str_contains((string) ($mergeMessage['body'] ?? ''), 'Reason: Integration test merge'),
        'Agent Sales Report shows both customers and merge reason in the unified conversation'
    );
    $dailyCallList = (new App\Repositories\DailyCallMonitoringRepository($db))
        ->getPurchaseMasterList($mainId, '2025-10-01', "Merged {$stamp}", 1);
    $survivorListRow = current(array_filter(
        $dailyCallList['items'] ?? [],
        static fn(array $item): bool => (string) ($item['id'] ?? '') === $survivor
    )) ?: [];
    $assert(
        str_contains((string) ($survivorListRow['latestSalesReportMessage'] ?? ''), 'Customer merge completed.')
            && str_contains((string) ($survivorListRow['latestSalesReportMessage'] ?? ''), "Duplicate {$stamp}")
            && str_contains((string) ($survivorListRow['latestSalesReportMessage'] ?? ''), "Merged {$stamp}")
            && str_contains((string) ($survivorListRow['latestSalesReportMessage'] ?? ''), 'Integration test merge'),
        'merge entry is shown as the latest Agent Sales Report in the customer list'
    );
    $service->execute($mainId, $survivor, $duplicate, "Merged {$stamp}", 'Integration test merge', 'MERGE CUSTOMER RECORDS', $idempotencyKey, 1);
    $conversation = $callReports->getUnifiedConversation($mainId, $survivor, 1);
    $visibleMergeMessage = array_filter(
        $conversation['messages'] ?? [],
        static fn(array $message): bool => str_contains((string) ($message['body'] ?? ''), 'Customer merge completed.')
    );
    $assert(count($visibleMergeMessage) === 1, 'retrying a completed merge does not duplicate its Agent Sales Report entry');

    $customer = $pdo->prepare('SELECT lcompany, ldeleted FROM tblpatient WHERE lmain_id = :main_id AND lsessionid = :session_id');
    $customer->execute(['main_id' => $mainId, 'session_id' => $survivor]);
    $survivorRow = $customer->fetch(PDO::FETCH_ASSOC);
    $assert(($survivorRow['lcompany'] ?? '') === "Merged {$stamp}", 'survivor keeps the selected final company name');
    $details = $pdo->prepare('SELECT lmobile, ltin, lsince FROM tblpatient WHERE lmain_id = :main_id AND lsessionid = :session_id');
    $details->execute(['main_id' => $mainId, 'session_id' => $survivor]);
    $survivorDetails = $details->fetch(PDO::FETCH_ASSOC) ?: [];
    $assert(($survivorDetails['lmobile'] ?? '') === '09170001234' && ($survivorDetails['ltin'] ?? '') === '999-888-777-000',
        'details the survivor was missing are copied from the duplicate');
    $assert(($survivorDetails['lsince'] ?? '') === '2020-05-01', 'customer-since keeps the earliest date');
    $assert($count('tblpatient_stars', 'lsessionid', $duplicate) === 0 && $count('tblpatient_stars', 'lsessionid', $survivor) === 1,
        'the duplicate star moves to the survivor');
    $customer->execute(['main_id' => $mainId, 'session_id' => $duplicate]);
    $duplicateRow = $customer->fetch(PDO::FETCH_ASSOC);
    $assert((int) ($duplicateRow['ldeleted'] ?? 0) === 1, 'duplicate is retired');
    $createdAt = $pdo->prepare(
        'SELECT lsessionid, created_at FROM tblpatient_created_at
         WHERE lmain_id = :main_id AND lsessionid IN (:survivor, :duplicate) ORDER BY lsessionid'
    );
    $createdAt->execute(['main_id' => $mainId, 'survivor' => $survivor, 'duplicate' => $duplicate]);
    $createdAtRows = $createdAt->fetchAll(PDO::FETCH_ASSOC);
    $assert(
        count($createdAtRows) === 1
            && (string) $createdAtRows[0]['lsessionid'] === $survivor
            && (string) $createdAtRows[0]['created_at'] === '2025-10-01 00:00:00',
        'customer creation timestamps merge without losing the earliest date or colliding on the key'
    );
    $redirect = $pdo->prepare('SELECT surviving_customer_session_id FROM customer_merge_redirects WHERE main_id = :main_id AND old_customer_session_id = :session_id');
    $redirect->execute(['main_id' => $mainId, 'session_id' => $duplicate]);
    $assert((string) $redirect->fetchColumn() === $survivor, 'duplicate points to survivor');

    foreach ([
        ['tblinvoice_list', 'lcustomerid'],
        ['tblinvoice_itemrec', 'lpatient_id'],
        ['tblledger', 'lcustomerid'],
        ['tbltransaction', 'lcustomerid'],
        ['tbltransaction_item', 'lpatient_id'],
        ['tblcollection_item', 'lcustomer'],
        ['tbladjustment', 'lcustomerid'],
        ['tblcustomer_logs', 'lcustomer_id'],
        ['daily_call_do_not_contact_flags', 'contact_id'],
        ['tblvip_document_discount', 'lcustomerid'],
    ] as [$table, $column]) {
        $assert($count($table, $column, $duplicate) === 0, "{$table}.{$column} has no duplicate reference");
    }
    $assert($count('daily_call_do_not_contact_flags', 'contact_id', $survivor) === 1, 'do-not-contact flag is attached to the survivor');
    $dnc = $pdo->prepare('SELECT reason FROM daily_call_do_not_contact_flags WHERE main_id = :main_id AND contact_id = :survivor');
    $dnc->execute(['main_id' => $mainId, 'survivor' => $survivor]);
    $dncReason = (string) $dnc->fetchColumn();
    $assert(str_contains($dncReason, 'Existing survivor marker') && str_contains($dncReason, 'Duplicate marker'), 'do-not-contact marker reasons are preserved when both customers have flags');
    $vip = $pdo->prepare('SELECT lcustomerid FROM tblvip_document_discount WHERE lmain_id = :main_id AND ldocument_refno = :refno');
    $vip->execute(['main_id' => $mainId, 'refno' => $vipDocumentRef]);
    $assert((string) $vip->fetchColumn() === $survivor, 'VIP document discount is attached to the survivor');
    $log = $pdo->prepare('SELECT lcustomer_id FROM tblcustomer_logs WHERE lmain_id = :main_id AND lnotes = :notes');
    $log->execute(['main_id' => (string) $mainId, 'notes' => $customerLogNote]);
    $assert((string) $log->fetchColumn() === $survivor, 'customer log is attached to the survivor');
    $adjustment = $pdo->prepare('SELECT lcustomerid FROM tbladjustment WHERE lrefno = :refno');
    $adjustment->execute(['refno' => $adjustmentRef]);
    $assert((string) $adjustment->fetchColumn() === $survivor, 'adjustment is attached to the survivor');
    $readState = $pdo->prepare('SELECT last_read_at FROM call_report_contact_read_states WHERE main_id = :main_id AND contact_id = :contact_id AND user_id = 1');
    $readState->execute(['main_id' => $mainId, 'contact_id' => $survivor]);
    $assert((string) $readState->fetchColumn() === '2026-01-02 00:00:00', 'latest call report read state is preserved on the survivor');

    $redirect = $pdo->prepare('SELECT surviving_customer_session_id FROM customer_merge_redirects WHERE main_id = :main_id AND old_customer_session_id = :old_id');
    $redirect->execute(['main_id' => $mainId, 'old_id' => $duplicate]);
    $assert($redirect->fetchColumn() === $survivor, 'redirect points to survivor');

    $audit = $pdo->prepare("SELECT COUNT(*) FROM tblaudit_trail WHERE lmain_id = :main_id AND lrefno = :refno AND laction = 'Merge'");
    $audit->execute(['main_id' => $mainId, 'refno' => 'merge:' . $mergeId]);
    $assert((int) $audit->fetchColumn() === 1, 'merge audit is persisted');

    $retry = $service->execute($mainId, $survivor, $duplicate, "Merged {$stamp}", 'Integration test merge', 'MERGE CUSTOMER RECORDS', $idempotencyKey, 1);
    $assert((int) $retry['merge_id'] === $mergeId && $retry['status'] === 'completed', 'completed merge is idempotent');

    // A merged customer that comes back to life can be merged again.
    $pdo->prepare('UPDATE tblpatient SET ldeleted = 0, lstatus = 1 WHERE lmain_id = :main_id AND lsessionid = :session_id')
        ->execute(['main_id' => $mainId, 'session_id' => $duplicate]);
    $secondKey = $idempotencyKey . '-again';
    $again = $service->preview($mainId, $survivor, $duplicate, "Merged {$stamp}", 'Integration test merge', 1, $secondKey);
    $assert($again['executable'] === true, 'a revived merged customer is not blocked by its old redirect');
    $secondMergeId = (int) $service->execute($mainId, $survivor, $duplicate, "Merged {$stamp}", 'Integration test merge', 'MERGE CUSTOMER RECORDS', $secondKey, 1)['merge_id'];
    $redirect->execute(['main_id' => $mainId, 'old_id' => $duplicate]);
    $assert($redirect->fetchColumn() === $survivor, 'the second merge keeps a single redirect to the survivor');
    $facebookLink = $pdo->prepare('SELECT customer_id FROM messenger_conversations WHERE psid = :psid');
    $facebookLink->execute(['psid' => $facebookPsid]);
    $assert($facebookLink->fetchColumn() === $survivor, 'the linked Facebook profile follows the surviving customer');
} finally {
    $pdo->prepare('DELETE FROM messenger_conversations WHERE psid = :psid')->execute(['psid' => $facebookPsid]);
    foreach (array_filter([$secondMergeId ?? null]) as $extraMergeId) {
        $pdo->prepare('DELETE FROM tblaudit_trail WHERE lmain_id = :main_id AND lrefno = :refno')->execute(['main_id' => $mainId, 'refno' => 'merge:' . $extraMergeId]);
        $pdo->prepare('DELETE FROM customer_merge_transfer_log WHERE merge_id = :merge_id')->execute(['merge_id' => $extraMergeId]);
        $pdo->prepare('DELETE FROM customer_merge_redirects WHERE merge_id = :merge_id')->execute(['merge_id' => $extraMergeId]);
        $pdo->prepare('DELETE FROM customer_merge_requests WHERE id = :merge_id')->execute(['merge_id' => $extraMergeId]);
    }
    $pdo->prepare('DELETE FROM customer_merge_requests WHERE main_id = :main_id AND idempotency_key = :key')->execute(['main_id' => $mainId, 'key' => $idempotencyKey . '-again']);
    if ($mergeId !== null) {
        $pdo->prepare('DELETE FROM tblaudit_trail WHERE lmain_id = :main_id AND lrefno = :refno')->execute(['main_id' => $mainId, 'refno' => 'merge:' . $mergeId]);
        $pdo->prepare('DELETE FROM customer_merge_transfer_log WHERE merge_id = :merge_id')->execute(['merge_id' => $mergeId]);
        $pdo->prepare('DELETE FROM customer_merge_redirects WHERE merge_id = :merge_id')->execute(['merge_id' => $mergeId]);
        $pdo->prepare('DELETE FROM customer_merge_requests WHERE id = :merge_id')->execute(['merge_id' => $mergeId]);
    } else {
        $pdo->prepare('DELETE FROM customer_merge_requests WHERE main_id = :main_id AND idempotency_key = :key')->execute(['main_id' => $mainId, 'key' => $idempotencyKey]);
    }
    foreach ([$invoiceRef, $ledgerRef, $transactionRef, $collectionRef, $adjustmentRef] as $refno) {
        foreach (['tblcollection_item', 'tbltransaction_item', 'tbltransaction', 'tblledger', 'tblinvoice_itemrec', 'tblinvoice_list', 'tbladjustment'] as $table) {
            $pdo->prepare("DELETE FROM `{$table}` WHERE lrefno = :refno")->execute(['refno' => $refno]);
        }
    }
    $pdo->prepare('DELETE FROM tblcustomer_logs WHERE lmain_id = :main_id AND lnotes = :notes')->execute(['main_id' => (string) $mainId, 'notes' => $customerLogNote]);
    $pdo->prepare('DELETE FROM tblpatient_created_at WHERE lmain_id = :main_id AND lsessionid IN (:survivor, :duplicate)')
        ->execute(['main_id' => $mainId, 'survivor' => $survivor, 'duplicate' => $duplicate]);
    $pdo->prepare('DELETE FROM call_report_contact_read_states WHERE main_id = :main_id AND contact_id IN (:survivor, :duplicate) AND user_id = 1')->execute(['main_id' => $mainId, 'survivor' => $survivor, 'duplicate' => $duplicate]);
    $pdo->prepare('DELETE FROM tblvip_document_discount WHERE lmain_id = :main_id AND ldocument_refno = :refno')->execute(['main_id' => $mainId, 'refno' => $vipDocumentRef]);
    $pdo->prepare('DELETE FROM daily_call_do_not_contact_flags WHERE main_id = :main_id AND contact_id IN (:survivor, :duplicate)')->execute(['main_id' => $mainId, 'survivor' => $survivor, 'duplicate' => $duplicate]);
    $pdo->prepare('DELETE FROM tblpatient_stars WHERE lmain_id = :main_id AND lsessionid IN (:survivor, :duplicate)')->execute(['main_id' => $mainId, 'survivor' => $survivor, 'duplicate' => $duplicate]);
    $pdo->prepare('DELETE FROM tblpatient WHERE lmain_id = :main_id AND lsessionid IN (:survivor, :duplicate)')->execute(['main_id' => $mainId, 'survivor' => $survivor, 'duplicate' => $duplicate]);
}

echo "All live customer merge checks passed.\n";
