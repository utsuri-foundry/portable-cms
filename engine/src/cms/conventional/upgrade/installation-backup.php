<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Upgrade;

use Utsuri\PortableCms\Conventional\HostIo;
use Utsuri\PortableCms\Conventional\RuntimeConfiguration;

/**
 * The verified backup an upgrade restores, built in bounded steps so the same command completes
 * it for a large library: the table set in key pages, then a copy of the serving runtime, profile,
 * CMS root and configuration, then the media inventory. Write-once media is referenced by path,
 * size and checksum (see {@see MediaBackup}); only the rest of the media tree is copied.
 *
 * Steps run while the installation keeps serving between invocations, so sealing compares the
 * whole backup with the live installation once more: the table set must still have the captured
 * fingerprint and the media tree the inventoried files. Only then is `backup.json` written.
 *
 * Format 1 backups (written by engine 0.16.0 and earlier) hold a full copy of the media tree and stay
 * readable: they verify, restore and roll back as before.
 */
final class InstallationBackup
{
    public const FORMAT = 2;
    private const PROGRESS = 'progress.json';
    /** The backup's own files besides copied media: up to 128 tables and the retained release. */
    private const MAX_FILES = 41_000;
    private const MAX_BYTES = DatabaseBackup::MAX_BYTES + 2 * UpgradeFiles::MAX_BYTES;

    /**
     * Starts a backup in a new private directory, or recognizes one this installation started.
     * @param array<string, mixed> $active
     */
    public static function open(string $destination, array $active, RuntimeConfiguration $configuration, string $cmsRoot, string $publicRelease, \DateTimeImmutable $now): void
    {
        $expected = ['cmsRoot' => $cmsRoot, 'mediaRoot' => $configuration->mediaRoot, 'active' => $active];
        if (file_exists($destination) || is_link($destination)) {
            $progress = is_link($destination) || !is_dir($destination) ? null : self::progress($destination);
            $complete = !is_link($destination) && is_file($destination . '/backup.json') ? UpgradeFiles::json($destination . '/backup.json') : null;
            $owner = $progress ?? $complete;
            if ($owner === null || array_intersect_key($owner, $expected) != $expected) {
                throw new UpgradeFailure('backup_destination_unsafe_or_exists');
            }
            return;
        }
        HostIo::required(fn() => mkdir($destination, 0700));
        UpgradeFiles::writeJson($destination . '/' . self::PROGRESS, ['formatVersion' => self::FORMAT, 'status' => 'backing_up', ...$expected,
            'configSha256' => hash_file('sha256', $active['config']), 'publicReleaseSha256' => $publicRelease, 'startedAt' => $now->format(DATE_ATOM), 'phase' => 'database']);
    }

    /**
     * One bounded invocation of the backup.
     * @param array<string, mixed> $active
     * @return array<string, mixed> The completed backup document, or `incomplete` with the phase reached.
     */
    public static function step(string $destination, array $active, RuntimeConfiguration $configuration, string $cmsRoot, \DateTimeImmutable $now, UpgradeBudget $budget): array
    {
        if (is_file($destination . '/backup.json')) {
            // Sealed just before an interruption removed the working checkpoint.
            if (is_file($destination . '/' . self::PROGRESS)) {
                HostIo::required(fn() => unlink($destination . '/' . self::PROGRESS));
            }
            return UpgradeFiles::json($destination . '/backup.json');
        }
        $progress = self::progress($destination) ?? throw new UpgradeFailure('backup_destination_unsafe_or_exists');
        if ($progress['phase'] === 'database') {
            if (!(new DatabaseBackup($configuration->connect()))->capture($destination . '/database', $budget)) {
                return self::incomplete($progress);
            }
            $progress = self::advance($destination, $progress, 'release');
        }
        if ($progress['phase'] === 'release') {
            // A copy cut short by an interruption starts again; these trees are small and bounded.
            UpgradeFiles::remove($destination . '/release');
            UpgradeFiles::remove($destination . '/cms');
            if (is_file($destination . '/cms.json')) {
                HostIo::required(fn() => unlink($destination . '/cms.json'));
            }
            HostIo::required(fn() => mkdir($destination . '/release', 0700));
            UpgradeFiles::copy($active['runtime'], $destination . '/release/runtime', UpgradeFiles::inventory($active['runtime']));
            if ($configuration->profileRoot !== null) {
                UpgradeFiles::copy($configuration->profileRoot, $destination . '/release/profile', UpgradeFiles::inventory($configuration->profileRoot));
            }
            UpgradeFiles::copy($cmsRoot, $destination . '/cms', UpgradeFiles::inventory($cmsRoot));
            HostIo::createPrivateFile($destination . '/cms.json', (string) file_get_contents($active['config']));
            $progress = self::advance($destination, $progress, 'media');
            if ($budget->exhausted()) {
                return self::incomplete($progress);
            }
        }
        if ($progress['phase'] === 'media') {
            $media = MediaBackup::capture($configuration->mediaRoot, $destination, $budget);
            if (!$media['complete']) {
                return self::incomplete($progress, ['mediaFiles' => $media['files'], 'hashedFiles' => $media['hashedFiles']]);
            }
            $progress = self::advance($destination, $progress, 'seal');
        }
        // Sealing rereads the live table set once; it starts with at least half an invocation left.
        if (!$budget->left(0.5)) {
            return self::incomplete($progress);
        }
        return self::seal($destination, $progress, $active, $configuration, $cmsRoot, $now);
    }

    /**
     * Checks a completed backup's own bytes. Format 2 lists its database, release and inventory
     * files with checksums and the copied media by the inventory's checksum.
     * @param array<string, mixed> $document
     */
    public static function verify(string $root, array $document): void
    {
        $format = $document['formatVersion'] ?? null;
        if ($format === 1) {
            $inventory = UpgradeFiles::inventory($root);
            unset($inventory['backup.json']);
            if (($document['files'] ?? null) !== $inventory) {
                throw new UpgradeFailure('backup_verification_failed');
            }
            return;
        }
        if ($format !== self::FORMAT || !is_array($document['media'] ?? null)) {
            throw new UpgradeFailure('backup_verification_failed');
        }
        $inventory = UpgradeFiles::inventory($root, self::MAX_FILES, self::MAX_BYTES, ['backup.json', MediaBackup::COPIES]);
        if (($document['files'] ?? null) !== $inventory || MediaBackup::verifyCopies($root) !== $document['media']) {
            throw new UpgradeFailure('backup_verification_failed');
        }
    }

    /**
     * Whether the installation's media tree is still the one the backup recorded.
     * @param array<string, mixed> $document
     */
    public static function mediaUnchanged(string $root, array $document, string $mediaRoot): bool
    {
        return ($document['formatVersion'] ?? null) === 1
            ? UpgradeFiles::inventory($mediaRoot) === UpgradeFiles::inventory($root . '/media')
            : MediaBackup::unchanged($mediaRoot, $root);
    }

    /**
     * Puts back the media tree a format 2 backup recorded; a format 1 backup, whose media the
     * upgrade never changed, restores its database only, as it always did.
     */
    public static function restoreMedia(string $root, string $mediaRoot): void
    {
        if ((UpgradeFiles::json($root . '/backup.json')['formatVersion'] ?? null) === self::FORMAT) {
            MediaBackup::restore($mediaRoot, $root);
        }
    }

    /**
     * @param array<string, mixed> $progress
     * @param array<string, mixed> $active
     * @return array<string, mixed>
     */
    private static function seal(string $destination, array $progress, array $active, RuntimeConfiguration $configuration, string $cmsRoot, \DateTimeImmutable $now): array
    {
        $database = UpgradeFiles::json($destination . '/database/database.json');
        $live = new DatabaseBackup($configuration->connect());
        if ($live->identity() !== $database['identity'] || $live->fingerprint() !== $database['fingerprint'] || !MediaBackup::unchanged($configuration->mediaRoot, $destination)
            || hash_file('sha256', $active['config']) !== $progress['configSha256'] || hash_file('sha256', $destination . '/cms.json') !== $progress['configSha256']
            || UpgradeFiles::inventory($active['runtime']) !== UpgradeFiles::inventory($destination . '/release/runtime')
            || ($configuration->profileRoot !== null && UpgradeFiles::inventory($configuration->profileRoot) !== UpgradeFiles::inventory($destination . '/release/profile'))
            || UpgradeChecks::publicRelease($configuration) !== $progress['publicReleaseSha256']) {
            throw new UpgradeFailure('backup_source_changed_create_new_backup');
        }
        $document = ['formatVersion' => self::FORMAT, 'createdAt' => $now->format(DATE_ATOM), 'startedAt' => $progress['startedAt'], 'active' => $active, 'cmsRoot' => $cmsRoot,
            'mediaRoot' => $configuration->mediaRoot, 'publicReleaseSha256' => $progress['publicReleaseSha256'], 'media' => MediaBackup::verifyCopies($destination),
            'files' => UpgradeFiles::inventory($destination, self::MAX_FILES, self::MAX_BYTES, ['backup.json', MediaBackup::COPIES, self::PROGRESS])];
        UpgradeFiles::writeJson($destination . '/backup.json', $document);
        HostIo::required(fn() => unlink($destination . '/' . self::PROGRESS));
        return $document;
    }

    /** @return array<string, mixed>|null */
    private static function progress(string $destination): ?array
    {
        if (!is_file($destination . '/' . self::PROGRESS)) {
            return null;
        }
        $progress = UpgradeFiles::json($destination . '/' . self::PROGRESS);
        return ($progress['formatVersion'] ?? null) === self::FORMAT && in_array($progress['phase'] ?? null, ['database', 'release', 'media', 'seal'], true) ? $progress : null;
    }

    /**
     * @param array<string, mixed> $progress
     * @return array<string, mixed>
     */
    private static function advance(string $destination, array $progress, string $phase): array
    {
        $progress['phase'] = $phase;
        UpgradeFiles::writeJson($destination . '/' . self::PROGRESS, $progress);
        return $progress;
    }

    /**
     * @param array<string, mixed> $progress
     * @param array<string, mixed> $facts
     * @return array<string, mixed>
     */
    private static function incomplete(array $progress, array $facts = []): array
    {
        return ['incomplete' => true, 'phase' => $progress['phase'], ...$facts];
    }
}
