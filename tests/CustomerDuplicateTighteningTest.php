<?php

declare(strict_types=1);

/**
 * Case 169: customer duplicate checks.
 * - Names that differ only by generic business words are flagged as similar.
 * - An identical company name cannot be overridden with a reason.
 * - Case 54: a Master User approving the duplicate request can let it through.
 * - A shared TIN can still be overridden with a reason.
 * - The Contacts create endpoint refuses matching customers.
 *
 * Run: php tests/CustomerDuplicateTighteningTest.php (uses and cleans up local test rows)
 */

require __DIR__ . '/../src/bootstrap.php';

use App\Database;
use App\Repositories\ContactsRepository;
use App\Repositories\CustomerDatabaseRepository;

$db = new Database(app_config());
$pdo = $db->pdo();
$customers = new CustomerDatabaseRepository($db);
$mainId = 1;
$failures = [];
$check = static function (bool $passed, string $label) use (&$failures): void {
    echo ($passed ? 'PASS' : 'FAIL') . ": {$label}\n";
    if (!$passed) $failures[] = $label;
};
$throws = static function (callable $action): string {
    try {
        $action();
    } catch (Throwable $error) {
        return $error->getMessage();
    }
    return '';
};

$stamp = 'Zq' . random_int(100000, 999999);
$sessionIds = [];
$create = static function (string $company, array $extra = [], bool $masterApproved = false) use ($customers, $mainId, &$sessionIds): array {
    $sessionId = 'zztest' . bin2hex(random_bytes(6));
    $sessionIds[] = $sessionId;
    return $customers->createCustomer($mainId, 1, array_merge([
        'session_id' => $sessionId,
        'company' => $company,
        'debt_type' => 'Good',
        'status' => 1,
        'phone' => '0917' . random_int(1000000, 9999999),
    ], $extra), $masterApproved);
};
$similar = static fn (string $company): array => array_column(
    $customers->findSimilarCustomers($mainId, ['company' => $company]),
    'company'
);

try {
    $create("{$stamp} DIESEL");
    $create("{$stamp} B&M CALIBRATION CENTER");
    $create("{$stamp}tin Trading", ['tin' => '123-456-789-000']);

    $check(in_array("{$stamp} DIESEL", $similar("{$stamp} Diesel Calibration Service Center"), true),
        'generic suffixes do not hide a short core name');
    $check(in_array("{$stamp} B&M CALIBRATION CENTER", $similar("{$stamp} B AND M Calibration Services Co."), true),
        '"&" and "AND" are treated alike');
    $check(!in_array("{$stamp} DIESEL", $similar("Unrelated Motor Parts Trading"), true),
        'a different core name is not flagged');

    $message = $throws(static fn () => $create(" {$stamp} diesel ", [
        'duplicate_override_confirmed' => true,
        'duplicate_override_reason' => 'Different branch',
    ]));
    $check(str_contains($message, 'already recorded'), 'an identical company name cannot be overridden with a reason');

    $message = $throws(static fn () => $create("{$stamp} diesel", [
        'duplicate_override_confirmed' => true,
        'duplicate_override_reason' => 'Different branch',
    ], true));
    $check($message === '', 'a Master User approval lets an identical company name through');

    $message = $throws(static fn () => $create("{$stamp} Other Name", [
        'tin' => '123456789000',
        'duplicate_override_confirmed' => true,
        'duplicate_override_reason' => 'Sister company shares the TIN',
    ]));
    $check($message === '', 'a shared TIN can still be overridden with a reason');

    $message = $throws(static fn () => (new ContactsRepository($db))->create($mainId, 1, [
        'company' => "{$stamp} Diesel Calibration Center",
    ]));
    $check(str_contains($message, 'similar customer already exists'), 'the Contacts create endpoint refuses a similar customer');
} finally {
    $sessionIds = array_merge($sessionIds, $pdo->query(
        "SELECT lsessionid FROM tblpatient WHERE lcompany LIKE " . $pdo->quote('%' . $stamp . '%')
    )->fetchAll(PDO::FETCH_COLUMN));
    foreach (array_unique($sessionIds) as $sessionId) {
        foreach ([
            'DELETE FROM tblcontact_person WHERE lrefno = ?',
            'DELETE FROM tblpatient_terms WHERE lpatient = ?',
            'DELETE FROM tblpatient_created_at WHERE lsessionid = ?',
            'DELETE FROM tblpatient_delivery_address WHERE lsessionid = ?',
            'DELETE FROM tblpatient_assignment_history WHERE lsessionid = ?',
            'DELETE FROM tblpatient WHERE lsessionid = ?',
        ] as $sql) {
            try {
                $pdo->prepare($sql)->execute([$sessionId]);
            } catch (PDOException) {
                // Optional table or column missing on this database.
            }
        }
    }
}

echo $failures === [] ? "Customer duplicate tightening: all checks passed\n" : '';
exit($failures === [] ? 0 : 1);
