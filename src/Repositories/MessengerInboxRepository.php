<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use PDO;
use PDOException;

/**
 * Messenger Inbox storage. Conversations are one per Facebook Page + customer
 * (PSID). Messages are keyed by Meta's message id (mid), so webhook retries and
 * the echo of a reply sent from the system are never stored twice.
 * All times are UTC 'Y-m-d H:i:s'.
 */
final class MessengerInboxRepository
{
    private static bool $tablesReady = false;

    public function __construct(private readonly Database $db)
    {
    }

    public function ensureTables(): void
    {
        if (self::$tablesReady) {
            return;
        }
        $pdo = $this->db->pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            // Migration 103 creates these; this covers databases that skipped it.
            $sql = (string) @file_get_contents(dirname(__DIR__, 2) . '/migrations/103_messenger_inbox.sql');
            foreach (preg_split('/;\s*\n/', $sql) ?: [] as $statement) {
                $statement = trim(preg_replace('/^--.*$/m', '', $statement) ?? '');
                if ($statement !== '') {
                    $pdo->exec($statement);
                }
            }
        }
        self::$tablesReady = true;
    }

    /**
     * Stores one message. Returns false when this mid is already stored.
     *
     * @param array{page_id:string,psid:string,mid:string,direction:string,text:?string,attachments:?array,sent_at:string,sent_by_user_id?:?int,sent_by_name?:?string} $message
     */
    public function recordMessage(array $message): bool
    {
        $this->ensureTables();
        $pdo = $this->db->pdo();
        if ($this->messageExists($message['mid'])) {
            return false;
        }

        $conversationId = $this->conversationIdFor($message['page_id'], $message['psid']);
        $attachments = $message['attachments'] ? json_encode($message['attachments'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : null;
        try {
            $pdo->prepare(
                'INSERT INTO messenger_messages
                    (conversation_id, mid, direction, message_text, attachments, sent_at, sent_by_user_id, sent_by_name, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $conversationId,
                $message['mid'],
                $message['direction'],
                $message['text'],
                $attachments,
                $message['sent_at'],
                $message['sent_by_user_id'] ?? null,
                $message['sent_by_name'] ?? null,
                gmdate('Y-m-d H:i:s'),
            ]);
        } catch (PDOException $error) {
            if ($this->messageExists($message['mid'])) {
                return false; // Stored by a parallel request (webhook retry or echo).
            }
            throw $error;
        }

        $preview = $this->preview($message['text'], $message['attachments']);
        $pdo->prepare(
            'UPDATE messenger_conversations
                SET last_message_text = ?, last_message_at = ?
              WHERE id = ? AND (last_message_at IS NULL OR last_message_at <= ?)'
        )->execute([$preview, $message['sent_at'], $conversationId, $message['sent_at']]);

        if ($message['direction'] === 'in') {
            $pdo->prepare(
                'UPDATE messenger_conversations
                    SET unread_count = unread_count + 1,
                        last_customer_message_at = CASE
                            WHEN last_customer_message_at IS NULL OR last_customer_message_at < ? THEN ?
                            ELSE last_customer_message_at END
                  WHERE id = ?'
            )->execute([$message['sent_at'], $message['sent_at'], $conversationId]);
        }

        return true;
    }

    /** @return list<array<string, mixed>> */
    public function listConversations(string $search = ''): array
    {
        $this->ensureTables();
        $sql = 'SELECT id, page_id, psid, customer_name, profile_pic, last_message_text, last_message_at,
                       last_customer_message_at, unread_count
                  FROM messenger_conversations';
        $params = [];
        $search = trim($search);
        if ($search !== '') {
            $sql .= ' WHERE customer_name LIKE ? OR last_message_text LIKE ?';
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $params = [$like, $like];
        }
        $sql .= ' ORDER BY last_message_at DESC, id DESC LIMIT 300';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function getConversation(int $id): ?array
    {
        $this->ensureTables();
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, page_id, psid, customer_name, profile_pic, last_message_text, last_message_at,
                    last_customer_message_at, unread_count
               FROM messenger_conversations WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * Latest 500 messages oldest-first, or only the ones after $afterId (for polling).
     *
     * @return list<array<string, mixed>>
     */
    public function listMessages(int $conversationId, int $afterId = 0): array
    {
        $this->ensureTables();
        $columns = 'id, mid, direction, message_text, attachments, sent_at, sent_by_name';
        if ($afterId > 0) {
            $stmt = $this->db->pdo()->prepare(
                "SELECT {$columns} FROM messenger_messages WHERE conversation_id = ? AND id > ? ORDER BY sent_at ASC, id ASC LIMIT 500"
            );
            $stmt->execute([$conversationId, $afterId]);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT {$columns} FROM messenger_messages WHERE conversation_id = ? ORDER BY sent_at DESC, id DESC LIMIT 500"
        );
        $stmt->execute([$conversationId]);
        return array_reverse($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Records who sent a reply when Meta's echo of it was stored first. */
    public function setSender(string $mid, ?int $userId, ?string $name): void
    {
        $this->ensureTables();
        $this->db->pdo()->prepare(
            'UPDATE messenger_messages SET sent_by_user_id = ?, sent_by_name = ? WHERE mid = ? AND sent_by_user_id IS NULL'
        )->execute([$userId, $name, $mid]);
    }

    public function markRead(int $conversationId): void
    {
        $this->ensureTables();
        $this->db->pdo()->prepare('UPDATE messenger_conversations SET unread_count = 0 WHERE id = ?')->execute([$conversationId]);
    }

    /** @return list<array{id:int|string,psid:string}> */
    public function conversationsMissingProfile(int $limit): array
    {
        $this->ensureTables();
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, psid FROM messenger_conversations
              WHERE customer_name IS NULL AND (profile_checked_at IS NULL OR profile_checked_at < ?)
              ORDER BY last_message_at DESC LIMIT ' . max(1, $limit)
        );
        $stmt->execute([gmdate('Y-m-d H:i:s', time() - 86400)]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function saveProfile(int $conversationId, ?string $name, ?string $profilePic): void
    {
        $this->ensureTables();
        $this->db->pdo()->prepare(
            'UPDATE messenger_conversations
                SET customer_name = COALESCE(?, customer_name), profile_pic = COALESCE(?, profile_pic), profile_checked_at = ?
              WHERE id = ?'
        )->execute([$name, $profilePic, gmdate('Y-m-d H:i:s'), $conversationId]);
    }

    public function staffName(int $userId): ?string
    {
        if ($userId <= 0) {
            return null;
        }
        try {
            $stmt = $this->db->pdo()->prepare(
                "SELECT TRIM(CONCAT(COALESCE(lfname, ''), ' ', COALESCE(llname, ''))) AS full_name FROM tblaccount WHERE lid = ? LIMIT 1"
            );
            $stmt->execute([$userId]);
            $name = trim((string) ($stmt->fetchColumn() ?: ''));
            return $name !== '' ? $name : null;
        } catch (PDOException) {
            return null;
        }
    }

    private function messageExists(string $mid): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM messenger_messages WHERE mid = ? LIMIT 1');
        $stmt->execute([$mid]);
        return $stmt->fetchColumn() !== false;
    }

    private function conversationIdFor(string $pageId, string $psid): int
    {
        $pdo = $this->db->pdo();
        $select = $pdo->prepare('SELECT id FROM messenger_conversations WHERE page_id = ? AND psid = ? LIMIT 1');
        $select->execute([$pageId, $psid]);
        $id = $select->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }
        try {
            $pdo->prepare('INSERT INTO messenger_conversations (page_id, psid, unread_count, created_at) VALUES (?, ?, 0, ?)')
                ->execute([$pageId, $psid, gmdate('Y-m-d H:i:s')]);
            return (int) $pdo->lastInsertId();
        } catch (PDOException $error) {
            $select->execute([$pageId, $psid]);
            $id = $select->fetchColumn();
            if ($id === false) {
                throw $error;
            }
            return (int) $id;
        }
    }

    private function preview(?string $text, ?array $attachments): string
    {
        $text = trim((string) $text);
        if ($text !== '') {
            return function_exists('mb_substr') ? mb_substr($text, 0, 300) : substr($text, 0, 300);
        }
        $type = (string) ($attachments[0]['type'] ?? '');
        return match ($type) {
            'image' => '[Photo]',
            'video' => '[Video]',
            'audio' => '[Voice message]',
            'file' => '[File]',
            '' => '',
            default => '[Attachment]',
        };
    }
}
