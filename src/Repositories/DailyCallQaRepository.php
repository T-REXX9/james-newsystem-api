<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Support\DailyCallQaAttachmentStore;
use App\Support\Exceptions\HttpException;
use PDO;

/**
 * Daily Call Q&A playbook: folders of customer questions with the answer staff
 * should give, plus which staff have read the current version of each answer.
 */
final class DailyCallQaRepository
{
    public const MAX_FOLDER_NAME_LENGTH = 120;
    public const MAX_QUESTION_LENGTH = 500;
    public const MAX_ANSWER_LENGTH = 4000;
    public const MAX_ATTACHMENTS = 10;

    private const TABLES = ['daily_call_qa_folders', 'daily_call_qa_subjects', 'daily_call_qa_reads'];
    private const MIGRATION_FILE = __DIR__ . '/../../migrations/090_daily_call_qa_playbook.sql';
    private const ATTACHMENTS_MIGRATION_FILE = __DIR__ . '/../../migrations/095_daily_call_qa_attachments.sql';

    private bool $schemaReady = false;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Folders in order, each with its subjects. `read_at` is when the viewer read
     * the current version of the subject, or '' when it is unread or was edited since.
     *
     * @return list<array<string, mixed>>
     */
    public function playbook(int $mainId, int $viewerUserId): array
    {
        $this->ensureTables();
        $pdo = $this->db->pdo();

        $folderStmt = $pdo->prepare(
            'SELECT id, name, sort_order, updated_at
             FROM daily_call_qa_folders
             WHERE main_id = :main_id AND deleted_at IS NULL
             ORDER BY sort_order ASC, id ASC'
        );
        $folderStmt->execute(['main_id' => $mainId]);
        $folders = [];
        foreach ($folderStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $folders[(int) $row['id']] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'subjects' => [],
            ];
        }

        $subjectStmt = $pdo->prepare(
            "SELECT s.id, s.folder_id, s.question, s.answer, s.attachments, s.version, s.updated_at,
                    COALESCE(NULLIF(TRIM(CONCAT_WS(' ', NULLIF(TRIM(a.lfname), ''), NULLIF(TRIM(a.llname), ''))), ''), '') AS updated_by_name,
                    r.read_at
             FROM daily_call_qa_subjects s
             LEFT JOIN tblaccount a ON a.lid = s.updated_by
             LEFT JOIN daily_call_qa_reads r
               ON r.subject_id = s.id AND r.user_id = :viewer_user_id AND r.version = s.version
             WHERE s.main_id = :main_id AND s.deleted_at IS NULL
             ORDER BY s.sort_order ASC, s.id ASC"
        );
        $subjectStmt->execute(['viewer_user_id' => $viewerUserId, 'main_id' => $mainId]);
        foreach ($subjectStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $folderId = (int) $row['folder_id'];
            if (!isset($folders[$folderId])) {
                continue;
            }
            $folders[$folderId]['subjects'][] = $this->mapSubject($row);
        }

        return array_values($folders);
    }

    /** @return array{id: int, name: string, subjects: list<array<string, mixed>>} */
    public function createFolder(int $mainId, string $name, int $userId): array
    {
        $this->ensureTables();
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO daily_call_qa_folders (main_id, name, sort_order, created_by)
             SELECT :main_id, :name, COALESCE(MAX(sort_order), 0) + 1, :created_by
             FROM daily_call_qa_folders
             WHERE main_id = :scope_main_id AND deleted_at IS NULL'
        );
        $stmt->execute(['main_id' => $mainId, 'name' => $name, 'created_by' => $userId, 'scope_main_id' => $mainId]);

        return ['id' => (int) $pdo->lastInsertId(), 'name' => $name, 'subjects' => []];
    }

    public function renameFolder(int $mainId, int $folderId, string $name): void
    {
        $this->ensureTables();
        $this->assertFolder($mainId, $folderId);
        $stmt = $this->db->pdo()->prepare(
            'UPDATE daily_call_qa_folders SET name = :name WHERE id = :id AND main_id = :main_id AND deleted_at IS NULL'
        );
        $stmt->execute(['name' => $name, 'id' => $folderId, 'main_id' => $mainId]);
    }

    /** Hides the folder and every subject in it. Rows are kept so read history survives. */
    public function deleteFolder(int $mainId, int $folderId): void
    {
        $this->ensureTables();
        $this->assertFolder($mainId, $folderId);
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'UPDATE daily_call_qa_subjects SET deleted_at = NOW()
                 WHERE folder_id = :folder_id AND main_id = :main_id AND deleted_at IS NULL'
            )->execute(['folder_id' => $folderId, 'main_id' => $mainId]);
            $pdo->prepare(
                'UPDATE daily_call_qa_folders SET deleted_at = NOW() WHERE id = :id AND main_id = :main_id'
            )->execute(['id' => $folderId, 'main_id' => $mainId]);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public function moveFolder(int $mainId, int $folderId, string $direction): void
    {
        $this->ensureTables();
        $this->assertFolder($mainId, $folderId);
        $this->swapWithNeighbor('daily_call_qa_folders', $mainId, $folderId, $direction, null);
    }

    /**
     * @param list<array{filename: string, name: string, mime: string, bytes: int}> $attachments
     * @return array<string, mixed>
     */
    public function createSubject(int $mainId, int $folderId, string $question, string $answer, array $attachments, int $userId): array
    {
        $this->ensureTables();
        $this->assertFolder($mainId, $folderId);
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO daily_call_qa_subjects (main_id, folder_id, question, answer, attachments, sort_order, version, created_by, updated_by)
             SELECT :main_id, :folder_id, :question, :answer, :attachments, COALESCE(MAX(sort_order), 0) + 1, 1, :created_by, :updated_by
             FROM daily_call_qa_subjects
             WHERE main_id = :scope_main_id AND folder_id = :scope_folder_id AND deleted_at IS NULL'
        );
        $stmt->execute([
            'main_id' => $mainId,
            'folder_id' => $folderId,
            'question' => $question,
            'answer' => $answer,
            'attachments' => self::encodeAttachments($attachments),
            'created_by' => $userId,
            'updated_by' => $userId,
            'scope_main_id' => $mainId,
            'scope_folder_id' => $folderId,
        ]);

        return $this->findSubject($mainId, (int) $pdo->lastInsertId(), $userId);
    }

    /**
     * Saves new text and attachments. The version only goes up when the question,
     * answer or attachment list actually changed, so a no-op save does not ask staff
     * to read it again.
     *
     * @param list<array{filename: string, name: string, mime: string, bytes: int}> $attachments
     * @return array<string, mixed>
     */
    public function updateSubject(int $mainId, int $subjectId, string $question, string $answer, array $attachments, int $userId): array
    {
        $this->ensureTables();
        $this->assertSubject($mainId, $subjectId);
        $encodedAttachments = self::encodeAttachments($attachments);
        $stmt = $this->db->pdo()->prepare(
            'UPDATE daily_call_qa_subjects
             SET version = version + IF(
                     BINARY question <> BINARY :new_question
                     OR BINARY answer <> BINARY :new_answer
                     OR NOT (BINARY attachments <=> BINARY :new_attachments), 1, 0),
                 question = :question,
                 answer = :answer,
                 attachments = :attachments,
                 updated_by = :updated_by
             WHERE id = :id AND main_id = :main_id AND deleted_at IS NULL'
        );
        $stmt->execute([
            'new_question' => $question,
            'new_answer' => $answer,
            'new_attachments' => $encodedAttachments,
            'question' => $question,
            'answer' => $answer,
            'attachments' => $encodedAttachments,
            'updated_by' => $userId,
            'id' => $subjectId,
            'main_id' => $mainId,
        ]);

        return $this->findSubject($mainId, $subjectId, $userId);
    }

    public function deleteSubject(int $mainId, int $subjectId): void
    {
        $this->ensureTables();
        $this->assertSubject($mainId, $subjectId);
        $this->db->pdo()->prepare(
            'UPDATE daily_call_qa_subjects SET deleted_at = NOW() WHERE id = :id AND main_id = :main_id'
        )->execute(['id' => $subjectId, 'main_id' => $mainId]);
    }

    public function moveSubject(int $mainId, int $subjectId, string $direction): void
    {
        $this->ensureTables();
        $folderId = $this->assertSubject($mainId, $subjectId);
        $this->swapWithNeighbor('daily_call_qa_subjects', $mainId, $subjectId, $direction, $folderId);
    }

    /** @return array<string, mixed> */
    public function markRead(int $mainId, int $subjectId, int $userId): array
    {
        $this->ensureTables();
        $this->assertSubject($mainId, $subjectId);
        $this->db->pdo()->prepare(
            'INSERT INTO daily_call_qa_reads (main_id, subject_id, user_id, version, read_at)
             SELECT main_id, id, :user_id, version, NOW()
             FROM daily_call_qa_subjects
             WHERE id = :subject_id AND main_id = :main_id AND deleted_at IS NULL
             ON DUPLICATE KEY UPDATE version = VALUES(version), read_at = VALUES(read_at)'
        )->execute(['user_id' => $userId, 'subject_id' => $subjectId, 'main_id' => $mainId]);

        return $this->findSubject($mainId, $subjectId, $userId);
    }

    /**
     * Active sales agents (plus any non-owner who has read a subject) with the subjects
     * whose current version they have read.
     *
     * @return list<array{user_id: int, name: string, reads: list<array{subject_id: int, read_at: string}>}>
     */
    public function progress(int $mainId): array
    {
        $this->ensureTables();
        $pdo = $this->db->pdo();
        $staffStmt = $pdo->prepare(<<<'SQL'
SELECT a.lid AS user_id,
       COALESCE(NULLIF(TRIM(CONCAT_WS(' ', NULLIF(TRIM(a.lfname), ''), NULLIF(TRIM(a.llname), ''))), ''), 'Unnamed staff') AS name
FROM tblaccount a
WHERE a.lmother_id = :main_id
  AND a.lid <> :staff_owner_id
  AND COALESCE(a.lstatus, 0) = 1
  AND COALESCE(a.larchieve, 0) = 0
UNION
SELECT a.lid AS user_id,
       COALESCE(NULLIF(TRIM(CONCAT_WS(' ', NULLIF(TRIM(a.lfname), ''), NULLIF(TRIM(a.llname), ''))), ''), 'Unnamed staff') AS name
FROM daily_call_qa_reads r
JOIN tblaccount a ON a.lid = r.user_id AND COALESCE(a.lstatus, 0) = 1 AND COALESCE(a.larchieve, 0) = 0
WHERE r.main_id = :reads_main_id
  AND a.lid <> :owner_id
SQL);
        // Every active staff account can take the Q&A, so list all of them (not just sales agents).
        // The owner writes the playbook, so their own read marks are not staff progress.
        $staffStmt->execute(['main_id' => $mainId, 'staff_owner_id' => $mainId, 'reads_main_id' => $mainId, 'owner_id' => $mainId]);
        $staff = [];
        foreach ($staffStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $userId = (int) $row['user_id'];
            $staff[$userId] = ['user_id' => $userId, 'name' => (string) $row['name'], 'reads' => []];
        }

        $readStmt = $pdo->prepare(
            'SELECT r.user_id, r.subject_id, r.read_at
             FROM daily_call_qa_reads r
             JOIN daily_call_qa_subjects s
               ON s.id = r.subject_id AND s.version = r.version AND s.deleted_at IS NULL
             JOIN daily_call_qa_folders f ON f.id = s.folder_id AND f.deleted_at IS NULL
             WHERE r.main_id = :main_id'
        );
        $readStmt->execute(['main_id' => $mainId]);
        foreach ($readStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $userId = (int) $row['user_id'];
            if (isset($staff[$userId])) {
                $staff[$userId]['reads'][] = ['subject_id' => (int) $row['subject_id'], 'read_at' => (string) $row['read_at']];
            }
        }

        $list = array_values($staff);
        usort($list, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: $a['user_id'] <=> $b['user_id']);
        return $list;
    }

    /** @return array<string, mixed> */
    private function findSubject(int $mainId, int $subjectId, int $viewerUserId): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT s.id, s.folder_id, s.question, s.answer, s.attachments, s.version, s.updated_at,
                    COALESCE(NULLIF(TRIM(CONCAT_WS(' ', NULLIF(TRIM(a.lfname), ''), NULLIF(TRIM(a.llname), ''))), ''), '') AS updated_by_name,
                    r.read_at
             FROM daily_call_qa_subjects s
             LEFT JOIN tblaccount a ON a.lid = s.updated_by
             LEFT JOIN daily_call_qa_reads r
               ON r.subject_id = s.id AND r.user_id = :viewer_user_id AND r.version = s.version
             WHERE s.id = :id AND s.main_id = :main_id AND s.deleted_at IS NULL
             LIMIT 1"
        );
        $stmt->execute(['viewer_user_id' => $viewerUserId, 'id' => $subjectId, 'main_id' => $mainId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new HttpException(404, 'Subject not found');
        }
        return $this->mapSubject($row);
    }

    /** @return array<string, mixed> */
    private function mapSubject(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'folder_id' => (int) $row['folder_id'],
            'question' => (string) $row['question'],
            'answer' => (string) $row['answer'],
            'attachments' => self::decodeAttachments($row['attachments'] ?? null),
            'version' => (int) $row['version'],
            'updated_at' => (string) $row['updated_at'],
            'updated_by_name' => (string) $row['updated_by_name'],
            'read_at' => (string) ($row['read_at'] ?? ''),
        ];
    }

    /** True when a live subject of this account lists the stored file. */
    public function hasAttachment(int $mainId, string $filename): bool
    {
        $this->ensureTables();
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1
             FROM daily_call_qa_subjects s
             JOIN daily_call_qa_folders f ON f.id = s.folder_id AND f.deleted_at IS NULL
             WHERE s.main_id = :main_id AND s.deleted_at IS NULL AND s.attachments LIKE :needle
             LIMIT 1'
        );
        $stmt->execute([
            'main_id' => $mainId,
            'needle' => '%"filename":"' . addcslashes($filename, '%_\\') . '"%',
        ]);
        return $stmt->fetchColumn() !== false;
    }

    /** @param list<array{filename: string, name: string, mime: string, bytes: int}> $attachments */
    private static function encodeAttachments(array $attachments): ?string
    {
        if ($attachments === []) {
            return null;
        }
        return json_encode(array_values($attachments), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: null;
    }

    /** @return list<array{filename: string, name: string, mime: string, bytes: int, url: string}> */
    private static function decodeAttachments(mixed $raw): array
    {
        $list = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($list)) {
            return [];
        }
        $attachments = [];
        foreach ($list as $item) {
            $filename = is_array($item) ? (string) ($item['filename'] ?? '') : '';
            if ($filename === '') {
                continue;
            }
            $attachments[] = [
                'filename' => $filename,
                'name' => (string) ($item['name'] ?? $filename),
                'mime' => (string) ($item['mime'] ?? ''),
                'bytes' => (int) ($item['bytes'] ?? 0),
                'url' => DailyCallQaAttachmentStore::buildApiPath($filename),
            ];
        }
        return $attachments;
    }

    private function assertFolder(int $mainId, int $folderId): void
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM daily_call_qa_folders WHERE id = :id AND main_id = :main_id AND deleted_at IS NULL LIMIT 1'
        );
        $stmt->execute(['id' => $folderId, 'main_id' => $mainId]);
        if ($stmt->fetchColumn() === false) {
            throw new HttpException(404, 'Folder not found');
        }
    }

    /** @return int The subject's folder id. */
    private function assertSubject(int $mainId, int $subjectId): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT s.folder_id
             FROM daily_call_qa_subjects s
             JOIN daily_call_qa_folders f ON f.id = s.folder_id AND f.deleted_at IS NULL
             WHERE s.id = :id AND s.main_id = :main_id AND s.deleted_at IS NULL
             LIMIT 1'
        );
        $stmt->execute(['id' => $subjectId, 'main_id' => $mainId]);
        $folderId = $stmt->fetchColumn();
        if ($folderId === false) {
            throw new HttpException(404, 'Subject not found');
        }
        return (int) $folderId;
    }

    /** Swaps sort order with the previous ('up') or next ('down') sibling. At either end it does nothing. */
    private function swapWithNeighbor(string $table, int $mainId, int $id, string $direction, ?int $folderId): void
    {
        $pdo = $this->db->pdo();
        $scope = $folderId === null ? '' : ' AND folder_id = :folder_id';
        $params = ['main_id' => $mainId];
        if ($folderId !== null) {
            $params['folder_id'] = $folderId;
        }

        $pdo->beginTransaction();
        try {
            $listStmt = $pdo->prepare(
                "SELECT id, sort_order FROM {$table}
                 WHERE main_id = :main_id AND deleted_at IS NULL{$scope}
                 ORDER BY sort_order ASC, id ASC
                 FOR UPDATE"
            );
            $listStmt->execute($params);
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $listStmt->fetchAll(PDO::FETCH_ASSOC));
            $index = array_search($id, $ids, true);
            $target = $index === false ? false : ($direction === 'up' ? $index - 1 : $index + 1);
            if ($target !== false && $target >= 0 && $target < count($ids)) {
                [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];
                // Renumber the whole list so legacy ties cannot block a move.
                $update = $pdo->prepare("UPDATE {$table} SET sort_order = :sort_order WHERE id = :id AND main_id = :main_id");
                foreach ($ids as $position => $rowId) {
                    $update->execute(['sort_order' => $position + 1, 'id' => $rowId, 'main_id' => $mainId]);
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Runs migration 090 when its tables are missing and 095 when the attachments
     * column is missing, so the page works before the migrations are applied.
     */
    private function ensureTables(): void
    {
        if ($this->schemaReady) {
            return;
        }
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (:folders, :subjects, :reads)'
        );
        $stmt->execute(['folders' => self::TABLES[0], 'subjects' => self::TABLES[1], 'reads' => self::TABLES[2]]);
        if ($pdo->inTransaction()) {
            return;
        }
        if ((int) $stmt->fetchColumn() !== count(self::TABLES)) {
            $this->runMigration(self::MIGRATION_FILE);
        }

        $columnStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_call_qa_subjects' AND COLUMN_NAME = 'attachments'"
        );
        $columnStmt->execute();
        if ((int) $columnStmt->fetchColumn() === 0) {
            $this->runMigration(self::ATTACHMENTS_MIGRATION_FILE);
        }
        $this->schemaReady = true;
    }

    private function runMigration(string $file): void
    {
        $pdo = $this->db->pdo();
        $sql = is_readable($file) ? (string) file_get_contents($file) : '';
        $sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            try {
                $pdo->exec($statement);
            } catch (\Throwable $e) {
                // Another request may have applied it first.
            }
        }
    }
}
