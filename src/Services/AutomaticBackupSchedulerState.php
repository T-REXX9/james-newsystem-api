<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Small state file shared by the web API and the cron runner, kept apart from the
 * settings file so the per-minute heartbeat never overwrites a settings save.
 *
 * - last_seen_at: written by cron every minute (shows the scheduler is installed).
 * - run_requested_at: "Back up now" from the page; cron runs it within a minute,
 *   which avoids the web server's 60s request timeout on large dumps/uploads.
 * - running_since: set while cron is producing a backup.
 */
final class AutomaticBackupSchedulerState
{
    /** Cron runs every minute; allow a little slack before calling it missing. */
    public const STALE_AFTER_SECONDS = 180;

    public function __construct(private readonly string $path)
    {
    }

    /**
     * @return array{last_seen_at: ?string, run_requested_at: ?string, running_since: ?string}
     */
    public function load(): array
    {
        $data = is_file($this->path) ? json_decode((string) file_get_contents($this->path), true) : null;
        $data = is_array($data) ? $data : [];
        return [
            'last_seen_at' => isset($data['last_seen_at']) ? (string) $data['last_seen_at'] : null,
            'run_requested_at' => isset($data['run_requested_at']) ? (string) $data['run_requested_at'] : null,
            'running_since' => isset($data['running_since']) ? (string) $data['running_since'] : null,
        ];
    }

    /**
     * @param array<string, ?string> $changes
     */
    public function update(array $changes): void
    {
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $handle = @fopen($this->path, 'c+');
        if ($handle === false) {
            return;
        }
        try {
            flock($handle, LOCK_EX);
            $current = json_decode((string) stream_get_contents($handle), true);
            $current = is_array($current) ? $current : [];
            foreach ($changes as $key => $value) {
                $current[$key] = $value;
            }
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($current, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Atomically take a pending "Back up now" request.
     */
    public function takeRunRequest(): bool
    {
        $requested = $this->load()['run_requested_at'] !== null;
        if ($requested) {
            $this->update(['run_requested_at' => null]);
        }
        return $requested;
    }

    /**
     * @return array{installed: bool, last_seen_at: ?string, run_requested_at: ?string, running_since: ?string}
     */
    public function publicStatus(): array
    {
        $state = $this->load();
        $seen = $state['last_seen_at'] !== null ? strtotime($state['last_seen_at']) : false;
        return $state + [
            'installed' => $seen !== false && (time() - $seen) <= self::STALE_AFTER_SECONDS,
        ];
    }
}
