<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Controllers\NotificationFavoritesController;
use App\Controllers\NotificationsController;
use App\Database;
use App\Repositories\NotificationFavoritesRepository;
use App\Repositories\NotificationsRepository;
use App\Support\Exceptions\HttpException;

$db = new Database(app_config());
$pdo = $db->pdo();
$controller = new NotificationsController(new NotificationsRepository($db));
$favorites = new NotificationFavoritesController(new NotificationFavoritesRepository($db));
$userId = '999300';
$mainId = 999301;
$passed = 0;

$check = static function (string $name, bool $ok) use (&$passed): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL: $name\n");
        exit(1);
    }
    $passed++;
};
$statusOf = static function (callable $fn): int {
    try {
        $fn();
    } catch (HttpException $e) {
        return $e->statusCode();
    }
    return 200;
};
$cleanup = static function () use ($pdo, $db, $userId, $mainId): void {
    $pdo->prepare('DELETE FROM tblnotifications WHERE luserid = ?')->execute([$userId]);
    (new NotificationFavoritesRepository($db))->get(0, 0); // creates the table like production does
    $pdo->prepare('DELETE FROM tblnotification_favorite WHERE main_id = ?')->execute([$mainId]);
};
$titles = static fn (array $result): array => array_column($result['data'], 'title');

try {
    $cleanup();
    $insert = $pdo->prepare(
        "INSERT INTO tblnotifications (luserid, ltitle, lmessage, ldatetime, lstatus, lmain_id, linv_session, ltype, lrefno)
         VALUES (?, ?, ?, ?, ?, ?, ?, 'notification', ?)"
    );
    $today = date('Y-m-d');
    $old = date('Y-m-d', strtotime('-30 days'));
    $meta = static fn (string $entity, string $actor): string => json_encode(['e' => $entity, 'ai' => $actor, 'c' => 'notification']);
    $insert->execute([$userId, 'NS Collection one', 'JENNY MAE create collection entry', "$today 09:00:00", 1, $mainId, $meta('daily_collection', '71'), 'ns-1']);
    $insert->execute([$userId, 'NS Sales order', 'Ben Reyes approved SO-55_100%', "$today 10:00:00", 0, $mainId, $meta('sales_order', '72'), 'ns-2']);
    $insert->execute([$userId, 'NS Staff summary', 'Jenny Mae was active 6h today', "$today 20:00:00", 1, $mainId, $meta('staff_activity', 'system'), 'ns-3']);
    $insert->execute([$userId, 'NS Old collection', 'JENNY MAE create collection entry Peñaflor', "$old 08:00:00", 1, $mainId, $meta('daily_collection', '71'), 'ns-4']);

    $list = static fn (array $query): array => $controller->list([], $query + ['user_id' => $userId, 'limit' => '50']);

    $check('default_window_hides_old', !in_array('NS Old collection', $titles($list([])), true));
    $check('text_matches_message_case_insensitive', $titles($list(['q' => 'approved so-55'])) === ['NS Sales order']);
    $check('like_wildcards_escaped', $titles($list(['q' => '55_100%'])) === ['NS Sales order'] && $titles($list(['q' => '5%1'])) === []);
    $staff = $titles($list(['actor_id' => '71', 'actor_name' => 'Jenny Mae']));
    sort($staff);
    $check('staff_matches_actor_or_name_in_message', $staff === ['NS Collection one', 'NS Staff summary']);
    $check('staff_and_type_combine', $titles($list(['actor_id' => '71', 'actor_name' => 'Jenny Mae', 'job_type' => 'daily_collection'])) === ['NS Collection one']);
    $check('date_reaches_past_window', $titles($list(['date_from' => $old, 'date_to' => $old])) === ['NS Old collection']);
    $check('utf8_text_on_latin1_column', $titles($list(['q' => 'Peñaflor', 'date_from' => $old])) === ['NS Old collection']);
    $insert->execute([$userId, 'NS Inquiry converted', 'Sales Inquiry INQ26-20417 has been converted', "$old 11:00:00", 0, $mainId, $meta('sales_order', '72'), 'ns-5']);
    $check('reference_without_year_finds_year_form', $titles($list(['q' => 'inq20'])) === ['NS Inquiry converted']);
    $check('reference_with_dash_finds_year_form', $titles($list(['q' => 'INQ-204'])) === ['NS Inquiry converted']);
    $check('reference_without_dash_matches', $titles($list(['q' => 'inq2620417'])) === ['NS Inquiry converted']);
    $check('reference_without_year_matches', $titles($list(['q' => 'INQ20417'])) === ['NS Inquiry converted']);
    $check('full_reference_still_matches', $titles($list(['q' => 'inq26-20417'])) === ['NS Inquiry converted']);
    $check('text_searches_past_window', $titles($list(['q' => 'converted'])) === ['NS Inquiry converted']);
    $check('words_match_in_any_order', $titles($list(['q' => 'entry jenny'])) === ['NS Collection one', 'NS Old collection'] || $titles($list(['q' => 'entry jenny'])) === ['NS Old collection', 'NS Collection one']);
    $check('every_word_must_match', $titles($list(['q' => 'jenny approved'])) === []);
    $pdo->prepare('DELETE FROM tblnotifications WHERE luserid = ? AND lrefno = ?')->execute([$userId, 'ns-5']);
    $check('swapped_dates_still_work', count($list(['date_from' => $today, 'date_to' => $old])['data']) === 4);
    $check('bad_date_422', $statusOf(fn () => $list(['date_from' => '2026-02-31'])) === 422);

    $counts = $controller->filterCounts([], [], ['user_id' => $userId, 'filters' => [
        ['job_type' => 'daily_collection'],
        ['actor_name' => 'Jenny Mae'],
        ['q' => 'approved'],
        ['job_type' => 'daily_collection', 'date_from' => $old, 'date_to' => $old],
    ]])['data'];
    $check('filter_counts_unread_only', $counts === [1, 2, 0, 1]);
    $check('filter_counts_max_5', $statusOf(fn () => $controller->filterCounts([], [], ['user_id' => $userId, 'filters' => array_fill(0, 6, [])])) === 422);

    $controller->markAllAsRead([], [], ['user_id' => $userId, 'actor_name' => 'Jenny Mae', 'date_from' => $today]);
    $unread = $pdo->query("SELECT lrefno FROM tblnotifications WHERE luserid = '$userId' AND lstatus = 1 ORDER BY lrefno")->fetchAll(PDO::FETCH_COLUMN);
    $check('mark_all_respects_search', $unread === ['ns-4']);

    // Favourites
    $claims = ['__auth_claims' => ['sub' => 999302, 'main_userid' => $mainId]];
    $check('favorites_start_empty', $favorites->index([], [], $claims)['data'] === []);
    $saved = $favorites->update([], [], $claims + ['favorites' => [
        ['id' => 'a', 'name' => '  Jenny Mae + Daily Collection Entry ', 'filter' => ['types' => ['daily_collection', 'BAD TYPE'], 'staff' => [['id' => '71', 'name' => 'Jenny Mae']], 'text' => '', 'date' => ['preset' => 'today']]],
        ['id' => 'b', 'name' => 'Peñaflor', 'filter' => ['text' => 'Peñaflor', 'date' => ['from' => $today, 'to' => $old]]],
    ]])['data'];
    $check('favorites_normalized', $saved[0]['name'] === 'Jenny Mae + Daily Collection Entry' && $saved[0]['filter']['types'] === ['daily_collection'] && $saved[1]['filter']['date'] === ['from' => $old, 'to' => $today]);
    $check('favorites_round_trip_utf8', $favorites->index([], [], $claims)['data'] === $saved);
    $six = array_map(static fn (int $i): array => ['id' => "f$i", 'name' => "F$i", 'filter' => ['text' => "t$i"]], range(1, 6));
    $check('favorites_max_5', $statusOf(fn () => $favorites->update([], [], $claims + ['favorites' => $six])) === 422);
    $check('favorite_needs_a_filter', $statusOf(fn () => $favorites->update([], [], $claims + ['favorites' => [['id' => 'x', 'name' => 'Empty', 'filter' => []]]])) === 422);
    $check('favorite_bad_preset', $statusOf(fn () => $favorites->update([], [], $claims + ['favorites' => [['id' => 'x', 'name' => 'X', 'filter' => ['date' => ['preset' => 'forever']]]]])) === 422);
    $check('favorites_scoped_per_user', $favorites->index([], [], ['__auth_claims' => ['sub' => 999303, 'main_userid' => $mainId]])['data'] === []);
    $people = $favorites->people([], [], ['__auth_claims' => ['sub' => 1, 'main_userid' => 1]])['data'];
    $names = array_column($people, 'name');
    $check('people_lists_company_accounts_sorted', $people !== [] && $names === (static function (array $n): array { usort($n, 'strcasecmp'); return $n; })($names) && isset($people[0]['id']));
    $check('people_other_company_empty', $favorites->people([], [], $claims)['data'] === []);
    $check('favorites_need_session', $statusOf(fn () => $favorites->index([], [], [])) === 401);
} finally {
    $cleanup();
}

echo "NotificationSearchIntegrationTest: $passed passed\n";
