<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Content\ProfilePackage;
use Utsuri\PortableCms\Conventional\Identity\SystemClock;
use Utsuri\PortableCms\Conventional\Identity\SystemRandomSource;
use Utsuri\PortableCms\Conventional\Preview\PreviewCapacity;
use Utsuri\PortableCms\Conventional\Restore\MariaDbRestoreWriter;
use Utsuri\PortableCms\Conventional\Restore\RestorePlan;

require_once dirname(__DIR__, 2) . '/engine/src/cms/conventional/bootstrap.php';
require_once __DIR__ . '/assertions.php';
require_once __DIR__ . '/restore-fixture.php';
require_once __DIR__ . '/site-capacity-fixture.php';
require_once __DIR__ . '/site-capacity-run.php';

/*
 * A published-only website preview and its publication, for a site with about 6,000 images
 * (CMS_TEST_CAPACITY_SHAPE=site) or at the preview's count bounds. Each invocation runs in its
 * own PHP process with 256 MiB and a 120-second budget, as the worker does, and is resumed
 * until the operation completes.
 */
$root = dirname(__DIR__, 2);
$migrations = glob($root . '/engine/migrations/*.sql') ?: throw new RuntimeException('Migrations missing');
sort($migrations, SORT_STRING);
$shape = getenv('CMS_TEST_CAPACITY_SHAPE') ?: 'site';
[$pdo, $actor] = capacityDatabase('CMS_TEST_CAPACITY_PREVIEW_DSN', $migrations);
$profile = ProfilePackage::load($root . '/profiles/reference-studio');
$clock = new SystemClock();
$random = new SystemRandomSource();
$state = (getenv('CMS_TEST_CAPACITY_STATE') ?: sys_get_temp_dir()) . '/portable-preview-capacity-' . bin2hex(random_bytes(8));
mkdir($state, 0700);
foreach (['media', 'public'] as $name) {
    mkdir($state . '/' . $name, 0700);
}
$state = realpath($state) ?: throw new RuntimeException('State directory unavailable');
$environment = ['CMS_TEST_CAPACITY_STATE_ROOT' => $state, 'CMS_TEST_CAPACITY_PREVIEW_ACTOR' => $actor];

try {
    $fixture = match ($shape) {
        'site' => SiteCapacityFixture::site($profile)->withWebsite(),
        'smoke' => (new SiteCapacityFixture($profile, 40, 60, 200, 5, 2, false, false))->withWebsite(),
        default => SiteCapacityFixture::previewLimits($profile),
    };
    $start = hrtime(true);
    $written = $fixture->writeFiles($state . '/media');
    CapacityRun::report('fixture_files', $written + ['seconds' => round((hrtime(true) - $start) / 1e9, 2)]);
    $start = hrtime(true);
    $plan = new RestorePlan($fixture, str_repeat('d', 64), $profile, $clock, $random);
    $pdo->beginTransaction();
    (new MariaDbRestoreWriter($pdo))->write($plan, $actor, $clock->now());
    $pdo->prepare('UPDATE cms_site_sequence SET current_sequence = :sequence WHERE singleton_id = 1')->execute(['sequence' => $fixture->count('revisions')]);
    $pdo->commit();
    unset($plan);
    CapacityRun::report('fixture_database', ['records' => $fixture->count('records'), 'media' => $fixture->count('media'), 'relationships' => $fixture->count('relationships'), 'seconds' => round((hrtime(true) - $start) / 1e9, 2)]);

    // The editor's request: freeze the selected content, check it and queue one build.
    $queued = CapacityRun::step('preview', $environment);
    assertSameValue('queued', $queued['status'], 'the preview passes its capacity preflight and queues');
    // The worker: one bounded build, resumed until the preview is ready.
    $built = CapacityRun::until('preview-build', $environment, 'queued', 20);
    assertSameValue('ready', $built['status'], 'the preview builds: ' . json_encode($built));
    assertSameValue($queued['previewId'], $built['previewId'], 'the queued preview is the one built');
    $files = $bytes = $media = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($state . '/media/previews/artifacts/' . $built['previewId'], FilesystemIterator::SKIP_DOTS)) as $file) {
        $files++;
        $bytes += $file->getSize();
        $media += str_starts_with($file->getPathname(), $state . '/media/previews/artifacts/' . $built['previewId'] . '/media/') ? 1 : 0;
    }
    $artifact = json_decode((string) file_get_contents($state . '/media/previews/artifacts/' . $built['previewId'] . '/artifact.json'), true, 64, JSON_THROW_ON_ERROR);
    CapacityRun::report('preview_artifact', ['files' => $files, 'mediaFiles' => $media, 'bytes' => $bytes, 'artifactJsonBytes' => filesize($state . '/media/previews/artifacts/' . $built['previewId'] . '/artifact.json'),
        'routes' => count($artifact['routeIdentities'] ?? []), 'publicMedia' => count($artifact['publicMedia'])]);

    // Publication: approval, then bounded batches until the release is active and verified.
    $approved = CapacityRun::step('publish-approve', $environment + ['CMS_TEST_CAPACITY_PREVIEW_ID' => $built['previewId']]);
    assertSameValue('queued', $approved['status'], 'the ready preview is approved for publication');
    $published = CapacityRun::until('publish', $environment, 'publishing', 200);
    assertSameValue('published', $published['status'], 'the release activates');
    $public = $publicBytes = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($state . '/public', FilesystemIterator::SKIP_DOTS)) as $file) {
        $public++;
        $publicBytes += $file->getSize();
    }
    CapacityRun::report('release', ['files' => $public, 'bytes' => $publicBytes]);
    assertTrueValue($public >= $files + 1, 'every artifact file and the delivery rules are public');
    if ($shape === 'limit') {
        // The fixture sits at the record bound: one more record is refused before it is loaded.
        assertSameValue(PreviewCapacity::RECORDS, (int) $pdo->query('SELECT COUNT(*) FROM cms_records')->fetchColumn(), 'the fixture sits at the record bound');
        assertSameValue(PreviewCapacity::DERIVATIVES, (int) $pdo->query('SELECT COUNT(*) FROM cms_media_derivatives')->fetchColumn(), 'the fixture sits at the derivative bound');
        $pdo->exec("CREATE TEMPORARY TABLE capacity_record AS SELECT * FROM cms_records WHERE type_id = 'discipline' ORDER BY id LIMIT 1");
        $pdo->exec('CREATE TEMPORARY TABLE capacity_revision AS SELECT v.* FROM cms_record_revisions v JOIN capacity_record r ON v.id = r.current_revision_id');
        $pdo->exec("UPDATE capacity_record SET id = REPEAT('f', 32), current_revision_id = REPEAT('e', 32), published_revision_id = REPEAT('e', 32)");
        $pdo->exec("UPDATE capacity_revision SET id = REPEAT('e', 32), record_id = REPEAT('f', 32), site_sequence = (SELECT MAX(site_sequence) + 1 FROM cms_record_revisions)");
        $pdo->exec('INSERT INTO cms_records SELECT * FROM capacity_record');
        $pdo->exec('INSERT INTO cms_record_revisions SELECT * FROM capacity_revision');
        $refused = CapacityRun::step('preview', $environment);
        assertSameValue(['refused', 'preflight.issue.capacity'], [$refused['status'], $refused['reason']], 'a record beyond the bound is refused before allocation');
    }
    CapacityRun::summary();
    fwrite(STDOUT, 'PASS ' . $shape . ' preview capacity: bounded preview build and publication of ' . $fixture->media . " media.\n");
} finally {
    if (getenv('CMS_TEST_CAPACITY_KEEP') !== '1') {
        RestoreTestFixture::remove($state);
    }
}
