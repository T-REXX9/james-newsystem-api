<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\MessengerInboxRepository;
use App\Support\Exceptions\HttpException;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * "Import past conversations": copies the Page's earlier Messenger history into
 * the inbox, one small batch per request. Read-only toward Facebook. Progress is
 * saved after each batch, so a stopped import continues where it left off.
 */
final class MessengerHistoryImporter
{
    private const BATCH_SIZE = 10;
    private const PAGE = 'Messenger Inbox';

    /** Messages this recent belong to the webhook, which marks them unread. */
    private const LIVE_MARGIN_SECONDS = 300;

    private const RATE_LIMIT_CODES = [4, 17, 32, 613, 80006];

    public function __construct(
        private readonly MessengerInboxRepository $repository,
        private readonly MessengerGraphClient $graph
    ) {
    }

    /** @return array<string, mixed>|null */
    public function status(): ?array
    {
        $import = $this->repository->latestImport();
        return $import === null ? null : $this->view($import);
    }

    /** Runs one batch: continues the unfinished import, or starts a new one. */
    public function step(int $mainId, int $userId): array
    {
        if (!$this->graph->isConfigured()) {
            throw new HttpException(409, 'Facebook is not connected yet. Set it up on the Facebook Connection page first.');
        }
        $this->repository->ensureTables();
        if (!$this->repository->lockImport()) {
            throw new HttpException(409, 'An import is already running in another window.');
        }
        try {
            $import = $this->repository->latestImport();
            if ($import === null || $import['status'] === 'done') {
                $import = $this->repository->createImport($userId, self::BATCH_SIZE);
                $this->audit($mainId, $userId, 'Start Conversation Import', $import);
            }
            return $this->view($this->runBatch($import, $mainId, $userId));
        } finally {
            $this->repository->unlockImport();
        }
    }

    private function runBatch(array $import, int $mainId, int $userId): array
    {
        $import['status'] = 'running';
        $import['last_error'] = null;
        try {
            $response = $this->graph->fetchConversationsPage((int) $import['batch_size'], $import['next_cursor']);
        } catch (HttpException $error) {
            return $this->stop($import, $error->getMessage(), $mainId, $userId);
        }

        $json = is_array($response['json']) ? $response['json'] : [];
        if ($response['status'] !== 200 || !is_array($json['data'] ?? null)) {
            $code = (int) ($json['error']['code'] ?? 0);
            if ($code === 100 && $import['next_cursor'] !== null) {
                // The saved position expired. Starting over is safe: stored messages are skipped.
                $import['next_cursor'] = null;
                $import['conversations_checked'] = 0;
                $import['conversations_skipped'] = 0;
                $this->repository->saveImport($import);
                return $import;
            }
            if (in_array($code, [1, 2], true) && (int) $import['batch_size'] > 1) {
                // Facebook found the batch too heavy; the next one is smaller.
                $import['batch_size'] = max(1, intdiv((int) $import['batch_size'], 3));
                $this->repository->saveImport($import);
                return $import;
            }
            return $this->stop($import, $this->plainError($response['status'], $code), $mainId, $userId);
        }

        $cutoff = gmdate('Y-m-d H:i:s', (int) strtotime($import['started_at'] . ' UTC') - self::LIVE_MARGIN_SECONDS);
        foreach ($json['data'] as $conversation) {
            $import['conversations_checked']++;
            $result = is_array($conversation) ? $this->store($conversation, $cutoff) : null;
            if ($result === null) {
                $import['conversations_skipped']++;
                continue;
            }
            $import['people_added'] += $result['new_person'] ? 1 : 0;
            $import['messages_added'] += $result['messages'];
        }

        // paging.next holds the token, so only the cursor is ever kept.
        $after = isset($json['paging']['next']) ? (string) ($json['paging']['cursors']['after'] ?? '') : '';
        $finished = $after === '' || $after === (string) $import['next_cursor'];
        $import['next_cursor'] = $finished ? null : $after;
        $import['status'] = $finished ? 'done' : 'running';
        $this->repository->saveImport($import);
        if ($finished) {
            $this->audit($mainId, $userId, 'Finish Conversation Import', $import);
        }
        return $import;
    }

    /** @return array{new_person:bool, messages:int}|null null when there is nobody or nothing to store */
    private function store(array $conversation, string $cutoff): ?array
    {
        $pageId = $this->graph->pageId();
        $psid = '';
        $name = null;
        foreach (($conversation['participants']['data'] ?? []) as $person) {
            if (is_array($person) && self::isPersonId($person['id'] ?? null, $pageId)) {
                $psid = (string) $person['id'];
                $name = self::shortName($person['name'] ?? null);
                break;
            }
        }

        $messages = [];
        foreach (($conversation['messages']['data'] ?? []) as $message) {
            $mid = is_array($message) ? trim((string) ($message['id'] ?? '')) : '';
            $sentAt = self::utc($message['created_time'] ?? null);
            $from = (string) ($message['from']['id'] ?? '');
            if ($mid === '' || strlen($mid) > 255 || preg_match('/[^\x21-\x7E]/', $mid) === 1 || $sentAt === null) {
                continue;
            }
            if ($psid === '' && self::isPersonId($from, $pageId)) {
                $psid = $from;
                $name = self::shortName($message['from']['name'] ?? null);
            }
            if ($sentAt >= $cutoff) {
                continue;
            }
            $text = trim((string) ($message['message'] ?? '')) !== '' ? (string) $message['message'] : null;
            $attachments = self::attachments($message['attachments']['data'] ?? null);
            if ($text === null && $attachments === null) {
                $attachments = [['type' => 'unsupported', 'url' => null]];
            }
            $messages[] = [
                'mid' => $mid,
                'direction' => $from === $pageId ? 'out' : 'in',
                'text' => $text,
                'attachments' => $attachments,
                'sent_at' => $sentAt,
            ];
        }
        // Facebook lists newest first; keep its order for messages in the same second.
        $messages = array_reverse($messages);
        usort($messages, static fn (array $a, array $b): int => $a['sent_at'] <=> $b['sent_at']);

        $updatedAt = self::utc($conversation['updated_time'] ?? null);
        if ($psid === '' || ($messages === [] && ($updatedAt === null || $updatedAt >= $cutoff))) {
            return null;
        }
        return $this->repository->importConversation($pageId, $psid, $name, $updatedAt, $messages);
    }

    private static function isPersonId(mixed $id, string $pageId): bool
    {
        return is_scalar($id) && (string) $id !== $pageId && preg_match('/^\d{1,40}$/', (string) $id) === 1;
    }

    private static function shortName(mixed $name): ?string
    {
        $name = is_string($name) ? trim($name) : '';
        return preg_match('/^.{1,191}/us', $name, $match) === 1 ? $match[0] : null;
    }

    private static function utc(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /** Links only; nothing is downloaded. @return list<array{type:string,url:?string}>|null */
    private static function attachments(mixed $items): ?array
    {
        $list = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $mime = (string) ($item['mime_type'] ?? '');
            [$type, $url] = match (true) {
                isset($item['image_data']) => ['image', $item['image_data']['url'] ?? null],
                isset($item['video_data']) => ['video', $item['video_data']['url'] ?? null],
                isset($item['file_url']) => [str_starts_with($mime, 'audio/') ? 'audio' : 'file', $item['file_url']],
                default => ['unsupported', null],
            };
            $list[] = ['type' => $type, 'url' => is_string($url) && preg_match('#^https://#i', $url) === 1 ? $url : null];
        }
        return $list === [] ? null : $list;
    }

    private function stop(array $import, string $message, int $mainId, int $userId): array
    {
        $import['status'] = 'stopped';
        $import['last_error'] = $message;
        $this->repository->saveImport($import);
        $this->audit($mainId, $userId, 'Stop Conversation Import', $import);
        return $import;
    }

    /** Facebook's own error text is not shown, so nothing private in it can leak. */
    private function plainError(int $status, int $code): string
    {
        return match (true) {
            $code === 190 => 'The Facebook token has expired or was removed. Save a new Page Access Token on the Facebook Connection page, then continue.',
            $code === 3 || $code === 10 || ($code >= 200 && $code <= 299) => 'The Facebook token is not allowed to read past conversations. It needs pages_messaging, pages_manage_metadata and pages_read_engagement.',
            $status === 429 || in_array($code, self::RATE_LIMIT_CODES, true) => 'Facebook asked us to slow down. Progress is saved. Wait about an hour, then continue.',
            default => 'Facebook could not return the conversations' . ($code > 0 ? " (error {$code})" : '') . '. Progress is saved. Try again later.',
        };
    }

    private function audit(int $mainId, int $userId, string $action, array $import): void
    {
        $detail = sprintf(
            '%d conversations checked, %d people added, %d messages added, %d skipped',
            $import['conversations_checked'],
            $import['people_added'],
            $import['messages_added'],
            $import['conversations_skipped']
        );
        if (($import['last_error'] ?? null) !== null) {
            $detail .= '. ' . $import['last_error'];
        }
        // No reference: an audit entry with one would also notify staff.
        $this->repository->audit($mainId, $userId, self::PAGE, $action, '', $detail);
    }

    private function view(array $import): array
    {
        return [
            'status' => (string) $import['status'],
            'conversations_checked' => (int) $import['conversations_checked'],
            'people_added' => (int) $import['people_added'],
            'messages_added' => (int) $import['messages_added'],
            'conversations_skipped' => (int) $import['conversations_skipped'],
            'error' => $import['last_error'] ?? null,
            'started_at' => str_replace(' ', 'T', (string) $import['started_at']) . 'Z',
        ];
    }
}
