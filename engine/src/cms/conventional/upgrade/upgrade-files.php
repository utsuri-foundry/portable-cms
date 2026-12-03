<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Upgrade;

use Utsuri\PortableCms\Conventional\HostIo;

final class UpgradeFailure extends \RuntimeException
{
    /**
     * @param array<string, mixed> $context Identifiers and field names that locate the cause, never content.
     * @param UpgradeFailureCause|null $cause What a refused apply recorded in the journal and the error log.
     * @param string|null $next The operator action that finishes what the refusal left open, such as `recover`.
     */
    public function __construct(public readonly string $codeName, public readonly array $context = [], ?\Throwable $previous = null, public readonly ?UpgradeFailureCause $cause = null, public readonly ?string $next = null)
    {
        parent::__construct($codeName, previous: $previous);
    }
}

/** Private, bounded, checksum-addressed upgrade storage. No archive extraction. */
final class UpgradeFiles
{
    public const MAX_BYTES = 2_147_483_648;
    public const MAX_FILES = 20_000;

    public static function root(string $path): string
    {
        $resolved = realpath($path);
        if ($resolved === false || $resolved === '/' || !is_dir($resolved) || is_link($path) || $resolved !== rtrim($path, '/')) {
            throw new UpgradeFailure('unsafe_upgrade_root');
        }
        return $resolved;
    }

    public static function within(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, $root . '/');
    }

    public static function path(string $root, string $relative): string
    {
        if (preg_match('#\A[a-zA-Z0-9_.-]+(?:/[a-zA-Z0-9_.-]+)*\z#', $relative) !== 1) {
            throw new UpgradeFailure('unsafe_upgrade_path');
        }
        $cursor = $root;
        foreach (explode('/', $relative) as $part) {
            if ($part === '.' || $part === '..') {
                throw new UpgradeFailure('unsafe_upgrade_path');
            }
            $cursor .= '/' . $part;
            if (is_link($cursor)) {
                throw new UpgradeFailure('upgrade_symlink_refused');
            }
        }
        return $cursor;
    }

    /**
     * @param list<string> $exclude Top-level names left out, such as a backup's own working files.
     * @return array<string, array{sha256: string, bytes: int}>
     */
    public static function inventory(string $root, int $maximumFiles = self::MAX_FILES, int $maximumBytes = self::MAX_BYTES, array $exclude = []): array
    {
        self::root($root);
        $files = [];
        $total = 0;
        $directories = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn(\SplFileInfo $entry): bool => !in_array(substr($entry->getPathname(), strlen($root) + 1), $exclude, true),
        );
        $iterator = new \RecursiveIteratorIterator($directories, \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $entry) {
            $relative = substr($entry->getPathname(), strlen($root) + 1);
            $path = self::path($root, $relative);
            if ($entry->isDir()) {
                continue;
            }
            if (!$entry->isFile()) {
                throw new UpgradeFailure('upgrade_special_file_refused');
            }
            $size = filesize($path);
            if (!is_int($size) || count($files) >= $maximumFiles || ($total += $size) > $maximumBytes) {
                throw new UpgradeFailure('upgrade_inventory_limit');
            }
            $checksum = hash_file('sha256', $path);
            if (!is_string($checksum)) {
                throw new UpgradeFailure('upgrade_inventory_unreadable');
            }
            $files[$relative] = ['sha256' => $checksum, 'bytes' => $size];
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    /** Removes a private directory tree this operation wrote; symbolic links are refused, never followed. */
    public static function remove(string $directory): void
    {
        if (is_link($directory) || !is_dir($directory)) {
            if (file_exists($directory) || is_link($directory)) {
                throw new UpgradeFailure('upgrade_symlink_refused');
            }
            return;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $path = $entry->getPathname();
            if (is_link($path)) {
                throw new UpgradeFailure('upgrade_symlink_refused');
            }
            HostIo::required(fn() => $entry->isDir() ? rmdir($path) : unlink($path));
        }
        HostIo::required(fn() => rmdir($directory));
    }

    /** @param array<string, array{sha256: string, bytes: int}> $inventory */
    public static function copy(string $source, string $destination, array $inventory): void
    {
        if (file_exists($destination) || is_link($destination)) {
            throw new UpgradeFailure('upgrade_destination_exists');
        }
        HostIo::required(fn() => mkdir($destination, 0700, true));
        foreach ($inventory as $relative => $facts) {
            $from = self::path($source, $relative);
            $to = self::path($destination, $relative);
            if (!is_dir(dirname($to))) {
                HostIo::required(fn() => mkdir(dirname($to), 0700, true));
            }
            HostIo::required(fn() => copy($from, $to));
            HostIo::required(fn() => chmod($to, 0600));
            if (filesize($to) !== $facts['bytes'] || hash_file('sha256', $to) !== $facts['sha256']) {
                throw new UpgradeFailure('upgrade_copy_checksum_failed');
            }
        }
        if (self::inventory($destination) !== $inventory) {
            throw new UpgradeFailure('upgrade_copy_inventory_failed');
        }
    }

    /** @return array<string, mixed> */
    public static function json(string $path): array
    {
        if (is_link($path) || !is_file($path) || filesize($path) > 4_194_304) {
            throw new UpgradeFailure('upgrade_document_unavailable');
        }
        $value = json_decode((string) HostIo::attempt(fn() => file_get_contents($path))->value, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($value) || array_is_list($value)) {
            throw new UpgradeFailure('upgrade_document_invalid');
        }
        return $value;
    }

    public static function atomic(string $path, string $bytes): void
    {
        if (is_link($path)) {
            throw new UpgradeFailure('upgrade_symlink_refused');
        }
        $temporary = dirname($path) . '/.upgrade-' . bin2hex(random_bytes(12));
        try {
            HostIo::createPrivateFile($temporary, $bytes);
            HostIo::required(fn() => rename($temporary, $path));
        } finally {
            if (is_file($temporary)) {
                HostIo::cleanup(fn() => unlink($temporary));
            }
        }
    }

    /** @param array<string, mixed> $value */
    public static function writeJson(string $path, array $value): void
    {
        self::atomic($path, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @param array<string, mixed> $value */
    public static function digest(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
