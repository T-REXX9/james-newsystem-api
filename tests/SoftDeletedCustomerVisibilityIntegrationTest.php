<?php

declare(strict_types=1);

/**
 * Regression coverage for deleted customers across customer lists and lookups.
 *
 * Run with: php tests/SoftDeletedCustomerVisibilityIntegrationTest.php
 */

require __DIR__ . '/../src/bootstrap.php';

use App\Database;
use App\Repositories\AccountsReceivableRepository;
use App\Repositories\AdjustmentEntryRepository;
use App\Repositories\ContactsRepository;
use App\Repositories\CustomerDatabaseRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\FreightChargesRepository;
use App\Repositories\InquiryReportRepository;
use App\Repositories\LocalRecycleBinRepository;
use App\Repositories\SalesInquiryRepository;
use App\Repositories\SalesReportRepository;
use App\Repositories\SpecialPriceRepository;
use App\Repositories\StatementOfAccountRepository;

$db = new Database(app_config());
$pdo = $db->pdo();
$mainId = 1;
$sessionId = 'SOFT-DELETE-' . date('YmdHis') . '-' . random_int(1000, 9999);
$survivorId = 'SOFT-MERGE-SURVIVOR-' . date('YmdHis') . '-' . random_int(1000, 9999);
$company = 'Soft Deleted Visibility ' . $sessionId;
$mergeKey = 'soft-delete-visibility-' . $sessionId;
$mergeId = null;
$assert = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo 'PASS: ' . $label . "\n";
};
$hasCustomer = static function (array $items) use ($sessionId): bool {
    foreach ($items as $item) {
        if ((string) ($item['session_id'] ?? $item['id'] ?? $item['lsessionid'] ?? '') === $sessionId) {
            return true;
        }
    }
    return false;
};

try {
    $pdo->prepare(
        'INSERT INTO tblpatient (lmain_id, lsessionid, lcompany, lpatient_code, lstatus, lprofile_type, lsince, ldeleted)
         VALUES (:main_id, :session_id, :company, :code, 1, \'Old\', \'2025-01-01\', 1)'
    )->execute([
        'main_id' => $mainId,
        'session_id' => $sessionId,
        'company' => $company,
        'code' => $sessionId,
    ]);
    $pdo->prepare(
        'INSERT INTO tblpatient (lmain_id, lsessionid, lcompany, lpatient_code, lstatus, lprofile_type, ldeleted)
         VALUES (:main_id, :session_id, :company, :code, 1, \'Old\', 0)'
    )->execute([
        'main_id' => $mainId,
        'session_id' => $survivorId,
        'company' => 'Soft Merge Survivor ' . $survivorId,
        'code' => $survivorId,
    ]);

    $mergeInsert = $pdo->prepare(
        'INSERT INTO customer_merge_requests
            (main_id, survivor_session_id, duplicate_session_id, final_company_name, merge_reason,
             idempotency_key, status, requested_by)
         VALUES (:main_id, :survivor_id, :duplicate_id, :company, \'visibility regression\', :idempotency_key, \'completed\', 1)'
    );
    $mergeInsert->execute([
        'main_id' => $mainId,
        'survivor_id' => $survivorId,
        'duplicate_id' => $sessionId,
        'company' => 'Soft Merge Survivor ' . $survivorId,
        'idempotency_key' => $mergeKey,
    ]);
    $mergeId = (int) $pdo->lastInsertId();
    $pdo->prepare(
        'INSERT INTO customer_merge_redirects
            (main_id, old_customer_session_id, surviving_customer_session_id, merge_id, merged_by)
         VALUES (:main_id, :duplicate_id, :survivor_id, :merge_id, 1)'
    )->execute([
        'main_id' => $mainId,
        'duplicate_id' => $sessionId,
        'survivor_id' => $survivorId,
        'merge_id' => $mergeId,
    ]);

    $customerDatabase = new CustomerDatabaseRepository($db);
    $assert(!$hasCustomer($customerDatabase->listCustomers($mainId, $company, 'all', 1, 50, 'picker')['items']), 'Customer Database picker excludes deleted customer');
    $assert(!(new InquiryReportRepository($db))->listCustomers($mainId, $company, 50), 'Inquiry Report customer list excludes deleted customer');
    $assert(!(new SalesReportRepository($db))->listCustomers($mainId, $company, 50), 'Sales Report customer list excludes deleted customer');
    $assert(!(new StatementOfAccountRepository($db))->listCustomers($mainId, $company, 50), 'Statement of Account customer list excludes deleted customer');
    $assert(!$hasCustomer((new SpecialPriceRepository($db))->listCustomers($mainId, $company, 1, 50)['items']), 'Special Price customer list excludes deleted customer');
    $assert((new ContactsRepository($db))->show($mainId, $sessionId) === null, 'legacy Contacts lookup hides deleted customer');
    $recycleBin = new LocalRecycleBinRepository($db);
    $deletedCustomerEntries = array_filter(
        $recycleBin->list($mainId),
        static fn(array $entry): bool => (string) ($entry['item_id'] ?? '') === $sessionId
    );
    $assert($deletedCustomerEntries === [], 'Recycle Bin hides merged customer duplicates');
    $assert(!$recycleBin->restore($mainId, 'contact', $sessionId), 'Recycle Bin cannot restore a merged customer duplicate');

    $receivables = (new AccountsReceivableRepository($db))->getReport($mainId, $sessionId, 'All', 'all', null, null);
    $assert(!$hasCustomer($receivables['customers'] ?? []), 'Accounts Receivable lookup excludes deleted customer');

    $customer = new CustomerRepository($db);
    $assert($customer->findCustomerBySession($sessionId, $mainId) === null, 'Customer Ledger and Purchase History identity lookup excludes deleted customer');
    $ledgerLookupRejected = false;
    try {
        $customer->getCustomerLedger($sessionId, 'detailed', 'all', null, null, $mainId);
    } catch (RuntimeException $error) {
        $ledgerLookupRejected = $error->getMessage() === 'Customer not found';
    }
    $assert($ledgerLookupRejected, 'Customer Ledger fallback refuses to resurrect a soft-deleted customer');

    $freight = new FreightChargesRepository($db);
    $freightLookup = new ReflectionMethod($freight, 'getCustomerBySession');
    $assert($freightLookup->invoke($freight, $sessionId) === null, 'Freight Charges customer lookup excludes deleted customer');

    $adjustment = new AdjustmentEntryRepository($db);
    $adjustmentLookup = new ReflectionMethod($adjustment, 'getCustomerBySession');
    $assert($adjustmentLookup->invoke($adjustment, $sessionId) === null, 'Adjustment Entry customer lookup excludes deleted customer');

    $inquiry = new SalesInquiryRepository($db);
    $snapshot = new ReflectionMethod($inquiry, 'getCustomerSnapshot');
    $assert($snapshot->invoke($inquiry, $mainId, $sessionId) === null, 'Sales Inquiry customer lookup excludes deleted customer');
} finally {
    if ($mergeId !== null) {
        $pdo->prepare('DELETE FROM customer_merge_redirects WHERE merge_id = :merge_id')->execute(['merge_id' => $mergeId]);
        $pdo->prepare('DELETE FROM customer_merge_requests WHERE id = :merge_id')->execute(['merge_id' => $mergeId]);
    }
    $pdo->prepare('DELETE FROM tblpatient WHERE lmain_id = :main_id AND lsessionid = :session_id')
        ->execute(['main_id' => $mainId, 'session_id' => $sessionId]);
    $pdo->prepare('DELETE FROM tblpatient WHERE lmain_id = :main_id AND lsessionid = :session_id')
        ->execute(['main_id' => $mainId, 'session_id' => $survivorId]);
}

echo "All soft-deleted customer visibility checks passed.\n";
