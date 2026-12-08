<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\CustomerMergeService;
use App\Support\Exceptions\HttpException;

final class CustomerMergeController
{
    public function __construct(private readonly CustomerMergeService $service)
    {
    }

    public function pairs(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId] = $this->authContext($body);
        return ['items' => $this->service->duplicatePairs($mainId)];
    }

    public function groups(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId] = $this->authContext($body);
        return ['items' => $this->service->duplicateGroups($mainId)];
    }

    public function describeGroup(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId] = $this->authContext($body);
        return $this->service->describeGroup($mainId, $this->sessionIds($body['session_ids'] ?? null));
    }

    public function dismissGroup(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId] = $this->authContext($body);
        $this->service->dismissGroup($mainId, $this->sessionIds($body['session_ids'] ?? null), $userId);
        return ['dismissed' => true];
    }

    public function mergeGroup(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId] = $this->authContext($body);
        return $this->service->mergeGroup(
            $mainId,
            (string) ($body['keep_session_id'] ?? ''),
            $this->sessionIds($body['merge_session_ids'] ?? null),
            (string) ($body['merge_reason'] ?? ''),
            $userId
        );
    }

    public function dismissPair(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId] = $this->authContext($body);
        $this->service->dismissPair($mainId, (string) ($body['session_a'] ?? ''), (string) ($body['session_b'] ?? ''), $userId);
        return ['dismissed' => true];
    }

    public function preview(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId] = $this->authContext($body);
        return $this->service->preview(
            $mainId,
            (string) ($body['survivor_session_id'] ?? ''),
            (string) ($body['duplicate_session_id'] ?? ''),
            (string) ($body['final_company_name'] ?? ''),
            (string) ($body['merge_reason'] ?? ''),
            $userId,
            (string) ($body['idempotency_key'] ?? ''),
            $this->fieldDecisions($body)
        );
    }

    public function execute(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId] = $this->authContext($body);
        return $this->service->execute(
            $mainId,
            (string) ($body['survivor_session_id'] ?? ''),
            (string) ($body['duplicate_session_id'] ?? ''),
            (string) ($body['final_company_name'] ?? ''),
            (string) ($body['merge_reason'] ?? ''),
            (string) ($body['confirmation'] ?? ''),
            (string) ($body['idempotency_key'] ?? ''),
            $userId,
            $this->fieldDecisions($body)
        );
    }

    /** @return array{0: int, 1: int} */
    private function authContext(array $body): array
    {
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        if ((string) ($claims['user_type'] ?? '') !== '1') {
            throw new HttpException(403, 'Only the Master User can perform this action');
        }
        $mainId = (int) ($claims['main_userid'] ?? 0);
        $userId = (int) ($claims['sub'] ?? 0);
        if ($mainId <= 0 || $userId <= 0) {
            throw new HttpException(403, 'An authenticated master account is required.');
        }

        return [$mainId, $userId];
    }

    /** @return array<int, string> */
    private function sessionIds(mixed $value): array
    {
        if (!is_array($value)) {
            throw new HttpException(422, 'A list of customers is required.');
        }
        return array_values(array_map(static fn ($id): string => (string) $id, array_filter($value, 'is_scalar')));
    }

    /** @return array<string, string> */
    private function fieldDecisions(array $body): array
    {
        $decisions = $body['field_decisions'] ?? [];
        if (!is_array($decisions)) {
            throw new HttpException(422, 'field_decisions must be an object.');
        }

        $normalized = [];
        foreach ($decisions as $field => $source) {
            if (!is_string($field) || !is_string($source)) {
                throw new HttpException(422, 'field_decisions must contain string values.');
            }
            if (!in_array($field, CustomerMergeService::decisionFields(), true)) {
                throw new HttpException(422, 'An unsupported merge field was supplied.');
            }
            if (!in_array($source, ['survivor', 'duplicate'], true)) {
                throw new HttpException(422, 'Each field decision must select survivor or duplicate.');
            }
            $normalized[$field] = $source;
        }

        ksort($normalized);
        return $normalized;
    }
}
