<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Support\AuditTrailWriter;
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
            // Migrations 103, 105 and 106 create these; this covers databases that skipped them.
            foreach (['103_messenger_inbox.sql', '106_messenger_imports.sql'] as $file) {
                $sql = (string) @file_get_contents(dirname(__DIR__, 2) . '/migrations/' . $file);
                foreach (preg_split('/;\s*\n/', $sql) ?: [] as $statement) {
                    $statement = trim(preg_replace('/^--.*$/m', '', $statement) ?? '');
                    if ($statement !== '') {
                        $pdo->exec($statement);
                    }
                }
            }
            $hasLink = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messenger_conversations' AND COLUMN_NAME = 'customer_id'")->fetchColumn();
            if ((int) $hasLink === 0) {
                $pdo->exec('ALTER TABLE messenger_conversations
                    ADD COLUMN customer_id VARCHAR(50) CHARACTER SET latin1 COLLATE latin1_swedish_ci NULL,
                    ADD KEY idx_messenger_customer (customer_id)');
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

    /** Conversation columns plus the linked customer; a customer in the Recycle Bin counts as not linked. */
    private const CONVERSATION_SELECT = 'SELECT c.id, c.page_id, c.psid, c.customer_name, c.profile_pic, c.last_message_text,
                       c.last_message_at, c.last_customer_message_at, c.unread_count,
                       p.lsessionid AS linked_customer_id, p.lcompany AS linked_company, p.lfname AS linked_fname, p.llname AS linked_lname
                  FROM messenger_conversations c
                  LEFT JOIN tblpatient p ON p.lsessionid = c.customer_id AND COALESCE(p.ldeleted, 0) = 0';

    /**
     * Search covers the linked customer, the Facebook name and every stored message; each word must match.
     *
     * @return list<array<string, mixed>>
     */
    public function listConversations(string $search = '', int $limit = 300): array
    {
        $this->ensureTables();
        $sql = self::CONVERSATION_SELECT;
        $params = [];
        $conditions = [];
        foreach (preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            // The cast lets an emoji or Chinese word be compared with the latin1 company name.
            $conditions[] = '(c.customer_name LIKE ? OR CAST(p.lcompany AS CHAR) LIKE ? OR c.last_message_text LIKE ? OR EXISTS (
                SELECT 1 FROM messenger_messages m
                 WHERE m.conversation_id = c.id AND m.message_text LIKE ?))';
            $like = '%' . addcslashes($word, '%_\\') . '%';
            array_push($params, $like, $like, $like, $like);
        }
        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }
        $sql .= ' ORDER BY c.last_message_at DESC, c.id DESC LIMIT ' . max(1, $limit);
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, mixed>|null */
    public function getConversation(int $id): ?array
    {
        $this->ensureTables();
        $stmt = $this->db->pdo()->prepare(self::CONVERSATION_SELECT . ' WHERE c.id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string, mixed>> Facebook profiles linked to one customer */
    public function conversationsForCustomer(string $customerId): array
    {
        $this->ensureTables();
        $stmt = $this->db->pdo()->prepare(self::CONVERSATION_SELECT . ' WHERE p.lsessionid = ? ORDER BY c.last_message_at DESC, c.id DESC');
        $stmt->execute([$customerId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function linkedCustomerName(array $row): ?string
    {
        if (($row['linked_customer_id'] ?? null) === null) {
            return null;
        }
        $company = trim((string) ($row['linked_company'] ?? ''));
        $person = trim((string) ($row['linked_fname'] ?? '') . ' ' . (string) ($row['linked_lname'] ?? ''));
        return $company !== '' ? $company : ($person !== '' ? $person : null);
    }

    /** @return string|null the customer's name, or null when this account has no such customer */
    public function customerName(int $mainId, string $customerId): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT lsessionid AS linked_customer_id, lcompany AS linked_company, lfname AS linked_fname, llname AS linked_lname
               FROM tblpatient WHERE lmain_id = ? AND lsessionid = ? AND COALESCE(ldeleted, 0) = 0 LIMIT 1'
        );
        $stmt->execute([$mainId, $customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? (self::linkedCustomerName($row) ?? 'Customer') : null;
    }

    /** Links only a free profile, so two staff linking at once cannot take it from each other. */
    public function linkCustomer(int $conversationId, string $customerId): bool
    {
        $this->ensureTables();
        $stmt = $this->db->pdo()->prepare(
            'UPDATE messenger_conversations SET customer_id = ?
              WHERE id = ? AND (customer_id IS NULL OR NOT EXISTS (
                    SELECT 1 FROM tblpatient p WHERE p.lsessionid = messenger_conversations.customer_id AND COALESCE(p.ldeleted, 0) = 0))'
        );
        $stmt->execute([$customerId, $conversationId]);
        return $stmt->rowCount() === 1;
    }

    public function unlinkCustomer(int $conversationId, string $customerId): bool
    {
        $this->ensureTables();
        $stmt = $this->db->pdo()->prepare('UPDATE messenger_conversations SET customer_id = NULL WHERE id = ? AND customer_id = ?');
        $stmt->execute([$conversationId, $customerId]);
        return $stmt->rowCount() === 1;
    }

    public function audit(int $mainId, int $userId, string $page, string $action, string $reference, string $detail): void
    {
        // The audit columns are latin1; emoji in a Facebook name must not lose the entry.
        $detail = preg_replace('/[^\x{0020}-\x{007E}\x{00A0}-\x{00FF}]+/u', '?', $detail) ?? 'Name could not be read';
        (new AuditTrailWriter($this->db->pdo()))->write($mainId, $userId, $page, $action, $reference, $detail);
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

    /**
     * Stores one past conversation from the import. History never becomes unread,
     * and newer data, names and customer links already stored are kept.
     *
     * @param list<array{mid:string,direction:string,text:?string,attachments:?array,sent_at:string}> $messages oldest first
     * @return array{new_person:bool, messages:int}
     */
    public function importConversation(string $pageId, string $psid, ?string $name, ?string $lastMessageAt, array $messages): array
    {
        $this->ensureTables();
        $pdo = $this->db->pdo();
        $known = $pdo->prepare('SELECT 1 FROM messenger_conversations WHERE page_id = ? AND psid = ? LIMIT 1');
        $known->execute([$pageId, $psid]);
        $newPerson = $known->fetchColumn() === false;
        $conversationId = $this->conversationIdFor($pageId, $psid);
        if ($name !== null) {
            $pdo->prepare('UPDATE messenger_conversations SET customer_name = COALESCE(customer_name, ?) WHERE id = ?')->execute([$name, $conversationId]);
        }

        $mids = array_column($messages, 'mid');
        $insert = $pdo->prepare(
            'INSERT INTO messenger_messages (conversation_id, mid, direction, message_text, attachments, sent_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $added = 0;
        foreach ($messages as $message) {
            if ($this->messageExists($message['mid']) || $this->sameMessageStored($conversationId, $message, $mids)) {
                continue;
            }
            $attachments = $message['attachments'] ? json_encode($message['attachments'], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) : null;
            try {
                $insert->execute([$conversationId, $message['mid'], $message['direction'], $message['text'], $attachments, $message['sent_at'], gmdate('Y-m-d H:i:s')]);
                $added++;
            } catch (PDOException $error) {
                if (!$this->messageExists($message['mid'])) {
                    throw $error; // Otherwise the webhook stored it a moment ago.
                }
            }
        }

        $newest = $messages !== [] ? $messages[count($messages) - 1] : null;
        if ($newest !== null) {
            $pdo->prepare(
                'UPDATE messenger_conversations SET last_message_text = ?, last_message_at = ?
                  WHERE id = ? AND (last_message_at IS NULL OR last_message_at < ?)'
            )->execute([$this->preview($newest['text'], $newest['attachments']), $newest['sent_at'], $conversationId, $newest['sent_at']]);
        } elseif ($lastMessageAt !== null) {
            $pdo->prepare('UPDATE messenger_conversations SET last_message_at = ? WHERE id = ? AND last_message_at IS NULL')
                ->execute([$lastMessageAt, $conversationId]);
        }
        $customerTimes = array_column(array_filter($messages, static fn (array $m): bool => $m['direction'] === 'in'), 'sent_at');
        if ($customerTimes !== []) {
            $pdo->prepare(
                'UPDATE messenger_conversations SET last_customer_message_at = ?
                  WHERE id = ? AND (last_customer_message_at IS NULL OR last_customer_message_at < ?)'
            )->execute([max($customerTimes), $conversationId, max($customerTimes)]);
        }
        return ['new_person' => $newPerson, 'messages' => $added];
    }

    /**
     * Second guard against duplicates, in case Facebook lists a message under a
     * different id than its webhook used. Rows from this same batch are ignored,
     * so a customer who really sent "ok" twice keeps both.
     */
    private function sameMessageStored(int $conversationId, array $message, array $batchMids): bool
    {
        if (trim((string) $message['text']) === '') {
            return false;
        }
        $time = (int) strtotime($message['sent_at'] . ' UTC');
        $stmt = $this->db->pdo()->prepare(
            'SELECT mid FROM messenger_messages
              WHERE conversation_id = ? AND direction = ? AND message_text = ? AND sent_at BETWEEN ? AND ?'
        );
        $stmt->execute([$conversationId, $message['direction'], $message['text'], gmdate('Y-m-d H:i:s', $time - 2), gmdate('Y-m-d H:i:s', $time + 2)]);
        return array_diff($stmt->fetchAll(PDO::FETCH_COLUMN), $batchMids) !== [];
    }

    /** @return array<string, mixed>|null the newest import */
    public function latestImport(): ?array
    {
        $this->ensureTables();
        $row = $this->db->pdo()->query('SELECT * FROM messenger_imports ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function createImport(int $userId, int $batchSize): array
    {
        $this->ensureTables();
        $now = gmdate('Y-m-d H:i:s');
        $this->db->pdo()->prepare(
            "INSERT INTO messenger_imports (status, batch_size, started_by, started_at, updated_at) VALUES ('running', ?, ?, ?, ?)"
        )->execute([$batchSize, $userId, $now, $now]);
        return $this->latestImport() ?? [];
    }

    public function saveImport(array $import): void
    {
        $this->db->pdo()->prepare(
            'UPDATE messenger_imports SET status = ?, next_cursor = ?, batch_size = ?, conversations_checked = ?, people_added = ?,
                    messages_added = ?, conversations_skipped = ?, last_error = ?, updated_at = ? WHERE id = ?'
        )->execute([
            $import['status'], $import['next_cursor'], $import['batch_size'], $import['conversations_checked'], $import['people_added'],
            $import['messages_added'], $import['conversations_skipped'], $import['last_error'], gmdate('Y-m-d H:i:s'), $import['id'],
        ]);
    }

    /** One import batch at a time, even with two tabs open. */
    public function lockImport(): bool
    {
        $pdo = $this->db->pdo();
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            || (int) $pdo->query("SELECT GET_LOCK(CONCAT(DATABASE(), '.messenger_import'), 0)")->fetchColumn() === 1;
    }

    public function unlockImport(): void
    {
        $pdo = $this->db->pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            $pdo->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '.messenger_import'))")->fetchColumn();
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
            // Cut by character without mbstring (prod has none); a cut emoji would make MySQL reject the row.
            return preg_match('/^.{0,300}/us', $text, $match) === 1 ? $match[0] : '';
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
