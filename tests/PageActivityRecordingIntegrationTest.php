<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Database;
use App\Repositories\PageActivityRepository;

$db = new Database(app_config());
$pdo = $db->pdo();
$repo = new PageActivityRepository($db);
$userId = 999001;
$passed = 0;

$check = static function (string $name, bool $ok) use (&$passed): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL: $name\n");
        exit(1);
    }
    $passed++;
};

$cleanup = static function () use ($pdo, $userId): void {
    $pdo->prepare('DELETE FROM tblpage_visit WHERE user_id = ?')->execute([$userId]);
    $pdo->prepare('DELETE FROM tblstaff_active_slot WHERE user_id = ?')->execute([$userId]);
};

try {
    $cleanup();
    $check('first_visit_saves', $repo->recordVisit(1, $userId, 'sales-x', 'X') === true);
    $check('repeat_within_5_min_skips', $repo->recordVisit(1, $userId, 'sales-x', 'X') === false);
    $check('other_module_saves', $repo->recordVisit(1, $userId, 'sales-y', 'Y') === true);
    $check('print_is_saved_even_after_open', $repo->recordVisit(1, $userId, 'sales-x', 'X', 'print') === true);
    $check('print_repeats_too', $repo->recordVisit(1, $userId, 'sales-x', 'X', 'print') === true);

    $repo->recordActiveSlot(1, $userId, 'sales-x');
    $repo->recordActiveSlot(1, $userId, 'sales-x');
    $count = $pdo->prepare('SELECT COUNT(*) FROM tblstaff_active_slot WHERE user_id = ?');
    $count->execute([$userId]);
    $check('heartbeat_from_two_tabs_counts_once', (int) $count->fetchColumn() === 1);

    $pdo->prepare('UPDATE tblpage_visit SET opened_at = DATE_SUB(NOW(), INTERVAL 13 MONTH) WHERE user_id = ?')->execute([$userId]);
    $check('purge_removes_old_rows', $repo->purgeOlderThanMonths(12) >= 4);

    $src = (string) file_get_contents(__DIR__ . '/../src/Support/ActivityAuditSafetyNet.php');
    $check('skipped_routes_contains_page_visits',
        str_contains($src, "'POST /api/v1/page-visits'") && str_contains($src, "'POST /api/v1/page-visits/heartbeat'"));
} finally {
    $cleanup();
}

echo "PageActivityRecordingIntegrationTest: $passed passed\n";
