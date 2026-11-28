<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Preview;

use Utsuri\PortableCms\Conventional\Compiler\ArtifactStyles;
use Utsuri\PortableCms\Conventional\Compiler\ArtifactUrl;
use Utsuri\PortableCms\Conventional\Compiler\FilesystemMediaSource;
use Utsuri\PortableCms\Conventional\Compiler\MediaFocalStyle;
use Utsuri\PortableCms\Conventional\Compiler\ProfileSiteBuild;
use Utsuri\PortableCms\Conventional\Content\ProfilePackage;
use Utsuri\PortableCms\Conventional\I18n\Message;
use Utsuri\PortableCms\Conventional\Identity\Clock;
use Utsuri\PortableCms\Conventional\Identity\RandomSource;
use Utsuri\PortableCms\Conventional\View\AdminAssets;

/** One record's unsaved, validated values, to be shown in place of its saved revision. */
final readonly class LivePreviewRequest
{
    /**
     * @param array<string, mixed> $body
     * @param array<string, list<string>> $relationships
     */
    public function __construct(
        public string $typeId,
        public ?string $recordId,
        public array $body,
        public array $relationships,
        public string $page,
        public string $locale,
    ) {
        if (!in_array($page, ['record', 'home'], true) || preg_match('/\A[a-z]{2,3}(?:-[A-Z]{2})?\z/', $locale) !== 1) {
            throw new \InvalidArgumentException('Live preview page is invalid');
        }
    }
}

final readonly class LivePreviewResult
{
    /**
     * @param list<'record'|'home'> $pages Pages of this record the editor can choose, in that order.
     * @param list<array{record: string, type: string, title: string, reason: 'missing'|'invalid'}> $left Drafts this render left out because they cannot be drawn yet.
     */
    public function __construct(
        public string $token,
        public string $renderId,
        public string $route,
        public string $page,
        public array $pages,
        public int $elapsedMilliseconds,
        public bool $slow,
        public array $left = [],
    ) {}

    public function url(): string
    {
        // The render is a query, so relative asset addresses stay the same for the whole workspace and can be cached.
        return '/live-previews/' . $this->token . $this->route . '?render=' . $this->renderId;
    }
}

/** A plain reason the page could not be drawn; the last good page stays visible. */
final class LivePreviewFailure extends \RuntimeException
{
    /** @param list<array{field: string, locales: list<string>}> $missing Required fields of the record still empty, so the editor can be led to each. */
    public function __construct(public readonly Message $reason, ?\Throwable $previous = null, public readonly array $missing = [])
    {
        parent::__construct('Live preview could not be rendered.', previous: $previous);
    }
}

/** Names the required fields a live page still needs, as the form labels them. */
final class LivePreviewMissing
{
    private const REQUIRED = ['validation.required', 'validation.required_every_language', 'validation.selection_required'];
    private const REQUIRED_DETAIL = ['address.required', 'vimeo.required', 'validation.rich.required'];

    /**
     * Each field by its label in the given profile. A localized field empty in only some of the
     * languages it is required in also names them, as in "Title (English)".
     *
     * @param list<array{field: string, locales: list<string>}> $missing
     * @param list<string> $required The public languages a localized field must be filled in.
     * @return list<array{field: string, locales: list<string>, label: string}>
     */
    public static function named(array $missing, \Utsuri\PortableCms\Conventional\Content\RecordTypeDefinition $type, \Utsuri\PortableCms\Conventional\Content\ProfileManifest $profile, array $required): array
    {
        $languages = [];
        foreach ($profile->localeDefinitions as $definition) {
            $languages[$definition->id] = $definition->label;
        }
        $named = [];
        foreach (array_slice($missing, 0, 100) as $gap) {
            $label = $gap['field'];
            foreach ($type->fields as $field) {
                $label = $field->id === $gap['field'] ? $field->label : $label;
            }
            if ($gap['locales'] !== [] && array_diff($required, $gap['locales']) !== []) {
                $label .= ' (' . implode(', ', array_map(static fn(string $locale): string => $languages[$locale] ?? $locale, $gap['locales'])) . ')';
            }
            $named[] = ['field' => $gap['field'], 'locales' => $gap['locales'], 'label' => $label];
        }
        return $named;
    }

    /** @param list<array{field: string, locales: list<string>, label: string}> $named */
    public static function message(array $named): Message
    {
        return new Message('client.live.missing', ['fields' => implode(', ', array_column($named, 'label'))]);
    }

    /**
     * The fields Save's validation found empty, in profile order, or nothing when anything else is
     * wrong: other errors keep the message Save shows.
     *
     * @param array<string, Message> $errors
     * @param array<string, mixed> $values
     * @param list<string> $required The public languages a localized field must be filled in.
     * @return list<array{field: string, locales: list<string>}>
     */
    public static function fromValidation(array $errors, array $values, \Utsuri\PortableCms\Conventional\Content\RecordTypeDefinition $type, array $required): array
    {
        $missing = [];
        foreach ($type->fields as $field) {
            $error = $errors[$field->id] ?? null;
            if ($error === null) {
                continue;
            }
            $detail = $error->parameters['detail'] ?? null;
            if (!in_array($error->key, self::REQUIRED, true) && !($detail instanceof Message && in_array($detail->key, self::REQUIRED_DETAIL, true))) {
                return [];
            }
            $locales = [];
            if (is_string($error->parameters['locale'] ?? null)) {
                $locales = [$error->parameters['locale']];
            } elseif ($field->localized && is_array($values[$field->id] ?? null)) {
                foreach ($required as $locale) {
                    $value = $values[$field->id][$locale] ?? null;
                    if ($value === null || $value === [] || (is_string($value) && trim($value) === '')) {
                        $locales[] = $locale;
                    }
                }
            }
            $missing[] = ['field' => $field->id, 'locales' => $locales];
        }
        return count($missing) === count($errors) ? $missing : [];
    }
}

/** Names the drafts a live page left out, so the editor can open each one. */
final class LivePreviewLeftOut
{
    /**
     * Each by its title, or by its kind in the given profile when it has none, with its record's address.
     *
     * @param list<array{record: string, type: string, title: string, reason: 'missing'|'invalid'}> $left
     * @return list<array{name: string, path: string, reason: 'missing'|'invalid'}>
     */
    public static function named(array $left, \Utsuri\PortableCms\Conventional\Content\ProfileManifest $profile): array
    {
        $named = [];
        foreach (array_slice($left, 0, 100) as $draft) {
            $name = $draft['title'] !== '' ? $draft['title'] : ($profile->type($draft['type'])->singularLabel ?? $draft['type']);
            $named[] = ['name' => $name, 'path' => '/records/' . $draft['type'] . '/' . $draft['record'], 'reason' => $draft['reason']];
        }
        return $named;
    }
}

/**
 * The stored page of one render. Generated text files travel with it; media, fonts and profile
 * assets are named with their frozen identities and read from their verified sources on request.
 */
final readonly class LivePreviewDocument
{
    /**
     * @param array<string, array{mime: string, body: string}> $files
     * @param array<string, array{mediaId: string, ownerRecordId: ?string, variant: string, mime: string, byteSize: int, sha256: string}> $media
     * @param array<string, array{sha256: string, byteSize: int}> $fonts
     */
    public function __construct(public string $route, public array $files, public array $media, public array $fonts, public bool $vimeoFrame = false) {}

    /** @return array<string, mixed> */
    public function document(): array
    {
        return ['formatVersion' => 1, 'route' => $this->route, 'files' => $this->files, 'media' => $this->media, 'fonts' => $this->fonts, ...($this->vimeoFrame ? ['frameSources' => [\Utsuri\PortableCms\Conventional\Compiler\VimeoPresentation::ORIGIN]] : [])];
    }

    /** @param array<string, mixed> $document */
    public static function fromDocument(array $document): self
    {
        if (($document['formatVersion'] ?? null) !== 1 || !is_string($document['route'] ?? null) || !is_array($document['files'] ?? null)
            || !is_array($document['media'] ?? null) || !is_array($document['fonts'] ?? null)) {
            throw new \RuntimeException('Stored live preview is invalid');
        }
        if (array_key_exists('frameSources', $document) && $document['frameSources'] !== [\Utsuri\PortableCms\Conventional\Compiler\VimeoPresentation::ORIGIN]) {
            throw new \RuntimeException('Stored live preview frame sources are invalid');
        }
        return new self($document['route'], $document['files'], $document['media'], $document['fonts'], isset($document['frameSources']));
    }
}

interface LivePreviewStore
{
    /** Whether an unexpired workspace token was issued to this session for this record. */
    public function owns(string $tokenHash, string $sessionId, string $recordKey, \DateTimeImmutable $now): bool;

    /** Stores a render and keeps only the newest few for the same session and record. */
    public function save(string $tokenHash, string $renderId, string $sessionId, string $recordKey, LivePreviewDocument $document, \DateTimeImmutable $now, \DateTimeImmutable $expiresAt): void;

    /** One render, or the newest, of an unexpired token whose session is still signed in. */
    public function find(string $tokenHash, ?string $renderId, \DateTimeImmutable $now): ?LivePreviewDocument;
}

/**
 * Builds the website as it is being built, drafts included, with one record replaced by its
 * unsaved values, in memory, and keeps only the requested page. The record is shown as published
 * whatever its state. Drafts that cannot be drawn yet are left out of the render and named.
 */
final class LivePreviewService
{
    public const LIFETIME_SECONDS = 600;
    /** Renders slower than this switch the pane to a manual Update button. */
    public const BUDGET_MILLISECONDS = 3000;
    public const MAX_DOCUMENT_BYTES = 4_194_304;
    public const BRIDGE_PATH = '_cms/live-bridge.js';
    /** Builds one render may try while it finds the drafts that cannot be drawn yet. */
    public const MAX_DRAWS = 16;

    /**
     * @param \Closure(\DateTimeImmutable): PreviewSnapshot $snapshot Saved records, each in its current revision; published ones and drafts are drawn.
     * @param null|\Closure(): float $seconds Monotonic time for the render budget.
     */
    public function __construct(
        private readonly ProfilePackage $package,
        private readonly ProfilePreviewCompiler $compiler,
        private readonly \Closure $snapshot,
        private readonly LivePreviewStore $store,
        private readonly Clock $clock,
        private readonly RandomSource $random,
        private readonly ?\Closure $seconds = null,
    ) {}

    /** @param string $presented The workspace token of the previous render, kept when it still belongs to this session and record. */
    public function render(LivePreviewRequest $request, string $sessionId, string $presented = ''): LivePreviewResult
    {
        if (preg_match('/\A[a-f0-9]{32}\z/', $sessionId) !== 1) {
            throw new \InvalidArgumentException('Live preview session is invalid');
        }
        $started = $this->seconds();
        $now = $this->clock->now();
        [$snapshot, $recordId] = $this->substitute(($this->snapshot)($now), $request);
        if (!in_array($request->locale, $snapshot->locales, true)) {
            throw new \InvalidArgumentException('Live preview language is not a site language');
        }
        // The record's own empty required fields are named before anything is drawn, with or without drafts.
        $missing = $this->compiler->missing($snapshot, $recordId);
        $type = $this->package->manifest->type($request->typeId);
        if ($missing !== [] && $type !== null) {
            throw new LivePreviewFailure(LivePreviewMissing::message(LivePreviewMissing::named($missing, $type, $this->package->manifest, array_values(array_diff($snapshot->locales, $snapshot->preparationLocales)))), missing: $missing);
        }
        [$frozen, $site, $routes, $pages, $left] = $this->drawBuilding($snapshot, $recordId, $request);
        $page = isset($pages[$request->page]) ? $request->page : (string) array_key_first($pages);
        $route = $pages[$page];
        $vimeo = \Utsuri\PortableCms\Conventional\Compiler\VimeoPresentation::enabled($this->package->manifest, $frozen);
        $html = \Utsuri\PortableCms\Conventional\Compiler\VimeoPresentation::document($routes[$route], $route, $vimeo);
        if ($vimeo) {
            $html = str_replace('<script type="module"', '<script data-vimeo-workspace type="module"', $html);
        }
        $files = [self::routePath($route) => ['mime' => 'text/html; charset=utf-8', 'body' => self::withBridge($html, $route)]];
        if ($vimeo) {
            $files += \Utsuri\PortableCms\Conventional\Compiler\VimeoPresentation::assets();
        }
        $fonts = [];
        if ($frozen->designRegistries !== null) {
            $declared = ArtifactStyles::fonts($this->package, $frozen);
            $files['assets/design.css'] = ['mime' => 'text/css; charset=utf-8', 'body' => (string) ArtifactStyles::design($frozen, $declared['paths'])];
            foreach ($declared['uploads'] as $font) {
                $fonts[$font['path']] = ['sha256' => $font['sha256'], 'byteSize' => $font['byteSize']];
            }
        }
        $composition = ArtifactStyles::composition($this->package, $frozen);
        if ($composition !== '') {
            $files['assets/composition.css'] = ['mime' => 'text/css; charset=utf-8', 'body' => $composition];
        }
        $media = [];
        $focalPoints = [];
        foreach ($site->publicMediaIds as $mediaId) {
            $source = $frozen->media($mediaId) ?? throw new LivePreviewFailure(new Message('preflight.issue.website', ['reason' => new Message('preflight.reason.profile_error')]));
            if (str_starts_with($source->mime, 'image/')) {
                $focalPoints[] = $source->focalPoint;
            }
            foreach ($source->renditions() as $rendition) {
                $media[FilesystemMediaSource::publicPath($rendition)] = ['mediaId' => $rendition->id, 'ownerRecordId' => $rendition->ownerRecordId, 'variant' => $rendition->variant, 'mime' => $rendition->mime, 'byteSize' => $rendition->byteSize, 'sha256' => $rendition->checksum];
            }
        }
        $files['assets/media-focal.css'] = ['mime' => 'text/css; charset=utf-8', 'body' => MediaFocalStyle::stylesheet($focalPoints)];
        foreach ($site->searchIndexes as $index) {
            $files['search/' . $index->locale . '.json'] = ['mime' => 'application/json', 'body' => \Utsuri\PortableCms\Conventional\Compiler\StaticSiteCompiler::json($index->document)];
        }
        $document = new LivePreviewDocument($route, $files, $media, $fonts, $vimeo);
        if (strlen(json_encode($document->document(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > self::MAX_DOCUMENT_BYTES) {
            throw new LivePreviewFailure(new Message('live.error.too_large'));
        }
        $recordKey = $request->typeId . ':' . ($request->recordId ?? 'new');
        $token = preg_match('/\A[a-f0-9]{64}\z/', $presented) === 1 && $this->store->owns(hash('sha256', $presented), $sessionId, $recordKey, $now)
            ? $presented : bin2hex($this->random->bytes(32));
        $renderId = bin2hex($this->random->bytes(16));
        $this->store->save(hash('sha256', $token), $renderId, $sessionId, $recordKey, $document, $now, $now->modify('+' . self::LIFETIME_SECONDS . ' seconds'));
        $elapsed = (int) round(($this->seconds() - $started) * 1000);
        return new LivePreviewResult($token, $renderId, $route, $page, array_keys($pages), $elapsed, $elapsed > self::BUDGET_MILLISECONDS, $this->leftOut($snapshot, $left));
    }

    /**
     * Draws the site with every draft that can be drawn. Drafts the draft preview would refuse for
     * required values that are empty or unreadable are left out first; then the drafts a failed
     * build names; then, when it names no record, the draft it fails with, found by trying the
     * site without some of them. The edited record and published records are never left out: their
     * problems are reported, as they would be on publication.
     *
     * @return array{\Utsuri\PortableCms\Conventional\Compiler\FrozenSnapshot, ProfileSiteBuild, array<string, string>, non-empty-array<string, string>, array<string, 'missing'|'invalid'>}
     */
    private function drawBuilding(PreviewSnapshot $snapshot, string $recordId, LivePreviewRequest $request): array
    {
        $left = [];
        $drafts = self::drafts($snapshot, []);
        foreach ($this->compiler->incomplete($snapshot) as $id => $reason) {
            if (in_array($id, $drafts, true)) {
                $left[$id] = $reason === 'empty' ? 'missing' : 'invalid';
            }
        }
        $tries = 0;
        while (true) {
            try {
                $tries++;
                return [...$this->draw(self::leaving($snapshot, $left), $recordId, $request), $left];
            } catch (LivePreviewFailure $failure) {
                $drawn = self::drafts($snapshot, $left);
                $causes = self::named($failure);
                $named = array_values(array_intersect($drawn, $causes));
                if ($causes === [] && self::traceable($failure)) {
                    $culprit = $this->trace($snapshot, $recordId, $request, $left, $drawn, $tries);
                    $named = $culprit === null ? [] : [$culprit];
                }
                if ($named === [] || $tries >= self::MAX_DRAWS) {
                    throw $failure;
                }
                foreach ($named as $id) {
                    $left[$id] = 'invalid';
                }
            }
        }
    }

    /**
     * A drawn draft the site fails with, for a failure that names no record. When the frozen
     * records already fail, freezing them is enough to tell, and singletons need not be drawn.
     * The shortest run of drafts whose leaving out lets the site through ends with it; when no run
     * does, as when a record that stays links to one of them, each draft is tried alone.
     *
     * @param array<string, 'missing'|'invalid'> $left
     * @param list<string> $drawn
     */
    private function trace(PreviewSnapshot $snapshot, string $recordId, LivePreviewRequest $request, array $left, array $drawn, int &$tries): ?string
    {
        if ($drawn === []) {
            return null;
        }
        $frozen = $this->passes($snapshot, $recordId, $request, $left, true, $tries) === false;
        $passes = fn(array $out): ?bool => $this->passes($snapshot, $recordId, $request, $left + array_fill_keys($out, 'invalid'), $frozen, $tries);
        if ($passes($drawn) === true) {
            // Leaving out the first $low drafts fails and leaving out the first $high passes.
            $low = 0;
            $high = count($drawn);
            while ($high - $low > 1) {
                $middle = intdiv($low + $high, 2);
                $passed = $passes(array_slice($drawn, 0, $middle));
                if ($passed === null) {
                    return null;
                }
                [$low, $high] = $passed ? [$low, $middle] : [$middle, $high];
            }
            return $drawn[$high - 1];
        }
        foreach ($drawn as $id) {
            $passed = $passes([$id]);
            if ($passed !== false) {
                return $passed === true ? $id : null;
            }
        }
        return null;
    }

    /**
     * Whether the site freezes, or draws, with these drafts left out; null once the tries are spent.
     *
     * @param array<string, string> $left
     */
    private function passes(PreviewSnapshot $snapshot, string $recordId, LivePreviewRequest $request, array $left, bool $freezeOnly, int &$tries): ?bool
    {
        if ($tries >= self::MAX_DRAWS) {
            return null;
        }
        $tries++;
        try {
            $freezeOnly ? $this->compiler->freeze(self::leaving($snapshot, $left)) : $this->draw(self::leaving($snapshot, $left), $recordId, $request);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Drafts still drawn, in snapshot order. The edited record is shown as published, so it is never one.
     *
     * @param array<string, string> $left
     * @return list<string>
     */
    private static function drafts(PreviewSnapshot $snapshot, array $left): array
    {
        $drafts = [];
        foreach ($snapshot->records as $record) {
            if ($record->workflowState === 'draft' && !isset($left[$record->id])) {
                $drafts[] = $record->id;
            }
        }
        return $drafts;
    }

    /**
     * The snapshot with these drafts kept, so references to them still resolve, but not drawn, as
     * archived records are not.
     *
     * @param array<string, string> $left
     */
    private static function leaving(PreviewSnapshot $snapshot, array $left): PreviewSnapshot
    {
        if ($left === []) {
            return $snapshot;
        }
        return $snapshot->with(array_map(
            static fn(PreviewRecord $record): PreviewRecord => isset($left[$record->id])
                ? new PreviewRecord($record->id, $record->typeId, $record->revisionId, $record->revisionNumber, $record->body, $record->relationships, $record->media, 'archived')
                : $record,
            $snapshot->records,
        ), $snapshot->includeDrafts);
    }

    /**
     * Records a failed build names as the cause.
     *
     * @return list<string>
     */
    private static function named(LivePreviewFailure $failure): array
    {
        $named = [];
        for ($cause = $failure->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
            $failures = $cause instanceof \Utsuri\PortableCms\Conventional\Compiler\ProfileBuildFailures ? $cause->failures : [$cause];
            foreach ($failures as $single) {
                if ($single instanceof \Utsuri\PortableCms\Conventional\Compiler\ProfileBuildFailure && $single->recordId !== null) {
                    $named[$single->recordId] = true;
                }
            }
        }
        return array_keys($named);
    }

    /**
     * Whether a draft could be the cause: the build itself failed. Required values, capacity, the
     * installed profile and a page the site does not have are never a draft's doing.
     */
    private static function traceable(LivePreviewFailure $failure): bool
    {
        $cause = $failure->getPrevious();
        return $cause !== null && !$cause instanceof PreviewPreflightFailure && !$cause instanceof PreviewBuildFailure;
    }

    /**
     * The left-out drafts in snapshot order, with the titles they are known by.
     *
     * @param array<string, 'missing'|'invalid'> $left
     * @return list<array{record: string, type: string, title: string, reason: 'missing'|'invalid'}>
     */
    private function leftOut(PreviewSnapshot $snapshot, array $left): array
    {
        $named = [];
        foreach ($snapshot->records as $record) {
            if (isset($left[$record->id])) {
                $named[] = ['record' => $record->id, 'type' => $record->typeId, 'title' => PreviewDiagnostics::title($record, $this->package->manifest, ''), 'reason' => $left[$record->id]];
            }
        }
        return $named;
    }

    /** @return array{\Utsuri\PortableCms\Conventional\Compiler\FrozenSnapshot, ProfileSiteBuild, array<string, string>, non-empty-array<string, string>} */
    private function draw(PreviewSnapshot $snapshot, string $recordId, LivePreviewRequest $request): array
    {
        try {
            $this->compiler->checkRequired($snapshot);
            // Only live pages of this record may carry field marks.
            $frozen = $this->compiler->freeze($snapshot)->live($recordId);
            $site = $this->package->siteBuilder()->build($frozen);
        } catch (PreviewPreflightFailure $error) {
            throw new LivePreviewFailure($error->issues[0] ?? new Message('preflight.issue.website', ['reason' => new Message('preflight.reason.profile_error')]), $error);
        } catch (\Throwable $error) {
            throw new LivePreviewFailure($this->compiler->diagnostics($error, $snapshot)->issues[0] ?? new Message('preflight.issue.website', ['reason' => new Message('preflight.reason.profile_error')]), $error);
        }
        $routes = [];
        foreach ($site->routes as $route) {
            $routes[$route->route] = $route->html;
        }
        $pages = self::pages($site, $routes, $recordId, $request);
        if ($pages === []) {
            throw new LivePreviewFailure(new Message('live.error.no_page'));
        }
        return [$frozen, $site, $routes, $pages];
    }

    public function document(string $token, ?string $renderId = null): ?LivePreviewDocument
    {
        return preg_match('/\A[a-f0-9]{64}\z/', $token) === 1 ? $this->store->find(hash('sha256', $token), $renderId, $this->clock->now()) : null;
    }

    /** @return array{PreviewSnapshot, string} The snapshot to draw and the record's identity in it. */
    private function substitute(PreviewSnapshot $saved, LivePreviewRequest $request): array
    {
        $records = [];
        $current = null;
        foreach ($saved->records as $record) {
            if ($request->recordId !== null && $record->id === $request->recordId) {
                if ($record->typeId !== $request->typeId) {
                    throw new \InvalidArgumentException('Live preview record type differs');
                }
                $current = $record;
                continue;
            }
            $records[] = $record;
        }
        if ($request->recordId !== null && $current === null) {
            throw new \InvalidArgumentException('Live preview record is not saved');
        }
        // A record that has never been saved takes a provisional identity for this render only.
        $recordId = $current->id ?? bin2hex($this->random->bytes(16));
        $records[] = new PreviewRecord(
            $recordId,
            $request->typeId,
            $current->revisionId ?? bin2hex($this->random->bytes(16)),
            $current->revisionNumber ?? 1,
            $request->body,
            $request->relationships,
            $current->media ?? [],
            // Shown as it will look once published, among the website as it is being built.
            'published',
        );
        return [$saved->with($records, true), $recordId];
    }

    /**
     * The record's own page in the chosen language, then the home page in that language.
     *
     * @param array<string, string> $routes
     * @return array<string, string>
     */
    private static function pages(ProfileSiteBuild $site, array $routes, string $recordId, LivePreviewRequest $request): array
    {
        $pages = [];
        $groups = ['record:' . $recordId, 'page:' . $request->typeId];
        foreach ($site->discovery?->paths() ?? [] as $path) {
            $route = $site->discovery->route($path);
            if ($route->locale === $request->locale && $route->path === $route->canonicalPath && in_array($route->translationGroup, $groups, true)) {
                $pages['record'] ??= $path;
            }
        }
        foreach (['/' . $request->locale . '/', '/'] as $home) {
            if (isset($routes[$home])) {
                $pages['home'] ??= $home;
            }
        }
        return $pages;
    }

    private static function routePath(string $route): string
    {
        return ltrim($route, '/') . 'index.html';
    }

    /** The engine bridge reports scrolling to the workspace; published bytes never carry it. */
    private static function withBridge(string $html, string $route): string
    {
        $tag = '<script src="' . ArtifactUrl::escaped('/' . self::BRIDGE_PATH . '?v=' . AdminAssets::version(), $route) . '" defer></script>';
        $position = stripos($html, '</head>');
        return $position === false ? $html . $tag : substr($html, 0, $position) . $tag . substr($html, $position);
    }

    private function seconds(): float
    {
        return $this->seconds === null ? hrtime(true) / 1e9 : ($this->seconds)();
    }
}
