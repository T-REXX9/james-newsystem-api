<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\NotificationsRepository;
use App\Support\Exceptions\HttpException;

final class NotificationsController
{
    private const DEFAULT_MAX_AGE_DAYS = 10;

    private const MAX_FILTER_COUNTS = 5;

    public function __construct(private readonly NotificationsRepository $repo)
    {
    }

    public function list(array $params = [], array $query = [], array $body = []): array
    {
        $userId = trim((string) ($query['user_id'] ?? ''));
        if ($userId === '') {
            throw new HttpException(422, 'user_id is required');
        }

        $limit = max(1, min(500, (int) ($query['limit'] ?? 50)));
        $maxAgeDays = $this->resolveMaxAgeDays($query['max_age_days'] ?? null);
        return [
            'data' => $this->repo->listByUser(
                $userId,
                $limit,
                $maxAgeDays,
                $this->parseJobTypes($query['job_type'] ?? null),
                $this->parseCategory($query['category'] ?? null),
                self::parseSearch($query)
            ),
        ];
    }

    public function jobTypes(array $params = [], array $query = [], array $body = []): array
    {
        $userId = trim((string) ($query['user_id'] ?? ''));
        if ($userId === '') {
            throw new HttpException(422, 'user_id is required');
        }

        return [
            'data' => $this->repo->jobTypeSummary($userId, $this->resolveMaxAgeDays($query['max_age_days'] ?? null)),
        ];
    }

    public function unreadCount(array $params = [], array $query = [], array $body = []): array
    {
        $userId = trim((string) ($query['user_id'] ?? ''));
        if ($userId === '') {
            throw new HttpException(422, 'user_id is required');
        }

        return [
            'count' => $this->repo->getUnreadCount($userId, $this->resolveMaxAgeDays($query['max_age_days'] ?? null)),
        ];
    }

    public function create(array $params = [], array $query = [], array $body = []): array
    {
        if (trim((string) ($body['recipient_id'] ?? '')) === '') {
            throw new HttpException(422, 'recipient_id is required');
        }
        if (trim((string) ($body['title'] ?? '')) === '') {
            throw new HttpException(422, 'title is required');
        }
        if (trim((string) ($body['message'] ?? '')) === '') {
            throw new HttpException(422, 'message is required');
        }

        $created = $this->repo->create($body);
        if ($created === null) {
            throw new HttpException(500, 'Failed to create notification');
        }

        return $created;
    }

    public function markAsRead(array $params = [], array $query = [], array $body = []): array
    {
        $id = trim((string) ($params['id'] ?? ''));
        if ($id === '') {
            throw new HttpException(422, 'Notification id is required');
        }

        if (!$this->repo->markAsRead($id)) {
            throw new HttpException(404, 'Notification not found');
        }

        return ['success' => true];
    }

    public function markAllAsRead(array $params = [], array $query = [], array $body = []): array
    {
        $userId = trim((string) ($body['user_id'] ?? $query['user_id'] ?? ''));
        if ($userId === '') {
            throw new HttpException(422, 'user_id is required');
        }

        $this->repo->markAllAsRead(
            $userId,
            $this->parseJobTypes($body['job_type'] ?? $query['job_type'] ?? null),
            $this->parseCategory($body['category'] ?? $query['category'] ?? null),
            self::parseSearch($body + $query)
        );
        return ['success' => true];
    }

    /**
     * Unread count for each saved bell filter (favourite chips). Body:
     * {user_id, filters: [{job_type, category, q, actor_id, actor_name, date_from, date_to}]}.
     */
    public function filterCounts(array $params = [], array $query = [], array $body = []): array
    {
        $userId = trim((string) ($body['user_id'] ?? $query['user_id'] ?? ''));
        if ($userId === '') {
            throw new HttpException(422, 'user_id is required');
        }
        $filters = $body['filters'] ?? null;
        if (!is_array($filters) || !array_is_list($filters) || count($filters) > self::MAX_FILTER_COUNTS) {
            throw new HttpException(422, 'filters must be a list of up to ' . self::MAX_FILTER_COUNTS);
        }

        $counts = [];
        foreach ($filters as $filter) {
            $filter = is_array($filter) ? $filter : [];
            $counts[] = $this->repo->countUnreadMatching($userId, [
                'job_types' => $this->parseJobTypes($filter['job_type'] ?? null),
                'category' => $this->parseCategory($filter['category'] ?? null),
                'search' => self::parseSearch($filter),
            ]);
        }

        return ['data' => $counts];
    }

    /**
     * Bell search inputs: q (text), actor_id and actor_name (comma lists or
     * arrays), date_from/date_to (YYYY-MM-DD). Invalid dates are rejected.
     *
     * @return array{q: string, actor_ids: list<string>, actor_names: list<string>, date_from: string, date_to: string}
     */
    public static function parseSearch(array $input): array
    {
        $list = static function (mixed $value, int $max, int $maxLength): array {
            $values = is_array($value) ? $value : explode(',', (string) ($value ?? ''));
            $out = [];
            foreach ($values as $item) {
                $item = trim(preg_replace('/\s+/', ' ', (string) $item) ?? '');
                if ($item !== '' && strlen($item) <= $maxLength) {
                    $out[] = $item;
                }
            }

            return array_slice(array_values(array_unique($out)), 0, $max);
        };
        $date = static function (mixed $value, string $field): string {
            $value = trim((string) ($value ?? ''));
            if ($value === '') {
                return '';
            }
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
                throw new HttpException(422, "$field must be a date (YYYY-MM-DD)");
            }

            return $value;
        };

        $from = $date($input['date_from'] ?? null, 'date_from');
        $to = $date($input['date_to'] ?? null, 'date_to');
        if ($from !== '' && $to !== '' && $from > $to) {
            [$from, $to] = [$to, $from];
        }
        $text = trim(preg_replace('/\s+/', ' ', (string) ($input['q'] ?? '')) ?? '');

        return [
            'q' => substr($text, 0, 100),
            'actor_ids' => array_values(array_filter(
                $list($input['actor_id'] ?? null, 20, 20),
                static fn (string $id): bool => preg_match('/^[A-Za-z0-9_-]+$/', $id) === 1
            )),
            'actor_names' => $list($input['actor_name'] ?? null, 20, 80),
            'date_from' => $from,
            'date_to' => $to,
        ];
    }

    /** @return list<string> */
    private function parseJobTypes(mixed $value): array
    {
        $values = is_array($value) ? $value : explode(',', (string) ($value ?? ''));
        $types = [];
        foreach ($values as $type) {
            $type = trim((string) $type);
            if ($type !== '' && preg_match('/^[a-z0-9_]{1,64}$/', $type) === 1) {
                $types[] = $type;
            }
        }

        return array_slice(array_values(array_unique($types)), 0, 20);
    }

    private function parseCategory(mixed $value): ?string
    {
        $category = strtolower(trim((string) ($value ?? '')));
        return in_array($category, ['alert', 'notification'], true) ? $category : null;
    }

    public function markByEntityRead(array $params = [], array $query = [], array $body = []): array
    {
        $userId = trim((string) ($body['user_id'] ?? ''));
        if ($userId === '') {
            throw new HttpException(422, 'user_id is required');
        }

        return $this->repo->markByEntityKey(
            $userId,
            isset($body['entity_type']) ? (string) $body['entity_type'] : null,
            isset($body['entity_id']) ? (string) $body['entity_id'] : null,
            isset($body['refno']) ? (string) $body['refno'] : null
        );
    }

    public function delete(array $params = [], array $query = [], array $body = []): array
    {
        $id = trim((string) ($params['id'] ?? ''));
        if ($id === '') {
            throw new HttpException(422, 'Notification id is required');
        }

        if (!$this->repo->delete($id)) {
            throw new HttpException(404, 'Notification not found');
        }

        return ['success' => true];
    }

    public function workflowDispatch(array $params = [], array $query = [], array $body = []): array
    {
        foreach (['title', 'message', 'type', 'action', 'status', 'entityType', 'entityId'] as $required) {
            if (trim((string) ($body[$required] ?? '')) === '') {
                throw new HttpException(422, sprintf('%s is required', $required));
            }
        }

        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        $authenticatedMainId = (int) ($claims['main_userid'] ?? 0);
        if ($authenticatedMainId > 0) {
            // The authenticated tenant is authoritative; client input must not
            // choose a different company for role-based notifications.
            $body['main_id'] = (string) $authenticatedMainId;
        }

        return [
            'data' => $this->repo->dispatchWorkflow($body),
        ];
    }

    public function scanInventoryAlerts(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? $query['main_id'] ?? 0);

        return [
            'data' => $this->repo->scanInventoryAlerts($mainId),
        ];
    }

    private function resolveMaxAgeDays(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return self::DEFAULT_MAX_AGE_DAYS;
        }

        $days = (int) $value;
        if ($days <= 0) {
            return null;
        }

        return min(365, max(1, $days));
    }
}
