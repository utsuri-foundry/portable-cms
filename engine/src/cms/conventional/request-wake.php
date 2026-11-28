<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional;

use Utsuri\PortableCms\Conventional\Http\Request;
use Utsuri\PortableCms\Conventional\Http\Response;
use Utsuri\PortableCms\Conventional\Media\MediaWake;
use Utsuri\PortableCms\Conventional\Media\MediaWakeBudget;

/**
 * The bounded work an answered request wakes, for the web entry points. With `post_response` and
 * fastcgi_finish_request, media, an exact preview or a publication batch runs after the response.
 * Without it, media is prepared before answering, within MediaWakeBudget's limits, for an explicit
 * wake and for a native upload; an upload completion answers at once and its page asks for the wake.
 * With `cron_only` nothing runs in web requests. Rejected requests and reads wake nothing.
 */
final readonly class RequestWake
{
    private const WAKE_PATHS = ['/jobs/wake', '/api/jobs/wake'];

    private function __construct(
        public bool $mediaInRequest = false,
        public bool $media = false,
        public bool $preview = false,
        public bool $publication = false,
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
        $completion = preg_match('#\A/api/media-uploads/[a-f0-9]{32}/complete\z#', $request->path) === 1;
        $native = $accepted && preg_match('#\A/records/[a-z][a-z0-9_-]*/[a-f0-9]{32}/upload\z#', $request->path) === 1;
        if ($mode === MediaWake::IN_REQUEST) {
            return new self(mediaInRequest: $explicit || ($mediaQueued && !$completion));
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
        return new self(media: $explicit || ($accepted && $completion) || $native || $mediaQueued, preview: $preview, publication: $publication);
    }

    public function afterResponse(): bool
    {
        return $this->media || $this->preview || $this->publication;
    }

    /** Prepares media before the response is sent; the response waits, the work stays bounded. */
    public function beforeResponse(RuntimeConfiguration $configuration): void
    {
        if (!$this->mediaInRequest) {
            return;
        }
        // A browser that leaves does not stop a job halfway.
        ignore_user_abort(true);
        try {
            $runner = ApplicationFactory::mediaRunner($configuration);
            $worker = self::workerId();
            MediaWakeBudget::runtime(true)->run(static fn() => $runner->runOne($worker));
        } catch (\Throwable) {
            // Durable queued work remains available to the next wake and to cron recovery.
        }
    }

    /** Runs after fastcgi_finish_request(); the response has already been sent. */
    public function run(RuntimeConfiguration $configuration): void
    {
        try {
            if ($this->publication) {
                $publication = ApplicationFactory::publicationRunner($configuration);
                $deadline = microtime(true) + 40;
                for ($batch = 0; $batch < 32 && microtime(true) < $deadline && $publication?->runnable() === true; ++$batch) {
                    $publication->runBatch(8);
                }
            } elseif ($this->preview) {
                ApplicationFactory::previewRunner($configuration)->runOne(self::workerId());
            } elseif ($this->media) {
                $runner = ApplicationFactory::mediaRunner($configuration);
                $worker = self::workerId();
                MediaWakeBudget::runtime(false)->run(static fn() => $runner->runOne($worker));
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
