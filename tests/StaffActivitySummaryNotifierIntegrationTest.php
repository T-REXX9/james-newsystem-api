<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Database;
use App\Services\StaffActivitySummaryNotifier;

$db = new Database(app_config());
$pdo = $db->pdo();
$mainId = 999200;
$activeId = 999201;
$idleId = 999202;
$permittedId = 999203;
$blockedId = 999204;
$inactiveId = 999205;
$viewOffId = 999206;
$legacyId = 999207;
$date = '2026-03-10';
$passed = 0;

$check = static function (string $name, bool $ok) use (&$passed): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL: $name\n");
        exit(1);
    }
    $passed++;
};

$ids = [$mainId, $activeId, $idleId, $permittedId, $blockedId, $inactiveId, $viewOffId, $legacyId];
$in = implode(',', $ids);
$cleanup = static function () use ($pdo, $in, $mainId): void {
    $pdo->exec("DELETE FROM tblnotifications WHERE luserid IN ($in) OR lmain_id = '$mainId'");
    $pdo->exec("DELETE FROM tblaccount WHERE lid IN ($in)");
    $pdo->exec("DELETE FROM tblpage_visit WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM tblstaff_active_slot WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM tblstaff_request_log WHERE user_id IN ($in)");
    $pdo->exec("DELETE FROM tblcall_logs_v2 WHERE lagent_id IN ($in)");
    $pdo->exec("DELETE FROM tblaudit_trail WHERE lmain_id = $mainId");
};
$rows = static function () use ($pdo, $in): array {
    return $pdo->query("SELECT luserid, ltitle, lmessage, lrefno FROM tblnotifications WHERE luserid IN ($in) ORDER BY lid")->fetchAll(PDO::FETCH_ASSOC);
};

try {
    $cleanup();
    $account = $pdo->prepare('INSERT INTO tblaccount (lid, lmother_id, ltype, lstatus, lfname, llname, laccess_rights) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $account->execute([$mainId, 0, '1', 1, 'Fixture', 'Owner', null]);
    $account->execute([$activeId, $mainId, '7', 1, 'Ana', 'Active', json_encode(['home'])]);
    $account->execute([$idleId, $mainId, '7', 1, 'Ben', 'Idle', json_encode(['home'])]);
    $account->execute([$permittedId, $mainId, '7', 1, 'Pia', 'Permitted', json_encode(['maintenance-profile-staff-activity'])]);
    $account->execute([$blockedId, $mainId, '7', 1, 'Bo', 'Blocked', json_encode(['home'])]);
    $account->execute([$inactiveId, $mainId, '7', 0, 'Ina', 'Inactive', json_encode(['maintenance-profile-staff-activity'])]);
    $account->execute([$viewOffId, $mainId, '7', 1, 'Vic', 'ViewOff', json_encode(['maintenance-profile-staff-activity'])]);
    $pdo->prepare('UPDATE tblaccount SET laction_permissions = ? WHERE lid = ?')
        ->execute([json_encode(['pages' => ['Staff Activity' => ['can_view' => false]]]), $viewOffId]);
    $account->execute([$legacyId, $mainId, '7', 1, 'Lea', 'Legacy', json_encode(['maintenance'])]);

    $visit = $pdo->prepare('INSERT INTO tblpage_visit (main_id, user_id, module_id, page_label, kind, opened_at) VALUES (?, ?, ?, ?, ?, ?)');
    $visit->execute([$mainId, $activeId, 'sales-x', 'Sales X', 'open', "$date 09:02:00"]);
    $visit->execute([$mainId, $activeId, 'sales-y', 'Sales Y', 'open', "$date 14:22:00"]);
    $offset = (int) $pdo->query('SELECT TIME_TO_SEC(TIMEDIFF(NOW(), UTC_TIMESTAMP()))')->fetchColumn();
    $utc = static fn (string $local): string => date('Y-m-d H:i:s', strtotime($local) - $offset);
    $callStmt = $pdo->prepare('INSERT INTO tblcall_logs_v2 (lagent_id, ldevice_id, lphone_number, ldirection, lduration_seconds, lcall_timestamp) VALUES (?, "dev", ?, ?, ?, ?)');
    $callStmt->execute([$activeId, '0917', 'outbound', 60, $utc("$date 09:03:00")]);
    $callStmt->execute([$activeId, '0918', 'missed', 0, $utc("$date 09:04:00")]);
    $pdo->prepare('INSERT INTO tblstaff_request_log (main_id, user_id, at, route, page, record_ref, query_summary) VALUES (?, ?, ?, "/x/{id}", "Customers", "C-1", "")')
        ->execute([$mainId, $activeId, "$date 09:04:30"]);
    $pdo->prepare('INSERT INTO tblaudit_trail (lmain_id, luser_id, lpage, laction, ldatetime, lrefno, lreason) VALUES (?, ?, "Sales", "Create", ?, "R-1", "")')
        ->execute([$mainId, $activeId, "$date 09:05:00"]);

    $notifier = new StaffActivitySummaryNotifier($db);
    $result = $notifier->run($mainId, $date);
    $all = $rows();

    // recipients: owner (master) + Pia (page) + Lea (legacy Maintenance module grant).
    // Not Bo/Ben/Ana (no page), not Ina (inactive), not Vic (Staff Activity view action off).
    $recipientIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['luserid'], $all)));
    sort($recipientIds);
    $check('non_permitted_staff_not_recipient', $recipientIds === [$mainId, $permittedId, $legacyId] && $result['recipients'] === 3);

    $anaRows = array_values(array_filter($all, static fn (array $r): bool => (int) $r['luserid'] === $mainId && str_starts_with($r['ltitle'], 'Ana Active')));
    $check('sends_one_per_active_staff', count($anaRows) === 1
        && $anaRows[0]['ltitle'] === "Ana Active \u{2014} Mar 10"
        && str_starts_with($anaRows[0]['lmessage'], "9:02 AM\u{2013}2:22 PM \u{00B7} active ")
        && str_contains($anaRows[0]['lmessage'], "\u{00B7} 1 action \u{00B7} 1 call \u{00B7} 1 missed \u{00B7} 1 record viewed")
        && str_contains($anaRows[0]['lmessage'], 'longest idle 5h 17m (9:05 AM'));

    $none = array_values(array_filter($all, static fn (array $r): bool => (int) $r['luserid'] === $mainId && $r['ltitle'] === "No activity \u{2014} Mar 10"));
    $check('no_activity_is_one_combined_notification', count($none) === 1
        && str_contains($none[0]['lmessage'], 'Ben Idle') && str_contains($none[0]['lmessage'], 'Bo Blocked')
        && str_contains($none[0]['lmessage'], 'Pia Permitted') && !str_contains($none[0]['lmessage'], 'Ana Active')
        && !str_contains($none[0]['lmessage'], 'Ina'));
    $check('sent_counts_rows', $result['sent'] === count($all) && count($all) === 6);

    $again = $notifier->run($mainId, $date);
    $check('rerun_is_idempotent', count($rows()) === 6 && $again['sent'] === 0);

    // Plural copy and no missed part when there are no missed calls
    $pdo->exec("DELETE FROM tblnotifications WHERE luserid IN ($in) OR lmain_id = '$mainId'");
    $pdo->exec("DELETE FROM tblcall_logs_v2 WHERE lagent_id = $activeId AND ldirection = 'missed'");
    $callStmt->execute([$activeId, '0919', 'inbound', 30, $utc("$date 09:03:30")]);
    $pdo->prepare('INSERT INTO tblaudit_trail (lmain_id, luser_id, lpage, laction, ldatetime, lrefno, lreason) VALUES (?, ?, "Sales", "Update", ?, "R-2", "")')
        ->execute([$mainId, $activeId, "$date 09:05:00"]);
    $notifier->run($mainId, $date);
    $plural = array_values(array_filter($rows(), static fn (array $r): bool => (int) $r['luserid'] === $mainId && str_starts_with($r['ltitle'], 'Ana Active')));
    $check('plural_copy_without_missed', count($plural) === 1
        && str_contains($plural[0]['lmessage'], "\u{00B7} 2 actions \u{00B7} 2 calls \u{00B7} 1 record viewed")
        && !str_contains($plural[0]['lmessage'], 'missed'));
} finally {
    $cleanup();
}

echo "StaffActivitySummaryNotifierIntegrationTest: $passed passed\n";
