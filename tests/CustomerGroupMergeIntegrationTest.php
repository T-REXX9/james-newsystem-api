<?php

declare(strict_types=1);

/**
 * Live MySQL check for merging a group of duplicate customers at once
 * (Duplicate Customers page "Merge selected").
 *
 * Run with: php tests/CustomerGroupMergeIntegrationTest.php
 */

require __DIR__ . '/../src/bootstrap.php';

use App\Database;
use App\Services\CustomerMergeService;

$db = new Database(app_config());
$pdo = $db->pdo();
$service = new CustomerMergeService($db);
$mainId = 1;
$stamp = date('YmdHis') . '-' . random_int(1000, 9999);
$keep = "GROUP-K-{$stamp}";
$dupA = "GROUP-A-{$stamp}";
$dupB = "GROUP-B-{$stamp}";
$ids = [$keep, $dupA, $dupB];
$ledgerRef = "GROUP-L-{$stamp}";
$failures = 0;

$assert = static function (bool $condition, string $label) use (&$failures): void {
    echo ($condition ? 'PASS' : 'FAIL') . ": {$label}\n";
    if (!$condition) {
        $failures++;
    }
};
$in = implode(',', array_map([$pdo, 'quote'], $ids));

try {
    $insert = $pdo->prepare(
        'INSERT INTO tblpatient (lmain_id, lsessionid, lcompany, lstatus, lprofile_type, lverification, lprice_group, ltin, lmobile, lsales_person, ldeleted)
         VALUES (:main_id, :id, :company, 1, \'Old\', \'Verified\', :price_group, :tin, :mobile, \'1\', 0)'
    );
    $insert->execute(['main_id' => $mainId, 'id' => $keep, 'company' => "Group Keep {$stamp}", 'price_group' => 'VIP 1', 'tin' => '111-222-333-000', 'mobile' => '']);
    // Different price group and TIN: the kept customer's values must win without asking.
    $insert->execute(['main_id' => $mainId, 'id' => $dupA, 'company' => "Group Keep {$stamp} Branch", 'price_group' => 'Retail', 'tin' => '999-999-999-000', 'mobile' => '09171112222']);
    $insert->execute(['main_id' => $mainId, 'id' => $dupB, 'company' => "group keep {$stamp}", 'price_group' => '', 'tin' => '', 'mobile' => '']);
    $pdo->prepare('INSERT INTO tblledger (lcustomerid, lrefno, lmainid, ldebit, lcredit, ltype) VALUES (:id, :refno, :main_id, 75.00, 0.00, \'Group merge test\')')
        ->execute(['id' => $dupB, 'refno' => $ledgerRef, 'main_id' => (string) $mainId]);

    $described = $service->describeGroup($mainId, $ids);
    $assert(count($described['customers']) === 3, 'a hand-made group describes all three customers');

    $result = $service->mergeGroup($mainId, $keep, [$dupA, $dupB, $keep], '', 1);
    $assert($result['merged'] === [$dupA, $dupB] && $result['failed'] === [], 'both duplicates merge into the kept customer');

    $live = $pdo->query("SELECT lsessionid FROM tblpatient WHERE lmain_id = {$mainId} AND COALESCE(ldeleted, 0) = 0 AND lsessionid IN ({$in})")->fetchAll(PDO::FETCH_COLUMN);
    $assert($live === [$keep], 'only the kept customer remains');

    $kept = $pdo->query("SELECT lcompany, lprice_group, ltin, lmobile FROM tblpatient WHERE lmain_id = {$mainId} AND lsessionid = " . $pdo->quote($keep))->fetch(PDO::FETCH_ASSOC);
    $assert($kept['lcompany'] === "Group Keep {$stamp}", 'the kept customer keeps its name');
    $assert($kept['lprice_group'] === 'VIP 1' && $kept['ltin'] === '111-222-333-000', 'differing settings keep the kept customer\'s values');
    $assert($kept['lmobile'] === '09171112222', 'a blank detail is filled from a merged customer');

    $ledger = $pdo->prepare('SELECT lcustomerid FROM tblledger WHERE lrefno = :refno');
    $ledger->execute(['refno' => $ledgerRef]);
    $assert($ledger->fetchColumn() === $keep, 'the merged customer\'s ledger row moved to the kept customer');

    $redirects = (int) $pdo->query("SELECT COUNT(*) FROM customer_merge_redirects WHERE main_id = {$mainId} AND surviving_customer_session_id = " . $pdo->quote($keep))->fetchColumn();
    $assert($redirects === 2, 'both old customer IDs point to the kept customer');

    $again = $service->mergeGroup($mainId, $keep, [$dupA], '', 1);
    $assert($again['merged'] === [] && count($again['failed']) === 1, 'merging an already merged customer reports a failure instead of crashing');
} finally {
    $mergeIds = $pdo->query("SELECT id FROM customer_merge_requests WHERE main_id = {$mainId} AND survivor_session_id IN ({$in})")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($mergeIds as $mergeId) {
        $pdo->prepare('DELETE FROM tblaudit_trail WHERE lmain_id = :main_id AND lrefno = :refno')->execute(['main_id' => $mainId, 'refno' => 'merge:' . $mergeId]);
        $pdo->prepare('DELETE FROM customer_merge_transfer_log WHERE merge_id = :id')->execute(['id' => $mergeId]);
        $pdo->prepare('DELETE FROM customer_merge_redirects WHERE merge_id = :id')->execute(['id' => $mergeId]);
        $pdo->prepare('DELETE FROM customer_merge_requests WHERE id = :id')->execute(['id' => $mergeId]);
    }
    $pdo->prepare('DELETE FROM tblledger WHERE lrefno = :refno')->execute(['refno' => $ledgerRef]);
    $pdo->exec("DELETE FROM tblpatient_created_at WHERE lmain_id = {$mainId} AND lsessionid IN ({$in})");
    $pdo->exec("DELETE FROM tblpatient WHERE lmain_id = {$mainId} AND lsessionid IN ({$in})");
}

$left = (int) $pdo->query("SELECT COUNT(*) FROM tblpatient WHERE lsessionid IN ({$in})")->fetchColumn();
$assert($left === 0, 'test customers were cleaned up');
exit($failures === 0 ? 0 : 1);
