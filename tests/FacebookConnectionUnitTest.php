<?php

declare(strict_types=1);

require __DIR__ . '/../src/Support/Exceptions/HttpException.php';
require __DIR__ . '/../src/Services/FacebookConnectionStore.php';
require __DIR__ . '/../src/Controllers/FacebookConnectionController.php';

use App\Controllers\FacebookConnectionController;
use App\Services\FacebookConnectionStore;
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
        echo "  FAIL {$name}: {$error->getMessage()}\n";
    }
};
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$tmpPath = static fn (): string => sys_get_temp_dir() . '/fb-conn-' . bin2hex(random_bytes(4)) . '/facebook-connection.json';
$master = ['__auth_claims' => ['user_type' => '1', 'main_userid' => 7, 'sub' => 42]];
$staff = ['__auth_claims' => ['user_type' => '2', 'main_userid' => 7, 'sub' => 55]];
$expectStatus = static function (int $status, callable $fn) use ($assert): void {
    try {
        $fn();
    } catch (HttpException $error) {
        $assert($error->statusCode() === $status, "expected HTTP {$status}, got {$error->statusCode()}: {$error->getMessage()}");
        return;
    }
    throw new RuntimeException("expected HTTP {$status}, but no error was thrown");
};

$full = [
    'app_id' => '1234567890123',
    'app_secret' => 'abcdef0123456789abcdef0123456789',
    'page_id' => '109876543210987',
    'page_access_token' => 'EAAGm0PX4ZCpsBAKZB7exampleLongLivedPageTokenValue9fXk',
    'verify_token' => 'james-verify-77qp',
];

echo "FacebookConnectionUnitTest\n";

$run('empty store reports nothing saved', static function () use ($tmpPath, $master, $assert): void {
    $controller = new FacebookConnectionController(new FacebookConnectionStore($tmpPath()));
    $view = $controller->show([], [], $master);
    $assert($view['app_id'] === '' && $view['page_id'] === '', 'ids should be blank');
    foreach (['app_secret', 'page_access_token', 'verify_token'] as $key) {
        $assert($view[$key]['saved'] === false && $view[$key]['last4'] === null, "{$key} should be unsaved");
    }
    $assert($view['updated_at'] === null, 'updated_at should be null');
});

$run('save keeps full values for server use and returns only masked secrets', static function () use ($tmpPath, $master, $full, $assert): void {
    $path = $tmpPath();
    $store = new FacebookConnectionStore($path);
    $controller = new FacebookConnectionController($store);
    $view = $controller->update([], [], $master + $full);

    $stored = $store->load();
    foreach ($full as $key => $value) {
        $assert(($stored[$key] ?? null) === $value, "stored {$key} must equal the entered value");
    }
    $assert((int) ($stored['updated_by'] ?? 0) === 42, 'updated_by should be the signed-in user');

    $json = (string) json_encode($view);
    foreach (['app_secret', 'page_access_token', 'verify_token'] as $key) {
        $assert(!str_contains($json, $full[$key]), "{$key} must never be returned");
        $assert($view[$key]['saved'] === true, "{$key} should be saved");
        $assert($view[$key]['last4'] === substr($full[$key], -4), "{$key} last4 mismatch");
    }
    $assert($view['app_id'] === $full['app_id'] && $view['page_id'] === $full['page_id'], 'ids should be returned');
    $assert(is_string($view['updated_at']) && $view['updated_at'] !== '', 'updated_at should be set');

    $show = $controller->show([], [], $master);
    $assert(!str_contains((string) json_encode($show), $full['page_access_token']), 'show must not leak secrets');

    $perms = fileperms($path) & 0777;
    $assert($perms === 0600, sprintf('file should be 0600, got %o', $perms));
});

$run('values survive a fresh store instance (e.g. after restart)', static function () use ($tmpPath, $master, $full, $assert): void {
    $path = $tmpPath();
    (new FacebookConnectionController(new FacebookConnectionStore($path)))->update([], [], $master + $full);
    $reloaded = (new FacebookConnectionStore($path))->load();
    $assert(($reloaded['page_access_token'] ?? null) === $full['page_access_token'], 'token must persist on disk');
});

$run('blank or missing secret keeps the saved value', static function () use ($tmpPath, $master, $full, $assert): void {
    $store = new FacebookConnectionStore($tmpPath());
    $controller = new FacebookConnectionController($store);
    $controller->update([], [], $master + $full);
    $controller->update([], [], $master + [
        'app_id' => $full['app_id'],
        'page_id' => '222333444555666',
        'app_secret' => '   ',
        'page_access_token' => '',
    ]);
    $stored = $store->load();
    $assert($stored['app_secret'] === $full['app_secret'], 'app_secret should be kept');
    $assert($stored['page_access_token'] === $full['page_access_token'], 'page token should be kept');
    $assert($stored['verify_token'] === $full['verify_token'], 'verify token should be kept');
    $assert($stored['page_id'] === '222333444555666', 'page id should update');
});

$run('new secret replaces the old one and surrounding spaces are trimmed', static function () use ($tmpPath, $master, $full, $assert): void {
    $store = new FacebookConnectionStore($tmpPath());
    $controller = new FacebookConnectionController($store);
    $controller->update([], [], $master + $full);
    $controller->update([], [], $master + ['app_id' => " {$full['app_id']} ", 'page_id' => $full['page_id'], 'page_access_token' => "  NEWTOKENvalue123\n"]);
    $stored = $store->load();
    $assert($stored['page_access_token'] === 'NEWTOKENvalue123', 'token should be replaced and trimmed');
    $assert($stored['app_id'] === $full['app_id'], 'app id should be trimmed');
});

$run('ids must be digits only', static function () use ($tmpPath, $master, $full, $expectStatus): void {
    $controller = new FacebookConnectionController(new FacebookConnectionStore($tmpPath()));
    $expectStatus(422, static fn () => $controller->update([], [], $master + array_merge($full, ['app_id' => '12ab34'])));
    $expectStatus(422, static fn () => $controller->update([], [], $master + array_merge($full, ['page_id' => 'my-page'])));
});

$run('secrets with spaces inside are rejected', static function () use ($tmpPath, $master, $full, $expectStatus): void {
    $controller = new FacebookConnectionController(new FacebookConnectionStore($tmpPath()));
    $expectStatus(422, static fn () => $controller->update([], [], $master + array_merge($full, ['page_access_token' => 'EAA abc'])));
});

$run('rejected save leaves the stored values untouched', static function () use ($tmpPath, $master, $full, $assert): void {
    $store = new FacebookConnectionStore($tmpPath());
    $controller = new FacebookConnectionController($store);
    $controller->update([], [], $master + $full);
    try {
        $controller->update([], [], $master + array_merge($full, ['page_id' => 'bad id', 'page_access_token' => 'SHOULDNOTSAVE']));
    } catch (HttpException) {
    }
    $assert($store->load()['page_access_token'] === $full['page_access_token'], 'token must be unchanged after a rejected save');
});

$run('only the Master User can read or save', static function () use ($tmpPath, $staff, $full, $expectStatus): void {
    $controller = new FacebookConnectionController(new FacebookConnectionStore($tmpPath()));
    $expectStatus(403, static fn () => $controller->show([], [], $staff));
    $expectStatus(403, static fn () => $controller->update([], [], $staff + $full));
    $expectStatus(403, static fn () => $controller->show([], [], []));
});

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
