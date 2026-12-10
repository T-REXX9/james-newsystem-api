<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use PDO;
use RuntimeException;

/**
 * Payment term master list (legacy tblterms). Customer forms pick a term from
 * this list; the chosen text is still stored on tblpatient.lterms.
 */
final class PaymentTermRepository
{
    /** Client-requested starter list, seeded once when an account has none. */
    public const DEFAULT_TERMS = [
        'GCASH 09178590944',
        'LBC-COD/COP',
        '30days PDC',
        '60days PDC',
        '90days PDC',
        '120days PDC',
        'AP-TND/PNB',
        '30days - TND/PNB',
        '60days - TND/PNB',
        '120days - TND/PNB',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array{items: array<int, array{id: int, name: string}>}
     */
    public function listTerms(int $mainId, string $search = ''): array
    {
        $this->seedDefaultsIfEmpty($mainId);

        $where = 'WHERE t.lmainid = :main_id';
        $params = ['main_id' => (string) $mainId];
        $trimmed = trim($search);
        if ($trimmed !== '') {
            $where .= ' AND t.lterms LIKE :search';
            $params['search'] = '%' . $trimmed . '%';
        }

        $stmt = $this->db->pdo()->prepare(
            "SELECT CAST(t.lid AS SIGNED) AS id, COALESCE(t.lterms, '') AS name
             FROM tblterms t
             {$where}
             ORDER BY t.lid ASC"
        );
        $stmt->execute($params);

        return ['items' => array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']],
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        )];
    }

    /** @return array{id: int, name: string}|null */
    public function getTermById(int $mainId, int $termId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT CAST(lid AS SIGNED) AS id, COALESCE(lterms, '') AS name
             FROM tblterms
             WHERE lid = :term_id AND lmainid = :main_id
             LIMIT 1"
        );
        $stmt->execute(['term_id' => $termId, 'main_id' => (string) $mainId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? ['id' => (int) $row['id'], 'name' => (string) $row['name']] : null;
    }

    /** @return array{id: int, name: string} */
    public function createTerm(int $mainId, string $name): array
    {
        $this->assertUniqueName($mainId, $name, null);
        $this->insertTerm($mainId, $name);
        $id = (int) $this->db->pdo()->lastInsertId();

        return $this->getTermById($mainId, $id) ?? ['id' => $id, 'name' => $name];
    }

    /** @return array{id: int, name: string}|null */
    public function updateTerm(int $mainId, int $termId, string $name): ?array
    {
        if ($this->getTermById($mainId, $termId) === null) {
            return null;
        }
        $this->assertUniqueName($mainId, $name, $termId);

        $stmt = $this->db->pdo()->prepare(
            'UPDATE tblterms SET lterms = :name WHERE lid = :term_id AND lmainid = :main_id LIMIT 1'
        );
        $stmt->execute(['name' => $name, 'term_id' => $termId, 'main_id' => (string) $mainId]);

        return $this->getTermById($mainId, $termId);
    }

    public function deleteTerm(int $mainId, int $termId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'DELETE FROM tblterms WHERE lid = :term_id AND lmainid = :main_id LIMIT 1'
        );
        $stmt->execute(['term_id' => $termId, 'main_id' => (string) $mainId]);

        return $stmt->rowCount() > 0;
    }

    private function assertUniqueName(int $mainId, string $name, ?int $exceptId): void
    {
        $sql = 'SELECT COUNT(*) FROM tblterms WHERE lmainid = :main_id AND UPPER(TRIM(lterms)) = UPPER(TRIM(:name))';
        $params = ['main_id' => (string) $mainId, 'name' => $name];
        if ($exceptId !== null) {
            $sql .= ' AND lid <> :except_id';
            $params['except_id'] = $exceptId;
        }
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        if ((int) $stmt->fetchColumn() > 0) {
            throw new RuntimeException('This payment term already exists.');
        }
    }

    private function insertTerm(int $mainId, string $name): void
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO tblterms (lmainid, lterms, lrefno) VALUES (:main_id, :name, :refno)'
        );
        $stmt->execute([
            'main_id' => (string) $mainId,
            'name' => $name,
            'refno' => date('YmdHis') . random_int(1, 9999999),
        ]);
    }

    private function seedDefaultsIfEmpty(int $mainId): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT COUNT(*) FROM tblterms WHERE lmainid = :main_id');
        $stmt->execute(['main_id' => (string) $mainId]);
        if ((int) $stmt->fetchColumn() > 0) {
            return;
        }
        foreach (self::DEFAULT_TERMS as $term) {
            $this->insertTerm($mainId, $term);
        }
    }
}
