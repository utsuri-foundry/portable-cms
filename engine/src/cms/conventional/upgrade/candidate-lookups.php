<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Upgrade;

use Utsuri\PortableCms\Conventional\Content\RecordConflict;
use Utsuri\PortableCms\Conventional\Content\RecordRepository;
use Utsuri\PortableCms\Conventional\Content\RecordSnapshot;
use Utsuri\PortableCms\Conventional\Media\LibraryMedia;
use Utsuri\PortableCms\Conventional\Media\MediaLibraryRepository;
use Utsuri\PortableCms\Conventional\Media\MediaPage;

/**
 * The records that saved revisions point at, read once while a candidate's revisions are checked.
 * Records do not change during the check, so each answer holds for every revision; a revision
 * at the export tier names a dozen targets, and the check reads each record once instead.
 * Validation needs only whether a target exists and whether it is deprecated, so only that is kept.
 */
final class CandidateRecordTargets implements RecordRepository
{
    private const MAX_ENTRIES = 50_000;
    /** @var array<string, RecordSnapshot|null> */
    private array $found = [];

    public function __construct(private readonly RecordRepository $records) {}

    public function find(string $typeId, string $recordId): ?RecordSnapshot
    {
        $key = $typeId . "\0" . $recordId;
        if (!array_key_exists($key, $this->found)) {
            if (count($this->found) >= self::MAX_ENTRIES) {
                $this->found = [];
            }
            $record = $this->records->find($typeId, $recordId);
            $this->found[$key] = $record === null ? null : new RecordSnapshot(
                $record->id,
                $record->typeId,
                $record->workflowState,
                $record->revisionId,
                $record->revisionNumber,
                array_intersect_key($record->body, ['deprecated' => true]),
                $record->updatedAt,
                $record->publishedRevisionId,
                $record->publishedRevisionNumber,
                $record->publishedAt,
                $record->editSequence,
            );
        }
        return $this->found[$key];
    }

    public function list(string $typeId, int $limit): array
    {
        throw new \LogicException('Candidate checks only look up records');
    }

    public function create(string $recordId, string $revisionId, string $typeId, string $profileId, string $profileVersion, array $body, array $relationships, string $actorUserId, string $auditId, \DateTimeImmutable $now): RecordSnapshot
    {
        throw new \LogicException('Candidate checks never write records');
    }

    public function update(string $typeId, string $recordId, int $expectedRevisionNumber, string $revisionId, string $profileId, string $profileVersion, array $body, array $relationships, string $actorUserId, string $auditId, \DateTimeImmutable $now): RecordSnapshot|RecordConflict
    {
        throw new \LogicException('Candidate checks never write records');
    }
}

/** The media that saved revisions select, read once while a candidate's revisions are checked. */
final class CandidateMedia implements MediaLibraryRepository
{
    /** The export tier's 20,000 media records with room for references that name no media. */
    private const MAX_ENTRIES = 25_000;
    /** @var array<string, LibraryMedia|null> */
    private array $found = [];

    public function __construct(private readonly MediaLibraryRepository $media) {}

    public function find(string $id): ?LibraryMedia
    {
        if (!array_key_exists($id, $this->found)) {
            if (count($this->found) >= self::MAX_ENTRIES) {
                $this->found = [];
            }
            $this->found[$id] = $this->media->find($id);
        }
        return $this->found[$id];
    }

    public function search(string $query, int $page, string $kind = 'all'): MediaPage
    {
        return $this->media->search($query, $page, $kind);
    }

    public function imageTexts(string $query): array
    {
        return $this->media->imageTexts($query);
    }

    public function usage(string $id): array
    {
        return $this->media->usage($id);
    }

    public function rename(string $id, int $expectedRevision, string $name, string $actorId, string $auditId, \DateTimeImmutable $now, ?\Utsuri\PortableCms\Conventional\Media\MediaText $text = null, ?\Utsuri\PortableCms\Conventional\Media\FocalPoint $focalPoint = null, bool $keepForWebsite = false): bool
    {
        throw new \LogicException('Candidate checks never write media');
    }
}
