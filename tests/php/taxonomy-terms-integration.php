<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Content\ContentService;
use Utsuri\PortableCms\Conventional\Content\MariaDbRecordRepository;
use Utsuri\PortableCms\Conventional\Content\ProfileManifest;
use Utsuri\PortableCms\Conventional\Content\ReadyTogetherConflict;
use Utsuri\PortableCms\Conventional\Content\RecordPermissionDenied;
use Utsuri\PortableCms\Conventional\Content\RecordSnapshot;
use Utsuri\PortableCms\Conventional\Content\ValidationFailure;
use Utsuri\PortableCms\Conventional\Database\MigrationRunner;
use Utsuri\PortableCms\Conventional\Identity\AdministratorBootstrap;
use Utsuri\PortableCms\Conventional\Identity\SessionContext;
use Utsuri\PortableCms\Conventional\Identity\SystemClock;
use Utsuri\PortableCms\Conventional\Identity\SystemRandomSource;
use Utsuri\PortableCms\Conventional\Preview\MariaDbPreviewRepository;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/engine/src/cms/conventional/bootstrap.php';
require_once __DIR__ . '/assertions.php';

// New taxonomy terms become ready with the record that brings them, in its transaction, under its
// permission and actor; a shared term's pending rename stays pending. Disposable database only.
$root = dirname(__DIR__, 2);
$dsn = getenv('CMS_TEST_TERMS_DSN');
if (!is_string($dsn) || $dsn === '') {
    throw new RuntimeException('An isolated empty taxonomy terms database is required');
}
$pdo = new PDO($dsn, 'portable', 'integration-secret', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$paths = glob($root . '/engine/migrations/*.sql');
sort($paths, SORT_STRING);
(new MigrationRunner($pdo))->apply($paths);
$clock = new SystemClock();
$random = new SystemRandomSource();
$actorId = (new AdministratorBootstrap($pdo, $clock, $random))->create('admin@portable.test', 'Terms administrator', 'portable-cms-local');
$actor = static fn(string $role = 'administrator'): SessionContext => new SessionContext('session', 'authenticated', $actorId, 'admin@portable.test', 'Terms administrator', $role, 'token', 'csrf', new DateTimeImmutable('2026-12-01T00:00:00Z'), false);
$document = json_decode((string) file_get_contents($root . '/engine/src/cms/conventional/profile/gate-zero.json'), true, flags: JSON_THROW_ON_ERROR);
$document['locales'] = [['id' => 'en', 'label' => 'English']];
$document['defaultLocale'] = 'en';
$document['taxonomyNamespaces'][0]['workflow'] = 'with_referrer';
$profilePath = (string) tempnam(sys_get_temp_dir(), 'portable-terms-profile-');
file_put_contents($profilePath, json_encode($document, JSON_THROW_ON_ERROR));
$profile = ProfileManifest::load($profilePath);
unlink($profilePath);
$repository = new MariaDbRecordRepository($pdo);
$content = new ContentService($repository, $profile, $clock, $random);
$term = static function (string $label) use ($content, $actorId): RecordSnapshot {
    $term = $content->create('topic', ['label' => ['en' => $label]], $actorId);
    assertTrueValue($term instanceof RecordSnapshot, 'term saves: ' . $label);
    return $term;
};
$article = static function (string $title, array $topics) use ($content, $actorId): RecordSnapshot {
    $article = $content->create('article', ['title' => $title, 'body' => 'Text.', 'topics' => $topics], $actorId);
    assertTrueValue($article instanceof RecordSnapshot, 'article saves: ' . $title);
    return $article;
};
$state = static fn(string $id): array => $pdo->query("SELECT workflow_state, published_revision_id, current_revision_id FROM cms_records WHERE id = '" . $id . "'")->fetch(PDO::FETCH_ASSOC);
$audits = static fn(): int => (int) $pdo->query("SELECT COUNT(*) FROM cms_audit_events WHERE event_type IN ('record_status_changed', 'record_changes_published')")->fetchColumn();

// Ready together: one action, one transaction, one actor.
$new = $term('  Winter   Garden ');
assertSameValue(['en' => 'Winter Garden'], $new->body['label'], 'the stored label is clean');
$entry = $article('Brings a new term', [$new->id]);
$before = $audits();
try {
    $content->workflow()->transition('article', $entry->id, $entry->revisionNumber, 'published', $actor('editor'));
    throw new RuntimeException('an editor marked a record and its term as ready');
} catch (RecordPermissionDenied) {
}
assertSameValue('draft', $state($new->id)['workflow_state'], 'a refused permission writes nothing');
assertSameValue($before, $audits(), 'and audits no change');
$ready = $content->workflow()->transition('article', $entry->id, $entry->revisionNumber, 'published', $actor());
assertTrueValue($ready instanceof RecordSnapshot && $ready->workflowState === 'published', 'the record is ready');
assertSameValue('published', $state($new->id)['workflow_state'], 'its new term is ready');
assertSameValue($state($new->id)['current_revision_id'], $state($new->id)['published_revision_id'], 'with the revision the record refers to');
$events = $pdo->query("SELECT actor_user_id, occurred_at, JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '$.recordId')) AS record_id FROM cms_audit_events WHERE event_type = 'record_status_changed' ORDER BY occurred_at DESC, id LIMIT 2")->fetchAll(PDO::FETCH_ASSOC);
assertSameValue([$entry->id, $new->id], array_values(array_intersect([$entry->id, $new->id], array_column($events, 'record_id'))), 'each is audited');
assertSameValue([$actorId], array_values(array_unique(array_column($events, 'actor_user_id'))), 'by the one person who marked the record');
assertSameValue(1, count(array_unique(array_column($events, 'occurred_at'))), 'at one instant, in one transaction');
$repeat = $content->workflow()->transition('article', $ready->id, $ready->revisionNumber, 'published', $actor());
assertSameValue($ready->revisionNumber, $repeat instanceof RecordSnapshot ? $repeat->revisionNumber : null, 'nothing more happens the second time');

// A published-only selection takes the term with its record, not before.
$previews = new MariaDbPreviewRepository($pdo, $profile->designRegistries);
$later = $term('later room');
$draftEntry = $article('Not ready yet', [$later->id]);
$frozen = static function () use ($previews, $profile): array {
    $states = [];
    foreach ($previews->freezeSnapshot($profile->id, $profile->version, $profile->locales, new DateTimeImmutable('now', new DateTimeZone('UTC')), false)->records as $record) {
        $states[$record->id] = $record->workflowState;
    }
    return $states;
};
assertSameValue('draft', $frozen()[$later->id] ?? null, 'before its record is ready, a release does not take the new term');
assertTrueValue($content->workflow()->transition('article', $draftEntry->id, $draftEntry->revisionNumber, 'published', $actor()) instanceof RecordSnapshot, 'the record becomes ready');
assertSameValue('published', $frozen()[$later->id] ?? null, 'and the next release takes the term with it');

// Only a new term comes along: one that was ready before stays a decision for its own page.
$returned = $term('returned');
$returned = $content->workflow()->transition('topic', $returned->id, $returned->revisionNumber, 'published', $actor());
$returned = $content->workflow()->transition('topic', $returned->id, $returned->revisionNumber, 'draft', $actor());
assertTrueValue($repository->everReady($returned->id) && !$repository->everReady($article('probe', [])->id), 'the audit trail tells a term that was ready before');
$refusedEntry = $article('Refers to a returned term', [$returned->id]);
$before = $audits();
$refused = $content->workflow()->transition('article', $refusedEntry->id, $refusedEntry->revisionNumber, 'published', $actor());
assertTrueValue($refused instanceof ValidationFailure && $refused->errors['topics']->key === 'workflow.relationship', 'the record waits for that term');
assertSameValue('draft', $state($returned->id)['workflow_state'], 'the term is left as it was');
assertSameValue($before, $audits(), 'and nothing is written');

// A shared term's pending rename stays pending; the record uses its ready label.
$shared = $term('1931');
$shared = $content->workflow()->transition('topic', $shared->id, $shared->revisionNumber, 'published', $actor());
$renamed = $content->update('topic', $shared->id, $shared->revisionNumber, ['label' => ['en' => '1931 interiors']], $actorId);
assertTrueValue($renamed instanceof RecordSnapshot && $renamed->hasUnpublishedChanges(), 'the rename waits');
$user = $article('Uses the shared term', [$shared->id]);
assertTrueValue($content->workflow()->transition('article', $user->id, $user->revisionNumber, 'published', $actor()) instanceof RecordSnapshot, 'the record becomes ready');
$after = $repository->find('topic', $shared->id);
assertTrueValue($after !== null && $after->hasUnpublishedChanges(), 'the rename is still pending');
assertSameValue(['en' => '1931'], $repository->published($after)?->body['label'], 'releases keep the ready label');

// The transaction is all or nothing.
$rolled = $term('rolled back');
$rolledEntry = $article('Rolled back', [$rolled->id]);
$before = $audits();
try {
    $repository->atomically(static function () use ($repository, $rolled, $rolledEntry, $profile, $actorId, $random): never {
        $repository->transition($rolled, 'published', bin2hex($random->bytes(16)), $profile->id, $profile->version, $actorId, bin2hex($random->bytes(16)), new DateTimeImmutable());
        throw new ReadyTogetherConflict($rolledEntry);
    });
} catch (ReadyTogetherConflict) {
}
assertSameValue('draft', $state($rolled->id)['workflow_state'], 'a conflict rolls the term back');
assertSameValue($before, $audits(), 'with its audit');
$pdo->beginTransaction();
try {
    $repository->atomically(static fn(): bool => true);
    throw new RuntimeException('a ready-together transaction joined another one');
} catch (PDOException) {
} finally {
    $pdo->rollBack();
}

// Usage and the whole namespace for ranking.
$usage = $repository->termUsage('topic');
assertSameValue(1, $usage[$new->id] ?? null, 'usage counts the records that refer to a term');
assertSameValue(1, $usage[$rolled->id] ?? null, 'usage is per term');
assertSameValue(count($repository->terms('topic', 100)), (int) $pdo->query("SELECT COUNT(*) FROM cms_records WHERE type_id = 'topic'")->fetchColumn(), 'the namespace reads whole within its bound');
assertSameValue(2, count($repository->terms('topic', 1)), 'and says when it passes the bound');
$matches = $content->terms()->matches($profile->type('topic'), 'WINTER garden', 1);
assertSameValue([$new->id], array_map(static fn($match): string => $match->record->id, $matches->matches), 'the database ranks the exact name');
assertSameValue(false, $matches->creatable, 'and offers no twin');
fwrite(STDOUT, "Taxonomy terms MariaDB integration passed.\n");
