<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Controllers\StaffActivityController;
use App\Database;
use App\Repositories\AuthRepository;
use App\Repositories\RolePermissionRepository;
use App\Repositories\StaffActivityRepository;
use App\Support\Exceptions\HttpException;

$db = new Database(app_config());
$pdo = $db->pdo();
$auth = new AuthRepository($db);
$permissions = new RolePermissionRepository($db);
$controller = new StaffActivityController(new StaffActivityRepository($db), $auth, $permissions);
$mainId = 999100;
$noModuleId = 999101;
$withModuleId = 999102;
$targetId = 999103;
$otherMainId = 999110;
$otherAgentId = 999111;
$viewOffId = 999104;
$legacyModuleId = 999105;
$subMasterId = 999106;
$patientRef = 'SA193-CUST-1';
$passed = 0;

$check = static function (string $name, bool $ok) use (&$passed): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL: $name\n");
        exit(1);
    }
    $passed++;
};

$cleanup = static function () use ($pdo, $mainId, $noModuleId, $withModuleId, $targetId, $otherMainId, $otherAgentId, $viewOffId, $legacyModuleId, $subMasterId): void {
    $ids = [$mainId, $noModuleId, $withModuleId, $targetId, $otherMainId, $otherAgentId, $viewOffId, $legacyModuleId, $subMasterId];
    $in = implode(',', $ids);
    $pdo->exec("DELETE FROM tblaccount WHERE lid IN ($in)");
    $pdo->exec("DELETE FROM tblpage_visit WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM tblstaff_active_slot WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM tblstaff_request_log WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM tblaudit_trail WHERE lmain_id = $mainId");
    $pdo->exec("DELETE FROM tblcall_logs_v2 WHERE lagent_id IN ($in)");
    $pdo->exec("DELETE FROM tblinquiry WHERE lrefno = 'SA193-INQ-REFNO'");
    $pdo->exec("DELETE FROM tblpatient WHERE lsessionid LIKE 'SA193-%' OR lsessionid = '1930000000000000001'");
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
    $account->execute([$viewOffId, $mainId, '7', 'Fixture', 'ViewOff', json_encode(['home', 'maintenance-profile-staff-activity'])]);
    $pdo->prepare('UPDATE tblaccount SET laction_permissions = ? WHERE lid = ?')
        ->execute([json_encode(['global' => ['can_view' => true], 'pages' => ['Staff Activity' => ['can_view' => false]]]), $viewOffId]);
    $account->execute([$legacyModuleId, $mainId, '7', 'Fixture', 'LegacyModule', json_encode(['home', 'maintenance'])]);
    $account->execute([$subMasterId, $mainId, '1', 'Fixture', 'SubMaster', null]);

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
    // lcall_timestamp is stored in UTC; the timeline shows it in the database session time zone.
    $offset = (int) $pdo->query('SELECT TIME_TO_SEC(TIMEDIFF(NOW(), UTC_TIMESTAMP()))')->fetchColumn();
    $utc = static fn (string $local): string => date('Y-m-d H:i:s', strtotime($local) - $offset);
    $pdo->prepare('INSERT INTO tblcall_logs_v2 (lagent_id, ldevice_id, lphone_number, ldirection, lduration_seconds, lcall_timestamp, lcreated_at) VALUES (?, "dev", "09170000000", "outbound", 120, ?, ?)')
        ->execute([$targetId, $utc('2026-02-01 10:00:00'), '2026-03-05 23:00:00']);
    // Local 00:30 on Feb 1 is still Jan 31 in UTC for positive offsets: must land on Feb 1.
    $pdo->prepare('INSERT INTO tblcall_logs_v2 (lagent_id, ldevice_id, lphone_number, ldirection, lduration_seconds, lcall_timestamp, lcreated_at) VALUES (?, "dev", "09175550000", "missed", 0, ?, ?)')
        ->execute([$targetId, $utc('2026-02-01 00:30:00'), '2026-03-05 23:00:00']);
    $pdo->prepare('INSERT INTO tblpatient (lmain_id, lsessionid, lcompany) VALUES (?, ?, ?)')->execute([$mainId, $patientRef, 'ABC Trading']);
    $pdo->prepare('INSERT INTO tblpatient (lmain_id, lsessionid, lcompany) VALUES (?, ?, ?)')->execute([$otherMainId, 'SA193-OTHER', 'Other Co']);
    $log = $pdo->prepare('INSERT INTO tblstaff_request_log (main_id, user_id, at, route, page, record_ref, query_summary) VALUES (?, ?, ?, ?, ?, ?, "")');
    $log->execute([$mainId, $targetId, '2026-02-01 11:00:00', '/api/v1/customer-database/{sessionId}', 'Customer Database', $patientRef]);
    $log->execute([$mainId, $targetId, '2026-02-01 11:01:00', '/api/v1/customers/{sessionId}/ledger', 'Customer Database', 'SA193-UNKNOWN']);
    $log->execute([$mainId, $targetId, '2026-02-01 11:02:00', '/api/v1/customers/{sessionId}/ledger', 'Customer Database', 'SA193-OTHER']);
    $log->execute([$mainId, $targetId, '2026-02-01 11:03:00', '/api/v1/invoices/{id}', 'Invoice', $patientRef]);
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
    $check('call_rows_appear', count($calls) === 2 && $calls[1]['refno'] === '09170000000' && $calls[1]['action'] === 'outbound' && $calls[1]['detail'] === '120');
    $check('call_time_is_local_not_created_at', ($calls[1]['at'] ?? '') === '2026-02-01 10:00:00');
    $check('early_morning_call_lands_on_local_day', ($calls[0]['at'] ?? '') === '2026-02-01 00:30:00' && $calls[0]['action'] === 'missed');
    $summary = $feb['days'][0]['summary'] ?? [];
    $check('missed_call_counted_apart', ($summary['call_count'] ?? null) === 1 && ($summary['missed_call_count'] ?? null) === 1 && ($summary['call_seconds'] ?? null) === 120);
    $views = $ofKind('views');
    $check('view_row_appears', count($views) === 3 && $views[0]['items'][0]['refno'] === 'C-1' && $views[0]['page'] === 'Customers');
    $customerViews = $views[1]['items'] ?? [];
    $check('customer_name_resolved', ($customerViews[0]['ref_label'] ?? null) === 'ABC Trading' && $customerViews[0]['refno'] === $patientRef);
    $check('unknown_customer_falls_back_to_id', count($customerViews) === 3 && !isset($customerViews[1]['ref_label']) && $customerViews[1]['refno'] === 'SA193-UNKNOWN');
    $check('other_company_customer_not_resolved', !isset($customerViews[2]['ref_label']));
    $check('non_customer_route_keeps_id', !isset($views[2]['items'][0]['ref_label']) && $views[2]['items'][0]['refno'] === $patientRef);
    $check('route_not_exposed', !isset($customerViews[0]['route']));

    // Saved actions whose refno is a customer ID get the customer name and type.
    $pdo->prepare('INSERT INTO tblpatient (lmain_id, lsessionid, lcompany) VALUES (?, ?, ?)')->execute([$mainId, '1930000000000000001', 'Numeric Motors']);
    $audit = $pdo->prepare('INSERT INTO tblaudit_trail (lmain_id, luser_id, lpage, laction, ldatetime, lrefno, lreason) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $audit->execute([$mainId, $targetId, 'Daily Call Monitoring Dashboard', 'Add Customers Sales Report Messages', '2026-02-02 09:00:00', '1930000000000000001', 'ID: 1930000000000000001']);
    $audit->execute([$mainId, $targetId, 'Sales Order', 'Update', '2026-02-02 09:05:00', '1930000000000000999', 'ID: 1930000000000000999']);
    $audit->execute([$mainId, $targetId, 'Invoice', 'Create', '2026-02-02 09:10:00', 'TT-1', '']);
    $pdo->prepare('INSERT INTO tblinquiry (lmain_id, lrefno, linqno) VALUES (?, ?, ?)')->execute([$mainId, 'SA193-INQ-REFNO', 'SA193-INQ-1']);
    $audit->execute([$mainId, $targetId, 'Sales Inquiry', 'Create', '2026-02-02 09:20:00', 'SA193-INQ-1', '']);
    $feb2 = array_values(array_filter($call('days', $claims($mainId, '1'), ['user_id' => (string) $targetId, 'date_from' => '2026-02-02', 'date_to' => '2026-02-02'])['days'][0]['events'] ?? [], static fn (array $e): bool => $e['kind'] === 'action'));
    $check('customer_action_named', ($feb2[0]['ref_label'] ?? null) === 'Numeric Motors' && ($feb2[0]['ref_type'] ?? null) === 'customer');
    $check('non_customer_numeric_action_unnamed', !isset($feb2[1]['ref_label']) && !isset($feb2[1]['ref_type']));
    $inq = array_values(array_filter($feb2, static fn (array $e): bool => $e['page'] === 'Sales Inquiry'));
    $check('sales_inquiry_number_gets_record_id', ($inq[0]['record_id'] ?? null) === 'SA193-INQ-REFNO');
    $check('document_action_unnamed', !isset($feb2[2]['ref_type']) && $feb2[2]['refno'] === 'TT-1');

    // company scoping: another company's agent is not visible, even with its call rows
    $pdo->prepare('INSERT INTO tblcall_logs_v2 (lagent_id, ldevice_id, lphone_number, ldirection, lduration_seconds, lcall_timestamp, lcreated_at) VALUES (?, "dev", "09998887777", "inbound", 30, ?, ?)')
        ->execute([$otherAgentId, '2026-02-01 11:00:00', '2026-02-01 11:00:00']);
    $check('other_company_user_404', $statusOf(fn () => $call('days', $claims($mainId, '1'), ['user_id' => (string) $otherAgentId, 'date_from' => '2026-02-01', 'date_to' => '2026-02-01'])) === 404);
    $check('own_calls_exclude_other_company', !str_contains(json_encode($feb), '09998887777'));
    $check('active_dates_use_call_time', count($call('days', $claims($mainId, '1'), ['user_id' => (string) $targetId, 'date_from' => '2026-03-05', 'date_to' => '2026-03-06'])['days']) === 0);

    // System Access: page grant AND the Staff Activity "view" action permission
    $janQuery = ['user_id' => (string) $targetId, 'date_from' => '2026-01-01', 'date_to' => '2026-01-31'];
    $check('view_action_off_days_403', $statusOf(fn () => $call('days', $claims($viewOffId, '7'), $janQuery)) === 403);
    $check('view_action_off_users_403', $statusOf(fn () => $call('users', $claims($viewOffId, '7'))) === 403);
    $check('legacy_module_grant_allowed', count($call('days', $claims($legacyModuleId, '7'), $janQuery)['days']) === 7);
    $check('legacy_module_grant_users_ok', $statusOf(fn () => $call('users', $claims($legacyModuleId, '7'))) === 200);

    // Non-masters see staff only: never the owner or another master account
    $ownerQuery = ['user_id' => (string) $mainId, 'date_from' => '2026-01-01', 'date_to' => '2026-01-31'];
    $check('staff_viewer_cannot_read_owner', $statusOf(fn () => $call('days', $claims($withModuleId, '7'), $ownerQuery)) === 404);
    $check('staff_viewer_cannot_read_sub_master', $statusOf(fn () => $call('days', $claims($withModuleId, '7'), ['user_id' => (string) $subMasterId] + $ownerQuery)) === 404);
    $check('staff_viewer_user_list_has_no_masters', !in_array((string) $subMasterId, array_column($call('users', $claims($withModuleId, '7'))['items'], 'user_id'), true));
    $check('master_can_read_owner', $statusOf(fn () => $call('days', $claims($mainId, '1'), $ownerQuery)) === 200);
    $check('master_can_read_sub_master', $statusOf(fn () => $call('days', $claims($mainId, '1'), ['user_id' => (string) $subMasterId] + $ownerQuery)) === 200);

    // Overview: every staff member's day at a glance
    $overview = $call('overview', $claims($mainId, '1'), ['date' => '2026-02-01']);
    $byId = array_column($overview['items'], null, 'user_id');
    $check('overview_echoes_date', $overview['date'] === '2026-02-01' && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $overview['server_now']) === 1);
    $check('overview_lists_staff_not_masters', isset($byId[(string) $targetId], $byId[(string) $noModuleId]) && !isset($byId[(string) $mainId]) && !isset($byId[(string) $subMasterId]));
    $check('overview_other_company_hidden', !isset($byId[(string) $otherAgentId]));
    $check('overview_active_staff_has_summary', ($byId[(string) $targetId]['summary']['call_count'] ?? null) === 1 && count($byId[(string) $targetId]['summary']['active_by_hour'] ?? []) === 24);
    $check('overview_last_event_is_newest', is_array($byId[(string) $targetId]['last_event']) && ($byId[(string) $targetId]['last_event']['kind'] ?? '') !== 'idle' && ($byId[(string) $targetId]['last_event']['at'] ?? '') === $byId[(string) $targetId]['summary']['last_at']);
    $check('overview_idle_staff_null', $byId[(string) $noModuleId]['summary'] === null && $byId[(string) $noModuleId]['last_event'] === null);
    $check('overview_defaults_to_today', ($call('overview', $claims($mainId, '1'))['date'] ?? '') === substr($overview['server_now'], 0, 10));
    $check('overview_bad_date_422', $statusOf(fn () => $call('overview', $claims($mainId, '1'), ['date' => '2026-13-40'])) === 422);
    $check('overview_without_module_403', $statusOf(fn () => $call('overview', $claims($noModuleId, '7'))) === 403);

    // userCanView rule
    $check('userCanView_master', StaffActivityController::userCanView($auth, $permissions, ['ltype' => '1']) === true);
    $check('userCanView_no_module', StaffActivityController::userCanView($auth, $permissions, (array) $auth->findUserById($noModuleId)) === false);
    $check('userCanView_module', StaffActivityController::userCanView($auth, $permissions, (array) $auth->findUserById($withModuleId)) === true);
    $check('userCanView_view_action_off', StaffActivityController::userCanView($auth, $permissions, (array) $auth->findUserById($viewOffId)) === false);
    $check('userCanView_legacy_module', StaffActivityController::userCanView($auth, $permissions, (array) $auth->findUserById($legacyModuleId)) === true);
} finally {
    $cleanup();
}

echo "StaffActivityApiIntegrationTest: $passed passed\n";
