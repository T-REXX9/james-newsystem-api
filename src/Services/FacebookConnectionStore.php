<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Private Facebook Page connection details (App ID, App Secret, Page ID, Page Access
 * Token, Webhook Verify Token) entered by the Master User. The file holds secrets:
 * load() is for server-side use only and must never be returned to the browser —
 * use publicView() for anything sent to a client.
 */
final class FacebookConnectionStore
{
    public const SECRET_FIELDS = ['app_secret', 'page_access_token', 'verify_token'];
    public const ID_FIELDS = ['app_id', 'page_id'];

    public function __construct(private readonly string $path)
    {
    }

    /**
     * Full stored values, including secrets. Server-side use only.
     *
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
            throw new RuntimeException('Unable to create Facebook connection settings directory');
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Unable to encode Facebook connection settings');
        }
        $tmp = $this->path . '.tmp';
        if (file_put_contents($tmp, $json, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write Facebook connection settings');
        }
        @chmod($tmp, 0600);
        if (!rename($tmp, $this->path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to save Facebook connection settings');
        }
    }

    /**
     * Browser-safe view: IDs in full, secrets only as saved/last-4.
     *
     * @return array<string, mixed>
     */
    public function publicView(): array
    {
        $data = $this->load();
        $view = [];
        foreach (self::ID_FIELDS as $field) {
            $view[$field] = (string) ($data[$field] ?? '');
        }
        foreach (self::SECRET_FIELDS as $field) {
            $value = (string) ($data[$field] ?? '');
            $view[$field] = [
                'saved' => $value !== '',
                'last4' => $value !== '' ? substr($value, -4) : null,
            ];
        }
        $view['updated_at'] = isset($data['updated_at']) ? (string) $data['updated_at'] : null;
        return $view;
    }
}
