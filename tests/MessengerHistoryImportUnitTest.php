<?php

declare(strict_types=1);

// "Import past conversations" against a mocked Facebook API (no network).
foreach (['Support/Env', 'Config', 'Database', 'Support/Exceptions/HttpException', 'Support/AuditTrailWriter', 'Services/FacebookConnectionStore',
    'Services/MessengerGraphClient', 'Services/MessengerEventIngestor', 'Services/MessengerHistoryImporter',
    'Repositories/MessengerInboxRepository', 'Controllers/MessengerInboxController'] as $file) {
    require __DIR__ . "/../src/{$file}.php";
}

use App\Config;
use App\Controllers\MessengerInboxController;
use App\Database;
use App\Repositories\MessengerInboxRepository;
use App\Services\FacebookConnectionStore;
use App\Services\MessengerEventIngestor;
use App\Services\MessengerGraphClient;
use App\Services\MessengerHistoryImporter;

const PAGE_ID = '442668965588770';
const TOKEN = 'EAAtokenSECRET';

$passed = 0;
$failed = 0;
$run = static function (string $name, callable $test) use (&$passed, &$failed): void {
    try {
        $test();
        $passed++;
        echo "  PASS {$name}\n";
    } catch (Throwable $error) {
        $failed++;
        echo "  FAIL {$name}: {$error->getMessage()} (line {$error->getLine()})\n";
    }
};
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$message = static fn (string $id, string $from, string $text, int $time, array $extra = []): array =>
    ['id' => $id, 'created_time' => gmdate('Y-m-d\TH:i:sO', $time), 'from' => ['id' => $from, 'name' => 'x'], 'message' => $text] + $extra;
$conversation = static fn (string $psid, ?string $name, int $updated, array $messages): array => [
    'id' => 't_' . $psid,
    'updated_time' => gmdate('Y-m-d\TH:i:sO', $updated),
    'participants' => ['data' => [array_filter(['id' => $psid, 'name' => $name]), ['id' => PAGE_ID, 'name' => 'Our Page']]],
    'messages' => ['data' => $messages],
];
/** Facebook answers page by page; the next-page link carries the token, as the real one does. */
$pages = static fn (array $pages): Closure => static function (string $method, string $url) use ($pages): array {
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $index = (int) substr((string) ($query['after'] ?? 'c0'), 1);
    $paging = ['cursors' => ['after' => 'c' . ($index + 1)]];
    if (isset($pages[$index + 1])) {
        $paging['next'] = 'https://graph.facebook.com/next?access_token=' . TOKEN;
    }
    return ['status' => 200, 'body' => json_encode(['data' => $pages[$index] ?? [], 'paging' => $paging])];
};
$fail = static fn (int $status, int $code): Closure => static fn (): array => [
    'status' => $status,
    'body' => json_encode(['error' => ['code' => $code, 'message' => 'Raw text with ' . TOKEN]]),
];

$make = static function (Closure $http): object {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE messenger_conversations (id INTEGER PRIMARY KEY AUTOINCREMENT, page_id TEXT NOT NULL, psid TEXT NOT NULL,
        customer_name TEXT NULL, profile_pic TEXT NULL, profile_checked_at TEXT NULL, last_message_text TEXT NULL, last_message_at TEXT NULL,
        last_customer_message_at TEXT NULL, unread_count INTEGER NOT NULL DEFAULT 0, customer_id TEXT NULL, created_at TEXT NOT NULL, UNIQUE(page_id, psid))');
    $pdo->exec('CREATE TABLE messenger_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, conversation_id INTEGER NOT NULL, mid TEXT NOT NULL UNIQUE,
        direction TEXT NOT NULL, message_text TEXT NULL, attachments TEXT NULL, sent_at TEXT NOT NULL, sent_by_user_id INTEGER NULL,
        sent_by_name TEXT NULL, created_at TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE messenger_imports (id INTEGER PRIMARY KEY AUTOINCREMENT, status TEXT, next_cursor TEXT, batch_size INTEGER,
        conversations_checked INTEGER DEFAULT 0, people_added INTEGER DEFAULT 0, messages_added INTEGER DEFAULT 0, conversations_skipped INTEGER DEFAULT 0,
        last_error TEXT, started_by INTEGER, started_at TEXT, updated_at TEXT)');
    $pdo->exec('CREATE TABLE tblpatient (lsessionid TEXT, lmain_id INTEGER, lcompany TEXT, lfname TEXT, llname TEXT, ldeleted INTEGER)');

    $db = new Database(new Config('test', false, '*', 'x', 60, '127.0.0.1', 3306, 'x', 'x', 'x'));
    (new ReflectionClass($db))->getProperty('pdo')->setValue($db, $pdo);
    $store = new FacebookConnectionStore(sys_get_temp_dir() . '/fb-import-' . bin2hex(random_bytes(4)) . '/facebook-connection.json');
    $store->save(['page_id' => PAGE_ID, 'app_secret' => 'secret123', 'page_access_token' => TOKEN, 'verify_token' => 'v']);

    $test = new stdClass();
    $test->pdo = $pdo;
    $test->http = $http;
    $test->calls = [];
    $graph = new MessengerGraphClient($store, static function (string $method, string $url, ?string $body, int $timeout) use ($test): array {
        $test->calls[] = ['method' => $method, 'url' => $url, 'body' => $body];
        return ($test->http)($method, $url);
    });
    $repository = new MessengerInboxRepository($db);
    $test->repository = $repository;
    $test->ingestor = new MessengerEventIngestor($repository);
    $test->inbox = new MessengerInboxController($repository, $graph);
    $test->importer = new MessengerHistoryImporter($repository, $graph);
    $test->all = static function () use ($test): array {
        do {
            $state = $test->importer->step(1, 7);
        } while ($state['status'] === 'running');
        return $state;
    };
    $test->rows = static fn (string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    return $test;
};
$webhook = static fn (string $psid, string $mid, string $text, int $timeMs): array => ['object' => 'page', 'entry' => [['id' => PAGE_ID, 'time' => 1, 'messaging' => [[
    'sender' => ['id' => $psid], 'recipient' => ['id' => PAGE_ID], 'timestamp' => $timeMs, 'message' => ['mid' => $mid, 'text' => $text],
]]]]];

$old = time() - 90 * 86400;
$threePages = [
    [$conversation('101', 'Ana Cruz', $old + 60, [$message('m2', PAGE_ID, 'Opo, meron', $old + 60), $message('m1', '101', 'Meron pa po ba?', $old)])],
    [$conversation('102', 'Ben Santos', $old - 500, [$message('m3', '102', 'Hello', $old - 500)])],
    [$conversation('103', 'Carla Reyes', $old - 900, [$message('m4', '103', 'Magkano', $old - 900)])],
];

echo "MessengerHistoryImportUnitTest\n";

$run('imports every page with original dates and senders, already read, reply closed', static function () use ($make, $pages, $threePages, $assert, $old): void {
    $t = $make($pages($threePages));
    $state = ($t->all)();
    $assert($state['status'] === 'done' && $state['conversations_checked'] === 3 && $state['people_added'] === 3 && $state['messages_added'] === 4, 'counts ' . json_encode($state));
    $list = $t->inbox->conversations([], [], [])['conversations'];
    $assert(array_column($list, 'customer_name') === ['Ana Cruz', 'Ben Santos', 'Carla Reyes'], 'newest first');
    $assert(array_sum(array_column($list, 'unread_count')) === 0, 'nothing unread');
    $assert(strtotime($list[0]['reply_window_ends_at']) === $old + 86400, 'reply window follows the real message time');
    $thread = $t->inbox->messages(['conversationId' => $list[0]['id']], [], [])['messages'];
    $assert(array_column($thread, 'direction') === ['in', 'out'], 'directions');
    $assert(strtotime($thread[0]['sent_at']) === $old, 'original date');
    $assert($list[0]['last_message_text'] === 'Opo, meron', 'preview');
});

$run('reads only: every call to Facebook is a GET without a body', static function () use ($make, $pages, $threePages, $assert): void {
    $t = $make($pages($threePages));
    ($t->all)();
    $assert(count($t->calls) === 3, 'one call per page');
    foreach ($t->calls as $call) {
        $assert($call['method'] === 'GET' && $call['body'] === null, 'GET only');
    }
});

$run('the token never reaches the database or the browser', static function () use ($make, $pages, $threePages, $fail, $assert): void {
    foreach ([$pages($threePages), $fail(400, 190), $fail(500, 999)] as $http) {
        $t = $make($http);
        $state = $t->importer->step(1, 7);
        $assert(!str_contains(json_encode([$state, ($t->rows)('SELECT * FROM messenger_imports'), ($t->rows)('SELECT * FROM messenger_messages')]), TOKEN), 'token absent');
    }
});

$run('a second run adds nothing', static function () use ($make, $pages, $threePages, $assert): void {
    $t = $make($pages($threePages));
    ($t->all)();
    $before = ($t->rows)('SELECT * FROM messenger_conversations');
    $state = ($t->all)();
    $assert($state['conversations_checked'] === 3 && $state['people_added'] === 0 && $state['messages_added'] === 0, 'no additions');
    $assert($before === ($t->rows)('SELECT * FROM messenger_conversations'), 'conversations unchanged');
    $assert(count(($t->rows)('SELECT id FROM messenger_messages')) === 4, 'four messages');
});

$run('an interrupted run continues at the saved page', static function () use ($make, $pages, $threePages, $fail, $assert): void {
    $t = $make($pages($threePages));
    $t->importer->step(1, 7);
    $t->http = $fail(400, 613);
    $state = $t->importer->step(1, 7);
    $assert($state['status'] === 'stopped' && str_contains($state['error'], 'slow down'), 'stopped with a plain message');
    $t->http = $pages($threePages);
    $t->calls = [];
    $state = ($t->all)();
    $assert(count($t->calls) === 2 && str_contains($t->calls[0]['url'], 'after=c1'), 'continues at page two');
    $assert($state['status'] === 'done' && $state['people_added'] === 3 && $state['error'] === null, 'finishes');
    $assert(count(($t->rows)('SELECT id FROM messenger_imports')) === 1, 'same import');
});

$run('expired token, missing permission and rate limits stop with a plain message', static function () use ($make, $fail, $assert): void {
    foreach ([[400, 190, 'expired'], [403, 10, 'not allowed'], [403, 200, 'not allowed'], [400, 80006, 'slow down'], [429, 0, 'slow down'], [500, 999, 'error 999']] as [$status, $code, $text]) {
        $state = $make($fail($status, $code))->importer->step(1, 7);
        $assert($state['status'] === 'stopped' && str_contains($state['error'], $text), "{$code}: " . $state['error']);
    }
});

$run('an expired saved position starts over without duplicates', static function () use ($make, $pages, $threePages, $fail, $assert): void {
    $t = $make($pages($threePages));
    $t->importer->step(1, 7);
    $t->http = $fail(400, 100);
    $assert($t->importer->step(1, 7)['status'] === 'running', 'keeps going');
    $t->http = $pages($threePages);
    $state = ($t->all)();
    $assert($state['conversations_checked'] === 3 && $state['messages_added'] === 4, 'complete ' . json_encode($state));
});

$run('a batch Facebook calls too heavy is retried smaller', static function () use ($make, $pages, $threePages, $fail, $assert): void {
    $t = $make($fail(500, 1));
    $assert($t->importer->step(1, 7)['status'] === 'running', 'retries');
    $t->http = $pages($threePages);
    $t->importer->step(1, 7);
    $assert(str_contains($t->calls[0]['url'], 'limit=10&') && str_contains($t->calls[1]['url'], 'limit=3&'), 'smaller batch');
});

$run('messages the webhook already stored are not repeated, even under another id', static function () use ($make, $pages, $conversation, $message, $webhook, $assert, $old): void {
    $t = $make(static fn (): array => ['status' => 400, 'body' => '{}']);
    $t->ingestor->ingest($webhook('101', 'same', 'First', $old * 1000));
    $t->ingestor->ingest($webhook('101', 'webhook-id', 'Second', ($old + 10) * 1000 + 700));
    $t->http = $pages([[$conversation('101', 'Ana Cruz', $old + 20, [
        $message('m5', '101', 'ok', $old + 20), $message('m4', '101', 'ok', $old + 20),
        $message('import-id', '101', 'Second', $old + 11), $message('same', '101', 'First', $old),
    ])]]);
    $state = ($t->all)();
    $assert($state['people_added'] === 0 && $state['messages_added'] === 2, 'only the two real "ok" messages: ' . json_encode($state));
    $assert((int) ($t->rows)('SELECT unread_count FROM messenger_conversations')[0]['unread_count'] === 2, 'unread count kept');
});

$run('newer messages, names and customer links are kept; live messages stay with the webhook', static function () use ($make, $pages, $conversation, $message, $webhook, $assert, $old): void {
    $t = $make(static fn (): array => ['status' => 400, 'body' => '{}']);
    $now = time();
    $t->ingestor->ingest($webhook('101', 'new', 'Newest', ($now - 3600) * 1000));
    $t->pdo->exec("UPDATE messenger_conversations SET customer_name = 'Kept Name', customer_id = 'C1'");
    $t->pdo->exec("INSERT INTO tblpatient VALUES ('C1', 1, 'Ana Motors', '', '', 0)");
    $t->http = $pages([[$conversation('101', 'Other Name', $now, [$message('live', '101', 'Just now', $now), $message('m1', '101', 'Old one', $old)])]]);
    $state = ($t->all)();
    $row = $t->inbox->conversations([], [], [])['conversations'][0];
    $assert($state['messages_added'] === 1, 'live message left to the webhook');
    $assert($row['customer_name'] === 'Kept Name' && $row['linked_customer_name'] === 'Ana Motors', 'name and link');
    $assert($row['last_message_text'] === 'Newest' && $row['unread_count'] === 1, 'newest message and unread');
    $t->ingestor->ingest($webhook('101', 'live', 'Just now', $now * 1000));
    $assert($t->inbox->conversations([], [], [])['conversations'][0]['unread_count'] === 2, 'webhook still marks it unread');
});

$run('deleted, nameless and message-less people do not stop the import', static function () use ($make, $pages, $conversation, $message, $assert, $old): void {
    $gone = ['id' => 't_x', 'updated_time' => gmdate('c', $old), 'participants' => ['data' => [['id' => PAGE_ID]]]];
    $t = $make($pages([[$gone, $conversation('104', null, $old, [$message('m1', '104', 'Hi', $old)]), $conversation('105', 'No Details', $old, [])]]));
    $state = ($t->all)();
    $assert($state['status'] === 'done' && $state['conversations_skipped'] === 1 && $state['people_added'] === 2, json_encode($state));
    $t->http = static fn (): array => ['status' => 400, 'body' => '{}'];
    $names = array_column($t->inbox->conversations([], [], [])['conversations'], 'customer_name');
    sort($names);
    $assert($names === [null, 'No Details'], 'both listed');
});

$run('attachments keep their link or a placeholder; nothing is downloaded', static function () use ($make, $pages, $conversation, $message, $assert, $old): void {
    $files = static fn (array $items): array => ['attachments' => ['data' => $items]];
    $t = $make($pages([[$conversation('101', 'Ana', $old, [
        $message('m5', '101', '', $old + 5),
        $message('m4', '101', '', $old + 4, $files([['id' => '1', 'generic_template' => ['title' => 'x']]])),
        $message('m3', '101', '', $old + 3, $files([['id' => '1', 'mime_type' => 'audio/mp4', 'file_url' => 'https://cdn.example/a']])),
        $message('m2', '101', '', $old + 2, $files([['id' => '1', 'video_data' => ['url' => 'javascript:alert(1)']]])),
        $message('m1', '101', 'See photo', $old + 1, $files([['id' => '1', 'image_data' => ['url' => 'https://cdn.example/p.jpg']]])),
    ])]]));
    ($t->all)();
    $messages = $t->inbox->messages(['conversationId' => 1], [], [])['messages'];
    $attachments = array_map(static fn (array $m): array => $m['attachments'][0], $messages);
    $assert($attachments == [
        ['type' => 'image', 'url' => 'https://cdn.example/p.jpg'], ['type' => 'video', 'url' => null], ['type' => 'audio', 'url' => 'https://cdn.example/a'],
        ['type' => 'unsupported', 'url' => null], ['type' => 'unsupported', 'url' => null],
    ], json_encode($attachments));
    $assert(count($t->calls) === 1, 'one call only');
});

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
