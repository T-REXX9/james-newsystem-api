<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;

final class NotificationFavoritesRepository
{
    private static bool $tableReady = false;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function get(int $mainId, int $userId): array
    {
        $this->ensureTable();
        $stmt = $this->db->pdo()->prepare('SELECT favorites FROM tblnotification_favorite WHERE main_id = :main AND user_id = :user');
        $stmt->execute(['main' => $mainId, 'user' => $userId]);
        $decoded = json_decode((string) ($stmt->fetchColumn() ?: '[]'), true);

        return is_array($decoded) && array_is_list($decoded) ? $decoded : [];
    }

    /** @param list<array<string, mixed>> $favorites already validated */
    public function save(int $mainId, int $userId, array $favorites): void
    {
        $this->ensureTable();
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO tblnotification_favorite (main_id, user_id, favorites) VALUES (:main, :user, :favorites)
             ON DUPLICATE KEY UPDATE favorites = VALUES(favorites)'
        );
        $stmt->execute([
            'main' => $mainId,
            'user' => $userId,
            'favorites' => json_encode($favorites, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    /**
     * Active accounts of the company (owner and staff) for the bell's staff search.
     *
     * @return list<array{id: string, name: string}>
     */
    public function people(int $mainId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT lid, lfname, llname FROM tblaccount
             WHERE (lid = :main1 OR lmother_id = :main2) AND COALESCE(lstatus, 0) = 1'
        );
        $stmt->execute(['main1' => $mainId, 'main2' => $mainId]);
        $people = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $name = trim(preg_replace('/\s+/', ' ', trim((string) $row['lfname']) . ' ' . trim((string) $row['llname'])) ?? '');
            if ($name !== '') {
                $people[] = ['id' => (string) $row['lid'], 'name' => $name];
            }
        }
        usort($people, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $people;
    }

    private function ensureTable(): void
    {
        if (self::$tableReady) {
            return;
        }
        $this->db->pdo()->exec((string) file_get_contents(dirname(__DIR__, 2) . '/migrations/097_create_notification_favorites.sql'));
        self::$tableReady = true;
    }
}
