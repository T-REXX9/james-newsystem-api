<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\MessengerInboxRepository;

/**
 * Turns a verified Messenger webhook payload into stored inbox messages.
 * - message            → customer message (direction "in")
 * - message.is_echo    → message the Page sent, from the system or from Facebook (direction "out")
 * - postback           → customer tapped a button; stored as an "in" message with the button title
 */
final class MessengerEventIngestor
{
    public function __construct(private readonly MessengerInboxRepository $repository)
    {
    }

    /** @return int number of newly stored messages */
    public function ingest(array $payload): int
    {
        if (($payload['object'] ?? '') !== 'page') {
            return 0;
        }
        $stored = 0;
        foreach (($payload['entry'] ?? []) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $pageId = (string) ($entry['id'] ?? '');
            foreach (($entry['messaging'] ?? []) as $event) {
                $message = is_array($event) ? $this->toMessage($pageId, $event) : null;
                if ($message !== null && $this->repository->recordMessage($message)) {
                    $stored++;
                }
            }
        }
        return $stored;
    }

    private function toMessage(string $pageId, array $event): ?array
    {
        $senderId = (string) ($event['sender']['id'] ?? '');
        $recipientId = (string) ($event['recipient']['id'] ?? '');
        $timestampMs = (int) ($event['timestamp'] ?? 0);
        $sentAt = gmdate('Y-m-d H:i:s', $timestampMs > 0 ? intdiv($timestampMs, 1000) : time());

        if (is_array($event['message'] ?? null)) {
            $message = $event['message'];
            $isEcho = !empty($message['is_echo']);
            $psid = $isEcho ? $recipientId : $senderId;
            $mid = (string) ($message['mid'] ?? '');
            $text = isset($message['text']) ? (string) $message['text'] : null;
            $attachments = $this->attachments($message['attachments'] ?? null);
            if ($psid === '' || $mid === '' || ($text === null && $attachments === null)) {
                return null;
            }
            return [
                'page_id' => $pageId !== '' ? $pageId : ($isEcho ? $senderId : $recipientId),
                'psid' => $psid,
                'mid' => $mid,
                'direction' => $isEcho ? 'out' : 'in',
                'text' => $text,
                'attachments' => $attachments,
                'sent_at' => $sentAt,
            ];
        }

        if (is_array($event['postback'] ?? null) && $senderId !== '') {
            $postback = $event['postback'];
            $title = trim((string) ($postback['title'] ?? $postback['payload'] ?? ''));
            if ($title === '') {
                return null;
            }
            $mid = (string) ($postback['mid'] ?? '');
            return [
                'page_id' => $pageId !== '' ? $pageId : $recipientId,
                'psid' => $senderId,
                'mid' => $mid !== '' ? $mid : 'postback:' . $senderId . ':' . $timestampMs,
                'direction' => 'in',
                'text' => $title,
                'attachments' => null,
                'sent_at' => $sentAt,
            ];
        }

        return null;
    }

    /** @return list<array{type:string,url:?string}>|null */
    private function attachments(mixed $attachments): ?array
    {
        if (!is_array($attachments) || $attachments === []) {
            return null;
        }
        $list = [];
        foreach ($attachments as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $url = $attachment['payload']['url'] ?? null;
            $list[] = [
                'type' => (string) ($attachment['type'] ?? 'file'),
                'url' => is_string($url) && preg_match('#^https://#i', $url) === 1 ? $url : null,
            ];
        }
        return $list === [] ? null : $list;
    }
}
