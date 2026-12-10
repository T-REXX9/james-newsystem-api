<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Response;
use App\Repositories\DailyCallQaRepository;
use App\Support\DailyCallQaAttachmentStore;
use App\Support\Exceptions\HttpException;

final class DailyCallQaController
{
    public function __construct(
        private readonly DailyCallQaRepository $repo,
        private readonly DailyCallQaAttachmentStore $attachments = new DailyCallQaAttachmentStore()
    ) {
    }

    /** Any signed-in user: the playbook with the viewer's own read marks. */
    public function index(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId] = $this->scope($body, false);
        return ['folders' => $this->repo->playbook($mainId, $userId)];
    }

    /** Any signed-in user marks the current version of a subject as read. */
    public function markRead(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId] = $this->scope($body, false);
        if ($userId <= 0) throw new HttpException(422, 'user is required');
        return $this->repo->markRead($mainId, $this->id($params, 'subjectId'), $userId);
    }

    public function progress(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId] = $this->scope($body, true);
        return ['staff' => $this->repo->progress($mainId)];
    }

    public function createFolder(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId] = $this->scope($body, true);
        return $this->repo->createFolder($mainId, $this->text($body, 'name', 'Folder name', DailyCallQaRepository::MAX_FOLDER_NAME_LENGTH), $userId);
    }

    public function updateFolder(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId] = $this->scope($body, true);
        $folderId = $this->id($params, 'folderId');
        $this->repo->renameFolder($mainId, $folderId, $this->text($body, 'name', 'Folder name', DailyCallQaRepository::MAX_FOLDER_NAME_LENGTH));
        return ['id' => $folderId];
    }

    public function deleteFolder(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId] = $this->scope($body, true);
        $folderId = $this->id($params, 'folderId');
        $this->repo->deleteFolder($mainId, $folderId);
        return ['id' => $folderId];
    }

    public function moveFolder(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId] = $this->scope($body, true);
        $folderId = $this->id($params, 'folderId');
        $this->repo->moveFolder($mainId, $folderId, $this->direction($body));
        return ['id' => $folderId];
    }

    public function createSubject(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId] = $this->scope($body, true);
        $folderId = (int) ($body['folder_id'] ?? 0);
        if ($folderId <= 0) throw new HttpException(422, 'folder_id is required');
        return $this->repo->createSubject(
            $mainId,
            $folderId,
            $this->text($body, 'question', 'Question', DailyCallQaRepository::MAX_QUESTION_LENGTH),
            $this->text($body, 'answer', 'Answer', DailyCallQaRepository::MAX_ANSWER_LENGTH),
            $this->attachmentList($mainId, $body),
            $userId,
        );
    }

    public function updateSubject(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId] = $this->scope($body, true);
        return $this->repo->updateSubject(
            $mainId,
            $this->id($params, 'subjectId'),
            $this->text($body, 'question', 'Question', DailyCallQaRepository::MAX_QUESTION_LENGTH),
            $this->text($body, 'answer', 'Answer', DailyCallQaRepository::MAX_ANSWER_LENGTH),
            $this->attachmentList($mainId, $body),
            $userId,
        );
    }

    public function deleteSubject(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId] = $this->scope($body, true);
        $subjectId = $this->id($params, 'subjectId');
        $this->repo->deleteSubject($mainId, $subjectId);
        return ['id' => $subjectId];
    }

    public function moveSubject(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId] = $this->scope($body, true);
        $subjectId = $this->id($params, 'subjectId');
        $this->repo->moveSubject($mainId, $subjectId, $this->direction($body));
        return ['id' => $subjectId];
    }

    /** Master user starts a chunked upload of a picture, video or PDF. */
    public function createUpload(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId] = $this->scope($body, true);
        return $this->attachments->createSession(
            $mainId,
            trim((string) ($body['filename'] ?? '')),
            trim((string) ($body['mime'] ?? '')),
            (int) ($body['bytes'] ?? 0)
        );
    }

    public function appendChunk(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId] = $this->scope($body, true);
        $chunk = $body['__raw_body'] ?? null;
        if (!is_string($chunk) || $chunk === '') throw new HttpException(422, 'Chunk body is required');
        return $this->attachments->appendChunk($mainId, trim((string) ($params['uploadId'] ?? '')), $chunk);
    }

    public function discardUpload(array $params = [], array $query = [], array $body = []): array
    {
        $this->scope($body, true);
        $this->attachments->discard(trim((string) ($params['uploadId'] ?? '')));
        return ['discarded' => true];
    }

    /** Any signed-in user of the account streams a file saved on one of its live subjects. */
    public function download(array $params = [], array $query = [], array $body = []): ?array
    {
        [$mainId] = $this->scope($body, false);
        $file = $this->attachments->resolveForDownload($mainId, trim((string) ($params['filename'] ?? '')));
        if (!$this->repo->hasAttachment($mainId, $file['filename'])) {
            throw new HttpException(404, 'Attachment was not found.');
        }

        $bytes = filesize($file['path']);
        $handle = $bytes === false ? false : fopen($file['path'], 'rb');
        if ($handle === false) throw new HttpException(500, 'Unable to read attachment.');
        if (function_exists('set_time_limit')) @set_time_limit(0);

        http_response_code(200);
        header('Content-Type: ' . $file['mime']);
        header('Content-Length: ' . (string) $bytes);
        header('Content-Disposition: inline; filename="' . $file['filename'] . '"');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        Response::flush();
        try {
            while (!feof($handle)) {
                $chunk = fread($handle, 1024 * 64);
                if ($chunk === false || $chunk === '') break;
                echo $chunk;
                Response::flush();
            }
        } finally {
            fclose($handle);
        }
        return null;
    }

    /**
     * Attachments sent with a subject save: each must be a finished upload of this
     * account. Omitted means none.
     *
     * @return list<array{filename: string, name: string, mime: string, bytes: int}>
     */
    private function attachmentList(int $mainId, array $body): array
    {
        $raw = $body['attachments'] ?? [];
        if (!is_array($raw) || !array_is_list($raw)) throw new HttpException(422, 'attachments must be a list');
        if (count($raw) > DailyCallQaRepository::MAX_ATTACHMENTS) {
            throw new HttpException(422, 'Only ' . DailyCallQaRepository::MAX_ATTACHMENTS . ' files can be attached to one question.');
        }
        $list = [];
        $seen = [];
        foreach ($raw as $item) {
            if (!is_array($item)) throw new HttpException(422, 'Invalid attachment');
            $described = $this->attachments->describe($mainId, (string) ($item['filename'] ?? ''), (string) ($item['name'] ?? ''));
            if (isset($seen[$described['filename']])) continue;
            $seen[$described['filename']] = true;
            $list[] = $described;
        }
        return $list;
    }

    /**
     * Master routes get main_id from $requireMasterUser; reader routes take it from the verified claims.
     *
     * @return array{0: int, 1: int}
     */
    private function scope(array $body, bool $isMasterRoute): array
    {
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        $mainId = $isMasterRoute ? (int) ($body['main_id'] ?? 0) : (int) ($claims['main_userid'] ?? 0);
        if ($mainId <= 0) throw new HttpException(422, 'main_id is required');
        return [$mainId, (int) ($claims['sub'] ?? 0)];
    }

    private function id(array $params, string $key): int
    {
        $id = (int) ($params[$key] ?? 0);
        if ($id <= 0) throw new HttpException(422, "{$key} is required");
        return $id;
    }

    private function direction(array $body): string
    {
        $direction = (string) ($body['direction'] ?? '');
        if ($direction !== 'up' && $direction !== 'down') throw new HttpException(422, "direction must be 'up' or 'down'");
        return $direction;
    }

    private function text(array $body, string $key, string $label, int $maxLength): string
    {
        if (!is_string($body[$key] ?? null)) throw new HttpException(422, "{$label} must be text");
        $value = trim(str_replace("\r\n", "\n", $body[$key]));
        if ($value === '') throw new HttpException(422, "{$label} is required");
        $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
        if ($length > $maxLength) throw new HttpException(422, "{$label} must be {$maxLength} characters or fewer");
        return $value;
    }
}
