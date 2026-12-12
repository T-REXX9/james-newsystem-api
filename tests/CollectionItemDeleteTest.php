<?php

declare(strict_types=1);

use App\Database;
use App\Repositories\CollectionRepository;

require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/Support/AuditTrailWriter.php';
require_once __DIR__ . '/../src/Repositories/CollectionRepository.php';

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
if ($pdo instanceof \Pdo\Sqlite) {
    $pdo->createFunction('NOW', static fn (): string => '2026-12-12 09:00:00');
} else {
    @$pdo->sqliteCreateFunction('NOW', static fn (): string => '2026-12-12 09:00:00');
}
$pdo->exec('CREATE TABLE tblcollection (lrefno TEXT PRIMARY KEY, lmain_id INTEGER, lstatus TEXT)');
$pdo->exec('CREATE TABLE tblcollection_item (
    lid INTEGER PRIMARY KEY, lrefno TEXT, lcollection_status TEXT, lpost INTEGER,
    lcustomer TEXT, lcustomer_fname TEXT, lamt REAL, lstatus TEXT
)');
$pdo->exec('CREATE TABLE tblcollection_item_transactions (lid INTEGER PRIMARY KEY, lcollection_itemid INTEGER)');
$pdo->exec('CREATE TABLE tblledger (lid INTEGER PRIMARY KEY, lrefno TEXT, lcollection_id INTEGER, lref_name TEXT)');
$pdo->exec('CREATE TABLE tblaudit_trail (
    lid INTEGER PRIMARY KEY AUTOINCREMENT, lmain_id INTEGER, luser_id INTEGER, lpage TEXT,
    laction TEXT, lrefno TEXT, lreason TEXT, lold_status TEXT, lnew_status TEXT, ldatetime TEXT
)');
$pdo->exec("INSERT INTO tblcollection VALUES ('DCR-A', 1, 'Posted'), ('DCR-FOREIGN', 2, 'Posted')");
$pdo->exec("INSERT INTO tblcollection_item VALUES
    (11, 'DCR-A', 'Posted', 1, 'cust-1', 'ACME', 500, 'Received'),
    (12, 'DCR-A', 'Posted', 1, 'cust-1', 'ACME', 500, 'Received'),
    (13, 'DCR-A', 'Pending', 0, 'cust-2', 'BETA', 200, 'Received'),
    (21, 'DCR-FOREIGN', 'Posted', 1, 'cust-9', 'OTHER', 900, 'Received')");
$pdo->exec('INSERT INTO tblcollection_item_transactions VALUES (101, 11), (102, 12), (103, 21)');
$pdo->exec("INSERT INTO tblledger VALUES
    (201, 'DCR-A', 11, 'DCR'),
    (202, 'DCR-A', 12, 'DCR'),
    (203, 'OTHER-DOC', 12, 'INV'),
    (204, 'DCR-FOREIGN', 21, 'DCR')");

$databaseReflection = new ReflectionClass(Database::class);
$database = $databaseReflection->newInstanceWithoutConstructor();
$databaseReflection->getProperty('pdo')->setValue($database, $pdo);
$repository = new CollectionRepository($database);

$count = static fn (string $sql): int => (int) $pdo->query($sql)->fetchColumn();
$assert = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};

// Another account's line must be invisible.
$rejected = false;
try {
    $repository->deleteCollectionItem(21, 1, 10);
} catch (RuntimeException $error) {
    $rejected = $error->getMessage() === 'Collection item not found';
}
$assert($rejected, 'Deleting a line from another account must be rejected');
$assert($count('SELECT COUNT(*) FROM tblcollection_item WHERE lid = 21') === 1, 'Foreign line must remain');

// A double-posted line can be deleted on its own.
$repository->deleteCollectionItem(12, 1, 10);
$assert($count('SELECT COUNT(*) FROM tblcollection_item WHERE lid = 12') === 0, 'Posted duplicate line must be deleted');
$assert($count('SELECT COUNT(*) FROM tblcollection_item WHERE lrefno = \'DCR-A\'') === 2, 'Other lines on the DCR must remain');
$assert($count('SELECT COUNT(*) FROM tblledger WHERE lid = 202') === 0, 'DCR ledger row of the deleted line must be removed');
$assert($count('SELECT COUNT(*) FROM tblledger WHERE lid IN (201, 203, 204)') === 3, 'Unrelated ledger rows must remain');
$assert($count('SELECT COUNT(*) FROM tblcollection_item_transactions WHERE lcollection_itemid = 12') === 0, 'Line transactions must be removed');
$assert($count('SELECT COUNT(*) FROM tblcollection WHERE lrefno = \'DCR-A\'') === 1, 'DCR header must remain');

// Unposted lines still delete as before.
$repository->deleteCollectionItem(13, 1, 10);
$assert($count('SELECT COUNT(*) FROM tblcollection_item WHERE lid = 13') === 0, 'Pending line must be deleted');

echo "PASS: single DCR payment lines (posted or pending) delete with ledger cleanup, account scope\n";
