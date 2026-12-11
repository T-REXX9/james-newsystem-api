<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\PageActivityRepository;
use App\Support\Exceptions\HttpException;

final class PageActivityController
{
    public function __construct(private readonly PageActivityRepository $repo)
    {
    }

    public function recordVisit(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId] = $this->actor($body);
        $moduleId = $this->moduleId($body);
        $pageLabel = trim((string) ($body['page_label'] ?? ''));
        if (strlen($pageLabel) > 160) {
            throw new HttpException(422, 'page_label is too long');
        }
        $kind = (string) ($body['kind'] ?? 'open');
        if (!in_array($kind, ['open', 'print'], true)) {
            throw new HttpException(422, 'kind must be open or print');
        }

        return ['saved' => $this->repo->recordVisit($mainId, $userId, $moduleId, $pageLabel, $kind)];
    }

    public function heartbeat(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId] = $this->actor($body);
        $this->repo->recordActiveSlot($mainId, $userId, $this->moduleId($body));

        return ['saved' => true];
    }

    /** @return array{0:int,1:int} */
    private function actor(array $body): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $mainId = (int) ($claims['main_userid'] ?? 0);
        $userId = (int) ($claims['sub'] ?? 0);
        if ($mainId <= 0 || $userId <= 0) {
            throw new HttpException(401, 'Invalid session');
        }

        return [$mainId, $userId];
    }

    private function moduleId(array $body): string
    {
        $moduleId = trim((string) ($body['module_id'] ?? ''));
        if ($moduleId === '' || strlen($moduleId) > 120) {
            throw new HttpException(422, 'module_id is required (max 120 characters)');
        }

        return $moduleId;
    }
}
