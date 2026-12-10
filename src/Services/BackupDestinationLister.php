<?php

declare(strict_types=1);

namespace App\Services;

final class BackupDestinationLister
{
    /**
     * @param list<string> $candidateRoots Directories whose immediate children are treated as volumes.
     * @param string|null $mountsFile Linux mount table; mounts nested under a root (e.g. /media/<user>/<disk>) are listed too.
     */
    public function __construct(
        private readonly array $candidateRoots,
        private readonly ?string $mountsFile = '/proc/mounts'
    ) {
    }

    public static function defaultRoots(): array
    {
        $roots = [];
        if (is_dir('/Volumes')) {
            $roots[] = '/Volumes';
        }
        if (is_dir('/media')) {
            $roots[] = '/media';
        }
        if (is_dir('/mnt')) {
            $roots[] = '/mnt';
        }
        if (is_dir('/run/media')) {
            $roots[] = '/run/media';
        }
        // Allow an explicit override for deployments that mount drives elsewhere.
        $extra = trim((string) (\App\Support\Env::get('BACKUP_DESTINATION_ROOTS', '')));
        if ($extra !== '') {
            foreach (explode(',', $extra) as $piece) {
                $path = trim($piece);
                if ($path !== '') {
                    $roots[] = $path;
                }
            }
        }

        return array_values(array_unique($roots));
    }

    /**
     * @return list<array{id: string, label: string, path: string}>
     */
    public function listWritableDestinations(): array
    {
        return array_values(array_map(
            static fn (array $item): array => ['id' => $item['id'], 'label' => $item['label'], 'path' => $item['path']],
            array_filter($this->listDestinations(), static fn (array $item): bool => $item['writable'])
        ));
    }

    /**
     * Writable folders plus mounted drives the server user cannot write to yet,
     * so the Master User can see the drive and why it cannot be used.
     *
     * @return list<array{id: string, label: string, path: string, writable: bool}>
     */
    public function listDestinations(): array
    {
        $items = [];
        $seen = [];

        foreach ($this->candidateRoots as $root) {
            if (!is_dir($root)) {
                continue;
            }

            $entries = @scandir($root);
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                // Skip macOS system volume noise.
                if (in_array($entry, ['Macintosh HD', 'Macintosh HD - Data', '.timemachine', '.Spotlight-V100'], true)) {
                    continue;
                }
                $path = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $entry;
                $this->maybeAdd($path, $entry, $items, $seen, false);
            }
        }

        foreach ($this->mountPointsUnderRoots() as $mountPoint) {
            $this->maybeAdd($mountPoint, basename($mountPoint), $items, $seen, true);
        }

        usort($items, static fn (array $a, array $b): int => strcasecmp($a['label'], $b['label']));
        return $items;
    }

    /**
     * @param list<array{id: string, label: string, path: string, writable: bool}> $items
     * @param array<string, int> $seen real path => index in $items
     */
    private function maybeAdd(string $path, string $label, array &$items, array &$seen, bool $isMountPoint): void
    {
        if (!is_dir($path)) {
            return;
        }
        $writable = is_writable($path);
        // Plain folders (e.g. /media/<user>) are only useful when writable; real drives are always shown.
        if (!$writable && !$isMountPoint) {
            return;
        }
        $real = realpath($path) ?: $path;
        if (isset($seen[$real])) {
            return;
        }
        $seen[$real] = count($items);
        $items[] = [
            'id' => $real,
            'label' => $label,
            'path' => $real,
            'writable' => $writable,
        ];
    }

    /**
     * @return list<string>
     */
    private function mountPointsUnderRoots(): array
    {
        if ($this->mountsFile === null || !is_readable($this->mountsFile)) {
            return [];
        }
        $lines = @file($this->mountsFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }

        $mountPoints = [];
        foreach ($lines as $line) {
            $parts = preg_split('/\s+/', trim($line));
            if (!is_array($parts) || count($parts) < 2) {
                continue;
            }
            // /proc/mounts escapes spaces and tabs as octal (\040).
            $mountPoint = preg_replace_callback(
                '/\\\\([0-7]{3})/',
                static fn (array $m): string => chr((int) octdec($m[1])),
                $parts[1]
            ) ?? $parts[1];
            foreach ($this->candidateRoots as $root) {
                $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                if (str_starts_with($mountPoint, $prefix)) {
                    $mountPoints[] = $mountPoint;
                    break;
                }
            }
        }

        return array_values(array_unique($mountPoints));
    }
}
