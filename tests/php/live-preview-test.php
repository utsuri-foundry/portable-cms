<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Http\Response;
use Utsuri\PortableCms\Conventional\Http\SecurityHeaders;
use Utsuri\PortableCms\Conventional\Identity\Clock;
use Utsuri\PortableCms\Conventional\Identity\SystemRandomSource;
use Utsuri\PortableCms\Conventional\Preview\LivePreviewDocument;
use Utsuri\PortableCms\Conventional\Preview\LivePreviewFailure;
use Utsuri\PortableCms\Conventional\Preview\LivePreviewRequest;
use Utsuri\PortableCms\Conventional\Preview\LivePreviewService;
use Utsuri\PortableCms\Conventional\Preview\LivePreviewStore;
use Utsuri\PortableCms\Conventional\Preview\PreviewRecord;
use Utsuri\PortableCms\Conventional\Preview\PreviewSnapshot;
use Utsuri\PortableCms\Conventional\View\AdminAssets;

final class LivePreviewTestStore implements LivePreviewStore
{
    /** @var list<array{tokenHash: string, renderId: string, sessionId: string, recordKey: string, document: LivePreviewDocument}> */
    public array $saved = [];

    public function owns(string $tokenHash, string $sessionId, string $recordKey, DateTimeImmutable $now): bool
    {
        foreach ($this->saved as $render) {
            if ($render['tokenHash'] === $tokenHash && $render['sessionId'] === $sessionId && $render['recordKey'] === $recordKey) {
                return true;
            }
        }
        return false;
    }

    public function save(string $tokenHash, string $renderId, string $sessionId, string $recordKey, LivePreviewDocument $document, DateTimeImmutable $now, DateTimeImmutable $expiresAt): void
    {
        $this->saved[] = compact('tokenHash', 'renderId', 'sessionId', 'recordKey', 'document');
    }

    public function find(string $tokenHash, ?string $renderId, DateTimeImmutable $now): ?LivePreviewDocument
    {
        foreach (array_reverse($this->saved) as $render) {
            if ($render['tokenHash'] === $tokenHash && ($renderId === null || $render['renderId'] === $renderId)) {
                return $render['document'];
            }
        }
        return null;
    }
}

/**
 * @param list<float> $seconds Successive monotonic readings.
 * @param null|Closure(PreviewRecord): (PreviewRecord|list<PreviewRecord>) $saved Changes saved records; a list adds records beside one.
 * @return array{service: LivePreviewService, store: LivePreviewTestStore, snapshot: PreviewSnapshot, root: string}
 */
function livePreviewFixture(array $seconds = [], ?Closure $saved = null): array
{
    $fixture = profilePreviewFixture();
    if ($saved !== null) {
        $original = $fixture['snapshot'];
        $records = [];
        foreach ($original->records as $record) {
            $changed = $saved($record);
            array_push($records, ...(is_array($changed) ? $changed : [$changed]));
        }
        $fixture['snapshot'] = new PreviewSnapshot($original->profileId, $original->profileVersion, $original->locales, $records, $original->createdAt, $original->designRegistries, $original->profileChecksum);
    }
    $store = new LivePreviewTestStore();
    $clock = new class implements Clock {
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable('2026-10-12T12:00:00Z');
        }
    };
    $service = new LivePreviewService(
        $fixture['package'],
        $fixture['compiler'],
        static fn(DateTimeImmutable $now): PreviewSnapshot => $fixture['snapshot'],
        $store,
        $clock,
        new SystemRandomSource(),
        $seconds === [] ? null : static function () use (&$seconds): float {
            return array_shift($seconds) ?? 0.0;
        },
    );
    return ['service' => $service, 'store' => $store, 'snapshot' => $fixture['snapshot'], 'root' => $fixture['root']];
}

/** @return array<string, mixed> */
function livePreviewBody(PreviewSnapshot $snapshot, string $id): array
{
    foreach ($snapshot->records as $record) {
        if ($record->id === $id) {
            return $record->body;
        }
    }
    throw new RuntimeException('Live preview fixture record is missing');
}

$tests['live preview draws one unsaved page among the saved site and keeps nothing else'] = static function (): void {
    $live = livePreviewFixture();
    try {
        $body = livePreviewBody($live['snapshot'], '10000000000000000000000000000001');
        $body['title']['en'] = 'Archive of Mist, unsaved';
        $result = $live['service']->render(new LivePreviewRequest('project', '10000000000000000000000000000001', $body, [], 'record', 'en'), str_repeat('5', 32));
        assertSameValue(['/en/projects/archive-of-mist/', 'record', ['record', 'home']], [$result->route, $result->page, $result->pages], 'the record page is drawn first and the home page is offered');
        assertTrueValue(preg_match('#\A/live-previews/[a-f0-9]{64}/en/projects/archive-of-mist/\?render=[a-f0-9]{32}\z#', $result->url()) === 1, 'the page address carries the token and the render');
        $saved = $live['store']->saved[0];
        assertSameValue([hash('sha256', $result->token), 'project:10000000000000000000000000000001'], [$saved['tokenHash'], $saved['recordKey']], 'only the token hash is stored, with the record it shows');
        $document = $saved['document'];
        $html = $document->files['en/projects/archive-of-mist/index.html']['body'] ?? '';
        assertTrueValue(str_contains($html, 'Archive of Mist, unsaved'), 'the page shows the unsaved title');
        assertTrueValue(str_contains($html, '<script src="../../../_cms/live-bridge.js?v=' . AdminAssets::version() . '" defer></script></head>'), 'the bridge joins the head with a mount-independent address');
        assertTrueValue(str_contains($html, '<h1 class="cms-type-title" data-cms-field="title">Archive of Mist, unsaved</h1>'), 'the live page names the fields of the edited record');
        $kept = array_values(array_filter(array_keys($document->files), static fn(string $path): bool => !str_starts_with($path, 'search/')));
        sort($kept);
        assertSameValue(['assets/composition.css', 'assets/design.css', 'assets/media-focal.css', 'en/projects/archive-of-mist/index.html'], $kept, 'only the page and its generated styles are kept');
        assertTrueValue($document->media !== [] && array_filter(array_keys($document->media), static fn(string $path): bool => !str_starts_with($path, 'media/')) === [], 'media are named by their public paths and read from verified sources');
        assertSameValue(false, $result->slow, 'a quick render keeps automatic updates');
        assertSameValue([['record' => '10000000000000000000000000000002', 'type' => 'project', 'title' => 'Taller de llum', 'reason' => 'missing']], $result->left, 'an unfinished draft is left out and named, so it never blocks the page');
        $home = $live['service']->render(new LivePreviewRequest('project', '10000000000000000000000000000001', $body, [], 'home', 'ca'), str_repeat('5', 32), $result->token);
        assertSameValue(['/ca/', 'home', $result->token], [$home->route, $home->page, $home->token], 'the home page in the chosen language keeps the workspace token');
        $foreign = $live['service']->render(new LivePreviewRequest('project', '10000000000000000000000000000001', $body, [], 'home', 'ca'), str_repeat('6', 32), $result->token);
        assertTrueValue($foreign->token !== $result->token, 'another session never adopts a token');
        assertSameValue($html, $live['service']->document($result->token, $result->renderId)?->files['en/projects/archive-of-mist/index.html']['body'], 'an earlier render stays addressable');
        assertSameValue(null, $live['service']->document('not-a-token'), 'malformed tokens find nothing');
    } finally {
        staticCompilerRemoveTree($live['root']);
    }
};

$tests['live preview shows a draft or new record as published and reports what blocks it'] = static function (): void {
    $live = livePreviewFixture([10.0, 14.0]);
    try {
        $body = livePreviewBody($live['snapshot'], '10000000000000000000000000000001');
        $body['slug'] = ['ca' => 'arxiu-nou', 'es' => 'archivo-nuevo', 'en' => 'new-archive'];
        $result = $live['service']->render(new LivePreviewRequest('project', null, $body, [], 'record', 'en'), str_repeat('5', 32));
        assertSameValue('/en/projects/new-archive/', $result->route, 'an unsaved new record takes a provisional identity and its own page');
        assertSameValue('project:new', $live['store']->saved[0]['recordKey'], 'new records share one workspace key');
        assertSameValue([true, 4000], [$result->slow, $result->elapsedMilliseconds], 'a render over the budget switches the pane to manual updates');
        try {
            $live['service']->render(new LivePreviewRequest('project', '10000000000000000000000000000002', livePreviewBody($live['snapshot'], '10000000000000000000000000000002'), [], 'record', 'en'), str_repeat('5', 32));
            assertTrueValue(false, 'an incomplete record cannot be drawn');
        } catch (LivePreviewFailure $failure) {
            assertSameValue([['field' => 'title', 'locales' => ['en']], ['field' => 'slug', 'locales' => ['en']]], $failure->missing, 'the record\'s empty required fields are reported by identity, in profile order, with the languages they are empty in');
            $text = \Utsuri\PortableCms\Conventional\I18n\Translator::english()->message($failure->reason);
            assertSameValue('To update the preview, fill in Title (English), Slug (English).', $text, 'the reason names each field and the language it is missing in');
        }
        assertSameValue(1, count($live['store']->saved), 'a failed render stores nothing');
    } finally {
        staticCompilerRemoveTree($live['root']);
    }
};

$tests['live preview names empty required fields by the reader\'s labels and only the languages that need them'] = static function (): void {
    $live = livePreviewFixture();
    try {
        $body = livePreviewBody($live['snapshot'], '10000000000000000000000000000001');
        $body['title'] = ['ca' => '', 'es' => '', 'en' => ''];
        $body['slug']['es'] = ' ';
        try {
            $live['service']->render(new LivePreviewRequest('project', '10000000000000000000000000000001', $body, [], 'record', 'en'), str_repeat('5', 32));
            assertTrueValue(false, 'a record with empty required fields cannot be drawn');
        } catch (LivePreviewFailure $failure) {
            assertSameValue([['field' => 'title', 'locales' => ['ca', 'es', 'en']], ['field' => 'slug', 'locales' => ['es']]], $failure->missing, 'blank text counts as empty in each public language');
            assertSameValue('To update the preview, fill in Title, Slug (Español).', \Utsuri\PortableCms\Conventional\I18n\Translator::english()->message($failure->reason), 'a field empty in every language it needs is named alone');
        }
        assertSameValue([], $live['store']->saved, 'nothing is stored');
    } finally {
        staticCompilerRemoveTree($live['root']);
    }
    $profile = \Utsuri\PortableCms\Conventional\Content\ProfilePackage::load(dirname(__DIR__, 2) . '/profiles/reference-studio')->manifest;
    $type = $profile->type('project');
    assertTrueValue($type !== null, 'the reference profile has projects');
    if ($type === null) {
        return;
    }
    $presented = new \Utsuri\PortableCms\Conventional\Content\RecordTypeDefinition($type->id, $type->label, $type->singularLabel, array_map(
        static fn(\Utsuri\PortableCms\Conventional\Content\FieldDefinition $field): \Utsuri\PortableCms\Conventional\Content\FieldDefinition => $field->id !== 'title' ? $field
            : new \Utsuri\PortableCms\Conventional\Content\FieldDefinition($field->id, 'Títol', $field->type, $field->localized, $field->requiredOnDraft, $field->requiredOnPublish, $field->settings, $field->fields, $field->maximumLength, $field->targetType, $field->maximumItems, $field->editorialSection, $field->hint),
        $type->fields,
    ), $type->kind, $type->archetype, $type->renderer, $type->route);
    $named = \Utsuri\PortableCms\Conventional\Preview\LivePreviewMissing::named([['field' => 'title', 'locales' => ['en']], ['field' => 'retired', 'locales' => []]], $presented, $profile, ['ca', 'es', 'en']);
    assertSameValue([['field' => 'title', 'locales' => ['en'], 'label' => 'Títol (English)'], ['field' => 'retired', 'locales' => [], 'label' => 'retired']], $named, 'labels come from the given, presented type and the profile\'s language names');
    assertSameValue('Títol (English)', \Utsuri\PortableCms\Conventional\Preview\LivePreviewMissing::named([['field' => 'title', 'locales' => ['en']]], $presented, $profile, ['ca', 'en'])[0]['label'], 'a language in preparation is not required, so the others are named');
    assertSameValue('Títol', \Utsuri\PortableCms\Conventional\Preview\LivePreviewMissing::named([['field' => 'title', 'locales' => ['en']]], $presented, $profile, ['en'])[0]['label'], 'a site with one public language never names it');
};

$tests['live preview leads to fields Save finds empty and reports anything else as Save does'] = static function (): void {
    $type = \Utsuri\PortableCms\Conventional\Content\ProfilePackage::load(dirname(__DIR__, 2) . '/profiles/reference-studio')->manifest->type('project');
    assertTrueValue($type !== null, 'the reference profile has projects');
    if ($type === null) {
        return;
    }
    $required = new \Utsuri\PortableCms\Conventional\I18n\Message('validation.required_every_language', ['field' => 'Title']);
    $values = ['title' => ['ca' => 'Arxiu', 'es' => '  ', 'en' => '']];
    assertSameValue([['field' => 'title', 'locales' => ['es', 'en']]], \Utsuri\PortableCms\Conventional\Preview\LivePreviewMissing::fromValidation(['title' => $required], $values, $type, ['ca', 'es', 'en']), 'the empty public languages of a localized field are found in the submitted values');
    assertSameValue([['field' => 'title', 'locales' => ['es']]], \Utsuri\PortableCms\Conventional\Preview\LivePreviewMissing::fromValidation(['title' => $required], $values, $type, ['ca', 'es']), 'languages in preparation are not asked for');
    $rich = new \Utsuri\PortableCms\Conventional\I18n\Message('validation.detail_locale', ['field' => 'Title', 'locale' => 'es', 'detail' => new \Utsuri\PortableCms\Conventional\I18n\Message('validation.rich.required')]);
    assertSameValue([['field' => 'title', 'locales' => ['es']]], \Utsuri\PortableCms\Conventional\Preview\LivePreviewMissing::fromValidation(['title' => $rich], [], $type, ['ca', 'es', 'en']), 'a required detail names its own language');
    $tooLong = new \Utsuri\PortableCms\Conventional\I18n\Message('validation.too_long_each_language', ['field' => 'Slug', 'maximum' => '10']);
    assertSameValue([], \Utsuri\PortableCms\Conventional\Preview\LivePreviewMissing::fromValidation(['title' => $required, 'slug' => $tooLong], $values, $type, ['ca', 'es', 'en']), 'any other error keeps Save\'s message');
    assertSameValue([], \Utsuri\PortableCms\Conventional\Preview\LivePreviewMissing::fromValidation(['credits.0.name' => $required], [], $type, ['ca']), 'a nested field keeps Save\'s message');
};

/**
 * The home is still a draft, as before anything is published, and the unfinished draft project is
 * completed, still a draft. Its layout may link to an archived article, which drafts cannot show.
 *
 * @return PreviewRecord|list<PreviewRecord>
 */
function livePreviewBuildingSite(PreviewRecord $record, bool $linkArchived = false): PreviewRecord|array
{
    if ($record->typeId === 'home') {
        return new PreviewRecord($record->id, $record->typeId, $record->revisionId, $record->revisionNumber, $record->body, $record->relationships, $record->media, 'draft');
    }
    if ($linkArchived && $record->typeId === 'article') {
        $body = $record->body;
        $body['slug'] = array_map(static fn(string $slug): string => $slug . '-retired', $body['slug']);
        return [$record, new PreviewRecord('30000000000000000000000000000002', 'article', str_repeat('3', 32), 1, $body, $record->relationships, [], 'archived')];
    }
    if ($record->id !== '10000000000000000000000000000002') {
        return $record;
    }
    $body = livePreviewBody(profilePreviewFixture()['snapshot'], '10000000000000000000000000000001');
    $body['title'] = ['ca' => 'Taller de llum', 'es' => 'Taller de luz', 'en' => 'Workshop of Light'];
    $body['slug'] = ['ca' => 'taller-de-llum', 'es' => 'taller-de-luz', 'en' => 'workshop-of-light'];
    $body['related'] = [];
    $body['featured'] = false;
    if ($linkArchived) {
        $body['layout']['formatVersion'] = 2;
        $body['layout']['rows'][0]['columns'][0]['content']['link'] = ['typeId' => 'article', 'recordId' => '30000000000000000000000000000002'];
    }
    return new PreviewRecord($record->id, $record->typeId, $record->revisionId, $record->revisionNumber, $body, ['lead' => ['40000000000000000000000000000001'], 'disciplines' => ['80000000000000000000000000000001']], $record->media, 'draft');
}

$tests['live preview draws the website as it is being built, drafts included'] = static function (): void {
    $live = livePreviewFixture([], static fn(PreviewRecord $record): PreviewRecord|array => livePreviewBuildingSite($record));
    try {
        $body = livePreviewBody($live['snapshot'], '10000000000000000000000000000001');
        $body['title']['en'] = 'Archive of Mist, before launch';
        $result = $live['service']->render(new LivePreviewRequest('project', '10000000000000000000000000000001', $body, ['lead' => ['40000000000000000000000000000001'], 'related' => ['10000000000000000000000000000002'], 'disciplines' => ['80000000000000000000000000000001']], 'record', 'en'), str_repeat('5', 32));
        assertSameValue(['/en/projects/archive-of-mist/', []], [$result->route, $result->left], 'the page is drawn with every draft and leaves nothing out');
        $html = $live['store']->saved[0]['document']->files['en/projects/archive-of-mist/index.html']['body'] ?? '';
        assertTrueValue(str_contains($html, 'Archive of Mist, before launch') && str_contains($html, 'data-cms-field="title"'), 'the page shows the unsaved values with field marks');
        assertTrueValue(str_contains($html, 'Workshop of Light'), 'a draft the record points to is drawn');
        $home = $live['service']->render(new LivePreviewRequest('project', '10000000000000000000000000000001', $body, [], 'home', 'en'), str_repeat('5', 32), $result->token);
        assertSameValue(['/en/', []], [$home->route, $home->left], 'a draft home is drawn too');
    } finally {
        staticCompilerRemoveTree($live['root']);
    }
};

$tests['live preview leaves out and names a draft the build fails with, and reports the record\'s own problems'] = static function (): void {
    $live = livePreviewFixture([], static fn(PreviewRecord $record): PreviewRecord|array => livePreviewBuildingSite($record, true));
    try {
        $body = livePreviewBody($live['snapshot'], '10000000000000000000000000000001');
        $body['related'] = ['10000000000000000000000000000002'];
        $result = $live['service']->render(new LivePreviewRequest('project', '10000000000000000000000000000001', $body, ['lead' => ['40000000000000000000000000000001'], 'related' => ['10000000000000000000000000000002'], 'disciplines' => ['80000000000000000000000000000001']], 'record', 'en'), str_repeat('5', 32));
        assertSameValue([['record' => '10000000000000000000000000000002', 'type' => 'project', 'title' => 'Taller de llum', 'reason' => 'invalid']], $result->left, 'the draft that links to an archived article is found, though the failure names no record');
        $html = $live['store']->saved[0]['document']->files['en/projects/archive-of-mist/index.html']['body'] ?? '';
        assertTrueValue(str_contains($html, 'Archive of Mist') && !str_contains($html, 'Workshop of Light'), 'the rest of the site is drawn without it');
        $body['layout']['formatVersion'] = 2;
        $body['layout']['rows'][0]['columns'][0]['content']['link'] = ['typeId' => 'article', 'recordId' => '30000000000000000000000000000002'];
        try {
            $live['service']->render(new LivePreviewRequest('project', '10000000000000000000000000000001', $body, ['lead' => ['40000000000000000000000000000001'], 'related' => ['10000000000000000000000000000002'], 'disciplines' => ['80000000000000000000000000000001']], 'record', 'en'), str_repeat('5', 32));
            assertTrueValue(false, 'the edited record is never left out');
        } catch (LivePreviewFailure $failure) {
            assertSameValue([], $failure->missing, 'its problem is reported as the build reports it');
            assertSameValue(1, count($live['store']->saved), 'a failed render stores nothing');
        }
    } finally {
        staticCompilerRemoveTree($live['root']);
    }
};
$tests['live preview leaves out a draft the profile cannot draw when the failure names only a page'] = static function (): void {
    $live = livePreviewFixture([], static function (PreviewRecord $record): PreviewRecord|array {
        $record = livePreviewBuildingSite($record);
        if ($record instanceof PreviewRecord && $record->id === '10000000000000000000000000000002') {
            // The draft takes the published project's address, so the two pages collide.
            $body = $record->body;
            $body['slug']['en'] = 'archive-of-mist';
            return new PreviewRecord($record->id, $record->typeId, $record->revisionId, $record->revisionNumber, $body, $record->relationships, $record->media, 'draft');
        }
        return $record;
    });
    try {
        $body = livePreviewBody($live['snapshot'], '10000000000000000000000000000001');
        $result = $live['service']->render(new LivePreviewRequest('project', '10000000000000000000000000000001', $body, ['lead' => ['40000000000000000000000000000001'], 'related' => ['10000000000000000000000000000002'], 'disciplines' => ['80000000000000000000000000000001']], 'record', 'en'), str_repeat('5', 32));
        assertSameValue(['/en/projects/archive-of-mist/', ['10000000000000000000000000000002' => 'invalid']], [$result->route, array_column($result->left, 'reason', 'record')], 'the colliding draft is found by drawing without it, and the draft home stays');
    } finally {
        staticCompilerRemoveTree($live['root']);
    }
};

$tests['live preview responses keep the public policy in an opaque sandbox framed only by the CMS'] = static function (): void {
    $response = SecurityHeaders::apply((new Response(200, '<!doctype html>'))->withHeader('content-type', 'text/html; charset=utf-8')->asIsolated(), str_repeat('a', 24));
    $policy = $response->headers()['content-security-policy'][0];
    assertTrueValue(str_starts_with($policy, str_replace("frame-ancestors 'none'", "frame-ancestors 'self'", \Utsuri\PortableCms\Conventional\Compiler\ApachePublicDelivery::CONTENT_SECURITY_POLICY)), 'the public site policy is kept, with framing by the CMS only');
    assertTrueValue(str_contains($policy, '; sandbox allow-scripts allow-popups allow-popups-to-escape-sandbox') && !str_contains($policy, 'allow-same-origin'), 'scripts run in an opaque origin even when opened in a tab');
    assertSameValue(['cross-origin', '*', 'no-store'], [$response->headers()['cross-origin-resource-policy'][0], $response->headers()['access-control-allow-origin'][0], $response->headers()['cache-control'][0]], 'the opaque frame may read the page, which is never cached');
    $asset = SecurityHeaders::apply((new Response(200, 'a'))->withHeader('cache-control', 'private, max-age=600')->asIsolated(), str_repeat('a', 24));
    assertSameValue(['private, max-age=600'], $asset->headers()['cache-control'], 'verified assets keep their workspace caching');
    $admin = SecurityHeaders::apply(new Response(200, 'a'), str_repeat('a', 24));
    assertSameValue(['same-site', false], [$admin->headers()['cross-origin-resource-policy'][0], $admin->hasHeader('access-control-allow-origin')], 'administration responses are unchanged');
};

$tests['field marks appear only on live pages of the edited record and published bytes stay the same'] = static function (): void {
    $fixture = staticCompilerFixture();
    $snapshot = $fixture['snapshot'];
    $record = $snapshot->record('10000000000000000000000000000001');
    assertTrueValue($record !== null, 'the fixture project exists');
    $marks = \Utsuri\PortableCms\Conventional\Compiler\FieldMarks::class;
    assertSameValue(['', '', ' data-cms-field="title"'], [$marks::none()->attribute('title'), $marks::for($snapshot, $record)->attribute('title'), $marks::for($snapshot->live($record->id), $record)->attribute('title')], 'only the live snapshot of this record marks its fields');
    $itemId = str_repeat('a', 32);
    assertSameValue(['', ' data-cms-field="body:3"'], [$marks::for($snapshot, $record)->blockAttribute('body', 3), $marks::for($snapshot->live($record->id), $record)->blockAttribute('body', 3)], 'rich block positions exist only in live pages');
    foreach ([-1, 5000] as $position) {
        try {
            $marks::none()->blockAttribute('body', $position);
            throw new RuntimeException('Invalid rich block position accepted');
        } catch (InvalidArgumentException) {
        }
    }
    assertSameValue(['', ' data-cms-field="credits.' . $itemId . '.name"'], [$marks::for($snapshot, $record)->itemAttribute('credits', $itemId, 'name'), $marks::for($snapshot->live($record->id), $record)->itemAttribute('credits', $itemId, 'name')], 'group children carry stable identities on live pages only');
    foreach ([['credits.nested', $itemId, 'name'], ['credits', '1', 'name'], ['credits', strtoupper($itemId), 'name'], ['credits', $itemId, 'name" onclick="x']] as $parts) {
        try {
            $marks::none()->itemAttribute(...$parts);
            throw new RuntimeException('A group mark accepted a nested path, position or hostile identity');
        } catch (InvalidArgumentException) {
        }
    }
    foreach ([static fn() => $marks::none()->attribute('title" onclick="x'), static fn() => $snapshot->live(str_repeat('9', 32))] as $invalid) {
        try {
            $invalid();
            throw new RuntimeException('A mark named something other than a field, or a record outside the snapshot went live');
        } catch (InvalidArgumentException) {
        }
    }
    $routes = static function (\Utsuri\PortableCms\Conventional\Compiler\FrozenSnapshot $snapshot) use ($fixture): array {
        $html = [];
        foreach ($fixture['package']->siteBuilder()->build($snapshot)->routes as $route) {
            $html[$route->route] = $route->html;
        }
        return $html;
    };
    $published = $routes($snapshot);
    $live = $routes($snapshot->live($record->id));
    assertSameValue([], array_keys(array_filter($published, static fn(string $html): bool => str_contains($html, 'data-cms-field'))), 'published pages carry no field marks');
    assertSameValue($published, array_map(static fn(string $html): string => (string) preg_replace('/ data-cms-field="[^"]*"/', '', $html), $live), 'removing the marks leaves the published bytes');
    $marked = array_keys(array_filter($live, static fn(string $html): bool => str_contains($html, 'data-cms-field')));
    sort($marked);
    assertSameValue(['/ca/projects/arxiu-de-la-boira/', '/en/projects/archive-of-mist/', '/es/projects/archivo-de-la-niebla/'], $marked, 'only the edited record\'s own pages are marked');
    $page = $live['/en/projects/archive-of-mist/'];
    foreach (['<h1 class="cms-type-title" data-cms-field="title">', '<dd data-cms-field="year">', '<section class="studio-composition" aria-label="Project composition" data-cms-field="layout">'] as $expected) {
        assertTrueValue(str_contains($page, $expected), "the project page marks {$expected}");
    }
    assertTrueValue(preg_match('/<dd data-cms-field="credits\.[a-f0-9]{32}\.name">Iris Soler<\/dd>/', $page) === 1, 'Reference Studio marks a rendered credit by identity');
    $article = $snapshot->record('30000000000000000000000000000001');
    assertTrueValue($article !== null, 'the fixture article exists');
    $liveArticle = $routes($snapshot->live($article->id));
    assertSameValue($published, array_map(static fn(string $html): string => (string) preg_replace('/ data-cms-field="[^"]*"/', '', $html), $liveArticle), 'rich row marks also leave every public page byte unchanged');
    assertTrueValue(str_contains($liveArticle['/en/articles/measuring-shade/'] ?? '', '<h2 data-cms-field="body:0">Shade as material</h2>'), 'the heading marks its exact stored row');
    assertTrueValue(str_contains($liveArticle['/en/articles/measuring-shade/'] ?? '', '<p data-cms-field="body:1"><em>Measuring is also a way of listening.</em></p>'), 'the paragraph keeps its semantic marks and its own position');
};

$tests['record form names every field for the live preview'] = static function (): void {
    $profile = \Utsuri\PortableCms\Conventional\Content\ProfileManifest::load(dirname(__DIR__, 2) . '/profiles/reference-studio/profile.json');
    $type = $profile->type('project');
    assertTrueValue($type !== null, 'Reference Studio project type exists');
    $record = new \Utsuri\PortableCms\Conventional\Content\RecordSnapshot(str_repeat('1', 32), 'project', 'draft', str_repeat('2', 32), 1, ['title' => ['ca' => 'Arxiu', 'es' => '', 'en' => '']], new DateTimeImmutable('2026-10-02T08:00:00Z'));
    $html = \Utsuri\PortableCms\Conventional\View\Pages::recordForm(str_repeat('b', 32), $profile, $type, $record->body, $record, chrome: adminTestChrome());
    foreach ($type->fields as $field) {
        if (\Utsuri\PortableCms\Conventional\Content\EditorialForm::supported($field)) {
            assertSameValue(1, substr_count($html, ' data-field="' . $field->id . '" data-field-label="'), "{$field->id} is named once on its outermost element");
        }
    }
    assertTrueValue(str_contains($html, '<fieldset data-field="title" data-field-label="Title" data-field-match="text" class="admin-field" id="field-title">'), 'short text is recognised by its value');
    assertTrueValue(str_contains($html, 'data-field="body" data-field-label="Body" data-field-match="rich"'), 'top-level rich text exposes its mounted editor');
    assertTrueValue(preg_match('/<[a-z]+ data-field="gallery" data-field-label="Gallery" data-field-match="media"/', $html) === 1, 'media are recognised by their images');
};
