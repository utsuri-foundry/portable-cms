<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Database\MigrationRunner;
use Utsuri\PortableCms\Conventional\Http\RequestBody;
use Utsuri\PortableCms\Conventional\Identity\AdministratorBootstrap;
use Utsuri\PortableCms\Conventional\Identity\SystemClock;
use Utsuri\PortableCms\Conventional\Identity\SystemRandomSource;
use Utsuri\PortableCms\Conventional\Media\FilesystemUploadStorage;
use Utsuri\PortableCms\Conventional\Media\MariaDbMediaJobRepository;
use Utsuri\PortableCms\Conventional\Media\MariaDbRasterWidthQueue;
use Utsuri\PortableCms\Conventional\Media\MariaDbUploadRepository;
use Utsuri\PortableCms\Conventional\Media\MediaUploadService;
use Utsuri\PortableCms\Conventional\RuntimeConfiguration;

require_once dirname(__DIR__, 2) . '/engine/src/cms/conventional/bootstrap.php';
require_once __DIR__ . '/assertions.php';
require_once __DIR__ . '/restore-fixture.php';
require_once __DIR__ . '/fastcgi-preview-fixture.php';

/** Runs another worker's claim once, right after the first statement it executes has read. */
final class ClaimWhileCounting extends PDOStatement
{
    private static bool $claimed = false;

    /** @param Closure(): void $claim */
    protected function __construct(private readonly Closure $claim) {}

    /** @param array<int|string, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        $result = parent::execute($params);
        if (!self::$claimed) {
            self::$claimed = true;
            ($this->claim)();
        }
        return $result;
    }
}

/**
 * Real PHP-FPM hosts wake media work: after the response where fastcgi_finish_request exists, before
 * answering where a shared host takes it away, never with cron_only or limits that could cut a job.
 * The page's wake answers what remains, and a page that asks again while any does sees a batch of
 * images and all their extra widths prepared without cron.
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
// Wide enough for every extra width: the 960 pixel image, then 480, 1600 and 2400 pixels.
$images = [];
foreach (['#6f806a', '#806a6f', '#6a6f80', '#80806a'] as $colour) {
    $image = new Imagick();
    $image->newImage(2600, 1600, new ImagickPixel($colour));
    $image->setImageFormat('png');
    $images[] = $image->getImageBlob();
    $image->clear();
}

$hosts = [
    // A FastCGI host: the wake answers, then prepares; the page asks again for what one wake left.
    'after-response' => ['post_response', [], 'mwafter_', 4],
    // A shared host without fastcgi_finish_request: each wake prepares four jobs before it answers.
    'in-request' => ['post_response', ['disable_functions' => 'fastcgi_finish_request'], 'mwinreq_', 4],
    // The same host with a short time limit it cannot raise: nothing starts that the limit could cut.
    'too-little-time' => ['post_response', ['disable_functions' => 'fastcgi_finish_request,set_time_limit', 'max_execution_time' => '30'], 'mwlimit_', 1],
    // cron_only: web requests never prepare media.
    'cron-only' => ['cron_only', [], 'mwcron_', 1],
];
foreach ($hosts as $name => [$strategy, $ini, $prefix, $uploadCount]) {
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
    $mediaIds = [];
    foreach (array_slice($images, 0, $uploadCount) as $index => $bytes) {
        $session = $uploads->createWebsite('Wake-' . $index . '.png', 'image/png', strlen($bytes), 'media-wake-' . $name . '-' . $index, $actor);
        $stream = RequestBody::fromString($bytes)->open();
        try {
            $uploads->uploadPart($session->id, 1, strlen($bytes), $stream, $actor);
        } finally {
            fclose($stream);
        }
        $mediaIds[] = $uploads->complete($session->id, $actor)['media']['id'];
    }
    $jobs = static fn(string $status): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_jobs WHERE status = '" . $status . "'")->fetchColumn();
    $ready = static fn(): bool => (int) $pdo->query("SELECT COUNT(*) FROM cms_media WHERE status = 'ready'")->fetchColumn() === count($mediaIds);
    $host = null;
    try {
        $host = new FastCgiPreviewFixture($root, $configPath, $ini);
        assertSameValue(200, $host->request('GET', '/login', id: 'login-form')['status'], $name . ' sign-in form');
        assertSameValue(303, $host->request('POST', '/login', ['_csrf' => $host->csrf(), 'login' => 'media-wake@portable.test', 'password' => 'portable-media-wake'], 'login')['status'], $name . ' sign-in');
        $rejected = $host->request('POST', '/api/jobs/wake', id: 'rejected', headers: ['HTTP_X_CSRF_TOKEN' => 'wrong']);
        assertSameValue([403, '{"error":"request_rejected"}'], [$rejected['status'], $rejected['body']], $name . ' refuses a wake without the session token');
        $host->wait(fn(): bool => $host->finished('rejected'), $name . ' rejected wake did not finish');
        assertSameValue(0, (int) $pdo->query('SELECT COALESCE(SUM(attempts), 0) FROM cms_jobs')->fetchColumn(), $name . ' rejected wake claims nothing');
        if ($name === 'after-response') {
            // Another web budget holds the lock: the page's wake answers what remains and starts nothing.
            $lock = fopen($root . '/media/media-wake.lock', 'c');
            assertTrueValue(is_resource($lock) && flock($lock, LOCK_EX | LOCK_NB), 'the test holds the web media lock');
            $held = $host->request('POST', '/api/jobs/wake', id: 'held', headers: ['HTTP_X_CSRF_TOKEN' => $host->csrf(), 'HTTP_ACCEPT' => 'application/json']);
            assertSameValue([202, '{"accepted":true,"prepared":0,"remaining":4}'], [$held['status'], $held['body']], 'a wake while the lock is held answers what remains');
            $host->wait(fn(): bool => $host->finished('held'), 'the held wake did not finish');
            assertSameValue([4, 0], [$jobs('queued'), (int) $pdo->query('SELECT COALESCE(SUM(attempts), 0) FROM cms_jobs')->fetchColumn()], 'a wake that cannot take the lock claims nothing');
            fclose($lock);
        }
        $started = hrtime(true);
        $wake = $host->request('POST', '/api/jobs/wake', id: 'wake', headers: ['HTTP_X_CSRF_TOKEN' => $host->csrf(), 'HTTP_ACCEPT' => 'application/json']);
        $expected = match ($name) {
            // Four jobs before the answer: the four images. Their twelve widths remain, three of them
            // still to be queued by the next claim.
            'in-request' => '{"accepted":true,"prepared":4,"remaining":12}',
            // The answer comes first: what the work after it starts on.
            'after-response' => '{"accepted":true,"prepared":0,"remaining":4}',
            default => '{"accepted":true}',
        };
        assertSameValue([202, $expected], [$wake['status'], $wake['body']], $name . ' accepts an editor wake and says what remains');
        if ($name === 'in-request') {
            // The response itself proves the work: the host could not answer first.
            assertTrueValue($ready(), 'the images are ready when the wake answers');
            assertSameValue([4, 9], [$jobs('completed'), $jobs('queued')], 'one wake prepares four jobs and leaves the widths it queued');
            // Another worker queues the last three widths while this answer is being counted: the
            // answer still counts all twelve, so the page keeps asking for them.
            $probe = $configuration->connect();
            $probe->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ClaimWhileCounting::class, [static function () use ($pdo, $clock): void {
                (new MariaDbRasterWidthQueue($pdo))->enqueue($clock->now());
            }]]);
            assertSameValue(['queued' => 12, 'running' => 0], (new MariaDbMediaJobRepository($probe, prepareWidths: true))->backlog($clock->now()), 'what remains is counted at one moment, whatever another claim queues meanwhile');
            assertSameValue(12, $jobs('queued'), 'the other claim queued the last widths during the count');
        }
        if ($name === 'in-request' || $name === 'after-response') {
            // The page asks again while work remains: at once after a wake that prepared, otherwise after a
            // pause. After the response, a wake while another budget runs leaves the work to it, also between
            // two of its jobs, when none is leased; the jobs being prepared are counted all through the pauses.
            // A slow machine may take a minute of pauses.
            $busiest = 0;
            $answers = [json_decode($wake['body'], true, flags: JSON_THROW_ON_ERROR)];
            while (end($answers)['remaining'] > 0 && count($answers) < 120) {
                $pause = end($answers)['prepared'] === 0 ? 20 : 0;
                do {
                    $busiest = max($busiest, $jobs('running'));
                    if ($pause > 0) {
                        usleep(25_000);
                    }
                } while ($pause-- > 0);
                $again = $host->request('POST', '/api/jobs/wake', id: 'drain-' . count($answers), headers: ['HTTP_X_CSRF_TOKEN' => $host->csrf(), 'HTTP_ACCEPT' => 'application/json']);
                assertSameValue(202, $again['status'], $name . ' accepts each wake of the page');
                $answers[] = json_decode($again['body'], true, flags: JSON_THROW_ON_ERROR);
            }
            $seconds = (hrtime(true) - $started) / 1_000_000_000;
            $host->wait(fn(): bool => $host->finished('wake'), $name . ' wake did not finish');
            assertSameValue(0, end($answers)['remaining'], $name . ' page stops asking when nothing remains');
            assertSameValue([16, 0, 0], [$jobs('completed'), $jobs('queued'), $jobs('running')], $name . ' prepares four images and their twelve widths without cron');
            if ($name === 'in-request') {
                assertSameValue([4, 4, 4, 4], array_column($answers, 'prepared'), 'each wake prepares its four jobs until nothing remains');
            } else {
                assertTrueValue(count($answers) > 2, 'one response\'s work leaves widths, and the page asks again for them');
                assertTrueValue($busiest <= 1, 'one worker at a time prepares them');
            }
            fwrite(STDOUT, sprintf("PASS %s: %d wakes prepared 16 jobs in %.1f s without cron.\n", $name, count($answers), $seconds));
        }
        if ($name === 'too-little-time' || $name === 'cron-only') {
            $host->wait(fn(): bool => $host->finished('wake'), $name . ' wake did not finish');
            assertSameValue([false, 1, 0], [$ready(), $jobs('queued'), (int) $pdo->query('SELECT COALESCE(SUM(attempts), 0) FROM cms_jobs')->fetchColumn()], $name . ' leaves the upload queued without claiming it');
            $cron = proc_open([PHP_BINARY, $repositoryRoot . '/tools/conventional-media-worker.php', '--config=' . $configPath, '--max-jobs=10', '--max-seconds=30', '--worker-id=cron-media-wake'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/cron.log', 'w'], 2 => ['file', $root . '/cron.stderr', 'w']], $pipes);
            assertTrueValue(is_resource($cron), 'ordinary cron worker starts');
            assertSameValue(0, proc_close($cron), 'ordinary cron prepares the queued upload');
        }
        assertTrueValue($ready(), $name . ' images are ready');
        assertSameValue(0, (int) $pdo->query("SELECT COUNT(*) FROM cms_jobs WHERE attempts > 1 OR status <> 'completed'")->fetchColumn(), $name . ' every job completed in one attempt');
        fwrite(STDOUT, 'PASS real FastCGI media wake ' . $name . ": bounded preparation in the request kind the host allows, what remains answered, refusal without the session token, cron recovery.\n");
    } finally {
        $host?->stop();
        RestoreTestFixture::remove($root);
    }
}
