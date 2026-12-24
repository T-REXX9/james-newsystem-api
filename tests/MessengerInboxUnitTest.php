<?php

declare(strict_types=1);

require __DIR__ . '/../src/Support/Env.php';
require __DIR__ . '/../src/Config.php';
require __DIR__ . '/../src/Database.php';
require __DIR__ . '/../src/Support/Exceptions/HttpException.php';
require __DIR__ . '/../src/Services/FacebookConnectionStore.php';
require __DIR__ . '/../src/Services/MessengerGraphClient.php';
require __DIR__ . '/../src/Services/MessengerEventIngestor.php';
require __DIR__ . '/../src/Support/AuditTrailWriter.php';
require __DIR__ . '/../src/Repositories/MessengerInboxRepository.php';
require __DIR__ . '/../src/Controllers/MessengerInboxController.php';

use App\Config;
use App\Controllers\MessengerInboxController;
use App\Database;
use App\Repositories\MessengerInboxRepository;
use App\Services\FacebookConnectionStore;
use App\Services\MessengerEventIngestor;
use App\Services\MessengerGraphClient;
use App\Support\Exceptions\HttpException;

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

const PAGE_ID = '442668965588770';
const PSID = '8293000000000001';

/** @return array{0: MessengerInboxRepository, 1: MessengerEventIngestor, 2: MessengerInboxController, 3: ArrayObject} */
$make = static function (?Closure $http = null): array {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE messenger_conversations (id INTEGER PRIMARY KEY AUTOINCREMENT, page_id TEXT NOT NULL, psid TEXT NOT NULL,
        customer_name TEXT NULL, profile_pic TEXT NULL, profile_checked_at TEXT NULL, last_message_text TEXT NULL, last_message_at TEXT NULL,
        last_customer_message_at TEXT NULL, unread_count INTEGER NOT NULL DEFAULT 0, customer_id TEXT NULL, created_at TEXT NOT NULL, UNIQUE(page_id, psid))');
    $pdo->exec('CREATE TABLE messenger_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, conversation_id INTEGER NOT NULL, mid TEXT NOT NULL UNIQUE,
        direction TEXT NOT NULL, message_text TEXT NULL, attachments TEXT NULL, sent_at TEXT NOT NULL, sent_by_user_id INTEGER NULL,
        sent_by_name TEXT NULL, created_at TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE tblpatient (lsessionid TEXT, lmain_id INTEGER, lcompany TEXT, lfname TEXT, llname TEXT, ldeleted INTEGER)');
    $pdo->exec('CREATE TABLE tblaccount (lid INTEGER PRIMARY KEY, lfname TEXT, llname TEXT)');
    $pdo->exec("INSERT INTO tblaccount (lid, lfname, llname) VALUES (7, 'Ana', 'Cruz')");

    $db = new Database(new Config('test', false, '*', 'x', 60, '127.0.0.1', 3306, 'x', 'x', 'x'));
    (new ReflectionClass($db))->getProperty('pdo')->setValue($db, $pdo);

    $dir = sys_get_temp_dir() . '/fb-inbox-' . bin2hex(random_bytes(4));
    $store = new FacebookConnectionStore($dir . '/facebook-connection.json');
    $store->save(['page_id' => PAGE_ID, 'app_secret' => 'secret123', 'page_access_token' => 'EAAtoken', 'verify_token' => 'v']);

    $calls = new ArrayObject();
    $http ??= static fn (): array => ['status' => 200, 'body' => '{"recipient_id":"' . PSID . '","message_id":"m_sent_1"}'];
    $recording = static function (string $method, string $url, ?string $body, int $timeout) use ($calls, $http): array {
        $calls[] = ['method' => $method, 'url' => $url, 'body' => $body];
        return $http($method, $url, $body, $timeout);
    };

    $repository = new MessengerInboxRepository($db);
    return [
        $repository,
        new MessengerEventIngestor($repository),
        new MessengerInboxController($repository, new MessengerGraphClient($store, $recording)),
        $calls,
    ];
};

$event = static function (array $messaging): array {
    return ['object' => 'page', 'entry' => [['id' => PAGE_ID, 'time' => 1, 'messaging' => [$messaging]]]];
};
$customerMessage = static function (string $mid, string $text, int $secondsAgo = 60) use ($event): array {
    return $event([
        'sender' => ['id' => PSID],
        'recipient' => ['id' => PAGE_ID],
        'timestamp' => (time() - $secondsAgo) * 1000,
        'message' => ['mid' => $mid, 'text' => $text],
    ]);
};
$claims = ['__auth_claims' => ['sub' => 7, 'main_userid' => 1, 'user_type' => '2']];

echo "MessengerInboxUnitTest\n";

$run('customer message creates a conversation with an unread message', static function () use ($make, $customerMessage, $assert): void {
    [, $ingestor, $controller] = $make(static fn (): array => ['status' => 400, 'body' => '{}']);
    $assert($ingestor->ingest($customerMessage('m_1', 'Hi ñ, magkano po?')) === 1, 'one message stored');
    $list = $controller->conversations([], [], [])['conversations'];
    $assert(count($list) === 1, 'one conversation');
    $assert($list[0]['unread_count'] === 1, 'unread is 1');
    $assert($list[0]['last_message_text'] === 'Hi ñ, magkano po?', 'preview keeps unicode');
    $assert(str_ends_with((string) $list[0]['last_message_at'], 'Z'), 'times are UTC ISO');
});

$run('webhook retry with the same mid is stored once', static function () use ($make, $customerMessage, $assert): void {
    [, $ingestor, $controller] = $make();
    $ingestor->ingest($customerMessage('m_1', 'Hello'));
    $assert($ingestor->ingest($customerMessage('m_1', 'Hello')) === 0, 'duplicate ignored');
    $conversation = $controller->conversations([], [], [])['conversations'][0];
    $messages = $controller->messages(['conversationId' => $conversation['id']], [], [])['messages'];
    $assert(count($messages) === 1 && $conversation['unread_count'] === 1, 'still one message and one unread');
});

$run('echo from the Page is stored as outgoing without raising unread', static function () use ($make, $customerMessage, $event, $assert): void {
    [, $ingestor, $controller] = $make();
    $ingestor->ingest($customerMessage('m_1', 'Hello'));
    $ingestor->ingest($event([
        'sender' => ['id' => PAGE_ID],
        'recipient' => ['id' => PSID],
        'timestamp' => time() * 1000,
        'message' => ['mid' => 'm_echo', 'text' => 'Reply from Facebook app', 'is_echo' => true, 'app_id' => 123],
    ]));
    $conversation = $controller->conversations([], [], [])['conversations'][0];
    $messages = $controller->messages(['conversationId' => $conversation['id']], [], [])['messages'];
    $assert(count($messages) === 2, 'two messages');
    $assert($messages[1]['direction'] === 'out' && $messages[1]['text'] === 'Reply from Facebook app', 'echo is outgoing');
    $assert($conversation['unread_count'] === 1, 'echo does not add unread');
    $assert($conversation['last_message_text'] === 'Reply from Facebook app', 'preview shows latest');
});

$run('photo and postback events are stored with readable text', static function () use ($make, $event, $assert): void {
    [, $ingestor, $controller] = $make();
    $ingestor->ingest($event([
        'sender' => ['id' => PSID], 'recipient' => ['id' => PAGE_ID], 'timestamp' => time() * 1000,
        'message' => ['mid' => 'm_img', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://cdn.fb/x.jpg']]]],
    ]));
    $ingestor->ingest($event([
        'sender' => ['id' => PSID], 'recipient' => ['id' => PAGE_ID], 'timestamp' => (time() + 1) * 1000,
        'postback' => ['title' => 'Get Started', 'payload' => 'GET_STARTED'],
    ]));
    $conversation = $controller->conversations([], [], [])['conversations'][0];
    $messages = $controller->messages(['conversationId' => $conversation['id']], [], [])['messages'];
    $assert($messages[0]['attachments'][0]['url'] === 'https://cdn.fb/x.jpg', 'photo url kept');
    $assert($messages[1]['text'] === 'Get Started', 'postback title stored');
    $assert($conversation['unread_count'] === 2, 'both unread');
});

$run('reply is sent to Meta with the PSID, stored with the staff name, and clears unread', static function () use ($make, $customerMessage, $claims, $assert): void {
    [, $ingestor, $controller, $calls] = $make();
    $ingestor->ingest($customerMessage('m_1', 'Hello'));
    $id = $controller->conversations([], [], [])['conversations'][0]['id'];
    $controller->send(['conversationId' => $id], [], ['text' => '  Good day po!  '] + $claims);
    $send = $calls[count($calls) - 1];
    $assert($send['method'] === 'POST' && str_contains($send['url'], '/v25.0/me/messages?'), 'posts to me/messages');
    $assert(str_contains($send['url'], 'appsecret_proof='), 'includes appsecret_proof');
    $payload = json_decode((string) $send['body'], true);
    $assert($payload['recipient']['id'] === PSID && $payload['message']['text'] === 'Good day po!' && $payload['messaging_type'] === 'RESPONSE', 'payload correct');
    $messages = $controller->messages(['conversationId' => $id], [], [])['messages'];
    $assert($messages[1]['direction'] === 'out' && $messages[1]['sent_by_name'] === 'Ana Cruz', 'stored with staff name');
    $assert($controller->conversations([], [], [])['conversations'][0]['unread_count'] === 0, 'unread cleared');
});

$run('echo of a system reply arriving first keeps one message and the staff name', static function () use ($make, $customerMessage, $event, $claims, $assert): void {
    $ingestorRef = new ArrayObject();
    [, $ingestor, $controller] = $make(static function () use ($ingestorRef, $event): array {
        // Meta delivers the echo before the send call returns.
        $ingestorRef['i']->ingest($event([
            'sender' => ['id' => PAGE_ID], 'recipient' => ['id' => PSID], 'timestamp' => time() * 1000,
            'message' => ['mid' => 'm_sent_1', 'text' => 'Good day po!', 'is_echo' => true],
        ]));
        return ['status' => 200, 'body' => '{"message_id":"m_sent_1"}'];
    });
    $ingestorRef['i'] = $ingestor;
    $ingestor->ingest($customerMessage('m_1', 'Hello'));
    $id = $controller->conversations([], [], [])['conversations'][0]['id'];
    $controller->send(['conversationId' => $id], [], ['text' => 'Good day po!'] + $claims);
    $messages = $controller->messages(['conversationId' => $id], [], [])['messages'];
    $assert(count($messages) === 2, 'no duplicate');
    $assert($messages[1]['sent_by_name'] === 'Ana Cruz', 'staff name kept');
});

$run('reply is blocked after 24 hours without calling Meta', static function () use ($make, $customerMessage, $claims, $assert): void {
    [, $ingestor, $controller, $calls] = $make();
    $ingestor->ingest($customerMessage('m_old', 'Hello', 25 * 3600));
    $conversation = $controller->conversations([], [], [])['conversations'][0];
    $before = count($calls);
    try {
        $controller->send(['conversationId' => $conversation['id']], [], ['text' => 'Late reply'] + $claims);
        throw new RuntimeException('expected 422');
    } catch (HttpException $error) {
        $assert($error->statusCode() === 422 && str_contains($error->getMessage(), '24 hours'), '422 with 24-hour message');
    }
    $assert(count($calls) === $before, 'Meta not called');
});

$run('Meta 24-hour error and other errors become clear messages and nothing is stored', static function () use ($make, $customerMessage, $claims, $assert): void {
    foreach ([
        ['{"error":{"message":"window","code":10,"error_subcode":2018278}}', 422, '24 hours'],
        ['{"error":{"message":"(#100) Invalid parameter","code":100}}', 502, 'Invalid parameter'],
    ] as [$body, $status, $text]) {
        [, $ingestor, $controller] = $make(static fn (): array => ['status' => 400, 'body' => $body]);
        $ingestor->ingest($customerMessage('m_1', 'Hello'));
        $id = $controller->conversations([], [], [])['conversations'][0]['id'];
        try {
            $controller->send(['conversationId' => $id], [], ['text' => 'Hi'] + $claims);
            throw new RuntimeException('expected error');
        } catch (HttpException $error) {
            $assert($error->statusCode() === $status && str_contains($error->getMessage(), $text), "status {$status}");
        }
        $assert(count($controller->messages(['conversationId' => $id], [], [])['messages']) === 1, 'failed reply not stored');
    }
});

$run('empty and too-long replies are rejected', static function () use ($make, $customerMessage, $claims, $assert): void {
    [, $ingestor, $controller] = $make();
    $ingestor->ingest($customerMessage('m_1', 'Hello'));
    $id = $controller->conversations([], [], [])['conversations'][0]['id'];
    foreach (['   ', str_repeat('a', 2001)] as $text) {
        try {
            $controller->send(['conversationId' => $id], [], ['text' => $text] + $claims);
            throw new RuntimeException('expected 422');
        } catch (HttpException $error) {
            $assert($error->statusCode() === 422, '422');
        }
    }
});

$run('a one-name Facebook account is not shown twice', static function () use ($make, $customerMessage, $assert): void {
    [, $ingestor, $controller] = $make(static fn (string $method, string $url): array => str_contains($url, PSID . '?fields=name,')
        ? ['status' => 200, 'body' => '{"name":"Melson","first_name":"Melson","last_name":"Melson"}']
        : ['status' => 400, 'body' => '{}']);
    $ingestor->ingest($customerMessage('m_1', 'Hello'));
    $assert($controller->conversations([], [], [])['conversations'][0]['customer_name'] === 'Melson', 'name shown once');
});

$run('customer name and photo are filled from Meta once', static function () use ($make, $customerMessage, $assert): void {
    [, $ingestor, $controller, $calls] = $make(static fn (string $method, string $url): array => str_contains($url, PSID . '?fields=')
        ? ['status' => 200, 'body' => '{"first_name":"Juan","last_name":"Dela Cruz","profile_pic":"https://cdn.fb/p.jpg"}']
        : ['status' => 400, 'body' => '{}']);
    $ingestor->ingest($customerMessage('m_1', 'Hello'));
    $first = $controller->conversations([], [], [])['conversations'][0];
    $assert($first['customer_name'] === 'Juan Dela Cruz' && $first['profile_pic'] === 'https://cdn.fb/p.jpg', 'profile filled');
    $count = count($calls);
    $controller->conversations([], [], []);
    $assert(count($calls) === $count, 'not fetched again');
});

$run('polling with after_id returns only newer messages; mark read clears unread', static function () use ($make, $customerMessage, $assert): void {
    [, $ingestor, $controller] = $make();
    $ingestor->ingest($customerMessage('m_1', 'One', 120));
    $id = $controller->conversations([], [], [])['conversations'][0]['id'];
    $firstId = $controller->messages(['conversationId' => $id], [], [])['messages'][0]['id'];
    $ingestor->ingest($customerMessage('m_2', 'Two', 60));
    $newer = $controller->messages(['conversationId' => $id], ['after_id' => (string) $firstId], [])['messages'];
    $assert(count($newer) === 1 && $newer[0]['text'] === 'Two', 'only newer');
    $controller->markRead(['conversationId' => $id], [], []);
    $assert($controller->conversations([], [], [])['conversations'][0]['unread_count'] === 0, 'read');
});

$run('search finds older messages and names in any word order', static function () use ($make, $customerMessage, $assert): void {
    [$repository, $ingestor, $controller] = $make(static fn (): array => ['status' => 400, 'body' => '{}']);
    $ingestor->ingest($customerMessage('m_1', 'Need injector for Isuzu', 300));
    $ingestor->ingest($customerMessage('m_2', 'Thank you po', 60));
    $repository->saveProfile((int) $repository->listConversations()[0]['id'], 'Juan Dela Cruz', null);
    $found = static fn (string $search): int => count($controller->conversations([], ['search' => $search], [])['conversations']);
    $assert($found('injector') === 1, 'older message found');
    $assert($found('cruz juan') === 1, 'name words in any order');
    $assert($found('juan  isuzu') === 1, 'name plus message');
    $assert($found('juan battery') === 0, 'every word must match');
    $assert($found('') === 1, 'blank search lists all');
});

$run('a long message preview is cut by character, not in the middle of one', static function () use ($make, $customerMessage, $assert): void {
    [, $ingestor, $controller] = $make(static fn (): array => ['status' => 400, 'body' => '{}']);
    $ingestor->ingest($customerMessage('m_1', str_repeat('ñ', 400)));
    $assert($controller->conversations([], [], [])['conversations'][0]['last_message_text'] === str_repeat('ñ', 300), '300 whole characters');
});

$run('the list says when older conversations are left out and search still finds them', static function () use ($make, $assert): void {
    [$repository, , $controller] = $make(static fn (): array => ['status' => 400, 'body' => '{}']);
    for ($i = 1; $i <= 301; $i++) {
        $repository->importConversation(PAGE_ID, (string) (9000 + $i), "Person {$i}", null, [
            ['mid' => "m_{$i}", 'direction' => 'in', 'text' => 'Hi', 'attachments' => null, 'sent_at' => gmdate('Y-m-d H:i:s', 1700000000 + $i)],
        ]);
    }
    $list = $controller->conversations([], [], []);
    $assert(count($list['conversations']) === 300 && $list['has_more'] === true, 'first 300');
    $more = $controller->conversations([], ['limit' => '600'], []);
    $assert(count($more['conversations']) === 301 && $more['has_more'] === false, 'all 301');
    $assert(count($controller->conversations([], ['search' => 'Person 1'], [])['conversations']) > 0, 'oldest person found');
});

$run('unknown conversation is 404', static function () use ($make, $assert): void {
    [, , $controller] = $make();
    try {
        $controller->messages(['conversationId' => '999'], [], []);
        throw new RuntimeException('expected 404');
    } catch (HttpException $error) {
        $assert($error->statusCode() === 404, '404');
    }
});

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
