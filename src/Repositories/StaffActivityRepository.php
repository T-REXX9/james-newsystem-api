<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use PDO;

final class StaffActivityRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Active accounts under a company, sorted by name.
     *
     * @return list<array{user_id: string, name: string}>
     */
    public function staff(int $mainId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT lid, lfname, llname FROM tblaccount
             WHERE lmother_id = :main AND COALESCE(lstatus, 0) = 1'
        );
        $stmt->execute(['main' => $mainId]);
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = trim(trim((string) $row['lfname']) . ' ' . trim((string) $row['llname']));
            $items[] = ['user_id' => (string) $row['lid'], 'name' => $name !== '' ? $name : 'Account ' . $row['lid']];
        }
        usort($items, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $items;
    }

    /** True when the account is the company owner or one of its staff. */
    public function belongsToCompany(int $userId, int $mainId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM tblaccount WHERE lid = :uid AND (lid = :main1 OR lmother_id = :main2) LIMIT 1'
        );
        $stmt->execute(['uid' => $userId, 'main1' => $mainId, 'main2' => $mainId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Distinct days with any activity in [from 00:00:00, to 23:59:59], newest first.
     *
     * @return list<string> 'Y-m-d'
     */
    public function activeDates(int $mainId, int $userId, string $from, string $to, int $limit): array
    {
        $sql = '
            SELECT DATE(opened_at) AS d FROM tblpage_visit
              WHERE main_id = :m1 AND user_id = :u1 AND opened_at BETWEEN :f1 AND :t1
            UNION
            SELECT DATE(slot_start) FROM tblstaff_active_slot
              WHERE main_id = :m2 AND user_id = :u2 AND slot_start BETWEEN :f2 AND :t2
            UNION
            SELECT DATE(`at`) FROM tblstaff_request_log
              WHERE main_id = :m3 AND user_id = :u3 AND `at` BETWEEN :f3 AND :t3
            UNION
            SELECT DATE(ldatetime) FROM tblaudit_trail
              WHERE lmain_id = :m4 AND luser_id = :u4 AND ldatetime BETWEEN :f4 AND :t4
            UNION
            SELECT DATE(lcreated_at) FROM tblcall_logs_v2
              WHERE lagent_id = :u5 AND lcreated_at BETWEEN :f5 AND :t5
            ORDER BY d DESC
            LIMIT ' . (int) $limit;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($this->bind($mainId, $userId, $from . ' 00:00:00', $to . ' 23:59:59'));

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Events for builder input, between whole days $from and $to inclusive.
     *
     * @return list<array<string, string>>
     */
    public function events(int $mainId, int $userId, string $from, string $to): array
    {
        $c = 'COLLATE utf8mb4_unicode_ci';
        $sql = "
            SELECT CAST(opened_at AS CHAR) $c AS at,
                   IF(kind = 'print', 'print', 'page') $c AS kind,
                   CAST(page_label AS CHAR) $c AS page, '' $c AS action, '' $c AS refno, '' $c AS detail
              FROM tblpage_visit
              WHERE main_id = :m1 AND user_id = :u1 AND opened_at BETWEEN :f1 AND :t1
            UNION ALL
            SELECT CAST(slot_start AS CHAR) $c, 'slot' $c, CAST(module_id AS CHAR) $c, '' $c, '' $c, '' $c
              FROM tblstaff_active_slot
              WHERE main_id = :m2 AND user_id = :u2 AND slot_start BETWEEN :f2 AND :t2
            UNION ALL
            SELECT CAST(`at` AS CHAR) $c, 'view' $c, CAST(page AS CHAR) $c, '' $c,
                   CAST(COALESCE(record_ref, '') AS CHAR) $c, CAST(COALESCE(query_summary, '') AS CHAR) $c
              FROM tblstaff_request_log
              WHERE main_id = :m3 AND user_id = :u3 AND `at` BETWEEN :f3 AND :t3
            UNION ALL
            SELECT CAST(ldatetime AS CHAR) $c, 'action' $c,
                   CONVERT(COALESCE(lpage, '') USING utf8mb4) $c, CONVERT(COALESCE(laction, '') USING utf8mb4) $c,
                   CONVERT(COALESCE(lrefno, '') USING utf8mb4) $c, CONVERT(COALESCE(lreason, '') USING utf8mb4) $c
              FROM tblaudit_trail
              WHERE lmain_id = :m4 AND luser_id = :u4 AND ldatetime BETWEEN :f4 AND :t4
            UNION ALL
            SELECT CAST(lcreated_at AS CHAR) $c, 'call' $c, '' $c, CAST(ldirection AS CHAR) $c,
                   CAST(lphone_number AS CHAR) $c, CAST(lduration_seconds AS CHAR) $c
              FROM tblcall_logs_v2
              WHERE lagent_id = :u5 AND lcreated_at BETWEEN :f5 AND :t5
            ORDER BY at";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($this->bind($mainId, $userId, $from . ' 00:00:00', $to . ' 23:59:59'));

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, int|string> */
    private function bind(int $mainId, int $userId, string $from, string $to): array
    {
        $params = [];
        for ($i = 1; $i <= 5; $i++) {
            if ($i <= 4) {
                $params["m$i"] = $mainId;
            }
            $params["u$i"] = $userId;
            $params["f$i"] = $from;
            $params["t$i"] = $to;
        }

        return $params;
    }
}
