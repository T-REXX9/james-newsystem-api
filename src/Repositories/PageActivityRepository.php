<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;

final class PageActivityRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Opens are skipped when the same user+module already opened in the last 5 minutes; prints always save. */
    public function recordVisit(int $mainId, int $userId, string $moduleId, string $pageLabel, string $kind = 'open'): bool
    {
        $pdo = $this->db->pdo();
        if ($kind !== 'print') {
            $kind = 'open';
            $recent = $pdo->prepare(
                'SELECT 1 FROM tblpage_visit
                 WHERE main_id = ? AND user_id = ? AND module_id = ? AND kind = "open"
                   AND opened_at >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)
                 LIMIT 1'
            );
            $recent->execute([$mainId, $userId, $moduleId]);
            if ($recent->fetchColumn() !== false) {
                return false;
            }
        }

        $pdo->prepare(
            'INSERT INTO tblpage_visit (main_id, user_id, module_id, page_label, kind, opened_at)
             VALUES (?, ?, ?, ?, ?, NOW())'
        )->execute([$mainId, $userId, $moduleId, $pageLabel, $kind]);

        return true;
    }

    public function recordActiveSlot(int $mainId, int $userId, string $moduleId): void
    {
        $this->db->pdo()->prepare(
            'INSERT IGNORE INTO tblstaff_active_slot (main_id, user_id, slot_start, module_id)
             VALUES (?, ?, FROM_UNIXTIME(FLOOR(UNIX_TIMESTAMP(NOW()) / 300) * 300), ?)'
        )->execute([$mainId, $userId, $moduleId]);
    }

    public function purgeOlderThanMonths(int $months): int
    {
        $months = max(1, $months);
        $pdo = $this->db->pdo();
        $visits = $pdo->prepare('DELETE FROM tblpage_visit WHERE opened_at < DATE_SUB(NOW(), INTERVAL ' . $months . ' MONTH)');
        $visits->execute();
        $slots = $pdo->prepare('DELETE FROM tblstaff_active_slot WHERE slot_start < DATE_SUB(NOW(), INTERVAL ' . $months . ' MONTH)');
        $slots->execute();

        return $visits->rowCount() + $slots->rowCount();
    }
}
