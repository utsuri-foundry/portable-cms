<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Content\ContentService;
use Utsuri\PortableCms\Conventional\Content\MariaDbRecordRepository;
use Utsuri\PortableCms\Conventional\Content\ProfilePackage;
use Utsuri\PortableCms\Conventional\Content\RecordDeletion;
use Utsuri\PortableCms\Conventional\Content\RecordSnapshot;
use Utsuri\PortableCms\Conventional\Content\ValidationFailure;
use Utsuri\PortableCms\Conventional\Database\MigrationRunner;
use Utsuri\PortableCms\Conventional\Export\MariaDbExportRepository;
use Utsuri\PortableCms\Conventional\Export\NormalizedExport;
use Utsuri\PortableCms\Conventional\Identity\AdministratorBootstrap;
use Utsuri\PortableCms\Conventional\Identity\SessionContext;
use Utsuri\PortableCms\Conventional\Media\FilesystemMediaStore;
use Utsuri\PortableCms\Conventional\Media\FilesystemUploadStorage;
use Utsuri\PortableCms\Conventional\Media\ImagickRasterProcessor;
use Utsuri\PortableCms\Conventional\Media\MariaDbMediaJobRepository;
use Utsuri\PortableCms\Conventional\Media\MariaDbMediaLibrary;
use Utsuri\PortableCms\Conventional\Media\MariaDbUploadRepository;
use Utsuri\PortableCms\Conventional\Media\MediaJobRunner;
use Utsuri\PortableCms\Conventional\Media\MediaLibrary;
use Utsuri\PortableCms\Conventional\Media\MediaText;
use Utsuri\PortableCms\Conventional\Media\MediaUploadService;
use Utsuri\PortableCms\Conventional\Media\PreparedMediaProcessor;
use Utsuri\PortableCms\Conventional\Publication\MariaDbWebsitePublication;
use Utsuri\PortableCms\Conventional\Publication\WebsitePublicationService;
use Utsuri\PortableCms\Conventional\Restore\RestorePlan;

require_once dirname(__DIR__, 2) . '/engine/src/cms/conventional/bootstrap.php';
require_once __DIR__ . '/assertions.php';
require_once __DIR__ . '/identity-test.php';
require_once __DIR__ . '/restore-fixture.php';

function mediaDeletionImage(string $colour): string
{
    $image = new Imagick();
    try {
        $image->newImage(640, 640, new ImagickPixel($colour));
        $image->setImageFormat('png');
        return $image->getImageBlob();
    } finally {
        $image->clear();
    }
}

/** Uploads one file to a record (or the website) through the ordinary resumable service. */
function mediaDeletionUpload(MediaUploadService $uploads, ContentService $content, ?string $recordId, string $name, string $type, string $bytes, string $actor): string
{
    $session = $recordId === null
        ? $uploads->createWebsite($name, $type, strlen($bytes), 'upload-' . md5($name), $actor)
        : $uploads->create('project', $recordId, $content->find('project', $recordId)->revisionNumber, $name, $type, strlen($bytes), 'upload-' . md5($name), $actor);
    $stream = \Utsuri\PortableCms\Conventional\Http\RequestBody::fromString($bytes)->open();
    try {
        $uploads->uploadPart($session->id, 1, strlen($bytes), $stream, $actor);
    } finally {
        fclose($stream);
    }
    return $uploads->complete($session->id, $actor)['media']['id'];
}

/** @param array<string, mixed> $changes */
function mediaDeletionSave(ContentService $content, string $id, array $changes, string $actor): RecordSnapshot
{
    $record = $content->find('project', $id);
    $input = $record->body;
    foreach ($record->body as $field => $value) {
        if (is_array($value) && in_array($field, ['gallery', 'credits'], true)) {
            $input[$field] = json_encode($value, JSON_THROW_ON_ERROR);
        }
        if ($field === 'trailer' && is_array($value)) {
            $input[$field] = json_encode($value, JSON_THROW_ON_ERROR);
        }
        if (is_int($value)) {
            $input[$field] = (string) $value;
        }
    }
    $saved = $content->update('project', $id, $record->revisionNumber, [...$input, ...$changes], $actor);
    assertTrueValue($saved instanceof RecordSnapshot, 'the project saves: ' . ($saved instanceof ValidationFailure ? implode(', ', array_map(static fn($message): string => $message->key, $saved->errors)) : 'conflict'));
    return $saved;
}

$root = dirname(__DIR__, 2);
$dsn = getenv('CMS_TEST_MEDIA_DELETION_DSN');
if (!is_string($dsn) || $dsn === '') {
    throw new RuntimeException('An isolated media deletion database is required');
}
$pdo = new PDO($dsn, 'portable', 'integration-secret', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$migrations = glob($root . '/engine/migrations/*.sql') ?: throw new RuntimeException('Migrations are unavailable');
sort($migrations, SORT_STRING);
(new MigrationRunner($pdo))->apply($migrations);
$clock = new IdentityTestClock(new DateTimeImmutable('2026-11-20T10:00:00Z'));
$random = new IdentityTestRandom();
$actor = (new AdministratorBootstrap($pdo, $clock, $random))->create('media-deletion@example.test', 'Media deletion owner', 'fictional media deletion password');
$session = new SessionContext('test-session', 'authenticated', $actor, 'media-deletion@example.test', 'Media deletion owner', 'owner', 'token', 'csrf', $clock->now()->modify('+1 hour'), false);
$package = ProfilePackage::load($root . '/profiles/reference-studio');
$profile = $package->manifest;
$state = sys_get_temp_dir() . '/media-deletion-' . bin2hex(random_bytes(8));
mkdir($state . '/media', 0700, true);
try {
    $store = new FilesystemMediaStore($state . '/media');
    $library = new MediaLibrary(new MariaDbMediaLibrary($pdo), $store, $clock, $random);
    $content = new ContentService(new MariaDbRecordRepository($pdo), $profile, $clock, $random, $library);
    $uploads = new MediaUploadService(new MariaDbUploadRepository($pdo), new FilesystemUploadStorage($state . '/media'), $clock, $random, true, profile: $profile);
    $runner = new MediaJobRunner(new MariaDbMediaJobRepository($pdo, prepareWidths: true), $store, new PreparedMediaProcessor(new ImagickRasterProcessor()), $clock, $random);
    $title = static fn(string $text): array => array_fill_keys($profile->locales, $text);
    $a = $content->create('project', ['title' => $title('Film A'), 'gallery' => '[]'], $actor);
    $b = $content->create('project', ['title' => $title('Film B'), 'gallery' => '[]'], $actor);
    assertTrueValue($a instanceof RecordSnapshot && $b instanceof RecordSnapshot, 'two fictional films exist');
    $onlyA = mediaDeletionUpload($uploads, $content, $a->id, 'Only A.png', 'image/png', mediaDeletionImage('#203040'), $actor);
    $shared = mediaDeletionUpload($uploads, $content, $a->id, 'Shared.png', 'image/png', mediaDeletionImage('#304050'), $actor);
    $poster = mediaDeletionUpload($uploads, $content, $a->id, 'Poster.png', 'image/png', mediaDeletionImage('#405060'), $actor);
    $video = mediaDeletionUpload($uploads, $content, $a->id, 'Trailer.mp4', 'video/mp4', (string) file_get_contents($root . '/tests/fixtures/video/prepared.mp4'), $actor);
    $old = mediaDeletionUpload($uploads, $content, $b->id, 'Old.png', 'image/png', mediaDeletionImage('#506070'), $actor);
    $ready = mediaDeletionUpload($uploads, $content, $b->id, 'Ready.png', 'image/png', mediaDeletionImage('#607080'), $actor);
    $unused = mediaDeletionUpload($uploads, $content, $b->id, 'Unused.png', 'image/png', mediaDeletionImage('#708090'), $actor);
    $icon = mediaDeletionUpload($uploads, $content, null, 'Icon.png', 'image/png', mediaDeletionImage('#8090a0'), $actor);
    $runs = $runner->runBounded('media-deletion', 40, 120);
    (new \Utsuri\PortableCms\Conventional\Media\MariaDbRasterWidthQueue($pdo))->enqueue($clock->now());
    $runs = [...$runs, ...$runner->runBounded('media-deletion-widths', 40, 120)];
    assertTrueValue(count(array_filter($runs, static fn($run): bool => $run->completed)) >= 8, 'every file and its widths are prepared by the real queue');
    foreach ([$onlyA, $shared, $poster, $old, $ready, $unused] as $id) {
        $item = $library->find($id);
        assertSameValue(true, $library->rename($id, $item->metadataRevision, $item->name, $actor, MediaText::from(['formatVersion' => 1, 'decorative' => true, 'translations' => []])), 'a fictional image is marked decorative');
    }
    assertTrueValue((int) $pdo->query("SELECT COUNT(*) FROM cms_media_derivatives WHERE media_id = '{$unused}'")->fetchColumn() > 1, 'the unused image has its display version and a width');

    mediaDeletionSave($content, $a->id, ['gallery' => json_encode([$onlyA, $shared]), 'trailer' => json_encode(['mediaId' => $video, 'posterId' => $poster])], $actor);
    mediaDeletionSave($content, $b->id, ['gallery' => json_encode([$old])], $actor);
    $bSaved = mediaDeletionSave($content, $b->id, ['gallery' => json_encode([$shared, $ready]), 'trailer' => json_encode(['mediaId' => $video, 'posterId' => $poster])], $actor);
    // Publication rules belong to other tests; the repository marks this version ready directly.
    $published = (new MariaDbRecordRepository($pdo))->transition($bSaved, 'published', bin2hex($random->bytes(16)), $profile->id, $profile->version, $actor, bin2hex($random->bytes(16)), $clock->now());
    assertTrueValue($published instanceof RecordSnapshot && $published->workflowState === 'published', 'Film B has a ready version');
    mediaDeletionSave($content, $b->id, ['gallery' => json_encode([$shared]), 'related' => [$a->id]], $actor);
    $publication = new WebsitePublicationService(new MariaDbWebsitePublication($pdo), $profile, $clock, $random);
    $publication->save([...$publication->load()->document(), 'revision' => 1, 'websiteName' => 'Fictional deletion studio', 'iconMediaId' => $icon,
        'translations' => array_map(static fn(string $locale): array => ['locale' => $locale, 'message' => 'A fictional studio opens soon.', 'contact' => ''], $profile->locales)], 0, $session, false);

    // The one rule: current or ready versions of any record, and Website settings.
    $uses = $library->uses([$unused, $icon, $shared, $ready, $old, $video]);
    assertSameValue([], $uses[$unused], 'an image nothing chose is unused');
    assertSameValue([], $uses[$old], 'an image only an old revision chose is unused');
    assertSameValue('icon', $uses[$icon][0]->setting ?? null, 'the website icon is used by Website settings');
    $sharedBy = array_map(static fn($use): string => (string) $use->recordId, $uses[$shared]);
    $films = [$a->id, $b->id];
    sort($sharedBy);
    sort($films);
    assertSameValue($films, $sharedBy, 'a shared image names both films once each');
    assertSameValue([[$b->id, 'gallery', true]], array_map(static fn($use): array => [$use->recordId, $use->fieldId, $use->readyOnly], $uses[$ready]), 'an image only the ready version keeps is still used, and says so');
    assertSameValue(['trailer', 'trailer'], array_map(static fn($use): string => (string) $use->fieldId, $uses[$video]), 'a typed video reference counts as use');

    // A running preparation job makes a file busy; nothing is deleted under it.
    $job = (string) $pdo->query("SELECT id FROM cms_jobs WHERE JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.mediaId')) = '{$unused}' ORDER BY id LIMIT 1")->fetchColumn();
    $pdo->prepare("UPDATE cms_jobs SET status = 'running', lease_token = :token, lease_expires_at = :expiry WHERE id = :id")->execute(['token' => str_repeat('e', 64), 'expiry' => $clock->now()->modify('+5 minutes')->format('Y-m-d H:i:s.u'), 'id' => $job]);
    assertSameValue([$unused], $library->busy([$unused, $old]), 'a file being prepared is busy');
    assertSameValue('busy', $library->delete([$unused], $actor)->kept[$unused] ?? null, 'a busy file is kept');
    $pdo->prepare("UPDATE cms_jobs SET status = 'completed', lease_token = NULL, lease_expires_at = NULL WHERE id = :id")->execute(['id' => $job]);

    $unusedOriginal = (string) $pdo->query("SELECT original_key FROM cms_media WHERE id = '{$unused}'")->fetchColumn();
    $result = $library->delete([$unused, $old, $icon, $shared, $ready], $actor);
    assertSameValue([$unused, $old], array_map(static fn($removed): string => $removed->id, $result->removed), 'only unused files are deleted');
    assertSameValue(['icon' => 'used', 'shared' => 'used', 'ready' => 'used'], ['icon' => $result->kept[$icon], 'shared' => $result->kept[$shared], 'ready' => $result->kept[$ready]], 'used files are kept, with the reason');
    foreach ([$unused, $old] as $id) {
        assertSameValue(0, (int) $pdo->query("SELECT (SELECT COUNT(*) FROM cms_media WHERE id = '{$id}') + (SELECT COUNT(*) FROM cms_media_derivatives WHERE media_id = '{$id}') + (SELECT COUNT(*) FROM cms_media_upload_sessions WHERE media_id = '{$id}') + (SELECT COUNT(*) FROM cms_jobs WHERE JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.mediaId')) = '{$id}')")->fetchColumn(), 'its rows, widths, receipts and jobs are gone');
        assertTrueValue(!file_exists($state . '/media/derivatives/' . $id), 'its prepared versions are gone');
    }
    assertTrueValue(!file_exists($state . '/media/' . dirname($unusedOriginal)), 'its private original is gone');
    assertSameValue(2, (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_events WHERE event_type = 'media_deleted'")->fetchColumn(), 'each deleted file is audited');
    assertTrueValue($library->find($icon) !== null && $library->find($shared) !== null, 'used files stay in the library');
    assertTrueValue($content->find('project', $b->id) !== null, 'Film B keeps its old revision, which now names a deleted file');

    // Deleting an archived film: references first, then its own files.
    $archived = $content->workflow()->transition('project', $a->id, $content->find('project', $a->id)->revisionNumber, 'archived', $session);
    assertTrueValue($archived instanceof RecordSnapshot, 'Film A is archived');
    $plan = $content->workflow()->deletionPlan('project', $a->id, $session);
    assertSameValue('references', $plan->blocked(), 'Film B pointing at Film A stops the deletion');
    assertSameValue([['recordId' => $b->id, 'typeId' => 'project']], $plan->references, 'the pointing film is named');
    $refused = $content->workflow()->delete('project', $a->id, $archived->revisionNumber, $session);
    assertTrueValue($refused instanceof ValidationFailure && $refused->errors['_workflow']->key === 'record_delete.blocked.references', 'the deleting transaction checks references again');
    mediaDeletionSave($content, $b->id, ['related' => []], $actor);
    $unfinished = $uploads->create('project', $a->id, $archived->revisionNumber, 'Unfinished.png', 'image/png', 4096, 'upload-unfinished', $actor);
    $stream = \Utsuri\PortableCms\Conventional\Http\RequestBody::fromString(str_repeat('x', 4096))->open();
    try {
        $uploads->uploadPart($unfinished->id, 1, 4096, $stream, $actor);
    } finally {
        fclose($stream);
    }
    assertTrueValue(is_dir($state . '/media/uploads/' . $unfinished->id), 'the unfinished upload has parts on disk');
    $pdo->prepare("INSERT INTO cms_ai_jobs (id, client_key, actor_id, record_id, status, available_at, expires_at, created_at) VALUES (:id, :key, :actor, :record, 'queued', :time, :expiry, :time2)")
        ->execute(['id' => str_repeat('a', 32), 'key' => str_repeat('b', 64), 'actor' => $actor, 'record' => $a->id, 'time' => $clock->now()->format('Y-m-d H:i:s.u'), 'expiry' => $clock->now()->modify('+1 day')->format('Y-m-d H:i:s.u'), 'time2' => $clock->now()->format('Y-m-d H:i:s.u')]);
    $plan = $content->workflow()->deletionPlan('project', $a->id, $session);
    assertSameValue(null, $plan->blocked(), 'without incoming references the film can be deleted');
    assertSameValue([$onlyA], $plan->deletes, 'only the file nothing else uses goes with it');
    $keeps = array_keys($plan->keeps);
    sort($keeps);
    $expectedKeeps = [$shared, $poster, $video];
    sort($expectedKeeps);
    assertSameValue($expectedKeeps, $keeps, 'files Film B uses stay');
    assertSameValue([1, 1], [$plan->uploads, $plan->suggestions], 'the unfinished upload and the assistant request are counted');
    $deleted = $content->workflow()->delete('project', $a->id, $archived->revisionNumber, $session);
    assertTrueValue($deleted instanceof RecordDeletion, 'Film A is deleted');
    assertSameValue([$unfinished->id], $deleted->cancelledUploads, 'the unfinished upload is cancelled');
    assertTrueValue(!is_dir($state . '/media/uploads/' . $unfinished->id), 'and its parts are removed');
    assertSameValue(null, $content->find('project', $a->id), 'the record is gone');
    assertSameValue(0, (int) $pdo->query("SELECT (SELECT COUNT(*) FROM cms_record_revisions WHERE record_id = '{$a->id}') + (SELECT COUNT(*) FROM cms_ai_jobs WHERE record_id = '{$a->id}') + (SELECT COUNT(*) FROM cms_media_upload_sessions WHERE owner_record_id = '{$a->id}')")->fetchColumn(), 'its history, assistant requests and receipts are gone');
    assertSameValue(null, $library->find($onlyA), 'its own unused file is deleted');
    assertTrueValue(!file_exists($state . '/media/derivatives/' . $onlyA), 'with its private bytes');
    assertSameValue([null, null, null], [$library->find($shared)?->ownerRecordId, $library->find($poster)?->ownerRecordId, $library->find($video)?->ownerRecordId], 'images and the video used elsewhere belong to the website; no other film is made to own them');
    assertSameValue(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_media_upload_sessions WHERE media_id IN ('{$shared}', '{$poster}', '{$video}') AND (owner_record_id IS NOT NULL OR initial_record_revision IS NOT NULL)")->fetchColumn(), 'kept files\' receipts follow them to the website');
    assertSameValue([[$b->id, 'trailer']], array_map(static fn($use): array => [$use->recordId, $use->fieldId], $library->uses([$video])[$video]), 'Film B still uses the video');
    $audit = json_decode((string) $pdo->query("SELECT metadata_json FROM cms_audit_events WHERE event_type = 'archived_record_deleted'")->fetchColumn(), true, 8, JSON_THROW_ON_ERROR);
    assertSameValue([[$onlyA], 1, 1], [$audit['deletedMediaIds'], $audit['cancelledUploads'], $audit['assistanceRequests']], 'the deletion is audited with what went');
    $keptAudit = array_column($audit['keptMedia'], 'ownerRecordId', 'mediaId');
    ksort($keptAudit);
    $expectedAudit = array_fill_keys($expectedKeeps, null);
    ksort($expectedAudit);
    assertSameValue($expectedAudit, $keptAudit, 'the audit says every kept file went to the website');
    assertSameValue(3, (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_events WHERE event_type = 'media_deleted'")->fetchColumn(), 'its file is audited as deleted too');

    // The website's own video: deleted like an image when nothing uses it, kept with its uses when something does.
    $loop = mediaDeletionUpload($uploads, $content, null, 'Website loop.webm', 'video/webm', (string) file_get_contents($root . '/tests/fixtures/video/prepared.webm'), $actor);
    $runner->runBounded('media-deletion-website-video', 4, 60);
    $prepared = $library->find($loop);
    assertSameValue([null, 'ready', 'prepared-video'], [$prepared?->ownerRecordId, $prepared?->status, $prepared?->thumbnail?->variant], 'the website video is prepared by the ordinary queue');
    $frameKey = $state . '/media/video-frames/' . $loop . '-' . $prepared->thumbnail->checksum . '.webp';
    mkdir(dirname($frameKey), 0700, true);
    file_put_contents($frameKey, 'cached frame');
    $loopOriginal = (string) $pdo->query("SELECT original_key FROM cms_media WHERE id = '{$loop}'")->fetchColumn();
    $result = $library->delete([$loop, $video], $actor);
    assertSameValue([$loop], array_map(static fn($removed): string => $removed->id, $result->removed), 'the unused website video is deleted');
    assertSameValue('used', $result->kept[$video] ?? null, 'the website video Film B uses is kept, with the reason');
    assertSameValue(0, (int) $pdo->query("SELECT (SELECT COUNT(*) FROM cms_media WHERE id = '{$loop}') + (SELECT COUNT(*) FROM cms_media_derivatives WHERE media_id = '{$loop}') + (SELECT COUNT(*) FROM cms_media_upload_sessions WHERE media_id = '{$loop}')")->fetchColumn(), 'its rows and receipt are gone');
    assertTrueValue(!file_exists($state . '/media/derivatives/' . $loop) && !file_exists($state . '/media/' . dirname($loopOriginal)) && !file_exists($frameKey), 'its original, prepared video and cached frame are gone');
    assertSameValue(4, (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_events WHERE event_type = 'media_deleted'")->fetchColumn(), 'and its deletion is audited');

    // Export, backup and restore planning accept what deletion leaves behind.
    $export = (new MariaDbExportRepository($pdo, $profile->designRegistries))->create(bin2hex($random->bytes(16)), bin2hex($random->bytes(16)), $actor, $profile->id, $profile->version, $profile->locales, $clock->now());
    $exported = array_column($export->document['media'], 'id');
    assertTrueValue(!in_array($old, $exported, true) && !in_array($onlyA, $exported, true) && in_array($video, $exported, true), 'the export carries only the remaining files');
    assertSameValue(null, array_column($export->document['media'], 'ownerRecordId', 'id')[$video], 'the export carries the website-owned video without a record');
    $normalized = new NormalizedExport($export->document);
    $restorePlan = new RestorePlan($normalized, hash('sha256', $normalized->json()), $package, $clock, $random);
    assertSameValue(count($export->document['revisions']), $restorePlan->report()['revisions'], 'a restore accepts the old revision that names a deleted file');
    $backup = new \Utsuri\PortableCms\Conventional\Upgrade\DatabaseBackup($pdo);
    $fingerprint = $backup->fingerprint();
    $backup->capture($state . '/database-backup');
    $backup->restore($state . '/database-backup', replace: true);
    assertSameValue($fingerprint, $backup->fingerprint(), 'the PHP-only database backup restores exactly after deletions');
    printf("PASS media deletion: used rule across fields, ready versions and Website settings; busy files; unused files with widths, receipts, jobs and originals deleted and audited; archived film deletion with references named, own files deleted, images and the video to the website, an unused website video deleted with its frame, uploads and assistant requests cancelled; export, restore plan and backup after deletion.\n");
} finally {
    RestoreTestFixture::remove($state);
}
