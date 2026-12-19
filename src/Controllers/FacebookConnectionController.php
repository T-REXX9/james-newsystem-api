<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\FacebookConnectionStore;
use App\Support\Exceptions\HttpException;

/**
 * Master User page for storing the Facebook Page connection details used later for
 * Messenger. Secrets are write-only from the browser's point of view.
 */
final class FacebookConnectionController
{
    private const LABELS = [
        'app_id' => 'Facebook App ID',
        'app_secret' => 'App Secret',
        'page_id' => 'Facebook Page ID',
        'page_access_token' => 'Page Access Token',
        'verify_token' => 'Webhook Verify Token',
    ];

    public function __construct(private readonly FacebookConnectionStore $store)
    {
    }

    public function show(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);
        return $this->store->publicView();
    }

    public function update(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];

        $existing = $this->store->load();
        $next = $existing;

        foreach (FacebookConnectionStore::ID_FIELDS as $field) {
            if (!array_key_exists($field, $body)) {
                continue;
            }
            $value = trim((string) $body[$field]);
            if ($value !== '' && preg_match('/^\d{1,30}$/', $value) !== 1) {
                throw new HttpException(422, self::LABELS[$field] . ' must contain digits only.');
            }
            $next[$field] = $value;
        }

        foreach (FacebookConnectionStore::SECRET_FIELDS as $field) {
            $value = trim((string) ($body[$field] ?? ''));
            if ($value === '') {
                continue; // blank keeps the saved value
            }
            if (preg_match('/\s/', $value) === 1) {
                throw new HttpException(422, self::LABELS[$field] . ' must not contain spaces. Paste it again exactly as Facebook shows it.');
            }
            if (strlen($value) > 2000) {
                throw new HttpException(422, self::LABELS[$field] . ' is too long.');
            }
            $next[$field] = $value;
        }

        $next['updated_at'] = gmdate('c');
        $next['updated_by'] = (int) ($claims['sub'] ?? 0);

        $this->store->save($next);
        return $this->store->publicView();
    }

    private function assertMasterUser(array $body): void
    {
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        if ((string) ($claims['user_type'] ?? '') !== '1') {
            throw new HttpException(403, 'Only the Master User can manage the Facebook connection.');
        }
    }
}
