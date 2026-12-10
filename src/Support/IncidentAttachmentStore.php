<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Exceptions\HttpException;

/**
 * Picture/video evidence attached to customer incident reports.
 *
 * Files arrive in small raw chunks so large phone videos upload regardless of
 * the server's PHP upload_max_filesize/post_max_size. Finished files are named
 * "<contact>_<time>_<random>.<ext>" so a download can be checked against the
 * customer it belongs to.
 */
final class IncidentAttachmentStore
{
    public const MAX_BYTES = 100 * 1024 * 1024; // 100 MB
    public const CHUNK_MAX_BYTES = 1024 * 1024; // 1 MB, below default post_max_size

    /** Extension => MIME type served on download. */
    private const TYPES = [
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'heic' => 'image/heic',
        'heif' => 'image/heif',
        'mp4' => 'video/mp4',
        'm4v' => 'video/mp4',
        'mov' => 'video/quicktime',
        'webm' => 'video/webm',
        '3gp' => 'video/3gpp',
    ];

    /** Accepted upload MIME => stored extension. */
    private const MIME_TO_EXT = [
        'image/jpeg' => 'jpg',
        'image/jpg' => 'jpg',
        'image/pjpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/heic' => 'heic',
        'image/heif' => 'heif',
        'video/mp4' => 'mp4',
        'video/x-m4v' => 'm4v',
        'video/quicktime' => 'mov',
        'video/webm' => 'webm',
        'video/3gpp' => '3gp',
    ];

    public function __construct(private readonly ?string $directory = null)
    {
    }

    public function storageDirectory(): string
    {
        return $this->directory ?? dirname(__DIR__, 2) . '/storage/incident-attachments';
    }

    /**
     * @return array{upload_id: string, chunk_bytes: int, bytes_expected: int}
     */
    public function createSession(int $mainId, string $contactId, string $originalName, string $mime, int $bytes): array
    {
        if ($bytes <= 0) {
            throw new HttpException(422, 'The file is empty.');
        }
        if ($bytes > self::MAX_BYTES) {
            throw new HttpException(422, 'Files must be 100 MB or smaller.');
        }
        $ext = $this->resolveExtension($originalName, $mime);

        $this->ensureDirectory();
        $uploadId = bin2hex(random_bytes(16));
        if (file_put_contents($this->partPath($uploadId), '') === false) {
            throw new HttpException(500, 'Unable to start the attachment upload.');
        }
        $this->writeMeta($uploadId, [
            'main_id' => $mainId,
            'contact_id' => $contactId,
            'ext' => $ext,
            'bytes_expected' => $bytes,
            'bytes_received' => 0,
            'created_at' => time(),
        ]);

        return [
            'upload_id' => $uploadId,
            'chunk_bytes' => self::CHUNK_MAX_BYTES,
            'bytes_expected' => $bytes,
        ];
    }

    /**
     * Appends a chunk. When the last chunk lands the file is checked and moved
     * to its final name, and its API path is returned.
     *
     * @return array{upload_id: string, bytes_received: int, bytes_expected: int, complete: bool, url?: string, mime?: string, filename?: string}
     */
    public function appendChunk(int $mainId, string $uploadId, string $chunk): array
    {
        $meta = $this->readMeta($uploadId);
        if ((int) $meta['main_id'] !== $mainId) {
            throw new HttpException(403, 'This upload belongs to another account.');
        }
        $chunkBytes = strlen($chunk);
        if ($chunkBytes <= 0 || $chunkBytes > self::CHUNK_MAX_BYTES) {
            throw new HttpException(422, 'Upload chunk size is invalid.');
        }
        $nextTotal = (int) $meta['bytes_received'] + $chunkBytes;
        if ($nextTotal > (int) $meta['bytes_expected']) {
            $this->discard($uploadId);
            throw new HttpException(422, 'The upload is larger than the declared file size.');
        }
        if (file_put_contents($this->partPath($uploadId), $chunk, FILE_APPEND) !== $chunkBytes) {
            throw new HttpException(500, 'Unable to save the attachment.');
        }
        $meta['bytes_received'] = $nextTotal;

        $result = [
            'upload_id' => $uploadId,
            'bytes_received' => $nextTotal,
            'bytes_expected' => (int) $meta['bytes_expected'],
            'complete' => $nextTotal === (int) $meta['bytes_expected'],
        ];
        if (!$result['complete']) {
            $this->writeMeta($uploadId, $meta);
            return $result;
        }

        $ext = (string) $meta['ext'];
        if (!$this->contentMatchesType($this->partPath($uploadId), $ext)) {
            $this->discard($uploadId);
            throw new HttpException(422, 'The file content does not match a supported picture or video.');
        }
        $contactId = (string) $meta['contact_id'];
        $filename = self::contactPrefix($contactId) . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (!rename($this->partPath($uploadId), $this->storageDirectory() . '/' . $filename)) {
            $this->discard($uploadId);
            throw new HttpException(500, 'Unable to save the attachment.');
        }
        @unlink($this->metaPath($uploadId));

        return $result + [
            'url' => self::buildApiPath($contactId, $filename),
            'mime' => self::TYPES[$ext],
            'filename' => $filename,
        ];
    }

    public function discard(string $uploadId): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $uploadId)) {
            return;
        }
        @unlink($this->partPath($uploadId));
        @unlink($this->metaPath($uploadId));
    }

    /**
     * @return array{path: string, mime: string, filename: string}
     */
    public function resolveForDownload(string $contactId, string $filename): array
    {
        $safe = self::sanitizeFilename($filename);
        if (!str_starts_with($safe, self::contactPrefix($contactId) . '_')) {
            throw new HttpException(403, 'Attachment does not belong to this customer.');
        }
        $ext = strtolower(pathinfo($safe, PATHINFO_EXTENSION));
        if (!isset(self::TYPES[$ext])) {
            throw new HttpException(404, 'Attachment was not found.');
        }
        $path = $this->storageDirectory() . '/' . $safe;
        if (!is_file($path)) {
            throw new HttpException(404, 'Attachment was not found.');
        }

        return ['path' => $path, 'mime' => self::TYPES[$ext], 'filename' => $safe];
    }

    public static function buildApiPath(string $contactId, string $filename): string
    {
        return '/api/v1/daily-call-monitoring/customers/'
            . rawurlencode($contactId)
            . '/incident-attachments/'
            . rawurlencode($filename);
    }

    public static function sanitizeFilename(string $filename): string
    {
        $base = basename(str_replace(["\0", '\\'], '', $filename));
        if ($base === '' || $base === '.' || $base === '..' || !preg_match('/^[A-Za-z0-9._-]+$/', $base)) {
            throw new HttpException(422, 'Invalid attachment filename.');
        }
        return $base;
    }

    private static function contactPrefix(string $contactId): string
    {
        return preg_replace('/[^a-zA-Z0-9_-]/', '', $contactId) ?: 'contact';
    }

    private function resolveExtension(string $originalName, string $mime): string
    {
        $mime = strtolower(trim($mime));
        if (isset(self::MIME_TO_EXT[$mime])) {
            return self::MIME_TO_EXT[$mime];
        }
        // Some browsers send an empty type for HEIC/MOV; fall back to the name.
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext === 'jpeg') {
            $ext = 'jpg';
        }
        if (($mime === '' || $mime === 'application/octet-stream') && isset(self::TYPES[$ext])) {
            return $ext;
        }
        throw new HttpException(422, 'Only pictures (JPG, PNG, WebP, GIF, HEIC) or videos (MP4, MOV, WebM, 3GP) are allowed.');
    }

    /** Checks the file signature so a renamed non-media file is rejected. */
    private function contentMatchesType(string $path, string $ext): bool
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $head = (string) fread($handle, 16);
        fclose($handle);

        return match ($ext) {
            'jpg' => str_starts_with($head, "\xFF\xD8\xFF"),
            'png' => str_starts_with($head, "\x89PNG\r\n\x1A\n"),
            'gif' => str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a'),
            'webp' => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP',
            'webm' => str_starts_with($head, "\x1A\x45\xDF\xA3"),
            // ISO base media (MP4/MOV/3GP/HEIC): "ftyp" box at offset 4. Older
            // QuickTime files may start with moov/mdat/wide/free boxes instead.
            'mp4', 'm4v', '3gp', 'heic', 'heif' => substr($head, 4, 4) === 'ftyp',
            'mov' => in_array(substr($head, 4, 4), ['ftyp', 'moov', 'mdat', 'wide', 'free', 'skip', 'pnot'], true),
            default => false,
        };
    }

    private function ensureDirectory(): string
    {
        $dir = $this->storageDirectory();
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new HttpException(500, 'Unable to create attachment storage.');
        }
        return $dir;
    }

    private function partPath(string $uploadId): string
    {
        return $this->storageDirectory() . '/.upload-' . $uploadId . '.part';
    }

    private function metaPath(string $uploadId): string
    {
        return $this->storageDirectory() . '/.upload-' . $uploadId . '.json';
    }

    /** @return array<string, mixed> */
    private function readMeta(string $uploadId): array
    {
        if (!preg_match('/^[a-f0-9]{32}$/', $uploadId)) {
            throw new HttpException(422, 'Invalid upload id.');
        }
        $raw = is_file($this->metaPath($uploadId)) ? file_get_contents($this->metaPath($uploadId)) : false;
        $meta = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($meta)) {
            throw new HttpException(404, 'Upload session was not found. Please attach the file again.');
        }
        return $meta;
    }

    /** @param array<string, mixed> $meta */
    private function writeMeta(string $uploadId, array $meta): void
    {
        if (file_put_contents($this->metaPath($uploadId), json_encode($meta, JSON_UNESCAPED_SLASHES)) === false) {
            throw new HttpException(500, 'Unable to save the attachment.');
        }
    }
}
