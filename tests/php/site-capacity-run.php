<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Database\MigrationRunner;
use Utsuri\PortableCms\Conventional\Identity\AdministratorBootstrap;
use Utsuri\PortableCms\Conventional\Identity\SystemClock;
use Utsuri\PortableCms\Conventional\Identity\SystemRandomSource;

/**
 * Runs capacity invocations, each in its own PHP process with 256 MiB as the CLI tools do,
 * and keeps their totals: invocations, time, and peak PHP and resident memory.
 */
final class CapacityRun
{
    /** @var array<string, array{invocations: int, milliseconds: float, slowest: float, peakPhp: int, peakResident: int}> */
    public static array $totals = [];

    /**
     * @param array<string, string> $environment
     * @param null|\Closure(array<string, mixed>): bool $transaction Whether this invocation ran one bounded
     *        transaction (a capture or a restore commit), which may finish past the budget within ten minutes.
     * @return array<string, mixed>
     */
    public static function step(string $phase, array $environment, ?\Closure $transaction = null): array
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
        assertTrueValue($report['milliseconds'] < ($transaction !== null && $transaction($report) ? 600_000 : 135_000), 'one invocation of ' . $phase . ' stays within its budget');
        return $report;
    }

    /** @param array<string, string> $environment
     * @param null|\Closure(array<string, mixed>): bool $transaction
     * @return array<string, mixed>
     */
    public static function until(string $phase, array $environment, string $incomplete, int $maximum, ?\Closure $transaction = null): array
    {
        for ($attempt = 0; $attempt < $maximum; $attempt++) {
            $report = self::step($phase, $environment, $transaction);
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
