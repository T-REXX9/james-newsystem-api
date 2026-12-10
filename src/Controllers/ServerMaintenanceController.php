<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Response;
use App\Services\AutomaticBackupRunner;
use App\Services\AutomaticBackupSchedulerState;
use App\Services\AutomaticBackupSettings;
use App\Services\AutomaticBackupSettingsStore;
use App\Services\BackupDestinationLister;
use App\Services\CorporateDumpImportService;
use App\Services\CorporateDumpUploadStore;
use App\Services\DatabaseBackupService;
use App\Services\FreightChargesBackupService;
use App\Services\GoogleDriveBackupClient;
use App\Services\GoogleDriveBackupStore;
use App\Support\Exceptions\HttpException;

final class ServerMaintenanceController
{
    public function __construct(
        private readonly DatabaseBackupService $backupService,
        private readonly string $backupDirectory,
        private readonly AutomaticBackupSettingsStore $automaticBackupStore,
        private readonly BackupDestinationLister $destinationLister,
        private readonly AutomaticBackupRunner $automaticBackupRunner,
        private readonly CorporateDumpImportService $corporateDumpImportService,
        private readonly CorporateDumpUploadStore $corporateDumpUploadStore,
        private readonly FreightChargesBackupService $freightChargesBackupService,
        private readonly CorporateDumpUploadStore $freightChargesDumpUploadStore,
        private readonly ?GoogleDriveBackupStore $googleDriveStore = null,
        private readonly ?GoogleDriveBackupClient $googleDriveClient = null,
        private readonly ?AutomaticBackupSchedulerState $schedulerState = null
    ) {
    }

    public function status(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);

        return [
            'database_name' => $this->backupService->databaseName(),
            'backup_available' => $this->backupService->databaseName() !== '',
            'format' => 'sql.gz',
            'description' => 'Full logical dump of the application database (schema, data, routines, triggers, and events).',
            'automatic_backup' => $this->automaticBackupStore->load(),
            'system_storage_path' => $this->automaticBackupRunner->systemStorageRoot(),
            'google_drive' => $this->googleDriveStatus(),
            'scheduler' => $this->schedulerState?->publicStatus(),
            'corporate_dump_import' => [
                'supported_extensions' => ['.sql', '.sql.gz'],
                'max_bytes' => CorporateDumpUploadStore::MAX_BYTES,
                'chunk_max_bytes' => CorporateDumpUploadStore::CHUNK_MAX_BYTES,
                'safety' => 'Merges missing rows from a .sql / .sql.gz dump without dropping, truncating, or deleting live data. Local-only tables and columns stay untouched. Freight Charge rows use their reference values and receive fresh local IDs. Existing product prices are preserved unless you choose to overwrite them. Invoices and order slips this system already has (same reference, or a second posted copy for the same Sales Order) are skipped with their items, stock-out, and ledger rows. The import report lists rows not inserted because they already exist or conflict with a local key.',
            ],
            'freight_charges_backup' => [
                'supported_extension' => '.jsonl.gz',
                'max_bytes' => CorporateDumpUploadStore::MAX_BYTES,
                'chunk_max_bytes' => CorporateDumpUploadStore::CHUNK_MAX_BYTES,
                'safety' => 'Exports all Freight Charges records and item rows. Restore inserts only missing rows, regenerates internal row IDs, never overwrites existing freight data, and does not modify customer ledger entries.',
            ],
        ];
    }

    public function downloadFreightChargesBackup(array $params = [], array $query = [], array $body = []): ?array
    {
        $this->assertMasterUser($body);
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        try {
            $dump = $this->freightChargesBackupService->createDumpGzipFile($this->backupDirectory);
        } catch (\Throwable $error) {
            throw new HttpException(500, $error->getMessage());
        }
        $path = $dump['path'];
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            @unlink($path);
            throw new HttpException(500, 'Unable to read generated Freight Charges backup');
        }

        http_response_code(200);
        header('Content-Type: application/gzip');
        header('Content-Length: ' . (string) $dump['bytes']);
        header('Content-Disposition: attachment; filename="' . $dump['filename'] . '"');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        Response::flush();
        try {
            while (!feof($handle)) {
                $chunk = fread($handle, 1024 * 64);
                if ($chunk === false || $chunk === '') break;
                echo $chunk;
                Response::flush();
            }
        } finally {
            fclose($handle);
            @unlink($path);
        }
        return null;
    }

    public function createFreightChargesDumpUpload(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);
        $filename = trim((string) ($body['filename'] ?? ''));
        $bytes = (int) ($body['bytes'] ?? 0);
        if ($filename === '') throw new HttpException(422, 'filename is required');
        try {
            return $this->freightChargesDumpUploadStore->createSession($filename, $bytes);
        } catch (\Throwable $error) {
            throw new HttpException(422, $error->getMessage());
        }
    }

    public function appendFreightChargesDumpChunk(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);
        $chunk = $body['__raw_body'] ?? null;
        if (!is_string($chunk) || $chunk === '') throw new HttpException(422, 'Chunk body is required');
        try {
            return $this->freightChargesDumpUploadStore->appendChunk(trim((string) ($params['uploadId'] ?? '')), $chunk);
        } catch (\Throwable $error) {
            throw new HttpException(422, $error->getMessage());
        }
    }

    public function restoreFreightChargesDumpUpload(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);
        $uploadId = trim((string) ($params['uploadId'] ?? ''));
        $filename = null;
        $bytes = null;
        if (function_exists('set_time_limit')) @set_time_limit(0);
        try {
            $finalized = $this->freightChargesDumpUploadStore->finalize($uploadId);
            $filename = $finalized['filename'];
            $bytes = $finalized['bytes'];
            $report = $this->freightChargesBackupService->restoreDumpGzipFile($finalized['path']);
            $this->freightChargesDumpUploadStore->deleteSession($uploadId);
            return ['filename' => $filename, 'bytes' => $bytes, 'restore' => $report];
        } catch (HttpException $error) {
            throw $error;
        } catch (\Throwable $error) {
            error_log(json_encode([
                'event' => 'freight_charges_restore_failed',
                'upload_id' => $uploadId,
                'filename' => $filename,
                'bytes' => $bytes,
                'error_class' => $error::class,
                'error_message' => $error->getMessage(),
            ], JSON_UNESCAPED_SLASHES));
            throw new HttpException(422, $error->getMessage());
        }
    }

    public function discardFreightChargesDumpUpload(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);
        $this->freightChargesDumpUploadStore->deleteSession(trim((string) ($params['uploadId'] ?? '')));
        return ['discarded' => true];
    }

    public function createCorporateDumpUpload(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);

        $filename = trim((string) ($body['filename'] ?? ''));
        $bytes = (int) ($body['bytes'] ?? 0);
        if ($filename === '') {
            throw new HttpException(422, 'filename is required');
        }

        try {
            return $this->corporateDumpUploadStore->createSession($filename, $bytes);
        } catch (\Throwable $error) {
            throw new HttpException(422, $error->getMessage());
        }
    }

    public function appendCorporateDumpChunk(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);

        $uploadId = trim((string) ($params['uploadId'] ?? ''));
        $chunk = $body['__raw_body'] ?? null;
        if (!is_string($chunk) || $chunk === '') {
            throw new HttpException(422, 'Chunk body is required');
        }

        try {
            return $this->corporateDumpUploadStore->appendChunk($uploadId, $chunk);
        } catch (\Throwable $error) {
            throw new HttpException(422, $error->getMessage());
        }
    }

    public function importCorporateDumpUpload(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);

        $uploadId = trim((string) ($params['uploadId'] ?? ''));
        $filename = null;
        $bytes = null;
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        try {
            $finalized = $this->corporateDumpUploadStore->finalize($uploadId);
            $filename = $finalized['filename'];
            $bytes = $finalized['bytes'];
            $overwriteProductPrices = filter_var(
                $body['overwrite_product_prices'] ?? false,
                FILTER_VALIDATE_BOOLEAN
            );
            $report = $this->corporateDumpImportService->importDumpFile(
                $finalized['path'],
                $overwriteProductPrices
            );
            $this->corporateDumpUploadStore->deleteSession($uploadId);
            return [
                'filename' => $finalized['filename'],
                'bytes' => $finalized['bytes'],
                'import' => $report,
            ];
        } catch (HttpException $error) {
            throw $error;
        } catch (\Throwable $error) {
            error_log(json_encode([
                'event' => 'corporate_dump_import_failed',
                'upload_id' => $uploadId,
                'filename' => $filename,
                'bytes' => $bytes,
                'error_class' => $error::class,
                'error_message' => $error->getMessage(),
            ], JSON_UNESCAPED_SLASHES));
            throw new HttpException(500, $error->getMessage());
        }
    }

    public function getAutomaticBackup(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);
        return $this->automaticBackupStore->load();
    }

    public function updateAutomaticBackup(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);

        $existing = $this->automaticBackupStore->load();
        $normalized = AutomaticBackupSettings::normalizeAndValidate(array_merge($existing, $body, [
            // Preserve run metadata unless explicitly cleared by the runner.
            'last_success_at' => $existing['last_success_at'] ?? null,
            'last_failure_at' => $existing['last_failure_at'] ?? null,
            'last_failure_message' => $existing['last_failure_message'] ?? null,
            'last_run_key' => $existing['last_run_key'] ?? null,
            'target_status' => $existing['target_status'] ?? [],
        ]));
        if (($normalized['google_drive_enabled'] ?? false) && !($this->googleDriveStore?->isConnected() ?? false)) {
            throw new HttpException(422, 'Connect Google Drive before turning on the Google Drive backup.');
        }

        $this->automaticBackupStore->save($normalized);
        return $normalized;
    }

    public function listBackupDestinations(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);
        return [
            'items' => $this->destinationLister->listDestinations(),
        ];
    }

    public function startGoogleDriveConnect(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);
        try {
            return $this->requireGoogleDriveClient()->startDeviceSignIn(
                (string) ($body['client_id'] ?? ''),
                (string) ($body['client_secret'] ?? '')
            );
        } catch (HttpException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new HttpException(422, $error->getMessage());
        }
    }

    public function pollGoogleDriveConnect(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);
        try {
            return $this->requireGoogleDriveClient()->pollDeviceSignIn();
        } catch (HttpException $error) {
            throw $error;
        } catch (\Throwable $error) {
            throw new HttpException(422, $error->getMessage());
        }
    }

    public function disconnectGoogleDrive(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);
        $this->requireGoogleDriveClient()->disconnect();

        $settings = $this->automaticBackupStore->load();
        if ($settings['google_drive_enabled'] ?? false) {
            $settings['google_drive_enabled'] = false;
            $this->automaticBackupStore->save($settings);
        }

        return ['google_drive' => $this->googleDriveStatus(), 'automatic_backup' => $this->automaticBackupStore->load()];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function googleDriveStatus(): ?array
    {
        return $this->googleDriveStore?->publicStatus();
    }

    private function requireGoogleDriveClient(): GoogleDriveBackupClient
    {
        if ($this->googleDriveClient === null) {
            throw new HttpException(503, 'Google Drive backup is not available on this server.');
        }
        return $this->googleDriveClient;
    }

    public function runAutomaticBackup(array $params = [], array $query = [], array $body = []): array
    {
        $this->assertMasterUser($body);
        // The page queues the run for the cron runner: a full dump plus a cloud upload
        // can outlast the web server's request timeout.
        if (filter_var($body['queue'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            if ($this->schedulerState === null) {
                throw new HttpException(503, 'Backup scheduler is not available on this server.');
            }
            $this->schedulerState->update(['run_requested_at' => date('c')]);
            return ['status' => 'queued', 'scheduler' => $this->schedulerState->publicStatus()];
        }

        $force = filter_var($body['force'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        return $this->automaticBackupRunner->runDue($force);
    }

    /**
     * Builds a full dump, then streams it as a download. Returns null after
     * headers are sent so the router does not wrap the binary response as JSON.
     */
    public function downloadDatabaseBackup(array $params = [], array $query = [], array $body = []): ?array
    {
        $this->assertMasterUser($body);

        if ($this->backupService->databaseName() === '') {
            throw new HttpException(500, 'Database name is not configured');
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        try {
            $dump = $this->backupService->createFullDumpGzipFile($this->backupDirectory);
        } catch (\Throwable $error) {
            throw new HttpException(500, $error->getMessage());
        }

        $path = $dump['path'];
        $filename = $dump['filename'];
        $bytes = $dump['bytes'];

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            @unlink($path);
            throw new HttpException(500, 'Unable to read generated database backup');
        }

        http_response_code(200);
        header('Content-Type: application/gzip');
        header('Content-Length: ' . (string) $bytes);
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Headers: Content-Type, Authorization');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');

        Response::flush();

        try {
            while (!feof($handle)) {
                $chunk = fread($handle, 1024 * 64);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                Response::flush();
            }
        } finally {
            fclose($handle);
            @unlink($path);
        }

        return null;
    }

    private function assertMasterUser(array $body): void
    {
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        if ((string) ($claims['user_type'] ?? '') !== '1') {
            throw new HttpException(403, 'Only the Master User can access server maintenance.');
        }
    }
}
