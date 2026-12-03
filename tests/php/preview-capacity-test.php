<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Compiler\FilesystemMediaSource;
use Utsuri\PortableCms\Conventional\Compiler\FrozenMedia;
use Utsuri\PortableCms\Conventional\Compiler\PreparedMedia;
use Utsuri\PortableCms\Conventional\Preview\FilesystemPreviewStore;
use Utsuri\PortableCms\Conventional\Preview\PreviewArtifact;
use Utsuri\PortableCms\Conventional\Preview\PreviewBuild;
use Utsuri\PortableCms\Conventional\Preview\PreviewCapacity;
use Utsuri\PortableCms\Conventional\Preview\PreviewJob;
use Utsuri\PortableCms\Conventional\Publication\ReleaseArtifact;

/** @return array<string, mixed> */
function previewCapacitySchema(string $name): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/schemas/' . $name), true, 128, JSON_THROW_ON_ERROR);
}

/** A private 960-pixel derivative and its frozen identity, as the compiler places it. */
function previewCapacityRendition(string $mediaRoot, string $id, string $bytes): FrozenMedia
{
    $path = $mediaRoot . '/derivatives/' . $id . '/' . $id . '-960-webp.webp';
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0700, true);
    }
    file_put_contents($path, $bytes);
    return new FrozenMedia($id, null, 'display_960_webp', 'image/webp', strlen($bytes), hash('sha256', $bytes), 960, 640);
}

$tests['the website preview admits a site with about 6,000 images within its measured bounds'] = static function (): void {
    // The site: 1,698 records, 5,891 images with about 24,000 derivatives, 4,282 selected relationships.
    assertSameValue([2_200, 7_000, 28_000, 32_000], [PreviewCapacity::RECORDS, PreviewCapacity::MEDIA, PreviewCapacity::DERIVATIVES, PreviewCapacity::RELATIONSHIPS], 'the measured preview counts');
    assertSameValue(4 * PreviewCapacity::MEDIA, PreviewCapacity::DERIVATIVES, 'four widths for every image');
    // The site selects 4.8 MB of bodies and image text; its frozen encoding is about twice that.
    assertSameValue([6 * 1024 ** 2, 16 * 1024 ** 2, 1_000_000], [PreviewCapacity::SELECTED_BYTES, PreviewCapacity::SNAPSHOT_BYTES, PreviewCapacity::SNAPSHOT_NODES], 'the measured selected and frozen byte bounds');
    // Every width of every image and its feed copy can be public: 35,000 files at the counts.
    assertSameValue([40_000, 32 * 1024 ** 2, 750_000], [PreviewCapacity::ARTIFACT_FILES, PreviewCapacity::ARTIFACT_JSON_BYTES, PreviewCapacity::ARTIFACT_JSON_NODES], 'the measured artifact bounds');
    assertSameValue(PreviewCapacity::ARTIFACT_FILES + 1, \Utsuri\PortableCms\Conventional\Preview\PREVIEW_ARTIFACT_MAX_FILES, 'the private inventory keeps artifact.json beside the listed files');
    $snapshot = previewCapacitySchema('portable-cms-snapshot-v1.schema.json');
    assertTrueValue($snapshot['properties']['records']['maxItems'] >= PreviewCapacity::RECORDS && $snapshot['properties']['media']['maxItems'] >= PreviewCapacity::MEDIA, 'the frozen snapshot schema admits the preview counts');
    $artifact = previewCapacitySchema('portable-cms-artifact-v1.schema.json');
    assertSameValue(PreviewCapacity::ARTIFACT_FILES, $artifact['properties']['files']['maxItems'], 'the artifact schema follows the file bound');
    assertSameValue(PreviewCapacity::ARTIFACT_FILES, $artifact['properties']['publicMedia']['maxItems'], 'each public rendition is one listed file');
    assertTrueValue(previewCapacitySchema('portable-cms-feed-snapshot-v1.schema.json')['properties']['media']['maxItems'] >= PreviewCapacity::MEDIA, 'the feed can carry every image of the selection');
    assertSameValue(8 * 1024 ** 3, ReleaseArtifact::MAX_BYTES, 'one release, images included, is verified at once: at most 8 GiB');
};

$tests['a preview inventory is bounded and indexed by path'] = static function (): void {
    $artifacts = [new PreviewArtifact('index.html', 'text/html; charset=utf-8', 1, str_repeat('a', 64))];
    for ($index = 1; $index < \Utsuri\PortableCms\Conventional\Preview\PREVIEW_ARTIFACT_MAX_FILES; $index++) {
        $artifacts[] = new PreviewArtifact('media/' . $index . '.webp', 'image/webp', 1, str_repeat('b', 64));
    }
    $build = new PreviewBuild($artifacts);
    $last = 'media/' . (\Utsuri\PortableCms\Conventional\Preview\PREVIEW_ARTIFACT_MAX_FILES - 1) . '.webp';
    assertSameValue($last, $build->artifact($last)?->path, 'a file of a large inventory is found by its path');
    assertSameValue(null, $build->artifact('media/0.webp'), 'unknown paths are not served');
    assertTrueValue(!array_key_exists('placed', $build->manifest()), 'placement facts never enter the stored manifest');
    $artifacts[] = new PreviewArtifact('one-more.html', 'text/html; charset=utf-8', 1, str_repeat('c', 64));
    try {
        new PreviewBuild($artifacts);
        throw new RuntimeException('An inventory beyond the bound was accepted');
    } catch (InvalidArgumentException) {
    }
};

$tests['prepared media are verified once and placed later without reading them again'] = static function (): void {
    $root = sys_get_temp_dir() . '/portable-prepared-' . bin2hex(random_bytes(8));
    mkdir($root . '/output', 0700, true);
    try {
        $media = previewCapacityRendition($root . '/media', str_repeat('1', 32), "RIFF\x0c\x00\x00\x00WEBPfirst");
        $other = previewCapacityRendition($root . '/media', str_repeat('2', 32), "RIFF\x0c\x00\x00\x00WEBPother");
        $changed = previewCapacityRendition($root . '/media', str_repeat('3', 32), "RIFF\x0c\x00\x00\x00WEBPthird");
        file_put_contents($root . '/media/derivatives/' . $changed->id . '/' . $changed->id . '-960-webp.webp', "RIFF\x0c\x00\x00\x00WEBPTHIRD");
        $prepared = new PreparedMedia($root . '/prepared');
        $source = new FilesystemMediaSource($root . '/media', true, $prepared);
        assertSameValue(null, $prepared->path($media), 'nothing is prepared before verification');
        $source->prepare($media);
        $source->prepare($other);
        try {
            $source->prepare($changed);
            throw new RuntimeException('Changed bytes were prepared');
        } catch (RuntimeException $error) {
            assertSameValue('Compiler media source failed immutable verification', $error->getMessage(), 'changed bytes are refused');
        }
        assertSameValue(null, $prepared->path($changed), 'refused bytes leave no entry');
        assertSameValue(['.', '..', $media->checksum, $other->checksum], (static function () use ($root): array {
            $names = scandir($root . '/prepared') ?: [];
            sort($names);
            return $names;
        })(), 'only verified entries remain, without temporary names');
        // The private derivative is gone: a prepared rendition is still placed, without reading the source.
        unlink($root . '/media/derivatives/' . $media->id . '/' . $media->id . '-960-webp.webp');
        $placed = $source->place($media, $root . '/output/first.webp');
        assertSameValue(['byteSize' => $media->byteSize, 'sha256' => $media->checksum, 'linked' => true], $placed, 'a prepared rendition is linked');
        assertSameValue($media->checksum, hash_file('sha256', $root . '/output/first.webp'), 'the placed file holds the verified bytes');
        try {
            $source->place($changed, $root . '/output/changed.webp');
            throw new RuntimeException('Changed bytes were placed');
        } catch (RuntimeException) {
            assertTrueValue(!file_exists($root . '/output/changed.webp'), 'refused bytes are not left in the artifact');
        }
        $prepared->retain([$other->checksum => true]);
        assertSameValue(null, $prepared->path($media), 'entries no build uses are released');
        assertTrueValue($prepared->path($other) !== null, 'entries in use are kept');
        assertTrueValue(is_file($root . '/output/first.webp'), 'a built artifact keeps its own link');
    } finally {
        RestoreTestFixture::remove($root);
    }
};

$tests['a committed preview verifies placed media by their unchanged files'] = static function (): void {
    $root = sys_get_temp_dir() . '/portable-preview-commit-' . bin2hex(random_bytes(8));
    mkdir($root, 0700);
    try {
        $store = new FilesystemPreviewStore($root . '/previews');
        $commit = static function (string $previewId, Closure $change) use ($store): void {
            $job = new PreviewJob(str_repeat('c', 32), $previewId, 1, 3, str_repeat('d', 64), new DateTimeImmutable('+15 minutes'));
            $work = $store->workingPath($job);
            mkdir($work . '/media', 0700, true);
            file_put_contents($work . '/index.html', '<p>Hello</p>');
            // Placed media are links to verified bytes whose other name keeps their inode.
            file_put_contents($work . '/../kept-' . $previewId, 'image bytes');
            link($work . '/../kept-' . $previewId, $work . '/media/image.webp');
            clearstatcache();
            $stat = stat($work . '/media/image.webp');
            $build = new PreviewBuild([
                new PreviewArtifact('index.html', 'text/html; charset=utf-8', 12, hash('sha256', '<p>Hello</p>')),
                new PreviewArtifact('media/image.webp', 'image/webp', 11, hash('sha256', 'image bytes')),
            ], ['media/image.webp' => [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime']]]);
            $change($work);
            $store->commit($job, $work, $build);
        };
        $commit(str_repeat('a', 32), static function (): void {});
        assertTrueValue(is_file($root . '/previews/artifacts/' . str_repeat('a', 32) . '/media/image.webp'), 'unchanged placed media commit');
        try {
            $commit(str_repeat('b', 32), static function (string $work): void {
                unlink($work . '/media/image.webp');
                file_put_contents($work . '/media/image.webp', 'other bytes');
            });
            throw new RuntimeException('A replaced placed file was committed');
        } catch (\Utsuri\PortableCms\Conventional\Preview\PreviewBuildFailure $error) {
            assertSameValue('preview_commit_verification_failed', $error->codeName, 'a replaced file is not the placed one');
        }
    } finally {
        RestoreTestFixture::remove($root);
    }
};
