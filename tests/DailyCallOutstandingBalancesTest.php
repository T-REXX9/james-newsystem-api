<?php

declare(strict_types=1);

/**
 * Daily Call outstanding balance / terms regression test.
 *
 * Run: php api/tests/DailyCallOutstandingBalancesTest.php
 *
 * - Balances match the Customer Database balance for the same customers.
 * - Sales agents only receive balances for customers they can see.
 * - Master List rows carry the customer's terms.
 */

require __DIR__ . '/../src/bootstrap.php';

// Holds several full Master List results (~5k rows each) at once.
ini_set('memory_limit', '512M');

use App\Controllers\DailyCallMonitoringController;
use App\Database;
use App\Repositories\CallReportRepository;
use App\Repositories\CustomerDatabaseRepository;
use App\Repositories\DailyCallMonitoringRepository;

$db = new Database(app_config());
$pdo = $db->pdo();
$mainId = (int) (getenv('DAILY_CALL_TEST_MAIN_ID') ?: 1);
$masterUserId = (int) (getenv('DAILY_CALL_TEST_USER_ID') ?: 1);

$customerDatabase = new CustomerDatabaseRepository($db);
$controller = new DailyCallMonitoringController(
    new DailyCallMonitoringRepository($db),
    new CallReportRepository($db),
    $customerDatabase,
    new App\Repositories\CustomerRepository($db)
);

$failures = [];
$check = static function (bool $ok, string $message) use (&$failures): void {
    echo ($ok ? '  PASS ' : '  FAIL ') . $message . "\n";
    if (!$ok) {
        $failures[] = $message;
    }
};

// 1. Master user: balances match Customer Database.
$masterClaims = ['__auth_claims' => ['sub' => $masterUserId, 'main_userid' => $mainId]];
$started = microtime(true);
$masterBalances = (array) ($controller->outstandingBalances([], [], $masterClaims)['balances'] ?? []);
$elapsedMs = (microtime(true) - $started) * 1000;
$check(count($masterBalances) > 0, 'master user receives outstanding balances');
$check($elapsedMs < 3000, sprintf('outstanding balances load under 3s (%.0f ms)', $elapsedMs));

$sample = array_slice(array_keys(array_filter($masterBalances, static fn ($b) => abs((float) $b) > 0.009)), 0, 15);
$mismatches = [];
foreach ($sample as $customerId) {
    $customer = $customerDatabase->getCustomer($mainId, (string) $customerId);
    if ($customer === null) {
        continue;
    }
    $expected = round((float) ($customer['latest_balance'] ?? $customer['latestBalance'] ?? 0), 2);
    if (abs($expected - (float) $masterBalances[$customerId]) > 0.01) {
        $mismatches[] = "{$customerId}: daily call {$masterBalances[$customerId]} vs customer database {$expected}";
    }
}
$check($sample !== [] && $mismatches === [], 'balances match Customer Database' . ($mismatches ? ' — ' . implode('; ', $mismatches) : ''));

// 2. Master List rows include terms.
$masterList = $controller->masterList([], ['from_date' => '2025-10-01'], $masterClaims);
$items = $masterList['items'] ?? [];
$check($items !== [] && array_key_exists('terms', $items[0]), 'master list rows include terms');
$termsStmt = $pdo->prepare(
    "SELECT lsessionid, TRIM(lterms) FROM tblpatient
     WHERE lmain_id = :main_id AND COALESCE(ldeleted, 0) = 0 AND TRIM(COALESCE(lterms, '')) <> ''
     LIMIT 1"
);
$termsStmt->execute(['main_id' => $mainId]);
[$termsCustomerId, $expectedTerms] = $termsStmt->fetch(PDO::FETCH_NUM) ?: ['', ''];
if ($termsCustomerId !== '') {
    $row = current(array_filter($items, static fn ($item) => (string) $item['id'] === (string) $termsCustomerId));
    $check($row !== false && $row['terms'] === $expectedTerms, "master list shows terms \"{$expectedTerms}\" for {$termsCustomerId}");
}

// 3. Scoped sales agent: balances limited to customers visible to them.
$agentStmt = $pdo->prepare(
    'SELECT a.lid FROM tblaccount a
     WHERE a.lmother_id = :main_id
       AND CAST(COALESCE(a.ltype, 0) AS SIGNED) NOT IN (1)
       AND COALESCE(a.lstatus, 0) = 1
       AND EXISTS (SELECT 1 FROM tblpatient p WHERE p.lmain_id = :customer_main_id AND p.lsales_person = a.lid AND COALESCE(p.ldeleted, 0) = 0)
     ORDER BY a.lid LIMIT 25'
);
$agentStmt->execute(['main_id' => $mainId, 'customer_main_id' => $mainId]);
$scopedAgentChecked = false;
foreach ($agentStmt->fetchAll(PDO::FETCH_COLUMN) as $agentId) {
    $agentClaims = ['__auth_claims' => ['sub' => (int) $agentId, 'main_userid' => $mainId]];
    $agentItems = $controller->masterList([], ['from_date' => '2025-10-01'], $agentClaims)['items'] ?? [];
    if (count($agentItems) >= count($items)) {
        continue; // "view all" account, not scoped
    }
    $agentVisibleIds = array_flip(array_map(static fn ($item) => (string) $item['id'], $agentItems));
    $agentBalances = (array) ($controller->outstandingBalances([], [], $agentClaims)['balances'] ?? []);
    $leaked = array_diff_key($agentBalances, $agentVisibleIds);
    $check($leaked === [], "scoped agent {$agentId} only receives balances for their visible customers (" . count($leaked) . ' leaked)');
    $scopedAgentChecked = true;
    break;
}
if (!$scopedAgentChecked) {
    echo "  SKIP no scoped sales agent fixture found\n";
}

if ($failures !== []) {
    echo "\nDaily Call outstanding balances: " . count($failures) . " failure(s)\n";
    exit(1);
}
echo "\nDaily Call outstanding balances: all checks passed\n";
