<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Content\ContentService;
use Utsuri\PortableCms\Conventional\Content\ProfileManifest;
use Utsuri\PortableCms\Conventional\Content\RecordConflict;
use Utsuri\PortableCms\Conventional\Content\RecordLabels;
use Utsuri\PortableCms\Conventional\Content\RecordPermissionDenied;
use Utsuri\PortableCms\Conventional\Content\RecordSnapshot;
use Utsuri\PortableCms\Conventional\Content\RelationshipProjection;
use Utsuri\PortableCms\Conventional\Content\TaxonomyTermAddresses;
use Utsuri\PortableCms\Conventional\Content\TaxonomyTerms;
use Utsuri\PortableCms\Conventional\Content\ValidationFailure;
use Utsuri\PortableCms\Conventional\Http\Request;
use Utsuri\PortableCms\Conventional\I18n\Translator;
use Utsuri\PortableCms\Conventional\Identity\IdentityService;
use Utsuri\PortableCms\Conventional\TextNormalizer;
use Utsuri\PortableCms\Conventional\View\TaxonomyTermNote;

/** Topic pages at /topics/<slug of the label>/, shared by labels with one slug, as a profile would route them. */
final class TermsTestAddresses implements TaxonomyTermAddresses
{
    public function __construct(private readonly bool $redirects = false) {}

    public function taxonomyTermPath(string $typeId, string $recordId, array $body, string $locale): ?string
    {
        $label = $body['label'][$locale] ?? null;
        $slug = is_string($label) ? TextNormalizer::slug(str_replace('&', ' and ', $label)) : '';
        return $typeId !== 'topic' || $slug === '' ? null : '/topics/' . $slug . '/';
    }

    public function taxonomyTermRedirects(string $typeId): bool
    {
        return $this->redirects;
    }
}

/** The gate-zero profile in one language, its topics opting in to becoming ready with their records unless told otherwise. */
function termsTestProfile(string $workflow = 'with_referrer'): ProfileManifest
{
    $document = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/engine/src/cms/conventional/profile/gate-zero.json'), true, flags: JSON_THROW_ON_ERROR);
    $document['locales'] = [['id' => 'en', 'label' => 'English']];
    $document['defaultLocale'] = 'en';
    $document['taxonomyNamespaces'][0]['workflow'] = $workflow;
    $path = (string) tempnam(sys_get_temp_dir(), 'portable-terms-profile-');
    try {
        file_put_contents($path, json_encode($document, JSON_THROW_ON_ERROR));
        return ProfileManifest::load($path);
    } finally {
        unlink($path);
    }
}

/** @return array{repository: MemoryRecordRepository, service: ContentService, profile: ProfileManifest} */
function termsTestService(string $workflow = 'with_referrer', ?TaxonomyTermAddresses $addresses = null): array
{
    $profile = termsTestProfile($workflow);
    $repository = new MemoryRecordRepository();
    $service = new ContentService($repository, $profile, new IdentityTestClock(new DateTimeImmutable('2026-12-01T10:00:00Z')), new IdentityTestRandom(), termAddresses: $addresses === null ? null : static fn(): TaxonomyTermAddresses => $addresses);
    return ['repository' => $repository, 'service' => $service, 'profile' => $profile];
}

function termsTestTerm(ContentService $service, string $label, bool $ready = false): RecordSnapshot
{
    $term = $service->create('topic', ['label' => ['en' => $label]], str_repeat('1', 32));
    assertTrueValue($term instanceof RecordSnapshot, 'test term saves: ' . $label);
    return $ready ? termsTestReady($service, $term) : $term;
}

function termsTestReady(ContentService $service, RecordSnapshot $record): RecordSnapshot
{
    $ready = $service->workflow()->transition($record->typeId, $record->id, $record->revisionNumber, 'published', workflowTestActor());
    assertTrueValue($ready instanceof RecordSnapshot && $ready->workflowState === 'published', 'test record becomes ready: ' . $record->id);
    return $ready;
}

/** @param list<string> $topics */
function termsTestArticle(ContentService $service, string $title, array $topics): RecordSnapshot
{
    $article = $service->create('article', ['title' => $title, 'body' => 'Text.', 'topics' => $topics], str_repeat('1', 32));
    assertTrueValue($article instanceof RecordSnapshot, 'test article saves: ' . $title);
    return $article;
}

$tests['taxonomy labels are stored without stray spaces and compared apart from case and spacing'] = static function (): void {
    assertSameValue('Sunlit Kitchen', TaxonomyTerms::clean("  Sunlit \u{00A0}\t Kitchen\u{3000}"), 'every run of white space is one space, none at the ends');
    assertSameValue(TaxonomyTerms::key('sunlit kitchen'), TaxonomyTerms::key('  Sunlit  KITCHEN '), 'case and spacing do not make another term');
    assertTrueValue(TaxonomyTerms::key('Café') !== TaxonomyTerms::key('cafe'), 'accents still tell labels apart');
    assertTrueValue(TaxonomyTerms::key('dining room') !== TaxonomyTerms::key('diningroom'), 'a space between words is not removed');
    assertSameValue('cafe', TaxonomyTerms::fold('Café!'), 'finding ignores accents and punctuation');
    ['service' => $service] = termsTestService();
    $term = termsTestTerm($service, "  Sunlit \u{00A0} Kitchen ");
    assertSameValue(['en' => 'Sunlit Kitchen'], $term->body['label'], 'a term label is stored clean');
    $article = termsTestArticle($service, '  Two  spaces stay ', []);
    assertSameValue('  Two  spaces stay ', $article->body['title'], 'other records keep their text as written');
};

$tests['taxonomy matches put exact names first, then names that start with the text, with their usage'] = static function (): void {
    ['service' => $service, 'profile' => $profile] = termsTestService();
    $terms = [];
    foreach (['sunlit kitchen', 'kitchen table', 'Kitchen', 'kitchenette', 'Café', 'cafe', 'pantry', 'old kitchen garden'] as $label) {
        $terms[$label] = termsTestTerm($service, $label, true);
    }
    termsTestArticle($service, 'One', [$terms['Kitchen']->id, $terms['kitchenette']->id]);
    termsTestArticle($service, 'Two', [$terms['Kitchen']->id]);
    $type = $profile->type('topic');
    $matches = $service->terms()->matches($type, '  KITCHEN ', 1);
    assertSameValue(['Kitchen', 'kitchen table', 'kitchenette', 'old kitchen garden', 'sunlit kitchen'], array_map(static fn($match): string => $match->label, $matches->matches), 'exact, then starting with it, then a word starting with it, alphabetically');
    assertSameValue([true, false, false, false, false], array_map(static fn($match): bool => $match->exact, $matches->matches), 'only the exact name is marked exact');
    assertSameValue([2, 0, 1, 0, 0], array_map(static fn($match): int => $match->uses, $matches->matches), 'each match says how many records use it');
    assertSameValue($terms['Kitchen']->id, $matches->existing?->id, 'the exact name is the term the text names');
    assertSameValue(false, $matches->creatable, 'an exact name is not offered as a new term');
    $cafe = $service->terms()->matches($type, 'CAFE', 1);
    assertSameValue(['cafe', 'Café'], array_map(static fn($match): string => $match->label, $cafe->matches), 'the same letters without accents come right after the exact name');
    $none = $service->terms()->matches($type, 'winter garden', 1);
    assertSameValue([], $none->matches, 'nothing unrelated is offered');
    assertSameValue(true, $none->creatable, 'a new label can be created');
    $empty = $service->terms()->matches($type, '', 1);
    assertSameValue('Kitchen', $empty->matches[0]->label, 'without text the most used terms come first');
    assertSameValue(false, $empty->creatable, 'no text, nothing to create');
};

$tests['a look-alike offers the existing term by its label or its page, and distinct terms stay distinct'] = static function (): void {
    ['service' => $service, 'profile' => $profile, 'repository' => $repository] = termsTestService(addresses: new TermsTestAddresses());
    foreach (['sunlit kitchen', 'kitchen & garden', 'dining room', 'plan', 'floor-plan', 'Floor Plan'] as $label) {
        termsTestTerm($service, $label, true);
    }
    $type = $profile->type('topic');
    $before = $repository->records;
    $lookalike = $service->terms()->matches($type, '  Sunlit   KITCHEN', 1);
    assertSameValue('sunlit kitchen', $lookalike->matches[0]->label, 'the existing term leads');
    assertSameValue(false, $lookalike->creatable, 'no twin can be created from the field');
    $page = $service->terms()->matches($type, 'Kitchen and Garden', 1);
    assertSameValue('kitchen & garden', RecordLabels::label($page->existing, $profile), 'a label with the same page is the same term');
    assertSameValue('kitchen & garden', $page->matches[0]->label, 'and is offered first, though its label differs');
    assertSameValue(false, $page->matches[0]->exact, 'it is offered as the same page, not as the same name');
    $distinct = $service->terms()->matches($type, 'diningroom', 1);
    assertSameValue(null, $distinct->existing, 'a label with another page is another term');
    assertSameValue(true, $distinct->creatable, 'and can be created');
    $shared = $service->terms()->matches($type, 'floor plan', 1);
    assertSameValue(['Floor Plan', 'floor-plan'], array_map(static fn($match): string => $match->label, $shared->matches), 'existing terms that already share a page both stay on offer');
    assertSameValue($before, $repository->records, 'looking never merges or changes a term');
};

$tests['creating a term from a field attaches it once and reuses an existing one instead of a twin'] = static function (): void {
    $profile = termsTestProfile();
    $state = contentTestApplication(profileOverride: $profile);
    $app = $state['app'];
    $repository = $state['contentRepository'];
    $cookies = authenticatedTestCookies($app);
    $post = static fn(array $form): \Utsuri\PortableCms\Conventional\Http\Response => $app->handle(new Request('POST', '/records/article', contentMutationHeaders(), ['_editorial_end' => '1', '_csrf' => $cookies[IdentityService::CSRF_COOKIE], 'title' => 'Rooms', '_present_topics' => '1', ...$form], $cookies));
    assertSameValue(403, $app->handle(new Request('POST', '/records/article', contentMutationHeaders(), ['_editor_action' => 'term:topics', '_query_topics' => 'winter garden']))->status, 'creating needs a signed-in, same-origin form');
    $created = $post(['_editor_action' => 'term:topics', '_query_topics' => "  Winter \u{00A0} Garden "]);
    assertSameValue(200, $created->status, 'the new term is created and the record stays unsaved');
    $terms = $repository->list('topic', 100);
    assertSameValue(1, count($terms), 'one term');
    assertSameValue(['en' => 'Winter Garden'], $terms[0]->body['label'], 'from the typed text, cleaned');
    assertSameValue('draft', $terms[0]->workflowState, 'a new term is a draft');
    assertSameValue(0, count($repository->list('article', 100)), 'the record itself is not saved by the action');
    assertTrueValue(str_contains($created->body, 'name="topics[]" value="' . $terms[0]->id . '"'), 'the new term is attached');
    assertTrueValue(str_contains($created->body, 'Created the topic “Winter Garden” and added it.'), 'the field says what happened');
    assertTrueValue(str_contains($created->body, 'name="_query_topics" maxlength="100" autocomplete="off" spellcheck="false" value=""'), 'the box is empty for the next term');
    $again = $post(['_editor_action' => 'term:topics', '_query_topics' => 'winter garden', 'topics' => [$terms[0]->id]]);
    assertTrueValue(str_contains($again->body, '“Winter Garden” is already added.'), 'a term already attached is not added twice');
    assertSameValue(1, substr_count($again->body, 'name="topics[]" value="' . $terms[0]->id . '"'), 'it stays attached once');
    $reused = $post(['_editor_action' => 'term:topics', '_query_topics' => 'WINTER  GARDEN']);
    assertTrueValue(str_contains($reused->body, 'Added the existing topic “Winter Garden”.'), 'a look-alike adds the existing term');
    assertTrueValue(str_contains($reused->body, 'name="topics[]" value="' . $terms[0]->id . '"'), 'the existing term is attached');
    assertSameValue(1, count($repository->list('topic', 100)), 'no twin is created');
    $json = $app->handle(new Request('GET', '/records/topic', cookies: $cookies, query: ['_matches' => '1', 'q' => 'winter g']));
    $body = json_decode($json->body, true, flags: JSON_THROW_ON_ERROR);
    assertSameValue('Winter Garden', $body['matches'][0]['label'] ?? null, 'matches while typing come as JSON');
    assertSameValue('Not used yet', $body['matches'][0]['meta'] ?? null, 'with their usage');
    assertSameValue('Create topic “winter g”', $body['create'], 'and what would be created');
    assertSameValue(null, json_decode($app->handle(new Request('GET', '/records/topic', cookies: $cookies, query: ['_matches' => '1', 'q' => 'winter garden']))->body, true, flags: JSON_THROW_ON_ERROR)['create'], 'an exact name offers no Create');
    assertSameValue(303, $app->handle(new Request('GET', '/records/topic', query: ['_matches' => '1', 'q' => 'w']))->status, 'matches need a session');
    $search = $post(['_editor_action' => 'search:topics', '_query_topics' => 'garden']);
    assertTrueValue(str_contains($search->body, 'Used by') || str_contains($search->body, 'Not used yet'), 'the native search shows usage without scripts');
    assertTrueValue(str_contains($search->body, 'value="select:topics:' . $terms[0]->id . '"'), 'and adds with a native button');
    $saved = $post(['topics' => [$terms[0]->id]]);
    assertSameValue(303, $saved->status, 'the record saves with its new term');
    $article = $repository->list('article', 100)[0];
    $detached = $app->handle(new Request('POST', '/records/article/' . $article->id, contentMutationHeaders(), ['_editorial_end' => '1', '_csrf' => $cookies[IdentityService::CSRF_COOKIE], '_revision' => (string) $article->revisionNumber, '_edit_sequence' => (string) $article->editSequence, 'title' => 'Rooms', '_present_topics' => '1', 'topics' => [$terms[0]->id], '_editor_action' => 'remove:topics:' . $terms[0]->id], $cookies));
    assertTrueValue(!str_contains($detached->body, 'name="topics[]" value="' . $terms[0]->id . '"'), 'removing detaches the term from this record');
    assertSameValue(1, count($repository->list('topic', 100)), 'the term itself stays for every other record');
};

$tests['a new term becomes ready with its record in one step, and only a new one'] = static function (): void {
    ['service' => $service, 'repository' => $repository] = termsTestService();
    $new = termsTestTerm($service, 'winter garden');
    $article = termsTestArticle($service, 'New term', [$new->id]);
    try {
        $service->workflow()->transition('article', $article->id, $article->revisionNumber, 'published', workflowTestActor('editor'));
        throw new RuntimeException('an editor marked a record as ready');
    } catch (RecordPermissionDenied) {
    }
    assertSameValue('draft', $repository->records[$new->id]->workflowState, 'a refused permission leaves the term as it was');
    $ready = $service->workflow()->transition('article', $article->id, $article->revisionNumber, 'published', workflowTestActor());
    assertTrueValue($ready instanceof RecordSnapshot && $ready->workflowState === 'published', 'the record is ready');
    assertSameValue('published', $repository->records[$new->id]->workflowState, 'its new term is ready with it');
    assertSameValue($new->body, $repository->published($repository->records[$new->id])?->body, 'with the label the record shows');

    $back = termsTestTerm($service, 'returned', true);
    $back = $service->workflow()->transition('topic', $back->id, $back->revisionNumber, 'draft', workflowTestActor());
    $archived = termsTestTerm($service, 'archived');
    $archived = $service->workflow()->transition('topic', $archived->id, $archived->revisionNumber, 'archived', workflowTestActor());
    $broken = $repository->create(str_repeat('b', 32), str_repeat('c', 32), 'topic', 'gate-zero', '1', ['label' => ['en' => '']], [], str_repeat('1', 32), str_repeat('d', 32), new DateTimeImmutable('2026-12-01T10:00:00Z'));
    foreach (['a term that was ready before' => $back, 'an archived term' => $archived, 'a term without a valid label' => $broken] as $case => $term) {
        assertTrueValue($term instanceof RecordSnapshot, $case . ' exists');
        $other = termsTestArticle($service, 'Refused', []);
        $other = $repository->update('article', $other->id, $other->revisionNumber, str_repeat('e', 32), 'gate-zero', '1', [...$other->body, 'topics' => [$term->id]], [new RelationshipProjection('topics', 'taxonomy', $term->id, 0)], str_repeat('1', 32), str_repeat('f', 32), new DateTimeImmutable('2026-12-01T10:00:00Z'));
        $refused = $service->workflow()->transition('article', $other->id, $other->revisionNumber, 'published', workflowTestActor());
        assertTrueValue($refused instanceof ValidationFailure && $refused->errors['topics']->key === 'workflow.relationship', $case . ' still needs its own page');
        assertSameValue($term->workflowState, $repository->records[$term->id]->workflowState, $case . ' is left as it was');
        assertSameValue('draft', $repository->records[$other->id]->workflowState, 'and so is the record');
    }

    ['service' => $separate, 'repository' => $separateRepository] = termsTestService('separate');
    $term = termsTestTerm($separate, 'winter garden');
    $article = termsTestArticle($separate, 'Separate', [$term->id]);
    $refused = $separate->workflow()->transition('article', $article->id, $article->revisionNumber, 'published', workflowTestActor());
    assertTrueValue($refused instanceof ValidationFailure, 'without the profile option, terms keep their own Ready step');
    assertSameValue('draft', $separateRepository->records[$term->id]->workflowState, 'and are not marked ready');
};

$tests['a shared term with a pending rename lets a record become ready with its ready label'] = static function (): void {
    ['service' => $service, 'repository' => $repository] = termsTestService();
    $shared = termsTestTerm($service, '1931', true);
    $renamed = $service->update('topic', $shared->id, $shared->revisionNumber, ['label' => ['en' => '1931 interiors']], str_repeat('1', 32));
    assertTrueValue($renamed instanceof RecordSnapshot && $renamed->hasUnpublishedChanges(), 'the rename waits as a change');
    $article = termsTestArticle($service, 'Uses the shared term', [$shared->id]);
    $ready = $service->workflow()->transition('article', $article->id, $article->revisionNumber, 'published', workflowTestActor());
    assertTrueValue($ready instanceof RecordSnapshot && $ready->workflowState === 'published', 'the record becomes ready');
    $term = $repository->records[$shared->id];
    assertSameValue(true, $term->hasUnpublishedChanges(), 'the rename stays pending');
    assertSameValue(['en' => '1931'], $repository->published($term)?->body['label'], 'releases keep the ready label');
    $stale = $service->workflow()->transition('article', $article->id, $article->revisionNumber, 'published', workflowTestActor());
    assertTrueValue($stale instanceof RecordConflict, 'an old revision still conflicts');
};

$tests['the rename note says how many records a label changes and what it does to the page'] = static function (): void {
    ['service' => $service, 'profile' => $profile] = termsTestService(addresses: new TermsTestAddresses());
    $type = $profile->type('topic');
    $cafe = termsTestTerm($service, 'cafe', true);
    termsTestTerm($service, 'Café', true);
    $plan = termsTestTerm($service, 'plan', true);
    termsTestTerm($service, 'floor plan', true);
    termsTestArticle($service, 'One', [$cafe->id]);
    termsTestArticle($service, 'Two', [$cafe->id, $plan->id]);
    $t = Translator::english();
    $lines = static fn(RecordSnapshot $term, string $label, bool $redirects = false): array => TaxonomyTermNote::lines(
        (new ContentService(new MemoryRecordRepository(), $profile, new IdentityTestClock(new DateTimeImmutable('2026-12-01T10:00:00Z')), new IdentityTestRandom()))->terms()->renameNote($type, $term, ['label' => ['en' => $label]]),
        $type,
        $profile,
        $t,
    );
    assertSameValue(['Used by 2 entries. A new label changes this topic on all 2 of them.', 'Its page stays at /topics/cafe/.'], TaxonomyTermNote::lines($service->terms()->renameNote($type, $cafe, ['label' => ['en' => 'CAFE']]), $type, $profile, $t), 'a rename that keeps the address');
    assertSameValue(['Used by 1 entry. A new label changes this topic there too.', 'Its page moves from /topics/plan/ to /topics/plans/. The old address will not lead to the new one.'], TaxonomyTermNote::lines($service->terms()->renameNote($type, $plan, ['label' => ['en' => 'plans']]), $type, $profile, $t), 'a rename that moves the address');
    assertSameValue('Its page moves from /topics/cafe/ to /topics/corner-cafe/. /topics/cafe/ stays, for “Café”, which has the same address.', TaxonomyTermNote::lines($service->terms()->renameNote($type, $cafe, ['label' => ['en' => 'corner cafe']]), $type, $profile, $t)[1], 'a rename while other terms keep the old address');
    assertSameValue('Its page moves from /topics/plan/ to /topics/floor-plan/. The old address will not lead to the new one. It joins “floor plan” at /topics/floor-plan/.', TaxonomyTermNote::lines($service->terms()->renameNote($type, $plan, ['label' => ['en' => 'Floor-Plan']]), $type, $profile, $t)[1], 'a rename onto another term\'s page');
    ['service' => $redirecting] = termsTestService(addresses: new TermsTestAddresses(true));
    $moving = termsTestTerm($redirecting, 'atrium', true);
    assertSameValue('Its page moves from /topics/atrium/ to /topics/patio/. The old address will lead to the new one.', TaxonomyTermNote::lines($redirecting->terms()->renameNote($type, $moving, ['label' => ['en' => 'patio']]), $type, $profile, $t)[1], 'a profile that redirects says so');
    $pending = $service->update('topic', $plan->id, $plan->revisionNumber, ['label' => ['en' => 'plans']], str_repeat('1', 32));
    assertTrueValue($pending instanceof RecordSnapshot, 'a pending rename');
    assertSameValue('Entries keep the ready label until these changes are marked as ready here.', TaxonomyTermNote::lines($service->terms()->renameNote($type, $pending, $pending->body), $type, $profile, $t)[1], 'a pending rename says entries keep the ready label');
    assertSameValue(['No entry uses this topic yet.'], $lines($cafe, 'corner'), 'without the profile hook the note says nothing about addresses');
};
