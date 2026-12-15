<?php

declare(strict_types=1);

namespace App\Support;

use App\Database;
use InvalidArgumentException;
use PDO;

/**
 * Case 189 owner follow-up: the subject of an incident report and its
 * "Explain the incident" log. The report's original description is the first
 * explanation; staff add more explanations (and new evidence) to the same
 * incident report instead of opening another incident report # for one issue.
 */
final class IncidentReportExplanationStore
{
    public const SUBJECTS = [
        'factory_defect' => 'Factory defect',
        'not_same_as_sample' => 'Item not the same as their sample',
        'wrong_item' => 'Customer bought wrong item',
        'others' => 'Others',
    ];

    private const MAX_ATTACHMENTS = 20;

    /** Owner rule: staff can change what they wrote for 24 hours; the Master User any time. */
    public const STAFF_EDIT_HOURS = 24;

    public function __construct(private readonly Database $db)
    {
    }

    /** Returns the subject key, or throws when it is not one of the four choices. */
    public static function normalizeSubject(mixed $subject): string
    {
        $value = strtolower(trim((string) $subject));
        if (!isset(self::SUBJECTS[$value])) {
            throw new InvalidArgumentException('Select the subject of this incident report.');
        }

        return $value;
    }

    /** @return array<int, string> */
    public static function normalizeAttachments(mixed $attachments): array
    {
        if ($attachments === null || $attachments === '') {
            return [];
        }
        if (!is_array($attachments)) {
            throw new InvalidArgumentException('Attachments must be a list of uploaded files.');
        }
        $urls = [];
        foreach ($attachments as $attachment) {
            $url = trim((string) $attachment);
            if ($url !== '') {
                $urls[] = $url;
            }
        }
        if (count($urls) > self::MAX_ATTACHMENTS) {
            throw new InvalidArgumentException('Attach up to ' . self::MAX_ATTACHMENTS . ' files per explanation.');
        }

        return array_values(array_unique($urls));
    }

    /**
     * @param array<int, string> $attachments
     * @return array<string, mixed>
     */
    public function add(int $mainId, string $reportId, int $userId, string $explanation, array $attachments): array
    {
        $explanation = trim($explanation);
        if ($explanation === '') {
            throw new InvalidArgumentException('Explain the incident before saving.');
        }
        $name = $this->userName($userId);
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO incident_report_explanations
                (main_id, incident_report_id, explanation, attachments, created_by_user_id, created_by_name)
             VALUES (:main_id, :report_id, :explanation, :attachments, :user_id, :name)'
        );
        $stmt->execute([
            'main_id' => $mainId,
            'report_id' => $reportId,
            'explanation' => $explanation,
            'attachments' => json_encode($attachments, JSON_UNESCAPED_SLASHES),
            'user_id' => $userId > 0 ? $userId : null,
            'name' => $name,
        ]);

        return [
            'id' => (int) $this->db->pdo()->lastInsertId(),
            'explanation' => $explanation,
            'attachments' => $attachments,
            'created_by_name' => $name,
            'created_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * Change the text of one explanation. Staff may only change their own entry
     * within STAFF_EDIT_HOURS of saving it; the Master User may change any entry.
     *
     * @throws InvalidArgumentException blank text
     * @throws \RuntimeException entry missing (code 404) or not editable (code 403)
     */
    public function update(int $mainId, string $reportId, int $explanationId, int $userId, bool $isMaster, string $explanation): void
    {
        $explanation = trim($explanation);
        if ($explanation === '') {
            throw new InvalidArgumentException('Explain the incident before saving.');
        }
        $stmt = $this->db->pdo()->prepare(
            'SELECT created_by_user_id, (created_at >= NOW() - INTERVAL ' . self::STAFF_EDIT_HOURS . ' HOUR) AS within_edit_window
             FROM incident_report_explanations
             WHERE main_id = :main_id AND incident_report_id = :report_id AND id = :id
             LIMIT 1'
        );
        $stmt->execute(['main_id' => $mainId, 'report_id' => $reportId, 'id' => $explanationId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new \RuntimeException('Explanation not found', 404);
        }
        if (!$isMaster) {
            $authorId = $row['created_by_user_id'] === null ? null : (int) $row['created_by_user_id'];
            if ($authorId !== null && $authorId !== $userId) {
                throw new \RuntimeException('Only the staff member who wrote this explanation, or the Master User, can change it', 403);
            }
            if ((int) ($row['within_edit_window'] ?? 0) !== 1) {
                throw new \RuntimeException('Explanations can only be changed within ' . self::STAFF_EDIT_HOURS . ' hours. Ask the Master User to change it', 403);
            }
        }
        $this->db->pdo()->prepare(
            'UPDATE incident_report_explanations SET explanation = :explanation
             WHERE main_id = :main_id AND incident_report_id = :report_id AND id = :id'
        )->execute(['explanation' => $explanation, 'main_id' => $mainId, 'report_id' => $reportId, 'id' => $explanationId]);
    }

    /**
     * Added explanations per incident report, oldest first.
     *
     * @param array<int, string> $reportIds
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function forReports(int $mainId, array $reportIds): array
    {
        $reportIds = array_values(array_unique(array_filter(array_map('strval', $reportIds))));
        if ($reportIds === []) {
            return [];
        }
        $byReport = [];
        foreach (array_chunk($reportIds, 500) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT id, incident_report_id, explanation, attachments, created_by_user_id, created_by_name, created_at,
                        (created_at >= NOW() - INTERVAL " . self::STAFF_EDIT_HOURS . " HOUR) AS within_edit_window
                 FROM incident_report_explanations
                 WHERE main_id = ? AND incident_report_id IN ({$placeholders})
                 ORDER BY id ASC"
            );
            $stmt->execute([$mainId, ...$chunk]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $attachments = json_decode((string) ($row['attachments'] ?? ''), true);
                $byReport[(string) $row['incident_report_id']][] = [
                    'id' => (int) $row['id'],
                    'explanation' => (string) $row['explanation'],
                    'attachments' => is_array($attachments) ? array_values(array_map('strval', $attachments)) : [],
                    'created_by_user_id' => $row['created_by_user_id'] === null ? null : (int) $row['created_by_user_id'],
                    'created_by_name' => (string) $row['created_by_name'],
                    'created_at' => (string) $row['created_at'],
                    'within_edit_window' => (int) ($row['within_edit_window'] ?? 0) === 1,
                ];
            }
        }

        return $byReport;
    }

    /** Staff name from the account table, read on its own (legacy latin1 table, prod MySQL 8.0). */
    private function userName(int $userId): string
    {
        if ($userId <= 0) {
            return '';
        }
        try {
            $stmt = $this->db->pdo()->prepare(
                "SELECT TRIM(CONCAT(COALESCE(lfname, ''), ' ', COALESCE(llname, ''))) FROM tblaccount WHERE lid = :user_id LIMIT 1"
            );
            $stmt->execute(['user_id' => $userId]);

            return trim((string) ($stmt->fetchColumn() ?: ''));
        } catch (\Throwable $error) {
            return '';
        }
    }
}
