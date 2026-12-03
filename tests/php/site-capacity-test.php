<?php

declare(strict_types=1);

use const Utsuri\PortableCms\Conventional\Export\EXPORT_MAX_DERIVATIVES;
use const Utsuri\PortableCms\Conventional\Export\EXPORT_MAX_FILE_BYTES;
use const Utsuri\PortableCms\Conventional\Export\EXPORT_MAX_FILES;
use const Utsuri\PortableCms\Conventional\Export\EXPORT_MAX_MEDIA;
use const Utsuri\PortableCms\Conventional\Export\EXPORT_MAX_RECORDS;
use const Utsuri\PortableCms\Conventional\Export\EXPORT_MAX_RELATIONSHIPS;
use const Utsuri\PortableCms\Conventional\Export\EXPORT_MAX_REVISIONS;

use Utsuri\PortableCms\Conventional\Export\ExportCapacity;
use Utsuri\PortableCms\Conventional\Export\ExportGraph;
use Utsuri\PortableCms\Conventional\Restore\FilesystemBatchCursor;
use Utsuri\PortableCms\Conventional\Restore\FilesystemRestoreStore;
use Utsuri\PortableCms\Conventional\Restore\RestoreRejected;

/** Generated media rows: no records, so ownership is the website's. */
function siteCapacityMedia(int $count, int $derivatives, int $extraOn = -1): Closure
{
    return static function (string $kind) use ($count, $derivatives, $extraOn): iterable {
        if ($kind !== 'media') {
            return;
        }
        $time = '2026-10-04T09:00:00.000000Z';
        for ($index = 0; $index < $count; $index++) {
            $id = md5('site-capacity-unit:' . $index);
            $rows = [];
            foreach (array_slice([480, 960, 1600, 2400, 3200], 0, $derivatives + ($index === $extraOn ? 1 : 0)) as $width) {
                $rows[] = ['variant' => $width . '-webp', 'fileName' => $id . '-' . $width . '-webp.webp', 'mime' => 'image/webp', 'width' => $width, 'height' => intdiv($width * 2, 3),
                    'byteSize' => 1000, 'sha256' => hash('sha256', $id . $width), 'processorId' => 'unit', 'processorVersion' => '1', 'recipeVersion' => 1, 'parameters' => ['width' => $width], 'createdAt' => $time];
            }
            yield ['id' => $id, 'ownerRecordId' => null, 'status' => 'ready', 'originalName' => 'image.jpg', 'declaredType' => 'image/jpeg', 'detectedType' => 'image/jpeg',
                'width' => 2400, 'height' => 1600, 'original' => ['mime' => 'image/jpeg', 'byteSize' => 4000, 'sha256' => hash('sha256', $id)], 'derivatives' => $rows,
                'createdBy' => str_repeat('a', 32), 'createdAt' => $time, 'updatedAt' => $time];
        }
    };
}

$tests['the chunked package admits a site with about 6,000 images and keeps the legacy meaning'] = static function (): void {
    // The legacy envelope and its file inventory are unchanged.
    assertSameValue([500, 5_000, 16_000, 5_000, 20_000, 25_032, 8_589_934_592], [EXPORT_MAX_RECORDS, EXPORT_MAX_REVISIONS, EXPORT_MAX_RELATIONSHIPS, EXPORT_MAX_MEDIA, EXPORT_MAX_DERIVATIVES, EXPORT_MAX_FILES, EXPORT_MAX_FILE_BYTES], 'v1 limits keep their meaning');
    // The chunked tier: at least 10,000 records, 100,000 revisions and relationships, 20,000 media.
    assertSameValue(['records' => 10_000, 'revisions' => 100_000, 'relationships' => 100_000, 'media' => 20_000], ExportCapacity::LIMITS, 'v2 count limits');
    assertSameValue(ExportCapacity::limit('media') * 4, ExportCapacity::DERIVATIVES, 'four raster widths for every media record');
    assertSameValue(ExportCapacity::limit('media') + ExportCapacity::DERIVATIVES + 32, ExportCapacity::FILES, 'every original, derivative and 32 uploaded fonts');
    $rows = 0;
    foreach (ExportCapacity::COLLECTIONS as $kind) {
        $rows += intdiv(ExportCapacity::limit($kind) + ExportCapacity::CHUNK_ROWS - 1, ExportCapacity::CHUNK_ROWS);
    }
    assertTrueValue($rows <= ExportCapacity::MAX_CHUNKS, 'full row chunks for every collection fit the manifest chunk count');
    // A chunk descriptor is at most 64 hexadecimal digits and two integers.
    assertTrueValue($rows * 130 + 65_536 <= ExportCapacity::MANIFEST_BYTES, 'the manifest of a package at every count limit stays below 1 MiB');
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/schemas/portable-cms-export-v2.schema.json'), true, 64, JSON_THROW_ON_ERROR);
    foreach (ExportCapacity::COLLECTIONS as $kind) {
        assertSameValue(min(ExportCapacity::MAX_CHUNKS, ExportCapacity::limit($kind)), $schema['properties']['collections']['properties'][$kind]['maxItems'], 'the generated v2 schema follows the capacity: ' . $kind);
    }
};

$tests['derivative bounds differ by format and are checked while streaming'] = static function (): void {
    $metadata = ['profile' => ['locales' => ['ca', 'es', 'en']]];
    // 6,000 media with four widths each: beyond the legacy 20,000 derivatives, within the package.
    ExportGraph::validate($metadata, siteCapacityMedia(6_000, 4), ExportCapacity::LIMITS, true, ExportCapacity::DERIVATIVES);
    try {
        ExportGraph::validate($metadata, siteCapacityMedia(6_000, 4), ExportCapacity::LIMITS, true);
        throw new RuntimeException('The legacy derivative bound was widened');
    } catch (InvalidArgumentException) {
    }
    ExportGraph::validate($metadata, siteCapacityMedia(ExportCapacity::limit('media'), 4), ExportCapacity::LIMITS, true, ExportCapacity::DERIVATIVES);
    try {
        ExportGraph::validate($metadata, siteCapacityMedia(ExportCapacity::limit('media'), 4, 7), ExportCapacity::LIMITS, true, ExportCapacity::DERIVATIVES);
        throw new RuntimeException('A derivative beyond the package bound was accepted');
    } catch (InvalidArgumentException) {
    }
    try {
        ExportGraph::validate($metadata, siteCapacityMedia(ExportCapacity::limit('media') + 1, 1), ExportCapacity::LIMITS, true, ExportCapacity::DERIVATIVES);
        throw new RuntimeException('A media record beyond the package bound was accepted');
    } catch (InvalidArgumentException) {
    }
};

$tests['file cursors cover the whole chunked library and bind their intent'] = static function (): void {
    $root = sys_get_temp_dir() . '/portable-capacity-unit-' . bin2hex(random_bytes(8));
    mkdir($root, 0700);
    try {
        $store = new FilesystemRestoreStore($root);
        $cursor = new FilesystemBatchCursor($store, 'progress.json', str_repeat('a', 64), ExportCapacity::FILES);
        $cursor->advance(ExportCapacity::FILES);
        assertSameValue(ExportCapacity::FILES, $cursor->read(), 'a library at the file bound resumes to its end');
        try {
            new FilesystemBatchCursor($store, 'progress.json', str_repeat('a', 64), ExportCapacity::FILES + 1);
            throw new RuntimeException('An unbounded file intent was accepted');
        } catch (RestoreRejected $error) {
            assertSameValue('invalid_batch_intent', $error->reason, 'file intents stay bounded');
        }
        try {
            (new FilesystemBatchCursor($store, 'progress.json', str_repeat('b', 64), ExportCapacity::FILES))->read();
            throw new RuntimeException('Progress of another intent was accepted');
        } catch (RestoreRejected $error) {
            assertSameValue('invalid_batch_progress', $error->reason, 'progress binds its exact intent');
        }
    } finally {
        RestoreTestFixture::remove($root);
    }
};
