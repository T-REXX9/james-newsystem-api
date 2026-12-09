<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use PDO;

final class DailyCallScriptRepository
{
    /** Allowed purchase colors per Daily Call list. Prospects never have purchases, so they get one script. */
    public const SLOTS = [
        'priority' => ['green', 'yellow', 'purple', 'white'],
        'recovery' => ['green', 'yellow', 'purple', 'white'],
        'verified' => ['all'],
        'unverified' => ['all'],
    ];
    public const MAX_SCRIPT_LENGTH = 4000;

    public function __construct(private readonly Database $db)
    {
    }

    public static function isValidSlot(string $listKey, string $colorKey): bool
    {
        return in_array($colorKey, self::SLOTS[$listKey] ?? [], true);
    }

    /**
     * Latest script per list and color. Slots without a script are omitted.
     *
     * @return list<array{list_key: string, color_key: string, script: string, updated_at: string, updated_by_name: string}>
     */
    public function latestScripts(int $mainId): array
    {
        $this->ensureTable();
        $stmt = $this->db->pdo()->prepare(
            "SELECT s.list_key, s.color_key, s.script, s.created_at,
                    COALESCE(NULLIF(TRIM(CONCAT_WS(' ', NULLIF(TRIM(a.lfname), ''), NULLIF(TRIM(a.llname), ''))), ''), '') AS updated_by_name
             FROM daily_call_scripts s
             INNER JOIN (
                 SELECT list_key, color_key, MAX(id) AS id
                 FROM daily_call_scripts
                 WHERE main_id = :main_id
                 GROUP BY list_key, color_key
             ) latest ON latest.id = s.id
             LEFT JOIN tblaccount a ON a.lid = s.created_by"
        );
        $stmt->execute(['main_id' => $mainId]);

        $scripts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $listKey = (string) $row['list_key'];
            $colorKey = (string) $row['color_key'];
            if (!self::isValidSlot($listKey, $colorKey)) {
                continue;
            }
            $scripts[] = [
                'list_key' => $listKey,
                'color_key' => $colorKey,
                'script' => (string) $row['script'],
                'updated_at' => (string) $row['created_at'],
                'updated_by_name' => (string) $row['updated_by_name'],
            ];
        }

        return $scripts;
    }

    /** @return array{list_key: string, color_key: string, script: string, updated_at: string, updated_by_name: string} */
    public function saveScript(int $mainId, string $listKey, string $colorKey, string $script, int $userId): array
    {
        $this->ensureTable();
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO daily_call_scripts (main_id, list_key, color_key, script, created_by)
             VALUES (:main_id, :list_key, :color_key, :script, :created_by)'
        );
        $stmt->execute([
            'main_id' => $mainId,
            'list_key' => $listKey,
            'color_key' => $colorKey,
            'script' => $script,
            'created_by' => $userId,
        ]);

        foreach ($this->latestScripts($mainId) as $saved) {
            if ($saved['list_key'] === $listKey && $saved['color_key'] === $colorKey) {
                return $saved;
            }
        }

        return [
            'list_key' => $listKey,
            'color_key' => $colorKey,
            'script' => $script,
            'updated_at' => '',
            'updated_by_name' => '',
        ];
    }

    /** Matches migration 089 so the page works before the migration runs. */
    private function ensureTable(): void
    {
        $pdo = $this->db->pdo();
        $exists = $pdo->prepare(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table_name LIMIT 1'
        );
        $exists->execute(['table_name' => 'daily_call_scripts']);
        if ($exists->fetchColumn() || $pdo->inTransaction()) {
            return;
        }

        try {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS daily_call_scripts (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    main_id INT NOT NULL,
                    list_key VARCHAR(32) NOT NULL,
                    color_key VARCHAR(16) NOT NULL,
                    script TEXT NOT NULL,
                    created_by INT NOT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    KEY idx_daily_call_scripts_latest (main_id, list_key, color_key, id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } catch (\Throwable $e) {
            // Another request may have created it first.
        }
    }
}
