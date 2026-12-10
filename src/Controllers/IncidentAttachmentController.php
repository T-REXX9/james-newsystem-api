<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Http\Response;
use App\Repositories\DailyCallMonitoringRepository;
use App\Support\CustomerMergeRedirectResolver;
use App\Support\Exceptions\HttpException;
use App\Support\IncidentAttachmentStore;
use PDO;

/**
 * Picture/video evidence for customer incident reports (case 188).
 */
final class IncidentAttachmentController
{
    public function __construct(
        private readonly IncidentAttachmentStore $store,
        private readonly DailyCallMonitoringRepository $repo,
        private readonly PDO $pdo,
        private readonly ?CustomerMergeRedirectResolver $redirects = null
    ) {
    }

    public function createUpload(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $viewerUserId] = $this->scope($body, $query);
        $contactId = $this->resolveContactId($mainId, (string) ($body['contact_id'] ?? ''));
        if ($contactId === '') {
            throw new HttpException(422, 'contact_id is required');
        }
        $this->repo->assertCustomerViewAccess($mainId, $contactId, $viewerUserId);

        return $this->store->createSession(
            $mainId,
            $contactId,
            trim((string) ($body['filename'] ?? '')),
            trim((string) ($body['mime'] ?? '')),
            (int) ($body['bytes'] ?? 0)
        );
    }

    public function appendChunk(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId] = $this->scope($body, $query);
        $chunk = $body['__raw_body'] ?? null;
        if (!is_string($chunk) || $chunk === '') {
            throw new HttpException(422, 'Chunk body is required');
        }

        return $this->store->appendChunk($mainId, trim((string) ($params['uploadId'] ?? '')), $chunk);
    }

    public function discardUpload(array $params = [], array $query = [], array $body = []): array
    {
        $this->scope($body, $query);
        $this->store->discard(trim((string) ($params['uploadId'] ?? '')));
        return ['discarded' => true];
    }

    public function download(array $params = [], array $query = [], array $body = []): ?array
    {
        [$mainId] = $this->scope($body, $query);
        $contactId = trim((string) ($params['contactId'] ?? ''));
        $filename = IncidentAttachmentStore::sanitizeFilename(trim((string) ($params['filename'] ?? '')));
        $file = $this->store->resolveForDownload($contactId, $filename);

        // Only files saved on one of this account's incident reports are served.
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM incident_reports WHERE main_id = :main_id AND attachments LIKE :needle LIMIT 1'
        );
        $stmt->execute([
            'main_id' => $mainId,
            'needle' => '%/incident-attachments/' . addcslashes($filename, '%_\\') . '"%',
        ]);
        if ($stmt->fetchColumn() === false) {
            throw new HttpException(404, 'Attachment was not found.');
        }

        $bytes = filesize($file['path']);
        $handle = $bytes === false ? false : fopen($file['path'], 'rb');
        if ($handle === false) {
            throw new HttpException(500, 'Unable to read attachment.');
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        http_response_code(200);
        header('Content-Type: ' . $file['mime']);
        header('Content-Length: ' . (string) $bytes);
        header('Content-Disposition: inline; filename="' . $file['filename'] . '"');
        header('Cache-Control: private, no-store');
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
        }
        return null;
    }

    /** @return array{0: int, 1: int} [mainId, viewerUserId] */
    private function scope(array $body, array $query): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? $query['main_id'] ?? 0);
        if ($viewerUserId <= 0 || $mainId <= 0) {
            throw new HttpException(422, 'main_id and an authenticated account are required');
        }
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        return [$mainId, $viewerUserId];
    }

    private function resolveContactId(int $mainId, string $contactId): string
    {
        $contactId = trim($contactId);
        if ($contactId === '') {
            return '';
        }
        return $this->redirects?->resolve($mainId, $contactId)['session_id'] ?? $contactId;
    }
}
