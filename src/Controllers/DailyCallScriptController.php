<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\DailyCallScriptRepository;
use App\Support\Exceptions\HttpException;

final class DailyCallScriptController
{
    public function __construct(private readonly DailyCallScriptRepository $repo)
    {
    }

    public function index(array $params = [], array $query = [], array $body = []): array
    {
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        $mainId = (int) ($claims['main_userid'] ?? 0);
        if ($mainId <= 0) throw new HttpException(422, 'main_id is required');
        return ['scripts' => $this->repo->latestScripts($mainId)];
    }

    public function update(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($mainId <= 0) throw new HttpException(422, 'main_id is required');
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        $userId = (int) ($claims['sub'] ?? 0);

        $listKey = trim((string) ($body['list_key'] ?? ''));
        $colorKey = trim((string) ($body['color_key'] ?? ''));
        if (!DailyCallScriptRepository::isValidSlot($listKey, $colorKey)) {
            throw new HttpException(422, 'list_key and color_key must name a Daily Call script slot');
        }
        if (!is_string($body['script'] ?? null)) {
            throw new HttpException(422, 'script must be text');
        }
        $script = trim(str_replace("\r\n", "\n", $body['script']));
        if ((function_exists('mb_strlen') ? mb_strlen($script, 'UTF-8') : strlen($script)) > DailyCallScriptRepository::MAX_SCRIPT_LENGTH) {
            throw new HttpException(422, 'script must be ' . DailyCallScriptRepository::MAX_SCRIPT_LENGTH . ' characters or fewer');
        }

        return $this->repo->saveScript($mainId, $listKey, $colorKey, $script, $userId);
    }
}
