<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Database\MigrationRunner;
use Utsuri\PortableCms\Conventional\Http\RequestBody;
use Utsuri\PortableCms\Conventional\Identity\AdministratorBootstrap;
use Utsuri\PortableCms\Conventional\Identity\SystemClock;
use Utsuri\PortableCms\Conventional\Identity\SystemRandomSource;
use Utsuri\PortableCms\Conventional\Media\FilesystemUploadStorage;
use Utsuri\PortableCms\Conventional\Media\MariaDbUploadRepository;
use Utsuri\PortableCms\Conventional\Media\MediaUploadService;
use Utsuri\PortableCms\Conventional\RuntimeConfiguration;

require_once dirname(__DIR__, 2) . '/engine/src/cms/conventional/bootstrap.php';
require_once __DIR__ . '/assertions.php';
require_once __DIR__ . '/restore-fixture.php';
require_once __DIR__ . '/fastcgi-preview-fixture.php';

/**
 * Real PHP-FPM hosts wake media work: after the response where fastcgi_finish_request exists, before
 * answering where a shared host takes it away, never with cron_only or limits that could cut a job.
 */
$dsn = getenv('CMS_TEST_EDITOR_EXACT_DSN');
if (!is_string($dsn) || $dsn === '') {
    throw new RuntimeException('An isolated media wake database is required');
}
$repositoryRoot = dirname(__DIR__, 2);
$migrations = glob($repositoryRoot . '/engine/migrations/*.sql');
sort($migrations, SORT_STRING);
$clock = new SystemClock();
$random = new SystemRandomSource();
$image = new Imagick();
$image->newImage(2000, 1200, new ImagickPixel('#6f806a'));
$image->setImageFormat('png');
$bytes = $image->getImageBlob();
$image->clear();

$hosts = [
    // A FastCGI host: the wake answers, then prepares the image and every extra width it needs.
    'after-response' => ['post_response', [], 'mwafter_'],
    // A shared host without fastcgi_finish_request: the wake prepares before it answers.
    'in-request' => ['post_response', ['disable_functions' => 'fastcgi_finish_request'], 'mwinreq_'],
    // The same host with a short time limit it cannot raise: nothing starts that the limit could cut.
    'too-little-time' => ['post_response', ['disable_functions' => 'fastcgi_finish_request,set_time_limit', 'max_execution_time' => '30'], 'mwlimit_'],
    // cron_only: web requests never prepare media.
    'cron-only' => ['cron_only', [], 'mwcron_'],
];
foreach ($hosts as $name => [$strategy, $ini, $prefix]) {
    $root = sys_get_temp_dir() . '/media-wake-' . bin2hex($random->bytes(6));
    mkdir($root, 0700);
    mkdir($root . '/public', 0700);
    mkdir($root . '/media', 0700);
    $configPath = $root . '/cms.json';
    file_put_contents($configPath, json_encode([
        'origin' => 'http://localhost:4180',
        'database' => ['dsn' => $dsn, 'username' => 'portable', 'password' => 'integration-secret', 'tablePrefix' => $prefix],
        'storage' => ['mediaRoot' => $root . '/media'],
        'throttleSecretBase64' => base64_encode(str_repeat('s', 32)),
        'errorLog' => $root . '/events.log', 'mediaWakeStrategy' => $strategy,
        'development' => ['allowInsecureLoopback' => true],
    ], JSON_THROW_ON_ERROR));
    chmod($configPath, 0600);
    $configuration = RuntimeConfiguration::load($configPath);
    $pdo = $configuration->connect();
    (new MigrationRunner($pdo))->apply($migrations);
    $actor = (new AdministratorBootstrap($pdo, $clock, $random))->create('media-wake@portable.test', 'Media wake owner', 'portable-media-wake');
    $uploads = new MediaUploadService(new MariaDbUploadRepository($pdo), new FilesystemUploadStorage($root . '/media'), $clock, $random);
    $session = $uploads->createWebsite('Wake.png', 'image/png', strlen($bytes), 'media-wake-' . $name, $actor);
    $stream = RequestBody::fromString($bytes)->open();
    try {
        $uploads->uploadPart($session->id, 1, strlen($bytes), $stream, $actor);
    } finally {
        fclose($stream);
    }
    $mediaId = $uploads->complete($session->id, $actor)['media']['id'];
    $jobs = static fn(string $status): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_jobs WHERE status = '" . $status . "'")->fetchColumn();
    $ready = static fn(): bool => $pdo->query("SELECT status FROM cms_media WHERE id = '" . $mediaId . "'")->fetchColumn() === 'ready';
    $host = null;
    try {
        $host = new FastCgiPreviewFixture($root, $configPath, $ini);
        assertSameValue(200, $host->request('GET', '/login', id: 'login-form')['status'], $name . ' sign-in form');
        assertSameValue(303, $host->request('POST', '/login', ['_csrf' => $host->csrf(), 'login' => 'media-wake@portable.test', 'password' => 'portable-media-wake'], 'login')['status'], $name . ' sign-in');
        $rejected = $host->request('POST', '/api/jobs/wake', id: 'rejected', headers: ['HTTP_X_CSRF_TOKEN' => 'wrong']);
        assertSameValue([403, '{"error":"request_rejected"}'], [$rejected['status'], $rejected['body']], $name . ' refuses a wake without the session token');
        $host->wait(fn(): bool => $host->finished('rejected'), $name . ' rejected wake did not finish');
        assertSameValue(0, (int) $pdo->query('SELECT COALESCE(SUM(attempts), 0) FROM cms_jobs')->fetchColumn(), $name . ' rejected wake claims nothing');
        $wake = $host->request('POST', '/api/jobs/wake', id: 'wake', headers: ['HTTP_X_CSRF_TOKEN' => $host->csrf(), 'HTTP_ACCEPT' => 'application/json']);
        assertSameValue([202, '{"accepted":true}'], [$wake['status'], $wake['body']], $name . ' accepts an editor wake');
        if ($name === 'in-request') {
            // The response itself proves the work: the host could not answer first.
            assertTrueValue($ready(), 'the image is ready when the wake answers');
            assertSameValue([3, 0], [$jobs('completed'), $jobs('queued')], 'one wake prepares the image and its 480 and 1600 pixel widths');
        }
        $host->wait(fn(): bool => $host->finished('wake'), $name . ' wake did not finish');
        if ($name === 'after-response') {
            $host->wait(fn(): bool => $jobs('completed') === 3, 'the post-response wake did not prepare the image and its widths');
            assertSameValue(0, $jobs('queued'), 'no extra width is left for cron');
        }
        if ($name === 'too-little-time' || $name === 'cron-only') {
            assertSameValue([false, 1, 0], [$ready(), $jobs('queued'), (int) $pdo->query('SELECT COALESCE(SUM(attempts), 0) FROM cms_jobs')->fetchColumn()], $name . ' leaves the upload queued without claiming it');
            $cron = proc_open([PHP_BINARY, $repositoryRoot . '/tools/conventional-media-worker.php', '--config=' . $configPath, '--max-jobs=10', '--max-seconds=30', '--worker-id=cron-media-wake'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/cron.log', 'w'], 2 => ['file', $root . '/cron.stderr', 'w']], $pipes);
            assertTrueValue(is_resource($cron), 'ordinary cron worker starts');
            assertSameValue(0, proc_close($cron), 'ordinary cron prepares the queued upload');
        }
        assertTrueValue($ready(), $name . ' image is ready');
        assertSameValue(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_jobs WHERE attempts > 1 OR status <> 'completed'")->fetchColumn(), $name . ' every job completed in one attempt');
        fwrite(STDOUT, 'PASS real FastCGI media wake ' . $name . ": bounded preparation in the request kind the host allows, refusal without the session token, cron recovery.\n");
    } finally {
        $host?->stop();
        RestoreTestFixture::remove($root);
    }
}
