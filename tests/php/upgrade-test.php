<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Upgrade\MediaBackup;
use Utsuri\PortableCms\Conventional\Upgrade\ProfileManifestChanges;
use Utsuri\PortableCms\Conventional\Upgrade\RuntimeLease;
use Utsuri\PortableCms\Conventional\Upgrade\UpgradeBudget;
use Utsuri\PortableCms\Conventional\Upgrade\UpgradeBundle;
use Utsuri\PortableCms\Conventional\Upgrade\UpgradeFailure;
use Utsuri\PortableCms\Conventional\Upgrade\UpgradeFailureCause;
use Utsuri\PortableCms\Conventional\Upgrade\UpgradeFiles;

require_once __DIR__ . '/restore-fixture.php';

/** @return array<string, mixed> */
function upgradeProfileDocument(): array
{
    return json_decode(\Utsuri\PortableCms\Conventional\Content\ProfileManifest::load(dirname(__DIR__, 2) . '/profiles/reference-studio/profile.json')->definitionJson ?? throw new RuntimeException('Missing expanded profile'), true, 32, JSON_THROW_ON_ERROR);
}

$tests['profile upgrade classification explicitly allows presentation but not validation changes'] = static function (): void {
    $old = upgradeProfileDocument();
    $cases = [
        'version' => static function (array &$new): void {
            $new['version'] = '1.0.1';
        },
        'assets' => static function (array &$new): void {
            $new['assets'][0]['sha256'] = str_repeat('a', 64);
        },
        'renderers' => static function (array &$new): void {
            $new['renderers'][0]['entrypoint'] = 'renderers/new.php';
        },
        'navigation' => static function (array &$new): void {
            $new['navigation'][0]['label'] = 'Selected Works';
        },
        'designRegistries' => static function (array &$new): void {
            ++$new['designRegistries']['typography'][0]['size']['max'];
        },
        'recordTypes/project/label' => static function (array &$new): void {
            $new['recordTypes'][0]['label'] = 'Works';
        },
        'recordTypes/project/fields/title/label' => static function (array &$new): void {
            $new['recordTypes'][0]['fields'][0]['label'] = 'Work title';
        },
        'singletons/home/label' => static function (array &$new): void {
            $new['singletons'][0]['label'] = 'Front page';
        },
        'taxonomyNamespaces/discipline/label' => static function (array &$new): void {
            $new['taxonomyNamespaces'][0]['label'] = 'Topics';
        },
    ];
    foreach ($cases as $path => $change) {
        $new = $old;
        $change($new);
        $classified = ProfileManifestChanges::classify($old, $new);
        assertSameValue([$path], $classified->neutral, 'one explicit neutral path: ' . $path);
        assertSameValue([], $classified->affecting, 'presentation never requires a content mapping: ' . $path);
        assertSameValue([], $classified->affectedTypes(), 'no affected record types: ' . $path);
    }
    $new = $old;
    $new['version'] = '1.0.1';
    ++$new['recordTypes'][0]['fields'][0]['settings']['maximumLength'];
    $classified = ProfileManifestChanges::classify($old, $new);
    assertSameValue(['version'], $classified->neutral, 'mixed releases still list their neutral changes');
    assertSameValue([['path' => 'recordTypes/project/fields/title/settings/maximumLength', 'recordTypes' => ['project']]], $classified->affecting, 'field limits are content-affecting even when relaxed');
    assertSameValue(['project'], $classified->affectedTypes(), 'classification identifies the changed type');
    assertSameValue([], ProfileManifestChanges::classify($old, $old)->affecting, 'same manifest has no content changes');
    assertSameValue([], ProfileManifestChanges::classify(null, null)->neutral, 'no installed package is an unchanged state');
};

$tests['profile upgrade classification keeps new keys and content identities conservative'] = static function (): void {
    $old = upgradeProfileDocument();
    $all = ['about', 'article', 'discipline', 'home', 'landing', 'person', 'project', 'sector', 'site-settings'];
    foreach (['formatVersion', 'compatibility', 'locales', 'defaultLocale', 'capabilities', 'privacy', 'futureContract'] as $key) {
        $new = $old;
        $new[$key] = null;
        $classified = ProfileManifestChanges::classify($old, $new);
        assertSameValue([], $classified->neutral, 'unclassified root changes are not neutral: ' . $key);
        assertSameValue([['path' => $key, 'recordTypes' => $all]], $classified->affecting, 'global changes name every old/new type: ' . $key);
        assertSameValue([$key], $classified->manifestKeys, 'even a newly present null key is a manifest change');
    }
    foreach (['assets', 'navigation', 'renderers'] as $key) {
        $new = $old;
        $new[$key][0]['futureContract'] = true;
        assertSameValue([['path' => $key, 'recordTypes' => $all]], ProfileManifestChanges::classify($old, $new)->affecting, 'new neutral-subtree keys also fail closed');
    }
    $new = $old;
    $new['recordTypes'][0]['futureContract'] = true;
    assertSameValue([['path' => 'recordTypes/project/futureContract', 'recordTypes' => ['project']]], ProfileManifestChanges::classify($old, $new)->affecting, 'unknown type key fails closed');
    $new = $old;
    $new['recordTypes'][0]['fields'][0]['futureContract'] = true;
    assertSameValue(['project'], ProfileManifestChanges::classify($old, $new)->affectedTypes(), 'unknown field keys fail closed');
    $new = $old;
    unset($new['recordTypes'][0]);
    $new['recordTypes'] = array_values($new['recordTypes']);
    assertSameValue([['path' => 'recordTypes/project', 'recordTypes' => ['project']]], ProfileManifestChanges::classify($old, $new)->affecting, 'removing a type retains its affected identity');
    $new = $old;
    $new['recordTypes'][0]['fields'][0]['id'] = 'heading';
    assertSameValue(['project'], ProfileManifestChanges::classify($old, $new)->affectedTypes(), 'renamed fields are model changes');
    $new = $old;
    $new['recordTypes'] = array_reverse($new['recordTypes']);
    assertTrueValue(ProfileManifestChanges::classify($old, $new)->affecting !== [], 'ordering changes are conservative rather than inferred safe');
    assertSameValue($all, ProfileManifestChanges::classify($old, null)->affectedTypes(), 'removing a package affects all installed types');
};

$tests['engine compatibility range updates preserve content only with identical known record contracts'] = static function (): void {
    $old = upgradeProfileDocument();
    $new = $old;
    $new['compatibility']['engine']['minimum'] = '0.3.0';
    $new['compatibility']['engine']['maximumExclusive'] = '0.9.0';
    $classified = ProfileManifestChanges::classify($old, $new);
    assertSameValue(['compatibility'], $classified->neutral, 'an already checked engine range needs no content mapping');
    assertSameValue([], $classified->affecting, 'version declarations cannot rewrite authored data');
    foreach ([['contracts', 'snapshot', 2], ['contracts', 'futureContract', 1], ['engine', 'minimum', 'next'], ['engine', 'futureContract', '0.3.0']] as [$section, $key, $value]) {
        $invalid = $new;
        $invalid['compatibility'][$section][$key] = $value;
        assertTrueValue(ProfileManifestChanges::classify($old, $invalid)->affecting !== [], 'changed contracts and unknown or invalid compatibility facts stay content-affecting');
    }
};

$tests['profile upgrade classification distinguishes nested group labels from their rules'] = static function (): void {
    $old = upgradeProfileDocument();
    $fieldIndex = array_search('credits', array_column($old['recordTypes'][0]['fields'], 'id'), true);
    assertTrueValue(is_int($fieldIndex), 'fixture has a nested group');
    $new = $old;
    $new['recordTypes'][0]['fields'][$fieldIndex]['settings']['fields'][0]['label'] = 'Team role';
    $classified = ProfileManifestChanges::classify($old, $new);
    assertSameValue(['recordTypes/project/fields/credits/settings/fields/role/label'], $classified->neutral, 'nested label changes are presentation');
    assertSameValue([], $classified->affecting, 'nested labels do not map records');
    $new['recordTypes'][0]['fields'][$fieldIndex]['settings']['fields'][0]['requiredOnDraft'] = true;
    assertSameValue(['project'], ProfileManifestChanges::classify($old, $new)->affectedTypes(), 'nested validation changes affect their containing type');
    $bare = $old;
    unset($bare['recordTypes'][0]['fields'][$fieldIndex]['settings']['presentation'], $bare['recordTypes'][0]['fields'][$fieldIndex]['settings']['itemLabel']);
    $new = $bare;
    $new['recordTypes'][0]['fields'][$fieldIndex]['settings']['presentation'] = 'cards';
    $new['recordTypes'][0]['fields'][$fieldIndex]['settings']['itemLabel'] = 'credit';
    $classified = ProfileManifestChanges::classify($bare, $new);
    assertSameValue(['recordTypes/project/fields/credits/settings/itemLabel', 'recordTypes/project/fields/credits/settings/presentation'], $classified->neutral, 'added group presentation settings are presentation');
    assertSameValue([], $classified->affecting, 'group presentation settings do not map records');
    $changed = $new;
    $changed['recordTypes'][0]['fields'][$fieldIndex]['settings']['presentation'] = 'rows';
    $changed['recordTypes'][0]['fields'][$fieldIndex]['settings']['itemLabel'] = 'team member';
    assertSameValue([], ProfileManifestChanges::classify($new, $changed)->affecting, 'changed group presentation settings do not map records');
    ++$changed['recordTypes'][0]['fields'][$fieldIndex]['settings']['maximumItems'];
    $classified = ProfileManifestChanges::classify($new, $changed);
    assertSameValue(['recordTypes/project/fields/credits/settings/itemLabel', 'recordTypes/project/fields/credits/settings/presentation'], $classified->neutral, 'mixed group changes still list their presentation');
    assertSameValue([['path' => 'recordTypes/project/fields/credits/settings/maximumItems', 'recordTypes' => ['project']]], $classified->affecting, 'group limits stay content-affecting');
    $new = $old;
    $new['designRegistries']['typography'][0]['size']['futureUnit'] = 'em';
    assertTrueValue(ProfileManifestChanges::classify($old, $new)->affecting !== [], 'future design controls are not implicitly classified');
    $new = $old;
    $new['designRegistries']['typography'][0]['id'] = 'replacement-role';
    assertTrueValue(ProfileManifestChanges::classify($old, $new)->affecting !== [], 'removing a design identity can invalidate saved roles and requires a mapping');
    $new = $old;
    unset($new['designRegistries']);
    assertTrueValue(ProfileManifestChanges::classify($old, $new)->affecting !== [], 'removing design validation is not just changing a curve');
    $new = $old;
    $new['designRegistries']['typography'][] = [...$old['designRegistries']['typography'][0], 'id' => 'additional-role'];
    assertSameValue(['designRegistries'], ProfileManifestChanges::classify($old, $new)->neutral, 'additional design identities retain every old reference');
};

/** @return string */
function upgradeFilesFixture(): string
{
    $root = sys_get_temp_dir() . '/portable-upgrade-files-' . bin2hex(random_bytes(8));
    mkdir($root, 0700);
    return $root;
}

$tests['upgrade inventories reject symlinks traversal extra files and forged checksums'] = static function (): void {
    $root = upgradeFilesFixture();
    try {
        mkdir($root . '/bundle/private/runtime/engine/src/cms/conventional', 0700, true);
        mkdir($root . '/bundle/private/runtime/tools', 0700);
        file_put_contents($root . '/bundle/private/runtime/engine/src/cms/conventional/bootstrap.php', '<?php // fixture');
        file_put_contents($root . '/bundle/private/runtime/tools/conventional-upgrade.php', '<?php // fixture');
        $files = UpgradeFiles::inventory($root . '/bundle');
        UpgradeFiles::writeJson($root . '/bundle/manifest.json', ['version' => 1, 'engineVersion' => '0.1.0', 'files' => $files]);
        assertSameValue('0.1.0', UpgradeBundle::load($root . '/bundle')->engineVersion, 'manifest pins the engine version');
        assertSameValue([null, null], [UpgradeBundle::load($root . '/bundle')->engineBuild->sourceRevision, UpgradeBundle::load($root . '/bundle')->engineBuild->sourceDirty], 'legacy manifests stay readable without inventing source provenance');
        foreach (['../escape', 'private/../../escape', '/absolute', 'private/link/file'] as $path) {
            if ($path === 'private/link/file') {
                symlink($root, $root . '/bundle/private/link');
            }
            try {
                UpgradeFiles::path($root . '/bundle', $path);
                throw new RuntimeException('Unsafe upgrade path accepted');
            } catch (UpgradeFailure $error) {
                assertTrueValue(in_array($error->codeName, ['unsafe_upgrade_path', 'upgrade_symlink_refused'], true), 'unsafe paths fail closed');
            }
        }
        unlink($root . '/bundle/private/link');
        file_put_contents($root . '/bundle/undeclared.php', '<?php // unwanted');
        try {
            UpgradeBundle::load($root . '/bundle');
            throw new RuntimeException('Undeclared executable accepted');
        } catch (UpgradeFailure $error) {
            assertSameValue('bundle_inventory_mismatch', $error->codeName, 'additional files cannot evade checksum inventory');
        }
        unlink($root . '/bundle/undeclared.php');
        file_put_contents($root . '/bundle/private/runtime/tools/conventional-upgrade.php', '<?php // changed');
        try {
            UpgradeBundle::load($root . '/bundle');
            throw new RuntimeException('Changed bundle file accepted');
        } catch (UpgradeFailure $error) {
            assertSameValue('bundle_inventory_mismatch', $error->codeName, 'each declared byte is checked');
        }
    } finally {
        RestoreTestFixture::remove($root);
    }
};

$tests['runtime leases exclude competing upgrades and reject stale workers without global ownership'] = static function (): void {
    $root = upgradeFilesFixture();
    try {
        mkdir($root . '/upgrade', 0700);
        file_put_contents($root . '/upgrade/runtime.lock', '');
        chmod($root . '/upgrade/runtime.lock', 0600);
        file_put_contents($root . '/cms.json', '{}');
        mkdir($root . '/runtime', 0700);
        UpgradeFiles::writeJson($root . '/upgrade/active.json', ['config' => $root . '/cms.json', 'runtime' => $root . '/runtime']);
        $exclusive = fopen($root . '/upgrade/runtime.lock', 'rb');
        if (!is_resource($exclusive)) {
            throw new RuntimeException('Lock fixture unavailable');
        }
        try {
            flock($exclusive, LOCK_EX);
            try {
                RuntimeLease::acquire($root . '/upgrade');
                throw new RuntimeException('Competing runtime passed exclusive upgrade lease');
            } catch (RuntimeException $error) {
                assertSameValue('installation_busy_retry', $error->getMessage(), 'in-flight upgrade visibly blocks CMS/worker writes');
            }
            flock($exclusive, LOCK_UN);
            $lease = RuntimeLease::guard($root . '/cms.json', $root . '/runtime');
            assertTrueValue($lease instanceof RuntimeLease, 'active worker holds an explicit shared lease');
            assertSameValue(false, flock($exclusive, LOCK_EX | LOCK_NB), 'active runtime excludes an upgrade');
            unset($lease);
            assertSameValue(true, flock($exclusive, LOCK_EX | LOCK_NB), 'release lifetime relinquishes the runtime lease');
            flock($exclusive, LOCK_UN);
            // An interrupted in-place upgrade leaves no lock holder, only its durable marker.
            file_put_contents($root . '/upgrade/' . RuntimeLease::MAINTENANCE, '{}');
            try {
                RuntimeLease::acquire($root . '/upgrade');
                throw new RuntimeException('Runtime passed an unfinished in-place upgrade');
            } catch (RuntimeException $error) {
                assertSameValue('installation_busy_retry', $error->getMessage(), 'the maintenance marker keeps CMS and workers closed');
            }
            assertSameValue(true, flock($exclusive, LOCK_EX | LOCK_NB), 'a refused runtime holds no lease');
            flock($exclusive, LOCK_UN);
            unlink($root . '/upgrade/' . RuntimeLease::MAINTENANCE);
            try {
                RuntimeLease::guard($root . '/cms.json', $root . '/obsolete');
                throw new RuntimeException('Stale worker accepted');
            } catch (RuntimeException $error) {
                assertSameValue('stale_runtime_use_stable_worker_dispatcher', $error->getMessage(), 'stale worker cannot write the retained database');
            }
            assertSameValue(true, flock($exclusive, LOCK_EX | LOCK_NB), 'failed guard releases its lease too');
            flock($exclusive, LOCK_UN);
        } finally {
            fclose($exclusive);
        }
    } finally {
        RestoreTestFixture::remove($root);
    }
};

$tests['CMS root rules keep host lines above the marker and adopt files from before it'] = static function (): void {
    $rules = \Utsuri\PortableCms\Conventional\Upgrade\CmsRootRules::class;
    $handler = "<FilesMatch \".(php|phtml)$\">\n\tSetHandler application/x-lsphp85\n</FilesMatch>\n";
    assertSameValue('', $rules::hostLines(null), 'no file has no host lines');
    assertSameValue('', $rules::hostLines(''), 'an empty file has no host lines');
    assertSameValue('', $rules::hostLines($rules::BUNDLE_RULES), 'a bundle file from before the marker is engine-only');
    assertSameValue('', $rules::hostLines($rules::LAUNCHER_RULES), 'a launcher file from before the marker is engine-only');
    assertSameValue($handler, $rules::hostLines($handler), 'a host file from before the marker is adopted whole');
    assertSameValue($handler, $rules::hostLines(rtrim($handler, "\n")), 'adopted host lines end in one newline');
    $composed = $rules::compose($handler, $rules::LAUNCHER_RULES);
    assertSameValue($handler . $rules::MARKER . "\n" . $rules::LAUNCHER_RULES, $composed, 'host lines, then the marker, then the engine rules');
    assertSameValue($handler, $rules::hostLines($composed), 'the host lines come back out of a composed file');
    assertSameValue($composed, $rules::compose($rules::hostLines($composed), $rules::LAUNCHER_RULES), 'rewriting a composed file is stable');
    assertSameValue($rules::MARKER . "\n" . $rules::LAUNCHER_RULES, $rules::compose($rules::hostLines($rules::compose('', $rules::BUNDLE_RULES)), $rules::LAUNCHER_RULES), 'a bundle file without host lines becomes launcher rules under the marker');
    assertSameValue('application/x-lsphp85', $rules::handler($handler), 'the selected handler is named');
    assertSameValue('application/x-httpd-ea-php83', $rules::handler("AddHandler application/x-httpd-ea-php83 .php .phtml\n"), 'an AddHandler line names its handler too');
    assertSameValue(null, $rules::handler("Options -Indexes\n"), 'no handler without a handler line');
    foreach ([str_repeat('#', 20_000), "Options -Indexes\0\n"] as $refused) {
        try {
            $rules::hostLines($refused);
            throw new RuntimeException('Unsafe host lines accepted');
        } catch (UpgradeFailure $error) {
            assertSameValue('cms_root_host_rules_refused', $error->getMessage(), 'host lines are bounded and plain text');
        }
    }
    $root = sys_get_temp_dir() . '/portable-cms-root-rules-' . bin2hex(random_bytes(8));
    mkdir($root, 0700);
    try {
        assertSameValue(['present' => false, 'marker' => false, 'hostLines' => false, 'handler' => null], $rules::describe($root . '/.htaccess'), 'a missing file is described as absent');
        file_put_contents($root . '/.htaccess', $handler);
        assertSameValue(['present' => true, 'marker' => false, 'hostLines' => true, 'handler' => 'application/x-lsphp85'], $rules::describe($root . '/.htaccess'), 'a host file from before the marker is described with its handler');
        file_put_contents($root . '/.htaccess', $composed);
        assertSameValue(['present' => true, 'marker' => true, 'hostLines' => true, 'handler' => 'application/x-lsphp85'], $rules::describe($root . '/.htaccess'), 'a composed file is described with its marker and handler');
        file_put_contents($root . '/.htaccess', $rules::compose('', $rules::BUNDLE_RULES));
        assertSameValue(['present' => true, 'marker' => true, 'hostLines' => false, 'handler' => null], $rules::describe($root . '/.htaccess'), 'an engine-only file has no host lines');
    } finally {
        RestoreTestFixture::remove($root);
    }
};

$tests['a refused upgrade records its step, a stable code, the exception and where, never data'] = static function (): void {
    $root = dirname(__DIR__, 2);
    try {
        new UpgradeFailureCause('guess', 'code', 'Exception', null, null);
        throw new RuntimeException('Unknown step accepted');
    } catch (InvalidArgumentException $engine) {
        $cause = UpgradeFailureCause::from($engine, 'check_candidate', $root);
        assertSameValue(['check_candidate', 'upgrade_preparation_failed', InvalidArgumentException::class, 'Upgrade step is unknown'], [$cause->step, $cause->code, $cause->exception, $cause->message], 'an engine exception keeps its plain message');
        assertTrueValue(str_starts_with((string) $cause->source, 'engine/src/cms/conventional/upgrade/upgrade-failure-cause.php:'), 'the source is relative to the runtime: ' . $cause->source);
    }
    $outside = UpgradeFailureCause::from(new RuntimeException('Plain words from elsewhere'), 'stage_bundle', '/srv/another-runtime');
    assertSameValue([null, 'upgrade-test.php:' . (__LINE__ - 1)], [$outside->message, $outside->source], 'a message thrown outside the engine is withheld, and a file outside the runtime is named by base name only');
    $pdo = new PDOException('SQLSTATE[23000]: Duplicate entry \'A private title\' for key');
    $pdo->errorInfo = ['23000', 1062, 'Duplicate entry'];
    $database = UpgradeFailureCause::from($pdo, 'migrate_schema', $root);
    assertSameValue(['database_error', null, ['sqlState' => '23000', 'driverCode' => 1062]], [$database->code, $database->message, $database->context], 'a database error keeps its SQLSTATE and driver code, never its message');
    $wrapped = new UpgradeFailure('candidate_revision_invalid', ['recordId' => str_repeat('a', 32), 'revision' => 'older', 'issues' => [['field' => 'films', 'reason' => 'invalid_field_value']]], new LogicException('inner'));
    $document = UpgradeFailureCause::from($wrapped, 'check_candidate', $root)->document();
    assertSameValue(['candidate_revision_invalid', null, 'older', LogicException::class], [$document['code'], $document['message'], $document['context']['revision'], $document['causedBy'][0]['exception']], 'an upgrade refusal keeps its code, context and the class it wraps');
    assertSameValue('json_invalid', UpgradeFailureCause::from(new JsonException('Syntax error'), 'stage_bundle', $root)->code, 'invalid JSON has its own code');
    foreach (['Reference target is unavailable' => true, "Duplicate 'title'" => false, 'Cannot open /usr/home/account/private' => false, 'owner@example.test' => false, str_repeat('word ', 40) => false, '' => false] as $message => $kept) {
        assertSameValue($kept ? $message : null, UpgradeFailureCause::plainMessage($message), 'only short plain words pass: ' . substr($message, 0, 30));
    }
};

$tests['upgrade backups reference write-once media, copy the rest, resume and restore exactly'] = static function (): void {
    $referenced = ['originals/' . str_repeat('a', 32) . '/source', 'derivatives/' . str_repeat('a', 32) . '/' . str_repeat('a', 32) . '-960-webp.webp',
        'fonts/' . str_repeat('b', 64) . '.woff2', 'derivatives/' . str_repeat('c', 32) . '/' . str_repeat('c', 32) . '-480-webp.webp',
        'originals/' . str_repeat('d', 32) . '/source', 'derivatives/' . str_repeat('d', 32) . '/' . str_repeat('d', 32) . '-prepared-video.mp4'];
    $excluded = ['previews/artifacts/' . str_repeat('c', 32) . '/en/index.html', 'previews/prepared/' . str_repeat('e', 64) . '.webp',
        'video-frames/' . str_repeat('e', 32) . '-' . str_repeat('f', 64) . '.webp', 'worker-heartbeat.json'];
    foreach ($referenced as $path) {
        assertTrueValue(MediaBackup::referenced($path), 'write-once media is referenced: ' . $path);
    }
    foreach (['originals/' . str_repeat('a', 32) . '/source.part', 'originals/short/source', 'uploads/' . str_repeat('a', 32) . '/part-000001', 'fonts/pending-' . str_repeat('a', 32),
        'previews/work/' . str_repeat('c', 32) . '-0000000000000000/index.html', 'publication/' . str_repeat('a', 32) . '.json', 'work/job/output.webp', 'derivatives/' . str_repeat('a', 32)] as $path) {
        assertTrueValue(!MediaBackup::referenced($path), 'everything else is copied: ' . $path);
    }
    foreach ($excluded as $path) {
        assertTrueValue(MediaBackup::excluded($path) && !MediaBackup::referenced($path), 'rebuildable caches and content-free files are left out: ' . $path);
    }
    assertTrueValue(!MediaBackup::excluded('publication/journal.json') && !MediaBackup::excluded('previewsx/file'), 'nothing else is left out');
    foreach ([0, 601] as $seconds) {
        try {
            new UpgradeBudget($seconds);
            throw new RuntimeException('Invalid budget accepted');
        } catch (UpgradeFailure $error) {
            assertSameValue('upgrade_budget_invalid', $error->codeName, 'a budget is between one and 600 seconds');
        }
    }
    $root = upgradeFilesFixture();
    try {
        $media = $root . '/media';
        foreach ([...$referenced, 'uploads/' . str_repeat('a', 32) . '/part-000001', 'publication/journal.json', ...$excluded] as $index => $path) {
            if (!is_dir(dirname($media . '/' . $path))) {
                mkdir(dirname($media . '/' . $path), 0700, true);
            }
            file_put_contents($media . '/' . $path, str_repeat((string) $index, 100 + $index));
        }
        mkdir($root . '/backup', 0700);
        $invocations = 0;
        do {
            $elapsed = 0.0;
            // Spent after every file: one file per invocation.
            $budget = new UpgradeBudget(10, static function () use (&$elapsed): float {
                return $elapsed += 11.0;
            });
            $step = MediaBackup::capture($media, $root . '/backup', $budget);
            ++$invocations;
        } while (!$step['complete'] && $invocations < 50);
        assertSameValue([true, 8, 9], [$step['complete'], $step['files'], $invocations], 'the inventory resumes one file per spent invocation, then finds none left; previews, frames and the heartbeat are not listed');
        $totals = MediaBackup::verifyCopies($root . '/backup');
        assertSameValue([8, 6, 2], [$totals['files'], $totals['referencedFiles'], $totals['copiedFiles']], 'two files are copied, six referenced');
        assertSameValue(['journal.json'], array_values(array_diff(scandir($root . '/backup/media/publication') ?: [], ['.', '..'])), 'copies keep their media paths');
        assertTrueValue(MediaBackup::unchanged($media, $root . '/backup'), 'the unchanged tree matches its inventory');
        file_put_contents($media . '/worker-heartbeat.json', 'a later worker run');
        file_put_contents($media . '/' . $excluded[0], 'a rebuilt preview');
        assertTrueValue(MediaBackup::unchanged($media, $root . '/backup'), 'a heartbeat written by a worker or a rebuilt preview is not a change');
        file_put_contents($media . '/publication/journal.json', str_repeat('x', 107));
        assertTrueValue(!MediaBackup::unchanged($media, $root . '/backup'), 'a copied file with other bytes of the same size is a change');
        file_put_contents($media . '/new-file', 'added');
        assertTrueValue(!MediaBackup::unchanged($media, $root . '/backup'), 'an added file is a change');
        MediaBackup::restore($media, $root . '/backup');
        assertSameValue(str_repeat('7', 107), file_get_contents($media . '/publication/journal.json'), 'restore puts a copied file back byte for byte');
        assertSameValue('added', file_get_contents($media . '/new-file'), 'restore leaves files added since in place');
        unlink($media . '/new-file');
        assertTrueValue(MediaBackup::unchanged($media, $root . '/backup'), 'the restored tree matches again');
        rename($media . '/' . $referenced[0], $media . '/' . $referenced[0] . '.away');
        file_put_contents($media . '/publication/journal.json', 'changed again');
        try {
            MediaBackup::restore($media, $root . '/backup');
            throw new RuntimeException('Missing referenced media restored');
        } catch (UpgradeFailure $error) {
            assertSameValue(['backup_media_reference_missing', ['files' => 1]], [$error->codeName, $error->context], 'a missing referenced file refuses the restore');
        }
        assertSameValue('changed again', file_get_contents($media . '/publication/journal.json'), 'a refused restore changes nothing');
        rename($media . '/' . $referenced[0] . '.away', $media . '/' . $referenced[0]);
        file_put_contents($root . '/backup/media/publication/journal.json', str_repeat('y', 107));
        try {
            MediaBackup::verifyCopies($root . '/backup');
            throw new RuntimeException('Changed copy verified');
        } catch (UpgradeFailure $error) {
            assertSameValue('backup_verification_failed', $error->codeName, 'a changed copy fails verification');
        }
        $inventory = $root . '/backup/' . MediaBackup::INVENTORY;
        file_put_contents($inventory, str_replace('"path":"publication/journal.json"', '"path":"../escape"', (string) file_get_contents($inventory)));
        try {
            MediaBackup::restore($media, $root . '/backup');
            throw new RuntimeException('Traversing inventory accepted');
        } catch (UpgradeFailure $error) {
            assertSameValue('unsafe_upgrade_path', $error->codeName, 'an inventory path cannot leave the media tree');
        }
        symlink($root . '/backup', $media . '/linked');
        mkdir($root . '/second', 0700);
        try {
            MediaBackup::capture($media, $root . '/second', UpgradeBudget::unlimited());
            throw new RuntimeException('Symbolic link inventoried');
        } catch (UpgradeFailure $error) {
            assertSameValue('upgrade_symlink_refused', $error->codeName, 'a symbolic link in the media tree is refused, never followed');
        }
    } finally {
        RestoreTestFixture::remove($root);
    }
};
