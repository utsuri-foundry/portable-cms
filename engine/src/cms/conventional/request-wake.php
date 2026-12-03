<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional;

use Utsuri\PortableCms\Conventional\Http\Request;
use Utsuri\PortableCms\Conventional\Http\Response;
use Utsuri\PortableCms\Conventional\Media\MediaWake;
use Utsuri\PortableCms\Conventional\Media\MediaWakeBudget;
use Utsuri\PortableCms\Conventional\Media\MediaWakeLock;

/**
 * The bounded work an answered request wakes, for the web entry points. With `post_response` where
 * PHP can finish the response and keep working (PostResponse: PHP-FPM or LiteSpeed), media, an exact
 * preview or a publication batch runs after the response. Without that, media is prepared before
 * answering, within MediaWakeBudget's limits, for an explicit wake and for a native upload; an
 * upload completion answers at once and its page asks for the wake.
 * With `cron_only` nothing runs in web requests. Rejected requests and reads wake nothing.
 *
 * The page's wake (`POST /api/jobs/wake`) answers how much media work remains, so the page asks again
 * until none does: what remains after preparing before the answer, or what the work after it starts on.
 */
final readonly class RequestWake
{
    private const WAKE_PATHS = ['/jobs/wake', '/api/jobs/wake'];

    private function __construct(
        public bool $mediaInRequest = false,
        public bool $media = false,
        public bool $preview = false,
        public bool $publication = false,
        public bool $answersBacklog = false,
    ) {}

    /** @param bool $mediaQueued Whether handling the request queued new media work. */
    public static function plan(RuntimeConfiguration $configuration, ?Request $request, Response $response, bool $mediaQueued, ?MediaWake $host = null): self
    {
        if ($configuration->mediaWakeStrategy !== 'post_response' || $request === null || $request->method !== 'POST') {
            return new self();
        }
        $mode = ($host ?? MediaWake::runtime())->mode($configuration->mediaWakeStrategy);
        $accepted = $response->status === 202;
        $explicit = $accepted && in_array($request->path, self::WAKE_PATHS, true);
        // The overview's form wake answers with a page; the page's wake answers what remains.
        $page = $explicit && $request->path === '/api/jobs/wake';
        $completion = preg_match('#\A/api/media-uploads/[a-f0-9]{32}/complete\z#', $request->path) === 1;
        $native = $accepted && preg_match('#\A/records/[a-z][a-z0-9_-]*/[a-f0-9]{32}/upload\z#', $request->path) === 1;
        if ($mode === MediaWake::IN_REQUEST) {
            return new self(mediaInRequest: $explicit || ($mediaQueued && !$completion), answersBacklog: $page);
        }
        if ($mode !== MediaWake::AFTER_RESPONSE) {
            return new self();
        }
        $preview = ($accepted && $request->path === '/previews')
            || ($response->status === 303
                && (Preview\EditorExactPreviewHttp::route($request)['open'] ?? false)
                && preg_match('/[?&]waiting=[a-f0-9]{32}\z/', $response->headers()['location'][0] ?? '') === 1)
            || ($response->status === 303 && $request->path === '/releases' && $request->formValue('action') === 'build_holding');
        $publication = $response->status === 303 && $request->path === '/releases' && $request->formValue('action') !== 'build_holding';
        return new self(media: $explicit || ($accepted && $completion) || $native || $mediaQueued, preview: $preview, publication: $publication, answersBacklog: $page);
    }

    public function afterResponse(): bool
    {
        return $this->media || $this->preview || $this->publication;
    }

    /**
     * Prepares media before the response is sent; the response waits, the work stays bounded. The
     * page's wake then answers how many jobs it prepared and how many remain.
     */
    public function beforeResponse(RuntimeConfiguration $configuration, Response $response): Response
    {
        if (!$this->mediaInRequest && !$this->answersBacklog) {
            return $response;
        }
        if ($this->mediaInRequest) {
            // A browser that leaves does not stop a job halfway.
            ignore_user_abort(true);
        }
        $prepared = 0;
        try {
            $runner = ApplicationFactory::mediaRunner($configuration);
            if ($this->mediaInRequest) {
                $worker = self::workerId();
                $prepared = count(MediaWakeBudget::runtime(true)->run(static fn() => $runner->runOne($worker)));
            }
            if (!$this->answersBacklog) {
                return $response;
            }
            return $response->withBody(self::answer($prepared, $runner->backlog()));
        } catch (\Throwable) {
            // Durable queued work remains available to the next wake and to cron recovery; the page stops asking.
            return $response;
        }
    }

    /**
     * The page's wake answer: the jobs this request prepared and those that remain, queued or held by
     * a live lease, so the page asks again while any do.
     * @param array{queued: int, running: int} $backlog
     */
    public static function answer(int $prepared, array $backlog): string
    {
        return json_encode(['accepted' => true, 'prepared' => $prepared, 'remaining' => $backlog['queued'] + $backlog['running']], JSON_THROW_ON_ERROR);
    }

    /** Runs after PostResponse::finish(); the response has already been sent. */
    public function run(RuntimeConfiguration $configuration): void
    {
        try {
            if ($this->publication) {
                $publication = ApplicationFactory::publicationRunner($configuration);
                $deadline = microtime(true) + 40;
                for ($batch = 0; $batch < 256 && microtime(true) < $deadline && $publication?->runnable() === true; ++$batch) {
                    $publication->runBatch(Publication\PublicationService::BATCH_FILES);
                }
            } elseif ($this->preview) {
                ApplicationFactory::previewRunner($configuration)->runOne(self::workerId());
            } elseif ($this->media) {
                $runner = ApplicationFactory::mediaRunner($configuration);
                $worker = self::workerId();
                $page = $this->answersBacklog;
                // The page asks every few seconds while work remains. Its wake starts nothing while
                // another web budget holds the lock or a job being prepared already has its worker;
                // its next wake answers what remains. An upload's own wake starts at once all the
                // same: its page waits for that job.
                MediaWakeLock::hold($configuration->mediaRoot, static function () use ($runner, $worker, $page): void {
                    if ($page && $runner->backlog()['running'] > 0) {
                        return;
                    }
                    MediaWakeBudget::runtime(false)->run(static fn() => $runner->runOne($worker));
                }, evenWhenHeld: !$page);
            }
        } catch (\Throwable) {
            // Durable queued work remains available to cron recovery.
        }
    }

    private static function workerId(): string
    {
        return 'web-' . substr(hash('sha256', gethostname() ?: 'host'), 0, 16);
    }
}
