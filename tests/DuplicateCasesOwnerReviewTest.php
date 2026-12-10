<?php

declare(strict_types=1);

/**
 * Cases 48 and 54: the owner decides on duplicates, with the evidence shown.
 * - Case 48: the Duplicate Customers list pairs customers that share a
 *   contact person or a street address, not only a name/phone/TIN.
 * - Case 54: a Master User can approve a duplicate prospect whose exact
 *   name already exists.
 *
 * Run: php tests/DuplicateCasesOwnerReviewTest.php (uses and cleans up local test rows)
 */

require __DIR__ . '/../src/bootstrap.php';

use App\Database;
use App\Repositories\CustomerDatabaseRepository;
use App\Repositories\CustomerRequestRepository;

$db = new Database(app_config());
$pdo = $db->pdo();
$customers = new CustomerDatabaseRepository($db);
$requests = new CustomerRequestRepository($db);
$mainId = 1;
$failures = [];
$check = static function (bool $passed, string $label) use (&$failures): void {
    echo ($passed ? 'PASS' : 'FAIL') . ": {$label}\n";
    if (!$passed) $failures[] = $label;
};

$stamp = 'Zq' . random_int(100000, 999999);
$sessionIds = [];
$requestIds = [];
$create = static function (string $company, array $extra = []) use ($customers, $mainId, &$sessionIds): string {
    $sessionId = 'zztest' . bin2hex(random_bytes(6));
    $sessionIds[] = $sessionId;
    $customers->createCustomer($mainId, 1, array_merge([
        'session_id' => $sessionId,
        'company' => $company,
        'debt_type' => 'Good',
        'status' => 1,
        'phone' => '0917' . random_int(1000000, 9999999),
    ], $extra));
    return $sessionId;
};
$pairFields = static function (string $a, string $b) use ($customers, $mainId): ?array {
    foreach ($customers->findDuplicateCustomerPairs($mainId) as $pair) {
        if (in_array($a, $pair['session_ids'], true) && in_array($b, $pair['session_ids'], true)) {
            return $pair['matched_fields'];
        }
    }
    return null;
};

try {
    // Case 48: same street address, different names and phones.
    $addressA = $create("{$stamp} Alpha Motor Works", ['address' => "{$stamp} 527 J. Salinga St., Mandaluyong City"]);
    $addressB = $create("{$stamp} Omega Moto Shop", ['address' => "{$stamp} 527 J.Salinga St, Mandaluyong City"]);
    $check(in_array('address', $pairFields($addressA, $addressB) ?? [], true), 'customers at the same street address are paired');

    // Case 48: same contact person, different names and addresses.
    $personA = $create("{$stamp} Bravo Diesel");
    $personB = $create("{$stamp} Kilo Calibration");
    foreach ([$personA, $personB] as $sessionId) {
        $pdo->prepare('INSERT INTO tblcontact_person (lmainid, lrefno, lfname, llname) VALUES (?, ?, ?, ?)')
            ->execute([$mainId, $sessionId, 'Rosendo' . $stamp, 'Dimaculangan']);
    }
    $check(in_array('contact_person', $pairFields($personA, $personB) ?? [], true), 'customers with the same contact person are paired');

    // A town alone is not a match.
    $townA = $create("{$stamp} Charlie Parts", ['address' => 'City of Tabuk, Kalinga']);
    $townB = $create("{$stamp} Delta Supply", ['address' => 'City of Tabuk, Kalinga']);
    $check($pairFields($townA, $townB) === null, 'a shared town alone is not treated as the same address');

    // Case 54: the owner can approve an exact-name duplicate prospect.
    $staffId = (int) $pdo->query(
        "SELECT lid FROM tblaccount WHERE ltype <> 1 AND TRIM(CONCAT(COALESCE(lfname, ''), COALESCE(llname, ''))) <> '' ORDER BY lid LIMIT 1"
    )->fetchColumn();
    $create("{$stamp} Echo Calibration");
    $pending = $requests->createDuplicateProspect($mainId, $staffId, [
        'company' => "{$stamp} Echo Calibration",
        'status' => 3,
        'profile_type' => 'Prospect',
        'refer_by' => 'Walk-in',
        'duplicate_override_reason' => 'Different branch in Batangas',
    ]);
    $requestIds[] = $pending['id'];
    $result = $requests->review($mainId, $pending['contact_id'], $pending['id'], 1, 'approved', '');
    if (($result['contact_id'] ?? '') !== '') $sessionIds[] = (string) $result['contact_id'];
    $check(($result['status'] ?? '') === 'approved' && str_starts_with((string) $result['contact_id'], 'pending-prospect-') === false,
        'a Master User can approve a duplicate prospect with an existing exact name');
} catch (Throwable $error) {
    $check(false, 'unexpected error: ' . $error->getMessage());
} finally {
    foreach ($requestIds as $id) {
        $pdo->prepare('DELETE FROM customer_requests WHERE id = ?')->execute([$id]);
    }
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
    $pdo->exec("DELETE FROM tblaudit_trail WHERE lpage = 'Customer Requests' AND lrefno IN (" . ($requestIds === [] ? "''" : implode(',', array_map([$pdo, 'quote'], $requestIds))) . ')');
}

echo $failures === [] ? "Duplicate owner review (cases 48, 54): all checks passed\n" : '';
exit($failures === [] ? 0 : 1);
