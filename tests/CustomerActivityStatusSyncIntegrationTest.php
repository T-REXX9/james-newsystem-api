<?php

declare(strict_types=1);

/**
 * Customer Status is set automatically: Inactive after 3 months without an
 * Invoice / Order Slip, Active again after a purchase. Prospects without sales
 * and Blacklisted customers are never touched.
 *
 * The sync is table-wide, so every tblpatient status is snapshotted first and
 * restored afterwards; disposable test rows are deleted.
 *
 * Run with: php tests/CustomerActivityStatusSyncIntegrationTest.php
 */

require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Services/CustomerActivityStatusService.php';

use App\Database;
use App\Repositories\StatementOfAccountRepository;
use App\Services\CustomerActivityStatusService;

$db = new Database(app_config());
$pdo = $db->pdo();
$mainId = 1;
$tag = 'AUTO-STATUS-' . date('YmdHis') . '-' . random_int(1000, 9999);
$today = new DateTimeImmutable('today');
$recent = $today->modify('-1 month')->format('Y-m-d 10:00:00');
$old = $today->modify('-4 months')->format('Y-m-d 10:00:00');
$failed = 0;
$assert = static function (bool $condition, string $label) use (&$failed): void {
    if (!$condition) {
        $failed++;
        echo 'FAIL: ' . $label . "\n";
        return;
    }
    echo 'PASS: ' . $label . "\n";
};

// key => [starting lstatus, profile type, record created, purchase date|null, ledger ref name]
$cases = [
    'lapsed_active' => [1, 'Old', $old, $old, 'Invoice'],
    'recent_inactive' => [0, 'Old', $old, $recent, 'Order Slip'],
    'recent_active' => [1, 'Old', $old, $recent, 'Invoice'],
    'never_bought_old' => [1, 'Old', $old, null, ''],
    'never_bought_new' => [1, 'Old', $recent, null, ''],
    'prospect_no_sales' => [1, 'Prospect', $old, null, ''],
    'prospective_status' => [3, 'Old', $old, $old, 'Invoice'],
    'blacklisted' => [4, 'Old', $old, $old, 'Invoice'],
    'collection_only' => [1, 'Old', $old, $recent, 'Collection'],
];
$ids = [];

$pdo->exec('DROP TEMPORARY TABLE IF EXISTS tmp_status_snapshot');
$pdo->exec('CREATE TEMPORARY TABLE tmp_status_snapshot AS SELECT lid, lstatus FROM tblpatient');

try {
    $insertPatient = $pdo->prepare(
        'INSERT INTO tblpatient (lmain_id, lsessionid, lcompany, lpatient_code, lstatus, lprofile_type, ldatetime, ldatereg, lsince, ldeleted)
         VALUES (:main_id, :sid, :company, :code, :status, :profile, :created, :created_reg, :since, 0)'
    );
    $insertLedger = $pdo->prepare(
        'INSERT INTO tblledger (lmainid, lcustomerid, ltype, lref_name, lrefno, ldatetime, ldebit, lcredit)
         VALUES (:main_id, :sid, :type, :ref_name, :refno, :dt, :debit, :credit)'
    );
    foreach ($cases as $key => [$status, $profile, $created, $purchase, $refName]) {
        $sid = $tag . '-' . $key;
        $ids[$key] = $sid;
        $insertPatient->execute([
            'main_id' => $mainId,
            'sid' => $sid,
            'company' => $sid,
            'code' => $sid,
            'status' => $status,
            'profile' => $profile,
            'created' => $created,
            'created_reg' => $created,
            'since' => substr($created, 0, 10),
        ]);
        if ($purchase !== null) {
            $isCollection = $refName === 'Collection';
            $insertLedger->execute([
                'main_id' => (string) $mainId,
                'sid' => $sid,
                'type' => $isCollection ? 'Credit' : 'Debit',
                'ref_name' => $refName,
                'refno' => $sid,
                'dt' => $purchase,
                'debit' => $isCollection ? 0 : 1000,
                'credit' => $isCollection ? 1000 : 0,
            ]);
        }
    }

    $service = new CustomerActivityStatusService($db);
    $first = $service->sync($today);
    $statusOf = static function (string $sid) use ($pdo): ?int {
        $stmt = $pdo->prepare('SELECT lstatus FROM tblpatient WHERE lsessionid = :sid');
        $stmt->execute(['sid' => $sid]);
        $value = $stmt->fetchColumn();
        return $value === false || $value === null ? null : (int) $value;
    };

    $assert($statusOf($ids['lapsed_active']) === 0, 'Active customer with no purchase for 4 months becomes Inactive');
    $assert($statusOf($ids['recent_inactive']) === 1, 'Inactive customer who bought last month becomes Active (Order Slip counts)');
    $assert($statusOf($ids['recent_active']) === 1, 'Recent buyer stays Active');
    $assert($statusOf($ids['never_bought_old']) === 0, 'Customer created 4 months ago that never bought becomes Inactive');
    $assert($statusOf($ids['never_bought_new']) === 1, 'Customer created last month keeps Active during the 3-month grace');
    $assert($statusOf($ids['prospect_no_sales']) === 1, 'Prospect without sales is not touched');
    $assert($statusOf($ids['prospective_status']) === 3, 'Prospective status (3) is not touched');
    $assert($statusOf($ids['blacklisted']) === 4, 'Blacklisted (4) is not touched');
    $assert($statusOf($ids['collection_only']) === 0, 'A collection is not a purchase');
    $assert($first['activated'] >= 1 && $first['deactivated'] >= 3, 'Sync reports changed-row counts');

    $second = $service->sync($today);
    $assert($second['activated'] === 0 && $second['deactivated'] === 0, 'Second run changes nothing (idempotent)');

    $soa = new StatementOfAccountRepository($db);
    $picker = $soa->listCustomers($mainId, $tag, 50, '1');
    $pickerIds = array_map(static fn (array $row): string => (string) ($row['session_id'] ?? ''), $picker['items'] ?? $picker);
    $assert(in_array($ids['lapsed_active'], $pickerIds, true), 'Inactive customer is still selectable in Statement of Account');
} finally {
    $pdo->prepare('DELETE FROM tblledger WHERE lcustomerid LIKE :tag')->execute(['tag' => $tag . '%']);
    $pdo->prepare('DELETE FROM tblpatient WHERE lsessionid LIKE :tag')->execute(['tag' => $tag . '%']);
    $pdo->exec('UPDATE tblpatient p JOIN tmp_status_snapshot s ON s.lid = p.lid SET p.lstatus = s.lstatus WHERE NOT (p.lstatus <=> s.lstatus)');
    $pdo->exec('DROP TEMPORARY TABLE IF EXISTS tmp_status_snapshot');
}

if ($failed > 0) {
    exit(1);
}
