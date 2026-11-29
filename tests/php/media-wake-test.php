<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\EnvironmentReport;
use Utsuri\PortableCms\Conventional\Http\Request;
use Utsuri\PortableCms\Conventional\Http\Response;
use Utsuri\PortableCms\Conventional\Media\MediaRunResult;
use Utsuri\PortableCms\Conventional\Media\MediaWake;
use Utsuri\PortableCms\Conventional\Media\MediaWakeBudget;
use Utsuri\PortableCms\Conventional\Media\MediaWakeLock;
use Utsuri\PortableCms\Conventional\RequestWake;
use Utsuri\PortableCms\Conventional\RuntimeConfiguration;

/**
 * Runs a budget against a fake queue and clock.
 * @param list<float> $durations Seconds each claimed job takes.
 * @return array{claims: int, extended: list<int>}
 */
function mediaWakeFixture(MediaWake $host, int $queued, array $durations = [], float $requestSeconds = 0.0, int $memoryUsage = 8_388_608, bool $extend = true, bool $inRequest = true): array
{
    $time = 100.0;
    $claims = 0;
    $extended = [];
    $budget = new MediaWakeBudget(
        $host,
        $inRequest ? MediaWakeBudget::IN_REQUEST_JOBS : MediaWakeBudget::AFTER_RESPONSE_JOBS,
        $inRequest ? MediaWakeBudget::IN_REQUEST_SECONDS : MediaWakeBudget::AFTER_RESPONSE_SECONDS,
        static function () use (&$time): float {
            return $time;
        },
        static fn(): int => $memoryUsage,
        $extend ? static function (int $seconds) use (&$extended): bool {
            $extended[] = $seconds;
            return true;
        } : null,
        $requestSeconds,
    );
    $budget->run(static function () use (&$time, &$claims, &$queued, $durations): MediaRunResult {
        $claimed = $queued-- > 0;
        if ($claimed) {
            $time += $durations[$claims] ?? 0.3;
            ++$claims;
        }
        return new MediaRunResult($claimed, $claimed, null, null, 0, 0, null, null, null);
    });
    return ['claims' => $claims, 'extended' => $extended];
}

function mediaWakeConfiguration(string $strategy): RuntimeConfiguration
{
    return new RuntimeConfiguration('https://cms.example.test', 'mysql:fictional', 'fictional', 'fixture', str_repeat('s', 32), null, '/private/media', $strategy);
}

$tests['each host prepares uploads in the mode its strategy and PHP limits allow'] = static function (): void {
    $fpm = new MediaWake(true, 30, true, 268_435_456);
    $shared = new MediaWake(false, 30, true, 268_435_456);
    assertSameValue(MediaWake::AFTER_RESPONSE, $fpm->mode('post_response'), 'FastCGI hosts prepare after answering');
    assertSameValue(MediaWake::IN_REQUEST, $shared->mode('post_response'), 'hosts without it prepare before answering when asked');
    assertSameValue(MediaWake::SCHEDULED, $fpm->mode('cron_only'), 'cron_only keeps every web request free of media work');
    assertSameValue(MediaWake::SCHEDULED, $shared->mode('cron_only'), 'cron_only is honoured without post-response work too');
    assertSameValue(MediaWake::IN_REQUEST, (new MediaWake(false, 0, false, -1))->mode('post_response'), 'no time or memory limit is enough');
    assertSameValue(MediaWake::IN_REQUEST, (new MediaWake(false, 120, false, 134_217_728))->mode('post_response'), 'a limit that holds a whole job is enough');
    assertSameValue(MediaWake::SCHEDULED, (new MediaWake(false, 30, false, 268_435_456))->mode('post_response'), 'a short limit that cannot be raised leaves media to cron');
    assertSameValue(MediaWake::SCHEDULED, (new MediaWake(false, 0, true, 67_108_864))->mode('post_response'), 'too little memory leaves media to cron');
    assertSameValue(MediaWake::SCHEDULED, (new MediaWake(false, 0, true, 0))->mode('post_response'), 'an unreadable memory limit leaves media to cron');
    assertSameValue(MediaWake::IN_REQUEST, MediaWake::reported(false, ['maxExecutionSeconds' => 30, 'memoryLimitBytes' => null], true)->mode('post_response'), 'a report without a memory value means no limit');
};

$tests['a wake budget starts only whole jobs its limits leave room for'] = static function (): void {
    $host = new MediaWake(false, 0, true, -1);
    assertSameValue(4, mediaWakeFixture($host, 20)['claims'], 'one request prepares a file and its extra widths');
    assertSameValue(10, mediaWakeFixture($host, 20, inRequest: false)['claims'], 'after the response a batch of eight is prepared');
    assertSameValue(2, mediaWakeFixture($host, 2)['claims'], 'an empty queue ends the wake');
    assertSameValue(1, mediaWakeFixture($host, 20, [11.0])['claims'], 'no job starts after the starting window');
    $limited = new MediaWake(false, 30, true, -1);
    $run = mediaWakeFixture($limited, 20, [0.3, 0.3, 0.3, 0.3]);
    assertSameValue([4, [60, 60, 60, 60]], [$run['claims'], $run['extended']], 'a short time limit is raised before each job to hold all of it');
    $run = mediaWakeFixture($limited, 20, extend: false);
    assertSameValue(0, $run['claims'], 'without a way to raise it, no job starts that the limit could cut');
    $run = mediaWakeFixture(new MediaWake(false, 300, false, -1), 20, [], 250.0, extend: false);
    assertSameValue(0, $run['claims'], 'the time the request already used counts against the limit');
    assertSameValue(4, mediaWakeFixture(new MediaWake(false, 300, false, -1), 20, [], 10.0, extend: false)['claims'], 'time left for a whole job is enough');
    $memory = new MediaWake(false, 0, true, 134_217_728);
    assertSameValue(0, mediaWakeFixture($memory, 20, [], 0.0, 100_000_000)['claims'], 'no job starts without its memory');
    assertSameValue(4, mediaWakeFixture($memory, 20, [], 0.0, 16_777_216)['claims'], 'memory beyond the request is enough');
};

$tests['answered requests wake the media work their host can do and nothing else'] = static function (): void {
    $fpm = new MediaWake(true, 0, true, -1);
    $shared = new MediaWake(false, 0, true, -1);
    $post = mediaWakeConfiguration('post_response');
    $complete = new Request('POST', '/api/media-uploads/' . str_repeat('a', 32) . '/complete');
    $wake = new Request('POST', '/api/jobs/wake');
    $save = new Request('POST', '/records/project/' . str_repeat('b', 32));
    $accepted = new Response(202);
    $plan = RequestWake::plan($post, $complete, $accepted, true, $fpm);
    assertSameValue([true, false], [$plan->media, $plan->mediaInRequest], 'a completed upload is prepared after its response');
    $plan = RequestWake::plan($post, $save, new Response(303), true, $fpm);
    assertSameValue(true, $plan->media, 'any request that queued media wakes it, such as a native field upload');
    assertSameValue(false, RequestWake::plan($post, $save, new Response(303), false, $fpm)->afterResponse(), 'a save that queued nothing wakes nothing');
    $plan = RequestWake::plan($post, $complete, $accepted, true, $shared);
    assertSameValue([false, false], [$plan->media, $plan->mediaInRequest], 'an upload completion answers at once; its page asks next');
    $plan = RequestWake::plan($post, $wake, $accepted, false, $shared);
    assertSameValue([false, true], [$plan->afterResponse(), $plan->mediaInRequest], 'an accepted wake prepares before answering');
    assertSameValue(true, RequestWake::plan($post, new Request('POST', '/jobs/wake'), $accepted, false, $shared)->mediaInRequest, 'the overview wake does too');
    assertSameValue(true, RequestWake::plan($post, $save, new Response(303), true, $shared)->mediaInRequest, 'a native upload is prepared before its page');
    assertSameValue(false, RequestWake::plan($post, $wake, new Response(403), false, $shared)->mediaInRequest, 'a rejected wake runs nothing');
    assertSameValue(false, RequestWake::plan($post, new Request('GET', '/api/jobs/wake'), $accepted, true, $shared)->mediaInRequest, 'reads run nothing');
    $preview = RequestWake::plan($post, new Request('POST', '/previews'), $accepted, false, $shared);
    assertSameValue(false, $preview->afterResponse() || $preview->mediaInRequest, 'previews still wait for the scheduled worker without post-response work');
    foreach ([$fpm, $shared] as $host) {
        $plan = RequestWake::plan(mediaWakeConfiguration('cron_only'), $wake, $accepted, true, $host);
        assertSameValue([false, false], [$plan->afterResponse(), $plan->mediaInRequest], 'cron_only wakes nothing in web requests');
        assertSameValue(false, $plan->answersBacklog, 'and its pages never ask what remains');
        assertSameValue(true, RequestWake::plan($post, $wake, $accepted, false, $host)->answersBacklog, 'the page\'s wake answers what remains, before or after the work');
        assertSameValue(false, RequestWake::plan($post, new Request('POST', '/jobs/wake'), $accepted, false, $host)->answersBacklog, 'the overview\'s wake answers with a page');
        assertSameValue(false, RequestWake::plan($post, $wake, new Response(403), false, $host)->answersBacklog, 'a refused wake answers nothing more');
        assertSameValue(false, RequestWake::plan($post, $complete, $accepted, true, $host)->answersBacklog, 'nor does an upload completion');
    }
    $refused = Response::json(['error' => 'request_rejected'], 403);
    assertSameValue($refused, RequestWake::plan($post, $wake, $refused, false, $shared)->beforeResponse($post, $refused), 'a request that wakes nothing keeps its answer');
};

$tests['the page\'s wake answers what it prepared and every job that remains'] = static function (): void {
    assertSameValue('{"accepted":true,"prepared":4,"remaining":3}', RequestWake::answer(4, ['queued' => 2, 'running' => 1]), 'queued work, widths a claim would queue and leased jobs all remain');
    assertSameValue('{"accepted":true,"prepared":0,"remaining":0}', RequestWake::answer(0, ['queued' => 0, 'running' => 0]), 'nothing remains, so the page stops asking');
};

$tests['the compatibility report says how uploads will be prepared on this PHP'] = static function (): void {
    $report = static fn(bool $postResponse, int $seconds, bool $adjustable): array => EnvironmentReport::fromSnapshot([
        'limits' => ['maxExecutionSeconds' => $seconds, 'memoryLimitBytes' => 268_435_456],
        'scheduler' => ['postResponseFunction' => $postResponse, 'timeLimitAdjustable' => $adjustable],
    ]);
    assertSameValue(MediaWake::AFTER_RESPONSE, $report(true, 30, true)['scheduler']['mediaWake'], 'FastCGI hosts prepare after the response');
    $shared = $report(false, 30, true);
    assertSameValue(MediaWake::IN_REQUEST, $shared['scheduler']['mediaWake'], 'hosts without post-response work prepare when asked');
    assertTrueValue(!in_array('media_preparation_waits_for_cron', $shared['warnings'], true), 'they no longer wait for cron');
    $cron = $report(false, 30, false);
    assertSameValue(MediaWake::SCHEDULED, $cron['scheduler']['mediaWake'], 'a short fixed time limit leaves media to cron');
    assertTrueValue(in_array('media_preparation_waits_for_cron', $cron['warnings'], true), 'and the report warns about it');
};

$tests['one web media budget holds the lock at a time; an upload\'s own wake still starts'] = static function (): void {
    $root = sys_get_temp_dir() . '/media-wake-lock-' . bin2hex(random_bytes(6));
    mkdir($root, 0700);
    try {
        $ran = [];
        $outer = MediaWakeLock::hold($root, static function () use ($root, &$ran): void {
            $ran[] = 'first';
            $ran[] = MediaWakeLock::hold($root, static function () use (&$ran): void {
                $ran[] = 'page';
            }) ? 'page ran' : 'page waited';
            $ran[] = MediaWakeLock::hold($root, static function () use (&$ran): void {
                $ran[] = 'upload';
            }, evenWhenHeld: true) ? 'upload ran' : 'upload waited';
        });
        assertSameValue([true, ['first', 'page waited', 'upload', 'upload ran']], [$outer, $ran], 'a page\'s wake starts nothing beside a running budget; an upload\'s wake does');
        assertSameValue(0600, fileperms($root . '/' . MediaWakeLock::FILE) & 0777, 'the lock file is private');
        assertSameValue(true, MediaWakeLock::hold($root, static function (): void {}), 'the lock is free again once the budget ends');
        try {
            MediaWakeLock::hold($root, static function (): void {
                throw new RuntimeException('job failed');
            });
        } catch (RuntimeException) {
        }
        assertSameValue(true, MediaWakeLock::hold($root, static function (): void {}), 'a budget that throws releases the lock');
        unlink($root . '/' . MediaWakeLock::FILE);
        symlink($root . '/elsewhere', $root . '/' . MediaWakeLock::FILE);
        assertSameValue([false, true], [MediaWakeLock::hold($root, static function (): void {}), MediaWakeLock::hold($root, static function (): void {}, evenWhenHeld: true)], 'a linked lock file is never opened: pages wait, uploads still start');
        assertSameValue(false, file_exists($root . '/elsewhere'), 'nothing is created through the link');
    } finally {
        foreach (glob($root . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($root);
    }
};
