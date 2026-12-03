<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Upgrade\UpgradeBudget;
use Utsuri\PortableCms\Conventional\Upgrade\UpgradeBundle;
use Utsuri\PortableCms\Conventional\Upgrade\UpgradeFailure;
use Utsuri\PortableCms\Conventional\Upgrade\UpgradeService;

/**
 * One upgrade operator invocation of the capacity acceptance, in its own PHP process like the
 * packaged command, with that command's 120-second default budget. Prints one JSON line.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$environment = static fn(string $name): string => is_string(getenv($name)) && getenv($name) !== '' ? (string) getenv($name) : throw new RuntimeException('Missing ' . $name);
$bundleRoot = $environment('CMS_TEST_UPGRADE_CAPACITY_BUNDLE');
// The incoming bundle's own runtime runs the operation, as the packaged command does.
require_once $bundleRoot . '/private/runtime/engine/src/cms/conventional/bootstrap.php';
$phase = $argv[1] ?? '';
$root = $environment('CMS_TEST_UPGRADE_CAPACITY_ROOT');
$seconds = (int) (getenv('CMS_TEST_UPGRADE_CAPACITY_SECONDS') ?: 120);
$start = hrtime(true);
try {
    // The interrupted apply dies after migrating the serving tables, as a request limit would stop it.
    $checkpoint = $phase === 'apply-interrupted' ? static function (string $point): void {
        if ($point === 'after-migrate') {
            exit(77);
        }
    } : null;
    $service = new UpgradeService(
        $root . '/private/cms.json',
        $root . '/cms',
        new DateTimeImmutable('now', new DateTimeZone('UTC')),
        $checkpoint,
        launcherSource: (string) file_get_contents($bundleRoot . '/private/runtime/tools/conventional-release-launcher.php'),
        budget: new UpgradeBudget($seconds),
    );
    $result = match ($phase) {
        'backup' => $service->backup($root . '/backup'),
        'dry-run' => $service->dryRun(UpgradeBundle::load($bundleRoot)),
        'apply', 'apply-interrupted' => (static function () use ($service, $bundleRoot, $root): array {
            $bundle = UpgradeBundle::load($bundleRoot);
            return $service->apply($bundle, $root . '/backup', $bundle->checksum, null);
        })(),
        'recover' => $service->recover(),
        'rollback' => $service->rollback(),
        default => throw new RuntimeException('Unknown upgrade capacity phase'),
    };
} catch (UpgradeFailure $error) {
    $result = ['status' => 'refused', 'error' => $error->codeName, 'next' => $error->next, 'step' => $error->cause?->step];
}
$status = is_readable('/proc/self/status') ? (string) file_get_contents('/proc/self/status') : '';
$resident = preg_match('/^VmHWM:\s+([0-9]+) kB$/m', $status, $match) === 1 ? (int) $match[1] * 1024 : 0;
$report = array_intersect_key($result, array_flip(['status', 'incomplete', 'phase', 'mediaFiles', 'hashedFiles', 'error', 'next', 'step', 'databaseMode', 'databaseRestored', 'laterContentPreserved', 'noOp']));
fwrite(STDOUT, json_encode($report + ['milliseconds' => round((hrtime(true) - $start) / 1_000_000, 1), 'peakPhpBytes' => memory_get_peak_usage(true), 'peakResidentBytes' => $resident], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
