<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$options = getopt('', ['apply', 'archive:', 'customer:', 'confirm-production', 'later-only']);
$config = app_config();
$apply = array_key_exists('apply', $options);
if ($apply && strtolower($config->appEnv) !== 'local' && !isset($options['confirm-production'])) {
    throw new RuntimeException('Apply outside local requires --confirm-production and separate production authorization');
}
if ($apply && trim((string) ($options['archive'] ?? '')) === '') {
    throw new RuntimeException('Apply requires --archive=/secure/path/new-archive.json');
}
$db = new App\Database($config);
if ($apply) {
    $tables = ['tbltransaction', 'tblinvoice_list', 'tbldelivery_receipt', 'tblledger'];
    foreach ($tables as $table) {
        $stmt = $db->pdo()->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        if (strtoupper((string) $stmt->fetchColumn()) !== 'INNODB') throw new RuntimeException('Repair requires transactional table: ' . $table);
    }
}
$result = (new App\Services\SalesDocumentDuplicateRepair($db))->run(
    $apply ? (string) $options['archive'] : null,
    isset($options['customer']) ? (string) $options['customer'] : null,
    array_key_exists('later-only', $options)
);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
