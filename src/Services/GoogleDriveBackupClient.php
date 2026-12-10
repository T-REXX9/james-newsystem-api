<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Minimal Google Drive client for Automatic Backup.
 *
 * Sign-in uses the OAuth device flow (google.com/device + short code) because the
 * production site is served over plain HTTP, which Google rejects as a redirect URI.
 * Scope is drive.file: the app only sees the backup folder and files it created.
 * HTTP goes through PHP streams so the php-curl extension is not required.
 */
final class GoogleDriveBackupClient
{
    public const FOLDER_NAME = 'James System Backups';
    public const SCOPE = 'https://www.googleapis.com/auth/drive.file';
    private const CHUNK_BYTES = 8 * 1024 * 1024; // multiple of 256 KiB, as Drive requires

    /** @var \Closure(string, string, array<string, string>, string): array{status: int, headers: array<string, string>, body: string} */
    private readonly \Closure $transport;

    /**
     * @param (\Closure(string, string, array<string, string>, string): array{status: int, headers: array<string, string>, body: string})|null $transport
     */
    public function __construct(private readonly GoogleDriveBackupStore $store, ?\Closure $transport = null)
    {
        $this->transport = $transport ?? self::streamTransport(...);
    }

    /**
     * @return array<string, mixed> browser-safe status with the code to enter
     */
    public function startDeviceSignIn(string $clientId, string $clientSecret): array
    {
        $clientId = trim($clientId);
        $clientSecret = trim($clientSecret);
        $existing = $this->store->load();
        if ($clientSecret === '' && ($existing['client_id'] ?? '') === $clientId) {
            $clientSecret = (string) ($existing['client_secret'] ?? '');
        }
        if ($clientId === '' || $clientSecret === '') {
            throw new RuntimeException('Enter the Google OAuth Client ID and Client secret.');
        }

        $response = $this->form('https://oauth2.googleapis.com/device/code', [
            'client_id' => $clientId,
            'scope' => self::SCOPE,
        ]);
        if ($response['status'] !== 200 || empty($response['json']['device_code'])) {
            throw new RuntimeException('Google rejected the sign-in request: ' . $this->errorText($response));
        }
        $json = $response['json'];

        $this->store->save([
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'pending' => [
                'device_code' => (string) $json['device_code'],
                'user_code' => (string) ($json['user_code'] ?? ''),
                'verification_url' => (string) ($json['verification_url'] ?? $json['verification_uri'] ?? 'https://www.google.com/device'),
                'expires_at' => time() + (int) ($json['expires_in'] ?? 1800),
                'interval' => max(5, (int) ($json['interval'] ?? 5)),
            ],
        ]);

        return $this->store->publicStatus();
    }

    /**
     * @return array{state: string, message?: string, google_drive: array<string, mixed>}
     *         state: pending | connected | denied | expired | idle
     */
    public function pollDeviceSignIn(): array
    {
        $data = $this->store->load();
        $pending = is_array($data['pending'] ?? null) ? $data['pending'] : null;
        if ($pending === null) {
            return ['state' => $this->store->isConnected() ? 'connected' : 'idle', 'google_drive' => $this->store->publicStatus()];
        }
        if ((int) ($pending['expires_at'] ?? 0) < time()) {
            unset($data['pending']);
            $this->store->save($data);
            return ['state' => 'expired', 'message' => 'The sign-in code expired. Start again.', 'google_drive' => $this->store->publicStatus()];
        }

        $response = $this->form('https://oauth2.googleapis.com/token', [
            'client_id' => (string) ($data['client_id'] ?? ''),
            'client_secret' => (string) ($data['client_secret'] ?? ''),
            'device_code' => (string) ($pending['device_code'] ?? ''),
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
        ]);
        $error = (string) ($response['json']['error'] ?? '');
        if ($error === 'authorization_pending' || $error === 'slow_down') {
            return ['state' => 'pending', 'google_drive' => $this->store->publicStatus()];
        }
        if ($response['status'] !== 200 || empty($response['json']['refresh_token'])) {
            unset($data['pending']);
            $this->store->save($data);
            $state = $error === 'access_denied' ? 'denied' : 'expired';
            return [
                'state' => $state,
                'message' => $error === 'access_denied'
                    ? 'Google access was not allowed.'
                    : 'Google sign-in failed: ' . $this->errorText($response),
                'google_drive' => $this->store->publicStatus(),
            ];
        }

        unset($data['pending'], $data['folder_id']);
        $data['refresh_token'] = (string) $response['json']['refresh_token'];
        $data['access_token'] = (string) ($response['json']['access_token'] ?? '');
        $data['access_token_expires_at'] = time() + (int) ($response['json']['expires_in'] ?? 0) - 60;
        $data['connected_at'] = date('c');
        $this->store->save($data);

        try {
            $about = $this->api('GET', 'https://www.googleapis.com/drive/v3/about?fields=user(emailAddress)');
            $email = (string) ($about['json']['user']['emailAddress'] ?? '');
            if ($email !== '') {
                $data = $this->store->load();
                $data['account_email'] = $email;
                $this->store->save($data);
            }
            $this->ensureFolder();
        } catch (\Throwable) {
            // The connection works without the email; the folder is created on first backup.
        }

        return ['state' => 'connected', 'google_drive' => $this->store->publicStatus()];
    }

    public function disconnect(): void
    {
        $data = $this->store->load();
        $token = (string) ($data['refresh_token'] ?? '');
        if ($token !== '') {
            try {
                $this->form('https://oauth2.googleapis.com/revoke', ['token' => $token]);
            } catch (\Throwable) {
                // Local disconnect still succeeds if Google cannot be reached.
            }
        }
        $this->store->clear();
    }

    /**
     * Upload one dump into the backup folder and keep the newest $keepCount dumps.
     *
     * @return string short location label for the status line
     */
    public function uploadBackup(string $path, string $filename, int $keepCount, string $databaseName): string
    {
        if (!$this->store->isConnected()) {
            throw new RuntimeException('Google Drive is not connected.');
        }
        $folderId = $this->ensureFolder();
        $total = filesize($path);
        if ($total === false || $total <= 0) {
            throw new RuntimeException('Backup file is empty');
        }

        $start = $this->api(
            'POST',
            'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id',
            json_encode(['name' => $filename, 'parents' => [$folderId], 'mimeType' => 'application/gzip']) ?: '{}',
            [
                'Content-Type' => 'application/json; charset=UTF-8',
                'X-Upload-Content-Type' => 'application/gzip',
                'X-Upload-Content-Length' => (string) $total,
            ]
        );
        $sessionUrl = $start['headers']['location'] ?? '';
        if ($start['status'] !== 200 || $sessionUrl === '') {
            throw new RuntimeException('Google Drive did not accept the upload: ' . $this->errorText($start));
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read backup file for upload');
        }
        try {
            $offset = 0;
            $fileId = '';
            while ($offset < $total) {
                fseek($handle, $offset);
                $chunk = (string) fread($handle, self::CHUNK_BYTES);
                if ($chunk === '') {
                    throw new RuntimeException('Unable to read backup file for upload');
                }
                $end = $offset + strlen($chunk) - 1;
                $put = ($this->transport)('PUT', $sessionUrl, [
                    'Content-Length' => (string) strlen($chunk),
                    'Content-Range' => sprintf('bytes %d-%d/%d', $offset, $end, $total),
                ], $chunk);
                if ($put['status'] === 308) {
                    // Range: bytes=0-N tells how much Google has stored so far.
                    $range = $put['headers']['range'] ?? '';
                    $offset = preg_match('/bytes=0-(\d+)/', $range, $m) === 1 ? ((int) $m[1]) + 1 : 0;
                    continue;
                }
                if ($put['status'] === 200 || $put['status'] === 201) {
                    $fileId = (string) (json_decode($put['body'], true)['id'] ?? '');
                    break;
                }
                throw new RuntimeException('Google Drive upload failed: ' . $this->errorText($this->withJson($put)));
            }
        } finally {
            fclose($handle);
        }
        if ($fileId === '') {
            throw new RuntimeException('Google Drive upload did not finish');
        }

        $this->applyRetention($folderId, $databaseName, $keepCount);
        return self::FOLDER_NAME . '/' . $filename;
    }

    private function applyRetention(string $folderId, string $databaseName, int $keepCount): void
    {
        $safeDb = preg_replace('/[^A-Za-z0-9._-]+/', '_', $databaseName) ?? 'database';
        $safeDb = trim($safeDb, '._-') ?: 'database';
        $query = sprintf("'%s' in parents and trashed = false", str_replace("'", "\\'", $folderId));
        $list = $this->api('GET', 'https://www.googleapis.com/drive/v3/files?' . http_build_query([
            'q' => $query,
            'fields' => 'files(id,name)',
            'pageSize' => 1000,
            'orderBy' => 'name desc',
        ]));
        $pattern = '/^' . preg_quote($safeDb, '/') . '_full_\d{8}_\d{4}\.sql\.gz$/';
        $names = [];
        foreach ((array) ($list['json']['files'] ?? []) as $file) {
            $name = (string) ($file['name'] ?? '');
            if (preg_match($pattern, $name) === 1) {
                $names[] = ['id' => (string) $file['id'], 'name' => $name];
            }
        }
        usort($names, static fn (array $a, array $b): int => strcmp($b['name'], $a['name']));
        foreach (array_slice($names, max(1, $keepCount)) as $old) {
            $this->api('DELETE', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($old['id']));
        }
    }

    private function ensureFolder(): string
    {
        $data = $this->store->load();
        $folderId = (string) ($data['folder_id'] ?? '');
        if ($folderId !== '') {
            $check = $this->api('GET', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode($folderId) . '?fields=id,trashed', null, [], false);
            if ($check['status'] === 200 && empty($check['json']['trashed'])) {
                return $folderId;
            }
        }

        $created = $this->api(
            'POST',
            'https://www.googleapis.com/drive/v3/files?fields=id',
            json_encode(['name' => self::FOLDER_NAME, 'mimeType' => 'application/vnd.google-apps.folder']) ?: '{}',
            ['Content-Type' => 'application/json; charset=UTF-8']
        );
        $folderId = (string) ($created['json']['id'] ?? '');
        if ($folderId === '') {
            throw new RuntimeException('Unable to create the Google Drive backup folder');
        }
        $data = $this->store->load();
        $data['folder_id'] = $folderId;
        $this->store->save($data);
        return $folderId;
    }

    private function accessToken(): string
    {
        $data = $this->store->load();
        if ((string) ($data['access_token'] ?? '') !== '' && (int) ($data['access_token_expires_at'] ?? 0) > time()) {
            return (string) $data['access_token'];
        }
        $response = $this->form('https://oauth2.googleapis.com/token', [
            'client_id' => (string) ($data['client_id'] ?? ''),
            'client_secret' => (string) ($data['client_secret'] ?? ''),
            'refresh_token' => (string) ($data['refresh_token'] ?? ''),
            'grant_type' => 'refresh_token',
        ]);
        $token = (string) ($response['json']['access_token'] ?? '');
        if ($response['status'] !== 200 || $token === '') {
            $hint = ($response['json']['error'] ?? '') === 'invalid_grant'
                ? ' Reconnect Google Drive in Server Maintenance.'
                : '';
            throw new RuntimeException('Google Drive sign-in expired or was revoked: ' . $this->errorText($response) . $hint);
        }
        $data['access_token'] = $token;
        $data['access_token_expires_at'] = time() + (int) ($response['json']['expires_in'] ?? 3600) - 60;
        $this->store->save($data);
        return $token;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string, json: array<string, mixed>}
     */
    private function api(string $method, string $url, ?string $body = null, array $headers = [], bool $throw = true): array
    {
        $headers['Authorization'] = 'Bearer ' . $this->accessToken();
        if ($body === null) {
            $body = '';
        }
        $response = $this->withJson(($this->transport)($method, $url, $headers, $body));
        if ($throw && ($response['status'] < 200 || $response['status'] >= 300)) {
            throw new RuntimeException('Google Drive request failed: ' . $this->errorText($response));
        }
        return $response;
    }

    /**
     * @param array<string, string> $fields
     * @return array{status: int, headers: array<string, string>, body: string, json: array<string, mixed>}
     */
    private function form(string $url, array $fields): array
    {
        return $this->withJson(($this->transport)(
            'POST',
            $url,
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query($fields)
        ));
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $response
     * @return array{status: int, headers: array<string, string>, body: string, json: array<string, mixed>}
     */
    private function withJson(array $response): array
    {
        $decoded = json_decode($response['body'], true);
        $response['json'] = is_array($decoded) ? $decoded : [];
        return $response;
    }

    /**
     * @param array{status: int, body: string, json: array<string, mixed>} $response
     */
    private function errorText(array $response): string
    {
        $json = $response['json'];
        $message = $json['error_description']
            ?? (is_array($json['error'] ?? null) ? ($json['error']['message'] ?? null) : ($json['error'] ?? null));
        if (is_string($message) && $message !== '') {
            return $message;
        }
        return 'HTTP ' . $response['status'];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function streamTransport(string $method, string $url, array $headers, string $body): array
    {
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        if ($body === '' && in_array($method, ['POST', 'PUT'], true)) {
            $headerLines[] = 'Content-Length: 0';
        }
        $headerLines[] = 'Connection: close';

        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headerLines),
                'content' => $body,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'timeout' => 300,
                'protocol_version' => 1.1,
            ],
        ]);

        $http_response_header = [];
        $responseBody = @file_get_contents($url, false, $context);
        $rawHeaders = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : $http_response_header;
        if ($responseBody === false && $rawHeaders === []) {
            $error = error_get_last();
            throw new RuntimeException('Unable to reach Google: ' . ($error['message'] ?? 'network error'));
        }

        $status = 0;
        $parsed = [];
        foreach ($rawHeaders as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
                $parsed = [];
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $parsed[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
        }

        return ['status' => $status, 'headers' => $parsed, 'body' => is_string($responseBody) ? $responseBody : ''];
    }
}
