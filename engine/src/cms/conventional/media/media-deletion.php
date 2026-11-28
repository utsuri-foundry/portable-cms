<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Media;

/**
 * Where a file is used. A record use names the field of the record's current or ready version that
 * holds it; a website use names the setting (icon or administration logo) that selects it.
 */
final readonly class MediaUse
{
    public const WEBSITE_SETTINGS = ['icon', 'logo', 'dark_logo'];

    private function __construct(
        public ?string $recordId,
        public ?string $typeId,
        public ?string $fieldId,
        public ?string $setting,
        /** Only the ready version still holds it; the current draft no longer does. */
        public bool $readyOnly = false,
    ) {}

    public static function record(string $recordId, string $typeId, string $fieldId, bool $readyOnly = false): self
    {
        return new self($recordId, $typeId, $fieldId, null, $readyOnly);
    }

    public static function website(string $setting): self
    {
        if (!in_array($setting, self::WEBSITE_SETTINGS, true)) {
            throw new \InvalidArgumentException('Unknown website media setting');
        }
        return new self(null, null, null, $setting);
    }
}

/** The private files of one deleted media row, removed only after its database rows are gone. */
final readonly class RemovedMedia
{
    /** @param list<string> $uploadSessionIds */
    public function __construct(public string $id, public string $originalKey, public array $uploadSessionIds = []) {}
}

final readonly class MediaDeletionResult
{
    /**
     * @param list<RemovedMedia> $removed
     * @param array<string, 'used'|'busy'|'missing'> $kept Identities left in place, with the reason.
     */
    public function __construct(public array $removed, public array $kept = []) {}
}

/**
 * The single rule for when a file may be deleted. A file is used while the current or ready version
 * of any record holds it in any field (compositions, rich text, groups, blocks and typed references
 * included), or while Website settings select it. Old revisions do not count: they stay as they are
 * and simply show the file as deleted. A file is busy while its preparation job is running or a
 * preview waiting to be built includes it.
 */
interface MediaDeletionRepository
{
    /**
     * @param list<string> $ids
     * @param ?string $exceptRecordId A record whose own uses are ignored, because it is being deleted.
     * @return array<string, list<MediaUse>>
     */
    public function uses(array $ids, ?string $exceptRecordId = null): array;

    /**
     * @param list<string> $ids
     * @return list<string> The identities that cannot be deleted at this moment.
     */
    public function busy(array $ids, \DateTimeImmutable $now): array;

    /**
     * Deletes each file that is still unused and not busy, with its derivatives, widths, jobs and
     * upload receipts, in one transaction that also writes one audit event per file.
     * @param list<string> $ids
     * @param \Closure(): string $auditId
     */
    public function delete(array $ids, string $actorId, \Closure $auditId, \DateTimeImmutable $now): MediaDeletionResult;
}

/** A preparation job started between the check and the removal; nothing was deleted. */
final class MediaDeletionBusy extends \RuntimeException {}
