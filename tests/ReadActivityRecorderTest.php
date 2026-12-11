<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use App\Database;
use App\Http\Router;
use App\Security\TokenService;
use App\Support\ActivityAuditSafetyNet;
use App\Support\ReadActivityRecorder;

$config = app_config();
$db = new Database($config);
$pdo = $db->pdo();
$tokens = new TokenService($config->authSecret, $config->authTokenTtlSeconds);
$recorder = new ReadActivityRecorder($pdo, $tokens);
$userId = 999002;
$mainId = 1;
$passed = 0;

$check = static function (string $name, bool $ok) use (&$passed): void {
    if (!$ok) {
        fwrite(STDERR, "FAIL: $name\n");
        exit(1);
    }
    $passed++;
};

$rows = static function () use ($pdo, $userId): array {
    $stmt = $pdo->prepare('SELECT * FROM tblstaff_request_log WHERE user_id = ? ORDER BY id');
    $stmt->execute([$userId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
};

$cleanup = static function () use ($pdo, $userId): void {
    $pdo->prepare('DELETE FROM tblstaff_request_log WHERE user_id = ?')->execute([$userId]);
};

$signIn = static function () use ($userId, $mainId): void {
    unset($_SERVER['HTTP_AUTHORIZATION']);
    ActivityAuditSafetyNet::setActor(['sub' => $userId, 'main_userid' => $mainId]);
};

$signOut = static function (): void {
    unset($_SERVER['HTTP_AUTHORIZATION']);
    ActivityAuditSafetyNet::resetActor();
};

try {
    $cleanup();

    // authed_get_is_logged
    $signIn();
    $check('actor_getter', ActivityAuditSafetyNet::actor() === ['user_id' => $userId, 'main_id' => $mainId]);
    $recorder->record('GET', '/api/v1/customer-database/{contactId}', ['contactId' => 'C-77'], [
        'search' => 'acme',
        'date_from' => '2026-12-01',
        'date_to' => '2026-12-11',
    ]);
    $logged = $rows();
    $check('authed_get_is_logged', count($logged) === 1);
    $check('authed_get_page', ($logged[0]['page'] ?? '') === 'Customer Database');
    $check('authed_get_ref', ($logged[0]['record_ref'] ?? '') === 'C-77');
    $check('authed_get_route', ($logged[0]['route'] ?? '') === '/api/v1/customer-database/{contactId}');
    $check('authed_get_summary', ($logged[0]['query_summary'] ?? '') === "search: 'acme' · 2026-12-01–2026-12-11");
    $check('authed_get_main_id', (int) ($logged[0]['main_id'] ?? 0) === $mainId);

    // polling_routes_not_logged
    $cleanup();
    foreach ([
        '/api/v1/notifications',
        '/api/v1/notifications/unread-count',
        '/api/v1/internal-chat/conversations',
        '/api/v1/call-system/devices',
        '/api/v1/sms-gateway/devices',
        '/api/v1/staff-activity',
        '/api/v1/auth/me',
        '/api/v1/health',
        '/api/v1/server-maintenance/status',
        '/api/v1/promotions/stats/summary',
        '/api/v1/activity-logs',
        '/api/v1/daily-call-monitoring/excel',
    ] as $route) {
        $recorder->record('GET', $route, [], []);
    }
    $check('polling_routes_not_logged', count($rows()) === 0);
    $recorder->record('POST', '/api/v1/customer-database/{contactId}', ['contactId' => 'C-1'], []);
    $check('write_methods_not_logged', count($rows()) === 0);

    // repeat_within_60s_collapsed
    $recorder->record('GET', '/api/v1/invoices', [], ['q' => 'INV-1']);
    $recorder->record('GET', '/api/v1/invoices', [], ['q' => 'INV-1']);
    $check('repeat_within_60s_collapsed', count($rows()) === 1);
    $recorder->record('GET', '/api/v1/invoices', [], ['q' => 'INV-2']);
    $check('different_summary_is_logged', count($rows()) === 2);
    $pdo->prepare('UPDATE tblstaff_request_log SET at = DATE_SUB(NOW(), INTERVAL 2 MINUTE) WHERE user_id = ?')->execute([$userId]);
    $recorder->record('GET', '/api/v1/invoices', [], ['q' => 'INV-1']);
    $check('repeat_after_60s_is_logged', count($rows()) === 3);

    // page fallback and ASCII-safe values
    $cleanup();
    $recorder->record('GET', '/api/v1/brand-new-things/{id}', ['id' => "R\u{00e9}f-1"], ['search' => "Caf\u{00e9}\nX" . str_repeat('y', 400)]);
    $logged = $rows();
    $check('page_falls_back_to_title_case', ($logged[0]['page'] ?? '') === 'Brand New Things');
    $check('ref_keeps_utf8', ($logged[0]['record_ref'] ?? '') === "R\u{00e9}f-1");
    $summary = (string) ($logged[0]['query_summary'] ?? '');
    $check('summary_keeps_utf8_and_is_capped', str_starts_with($summary, "search: 'Caf\u{00e9} X") && strlen($summary) <= 255 && preg_match('//u', $summary) === 1);

    // multibyte text cut at the cap is never split; invalid UTF-8 falls back to ASCII
    $cleanup();
    $recorder->record('GET', '/api/v1/brand-new-things', [], ['search' => str_repeat("\u{00f1}", 200)]);
    $recorder->record('GET', '/api/v1/brand-new-things', [], ['search' => "Pe\u{00f1}aflor"]);
    $recorder->record('GET', '/api/v1/brand-new-things', [], ['search' => "Bad\xC3(x"]);
    $logged = $rows();
    $cut = (string) ($logged[0]['query_summary'] ?? '');
    $check('cut_never_splits_multibyte', preg_match('//u', $cut) === 1 && str_starts_with($cut, "search: '\u{00f1}") && strlen($cut) <= 160);
    $check('penaflor_kept', ($logged[1]['query_summary'] ?? '') === "search: 'Pe\u{00f1}aflor'");
    $check('invalid_utf8_stripped', ($logged[2]['query_summary'] ?? '') === "search: 'Bad(x'");

    // no_token_not_logged
    $cleanup();
    $signOut();
    $recorder->record('GET', '/api/v1/invoices', [], []);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer not-a-real.token';
    $recorder->record('GET', '/api/v1/invoices', [], []);
    $check('no_token_not_logged', count($rows()) === 0);

    // Unwrapped GET routes: a valid bearer token identifies the user.
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens->issue(['sub' => $userId, 'main_userid' => $mainId]);
    $recorder->record('GET', '/api/v1/products', [], []);
    $logged = $rows();
    $check('valid_token_without_wrapper_is_logged', count($logged) === 1 && ($logged[0]['page'] ?? '') === 'Product Database');
    $signOut();

    // recorder_exception_does_not_break_response
    $brokenPdo = new class extends PDO {
        public function __construct()
        {
        }

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            throw new RuntimeException('database down');
        }
    };
    $router = new Router();
    $router->setReadRecorder(new ReadActivityRecorder($brokenPdo, $tokens));
    $router->get('/api/v1/invoices', static function () use ($userId, $mainId): array {
        ActivityAuditSafetyNet::setActor(['sub' => $userId, 'main_userid' => $mainId]);
        return ['rows' => [1, 2]];
    });
    ob_start();
    $router->dispatch('GET', '/api/v1/invoices');
    $output = (string) ob_get_clean();
    $decoded = json_decode($output, true);
    $check('recorder_exception_does_not_break_response',
        is_array($decoded) && ($decoded['ok'] ?? false) === true && ($decoded['data'] ?? null) === ['rows' => [1, 2]]);

    // purge
    $signIn();
    $recorder->record('GET', '/api/v1/invoices', [], []);
    $pdo->prepare('UPDATE tblstaff_request_log SET at = DATE_SUB(NOW(), INTERVAL 13 MONTH) WHERE user_id = ?')->execute([$userId]);
    $check('purge_removes_old_rows', $recorder->purgeOlderThanMonths(12) >= 1 && count($rows()) === 0);
} finally {
    $cleanup();
    $signOut();
}

echo "ReadActivityRecorderTest: $passed passed\n";
