<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Content\ProfilePackage;
use Utsuri\PortableCms\Conventional\Database\MigrationRunner;
use Utsuri\PortableCms\Conventional\Identity\AdministratorBootstrap;
use Utsuri\PortableCms\Conventional\Identity\SystemClock;
use Utsuri\PortableCms\Conventional\Identity\SystemRandomSource;
use Utsuri\PortableCms\Conventional\Restore\MariaDbRestoreWriter;
use Utsuri\PortableCms\Conventional\Restore\RestorePlan;
use Utsuri\PortableCms\Conventional\Upgrade\DatabaseBackup;
use Utsuri\PortableCms\Conventional\Upgrade\MediaBackup;
use Utsuri\PortableCms\Conventional\Upgrade\UpgradeFiles;

require_once dirname(__DIR__, 2) . '/engine/src/cms/conventional/bootstrap.php';
require_once __DIR__ . '/assertions.php';
require_once __DIR__ . '/restore-fixture.php';
require_once __DIR__ . '/site-capacity-fixture.php';

/**
 * Backup, in-place apply, rollback, a refused apply and recovery of a whole installation with a
 * large media library: the site with about 6,000 images (CMS_TEST_UPGRADE_CAPACITY_SHAPE=site,
 * the default) or the 0.16.0 export tier at its count limits (limit). Each operator invocation
 * runs in its own PHP process with 256 MiB and the packaged command's 120-second budget, and is
 * repeated while it reports resumable work, as an operator repeats the identical command.
 */
final class UpgradeCapacityRun
{
    /** @var array<string, array{invocations: int, milliseconds: float, slowest: float, peakPhp: int, peakResident: int}> */
    public static array $totals = [];

    /**
     * @param array<string, string> $environment
     * @return array<string, mixed>
     */
    public static function step(string $phase, string $label, array $environment): array
    {
        $process = proc_open([PHP_BINARY, '-d', 'memory_limit=256M', __DIR__ . '/upgrade-capacity-step.php', $phase], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment + getenv());
        if (!is_resource($process)) {
            throw new RuntimeException('Upgrade capacity step did not start');
        }
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $report = json_decode(trim($output), true);
        if ($exit !== 0 || !is_array($report)) {
            return ['status' => 'exited', 'exit' => $exit, 'output' => substr($output . $errors, 0, 4000)];
        }
        $total = self::$totals[$label] ?? ['invocations' => 0, 'milliseconds' => 0.0, 'slowest' => 0.0, 'peakPhp' => 0, 'peakResident' => 0];
        self::$totals[$label] = ['invocations' => $total['invocations'] + 1, 'milliseconds' => $total['milliseconds'] + $report['milliseconds'],
            'slowest' => max($total['slowest'], $report['milliseconds']), 'peakPhp' => max($total['peakPhp'], $report['peakPhpBytes']), 'peakResident' => max($total['peakResident'], $report['peakResidentBytes'])];
        if (getenv('CMS_TEST_CAPACITY_VERBOSE') === '1') {
            self::report($label . '_invocation', $report);
        }
        assertTrueValue($report['peakPhpBytes'] <= 256 * 1024 * 1024, 'the 256 MiB PHP budget bounds one invocation of ' . $label);
        // Apply is one operation; every resumable step stops at a checkpoint within its budget.
        assertTrueValue($report['milliseconds'] < (str_starts_with($label, 'apply') ? 600_000 : 135_000), 'one invocation of ' . $label . ' stays within its budget');
        return $report;
    }

    /**
     * @param array<string, string> $environment
     * @return array<string, mixed>
     */
    public static function until(string $phase, string $label, array $environment, int $maximum = 200): array
    {
        for ($attempt = 0; $attempt < $maximum; $attempt++) {
            $report = self::step($phase, $label, $environment);
            if (($report['incomplete'] ?? false) !== true) {
                return $report;
            }
        }
        throw new RuntimeException($label . ' did not finish in ' . $maximum . ' invocations');
    }

    /** @param array<string, mixed> $facts */
    public static function report(string $name, array $facts): void
    {
        fwrite(STDOUT, json_encode(['measurement' => $name] + $facts, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    public static function summary(): void
    {
        foreach (self::$totals as $label => $total) {
            self::report($label, ['invocations' => $total['invocations'], 'seconds' => round($total['milliseconds'] / 1000, 2), 'slowestSeconds' => round($total['slowest'] / 1000, 2),
                'peakPhpMiB' => round($total['peakPhp'] / 1_048_576, 1), 'peakResidentMiB' => round($total['peakResident'] / 1_048_576, 1)]);
        }
    }
}

/** @return array{files: int, bytes: int} */
function upgradeCapacityDisk(string $root): array
{
    $files = $bytes = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $files++;
        $bytes += $file->getSize();
    }
    return ['files' => $files, 'bytes' => $bytes];
}

/** A copy of the reviewed bundle with one more engine migration and a matching manifest. */
function upgradeCapacityBundle(string $bundle, string $destination, string $migration): string
{
    UpgradeFiles::copy($bundle, $destination, UpgradeFiles::inventory($bundle));
    file_put_contents($destination . '/private/runtime/engine/migrations/9998-upgrade-capacity-proof.sql', $migration);
    $manifest = UpgradeFiles::json($destination . '/manifest.json');
    $files = UpgradeFiles::inventory($destination);
    unset($files['manifest.json']);
    $manifest['files'] = $files;
    UpgradeFiles::writeJson($destination . '/manifest.json', $manifest);
    return $destination;
}

$repository = dirname(__DIR__, 2);
$dsn = getenv('CMS_TEST_UPGRADE_CAPACITY_DSN');
if (!is_string($dsn) || $dsn === '') {
    throw new RuntimeException('Isolated upgrade capacity database required');
}
$shape = getenv('CMS_TEST_UPGRADE_CAPACITY_SHAPE') ?: 'site';
$pdo = new PDO($dsn, 'portable', 'integration-secret', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$migrations = glob($repository . '/engine/migrations/*.sql') ?: throw new RuntimeException('Migrations missing');
sort($migrations, SORT_STRING);
(new MigrationRunner($pdo))->apply($migrations);
$clock = new SystemClock();
$random = new SystemRandomSource();
$actor = (new AdministratorBootstrap($pdo, $clock, $random))->create('upgrade-capacity@example.test', 'Upgrade capacity', 'isolated upgrade capacity password');
$profile = ProfilePackage::load($repository . '/profiles/reference-studio');
$state = (getenv('CMS_TEST_CAPACITY_STATE') ?: sys_get_temp_dir()) . '/portable-upgrade-capacity-' . bin2hex(random_bytes(8));
mkdir($state, 0700);
$state = realpath($state) ?: throw new RuntimeException('State directory unavailable');
$root = $state . '/install';

try {
    $build = proc_open([PHP_BINARY, $repository . '/tools/build-conventional-cms-bundle.php', '--output=' . $state . '/bundle', '--private-root=' . $root . '/private', '--profile-root=' . $repository . '/profiles/reference-studio'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
    $buildErrors = is_resource($build) ? (string) stream_get_contents($pipes[2]) : '';
    assertSameValue(0, is_resource($build) ? proc_close($build) : 1, 'the reviewed bundle builds: ' . $buildErrors);
    mkdir($root . '/private', 0700, true);
    UpgradeFiles::copy($state . '/bundle/private/runtime', $root . '/private/runtime', UpgradeFiles::inventory($state . '/bundle/private/runtime'));
    UpgradeFiles::copy($state . '/bundle/private/profile', $root . '/private/profile', UpgradeFiles::inventory($state . '/bundle/private/profile'));
    UpgradeFiles::copy($state . '/bundle/public', $root . '/cms', UpgradeFiles::inventory($state . '/bundle/public'));
    mkdir($root . '/private/media', 0700);
    mkdir($root . '/public', 0700);
    UpgradeFiles::writeJson($root . '/private/cms.json', ['origin' => 'https://cms.example.test',
        'database' => ['dsn' => $dsn, 'username' => 'portable', 'password' => 'integration-secret', 'upgradeMode' => 'in_place'],
        'storage' => ['mediaRoot' => $root . '/private/media'], 'throttleSecretBase64' => base64_encode(str_repeat('u', 32)), 'mediaWakeStrategy' => 'cron_only',
        'profileRoot' => $root . '/private/profile', 'publicUrlContext' => ['formatVersion' => 1, 'baseUrl' => 'https://studio.example'], 'publicationRoot' => $root . '/public',
        'errorLog' => $root . '/private/errors.log']);
    $proof = "-- cms:statement\nCREATE TABLE cms_upgrade_capacity_proof (id INT PRIMARY KEY) ENGINE=InnoDB;\n";
    $bundles = [
        'upgrade' => upgradeCapacityBundle($state . '/bundle', $state . '/incoming-upgrade', $proof),
        'refused' => upgradeCapacityBundle($state . '/bundle', $state . '/incoming-refused', $proof . "-- cms:statement\nSIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'capacity fixture failure';\n"),
        'interrupted' => upgradeCapacityBundle($state . '/bundle', $state . '/incoming-interrupted', str_replace('(id INT', '(id BIGINT', $proof)),
    ];

    $fixture = match ($shape) {
        'limit' => SiteCapacityFixture::limits($profile),
        'smoke' => new SiteCapacityFixture($profile, 40, 60, 200, 5, 2, false, true),
        default => SiteCapacityFixture::site($profile),
    };
    $start = hrtime(true);
    $written = $fixture->writeFiles($root . '/private/media');
    // Files that are not written once, such as an unfinished upload's parts, are copied into the backup.
    mkdir($root . '/private/media/uploads/' . str_repeat('5', 32), 0700, true);
    file_put_contents($root . '/private/media/uploads/' . str_repeat('5', 32) . '/part-000001', random_bytes(65_536));
    UpgradeCapacityRun::report('fixture_files', $written + ['seconds' => round((hrtime(true) - $start) / 1e9, 2)]);
    $start = hrtime(true);
    $plan = new RestorePlan($fixture, str_repeat('d', 64), $profile, $clock, $random);
    $pdo->beginTransaction();
    (new MariaDbRestoreWriter($pdo))->write($plan, $actor, $clock->now());
    $pdo->prepare('UPDATE cms_site_sequence SET current_sequence = :sequence WHERE singleton_id = 1')->execute(['sequence' => $fixture->count('revisions')]);
    $pdo->commit();
    unset($plan);
    $tables = [];
    foreach ($pdo->query('SELECT TABLE_NAME, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_ROWS > 1000 ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_KEY_PAIR) as $table => $rows) {
        $tables[$table] = (int) $rows;
    }
    UpgradeCapacityRun::report('fixture_database', ['revisions' => $fixture->count('revisions'), 'relationships' => $fixture->count('relationships'), 'media' => $fixture->count('media'),
        'approximateRows' => $tables, 'seconds' => round((hrtime(true) - $start) / 1e9, 2)]);

    $environment = static fn(string $bundle): array => ['CMS_TEST_UPGRADE_CAPACITY_ROOT' => $root, 'CMS_TEST_UPGRADE_CAPACITY_BUNDLE' => $bundles[$bundle]];
    $serving = static fn(): string => (new DatabaseBackup($pdo))->fingerprint();
    $closed = static fn(): bool => is_file($root . '/private/upgrade/maintenance.json');

    // Backup: repeated while it reports backing_up, as the operator repeats the identical command.
    $backup = UpgradeCapacityRun::until('backup', 'backup', $environment('upgrade'));
    assertSameValue('backup_verified', $backup['status'], 'the backup completes and verifies: ' . json_encode($backup));
    $document = UpgradeFiles::json($root . '/backup/backup.json');
    $saved = UpgradeFiles::json($root . '/backup/database/database.json')['fingerprint'];
    assertSameValue($saved, $serving(), 'the backup holds the exact serving table set');
    assertSameValue([$written['files'] + 1, 1], [$document['media']['files'], $document['media']['copiedFiles']], 'every media file is inventoried and only the unfinished upload is copied');
    $disk = upgradeCapacityDisk($root . '/backup');
    UpgradeCapacityRun::report('backup_disk', ['files' => $disk['files'], 'bytes' => $disk['bytes'], 'databaseBytes' => upgradeCapacityDisk($root . '/backup/database')['bytes'],
        'mediaInventoryBytes' => filesize($root . '/backup/' . MediaBackup::INVENTORY), 'referencedMediaBytes' => $document['media']['referencedBytes'], 'copiedMediaBytes' => $document['media']['copiedBytes']]);
    assertTrueValue($disk['bytes'] < $document['media']['referencedBytes'] / 4 || $shape !== 'site', 'the backup does not hold a second copy of the library');

    assertSameValue(false, UpgradeCapacityRun::step('dry-run', 'dry_run', $environment('upgrade'))['noOp'] ?? null, 'the incoming release changes the database');

    // A successful in-place upgrade, then rollback restoring the verified backup into the serving tables.
    $applied = UpgradeCapacityRun::step('apply', 'apply_in_place', $environment('upgrade'));
    assertSameValue(['upgraded', 'in_place'], [$applied['status'], $applied['databaseMode'] ?? null], 'the in-place upgrade activates: ' . json_encode($applied));
    assertTrueValue(!$closed(), 'the CMS reopens after the upgrade');
    $rolledBack = UpgradeCapacityRun::until('rollback', 'rollback_in_place', $environment('upgrade'));
    assertSameValue(['rolled_back', true], [$rolledBack['status'], $rolledBack['databaseRestored'] ?? null], 'rollback restores the backup: ' . json_encode($rolledBack));
    assertSameValue($saved, $serving(), 'rollback serves the exact previous table set');
    assertTrueValue(MediaBackup::unchanged($root . '/private/media', $root . '/backup') && !$closed(), 'rollback leaves the inventoried media and reopens the CMS');

    // A refused in-place apply restores the backup; what the budget leaves, recover finishes.
    $refused = UpgradeCapacityRun::step('apply', 'apply_refused_and_restore', $environment('refused'));
    assertSameValue(['refused', 'upgrade_preparation_failed', 'migrate_schema'], [$refused['status'], $refused['error'] ?? null, $refused['step'] ?? null], 'the failing migration is refused: ' . json_encode($refused));
    if (($refused['next'] ?? null) === 'recover') {
        assertSameValue('previous_release_retained', UpgradeCapacityRun::until('recover', 'recover_after_refusal', $environment('refused'))['status'], 'recover finishes the restore');
    }
    assertSameValue($saved, $serving(), 'a refused apply leaves the exact previous table set');
    assertTrueValue(!$closed(), 'the CMS reopens after the refusal');

    // An apply that dies after migrating keeps the CMS closed until recover restores the backup.
    $killed = UpgradeCapacityRun::step('apply-interrupted', 'apply_interrupted', $environment('interrupted'));
    assertSameValue('exited', $killed['status'], 'the apply process dies after migrating');
    assertTrueValue($closed(), 'the CMS stays closed after the interruption');
    $recovered = UpgradeCapacityRun::until('recover', 'recover_after_interruption', $environment('interrupted'));
    assertSameValue(['previous_release_retained', true], [$recovered['status'], $recovered['databaseRestored'] ?? null], 'recover restores the backup: ' . json_encode($recovered));
    assertSameValue($saved, $serving(), 'recovery serves the exact previous table set');
    assertTrueValue(!$closed(), 'recovery reopens the CMS');
    UpgradeCapacityRun::summary();
    fwrite(STDOUT, 'PASS ' . $shape . ' upgrade capacity: resumable backup without a second media copy, in-place apply, rollback, refusal and recovery of ' . $fixture->media . " media.\n");
} finally {
    if (getenv('CMS_TEST_CAPACITY_KEEP') !== '1') {
        RestoreTestFixture::remove($state);
    }
}
