<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use PDO;

final class DailyCallListNoteRepository
{
    public const LIST_KEYS = ['priority', 'recovery', 'verified', 'unverified'];
    public const MAX_NOTE_LENGTH = 2000;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Latest note per list. Lists without a note are omitted.
     *
     * @return array<string, array{list_key: string, note: string, updated_at: string, updated_by_name: string}>
     */
    public function latestNotes(int $mainId): array
    {
        $this->ensureTable();
        $stmt = $this->db->pdo()->prepare(
            "SELECT n.list_key, n.note, n.created_at,
                    COALESCE(NULLIF(TRIM(CONCAT_WS(' ', NULLIF(TRIM(a.lfname), ''), NULLIF(TRIM(a.llname), ''))), ''), '') AS updated_by_name
             FROM daily_call_list_notes n
             INNER JOIN (
                 SELECT list_key, MAX(id) AS id
                 FROM daily_call_list_notes
                 WHERE main_id = :main_id
                 GROUP BY list_key
             ) latest ON latest.id = n.id
             LEFT JOIN tblaccount a ON a.lid = n.created_by"
        );
        $stmt->execute(['main_id' => $mainId]);

        $notes = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = (string) $row['list_key'];
            if (!in_array($key, self::LIST_KEYS, true)) {
                continue;
            }
            $notes[$key] = [
                'list_key' => $key,
                'note' => (string) $row['note'],
                'updated_at' => (string) $row['created_at'],
                'updated_by_name' => (string) $row['updated_by_name'],
            ];
        }

        return $notes;
    }

    /** @return array{list_key: string, note: string, updated_at: string, updated_by_name: string} */
    public function saveNote(int $mainId, string $listKey, string $note, int $userId): array
    {
        $this->ensureTable();
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO daily_call_list_notes (main_id, list_key, note, created_by) VALUES (:main_id, :list_key, :note, :created_by)'
        );
        $stmt->execute(['main_id' => $mainId, 'list_key' => $listKey, 'note' => $note, 'created_by' => $userId]);

        return $this->latestNotes($mainId)[$listKey] ?? [
            'list_key' => $listKey,
            'note' => $note,
            'updated_at' => '',
            'updated_by_name' => '',
        ];
    }

    /** Matches migration 087 so the page works before the migration runs. */
    private function ensureTable(): void
    {
        $pdo = $this->db->pdo();
        $exists = $pdo->prepare(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name LIMIT 1'
        );
        $exists->execute(['table_name' => 'daily_call_list_notes']);
        if ($exists->fetchColumn() || $pdo->inTransaction()) {
            return;
        }

        try {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS daily_call_list_notes (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    main_id INT NOT NULL,
                    list_key VARCHAR(32) NOT NULL,
                    note TEXT NOT NULL,
                    created_by INT NOT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_daily_call_list_notes_latest (main_id, list_key, id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } catch (\Throwable $e) {
            // Another request may have created it first.
        }
    }
}
