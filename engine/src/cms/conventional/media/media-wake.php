<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Media;

use Closure;
use Utsuri\PortableCms\Conventional\EnvironmentReport;
use Utsuri\PortableCms\Conventional\HostIo;
use Utsuri\PortableCms\Conventional\PostResponse;

require_once dirname(__DIR__) . '/post-response.php';

/**
 * How uploaded media gets prepared on this host, from the installation's wake strategy and the
 * web PHP's own facts:
 *
 * - after_response: post_response where PHP can finish the response and keep working (PostResponse:
 *   fastcgi_finish_request or litespeed_finish_request); a request answers, then prepares.
 * - in_request: post_response without it; a wake request prepares before it answers, within limits.
 * - scheduled: cron_only, or limits that allow neither; the scheduled worker prepares everything.
 *
 * The scheduled worker remains the recovery path in every mode.
 */
final readonly class MediaWake
{
    public const AFTER_RESPONSE = 'after_response';
    public const IN_REQUEST = 'in_request';
    public const SCHEDULED = 'scheduled';

    /** The longest one job may take: ImageMagick's own 45-second limit, plus reading, storing and recording. */
    public const JOB_SECONDS = 60;
    /** PHP memory one job needs beyond what the request uses. ImageMagick's pixel memory is capped apart from PHP's. */
    public const JOB_MEMORY_BYTES = 67_108_864;

    /**
     * @param int $maxExecutionSeconds PHP's execution time limit; 0 means none.
     * @param bool $timeLimitAdjustable Whether set_time_limit() is available to ask for time a job needs.
     * @param int $memoryLimitBytes PHP's memory limit; -1 means none and 0 that it could not be read.
     */
    public function __construct(
        public bool $postResponse,
        public int $maxExecutionSeconds,
        public bool $timeLimitAdjustable,
        public int $memoryLimitBytes,
    ) {}

    public static function runtime(?PostResponse $postResponse = null): self
    {
        $memory = trim((string) ini_get('memory_limit'));
        return new self(
            ($postResponse ?? PostResponse::runtime())->available(),
            max(0, (int) ini_get('max_execution_time')),
            function_exists('set_time_limit'),
            $memory === '-1' ? -1 : (EnvironmentReport::parseIniBytes($memory) ?? 0),
        );
    }

    /** @param array<string, mixed> $limits An environment report's limits. */
    public static function reported(bool $postResponse, array $limits, bool $timeLimitAdjustable): self
    {
        $seconds = $limits['maxExecutionSeconds'] ?? null;
        $memory = $limits['memoryLimitBytes'] ?? null;
        // The report gives no memory value for an unlimited setting.
        return new self($postResponse, is_int($seconds) ? max(0, $seconds) : 0, $timeLimitAdjustable, is_int($memory) ? $memory : -1);
    }

    public function mode(string $strategy): string
    {
        if ($strategy !== 'post_response') {
            return self::SCHEDULED;
        }
        if ($this->postResponse) {
            return self::AFTER_RESPONSE;
        }
        return $this->inRequest() ? self::IN_REQUEST : self::SCHEDULED;
    }

    /** Whether a request can prepare one job before answering: the time PHP allows or lets it ask for, and the memory. */
    public function inRequest(): bool
    {
        $time = $this->maxExecutionSeconds === 0 || $this->maxExecutionSeconds >= 2 * self::JOB_SECONDS || $this->timeLimitAdjustable;
        return $time && ($this->memoryLimitBytes === -1 || $this->memoryLimitBytes >= 2 * self::JOB_MEMORY_BYTES);
    }
}

/**
 * Runs media jobs one at a time while a web request may still start one safely: a bounded number,
 * started within a short window, and only while PHP's time and memory limits leave room for a whole
 * job. A job that cannot start stays queued for the next wake or the scheduled worker, so a limit
 * never stops a job halfway and leaves its lease to expire.
 */
final class MediaWakeBudget
{
    /** Before answering: one file and its extra image widths. */
    public const IN_REQUEST_JOBS = 4;
    public const IN_REQUEST_SECONDS = 10;
    /** After the response: a batch of eight files, before their extra widths. */
    public const AFTER_RESPONSE_JOBS = 10;
    public const AFTER_RESPONSE_SECONDS = 20;

    /** When PHP's time limit ends, in the monotonic clock's seconds; null when there is none. */
    private ?float $deadline;

    /**
     * @param Closure(): float $seconds Monotonic time in seconds.
     * @param Closure(): int $memoryUsage PHP's current allocation in bytes.
     * @param null|Closure(int): bool $extendTime Asks PHP for this many seconds from now, when the host allows it.
     * @param float $requestSeconds How long the request has already run.
     */
    public function __construct(
        private readonly MediaWake $host,
        private readonly int $jobs,
        private readonly int $window,
        private readonly Closure $seconds,
        private readonly Closure $memoryUsage,
        private readonly ?Closure $extendTime,
        float $requestSeconds = 0.0,
    ) {
        $this->deadline = $host->maxExecutionSeconds === 0 ? null : ($seconds)() + $host->maxExecutionSeconds - $requestSeconds;
    }

    public static function runtime(bool $inRequest): self
    {
        $started = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        return new self(
            MediaWake::runtime(),
            $inRequest ? self::IN_REQUEST_JOBS : self::AFTER_RESPONSE_JOBS,
            $inRequest ? self::IN_REQUEST_SECONDS : self::AFTER_RESPONSE_SECONDS,
            static fn(): float => hrtime(true) / 1_000_000_000,
            static fn(): int => memory_get_usage(true),
            function_exists('set_time_limit') ? static fn(int $seconds): bool => set_time_limit($seconds) : null,
            is_float($started) ? max(0.0, microtime(true) - $started) : 0.0,
        );
    }

    /**
     * @param Closure(): MediaRunResult $runOne
     * @return list<MediaRunResult>
     */
    public function run(Closure $runOne): array
    {
        $started = ($this->seconds)();
        $results = [];
        while (count($results) < $this->jobs && ($this->seconds)() - $started < $this->window && $this->mayStart()) {
            $result = $runOne();
            if (!$result->claimed) {
                break;
            }
            $results[] = $result;
        }
        return $results;
    }

    private function mayStart(): bool
    {
        $limit = $this->host->memoryLimitBytes;
        if ($limit !== -1 && $limit - ($this->memoryUsage)() < MediaWake::JOB_MEMORY_BYTES) {
            return false;
        }
        $now = ($this->seconds)();
        if ($this->deadline === null || $this->deadline - $now >= MediaWake::JOB_SECONDS) {
            return true;
        }
        if ($this->extendTime === null || !($this->extendTime)(MediaWake::JOB_SECONDS)) {
            return false;
        }
        $this->deadline = $now + MediaWake::JOB_SECONDS;
        return true;
    }
}

/**
 * One web media budget at a time on an installation that prepares after the response. Claims are
 * atomic, so two budgets never prepare one job twice, but a page's wake must not start a second
 * budget beside one that is still running, not even in the moment between one job completing and the
 * next being claimed, when no job is leased. The lock is a private file under the media root, held
 * with a non-blocking flock for the whole budget and released when the request ends, even when PHP
 * stops it.
 *
 * The scheduled worker never takes it: it is the recovery path in every mode, and a web request
 * that still holds the lock, however long, must not keep it from expired leases and queued work.
 */
final class MediaWakeLock
{
    public const FILE = 'media-wake.lock';

    /**
     * Runs the budget while holding the lock. When another budget holds it, or the lock cannot be
     * opened, the budget runs only if `evenWhenHeld`, as for an upload whose page waits for its job.
     *
     * @param Closure(): void $budget
     * @return bool Whether the budget ran.
     */
    public static function hold(string $mediaRoot, Closure $budget, bool $evenWhenHeld = false): bool
    {
        $path = $mediaRoot . '/' . self::FILE;
        $stream = is_link($path) ? false : HostIo::attempt(static fn() => fopen($path, 'c'))->value;
        try {
            $held = is_resource($stream)
                && HostIo::attempt(static fn(): bool => chmod($path, 0600))->succeeded()
                && HostIo::attempt(static fn(): bool => flock($stream, LOCK_EX | LOCK_NB))->value === true;
            if (!$held && !$evenWhenHeld) {
                return false;
            }
            $budget();
            return true;
        } finally {
            if (is_resource($stream)) {
                // Closing the file releases the lock.
                HostIo::cleanup(static fn(): bool => fclose($stream));
            }
        }
    }
}
