<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Controllers\StaffActivityController;
use App\Database;
use App\Repositories\AuthRepository;
use App\Repositories\StaffActivityRepository;
use App\Support\Exceptions\HttpException;

$db = new Database(app_config());
$pdo = $db->pdo();
$auth = new AuthRepository($db);
$controller = new StaffActivityController(new StaffActivityRepository($db), $auth);
$mainId = 999100;
$noModuleId = 999101;
$withModuleId = 999102;
$targetId = 999103;
$otherMainId = 999110;
$otherAgentId = 999111;
$passed = 0;

$check = static function (string $name, bool $ok) use (&$passed): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL: $name\n");
        exit(1);
    }
    $passed++;
};

$cleanup = static function () use ($pdo, $mainId, $noModuleId, $withModuleId, $targetId, $otherMainId, $otherAgentId): void {
    $ids = [$mainId, $noModuleId, $withModuleId, $targetId, $otherMainId, $otherAgentId];
    $in = implode(',', $ids);
    $pdo->exec("DELETE FROM tblaccount WHERE lid IN ($in)");
    $pdo->exec("DELETE FROM tblpage_visit WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM tblstaff_active_slot WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM tblstaff_request_log WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM tblaudit_trail WHERE lmain_id = $mainId");
    $pdo->exec("DELETE FROM tblcall_logs_v2 WHERE lagent_id IN ($in)");
};

$claims = static fn (int $sub, string $type): array => ['sub' => $sub, 'main_userid' => $mainId, 'user_type' => $type];
$call = static fn (string $method, array $claimsArr, array $query = []) => $controller->$method([], $query, ['__auth_claims' => $claimsArr]);
$statusOf = static function (callable $fn): int {
    try {
        $fn();
    } catch (HttpException $e) {
        return $e->statusCode();
    }
    return 200;
};

try {
    $cleanup();
    $account = $pdo->prepare('INSERT INTO tblaccount (lid, lmother_id, ltype, lstatus, lfname, llname, laccess_rights) VALUES (?, ?, ?, 1, ?, ?, ?)');
    $account->execute([$mainId, 0, '1', 'Fixture', 'Owner', null]);
    $account->execute([$noModuleId, $mainId, '7', 'Fixture', 'NoModule', json_encode(['home'])]);
    $account->execute([$withModuleId, $mainId, '7', 'Fixture', 'WithModule', json_encode(['home', 'maintenance-profile-staff-activity'])]);
    $account->execute([$targetId, $mainId, '7', 'Zed', 'Target', json_encode(['home'])]);

    $account->execute([$otherMainId, 0, '1', 'Other', 'Owner', null]);
    $account->execute([$otherAgentId, $otherMainId, '7', 'Other', 'Agent', json_encode(['home'])]);
    $visit = $pdo->prepare('INSERT INTO tblpage_visit (main_id, user_id, module_id, page_label, kind, opened_at) VALUES (?, ?, ?, ?, ?, ?)');
    for ($d = 1; $d <= 9; $d++) {
        $visit->execute([$mainId, $targetId, 'sales-x', 'Sales X', 'open', sprintf('2026-01-%02d 09:00:00', $d)]);
    }

    $master = $call('days', $claims($mainId, '1'), ['user_id' => (string) $targetId, 'date_from' => '2026-01-01', 'date_to' => '2026-01-31']);
    $check('master_sees_days', count($master['days']) === 7 && $master['days'][0]['date'] === '2026-01-09');

    $check('staff_without_module_gets_403', $statusOf(fn () => $call('days', $claims($noModuleId, '7'), ['user_id' => (string) $targetId, 'date_from' => '2026-01-01', 'date_to' => '2026-01-31'])) === 403);
    $check('staff_without_module_users_403', $statusOf(fn () => $call('users', $claims($noModuleId, '7'))) === 403);
    $withModule = $call('days', $claims($withModuleId, '7'), ['user_id' => (string) $targetId, 'date_from' => '2026-01-01', 'date_to' => '2026-01-31']);
    $check('staff_with_module_ok', count($withModule['days']) === 7);
    $check('bad_date_422', $statusOf(fn () => $call('days', $claims($mainId, '1'), ['user_id' => (string) $targetId, 'date_from' => 'nope', 'date_to' => '2026-01-31'])) === 422);

    $users = $call('users', $claims($mainId, '1'));
    $names = array_column($users['items'], 'name');
    $check('users_lists_active_staff_sorted', in_array('Zed Target', $names, true) && $names === array_values(array_unique($names)) && $names === (static function ($n) { sort($n); return $n; })($names));

    // paging: 9 active days -> 7 then 2
    $check('paging_first_has_next', $master['next_before'] === '2026-01-03');
    $second = $call('days', $claims($mainId, '1'), ['user_id' => (string) $targetId, 'date_from' => '2026-01-01', 'date_to' => '2026-01-31', 'before' => $master['next_before']]);
    $check('paging_second_two_days', count($second['days']) === 2 && $second['next_before'] === null && $second['days'][0]['date'] === '2026-01-02');

    // call + request log + latin1 audit reason
    $pdo->prepare('INSERT INTO tblcall_logs_v2 (lagent_id, ldevice_id, lphone_number, ldirection, lduration_seconds, lcall_timestamp, lcreated_at) VALUES (?, "dev", "09170000000", "outbound", 120, ?, ?)')
        ->execute([$targetId, '2026-02-01 10:00:00', '2026-02-01 10:00:00']);
    $pdo->prepare('INSERT INTO tblstaff_request_log (main_id, user_id, at, route, page, record_ref, query_summary) VALUES (?, ?, ?, "/x", "Customers", "C-1", "")')
        ->execute([$mainId, $targetId, '2026-02-01 10:05:00']);
    $pdo->prepare('INSERT INTO tblaudit_trail (lmain_id, luser_id, lpage, laction, ldatetime, lrefno, lreason) VALUES (?, ?, "Sales", "Edit", ?, "R-1", ?)')
        ->execute([$mainId, $targetId, '2026-02-01 10:10:00', 'Peñaflor']);
    $feb = $call('days', $claims($mainId, '1'), ['user_id' => (string) $targetId, 'date_from' => '2026-02-01', 'date_to' => '2026-02-01']);
    $events = $feb['days'][0]['events'] ?? [];
    $ofKind = static fn (string $kind): array => array_values(array_filter($events, static fn (array $e): bool => $e['kind'] === $kind));
    $actions = $ofKind('action');
    $check('latin1_reason_merges', count($feb['days']) === 1 && count($actions) === 1 && $actions[0]['detail'] === 'Peñaflor' && $actions[0]['refno'] === 'R-1');
    $calls = $ofKind('call');
    $check('call_row_appears', count($calls) === 1 && $calls[0]['refno'] === '09170000000' && $calls[0]['action'] === 'outbound' && $calls[0]['detail'] === '120');
    $views = $ofKind('views');
    $check('view_row_appears', count($views) === 1 && $views[0]['items'][0]['refno'] === 'C-1' && $views[0]['page'] === 'Customers');

    // company scoping: another company's agent is not visible, even with its call rows
    $pdo->prepare('INSERT INTO tblcall_logs_v2 (lagent_id, ldevice_id, lphone_number, ldirection, lduration_seconds, lcall_timestamp, lcreated_at) VALUES (?, "dev", "09998887777", "inbound", 30, ?, ?)')
        ->execute([$otherAgentId, '2026-02-01 11:00:00', '2026-02-01 11:00:00']);
    $check('other_company_user_404', $statusOf(fn () => $call('days', $claims($mainId, '1'), ['user_id' => (string) $otherAgentId, 'date_from' => '2026-02-01', 'date_to' => '2026-02-01'])) === 404);
    $check('own_calls_exclude_other_company', !str_contains(json_encode($feb), '09998887777'));

    // userCanView rule
    $check('userCanView_master', StaffActivityController::userCanView($auth, ['ltype' => '1']) === true);
    $check('userCanView_no_module', StaffActivityController::userCanView($auth, (array) $auth->findUserById($noModuleId)) === false);
    $check('userCanView_module', StaffActivityController::userCanView($auth, (array) $auth->findUserById($withModuleId)) === true);
} finally {
    $cleanup();
}

echo "StaffActivityApiIntegrationTest: $passed passed\n";
