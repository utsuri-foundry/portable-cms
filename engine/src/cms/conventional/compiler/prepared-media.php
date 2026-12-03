<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Compiler;

use Utsuri\PortableCms\Conventional\HostIo;

/**
 * Private media renditions already verified against their SHA-256, kept by checksum beside the
 * previews that use them. Private derivatives never change in place, so an entry is a hard link
 * to the verified derivative (a copy where the host refuses links): building again places it
 * without reading its bytes. Entries enter only after verification, under a temporary name.
 */
final class PreparedMedia
{
    private string $root;

    public function __construct(string $root)
    {
        if (!str_starts_with($root, DIRECTORY_SEPARATOR) || is_link($root)) {
            throw new \InvalidArgumentException('Prepared media root is unsafe');
        }
        if (!is_dir($root) && !HostIo::attempt(fn() => mkdir($root, 0700, true))->value && !is_dir($root)) {
            throw new \RuntimeException('Prepared media root could not be created');
        }
        $resolved = realpath($root);
        if ($resolved === false || !is_dir($resolved) || !is_writable($resolved)) {
            throw new \RuntimeException('Prepared media root is unsafe');
        }
        HostIo::required(fn() => chmod($resolved, 0700));
        $this->root = $resolved;
    }

    /** The verified entry of one rendition, or null until it has been prepared. */
    public function path(FrozenMedia $media): ?string
    {
        $path = $this->root . '/' . $media->checksum;
        clearstatcache(true, $path);
        return !is_link($path) && is_file($path) && filesize($path) === $media->byteSize ? $path : null;
    }

    /** Verifies a private source once and keeps it. Changed or unreadable bytes are refused. */
    public function admit(FrozenMedia $media, string $source): void
    {
        if ($this->path($media) !== null) {
            return;
        }
        // A unique reserved name; the link or copy takes that name with a suffix.
        $reserved = HostIo::attempt(fn() => tempnam($this->root, '.p'))->value;
        if (!is_string($reserved) || dirname($reserved) !== $this->root) {
            throw new \RuntimeException('Prepared media could not be written');
        }
        $temporary = $reserved . 'm';
        try {
            $linked = HostIo::attempt(fn() => link($source, $temporary))->value === true;
            [$size, $checksum] = $linked ? [filesize($temporary), hash_file('sha256', $temporary)] : self::copy($source, $temporary);
            if ($size !== $media->byteSize || !is_string($checksum) || !hash_equals($media->checksum, $checksum)) {
                throw new \RuntimeException('Compiler media source failed immutable verification');
            }
            if (!$linked) {
                HostIo::required(fn() => chmod($temporary, 0600));
            }
            // Another build may have admitted or released the same bytes meanwhile; either is safe.
            HostIo::attempt(fn() => rename($temporary, $this->root . '/' . $media->checksum));
        } finally {
            foreach ([$temporary, $reserved] as $path) {
                if (is_file($path)) {
                    HostIo::cleanup(fn() => unlink($path));
                }
            }
        }
    }

    /** Keeps a placed file whose bytes were just verified, without reading them again. */
    public function adopt(FrozenMedia $media, string $verified): void
    {
        if ($this->path($media) === null) {
            HostIo::attempt(fn() => link($verified, $this->root . '/' . $media->checksum));
        }
    }

    /**
     * Removes entries no current build uses, so deleted media do not stay on disk because of
     * previews. Entries that another build still needs are prepared again.
     * @param array<string, true> $checksums
     */
    public function retain(array $checksums): void
    {
        foreach (new \DirectoryIterator($this->root) as $entry) {
            if ($entry->isDot() || $entry->isDir() || isset($checksums[$entry->getFilename()])) {
                continue;
            }
            $path = $entry->getPathname();
            HostIo::cleanup(fn() => unlink($path));
        }
    }

    /** @return array{int, string} The copied bytes' size and SHA-256, hashed as they stream. */
    public static function copy(string $source, string $target): array
    {
        $input = HostIo::attempt(fn() => fopen($source, 'rb'))->value;
        if (!is_resource($input)) {
            throw new \RuntimeException('Compiler media source file is unavailable');
        }
        $output = HostIo::attempt(fn() => fopen($target, 'xb'))->value;
        if (!is_resource($output)) {
            fclose($input);
            throw new \RuntimeException('Compiler artifact could not be copied');
        }
        $hash = hash_init('sha256');
        $size = 0;
        try {
            while (!feof($input)) {
                $chunk = fread($input, 1_048_576);
                if (!is_string($chunk) || ($chunk !== '' && fwrite($output, $chunk) !== strlen($chunk))) {
                    throw new \RuntimeException('Compiler artifact could not be copied');
                }
                hash_update($hash, $chunk);
                $size += strlen($chunk);
            }
        } finally {
            fclose($input);
            fclose($output);
        }
        return [$size, hash_final($hash)];
    }
}
