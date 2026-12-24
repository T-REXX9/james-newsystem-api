<?php

declare(strict_types=1);

// Linking Facebook profiles to customers, on the local MySQL database. Test rows are removed at the end.
require __DIR__ . '/../src/bootstrap.php';

use App\Controllers\MessengerInboxController;
use App\Repositories\MessengerInboxRepository;
use App\Services\FacebookConnectionStore;
use App\Services\MessengerGraphClient;
use App\Support\Exceptions\HttpException;

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException("FAIL: {$message}");
    }
    echo "  PASS {$message}\n";
};

$db = new App\Database(app_config());
$pdo = $db->pdo();
$repository = new MessengerInboxRepository($db);
$repository->ensureTables();

$migration = static function (string $file) use ($pdo): void {
    foreach (preg_split('/;\s*\n/', (string) preg_replace('/^--.*$/m', '', (string) file_get_contents(__DIR__ . "/../migrations/{$file}"))) ?: [] as $sql) {
        if (trim($sql) !== '') {
            $statement = $pdo->prepare($sql);
            $statement->execute();
            $statement->closeCursor();
        }
    }
};
foreach (['105_messenger_customer_link.sql', '106_messenger_imports.sql'] as $file) {
    $migration($file);
    $migration($file);
    $assert(true, "{$file} can run again");
}

// An unsaved connection: no Facebook call is possible from this test.
$controller = new MessengerInboxController($repository, new MessengerGraphClient(
    new FacebookConnectionStore(sys_get_temp_dir() . '/fb-link-' . bin2hex(random_bytes(4)) . '.json'),
    static fn (): array => throw new RuntimeException('No Facebook call expected')
));
$stamp = bin2hex(random_bytes(5));
$pageId = '1' . random_int(100000000, 999999999);
[$first, $second] = ["FBL-A-{$stamp}", "FBL-B-{$stamp}"];
$mainId = 1;
$body = static fn (array $extra = []): array => $extra + ['main_id' => $mainId, 'user_id' => 1];
$status = static function (callable $call): array {
    try {
        $call();
    } catch (HttpException $error) {
        return [$error->statusCode(), $error->getMessage()];
    }
    return [200, ''];
};

try {
    $customer = $pdo->prepare("INSERT INTO tblpatient (lmain_id, lsessionid, lcompany, lstatus, ldeleted) VALUES (?, ?, ?, 1, 0)");
    $customer->execute([$mainId, $first, "First Motors {$stamp}"]);
    $customer->execute([$mainId, $second, "Second Parts {$stamp}"]);
    $time = time() - 86400 * 40;
    foreach (['501', '502'] as $index => $psid) {
        $added = $repository->importConversation($pageId, $psid, "Same Name 😀 {$stamp}", null, [
            ['mid' => "t-{$stamp}-{$psid}", 'direction' => 'in', 'text' => "Hello ñ {$index} 😀", 'attachments' => null, 'sent_at' => gmdate('Y-m-d H:i:s', $time + $index)],
        ]);
        $assert($added === ['new_person' => true, 'messages' => 1], "imported person {$psid} on MySQL");
    }
    $search = static fn (string $text): array => $controller->conversations([], ['search' => $text], [])['conversations'];
    $people = $search($stamp);
    $assert(count($people) === 2 && $people[0]['linked_customer_name'] === null, 'unlinked people keep the Facebook name');
    [$one, $two] = [$people[0]['id'], $people[1]['id']];

    $profiles = $controller->linkCustomer(['sessionId' => $first], [], $body(['conversation_id' => $one]))['profiles'];
    $assert(count($profiles) === 1 && $profiles[0]['linked_customer_name'] === "First Motors {$stamp}", 'profile linked');
    $assert(!str_contains((string) json_encode($profiles), $first) && !isset($profiles[0]['psid']), 'no internal or Facebook ids returned');
    $assert(count($search("motors first {$stamp}")) === 1, 'inbox search finds the customer name');

    [$code, $text] = $status(static fn () => $controller->linkCustomer(['sessionId' => $second], [], $body(['conversation_id' => $one])));
    $assert($code === 409 && str_contains($text, "First Motors {$stamp}"), 'a taken profile names its customer');
    $assert($search("First Motors {$stamp}") !== [], 'and is not moved');

    $assert(count($controller->linkCustomer(['sessionId' => $first], [], $body(['conversation_id' => $two]))['profiles']) === 2, 'a customer can have two profiles');
    $assert(count($controller->unlinkCustomer(['sessionId' => $second, 'conversationId' => $two], [], $body())['profiles']) === 0
        && count($controller->customerProfiles(['sessionId' => $first], ['main_id' => $mainId])['profiles']) === 2, 'another customer cannot remove the link');
    $assert(count($controller->unlinkCustomer(['sessionId' => $first, 'conversationId' => $two], [], $body())['profiles']) === 1, 'profile removed');

    $audit = $pdo->prepare('SELECT laction FROM tblaudit_trail WHERE lrefno = ? ORDER BY lid');
    $audit->execute(["First Motors {$stamp}"]);
    $assert($audit->fetchAll(PDO::FETCH_COLUMN) === ['Link Facebook Profile', 'Link Facebook Profile', 'Remove Facebook Profile'], 'each change is in the audit trail, also with an emoji in the name');

    [$code] = $status(static fn () => $controller->linkCustomer(['sessionId' => $first], [], ['main_id' => 999999, 'user_id' => 1, 'conversation_id' => $two]));
    $assert($code === 404, 'a customer of another account is refused');

    $pdo->prepare('UPDATE tblpatient SET ldeleted = 1 WHERE lsessionid = ?')->execute([$first]);
    $assert($controller->conversations([], ['search' => $stamp], [])['conversations'][0]['linked_customer_name'] === null, 'a deleted customer is no longer shown');
    $pdo->prepare('UPDATE tblpatient SET ldeleted = 0 WHERE lsessionid = ?')->execute([$first]);
    $assert(count($search("First Motors {$stamp}")) === 1, 'a restored customer gets the link back');
    $pdo->prepare('UPDATE tblpatient SET ldeleted = 1 WHERE lsessionid = ?')->execute([$first]);
    $assert(count($controller->linkCustomer(['sessionId' => $second], [], $body(['conversation_id' => $one]))['profiles']) === 1, 'the profile of a deleted customer can be linked again');
} finally {
    $pdo->prepare('DELETE m FROM messenger_messages m JOIN messenger_conversations c ON c.id = m.conversation_id WHERE c.page_id = ?')->execute([$pageId]);
    $pdo->prepare('DELETE FROM messenger_conversations WHERE page_id = ?')->execute([$pageId]);
    foreach ([$first, $second] as $id) {
        $pdo->prepare('DELETE FROM tblpatient WHERE lsessionid = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM tblnotifications WHERE linv_session LIKE ?')->execute(["%{$id}%"]);
    }
    $pdo->prepare('DELETE FROM tblaudit_trail WHERE lrefno IN (?, ?)')->execute(["First Motors {$stamp}", "Second Parts {$stamp}"]);
}
echo "Messenger customer link checks passed.\n";
