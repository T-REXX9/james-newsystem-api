<?php

declare(strict_types=1);

namespace App\Services;

use App\Config;
use App\Support\Env;
use App\Support\PostedSalesDocumentSql;
use PDO;
use RuntimeException;

/**
 * Safely merge a corporate SQL dump into the live application database.
 *
 * Guarantees against the live (target) database:
 * - Never DROP / TRUNCATE / DELETE tables or rows
 * - Never modifies existing rows -- unless the caller explicitly enables
 *   product price updates, in which case only current product price columns
 *   are overwritten. Freight Charge rows merge by reference and get fresh
 *   local IDs; other tables use add-only INSERT IGNORE merges.
 * - Only shared columns that already exist on the target are written
 * - Tables present only in the dump are skipped (not created)
 * - Target-only tables and columns are left untouched
 *
 * The dump is loaded into a temporary staging database first (DROPs there are fine).
 */
final class CorporateDumpImportService
{
    private const STAGING_DB_PREFIX = 'corp_import_stg_';
    private const MAX_DUMP_BYTES = 2147483648; // 2 GiB
    private const MYSQL_STAGING_INIT_COMMAND = 'SET SESSION foreign_key_checks=0; SET SESSION unique_checks=0;';

    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @return array{
     *   staging_database: string,
     *   tables_merged: int,
     *   tables_skipped_missing: list<string>,
     *   tables_skipped_keyless: list<string>,
     *   tables_skipped_no_shared_columns: list<string>,
     *   affected_rows: int,
     *   rows_not_inserted: int,
     *   tables_with_uninserted_rows: list<string>,
     *   details: list<string>
     * }
     */
    public function importDumpFile(string $dumpPath, bool $overwriteProductPrices = false): array
    {
        if (!is_file($dumpPath) || !is_readable($dumpPath)) {
            throw new RuntimeException('Dump file is missing or unreadable');
        }

        $bytes = filesize($dumpPath);
        if ($bytes === false || $bytes <= 0) {
            throw new RuntimeException('Dump file is empty');
        }
        if ($bytes > self::MAX_DUMP_BYTES) {
            throw new RuntimeException('Dump file exceeds the 2 GiB import limit');
        }

        $targetDb = trim($this->config->dbName);
        if ($targetDb === '' || !preg_match('/^[A-Za-z0-9_]+$/', $targetDb)) {
            throw new RuntimeException('Target database name is not configured');
        }

        $stagingDb = self::STAGING_DB_PREFIX . date('YmdHis') . '_' . bin2hex(random_bytes(3));
        $admin = $this->adminPdo();

        try {
            $admin->exec(
                'CREATE DATABASE `' . str_replace('`', '``', $stagingDb) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
            );
            $this->loadDumpIntoDatabase($dumpPath, $stagingDb);
            $duplicates = $this->removeDuplicateSalesDocuments($admin, $stagingDb, $targetDb);
            $report = $this->mergeStagingIntoTarget($admin, $stagingDb, $targetDb, $overwriteProductPrices);
            if ($duplicates['skipped'] !== []) {
                $report['rows_not_inserted'] += $duplicates['rows'];
                $report['tables_with_uninserted_rows'][] = sprintf(
                    'duplicate sales documents already in this system (%d): %s',
                    count($duplicates['skipped']),
                    implode(', ', array_slice(array_column($duplicates['skipped'], 'number'), 0, 50))
                );
            }
            if ($duplicates['review'] !== []) {
                $report['details'][] = sprintf(
                    'Review: %d dump sales documents repeat an existing sale but carry payments, returns, or freight charges, so they were imported: %s',
                    count($duplicates['review']),
                    implode(', ', array_slice(array_column($duplicates['review'], 'number'), 0, 50))
                );
            }
            $report['duplicate_sales_documents_skipped'] = $duplicates['skipped'];
            $report['duplicate_sales_documents_review'] = $duplicates['review'];
            $report['staging_database'] = $stagingDb;
            return $report;
        } finally {
            try {
                $admin->exec('DROP DATABASE IF EXISTS `' . str_replace('`', '``', $stagingDb) . '`');
            } catch (\Throwable) {
                // Best-effort cleanup; original error (if any) already thrown.
            }
        }
    }

    /**
     * Normalize MariaDB / MySQL dump quirks so the dump can load into the staging server.
     * InnoDB tables use DYNAMIC rows in staging to keep long variable-width values
     * off-page and avoid production servers rejecting otherwise valid wide tables.
     */
    public static function transformDumpLine(string $line): string
    {
        $line = preg_replace('/DEFAULT\s+CURRENT_DATE(\(\))?/i', 'DEFAULT NULL', $line) ?? $line;
        $line = preg_replace('/DEFAULT\s+\(?\s*CURDATE\s*\(\s*\)\s*\)?/i', 'DEFAULT NULL', $line) ?? $line;
        $line = preg_replace('/ON\s+UPDATE\s+CURRENT_DATE(\(\))?/i', '', $line) ?? $line;
        $line = str_ireplace('utf8mb4_0900_ai_ci', 'utf8mb4_unicode_ci', $line);
        $line = preg_replace('/DEFINER=`[^`]+`@`[^`]+`/', '', $line) ?? $line;

        if (preg_match('/\)\s*ENGINE\s*=\s*InnoDB\b/i', $line)) {
            if (preg_match('/\bROW_FORMAT\s*=\s*[A-Za-z]+/i', $line)) {
                $line = preg_replace('/\bROW_FORMAT\s*=\s*[A-Za-z]+/i', 'ROW_FORMAT=DYNAMIC', $line, 1) ?? $line;
            } else {
                $line = preg_replace('/\bENGINE\s*=\s*InnoDB\b/i', '$0 ROW_FORMAT=DYNAMIC', $line, 1) ?? $line;
            }
        }

        return $line;
    }

    /**
     * Normalize a complete CREATE TABLE statement for the staging database.
     * Older InnoDB versions can still reject wide DYNAMIC tables when many
     * latin1 VARCHAR(255) fields remain ineligible for overflow-page storage.
     * Widening unindexed VARCHAR(255) fields by one character makes them
     * eligible, without changing the uploaded dump or the live target schema.
     */
    public static function transformCreateTableStatement(string $statement): string
    {
        $lines = preg_split('/(?<=\n)/', $statement) ?: [$statement];
        $statement = implode('', array_map(self::transformDumpLine(...), $lines));

        if (!preg_match('/\bCREATE\s+TABLE\b/i', $statement)
            || !preg_match('/\bENGINE\s*=\s*InnoDB\b/i', $statement)) {
            return $statement;
        }

        $indexedColumns = [];
        preg_match_all(
            '/\b(?:PRIMARY\s+KEY|UNIQUE\s+(?:KEY|INDEX)|(?:KEY|INDEX)|FOREIGN\s+KEY)\s*(?:`[^`]+`\s*)?\(([^)]*)\)/i',
            $statement,
            $indexMatches
        );
        foreach ($indexMatches[1] ?? [] as $indexColumns) {
            preg_match_all('/`([^`]+)`/', $indexColumns, $columnMatches);
            foreach ($columnMatches[1] ?? [] as $column) {
                $indexedColumns[$column] = true;
            }
        }

        return preg_replace_callback(
            '/^(\s*`([^`]+)`\s+VARCHAR\s*\(\s*)255(\s*\))/im',
            static function (array $matches) use ($indexedColumns): string {
                if (isset($indexedColumns[$matches[2]])) {
                    return $matches[0];
                }
                return $matches[1] . '256' . $matches[3];
            },
            $statement
        ) ?? $statement;
    }

    /**
     * Per-table columns the corporate import is allowed to OVERWRITE on an
     * existing row (key collision). Every table not listed here stays strictly
     * add-only (INSERT IGNORE) so live data is never modified.
     *
     * Scope: product pricing only -- the imported price should win. Prices live
     * in tblinventory_price (lprice_amt is the current amount the app reads via
     * "latest row wins"), with tblinventory carrying the legacy denormalized
     * price columns. Only the CURRENT price amount is refreshed.
     *
     * @var array<string, list<string>>
     */
    private const PRICE_UPSERT_COLUMNS = [
        'tblinventory_price' => ['lprice_amt'],
        'tblinventory' => ['lprice', 'lsuppprice'],
    ];

    /** Tables whose `lid` is a local surrogate ID, not a portable record key. */
    private const FREIGHT_CHARGE_TABLES = ['tbldebit_memo', 'tbldebit_memo_items'];

    /**
     * @param list<string> $updatableColumns Columns allowed to be overwritten on
     *        key collision. Empty (the default) keeps the strict add-only
     *        INSERT IGNORE behaviour for every non-pricing table.
     * @return array{sql: string, mode: string}|null
     */
    public static function buildMergeSql(
        string $targetDb,
        string $sourceDb,
        string $table,
        array $sharedColumns,
        array $updatableColumns = []
    ): ?array {
        if ($sharedColumns === []) {
            return null;
        }

        $quote = static fn (string $identifier): string => '`' . str_replace('`', '``', $identifier) . '`';
        $qualified = static fn (string $database, string $tableName): string => sprintf(
            '%s.%s',
            $quote($database),
            $quote($tableName)
        );

        $columnList = implode(', ', array_map($quote, $sharedColumns));

        // Only refresh columns that are both allowed AND actually present in the
        // shared column set for this dump/target pair.
        $sharedSet = array_fill_keys($sharedColumns, true);
        $updates = [];
        foreach ($updatableColumns as $column) {
            if (isset($sharedSet[$column])) {
                $updates[] = sprintf('%s = VALUES(%s)', $quote($column), $quote($column));
            }
        }

        if ($updates !== []) {
            return [
                'mode' => 'upsert',
                'sql' => sprintf(
                    'INSERT INTO %s (%s) SELECT %s FROM %s ON DUPLICATE KEY UPDATE %s',
                    $qualified($targetDb, $table),
                    $columnList,
                    $columnList,
                    $qualified($sourceDb, $table),
                    implode(', ', $updates)
                ),
            ];
        }

        return [
            'mode' => 'insert_ignore',
            'sql' => sprintf(
                'INSERT IGNORE INTO %s (%s) SELECT %s FROM %s',
                $qualified($targetDb, $table),
                $columnList,
                $columnList,
                $qualified($sourceDb, $table)
            ),
        ];
    }

    /**
     * Freight Charge references are portable; their auto-increment `lid` values
     * are not. Omit `lid` so a collision with an unrelated local row cannot
     * silently discard an otherwise missing Freight Charge.
     *
     * @param list<string> $sharedColumns
     * @return array{sql: string, mode: string}|null
     */
    private static function buildFreightChargeMergeSql(string $targetDb, string $sourceDb, string $table, array $sharedColumns): ?array
    {
        $columns = array_values(array_filter($sharedColumns, static fn (string $column): bool => $column !== 'lid'));
        $required = $table === 'tbldebit_memo' ? ['lrefno', 'lmain_id'] : ['lrefno'];
        if (array_diff($required, $columns) !== []) {
            return null;
        }

        $quote = static fn (string $identifier): string => '`' . str_replace('`', '``', $identifier) . '`';
        $target = $quote($targetDb) . '.' . $quote($table);
        $source = $quote($sourceDb) . '.' . $quote($table);
        $columnList = implode(', ', array_map($quote, $columns));

        if ($table === 'tbldebit_memo') {
            $referenceMatches = ['t.`lrefno` <=> s.`lrefno`'];
            if (in_array('ldm_no', $columns, true)) {
                $referenceMatches[] = "(COALESCE(TRIM(s.`ldm_no`), '') <> '' AND t.`lmain_id` <=> s.`lmain_id` AND t.`ldm_no` <=> s.`ldm_no`)";
            }
            return [
                'mode' => 'freight_reference_merge',
                'sql' => sprintf(
                    'INSERT IGNORE INTO %s (%s) SELECT %s FROM %s s WHERE NOT EXISTS (SELECT 1 FROM %s t WHERE %s)',
                    $target,
                    $columnList,
                    implode(', ', array_map(static fn (string $column): string => 's.' . $quote($column), $columns)),
                    $source,
                    $target,
                    implode(' OR ', $referenceMatches)
                ),
            ];
        }

        $matches = [];
        foreach ($columns as $column) {
            $matches[] = sprintf('t.%s <=> s.%s', $quote($column), $quote($column));
        }
        // A non-empty lgenrefno is the stable item identity. For legacy schemas
        // without it, or legacy rows without a value, compare shared values.
        if (in_array('lgenrefno', $columns, true)) {
            $sameItem = '((COALESCE(TRIM(s.`lgenrefno`), \'\') <> \'\' AND t.`lrefno` <=> s.`lrefno` AND t.`lgenrefno` <=> s.`lgenrefno`)'
                . ' OR (COALESCE(TRIM(s.`lgenrefno`), \'\') = \'\' AND ' . implode(' AND ', $matches) . '))';
        } else {
            $sameItem = '(' . implode(' AND ', $matches) . ')';
        }

        return [
            'mode' => 'freight_reference_merge',
            'sql' => sprintf(
                'INSERT IGNORE INTO %s (%s) SELECT %s FROM %s s WHERE NOT EXISTS (SELECT 1 FROM %s t WHERE %s)',
                $target,
                $columnList,
                implode(', ', array_map(static fn (string $column): string => 's.' . $quote($column), $columns)),
                $source,
                $target,
                $sameItem
            ),
        ];
    }

    private function adminPdo(): PDO
    {
        [$user, $pass] = $this->importDatabaseCredentials();

        try {
            return new PDO(
                sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $this->config->dbHost, $this->config->dbPort),
                $user,
                $pass,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]
            );
        } catch (\PDOException $error) {
            throw new RuntimeException(
                'Unable to connect as the corporate-import MySQL admin user'
                . ' (set CORPORATE_IMPORT_MYSQL_USER / CORPORATE_IMPORT_MYSQL_PASS). '
                . $error->getMessage()
            );
        }
    }

    private function loadDumpIntoDatabase(string $dumpPath, string $database): void
    {
        $mysql = $this->resolveMysqlBinary();
        [$user, $pass] = $this->importDatabaseCredentials();

        $isGzip = str_ends_with(strtolower($dumpPath), '.gz');
        $command = [
            $mysql,
            '--host=' . $this->config->dbHost,
            '--port=' . (string) $this->config->dbPort,
            '--user=' . $user,
            '--default-character-set=utf8mb4',
            '--max_allowed_packet=1G',
            '--init-command=' . self::MYSQL_STAGING_INIT_COMMAND,
            $database,
        ];

        $env = $this->buildProcessEnv($pass);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes, null, $env);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start mysql for corporate dump import');
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $lineBuffer = '';
        $createTableBuffer = '';
        $streamError = null;

        try {
            $source = $isGzip
                ? popen('gzip -dc ' . escapeshellarg($dumpPath), 'rb')
                : fopen($dumpPath, 'rb');
            if ($source === false) {
                throw new RuntimeException('Unable to open dump file for reading');
            }

            try {
                while (!feof($source)) {
                    $chunk = fread($source, 1024 * 256);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $lineBuffer .= $chunk;
                    while (($newline = strpos($lineBuffer, "\n")) !== false) {
                        $line = substr($lineBuffer, 0, $newline + 1);
                        $lineBuffer = substr($lineBuffer, $newline + 1);
                        if ($createTableBuffer !== '' || preg_match('/^\s*CREATE\s+TABLE\b/i', $line)) {
                            $createTableBuffer .= $line;
                            if (str_ends_with(rtrim($line), ';')) {
                                $this->writeToMysqlPipe(
                                    $pipes[0],
                                    self::transformCreateTableStatement($createTableBuffer),
                                    $pipes[1],
                                    $pipes[2],
                                    $stdout,
                                    $stderr
                                );
                                $createTableBuffer = '';
                            }
                            continue;
                        }
                        $this->writeToMysqlPipe($pipes[0], self::transformDumpLine($line), $pipes[1], $pipes[2], $stdout, $stderr);
                    }
                }
                if ($lineBuffer !== '') {
                    if ($createTableBuffer !== '' || preg_match('/^\s*CREATE\s+TABLE\b/i', $lineBuffer)) {
                        $createTableBuffer .= $lineBuffer;
                        $this->writeToMysqlPipe(
                            $pipes[0],
                            self::transformCreateTableStatement($createTableBuffer),
                            $pipes[1],
                            $pipes[2],
                            $stdout,
                            $stderr
                        );
                    } else {
                        $this->writeToMysqlPipe($pipes[0], self::transformDumpLine($lineBuffer), $pipes[1], $pipes[2], $stdout, $stderr);
                    }
                } elseif ($createTableBuffer !== '') {
                    $this->writeToMysqlPipe(
                        $pipes[0],
                        self::transformCreateTableStatement($createTableBuffer),
                        $pipes[1],
                        $pipes[2],
                        $stdout,
                        $stderr
                    );
                }
            } finally {
                if ($isGzip) {
                    pclose($source);
                } else {
                    fclose($source);
                }
            }
        } catch (\Throwable $error) {
            // The mysql process can exit before stdin finishes. Preserve its
            // stderr below instead of losing the actionable SQL/MySQL error.
            $streamError = $error;
        } finally {
            fclose($pipes[0]);
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
        }

        if ($streamError !== null) {
            throw new RuntimeException(
                'Loading corporate dump into staging stopped while streaming'
                . ': ' . $streamError->getMessage()
                . ($stderr !== '' ? ' | mysql stderr: ' . trim($stderr) : '')
                . ($stdout !== '' ? ' | mysql stdout: ' . trim($stdout) : '')
            );
        }

        if ($exit !== 0) {
            throw new RuntimeException(
                'Loading corporate dump into staging failed'
                . ($stderr !== '' ? ': ' . trim($stderr) : '')
                . ($stdout !== '' ? ' | ' . trim($stdout) : '')
            );
        }
    }

    /**
     * @param resource $stdin
     * @param resource $stdoutPipe
     * @param resource $stderrPipe
     */
    private function writeToMysqlPipe($stdin, string $payload, $stdoutPipe, $stderrPipe, string &$stdout, string &$stderr): void
    {
        $written = 0;
        $toWrite = strlen($payload);
        while ($written < $toWrite) {
            $bytes = fwrite($stdin, substr($payload, $written));
            if ($bytes === false || $bytes === 0) {
                throw new RuntimeException('mysql stopped accepting dump data');
            }
            $written += $bytes;
            $stdout .= (string) fread($stdoutPipe, 8192);
            $stderr .= (string) fread($stderrPipe, 8192);
        }
    }

    /**
     * @return array{
     *   tables_merged: int,
     *   tables_skipped_missing: list<string>,
     *   tables_skipped_keyless: list<string>,
     *   tables_skipped_no_shared_columns: list<string>,
     *   affected_rows: int,
     *   rows_not_inserted: int,
     *   tables_with_uninserted_rows: list<string>,
     *   details: list<string>
     * }
     */
    /**
     * Dump rows merge by `lid`, so a document the live system already has
     * under another `lid` (same reference, or a second posted copy for the
     * same Sales Order) would be added again with its own items, stock-out,
     * and ledger debit. Remove those documents and their rows from staging so
     * the live copy stays the only one. Copies carrying payments, returns, or
     * freight charges are kept (and reported) so those records keep a target.
     *
     * @return array{skipped: list<array<string, mixed>>, review: list<array<string, mixed>>, rows: int}
     */
    private function removeDuplicateSalesDocuments(PDO $pdo, string $stagingDb, string $targetDb): array
    {
        $quote = static fn (string $identifier): string => '`' . str_replace('`', '``', $identifier) . '`';
        $types = [
            'order_slip' => ['tbldelivery_receipt', PostedSalesDocumentSql::deliveryReceiptIsPosted('__doc__'), ['lcancel'], 'tbldelivery_receipt_items', 'lor_refno'],
            'invoice' => ['tblinvoice_list', PostedSalesDocumentSql::invoiceIsPosted('__doc__'), ['lcancel', 'lcancel_invoice', 'lstatus'], 'tblinvoice_itemrec', 'linvoice_refno'],
        ];
        $dependents = [
            ['tblcollection_item_transactions', 'ltransaction_refno'],
            ['tblcredit_return_item', 'ltransaction_item_id'],
            ['tbldebit_memo', 'ltrans_refno'],
        ];
        $hasColumns = function (string $database, string $table, array $columns) use ($pdo): bool {
            $names = array_column($this->listColumns($pdo, $database, $table), 'name');
            return $names !== [] && array_diff($columns, $names) === [];
        };

        $skipped = [];
        $review = [];
        $rows = 0;
        foreach ($types as $type => [$table, $postedSql, $statusColumns, $itemsTable, $itemsRef]) {
            $required = array_merge(['lid', 'lrefno', 'lmain_id', 'lsales_refno', 'linvoice_no'], $statusColumns);
            if (!$hasColumns($stagingDb, $table, $required) || !$hasColumns($targetDb, $table, $required)) {
                continue;
            }
            $staging = $quote($stagingDb) . '.' . $quote($table);
            $target = $quote($targetDb) . '.' . $quote($table);

            // Only rows the merge would add: their `lid` is not in the live table.
            $candidates = $pdo->query(sprintf(
                'SELECT s.lid, s.lrefno, s.lmain_id, s.lsales_refno, s.linvoice_no, (%s) AS posted
                   FROM %s s LEFT JOIN %s t ON t.lid = s.lid
                  WHERE t.lid IS NULL AND COALESCE(s.lrefno, \'\') <> \'\'',
                str_replace('__doc__', 's', $postedSql),
                $staging,
                $target
            ))->fetchAll(PDO::FETCH_ASSOC);
            if ($candidates === []) {
                continue;
            }

            $sameReference = $pdo->prepare("SELECT 1 FROM {$target} WHERE lrefno = :refno LIMIT 1");
            $sameSale = $pdo->prepare(sprintf(
                'SELECT t.lrefno FROM %s t WHERE t.lsales_refno = :sales_refno AND t.lmain_id = :main_id AND %s LIMIT 1',
                $target,
                str_replace('__doc__', 't', $postedSql)
            ));
            $dependentChecks = [];
            foreach ($dependents as [$dependentTable, $column]) {
                if ($hasColumns($stagingDb, $dependentTable, [$column])) {
                    $dependentChecks[] = $pdo->prepare(sprintf(
                        'SELECT 1 FROM %s.%s WHERE %s = :refno LIMIT 1',
                        $quote($stagingDb),
                        $quote($dependentTable),
                        $quote($column)
                    ));
                }
            }

            $remove = [];
            foreach ($candidates as $document) {
                $refno = (string) $document['lrefno'];
                $sameReference->execute(['refno' => $refno]);
                $existing = $sameReference->fetchColumn() !== false ? $refno : null;
                $reason = 'same reference';
                if ($existing === null && (int) $document['posted'] === 1 && trim((string) $document['lsales_refno']) !== '') {
                    $sameSale->execute(['sales_refno' => $document['lsales_refno'], 'main_id' => $document['lmain_id']]);
                    $existing = $sameSale->fetchColumn() ?: null;
                    $reason = 'sales order already has a posted copy';
                    if ($existing !== null) {
                        foreach ($dependentChecks as $check) {
                            $check->execute(['refno' => $refno]);
                            if ($check->fetchColumn() !== false) {
                                $review[] = ['type' => $type, 'number' => (string) $document['linvoice_no'], 'refno' => $refno, 'existing_refno' => $existing];
                                continue 2;
                            }
                        }
                    }
                }
                if ($existing === null) {
                    continue;
                }
                $skipped[] = ['type' => $type, 'number' => (string) $document['linvoice_no'], 'refno' => $refno, 'existing_refno' => $existing, 'reason' => $reason];
                $remove[(int) $document['lid']] = $refno;
            }

            // The document's own rows: items, stock-out, and ledger debit.
            $refRows = [[$itemsTable, $itemsRef], ['tblinventory_logs', 'lrefno'], ['tblledger', 'lrefno']];
            foreach (array_chunk($remove, 500, true) as $chunk) {
                $marks = implode(', ', array_fill(0, count($chunk), '?'));
                $stmt = $pdo->prepare("DELETE FROM {$staging} WHERE lid IN ({$marks})");
                $stmt->execute(array_keys($chunk));
                $rows += $stmt->rowCount();
                foreach ($refRows as [$childTable, $column]) {
                    if (!$hasColumns($stagingDb, $childTable, [$column])) {
                        continue;
                    }
                    $stmt = $pdo->prepare(sprintf(
                        'DELETE FROM %s.%s WHERE %s IN (%s)',
                        $quote($stagingDb),
                        $quote($childTable),
                        $quote($column),
                        $marks
                    ));
                    $stmt->execute(array_values($chunk));
                    $rows += $stmt->rowCount();
                }
            }
        }

        return ['skipped' => $skipped, 'review' => $review, 'rows' => $rows];
    }

    private function mergeStagingIntoTarget(
        PDO $pdo,
        string $sourceDb,
        string $targetDb,
        bool $overwriteProductPrices = false
    ): array
    {
        $sourceTables = $this->listBaseTables($pdo, $sourceDb);
        $targetTables = $this->listBaseTables($pdo, $targetDb);
        $targetSet = array_fill_keys($targetTables, true);
        $sourceTables = $this->orderTablesByForeignKeys($pdo, $targetDb, $sourceTables, $targetSet);

        $skippedMissing = [];
        $skippedKeyless = [];
        $skippedNoShared = [];
        $details = [];
        $affectedRows = 0;
        $rowsNotInserted = 0;
        $tablesWithUninsertedRows = [];
        $merged = 0;

        // Keep integrity checks enabled on the live database. The dump is
        // staged separately with checks disabled because mysqldump table order
        // is not guaranteed to follow foreign-key dependencies.
        $pdo->exec('SET SESSION foreign_key_checks = 1');
        $pdo->exec('SET SESSION unique_checks = 1');
        $pdo->exec("SET SESSION sql_mode = ''");

        foreach ($sourceTables as $table) {
            if (!isset($targetSet[$table])) {
                $skippedMissing[] = $table;
                continue;
            }

            $sourceColumns = $this->listColumns($pdo, $sourceDb, $table);
            $targetColumns = $this->listColumns($pdo, $targetDb, $table);
            $targetColumnMap = [];
            foreach ($targetColumns as $column) {
                $targetColumnMap[$column['name']] = $column['extra'];
            }

            $shared = [];
            foreach ($sourceColumns as $column) {
                $name = $column['name'];
                if (!isset($targetColumnMap[$name])) {
                    continue;
                }
                if (str_contains(strtoupper($targetColumnMap[$name]), 'GENERATED')) {
                    continue;
                }
                $shared[] = $name;
            }

            if ($shared === []) {
                $skippedNoShared[] = $table;
                continue;
            }

            $primaryKey = $this->listPrimaryKeyColumns($pdo, $targetDb, $table);
            if ($primaryKey === [] && !$this->hasUniqueKey($pdo, $targetDb, $table)) {
                $skippedKeyless[] = $table;
                continue;
            }

            $plan = in_array($table, self::FREIGHT_CHARGE_TABLES, true)
                ? self::buildFreightChargeMergeSql($targetDb, $sourceDb, $table, $shared)
                : self::buildMergeSql(
                    $targetDb,
                    $sourceDb,
                    $table,
                    $shared,
                    $overwriteProductPrices ? (self::PRICE_UPSERT_COLUMNS[$table] ?? []) : []
                );
            if ($plan === null) {
                $skippedNoShared[] = $table;
                continue;
            }

            $affected = $pdo->exec($plan['sql']);
            if ($affected === false) {
                throw new RuntimeException('Merge failed for table ' . $table);
            }

            $affectedRows += (int) $affected;
            $merged++;
            if ($plan['mode'] !== 'upsert') {
                $countStmt = $pdo->query(sprintf('SELECT COUNT(*) FROM `%s`.`%s`', str_replace('`', '``', $sourceDb), str_replace('`', '``', $table)));
                $sourceCount = (int) $countStmt->fetchColumn();
                $notInserted = max(0, $sourceCount - (int) $affected);
                if ($notInserted > 0) {
                    $rowsNotInserted += $notInserted;
                    $tablesWithUninsertedRows[] = sprintf('%s (%d)', $table, $notInserted);
                }
            }
            if ((int) $affected > 0) {
                $details[] = sprintf('%s: %s affected=%d', $table, $plan['mode'], (int) $affected);
            }
        }

        $pdo->exec('SET SESSION foreign_key_checks = 1');
        $pdo->exec('SET SESSION unique_checks = 1');

        return [
            'tables_merged' => $merged,
            'tables_skipped_missing' => $skippedMissing,
            'tables_skipped_keyless' => $skippedKeyless,
            'tables_skipped_no_shared_columns' => $skippedNoShared,
            'affected_rows' => $affectedRows,
            'rows_not_inserted' => $rowsNotInserted,
            'tables_with_uninserted_rows' => $tablesWithUninsertedRows,
            'details' => $details,
        ];
    }

    /**
     * @return list<string>
     */
    private function listBaseTables(PDO $pdo, string $database): array
    {
        $stmt = $pdo->prepare(
            'SELECT TABLE_NAME
             FROM INFORMATION_SCHEMA.TABLES
             WHERE TABLE_SCHEMA = :database AND TABLE_TYPE = \'BASE TABLE\'
             ORDER BY TABLE_NAME'
        );
        $stmt->execute([':database' => $database]);
        return array_map(static fn (array $row): string => (string) $row['TABLE_NAME'], $stmt->fetchAll());
    }

    /**
     * Parents are merged before children so live foreign-key checks can remain
     * enabled. Any cycle is left in stable source order; MySQL then rejects a
     * row that cannot be inserted safely instead of leaving an orphan behind.
     *
     * @param list<string> $tables
     * @param array<string, true> $targetSet
     * @return list<string>
     */
    private function orderTablesByForeignKeys(PDO $pdo, string $targetDb, array $tables, array $targetSet): array
    {
        $tableSet = array_fill_keys($tables, true);
        $children = [];
        $incoming = array_fill_keys($tables, 0);
        $stmt = $pdo->prepare(
            'SELECT TABLE_NAME, REFERENCED_TABLE_NAME
             FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = :database
               AND REFERENCED_TABLE_SCHEMA = :referenced_database
               AND REFERENCED_TABLE_NAME IS NOT NULL'
        );
        $stmt->execute(['database' => $targetDb, 'referenced_database' => $targetDb]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $child = (string) $row['TABLE_NAME'];
            $parent = (string) $row['REFERENCED_TABLE_NAME'];
            if ($child === $parent || !isset($tableSet[$child], $tableSet[$parent], $targetSet[$child], $targetSet[$parent])) {
                continue;
            }
            if (isset($children[$parent][$child])) {
                continue;
            }
            $children[$parent][$child] = true;
            $incoming[$child]++;
        }

        $queue = [];
        foreach ($tables as $table) {
            if ($incoming[$table] === 0) {
                $queue[] = $table;
            }
        }
        $ordered = [];
        $visited = [];
        while ($queue !== []) {
            $table = array_shift($queue);
            if (isset($visited[$table])) {
                continue;
            }
            $visited[$table] = true;
            $ordered[] = $table;
            foreach (array_keys($children[$table] ?? []) as $child) {
                $incoming[$child]--;
                if ($incoming[$child] === 0) {
                    $queue[] = $child;
                }
            }
        }
        foreach ($tables as $table) {
            if (!isset($visited[$table])) {
                $ordered[] = $table;
            }
        }
        return $ordered;
    }

    /**
     * @return list<array{name: string, extra: string}>
     */
    private function listColumns(PDO $pdo, string $database, string $table): array
    {
        $stmt = $pdo->prepare(
            'SELECT COLUMN_NAME, EXTRA
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = :database AND TABLE_NAME = :table
             ORDER BY ORDINAL_POSITION'
        );
        $stmt->execute([':database' => $database, ':table' => $table]);
        return array_map(
            static fn (array $row): array => [
                'name' => (string) $row['COLUMN_NAME'],
                'extra' => (string) ($row['EXTRA'] ?? ''),
            ],
            $stmt->fetchAll()
        );
    }

    /**
     * @return list<string>
     */
    private function listPrimaryKeyColumns(PDO $pdo, string $database, string $table): array
    {
        $stmt = $pdo->prepare(
            'SELECT COLUMN_NAME
             FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA = :database
               AND TABLE_NAME = :table
               AND CONSTRAINT_NAME = \'PRIMARY\'
             ORDER BY ORDINAL_POSITION'
        );
        $stmt->execute([':database' => $database, ':table' => $table]);
        return array_map(static fn (array $row): string => (string) $row['COLUMN_NAME'], $stmt->fetchAll());
    }

    private function hasUniqueKey(PDO $pdo, string $database, string $table): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = :database
               AND TABLE_NAME = :table
               AND CONSTRAINT_TYPE IN (\'PRIMARY KEY\', \'UNIQUE\')'
        );
        $stmt->execute([':database' => $database, ':table' => $table]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private function resolveMysqlBinary(): string
    {
        $configured = trim((string) Env::get('MYSQL_PATH', ''));
        return $configured !== '' ? $configured : 'mysql';
    }

    /**
     * Use an explicitly configured import account when provided. Otherwise the
     * importer must use the same working database account as the application,
     * never an implicit root@localhost connection.
     *
     * @return array{0: string, 1: string}
     */
    private function importDatabaseCredentials(): array
    {
        $configuredUser = trim((string) Env::get('CORPORATE_IMPORT_MYSQL_USER', ''));
        if ($configuredUser !== '') {
            return [$configuredUser, (string) Env::get('CORPORATE_IMPORT_MYSQL_PASS', '')];
        }

        $applicationUser = trim($this->config->dbUser);
        if ($applicationUser === '') {
            throw new RuntimeException(
                'Corporate dump import requires DB_USER / DB_PASS or CORPORATE_IMPORT_MYSQL_USER / CORPORATE_IMPORT_MYSQL_PASS.'
            );
        }

        return [$applicationUser, $this->config->dbPass];
    }

    /**
     * @return array<string, string>
     */
    private function buildProcessEnv(string $password): array
    {
        $env = [];
        foreach ($_ENV as $key => $value) {
            if (is_string($key) && (is_string($value) || is_numeric($value))) {
                $env[$key] = (string) $value;
            }
        }
        foreach ($_SERVER as $key => $value) {
            if (is_string($key) && (is_string($value) || is_numeric($value)) && !array_key_exists($key, $env)) {
                $env[$key] = (string) $value;
            }
        }
        $env['MYSQL_PWD'] = $password;
        $env['PATH'] = $env['PATH'] ?? (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin:/opt/homebrew/bin');
        return $env;
    }
}
