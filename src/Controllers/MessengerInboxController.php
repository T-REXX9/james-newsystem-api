<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\MessengerInboxRepository;
use App\Services\MessengerGraphClient;
use App\Support\Exceptions\HttpException;
use Throwable;

/**
 * Messenger Inbox: staff read Facebook Page conversations and reply from the system.
 */
final class MessengerInboxController
{
    public const MAX_TEXT_LENGTH = 2000;
    private const REPLY_WINDOW_SECONDS = 86400;
    private const PROFILE_LOOKUPS_PER_REQUEST = 5;
    private const LIST_LIMIT = 300;
    private const MAX_LIST_LIMIT = 10000;

    public function __construct(
        private readonly MessengerInboxRepository $repository,
        private readonly MessengerGraphClient $graph
    ) {
    }

    public function conversations(array $params = [], array $query = [], array $body = []): array
    {
        $connected = $this->graph->isConfigured();
        if ($connected) {
            $this->fillMissingProfiles();
        }
        $limit = min(self::MAX_LIST_LIMIT, max(1, (int) ($query['limit'] ?? self::LIST_LIMIT)));
        $rows = $this->repository->listConversations((string) ($query['search'] ?? ''), $limit + 1);
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        return [
            'connected' => $connected,
            'has_more' => $hasMore,
            'conversations' => array_map(fn (array $row): array => $this->conversationView($row), $rows),
        ];
    }

    public function messages(array $params = [], array $query = [], array $body = []): array
    {
        $conversation = $this->requireConversation($params);
        $rows = $this->repository->listMessages((int) $conversation['id'], max(0, (int) ($query['after_id'] ?? 0)));
        return [
            'conversation' => $this->conversationView($conversation),
            'messages' => array_map(fn (array $row): array => $this->messageView($row), $rows),
        ];
    }

    public function send(array $params = [], array $query = [], array $body = []): array
    {
        $conversation = $this->requireConversation($params);
        $text = trim((string) ($body['text'] ?? ''));
        if ($text === '') {
            throw new HttpException(422, 'Type a message first.');
        }
        $length = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
        if ($length > self::MAX_TEXT_LENGTH) {
            throw new HttpException(422, 'Messages can be up to ' . self::MAX_TEXT_LENGTH . ' characters.');
        }
        if (!$this->canReply($conversation)) {
            throw new HttpException(422, 'Facebook only allows replies within 24 hours of the customer\'s last message.');
        }

        $mid = $this->graph->sendText((string) $conversation['psid'], $text);
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        $userId = (int) ($claims['sub'] ?? 0);
        $staffName = $this->repository->staffName($userId);
        $stored = $this->repository->recordMessage([
            'page_id' => (string) $conversation['page_id'],
            'psid' => (string) $conversation['psid'],
            'mid' => $mid,
            'direction' => 'out',
            'text' => $text,
            'attachments' => null,
            'sent_at' => gmdate('Y-m-d H:i:s'),
            'sent_by_user_id' => $userId > 0 ? $userId : null,
            'sent_by_name' => $staffName,
        ]);
        if (!$stored) {
            // Meta's echo of this reply arrived first; keep who sent it.
            $this->repository->setSender($mid, $userId > 0 ? $userId : null, $staffName);
        }
        $this->repository->markRead((int) $conversation['id']);

        return ['sent' => true];
    }

    public function markRead(array $params = [], array $query = [], array $body = []): array
    {
        $conversation = $this->requireConversation($params);
        $this->repository->markRead((int) $conversation['id']);
        return ['read' => true];
    }

    /** Facebook profiles linked to one customer (Customer Database). */
    public function customerProfiles(array $params = [], array $query = [], array $body = []): array
    {
        [$customerId] = $this->requireCustomer($params, (int) ($query['main_id'] ?? 0));
        return ['profiles' => array_map(fn (array $row): array => $this->conversationView($row), $this->repository->conversationsForCustomer($customerId))];
    }

    public function linkCustomer(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        [$customerId, $customerName] = $this->requireCustomer($params, $mainId);
        $conversation = $this->requireConversation(['conversationId' => $body['conversation_id'] ?? 0]);
        $linked = $this->repository->linkCustomer((int) $conversation['id'], $customerId);
        if (!$linked) {
            $current = $this->requireConversation(['conversationId' => $conversation['id']]);
            if ((string) $current['linked_customer_id'] !== $customerId) {
                throw new HttpException(409, 'This Facebook profile is already linked to '
                    . (MessengerInboxRepository::linkedCustomerName($current) ?? 'another customer') . '. Remove it there first.');
            }
        } else {
            $this->repository->audit($mainId, (int) ($body['user_id'] ?? 0), 'Customer Database', 'Link Facebook Profile', $customerId,
                'Linked Facebook profile "' . self::facebookName($conversation) . '" to ' . $customerName);
        }
        return $this->customerProfiles($params, ['main_id' => $mainId]);
    }

    public function unlinkCustomer(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        [$customerId, $customerName] = $this->requireCustomer($params, $mainId);
        $conversation = $this->requireConversation($params);
        if ($this->repository->unlinkCustomer((int) $conversation['id'], $customerId)) {
            $this->repository->audit($mainId, (int) ($body['user_id'] ?? 0), 'Customer Database', 'Remove Facebook Profile', $customerId,
                'Removed Facebook profile "' . self::facebookName($conversation) . '" from ' . $customerName);
        }
        return $this->customerProfiles($params, ['main_id' => $mainId]);
    }

    private static function facebookName(array $conversation): string
    {
        $name = trim((string) ($conversation['customer_name'] ?? ''));
        return $name !== '' ? $name : 'Facebook customer';
    }

    /** @return array{0:string, 1:string} customer id and name */
    private function requireCustomer(array $params, int $mainId): array
    {
        $customerId = trim((string) ($params['sessionId'] ?? ''));
        $name = $customerId !== '' ? $this->repository->customerName($mainId, $customerId) : null;
        if ($name === null) {
            throw new HttpException(404, 'Customer not found.');
        }
        return [$customerId, $name];
    }

    private function requireConversation(array $params): array
    {
        $id = (int) ($params['conversationId'] ?? 0);
        $conversation = $id > 0 ? $this->repository->getConversation($id) : null;
        if ($conversation === null) {
            throw new HttpException(404, 'Conversation not found.');
        }
        return $conversation;
    }

    private function canReply(array $conversation): bool
    {
        $last = (string) ($conversation['last_customer_message_at'] ?? '');
        if ($last === '') {
            return false;
        }
        $lastTime = strtotime($last . ' UTC');
        return $lastTime !== false && (time() - $lastTime) < self::REPLY_WINDOW_SECONDS;
    }

    private function fillMissingProfiles(): void
    {
        foreach ($this->repository->conversationsMissingProfile(self::PROFILE_LOOKUPS_PER_REQUEST) as $row) {
            try {
                $profile = $this->graph->fetchProfile((string) $row['psid']);
            } catch (Throwable) {
                $profile = null;
            }
            $this->repository->saveProfile((int) $row['id'], $profile['name'] ?? null, $profile['profile_pic'] ?? null);
        }
    }

    private static function isoUtc(?string $value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : str_replace(' ', 'T', $value) . 'Z';
    }

    private function conversationView(array $row): array
    {
        $lastCustomer = self::isoUtc($row['last_customer_message_at'] ?? null);
        return [
            'id' => (int) $row['id'],
            'customer_name' => $row['customer_name'] !== null && $row['customer_name'] !== '' ? (string) $row['customer_name'] : null,
            'linked_customer_name' => MessengerInboxRepository::linkedCustomerName($row),
            'profile_pic' => $row['profile_pic'] ?? null,
            'last_message_text' => (string) ($row['last_message_text'] ?? ''),
            'last_message_at' => self::isoUtc($row['last_message_at'] ?? null),
            'last_customer_message_at' => $lastCustomer,
            'reply_window_ends_at' => $lastCustomer !== null
                ? gmdate('Y-m-d\TH:i:s\Z', (int) strtotime((string) $row['last_customer_message_at'] . ' UTC') + self::REPLY_WINDOW_SECONDS)
                : null,
            'unread_count' => (int) ($row['unread_count'] ?? 0),
        ];
    }

    private function messageView(array $row): array
    {
        $attachments = json_decode((string) ($row['attachments'] ?? ''), true);
        return [
            'id' => (int) $row['id'],
            'direction' => (string) $row['direction'] === 'out' ? 'out' : 'in',
            'text' => $row['message_text'] !== null ? (string) $row['message_text'] : null,
            'attachments' => is_array($attachments) ? $attachments : [],
            'sent_at' => self::isoUtc($row['sent_at'] ?? null),
            'sent_by_name' => $row['sent_by_name'] ?? null,
        ];
    }
}
