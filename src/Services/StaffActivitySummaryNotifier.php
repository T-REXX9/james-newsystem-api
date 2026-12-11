<?php

declare(strict_types=1);

namespace App\Services;

use App\Controllers\StaffActivityController;
use App\Database;
use App\Repositories\AuthRepository;
use App\Repositories\NotificationsRepository;
use App\Repositories\RolePermissionRepository;
use App\Repositories\StaffActivityRepository;
use PDO;

/** Evening digest: one notification per active staff member, plus one for staff with no activity. */
final class StaffActivitySummaryNotifier
{
    private const ACTION_URL = 'maintenance-profile-staff-activity';
    private const ENTITY_TYPE = 'staff_activity';

    public function __construct(private readonly Database $db)
    {
    }

    /** Company owners (masters) that own a company to summarise. @return list<int> */
    public function mainIds(): array
    {
        $stmt = $this->db->pdo()->query(
            'SELECT lid FROM tblaccount WHERE CAST(COALESCE(ltype, 0) AS SIGNED) = 1 AND COALESCE(lstatus, 0) = 1 ORDER BY lid'
        );

        return $stmt === false ? [] : array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @return array{sent: int, recipients: int}
     */
    public function run(int $mainId, string $date): array
    {
        $auth = new AuthRepository($this->db);
        $recipients = $this->recipientIds($auth, $mainId);
        if ($recipients === []) {
            return ['sent' => 0, 'recipients' => 0];
        }

        $repo = new StaffActivityRepository($this->db);
        $label = date('M j', (int) strtotime($date));
        $items = [];
        $idle = [];
        foreach ($this->staff($mainId) as $member) {
            $days = StaffActivityBuilder::build($repo->events($mainId, (int) $member['user_id'], $date, $date));
            $summary = null;
            foreach ($days as $day) {
                if ($day['date'] === $date && ($day['summary']['first_at'] ?? null) !== null) {
                    $summary = $day['summary'];
                }
            }
            if ($summary === null) {
                $idle[] = $member['name'];
                continue;
            }
            $items[] = [
                'entity_id' => $member['user_id'] . '|' . $date,
                'title' => $member['name'] . " \u{2014} " . $label,
                'message' => $this->message($summary),
            ];
        }
        if ($idle !== []) {
            $items[] = [
                'entity_id' => 'none|' . $date,
                'title' => "No activity \u{2014} " . $label,
                'message' => implode(', ', $idle),
            ];
        }

        $notifications = new NotificationsRepository($this->db);
        $sent = 0;
        foreach ($recipients as $recipientId) {
            foreach ($items as $item) {
                $key = 'staff-activity:' . $item['entity_id'] . ':' . $recipientId;
                try {
                    if ($this->exists($key, $recipientId)) {
                        continue;
                    }
                    $created = $notifications->create([
                        'recipient_id' => (string) $recipientId,
                        'title' => $item['title'],
                        'message' => $item['message'],
                        'type' => 'info',
                        'category' => 'notification',
                        'main_id' => (string) $mainId,
                        'action_url' => self::ACTION_URL,
                        'metadata' => [
                            'entity_type' => self::ENTITY_TYPE,
                            'entity_id' => $item['entity_id'],
                            'action' => 'summary',
                            'status' => 'unread',
                            'action_url' => self::ACTION_URL,
                            'refno' => $key,
                            'idempotency_key' => $key,
                            'category' => 'notification',
                            'actor_role' => 'System',
                        ],
                    ]);
                    if ($created !== null) {
                        $sent++;
                    }
                } catch (\Throwable $error) {
                    error_log('Staff Activity summary notification failed: ' . $error->getMessage());
                }
            }
        }

        return ['sent' => $sent, 'recipients' => count($recipients)];
    }

    /** @param array<string, mixed> $summary */
    private function message(array $summary): string
    {
        $time = static fn (string $at): string => date('g:i A', (int) strtotime($at));
        $parts = [
            $time((string) $summary['first_at']) . "\u{2013}" . $time((string) $summary['last_at']),
            'active ' . self::duration((int) $summary['active_minutes']),
            self::count((int) $summary['action_count'], 'action', 'actions'),
            self::count((int) $summary['call_count'], 'call', 'calls'),
        ];
        $missed = (int) ($summary['missed_call_count'] ?? 0);
        if ($missed > 0) {
            $parts[] = $missed . ' missed';
        }
        $parts[] = self::count((int) $summary['view_count'], 'record viewed', 'records viewed');
        $gaps = is_array($summary['idle_gaps'] ?? null) ? $summary['idle_gaps'] : [];
        if ($gaps !== []) {
            $longest = $gaps[0];
            foreach ($gaps as $gap) {
                if ((int) $gap['minutes'] > (int) $longest['minutes']) {
                    $longest = $gap;
                }
            }
            $parts[] = 'longest idle ' . self::duration((int) $longest['minutes'])
                . ' (' . $time((string) $longest['from']) . "\u{2013}" . $time((string) $longest['to']) . ')';
        }

        return implode(" \u{00B7} ", $parts);
    }

    private static function count(int $value, string $one, string $many): string
    {
        return $value . ' ' . ($value === 1 ? $one : $many);
    }

    private static function duration(int $minutes): string
    {
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;
        if ($hours === 0) {
            return $rest . 'm';
        }

        return $rest === 0 ? $hours . 'h' : $hours . 'h ' . $rest . 'm';
    }

    private function exists(string $refno, int $recipientId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM tblnotifications WHERE lrefno = :refno AND luserid = :uid LIMIT 1');
        $stmt->execute([':refno' => $refno, ':uid' => (string) $recipientId]);

        return $stmt->fetchColumn() !== false;
    }

    /** Active non-master staff of the company, sorted by name. @return list<array{user_id: string, name: string}> */
    private function staff(int $mainId): array
    {
        return (new StaffActivityRepository($this->db))->staff($mainId, false);
    }

    /** Active accounts of the company allowed to see Staff Activity. @return list<int> */
    private function recipientIds(AuthRepository $auth, int $mainId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT lid FROM tblaccount WHERE (lid = :m1 OR lmother_id = :m2) AND COALESCE(lstatus, 0) = 1 ORDER BY lid'
        );
        $stmt->execute(['m1' => $mainId, 'm2' => $mainId]);
        $permissions = new RolePermissionRepository($this->db);
        $ids = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $row = $auth->findUserById((int) $id);
            if ($row !== null && StaffActivityController::userCanView($auth, $permissions, $row)) {
                $ids[] = (int) $id;
            }
        }

        return $ids;
    }
}
