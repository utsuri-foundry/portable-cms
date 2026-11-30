<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\EnvironmentReport;
use Utsuri\PortableCms\Conventional\Http\Request;
use Utsuri\PortableCms\Conventional\Http\Response;
use Utsuri\PortableCms\Conventional\Media\MediaRunResult;
use Utsuri\PortableCms\Conventional\Media\MediaWake;
use Utsuri\PortableCms\Conventional\Media\MediaWakeBudget;
use Utsuri\PortableCms\Conventional\Media\MediaWakeLock;
use Utsuri\PortableCms\Conventional\PostResponse;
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

$tests['one answer says whether and how PHP finishes the response and keeps working'] = static function (): void {
    $host = static function (array $functions, array &$called): PostResponse {
        return PostResponse::detect(
            static fn(string $function): bool => in_array($function, $functions, true),
            static function (string $function) use (&$called): bool {
                $called[] = $function;
                return true;
            },
        );
    };
    $called = [];
    $fpm = $host(['fastcgi_finish_request'], $called);
    assertSameValue([PostResponse::FASTCGI, true], [$fpm->mechanism, $fpm->available()], 'PHP-FPM finishes with fastcgi_finish_request');
    assertSameValue(true, $fpm->finish(), 'finishing reports success');
    assertSameValue(['fastcgi_finish_request'], $called, 'and calls only its own function');
    $called = [];
    $litespeed = $host(['litespeed_finish_request'], $called);
    assertSameValue([PostResponse::LITESPEED, true], [$litespeed->mechanism, $litespeed->available()], 'LiteSpeed finishes with litespeed_finish_request');
    $litespeed->finish();
    assertSameValue(['litespeed_finish_request'], $called, 'and calls it to end the response');
    $called = [];
    assertSameValue(PostResponse::FASTCGI, $host(['litespeed_finish_request', 'fastcgi_finish_request'], $called)->mechanism, 'fastcgi_finish_request is preferred where both exist');
    $none = $host([], $called);
    assertSameValue([PostResponse::NONE, false, false], [$none->mechanism, $none->available(), $none->finish()], 'CGI and the built-in server cannot finish early');
    assertSameValue([], $called, 'and nothing is called');
    assertSameValue(PostResponse::NONE, PostResponse::runtime()->mechanism, 'the command line has neither function');
};

$tests['a LiteSpeed host prepares media and wakes previews and publication after the response'] = static function (): void {
    $called = [];
    $litespeed = PostResponse::detect(static fn(string $function): bool => $function === 'litespeed_finish_request', static function (string $function) use (&$called): bool {
        $called[] = $function;
        return true;
    });
    $host = MediaWake::runtime($litespeed);
    assertSameValue(true, $host->postResponse, 'the wake mode reads the same answer');
    $host = new MediaWake($host->postResponse, 30, false, 268_435_456);
    assertSameValue(MediaWake::AFTER_RESPONSE, $host->mode('post_response'), 'even a short fixed time limit prepares after the response');
    assertSameValue(MediaWake::SCHEDULED, $host->mode('cron_only'), 'cron_only still keeps web requests free of work');
    $post = mediaWakeConfiguration('post_response');
    $accepted = new Response(202);
    $complete = RequestWake::plan($post, new Request('POST', '/api/media-uploads/' . str_repeat('a', 32) . '/complete'), $accepted, true, $host);
    assertSameValue([true, false], [$complete->media, $complete->mediaInRequest], 'an upload is prepared after its response, not before');
    assertSameValue(true, RequestWake::plan($post, new Request('POST', '/previews'), $accepted, false, $host)->preview, 'a new exact preview starts after the response instead of waiting for Cron');
    $releases = static fn(string $action): Request => new Request('POST', '/releases', [], ['action' => $action]);
    assertSameValue(true, RequestWake::plan($post, $releases('build_holding'), new Response(303), false, $host)->preview, 'so does a holding build');
    assertSameValue(true, RequestWake::plan($post, $releases('approve'), new Response(303), false, $host)->publication, 'and a publication batch');
    assertSameValue(true, $litespeed->finish() && $called === ['litespeed_finish_request'], 'the web entry finishes through the same answer');
};

$tests['the compatibility report names the post-response mechanism'] = static function (): void {
    $report = static fn(array $scheduler, int $seconds = 30, bool $adjustable = false): array => EnvironmentReport::fromSnapshot([
        'limits' => ['maxExecutionSeconds' => $seconds, 'memoryLimitBytes' => 268_435_456],
        'scheduler' => [...$scheduler, 'timeLimitAdjustable' => $adjustable],
    ]);
    $litespeed = $report(['postResponse' => PostResponse::LITESPEED, 'postResponseFunction' => true]);
    assertSameValue([PostResponse::LITESPEED, true, MediaWake::AFTER_RESPONSE], [$litespeed['scheduler']['postResponse'], $litespeed['scheduler']['postResponseFunction'], $litespeed['scheduler']['mediaWake']], 'LiteSpeed prepares after the response');
    assertTrueValue(!in_array('media_preparation_waits_for_cron', $litespeed['warnings'], true), 'and does not wait for Cron');
    $none = $report(['postResponse' => PostResponse::NONE, 'postResponseFunction' => false]);
    assertSameValue([PostResponse::NONE, MediaWake::SCHEDULED], [$none['scheduler']['postResponse'], $none['scheduler']['mediaWake']], 'without a mechanism and with a short fixed limit, media waits for Cron');
    assertTrueValue(in_array('media_preparation_waits_for_cron', $none['warnings'], true), 'and the report warns');
    $older = $report(['postResponseFunction' => true]);
    assertSameValue([PostResponse::FASTCGI, MediaWake::AFTER_RESPONSE], [$older['scheduler']['postResponse'], $older['scheduler']['mediaWake']], 'an older report that knew only fastcgi_finish_request reads as FastCGI');
    assertSameValue(PostResponse::NONE, $report(['postResponse' => 'unknown'])['scheduler']['postResponse'], 'an unknown mechanism reads as none');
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
