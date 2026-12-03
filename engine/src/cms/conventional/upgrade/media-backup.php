<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Upgrade;

use Utsuri\PortableCms\Conventional\HostIo;

/**
 * The private media tree in an upgrade backup. Originals, derivatives and uploaded fonts are
 * written once under names the engine derives from their identity, never rewritten, and removed
 * only together with a recorded database change. The backup references those by path, size and
 * SHA-256 instead of copying them; it copies everything else (upload parts, working files,
 * publication journals). Restoring checks that every referenced file is still there at its
 * recorded size and puts the copied files back byte for byte.
 *
 * Previews (their builds and the prepared files they share) and cached video frames are left out:
 * the engine rebuilds them from the database and the media, a preview can hold tens of thousands
 * of files, and no upgrade step writes to them. Nor are lock files and the worker heartbeat, which
 * carry no content and change on every worker run.
 *
 * The inventory lists the tree depth first in name order, so two listings compare line by line in
 * constant memory, whatever the size of the library.
 */
final class MediaBackup
{
    public const INVENTORY = 'media-inventory.jsonl';
    public const COPIES = 'media';
    /** Every inventoried file, referenced or copied: the 0.16.0 private file tier with room to spare. */
    public const MAX_FILES = 500_000;
    /** Rebuildable trees and content-free files the backup leaves out. */
    private const EXCLUDED_TREES = ['previews', 'video-frames'];
    private const EXCLUDED_FILES = ['worker-heartbeat.json', 'media-wake.lock', 'fonts/font-store.lock'];
    private const LISTING = 'media-listing.jsonl';
    private const PROGRESS = 'media-progress.json';
    private const BUFFER = 1_048_576;

    public static function referenced(string $relative): bool
    {
        return preg_match('#\A(?:originals/[a-f0-9]{32}/source|derivatives/[a-f0-9]{32}/[a-zA-Z0-9_.-]+|fonts/[a-f0-9]{64}\.woff2)\z#', $relative) === 1;
    }

    /** Whether a path is left out of the backup: a rebuildable cache, a lock file or the worker heartbeat. */
    public static function excluded(string $relative): bool
    {
        foreach (self::EXCLUDED_TREES as $tree) {
            if ($relative === $tree || str_starts_with($relative, $tree . '/')) {
                return true;
            }
        }
        return in_array($relative, self::EXCLUDED_FILES, true);
    }

    /**
     * One bounded step of the backup: the listing first, then reading every file once to record its
     * checksum, copying the files that are not referenced. Resumes from its own checkpoint.
     * @return array{complete: bool, files: int, hashedFiles: int}
     */
    public static function capture(string $mediaRoot, string $backup, UpgradeBudget $budget): array
    {
        $listing = $backup . '/' . self::LISTING;
        $progressPath = $backup . '/' . self::PROGRESS;
        // Complete once the working listing and checkpoint are gone; an interrupted start begins again.
        if (is_file($backup . '/' . self::INVENTORY) && !is_file($listing) && !is_file($progressPath)) {
            $files = self::count($backup . '/' . self::INVENTORY);
            return ['complete' => true, 'files' => $files, 'hashedFiles' => $files];
        }
        if (!is_file($progressPath)) {
            foreach ([$listing, $backup . '/' . self::INVENTORY] as $stale) {
                if (is_file($stale)) {
                    HostIo::required(fn() => unlink($stale));
                }
            }
            $files = self::writeListing($mediaRoot, $listing);
            HostIo::createPrivateFile($backup . '/' . self::INVENTORY, '');
            UpgradeFiles::writeJson($progressPath, ['formatVersion' => 1, 'files' => $files, 'line' => 0, 'listingOffset' => 0, 'inventoryBytes' => 0]);
        }
        $progress = UpgradeFiles::json($progressPath);
        $in = self::open($listing, 'rb');
        $out = self::open($backup . '/' . self::INVENTORY, 'c+b');
        try {
            HostIo::required(fn() => ftruncate($out, (int) $progress['inventoryBytes']));
            HostIo::required(fn() => fseek($out, 0, SEEK_END) === 0);
            HostIo::required(fn() => fseek($in, (int) $progress['listingOffset']) === 0);
            $line = (int) $progress['line'];
            $since = 0;
            while (($row = fgets($in, 8192)) !== false) {
                $entry = self::entry($row);
                $path = UpgradeFiles::path($mediaRoot, $entry['path']);
                $copy = !self::referenced($entry['path']);
                $sha256 = self::read($path, $entry['bytes'], $copy ? UpgradeFiles::path($backup, self::COPIES . '/' . $entry['path']) : null);
                self::write($out, json_encode(['path' => $entry['path'], 'bytes' => $entry['bytes'], 'sha256' => $sha256, 'copy' => $copy], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
                ++$line;
                // A checkpoint every few files keeps the rewritten progress document small against the reading.
                if (++$since >= 64 || $budget->exhausted()) {
                    $since = 0;
                    $progress = self::checkpoint($progressPath, $progress, $line, $in, $out);
                    if ($budget->exhausted()) {
                        return ['complete' => false, 'files' => (int) $progress['files'], 'hashedFiles' => $line];
                    }
                }
            }
            self::checkpoint($progressPath, $progress, $line, $in, $out);
        } finally {
            HostIo::required(fn() => fclose($in));
            HostIo::required(fn() => fclose($out));
        }
        if ($line !== (int) $progress['files']) {
            throw new UpgradeFailure('backup_media_inventory_invalid');
        }
        HostIo::required(fn() => unlink($progressPath));
        HostIo::required(fn() => unlink($listing));
        return ['complete' => true, 'files' => $line, 'hashedFiles' => $line];
    }

    /**
     * Whether the media tree still matches the backup: the same files at the same sizes, and the
     * copied ones with the same bytes. Referenced files are not reread; they are never rewritten.
     */
    public static function unchanged(string $mediaRoot, string $backup): bool
    {
        $inventory = self::open($backup . '/' . self::INVENTORY, 'rb');
        try {
            $matches = true;
            self::walk($mediaRoot, '', static function (string $relative, int $bytes) use ($inventory, $mediaRoot, &$matches): void {
                if (!$matches) {
                    return;
                }
                $row = fgets($inventory, 8192);
                $entry = $row === false ? null : self::entry($row);
                $matches = $entry !== null && $entry['path'] === $relative && $entry['bytes'] === $bytes
                    && (!$entry['copy'] || hash_file('sha256', $mediaRoot . '/' . $relative) === $entry['sha256']);
            });
            return $matches && fgets($inventory, 8192) === false;
        } finally {
            HostIo::required(fn() => fclose($inventory));
        }
    }

    /**
     * Checks the copies in the backup against the inventory and returns its totals, so the backup
     * document lists one inventory checksum rather than every copied file.
     * @return array{files: int, bytes: int, referencedFiles: int, referencedBytes: int, copiedFiles: int, copiedBytes: int, inventorySha256: string}
     */
    public static function verifyCopies(string $backup): array
    {
        $totals = ['files' => 0, 'bytes' => 0, 'referencedFiles' => 0, 'referencedBytes' => 0, 'copiedFiles' => 0, 'copiedBytes' => 0];
        $copies = [];
        self::each($backup, static function (array $entry) use ($backup, &$totals, &$copies): void {
            ++$totals['files'];
            $totals['bytes'] += $entry['bytes'];
            if (!$entry['copy']) {
                ++$totals['referencedFiles'];
                $totals['referencedBytes'] += $entry['bytes'];
                return;
            }
            $path = UpgradeFiles::path($backup, self::COPIES . '/' . $entry['path']);
            if (!is_file($path) || filesize($path) !== $entry['bytes'] || hash_file('sha256', $path) !== $entry['sha256']) {
                throw new UpgradeFailure('backup_verification_failed');
            }
            ++$totals['copiedFiles'];
            $totals['copiedBytes'] += $entry['bytes'];
            $copies[$entry['path']] = true;
        });
        if ($totals['copiedFiles'] > UpgradeFiles::MAX_FILES || $totals['copiedBytes'] > UpgradeFiles::MAX_BYTES) {
            throw new UpgradeFailure('upgrade_inventory_limit');
        }
        if (is_dir($backup . '/' . self::COPIES)) {
            self::walk($backup . '/' . self::COPIES, '', static function (string $relative) use ($copies): void {
                if (!isset($copies[$relative])) {
                    throw new UpgradeFailure('backup_verification_failed');
                }
            });
        }
        return $totals + ['inventorySha256' => (string) hash_file('sha256', $backup . '/' . self::INVENTORY)];
    }

    /**
     * Puts the media tree back as the backup recorded it. Every referenced file must still be there
     * at its recorded size, or nothing is changed; then each copied file that differs is replaced
     * from its verified copy. Files added since are left in place, unreferenced by the restored rows.
     */
    public static function restore(string $mediaRoot, string $backup): void
    {
        $missing = self::missing($mediaRoot, $backup, ['formatVersion' => InstallationBackup::FORMAT]);
        if ($missing !== 0) {
            throw new UpgradeFailure('backup_media_reference_missing', ['files' => $missing]);
        }
        self::each($backup, static function (array $entry) use ($mediaRoot, $backup): void {
            if (!$entry['copy']) {
                return;
            }
            $path = UpgradeFiles::path($mediaRoot, $entry['path']);
            if (is_file($path) && filesize($path) === $entry['bytes'] && hash_file('sha256', $path) === $entry['sha256']) {
                return;
            }
            if (!is_dir(dirname($path))) {
                HostIo::required(fn() => mkdir(dirname($path), 0700, true));
            }
            $temporary = dirname($path) . '/.upgrade-restore-' . bin2hex(random_bytes(12));
            try {
                HostIo::required(fn() => copy(UpgradeFiles::path($backup, self::COPIES . '/' . $entry['path']), $temporary));
                HostIo::required(fn() => chmod($temporary, 0600));
                if (filesize($temporary) !== $entry['bytes'] || hash_file('sha256', $temporary) !== $entry['sha256']) {
                    throw new UpgradeFailure('backup_media_restore_failed');
                }
                HostIo::required(fn() => rename($temporary, $path));
            } finally {
                if (is_file($temporary)) {
                    HostIo::cleanup(fn() => unlink($temporary));
                }
            }
        });
    }

    /**
     * How many referenced files are gone or changed size since the backup; none for a format 1
     * backup, which holds its own copy of every file.
     * @param array<string, mixed> $document
     */
    public static function missing(string $mediaRoot, string $backup, array $document): int
    {
        if (($document['formatVersion'] ?? null) !== InstallationBackup::FORMAT) {
            return 0;
        }
        $missing = 0;
        self::each($backup, static function (array $entry) use ($mediaRoot, &$missing): void {
            $path = UpgradeFiles::path($mediaRoot, $entry['path']);
            if (!$entry['copy'] && (!is_file($path) || filesize($path) !== $entry['bytes'])) {
                ++$missing;
            }
        });
        return $missing;
    }

    /** @param \Closure(array{path: string, bytes: int, sha256: string, copy: bool}): void $visit */
    private static function each(string $backup, \Closure $visit): void
    {
        $inventory = self::open($backup . '/' . self::INVENTORY, 'rb');
        try {
            while (($row = fgets($inventory, 8192)) !== false) {
                $entry = self::entry($row);
                if (!is_string($entry['sha256'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/', $entry['sha256']) !== 1 || !is_bool($entry['copy'] ?? null)) {
                    throw new UpgradeFailure('backup_media_inventory_invalid');
                }
                $visit($entry);
            }
        } finally {
            HostIo::required(fn() => fclose($inventory));
        }
    }

    private static function writeListing(string $mediaRoot, string $listing): int
    {
        UpgradeFiles::root($mediaRoot);
        HostIo::createPrivateFile($listing, '');
        $stream = self::open($listing, 'ab');
        $files = 0;
        try {
            self::walk($mediaRoot, '', static function (string $relative, int $bytes) use ($stream, &$files): void {
                if (++$files > self::MAX_FILES) {
                    throw new UpgradeFailure('upgrade_inventory_limit');
                }
                self::write($stream, json_encode(['path' => $relative, 'bytes' => $bytes], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            });
            HostIo::required(fn() => fflush($stream));
        } finally {
            HostIo::required(fn() => fclose($stream));
        }
        return $files;
    }

    /**
     * Depth first in name order; no symbolic links or special files. Excluded trees are not entered.
     * @param \Closure(string, int): void $visit
     */
    private static function walk(string $root, string $prefix, \Closure $visit): void
    {
        $directory = $prefix === '' ? $root : $root . '/' . $prefix;
        $names = HostIo::attempt(fn() => scandir($directory, SCANDIR_SORT_ASCENDING))->value;
        if (!is_array($names)) {
            throw new UpgradeFailure('upgrade_inventory_unreadable');
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $relative = $prefix === '' ? $name : $prefix . '/' . $name;
            if (self::excluded($relative)) {
                continue;
            }
            $path = UpgradeFiles::path($root, $relative);
            if (is_dir($path)) {
                self::walk($root, $relative, $visit);
                continue;
            }
            if (!is_file($path)) {
                throw new UpgradeFailure('upgrade_special_file_refused');
            }
            $visit($relative, (int) filesize($path));
        }
    }

    /** Reads one file completely, copying it when a destination is given; the size must not have changed. */
    private static function read(string $path, int $bytes, ?string $copy): string
    {
        if (!is_file($path) || filesize($path) !== $bytes) {
            throw new UpgradeFailure('backup_source_changed_create_new_backup');
        }
        $in = self::open($path, 'rb');
        $out = null;
        try {
            if ($copy !== null) {
                if (!is_dir(dirname($copy))) {
                    HostIo::required(fn() => mkdir(dirname($copy), 0700, true));
                }
                if (is_file($copy)) {
                    HostIo::required(fn() => unlink($copy));
                }
                HostIo::createPrivateFile($copy, '');
                $out = self::open($copy, 'wb');
            }
            $hash = hash_init('sha256');
            $read = 0;
            while (!feof($in)) {
                $chunk = HostIo::attempt(fn() => fread($in, self::BUFFER))->value;
                if (!is_string($chunk)) {
                    throw new UpgradeFailure('upgrade_inventory_unreadable');
                }
                $read += strlen($chunk);
                hash_update($hash, $chunk);
                if ($out !== null) {
                    self::write($out, $chunk);
                }
            }
            if ($read !== $bytes) {
                throw new UpgradeFailure('backup_source_changed_create_new_backup');
            }
            return hash_final($hash);
        } finally {
            HostIo::required(fn() => fclose($in));
            if ($out !== null) {
                HostIo::required(fn() => fclose($out));
            }
        }
    }

    /**
     * @param array<string, mixed> $progress
     * @param resource $in
     * @param resource $out
     * @return array<string, mixed>
     */
    private static function checkpoint(string $path, array $progress, int $line, $in, $out): array
    {
        HostIo::required(fn() => fflush($out));
        $progress = ['line' => $line, 'listingOffset' => (int) ftell($in), 'inventoryBytes' => (int) ftell($out)] + $progress;
        UpgradeFiles::writeJson($path, $progress);
        return $progress;
    }

    /** @return array{path: string, bytes: int, sha256?: string, copy?: bool} */
    private static function entry(string $row): array
    {
        $entry = json_decode($row, true, 4, JSON_THROW_ON_ERROR);
        if (!is_array($entry) || !is_string($entry['path'] ?? null) || !is_int($entry['bytes'] ?? null) || $entry['bytes'] < 0) {
            throw new UpgradeFailure('backup_media_inventory_invalid');
        }
        return $entry;
    }

    private static function count(string $path): int
    {
        $lines = 0;
        $stream = self::open($path, 'rb');
        try {
            while (fgets($stream, 8192) !== false) {
                ++$lines;
            }
        } finally {
            HostIo::required(fn() => fclose($stream));
        }
        return $lines;
    }

    /** @return resource */
    private static function open(string $path, string $mode)
    {
        if (is_link($path)) {
            throw new UpgradeFailure('upgrade_symlink_refused');
        }
        $stream = HostIo::attempt(fn() => fopen($path, $mode))->value;
        return is_resource($stream) ? $stream : throw new UpgradeFailure('upgrade_inventory_unreadable');
    }

    /** @param resource $stream */
    private static function write($stream, string $bytes): void
    {
        if (HostIo::attempt(fn() => fwrite($stream, $bytes))->value !== strlen($bytes)) {
            throw new UpgradeFailure('backup_write_failed');
        }
    }
}
