<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Private Google Drive connection for Automatic Backup (OAuth client, refresh token,
 * backup folder). The file holds secrets: it is never returned to the browser.
 */
final class GoogleDriveBackupStore
{
    public function __construct(private readonly string $path)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function load(): array
    {
        if (!is_file($this->path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($this->path), true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function save(array $data): void
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create Google Drive settings directory');
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Unable to encode Google Drive settings');
        }
        $tmp = $this->path . '.tmp';
        if (file_put_contents($tmp, $json) === false) {
            throw new RuntimeException('Unable to write Google Drive settings');
        }
        @chmod($tmp, 0600);
        rename($tmp, $this->path);
    }

    public function clear(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }

    public function isConnected(): bool
    {
        $data = $this->load();
        return trim((string) ($data['refresh_token'] ?? '')) !== ''
            && trim((string) ($data['client_id'] ?? '')) !== '';
    }

    /**
     * Browser-safe view: no client secret, tokens, or device code.
     *
     * @return array<string, mixed>
     */
    public function publicStatus(): array
    {
        $data = $this->load();
        $pending = is_array($data['pending'] ?? null) ? $data['pending'] : null;
        if ($pending !== null && (int) ($pending['expires_at'] ?? 0) < time()) {
            $pending = null;
        }

        return [
            'connected' => $this->isConnected(),
            'client_id' => (string) ($data['client_id'] ?? ''),
            'has_client_secret' => trim((string) ($data['client_secret'] ?? '')) !== '',
            'account_email' => $data['account_email'] ?? null,
            'folder_name' => GoogleDriveBackupClient::FOLDER_NAME,
            'connected_at' => $data['connected_at'] ?? null,
            'pending' => $pending === null ? null : [
                'user_code' => (string) ($pending['user_code'] ?? ''),
                'verification_url' => (string) ($pending['verification_url'] ?? ''),
                'expires_at' => (int) ($pending['expires_at'] ?? 0),
                'interval' => (int) ($pending['interval'] ?? 5),
            ],
        ];
    }
}
