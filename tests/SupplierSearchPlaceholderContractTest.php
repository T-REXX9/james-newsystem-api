<?php

declare(strict_types=1);

// Native prepares (ATTR_EMULATE_PREPARES = false) reject a named placeholder
// used more than once, which broke supplier search with SQLSTATE[HY093].
$repository = file_get_contents(__DIR__ . '/../src/Repositories/SupplierRepository.php');
$database = file_get_contents(__DIR__ . '/../src/Database.php');
if ($repository === false || $database === false) {
    fwrite(STDERR, "FAIL: unable to read source files\n");
    exit(1);
}

preg_match('/function listSuppliers\(.*?\n    }\n/s', $repository, $match);
$listSuppliers = $match[0] ?? '';

$checks = [
    'database uses native prepared statements' => str_contains($database, 'PDO::ATTR_EMULATE_PREPARES => false'),
    'listSuppliers is found' => $listSuppliers !== '',
    'supplier search uses distinct name and code placeholders' => str_contains($listSuppliers, 'LIKE :search_name')
        && str_contains($listSuppliers, 'LIKE :search_code')
        && !preg_match('/:search\b/', $listSuppliers),
    'both supplier search statements bind each placeholder' => substr_count($listSuppliers, "bindValue('search_name'") === 2
        && substr_count($listSuppliers, "bindValue('search_code'") === 2,
];

foreach ($checks as $label => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
}

echo 'Supplier search placeholder contract: ' . count($checks) . '/' . count($checks) . " passed\n";
