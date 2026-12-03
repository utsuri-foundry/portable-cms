<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Media;

use Utsuri\PortableCms\Conventional\Identity\Clock;
use Utsuri\PortableCms\Conventional\Identity\RandomSource;

final readonly class LibraryMedia
{
    public function __construct(
        public string $id,
        public ?string $ownerRecordId,
        public string $name,
        public string $status,
        public string $mime,
        public int $byteSize,
        public ?int $width,
        public ?int $height,
        public int $metadataRevision,
        public ?string $errorCode,
        public ?MediaDerivative $thumbnail,
        public ?MediaText $text = null,
        public FocalPoint $focalPoint = new FocalPoint(),
        public ?VideoFrame $videoFrame = null,
        /** When the upload was completed and its preparation queued. */
        public ?\DateTimeImmutable $uploadedAt = null,
    ) {}
}

final readonly class MediaPage
{
    public const FILTERS = ['all', 'images', 'videos', 'undescribed'];

    /** @param list<LibraryMedia> $items
     * @param string $filter One of FILTERS; "undescribed" lists the images that still need a description in a website language.
     * @param int $undescribed How many images matching the query need a description, for the filter's count.
     * @param list<string> $decorative Undescribed images on this page that only decorative video fields use, which ask for nothing.
     */
    public function __construct(public array $items, public bool $hasNext, public int $page, public string $query, public string $filter = 'all', public int $undescribed = 0, public array $decorative = []) {}

    public static function filter(string $value): string
    {
        return in_array($value, self::FILTERS, true) ? $value : 'all';
    }
}

interface MediaLibraryRepository
{
    /** @param string $kind "all", "images" or "videos", by declared or detected type. */
    public function search(string $query, int $page, string $kind = 'all'): MediaPage;

    /** Every image matching the query with its state and authored text, newest first and bounded, so the library can count and list the ones still to describe.
     * @return list<array{id: string, status: string, text: ?MediaText}>
     */
    public function imageTexts(string $query): array;

    public function find(string $id): ?LibraryMedia;

    /** @return list<array{recordId: string, typeId: string, fieldId: string}> */
    public function usage(string $id): array;

    public function rename(string $id, int $expectedRevision, string $name, string $actorId, string $auditId, \DateTimeImmutable $now, ?MediaText $text = null, ?FocalPoint $focalPoint = null, bool $keepForWebsite = false): bool;
}

final class MediaLibrary
{
    public function __construct(
        private readonly MediaLibraryRepository $repository,
        private readonly FilesystemMediaStore $storage,
        private readonly Clock $clock,
        private readonly RandomSource $random,
        public readonly VideoUploadPolicy $videoUploads = new VideoUploadPolicy(),
        public readonly MediaPreparation $preparation = new MediaPreparation(),
    ) {}

    /** @var array<string, array<string, mixed>> */
    private array $videoFacts = [];

    /** @return array<string, mixed> */
    public function videoFacts(LibraryMedia $media): array
    {
        $derivative = $media->thumbnail;
        if ($media->status !== 'ready' || $derivative?->variant !== 'prepared-video') {
            throw new \Utsuri\PortableCms\Conventional\I18n\InvalidInput('video.facts_unavailable', ['field' => $media->name]);
        }
        $key = $media->id . $derivative->checksum;
        try {
            return $this->videoFacts[$key] ??= is_bool($derivative->parameters['hasAudio'] ?? null) && is_int($derivative->parameters['durationMilliseconds'] ?? null) && is_string($derivative->parameters['codec'] ?? null)
                ? [...$derivative->parameters, 'width' => $derivative->width, 'height' => $derivative->height]
                : $this->storage->videoFacts($derivative);
        } catch (MediaProcessingFailure $error) {
            throw new \Utsuri\PortableCms\Conventional\I18n\InvalidInput('video.facts_unavailable', ['field' => $media->name], $error);
        }
    }

    public function search(string $query = '', int $page = 1): MediaPage
    {
        $result = $this->repository->search(mb_substr(trim($query), 0, 100), max(1, min(1000, $page)));
        return new MediaPage(array_map($this->withFrame(...), $result->items), $result->hasNext, $result->page, $result->query);
    }

    /**
     * One page of the library under a filter, with the count of images still to describe for the same query.
     * @param list<string> $locales The website languages a description must cover.
     * @param list<string> $decorativeFields "typeId/fieldId" of the profile's decorative video fields. An image
     *     that only these fields use needs no description, so it is neither counted nor asked for.
     */
    public function browse(string $query, int $page, string $filter, array $locales, string $defaultLocale, array $decorativeFields = []): MediaPage
    {
        $query = mb_substr(trim($query), 0, 100);
        $page = max(1, min(1000, $page));
        $filter = MediaPage::filter($filter);
        $undescribed = [];
        foreach ($this->repository->imageTexts($query) as $image) {
            if ($image['status'] !== 'ready') {
                continue; // A file still being prepared, or one that failed, is not asked for a description yet.
            }
            $text = $image['text'] ?? MediaText::from();
            foreach ($locales as $locale) {
                if (!$text->publishable($locale, $defaultLocale)) {
                    $undescribed[] = $image['id'];
                    break;
                }
            }
        }
        $decorative = [];
        if ($decorativeFields !== [] && $undescribed !== []) {
            foreach ($this->uses($undescribed) as $id => $uses) {
                $only = $uses !== [];
                foreach ($uses as $use) {
                    $only = $only && in_array($use->typeId . '/' . $use->fieldId, $decorativeFields, true);
                }
                if ($only) {
                    $decorative[] = $id;
                }
            }
            $undescribed = array_values(array_diff($undescribed, $decorative));
        }
        if ($filter === 'undescribed') {
            $items = [];
            foreach (array_slice($undescribed, ($page - 1) * 20, 20) as $id) {
                $media = $this->find($id);
                if ($media !== null) {
                    $items[] = $media;
                }
            }
            return new MediaPage($items, count($undescribed) > $page * 20, $page, $query, $filter, count($undescribed));
        }
        $result = $this->repository->search($query, $page, $filter);
        $items = array_map($this->withFrame(...), $result->items);
        $quiet = array_values(array_intersect($decorative, array_map(static fn(LibraryMedia $item): string => $item->id, $items)));
        return new MediaPage($items, $result->hasNext, $result->page, $result->query, $filter, count($undescribed), $quiet);
    }

    public function find(string $id): ?LibraryMedia
    {
        $media = preg_match('/\A[a-f0-9]{32}\z/', $id) === 1 ? $this->repository->find($id) : null;
        return $media === null ? null : $this->withFrame($media);
    }

    /** @return list<array{recordId: string, typeId: string, fieldId: string}> */
    public function usage(string $id): array
    {
        return $this->find($id) === null ? [] : $this->repository->usage($id);
    }

    /**
     * Where each file is used under the deletion rule, with Website settings included.
     * @param list<string> $ids
     * @return array<string, list<MediaUse>>
     */
    public function uses(array $ids): array
    {
        if ($this->repository instanceof MediaDeletionRepository) {
            return $this->repository->uses($ids);
        }
        $uses = [];
        foreach ($ids as $id) {
            $uses[$id] = array_map(static fn(array $item): MediaUse => MediaUse::record($item['recordId'], $item['typeId'], $item['fieldId']), $this->usage($id));
        }
        return $uses;
    }

    public function deletable(): bool
    {
        return $this->repository instanceof MediaDeletionRepository;
    }

    /**
     * @param list<string> $ids
     * @return list<string> The files that cannot be deleted at this moment, because they are being prepared or previewed.
     */
    public function busy(array $ids): array
    {
        return $this->repository instanceof MediaDeletionRepository ? $this->repository->busy($ids, $this->clock->now()) : $ids;
    }

    /**
     * Deletes the files nothing uses, then their private bytes. Files that became used or busy are kept.
     * @param list<string> $ids At most one library page.
     */
    public function delete(array $ids, string $actorId): MediaDeletionResult
    {
        $ids = array_values(array_unique($ids));
        if ($ids === [] || count($ids) > 20 || !$this->repository instanceof MediaDeletionRepository) {
            throw new \InvalidArgumentException('Choose between 1 and 20 files to delete.');
        }
        $result = $this->repository->delete($ids, $actorId, fn(): string => bin2hex($this->random->bytes(16)), $this->clock->now());
        $this->removeFiles($result->removed);
        return $result;
    }

    /** @param list<RemovedMedia> $removed Files whose rows are already gone. */
    public function removeFiles(array $removed): void
    {
        foreach ($removed as $media) {
            $this->storage->remove($media);
        }
    }

    /** @param list<string> $sessionIds Cancelled uploads whose rows are already gone. */
    public function removeUploads(array $sessionIds): void
    {
        foreach ($sessionIds as $session) {
            $this->storage->removeUpload($session);
        }
    }

    public function rename(string $id, int $revision, string $name, string $actorId, ?MediaText $text = null, ?FocalPoint $focalPoint = null): bool
    {
        $media = $this->find($id);
        if ($focalPoint !== null && $media !== null && !str_starts_with($media->mime, 'image/')) {
            throw new \Utsuri\PortableCms\Conventional\I18n\InvalidInput('media.focal.invalid');
        }
        if ($media === null || $revision < 1 || trim($name) === '' || mb_strlen($name) > 180
            || preg_match('/[\x00-\x1f\x7f]/u', $name) === 1) {
            throw new \InvalidArgumentException('Enter a name of at most 180 characters.');
        }
        return $this->repository->rename($id, $revision, trim($name), $actorId, bin2hex($this->random->bytes(16)), $this->clock->now(), $text, $focalPoint);
    }

    public function video(string $id): ?MediaDelivery
    {
        $media = $this->find($id);
        return $media === null || $media->status !== 'ready' || $media->thumbnail?->variant !== 'prepared-video'
            ? null : $this->storage->readVideo($media->thumbnail);
    }

    public function keepForWebsite(string $id, int $revision, string $actorId): bool
    {
        $media = $this->find($id);
        if ($media === null || $media->status !== 'ready' || !in_array($media->mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new \Utsuri\PortableCms\Conventional\I18n\InvalidInput('website_media.image_required');
        }
        if ($media->ownerRecordId === null) {
            return $media->metadataRevision === $revision;
        }
        return $this->repository->rename($id, $revision, $media->name, $actorId, bin2hex($this->random->bytes(16)), $this->clock->now(), keepForWebsite: true);
    }

    public function cacheVideoFrame(string $id, string $sourceChecksum, string $bytes): bool
    {
        $video = $this->find($id);
        if ($video?->status !== 'ready' || $video->thumbnail?->variant !== 'prepared-video'
            || !hash_equals($video->thumbnail->checksum, $sourceChecksum)) {
            return false;
        }
        return $this->storage->cacheVideoFrame($video->thumbnail, $bytes);
    }

    private function withFrame(LibraryMedia $media): LibraryMedia
    {
        if ($media->status !== 'ready' || $media->thumbnail?->variant !== 'prepared-video') {
            return $media;
        }
        $thumbnail = $media->thumbnail;
        if (!is_int($thumbnail->parameters['durationMilliseconds'] ?? null) || !is_string($thumbnail->parameters['codec'] ?? null)) {
            try {
                $facts = $this->videoFacts($media);
                $thumbnail = new MediaDerivative($thumbnail->mediaId, $thumbnail->variant, $thumbnail->objectKey, $thumbnail->filename, $thumbnail->mime, $thumbnail->width, $thumbnail->height, $thumbnail->byteSize, $thumbnail->checksum, $thumbnail->processorId, $thumbnail->processorVersion, $thumbnail->recipeVersion, [...$thumbnail->parameters, ...$facts]);
            } catch (\InvalidArgumentException) {
                // Unavailable legacy bytes retain a visible video fallback, never a preparing state.
            }
        }
        try {
            $frame = $this->storage->videoFrame($media->thumbnail);
        } catch (MediaProcessingFailure) {
            $frame = null;
        }
        return new LibraryMedia(
            $media->id,
            $media->ownerRecordId,
            $media->name,
            $media->status,
            $media->mime,
            $media->byteSize,
            $media->width,
            $media->height,
            $media->metadataRevision,
            $media->errorCode,
            $thumbnail,
            $media->text,
            $media->focalPoint,
            $frame,
            $media->uploadedAt,
        );
    }

    public function thumbnail(string $id): ?string
    {
        $media = $this->find($id);
        if ($media?->status === 'ready' && $media->thumbnail?->variant === 'prepared-video') {
            return $this->storage->readVideoFrame($media->thumbnail);
        }
        if ($media === null || $media->status !== 'ready' || $media->thumbnail === null || $media->thumbnail->mime !== 'image/webp') {
            return null;
        }
        return $this->storage->readThumbnail($media->thumbnail);
    }
}
