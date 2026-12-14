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
                "SELECT id, incident_report_id, explanation, attachments, created_by_name, created_at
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
                    'created_by_name' => (string) $row['created_by_name'],
                    'created_at' => (string) $row['created_at'],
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
