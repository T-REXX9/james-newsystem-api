<?php

declare(strict_types=1);

namespace App\Support;

use App\Support\Exceptions\HttpException;

/**
 * Pictures, videos and PDFs attached to Daily Call Q&A training answers.
 *
 * Same chunked flow as IncidentAttachmentStore so large videos upload regardless
 * of PHP's upload_max_filesize/post_max_size. Finished files are named
 * "qa<main_id>_<time>_<random>.<ext>" so a download is checked against the account.
 */
final class DailyCallQaAttachmentStore
{
    public const MAX_BYTES = 100 * 1024 * 1024; // 100 MB
    public const CHUNK_MAX_BYTES = 1024 * 1024; // 1 MB, below default post_max_size
    public const MAX_NAME_LENGTH = 200;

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
        'pdf' => 'application/pdf',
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
        'application/pdf' => 'pdf',
        'application/x-pdf' => 'pdf',
    ];

    public function __construct(private readonly ?string $directory = null)
    {
    }

    public function storageDirectory(): string
    {
        return $this->directory ?? dirname(__DIR__, 2) . '/storage/daily-call-qa-attachments';
    }

    /** @return array{upload_id: string, chunk_bytes: int, bytes_expected: int} */
    public function createSession(int $mainId, string $originalName, string $mime, int $bytes): array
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
            'ext' => $ext,
            'name' => self::cleanName($originalName),
            'bytes_expected' => $bytes,
            'bytes_received' => 0,
            'created_at' => time(),
        ]);

        return ['upload_id' => $uploadId, 'chunk_bytes' => self::CHUNK_MAX_BYTES, 'bytes_expected' => $bytes];
    }

    /**
     * Appends a chunk. When the last chunk lands the file is checked and moved to its final name.
     *
     * @return array<string, mixed>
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
            throw new HttpException(422, 'The file content does not match a supported picture, video or PDF.');
        }
        $filename = self::filePrefix($mainId) . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        if (!rename($this->partPath($uploadId), $this->storageDirectory() . '/' . $filename)) {
            $this->discard($uploadId);
            throw new HttpException(500, 'Unable to save the attachment.');
        }
        @unlink($this->metaPath($uploadId));

        return $result + [
            'filename' => $filename,
            'name' => (string) ($meta['name'] ?? '') ?: $filename,
            'mime' => self::TYPES[$ext],
            'bytes' => $nextTotal,
            'url' => self::buildApiPath($filename),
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
     * Checks a client-supplied attachment against a finished upload of this account
     * and returns the normalized record that is saved on the subject.
     *
     * @return array{filename: string, name: string, mime: string, bytes: int}
     */
    public function describe(int $mainId, string $filename, string $name): array
    {
        $safe = self::sanitizeFilename($filename);
        $path = $this->pathFor($mainId, $safe);
        $ext = strtolower(pathinfo($safe, PATHINFO_EXTENSION));
        return [
            'filename' => $safe,
            'name' => self::cleanName($name) ?: $safe,
            'mime' => self::TYPES[$ext],
            'bytes' => (int) filesize($path),
        ];
    }

    /** @return array{path: string, mime: string, filename: string} */
    public function resolveForDownload(int $mainId, string $filename): array
    {
        $safe = self::sanitizeFilename($filename);
        $ext = strtolower(pathinfo($safe, PATHINFO_EXTENSION));
        return ['path' => $this->pathFor($mainId, $safe), 'mime' => self::TYPES[$ext], 'filename' => $safe];
    }

    public static function buildApiPath(string $filename): string
    {
        return '/api/v1/daily-call-monitoring/call-playbook/attachments/' . rawurlencode($filename);
    }

    public static function sanitizeFilename(string $filename): string
    {
        $base = basename(str_replace(["\0", '\\'], '', $filename));
        if ($base === '' || $base === '.' || $base === '..' || !preg_match('/^[A-Za-z0-9._-]+$/', $base)) {
            throw new HttpException(422, 'Invalid attachment filename.');
        }
        return $base;
    }

    private function pathFor(int $mainId, string $safe): string
    {
        if (!str_starts_with($safe, self::filePrefix($mainId))) {
            throw new HttpException(404, 'Attachment was not found.');
        }
        $ext = strtolower(pathinfo($safe, PATHINFO_EXTENSION));
        $path = $this->storageDirectory() . '/' . $safe;
        if (!isset(self::TYPES[$ext]) || !is_file($path)) {
            throw new HttpException(404, 'Attachment was not found.');
        }
        return $path;
    }

    private static function filePrefix(int $mainId): string
    {
        return 'qa' . $mainId . '_';
    }

    /** Display name only: strip paths and control characters, keep it short. */
    private static function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', '', basename(str_replace('\\', '/', $name))));
        // Character-safe cut without mbstring (prod has none); invalid UTF-8 becomes ''.
        return preg_match('/^.{0,' . self::MAX_NAME_LENGTH . '}/su', $name, $match) === 1 ? $match[0] : '';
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
        throw new HttpException(422, 'Only pictures (JPG, PNG, WebP, GIF, HEIC), videos (MP4, MOV, WebM, 3GP) or PDF files are allowed.');
    }

    /** Checks the file signature so a renamed file of another type is rejected. */
    private function contentMatchesType(string $path, string $ext): bool
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $head = (string) fread($handle, 1024);
        fclose($handle);

        return match ($ext) {
            'jpg' => str_starts_with($head, "\xFF\xD8\xFF"),
            'png' => str_starts_with($head, "\x89PNG\r\n\x1A\n"),
            'gif' => str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a'),
            'webp' => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP',
            'webm' => str_starts_with($head, "\x1A\x45\xDF\xA3"),
            'mp4', 'm4v', '3gp', 'heic', 'heif' => substr($head, 4, 4) === 'ftyp',
            'mov' => in_array(substr($head, 4, 4), ['ftyp', 'moov', 'mdat', 'wide', 'free', 'skip', 'pnot'], true),
            // PDF readers accept the header anywhere in the first 1 KB.
            'pdf' => str_contains($head, '%PDF-'),
            default => false,
        };
    }

    private function ensureDirectory(): void
    {
        $dir = $this->storageDirectory();
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new HttpException(500, 'Unable to create attachment storage.');
        }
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
        if (file_put_contents($this->metaPath($uploadId), json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false) {
            throw new HttpException(500, 'Unable to save the attachment.');
        }
    }
}
