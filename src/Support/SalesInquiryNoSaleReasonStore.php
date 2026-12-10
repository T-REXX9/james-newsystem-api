<?php

declare(strict_types=1);

namespace App\Support;

use App\Database;
use PDO;
use RuntimeException;

/**
 * Case 183: the reason staff give when a sales inquiry did not push through.
 * Read separately (not joined) so legacy latin1 inquiry tables never mix
 * collations with this utf8mb4 table, and a missing table never breaks lists.
 */
final class SalesInquiryNoSaleReasonStore
{
    public const REASONS = ['price_high', 'undecided', 'adding_items', 'others'];

    private const MIGRATION_FILE = __DIR__ . '/../../migrations/091_sales_inquiry_no_sale_reasons.sql';
    private const NOTE_MAX_LENGTH = 255;

    private static bool $tableReady = false;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<int, string> $refnos
     * @return array<string, array{reason:string, note:string}>
     */
    public function mapForRefnos(int $mainId, array $refnos): array
    {
        $refnos = array_values(array_unique(array_filter(array_map(
            static fn (mixed $value): string => trim((string) $value),
            $refnos
        ), static fn (string $value): bool => $value !== '')));
        if ($mainId <= 0 || $refnos === []) {
            return [];
        }

        try {
            $this->ensureTable();
            $result = [];
            foreach (array_chunk($refnos, 500) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
                $stmt = $this->db->pdo()->prepare(
                    "SELECT inquiry_refno, reason, note
                     FROM sales_inquiry_no_sale_reasons
                     WHERE main_id = ? AND inquiry_refno IN ({$placeholders})"
                );
                $stmt->execute([$mainId, ...$chunk]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $result[(string) $row['inquiry_refno']] = [
                        'reason' => (string) ($row['reason'] ?? ''),
                        'note' => (string) ($row['note'] ?? ''),
                    ];
                }
            }
            return $result;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** An empty reason clears it. "others" needs a note. */
    public function save(int $mainId, string $inquiryRefno, string $reason, string $note, int $userId): void
    {
        $reason = strtolower(trim($reason));
        $note = trim($note);
        if (strlen($note) > self::NOTE_MAX_LENGTH) {
            $note = substr($note, 0, self::NOTE_MAX_LENGTH);
        }
        if ($reason !== '' && !in_array($reason, self::REASONS, true)) {
            throw new RuntimeException('Unknown reason.');
        }
        if ($reason === 'others' && $note === '') {
            throw new RuntimeException('Please type the reason for "Others".');
        }

        $this->ensureTable();
        $pdo = $this->db->pdo();
        if ($reason === '') {
            $stmt = $pdo->prepare('DELETE FROM sales_inquiry_no_sale_reasons WHERE main_id = :main_id AND inquiry_refno = :refno');
            $stmt->execute(['main_id' => $mainId, 'refno' => $inquiryRefno]);
            return;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO sales_inquiry_no_sale_reasons (main_id, inquiry_refno, reason, note, updated_by)
             VALUES (:main_id, :refno, :reason, :note, :user_id)
             ON DUPLICATE KEY UPDATE reason = VALUES(reason), note = VALUES(note), updated_by = VALUES(updated_by)'
        );
        $stmt->execute([
            'main_id' => $mainId,
            'refno' => $inquiryRefno,
            'reason' => $reason,
            'note' => $reason === 'others' ? $note : '',
            'user_id' => $userId,
        ]);
    }

    private function ensureTable(): void
    {
        if (self::$tableReady) {
            return;
        }
        $pdo = $this->db->pdo();
        $stmt = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_inquiry_no_sale_reasons'"
        );
        if ((int) ($stmt !== false ? $stmt->fetchColumn() : 0) === 0) {
            $sql = is_readable(self::MIGRATION_FILE) ? (string) file_get_contents(self::MIGRATION_FILE) : '';
            $sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                try {
                    $pdo->exec($statement);
                } catch (\Throwable $e) {
                    // Another request may have created it first.
                }
            }
        }
        self::$tableReady = true;
    }
}
