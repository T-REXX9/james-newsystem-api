<?php

declare(strict_types=1);

require __DIR__ . '/../src/Support/Exceptions/HttpException.php';
require __DIR__ . '/../src/Services/FacebookConnectionStore.php';
require __DIR__ . '/../src/Services/MessengerWebhookEventLog.php';
require __DIR__ . '/../src/Controllers/MessengerWebhookController.php';

use App\Controllers\MessengerWebhookController;
use App\Services\FacebookConnectionStore;
use App\Services\MessengerWebhookEventLog;

$passed = 0;
$failed = 0;
$run = static function (string $name, callable $test) use (&$passed, &$failed): void {
    try {
        $test();
        $passed++;
        echo "  PASS {$name}\n";
    } catch (Throwable $error) {
        $failed++;
        echo "  FAIL {$name}: {$error->getMessage()}\n";
    }
};
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$root = sys_get_temp_dir() . '/fb-webhook-' . bin2hex(random_bytes(4));
$appSecret = 'abcdef0123456789abcdef0123456789';
$verifyToken = 'tnd_8f3k29xLq7Vz';

/**
 * Builds a controller whose responses are captured instead of echoed.
 *
 * @return array{0: MessengerWebhookController, 1: ArrayObject, 2: string}
 */
$make = static function (string $rawBody = '', ?string $signature = null, bool $configured = true) use ($root, $appSecret, $verifyToken): array {
    $dir = $root . '/' . bin2hex(random_bytes(3));
    $store = new FacebookConnectionStore($dir . '/facebook-connection.json');
    if ($configured) {
        $store->save(['app_secret' => $appSecret, 'verify_token' => $verifyToken]);
    }
    $sent = new ArrayObject();
    $controller = new MessengerWebhookController(
        $store,
        new MessengerWebhookEventLog($dir . '/messenger-webhook-events'),
        static fn (): string => $rawBody,
        static fn (): ?string => $signature,
        static function (string $body, int $status) use ($sent): void {
            $sent['body'] = $body;
            $sent['status'] = $status;
        }
    );
    return [$controller, $sent, $dir];
};

echo "MessengerWebhookUnitTest\n";

$run('verification echoes the challenge when the token matches (PHP underscore keys)', static function () use ($make, $verifyToken, $assert): void {
    [$controller, $sent] = $make();
    $controller->verify([], ['hub_mode' => 'subscribe', 'hub_verify_token' => $verifyToken, 'hub_challenge' => '1158201444'], []);
    $assert(($sent['status'] ?? 0) === 200, 'status should be 200');
    $assert(($sent['body'] ?? '') === '1158201444', 'body must be exactly the challenge');
});

$run('verification also accepts dotted keys', static function () use ($make, $verifyToken, $assert): void {
    [$controller, $sent] = $make();
    $controller->verify([], ['hub.mode' => 'subscribe', 'hub.verify_token' => $verifyToken, 'hub.challenge' => '42'], []);
    $assert(($sent['status'] ?? 0) === 200 && $sent['body'] === '42', 'dotted keys should work');
});

$run('verification is refused for a wrong token', static function () use ($make, $assert): void {
    [$controller, $sent] = $make();
    $controller->verify([], ['hub_mode' => 'subscribe', 'hub_verify_token' => 'wrong', 'hub_challenge' => '42'], []);
    $assert(($sent['status'] ?? 0) === 403, 'wrong token must be 403');
    $assert(!str_contains((string) $sent['body'], '42'), 'challenge must not be echoed');
});

$run('verification is refused when no verify token is saved yet', static function () use ($make, $assert): void {
    [$controller, $sent] = $make('', null, false);
    $controller->verify([], ['hub_mode' => 'subscribe', 'hub_verify_token' => '', 'hub_challenge' => '42'], []);
    $assert(($sent['status'] ?? 0) === 403, 'unconfigured must be 403');
});

$run('verification is refused for a mode other than subscribe', static function () use ($make, $verifyToken, $assert): void {
    [$controller, $sent] = $make();
    $controller->verify([], ['hub_mode' => 'unsubscribe', 'hub_verify_token' => $verifyToken, 'hub_challenge' => '42'], []);
    $assert(($sent['status'] ?? 0) === 403, 'non-subscribe must be 403');
});

$run('verification refuses a challenge with unsafe characters', static function () use ($make, $verifyToken, $assert): void {
    [$controller, $sent] = $make();
    $controller->verify([], ['hub_mode' => 'subscribe', 'hub_verify_token' => $verifyToken, 'hub_challenge' => '<script>'], []);
    $assert(($sent['status'] ?? 0) === 400, 'unsafe challenge must be 400');
});

$payload = '{"object":"page","entry":[{"id":"109876543210987","time":1766130000000,"messaging":[{"sender":{"id":"PSID1"},"recipient":{"id":"109876543210987"},"timestamp":1766130000000,"message":{"mid":"m_1","text":"Hi \u00f1"}}]}]}';

$run('event with a valid signature is accepted and kept', static function () use ($make, $payload, $appSecret, $assert): void {
    $signature = 'sha256=' . hash_hmac('sha256', $payload, $appSecret);
    [$controller, $sent, $dir] = $make($payload, $signature);
    $controller->receive([], [], json_decode($payload, true));
    $assert(($sent['status'] ?? 0) === 200, 'valid event should be 200');
    $files = glob($dir . '/messenger-webhook-events/*.jsonl') ?: [];
    $assert(count($files) === 1, 'one daily event file expected');
    $line = json_decode(trim((string) file_get_contents($files[0])), true);
    $assert(is_array($line) && ($line['payload'] ?? null) === $payload, 'raw payload must be kept exactly');
    $assert((fileperms($files[0]) & 0777) === 0600, 'event file should be 0600');
});

$run('signature header is case-insensitive in its hex digits', static function () use ($make, $payload, $appSecret, $assert): void {
    $signature = 'sha256=' . strtoupper(hash_hmac('sha256', $payload, $appSecret));
    [$controller, $sent] = $make($payload, $signature);
    $controller->receive([], [], []);
    $assert(($sent['status'] ?? 0) === 200, 'uppercase hex should still validate');
});

$run('event with a bad signature is rejected and not kept', static function () use ($make, $payload, $assert): void {
    [$controller, $sent, $dir] = $make($payload, 'sha256=' . str_repeat('0', 64));
    $controller->receive([], [], []);
    $assert(($sent['status'] ?? 0) === 403, 'bad signature must be 403');
    $assert((glob($dir . '/messenger-webhook-events/*.jsonl') ?: []) === [], 'nothing should be stored');
});

$run('event without a signature is rejected', static function () use ($make, $payload, $assert): void {
    [$controller, $sent] = $make($payload, null);
    $controller->receive([], [], []);
    $assert(($sent['status'] ?? 0) === 403, 'missing signature must be 403');
});

$run('event is rejected when no App Secret is saved', static function () use ($make, $payload, $assert): void {
    [$controller, $sent] = $make($payload, 'sha256=' . hash_hmac('sha256', $payload, 'anything'), false);
    $controller->receive([], [], []);
    $assert(($sent['status'] ?? 0) === 403, 'unconfigured must be 403');
});

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
