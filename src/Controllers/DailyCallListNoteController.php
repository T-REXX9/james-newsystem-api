<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\DailyCallListNoteRepository;
use App\Support\Exceptions\HttpException;

final class DailyCallListNoteController
{
    public function __construct(private readonly DailyCallListNoteRepository $repo)
    {
    }

    public function index(array $params = [], array $query = [], array $body = []): array
    {
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        $mainId = (int) ($claims['main_userid'] ?? 0);
        if ($mainId <= 0) throw new HttpException(422, 'main_id is required');
        return ['notes' => array_values($this->repo->latestNotes($mainId))];
    }

    public function update(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($mainId <= 0) throw new HttpException(422, 'main_id is required');
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        $userId = (int) ($claims['sub'] ?? 0);

        $listKey = trim((string) ($body['list_key'] ?? ''));
        if (!in_array($listKey, DailyCallListNoteRepository::LIST_KEYS, true)) {
            throw new HttpException(422, 'list_key must be one of: ' . implode(', ', DailyCallListNoteRepository::LIST_KEYS));
        }
        if (!is_string($body['note'] ?? null)) {
            throw new HttpException(422, 'note must be text');
        }
        $note = trim(str_replace("\r\n", "\n", $body['note']));
        if ((function_exists('mb_strlen') ? mb_strlen($note, 'UTF-8') : strlen($note)) > DailyCallListNoteRepository::MAX_NOTE_LENGTH) {
            throw new HttpException(422, 'note must be ' . DailyCallListNoteRepository::MAX_NOTE_LENGTH . ' characters or fewer');
        }

        return $this->repo->saveNote($mainId, $listKey, $note, $userId);
    }
}
