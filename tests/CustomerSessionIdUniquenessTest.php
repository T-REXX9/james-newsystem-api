<?php

declare(strict_types=1);

/**
 * Live MySQL check: a new customer never gets an ID that another customer has.
 *
 * Run with: php tests/CustomerSessionIdUniquenessTest.php
 */

require __DIR__ . '/../src/bootstrap.php';

use App\Database;
use App\Repositories\ContactsRepository;
use App\Repositories\CustomerDatabaseRepository;
use App\Support\ActivityAuditSafetyNet;

$db = new Database(app_config());
$pdo = $db->pdo();
$mainId = 1;
ActivityAuditSafetyNet::setActor(['sub' => 1, 'main_userid' => $mainId]);
$contacts = new ContactsRepository($db);
$tag = strtoupper(bin2hex(random_bytes(4)));
$failures = 0;
$check = static function (string $label, bool $ok) use (&$failures): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$label}\n";
    $failures += $ok ? 0 : 1;
};
$names = ["Quasar{$tag} Vortex", "Pergola{$tag} Icicle", "Deleted{$tag} Walrus"];

try {
    // Two customers added in the same second, with the random part forced to repeat.
    for ($try = 0; $try < 5; $try++) {
        usleep((int) ((1 - fmod(microtime(true), 1)) * 1000000));
        $second = time();
        mt_srand(7);
        $first = (string) $contacts->create($mainId, 1, ['company' => $names[0]])['id'];
        mt_srand(7);
        $other = (string) $contacts->create($mainId, 1, ['company' => $names[1]])['id'];
        if (time() === $second) {
            break;
        }
        $pdo->prepare('DELETE FROM tblpatient WHERE lcompany IN (?, ?)')->execute([$names[0], $names[1]]);
    }
    $check('both customers were added in the same second', time() === $second);
    $ids = $pdo->prepare('SELECT DISTINCT lsessionid FROM tblpatient WHERE lcompany IN (?, ?)');
    $ids->execute([$names[0], $names[1]]);
    $check('customers added in the same second get different IDs', count($ids->fetchAll()) === 2);
    $check('each ID opens its own customer', ($contacts->show($mainId, $first)['company'] ?? '') === $names[0]
        && ($contacts->show($mainId, $other)['company'] ?? '') === $names[1]);

    $pdo->prepare('INSERT INTO tblpatient (lmain_id, lsessionid, lcompany, ldeleted) VALUES (?, ?, ?, 1)')->execute([$mainId, "{$tag}-DEL", $names[2]]);
    $customers = new CustomerDatabaseRepository($db);
    $candidates = [$first, "{$tag}-DEL", "{$tag}-FREE"];
    $pick = new ReflectionMethod($customers, 'firstUnusedSessionId');
    $check('taken IDs are skipped, also those of deleted customers', $pick->invoke($customers, static function () use (&$candidates): string {
        return (string) array_shift($candidates);
    }) === "{$tag}-FREE");
    $check('a new ID keeps the usual digits-only format', preg_match('/^\d{18,23}$/', $customers->newSessionId($mainId)) === 1);
} finally {
    $rows = $pdo->prepare('SELECT lsessionid FROM tblpatient WHERE lcompany IN (?, ?, ?)');
    $rows->execute($names);
    foreach (array_unique($rows->fetchAll(PDO::FETCH_COLUMN)) as $id) {
        foreach (['tblaudit_trail', 'tblnotifications'] as $table) {
            $pdo->prepare("DELETE FROM {$table} WHERE lrefno = ?")->execute([$id]);
        }
        $pdo->prepare('DELETE FROM tblpatient_created_at WHERE lsessionid = ?')->execute([$id]);
    }
    $pdo->prepare('DELETE FROM tblpatient WHERE lcompany IN (?, ?, ?)')->execute($names);
}

echo $failures === 0 ? "ALL PASSED\n" : "{$failures} FAILED\n";
exit($failures === 0 ? 0 : 1);
