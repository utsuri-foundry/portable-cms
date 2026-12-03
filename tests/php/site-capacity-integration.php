<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Content\ProfilePackage;
use Utsuri\PortableCms\Conventional\Database\MigrationRunner;
use Utsuri\PortableCms\Conventional\Export\ExportCapacity;
use Utsuri\PortableCms\Conventional\Export\MariaDbExportRepository;
use Utsuri\PortableCms\Conventional\Export\MariaDbExportRows;
use Utsuri\PortableCms\Conventional\Identity\AdministratorBootstrap;
use Utsuri\PortableCms\Conventional\Identity\SystemClock;
use Utsuri\PortableCms\Conventional\Identity\SystemRandomSource;
use Utsuri\PortableCms\Conventional\Restore\FilesystemRestoreStore;
use Utsuri\PortableCms\Conventional\Restore\MariaDbRestoreWriter;
use Utsuri\PortableCms\Conventional\Restore\RestorePlan;

require_once dirname(__DIR__, 2) . '/engine/src/cms/conventional/bootstrap.php';
require_once __DIR__ . '/assertions.php';
require_once __DIR__ . '/restore-fixture.php';
require_once __DIR__ . '/site-capacity-fixture.php';

/**
 * Export, restore and content import of a whole installation at the chunked package limits
 * (or, with CMS_TEST_CAPACITY_SHAPE=site, a site with about 6,000 images of typical sizes).
 * Each operator invocation runs in its own PHP process with 256 MiB and a 120-second budget,
 * as the CLI tools do, and is resumed until the operation completes.
 */
final class CapacityRun
{
    /** @var array<string, array{invocations: int, milliseconds: float, slowest: float, peakPhp: int, peakResident: int}> */
    public static array $totals = [];

    /** @param array<string, string> $environment
     * @return array<string, mixed>
     */
    public static function step(string $phase, array $environment): array
    {
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', __DIR__ . '/site-capacity-step.php', $phase], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment + getenv());
        if (!is_resource($process)) {
            throw new RuntimeException('Capacity step did not start');
        }
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $report = json_decode(trim($output), true);
        if ($exit !== 0 || !is_array($report)) {
            throw new RuntimeException('Capacity step ' . $phase . ' failed: ' . substr($output . $errors, 0, 4000));
        }
        $total = self::$totals[$phase] ?? ['invocations' => 0, 'milliseconds' => 0.0, 'slowest' => 0.0, 'peakPhp' => 0, 'peakResident' => 0];
        self::$totals[$phase] = ['invocations' => $total['invocations'] + 1, 'milliseconds' => $total['milliseconds'] + $report['milliseconds'],
            'slowest' => max($total['slowest'], $report['milliseconds']), 'peakPhp' => max($total['peakPhp'], $report['peakPhpBytes']), 'peakResident' => max($total['peakResident'], $report['peakResidentBytes'])];
        if (getenv('CMS_TEST_CAPACITY_VERBOSE') === '1') {
            self::report($phase . '_invocation', $report);
        }
        assertTrueValue($report['peakPhpBytes'] <= 256 * 1024 * 1024, 'the 256 MiB PHP budget bounds one invocation of ' . $phase);
        // Capture and a restore commit are single bounded transactions that may finish past the budget.
        $transaction = ($phase === 'export' && (CapacityRun::$totals[$phase]['invocations'] ?? 0) === 1) || ($phase === 'restore' && $report['status'] === 'restored');
        assertTrueValue($report['milliseconds'] < ($transaction ? 600_000 : 135_000), 'one invocation of ' . $phase . ' stays within its budget');
        return $report;
    }

    /** @param array<string, string> $environment
     * @return array<string, mixed>
     */
    public static function until(string $phase, array $environment, string $incomplete, int $maximum): array
    {
        for ($attempt = 0; $attempt < $maximum; $attempt++) {
            $report = self::step($phase, $environment);
            if (!in_array($report['status'], [$incomplete, 'incomplete'], true)) {
                return $report;
            }
        }
        throw new RuntimeException($phase . ' did not finish in ' . $maximum . ' invocations');
    }

    /** @param array<string, mixed> $facts */
    public static function report(string $name, array $facts): void
    {
        fwrite(STDOUT, json_encode(['measurement' => $name] + $facts, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    public static function summary(): void
    {
        foreach (self::$totals as $phase => $total) {
            self::report($phase, ['invocations' => $total['invocations'], 'seconds' => round($total['milliseconds'] / 1000, 2), 'slowestSeconds' => round($total['slowest'] / 1000, 2),
                'peakPhpMiB' => round($total['peakPhp'] / 1_048_576, 1), 'peakResidentMiB' => round($total['peakResident'] / 1_048_576, 1)]);
        }
    }
}

/** @param list<string> $migrations
 * @return array{PDO, string}
 */
function capacityDatabase(string $name, array $migrations): array
{
    $dsn = getenv($name);
    if (!is_string($dsn) || $dsn === '') {
        throw new RuntimeException('Isolated capacity database required');
    }
    $pdo = new PDO($dsn, 'portable', 'integration-secret', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    (new MigrationRunner($pdo))->apply($migrations);
    $actor = (new AdministratorBootstrap($pdo, new SystemClock(), new SystemRandomSource()))->create(strtolower($name) . '@example.test', 'Capacity acceptance', 'isolated capacity acceptance password');
    return [$pdo, $actor];
}

/** @param iterable<array<string, mixed>> $rows */
function capacityDigest(iterable $rows): string
{
    $hash = hash_init('sha256');
    foreach ($rows as $row) {
        hash_update($hash, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }
    return hash_final($hash);
}

$root = dirname(__DIR__, 2);
$migrations = glob($root . '/engine/migrations/*.sql') ?: throw new RuntimeException('Migrations missing');
sort($migrations, SORT_STRING);
$shape = getenv('CMS_TEST_CAPACITY_SHAPE') ?: 'limit';
[$source, $sourceActor] = capacityDatabase('CMS_TEST_CAPACITY_SOURCE_DSN', $migrations);
[$destination, $destinationActor] = capacityDatabase('CMS_TEST_CAPACITY_DESTINATION_DSN', $migrations);
[$importDatabase, $importActor] = capacityDatabase('CMS_TEST_CAPACITY_IMPORT_DSN', $migrations);
$profile = ProfilePackage::load($root . '/profiles/reference-studio');
$clock = new SystemClock();
$random = new SystemRandomSource();
$state = (getenv('CMS_TEST_CAPACITY_STATE') ?: sys_get_temp_dir()) . '/portable-capacity-' . bin2hex(random_bytes(8));
mkdir($state, 0700);
foreach (['source', 'package', 'destination', 'import'] as $name) {
    mkdir($state . '/' . $name, 0700);
}
$state = realpath($state) ?: throw new RuntimeException('State directory unavailable');
$environment = ['CMS_TEST_CAPACITY_STATE_ROOT' => $state, 'CMS_TEST_CAPACITY_SOURCE_ACTOR' => $sourceActor, 'CMS_TEST_CAPACITY_DESTINATION_ACTOR' => $destinationActor, 'CMS_TEST_CAPACITY_IMPORT_ACTOR' => $importActor];

try {
    $fixture = match ($shape) {
        'site' => SiteCapacityFixture::site($profile),
        'smoke' => new SiteCapacityFixture($profile, 40, 60, 200, 5, 2, false, true),
        'import' => SiteCapacityFixture::importBound($profile),
        default => SiteCapacityFixture::limits($profile),
    };
    if ($shape === 'limit') {
        foreach (ExportCapacity::COLLECTIONS as $kind) {
            assertSameValue(ExportCapacity::limit($kind), $fixture->count($kind), 'the fixture sits exactly at the chunked ' . $kind . ' limit');
        }
    }
    $start = hrtime(true);
    $written = $fixture->writeFiles($state . '/source');
    CapacityRun::report('fixture_files', $written + ['seconds' => round((hrtime(true) - $start) / 1e9, 2)]);
    $start = hrtime(true);
    $plan = new RestorePlan($fixture, str_repeat('d', 64), $profile, $clock, $random);
    $source->beginTransaction();
    (new MariaDbRestoreWriter($source))->write($plan, $sourceActor, $clock->now());
    $source->prepare('UPDATE cms_site_sequence SET current_sequence = :sequence WHERE singleton_id = 1')->execute(['sequence' => $fixture->count('revisions')]);
    $source->commit();
    unset($plan);
    $capacity = (new MariaDbExportRepository($source))->capacity();
    CapacityRun::report('fixture_database', ['counts' => $capacity->counts, 'derivatives' => $capacity->derivativeCount, 'retainedBodyBytes' => $capacity->revisionBytes, 'currentBodyBytes' => $capacity->currentBytes, 'seconds' => round((hrtime(true) - $start) / 1e9, 2)]);

    // Export: capture once, then resume byte packaging until the completion manifest exists.
    $packaged = CapacityRun::until('export', $environment, 'packaging', 2_000);
    assertSameValue('packaged', $packaged['status'], 'the package completes');
    $chunkBytes = 0;
    foreach (new FilesystemIterator($state . '/package/chunks') as $chunk) {
        $chunkBytes += $chunk->getSize();
    }
    $blobBytes = $blobs = 0;
    foreach (new FilesystemIterator($state . '/package/blobs') as $blob) {
        $blobBytes += $blob->getSize();
        $blobs++;
    }
    CapacityRun::report('package', ['records' => $packaged['records'], 'revisions' => $packaged['revisions'], 'media' => $packaged['media'], 'files' => $packaged['files'],
        'chunkBytes' => $chunkBytes, 'manifestBytes' => filesize($state . '/package/export.json'), 'blobs' => $blobs, 'blobBytes' => $blobBytes]);
    assertSameValue($written['files'], $blobs, 'every original and derivative is packaged once');

    // Isolated restore into an empty installation: one dry run, then resumed bounded apply.
    assertSameValue('compatible', CapacityRun::step('restore-dry-run', $environment)['status'], 'the complete package is compatible');
    assertSameValue('restored', CapacityRun::until('restore', $environment, 'preparing', 2_000)['status'], 'restore completes');
    assertSameValue('already_restored', CapacityRun::step('restore', $environment)['status'], 'a replay is idempotent and bounded');
    $input = (new FilesystemRestoreStore($state . '/package', $clock, 600))->load($root . '/schemas/portable-cms-export-v1.schema.json');
    foreach (ExportCapacity::COLLECTIONS as $kind) {
        assertSameValue(capacityDigest($input->export->rows($kind)), capacityDigest((new MariaDbExportRows($destination))->rows($kind, ExportCapacity::limit($kind))), 'every normalized ' . $kind . ' row survives restore');
    }
    unset($input);

    if ($shape === 'limit') {
        // Current content at every count limit exceeds what one 256 MiB plan holds: refused before allocation.
        $refused = CapacityRun::step('import-dry-run', $environment);
        assertSameValue('rejected', $refused['status'], 'an import beyond the plan memory is refused');
        assertTrueValue(in_array($refused['reason'], ['insufficient_current_content_memory', 'current_content_byte_limit'], true), 'the refusal names the current-content bound');
        assertSameValue(0, (int) $importDatabase->query('SELECT COUNT(*) FROM cms_records')->fetchColumn(), 'nothing is imported');
        CapacityRun::summary();
        fwrite(STDOUT, "PASS limit capacity: bounded export and restore at every chunked count limit; import refuses beyond its plan bound.\n");
        return;
    }

    // Content import of current content into an occupied installation: review, confirm, resume.
    $imported = ['status' => 'planned'];
    for ($cycle = 0; $cycle < 200 && $imported['status'] !== 'applied'; $cycle++) {
        $reviewed = CapacityRun::until('import-dry-run', $environment, 'never', 20);
        if ($cycle === 0) {
            CapacityRun::report('import_plan', ['actions' => $reviewed['actions'], 'reportBytes' => $reviewed['reportBytes']]);
        }
        $imported = CapacityRun::step('import', $environment + ['CMS_TEST_CAPACITY_PLAN' => $reviewed['planSha256']]);
    }
    assertSameValue('applied', $imported['status'], 'content import completes');
    assertSameValue($fixture->projects + $fixture->terms, (int) $importDatabase->query('SELECT COUNT(*) FROM cms_records')->fetchColumn(), 'every current record is imported');
    assertSameValue($fixture->media, (int) $importDatabase->query('SELECT COUNT(*) FROM cms_media')->fetchColumn(), 'every original is transferred');
    assertSameValue($fixture->media, (int) $importDatabase->query("SELECT COUNT(*) FROM cms_jobs WHERE job_type = 'media_derivatives' AND status = 'queued'")->fetchColumn(), 'each original queues one ordinary preparation job');
    CapacityRun::summary();
    fwrite(STDOUT, 'PASS ' . $shape . ' capacity: bounded export, restore and content import of ' . $fixture->media . " media.\n");
} finally {
    if (getenv('CMS_TEST_CAPACITY_KEEP') !== '1') {
        RestoreTestFixture::remove($state);
    }
}
