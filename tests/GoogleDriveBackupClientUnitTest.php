<?php

declare(strict_types=1);

require __DIR__ . '/../src/Services/GoogleDriveBackupStore.php';
require __DIR__ . '/../src/Services/GoogleDriveBackupClient.php';

use App\Services\GoogleDriveBackupClient;
use App\Services\GoogleDriveBackupStore;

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

/**
 * Fake Google: records requests and answers from a queue keyed by "METHOD host/path".
 */
final class FakeGoogle
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
    public array $requests = [];
    /** @var array<string, list<array{status: int, headers?: array<string, string>, body: string}>> */
    public array $responses = [];

    public function on(string $key, int $status, array|string $body, array $headers = []): void
    {
        $this->responses[$key][] = [
            'status' => $status,
            'headers' => $headers,
            'body' => is_array($body) ? (string) json_encode($body) : $body,
        ];
    }

    public function transport(): Closure
    {
        return function (string $method, string $url, array $headers, string $body): array {
            $this->requests[] = compact('method', 'url', 'headers', 'body');
            $parts = parse_url($url);
            $key = $method . ' ' . ($parts['host'] ?? '') . ($parts['path'] ?? '');
            if (empty($this->responses[$key])) {
                throw new RuntimeException('unexpected request ' . $key);
            }
            $response = array_shift($this->responses[$key]);
            return ['status' => $response['status'], 'headers' => $response['headers'] ?? [], 'body' => $response['body']];
        };
    }
}

$tmp = static fn (): string => sys_get_temp_dir() . '/gdrive-' . bin2hex(random_bytes(4)) . '.json';

echo "GoogleDriveBackupClientUnitTest\n";

$run('device sign-in stores refresh token and never exposes secrets', static function () use ($tmp): void {
    $store = new GoogleDriveBackupStore($tmp());
    $google = new FakeGoogle();
    $client = new GoogleDriveBackupClient($store, $google->transport());

    $google->on('POST oauth2.googleapis.com/device/code', 200, [
        'device_code' => 'DEV', 'user_code' => 'ABCD-EFGH', 'verification_url' => 'https://www.google.com/device',
        'expires_in' => 1800, 'interval' => 5,
    ]);
    $status = $client->startDeviceSignIn('client.apps.googleusercontent.com', 'SECRET');
    if (($status['pending']['user_code'] ?? '') !== 'ABCD-EFGH') {
        throw new RuntimeException('expected user code in status');
    }
    if (!str_contains($google->requests[0]['body'], 'drive.file')) {
        throw new RuntimeException('expected drive.file scope');
    }

    $google->on('POST oauth2.googleapis.com/token', 428, ['error' => 'authorization_pending']);
    if ($client->pollDeviceSignIn()['state'] !== 'pending') {
        throw new RuntimeException('expected pending');
    }

    $google->on('POST oauth2.googleapis.com/token', 200, ['access_token' => 'AT', 'refresh_token' => 'RT', 'expires_in' => 3600]);
    $google->on('GET www.googleapis.com/drive/v3/about', 200, ['user' => ['emailAddress' => 'owner@example.com']]);
    $google->on('POST www.googleapis.com/drive/v3/files', 200, ['id' => 'FOLDER1']);
    $result = $client->pollDeviceSignIn();
    if ($result['state'] !== 'connected' || ($result['google_drive']['account_email'] ?? '') !== 'owner@example.com') {
        throw new RuntimeException('expected connected with email: ' . json_encode($result));
    }
    $public = json_encode($store->publicStatus());
    foreach (['SECRET', 'RT', '"AT"', 'DEV'] as $secret) {
        if (str_contains((string) $public, $secret)) {
            throw new RuntimeException("public status leaks {$secret}");
        }
    }
});

$run('resumable upload sends chunks, then keeps only the newest N backups', static function () use ($tmp): void {
    $store = new GoogleDriveBackupStore($tmp());
    $store->save([
        'client_id' => 'cid', 'client_secret' => 'sec', 'refresh_token' => 'RT',
        'access_token' => 'AT', 'access_token_expires_at' => time() + 600, 'folder_id' => 'FOLDER1',
    ]);
    $google = new FakeGoogle();
    $client = new GoogleDriveBackupClient($store, $google->transport());

    $file = sys_get_temp_dir() . '/gdrive-dump-' . bin2hex(random_bytes(3)) . '.sql.gz';
    file_put_contents($file, 'DUMPDATA');

    $google->on('GET www.googleapis.com/drive/v3/files/FOLDER1', 200, ['id' => 'FOLDER1', 'trashed' => false]);
    $google->on('POST www.googleapis.com/upload/drive/v3/files', 200, '', ['location' => 'https://www.googleapis.com/upload/session/1']);
    $google->on('PUT www.googleapis.com/upload/session/1', 200, ['id' => 'NEWFILE']);
    $google->on('GET www.googleapis.com/drive/v3/files', 200, ['files' => [
        ['id' => 'f4', 'name' => 'demo_db_full_20261211_0200.sql.gz'],
        ['id' => 'f3', 'name' => 'demo_db_full_20261210_0200.sql.gz'],
        ['id' => 'f2', 'name' => 'demo_db_full_20261209_0200.sql.gz'],
        ['id' => 'f1', 'name' => 'demo_db_full_20261208_0200.sql.gz'],
        ['id' => 'x', 'name' => 'owner-notes.txt'],
    ]]);
    $google->on('DELETE www.googleapis.com/drive/v3/files/f2', 204, '');
    $google->on('DELETE www.googleapis.com/drive/v3/files/f1', 204, '');

    $label = $client->uploadBackup($file, 'demo_db_full_20261211_0200.sql.gz', 2, 'demo_db');
    if ($label !== 'James System Backups/demo_db_full_20261211_0200.sql.gz') {
        throw new RuntimeException('unexpected label ' . $label);
    }
    $put = array_values(array_filter($google->requests, static fn (array $r): bool => $r['method'] === 'PUT'))[0];
    if ($put['body'] !== 'DUMPDATA' || ($put['headers']['Content-Range'] ?? '') !== 'bytes 0-7/8') {
        throw new RuntimeException('unexpected chunk upload: ' . json_encode($put));
    }
    $deleted = array_map(
        static fn (array $r): string => basename($r['url']),
        array_values(array_filter($google->requests, static fn (array $r): bool => $r['method'] === 'DELETE'))
    );
    if ($deleted !== ['f2', 'f1']) {
        throw new RuntimeException('expected only the two oldest backups deleted, got ' . json_encode($deleted));
    }
    @unlink($file);
});

$run('revoked refresh token gives a reconnect hint', static function () use ($tmp): void {
    $store = new GoogleDriveBackupStore($tmp());
    $store->save(['client_id' => 'cid', 'client_secret' => 'sec', 'refresh_token' => 'RT', 'folder_id' => 'F']);
    $google = new FakeGoogle();
    $google->on('POST oauth2.googleapis.com/token', 400, ['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.']);
    $client = new GoogleDriveBackupClient($store, $google->transport());
    $file = sys_get_temp_dir() . '/gdrive-dump-' . bin2hex(random_bytes(3));
    file_put_contents($file, 'X');
    try {
        $client->uploadBackup($file, 'demo_db_full_20261211_0200.sql.gz', 2, 'demo_db');
        throw new LogicException('expected failure');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'Reconnect Google Drive')) {
            throw new RuntimeException('missing reconnect hint: ' . $error->getMessage());
        }
    } finally {
        @unlink($file);
    }
});

echo "Passed: {$passed}, Failed: {$failed}\n";
exit($failed > 0 ? 1 : 0);
