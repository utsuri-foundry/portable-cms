<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Compiler\PublicUrlContext;
use Utsuri\PortableCms\Conventional\Content\ProfilePackage;
use Utsuri\PortableCms\Conventional\Export\ChunkedPackageService;
use Utsuri\PortableCms\Conventional\Export\ExportBudget;
use Utsuri\PortableCms\Conventional\Identity\SessionContext;
use Utsuri\PortableCms\Conventional\Identity\SystemClock;
use Utsuri\PortableCms\Conventional\Identity\SystemRandomSource;
use Utsuri\PortableCms\Conventional\Import\ContentImportService;
use Utsuri\PortableCms\Conventional\Import\ImportMediaTransfer;
use Utsuri\PortableCms\Conventional\Import\ImportRejected;
use Utsuri\PortableCms\Conventional\Import\MariaDbImportRepository;
use Utsuri\PortableCms\Conventional\Media\MariaDbMediaLibrary;
use Utsuri\PortableCms\Conventional\Media\MariaDbUploadRepository;
use Utsuri\PortableCms\Conventional\Preview\FilesystemPreviewStore;
use Utsuri\PortableCms\Conventional\Preview\MariaDbPreviewRepository;
use Utsuri\PortableCms\Conventional\Preview\PreviewJobRunner;
use Utsuri\PortableCms\Conventional\Preview\PreviewService;
use Utsuri\PortableCms\Conventional\Preview\ProfilePreviewCompiler;
use Utsuri\PortableCms\Conventional\Publication\FilesystemPublicationTarget;
use Utsuri\PortableCms\Conventional\Publication\MariaDbPublicationRepository;
use Utsuri\PortableCms\Conventional\Publication\PublicationService;
use Utsuri\PortableCms\Conventional\Restore\FilesystemRestoreStore;
use Utsuri\PortableCms\Conventional\Restore\MariaDbRestoreRepository;
use Utsuri\PortableCms\Conventional\Restore\RestorePlan;
use Utsuri\PortableCms\Conventional\Restore\RestoreRejected;
use Utsuri\PortableCms\Conventional\Restore\RestoreService;
use Utsuri\PortableCms\Conventional\Transfer\OperationLimits;

require_once dirname(__DIR__, 2) . '/engine/src/cms/conventional/bootstrap.php';

/**
 * One operator invocation of the capacity acceptance, in its own PHP process like the CLI tools,
 * so its memory and time are measured alone. Prints one JSON line.
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$phase = $argv[1] ?? '';
$environment = static fn(string $name): string => is_string(getenv($name)) && getenv($name) !== '' ? (string) getenv($name) : throw new RuntimeException('Missing ' . $name);
$state = $environment('CMS_TEST_CAPACITY_STATE_ROOT');
$root = dirname(__DIR__, 2);
$migrations = glob($root . '/engine/migrations/*.sql') ?: throw new RuntimeException('Migrations missing');
sort($migrations, SORT_STRING);
$connect = static fn(string $name): PDO => new PDO($environment($name), 'portable', 'integration-secret', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$profile = ProfilePackage::load($root . '/profiles/reference-studio');
$clock = new SystemClock();
$random = new SystemRandomSource();
$schema = $root . '/schemas/portable-cms-export-v1.schema.json';
$seconds = (int) (getenv('CMS_TEST_CAPACITY_SECONDS') ?: 120);
$start = hrtime(true);
try {
    $report = match ($phase) {
        'export' => (new ChunkedPackageService($connect('CMS_TEST_CAPACITY_SOURCE_DSN'), $profile, new FilesystemRestoreStore($state . '/source', $clock, $seconds), new FilesystemRestoreStore($state . '/package', $clock, $seconds), $clock, $random))
            ->run($environment('CMS_TEST_CAPACITY_SOURCE_ACTOR'), 64, 25032, new ExportBudget($clock, $seconds)),
        'restore-dry-run', 'restore' => (static function () use ($phase, $state, $clock, $random, $profile, $schema, $connect, $environment, $migrations, $seconds): array {
            // As the portable restore operator does: every budget starts with the invocation.
            $budget = new ExportBudget($clock, $seconds);
            $package = new FilesystemRestoreStore($state . '/package', $clock, $seconds);
            $destination = new FilesystemRestoreStore($state . '/destination', $clock, $seconds);
            $input = $package->load($schema);
            $plan = new RestorePlan($input->export, $input->sha256, $profile, $clock, $random);
            $service = new RestoreService(new MariaDbRestoreRepository($connect('CMS_TEST_CAPACITY_DESTINATION_DSN'), $migrations), $destination, $clock);
            $actor = $environment('CMS_TEST_CAPACITY_DESTINATION_ACTOR');
            return $phase === 'restore' ? $service->complete($plan, $package, $actor, $input->sha256, 64, 25032, $budget) : $service->dryRun($plan, $package, $actor);
        })(),
        'import-dry-run', 'import' => (static function () use ($phase, $state, $clock, $random, $profile, $schema, $connect, $environment, $migrations, $seconds): array {
            $pdo = $connect('CMS_TEST_CAPACITY_IMPORT_DSN');
            $repository = new MariaDbImportRepository($pdo, hash('sha256', $state . '/import'), $profile->manifest->designRegistries, $migrations);
            $service = new ContentImportService($repository, $profile, new ImportMediaTransfer(new MariaDbUploadRepository($pdo), $state . '/import', $clock, $random, new MariaDbMediaLibrary($pdo)), $clock, $random, true);
            $package = new FilesystemRestoreStore($state . '/package', $clock, $seconds);
            $input = $package->load($schema);
            $actor = $environment('CMS_TEST_CAPACITY_IMPORT_ACTOR');
            if ($phase === 'import-dry-run') {
                $plan = $service->dryRun($input, $package, 'capacity-study', $actor);
                $actions = [];
                foreach ([...$plan->records, ...$plan->media] as $item) {
                    $actions[$item->action] = ($actions[$item->action] ?? 0) + 1;
                }
                return ['status' => 'planned', 'planSha256' => $plan->sha256, 'actions' => $actions, 'reportBytes' => strlen(json_encode($plan->report() + ['planSha256' => $plan->sha256], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))];
            }
            $result = $service->apply($input, $package, 'capacity-study', $actor, $environment('CMS_TEST_CAPACITY_PLAN'), null, (int) (getenv('CMS_TEST_CAPACITY_MEDIA') ?: 1024));
            return array_intersect_key($result, array_flip(['status', 'transferredMedia', 'updatedMedia', 'remainingMedia', 'skippedItems']));
        })(),
        'preview', 'preview-build', 'publish-approve', 'publish' => (static function () use ($phase, $state, $clock, $random, $profile, $root, $connect, $environment, $seconds, $start): array {
            // Wired as the CMS wires a published-only website preview and its publication.
            $pdo = $connect('CMS_TEST_CAPACITY_PREVIEW_DSN');
            $actor = $environment('CMS_TEST_CAPACITY_PREVIEW_ACTOR');
            $context = PublicUrlContext::from(['formatVersion' => 1, 'baseUrl' => 'https://studio.example']);
            $compiler = new ProfilePreviewCompiler($profile, $state . '/media', $root . '/schemas', null, $state . '/media/previews/prepared');
            $repository = new MariaDbPreviewRepository($pdo, $profile->manifest->designRegistries, $profile->checksum, $compiler->preflight(...), $context);
            $storage = new FilesystemPreviewStore($state . '/media/previews');
            $previews = new PreviewService($repository, $profile->manifest, $clock, $random, $storage);
            if ($phase === 'preview') {
                try {
                    $queued = $previews->create($actor);
                } catch (\Utsuri\PortableCms\Conventional\Preview\PreviewPreflightFailure $failure) {
                    return ['status' => 'refused', 'reason' => $failure->issues[0]->key ?? ''];
                }
                return ['status' => $queued->status, 'previewId' => $queued->id];
            }
            if ($phase === 'preview-build') {
                $result = (new PreviewJobRunner($repository, $storage, $compiler, $clock, $random))->runOne('capacity');
                $status = $result->previewId === null ? null : $previews->find($result->previewId);
                return ['status' => $status->status ?? 'idle', 'previewId' => $result->previewId, 'errorCode' => $result->errorCode, 'files' => count($status->manifest['artifacts'] ?? [])];
            }
            if (!is_dir($state . '/media/publication')) {
                mkdir($state . '/media/publication', 0700);
            }
            $publication = new PublicationService(
                new MariaDbPublicationRepository($pdo),
                $previews,
                new FilesystemPublicationTarget($state . '/public', $state . '/media/publication', str_repeat('capacity-secret-', 4)),
                $context,
                $profile->manifest->id,
                (string) file_get_contents($root . '/schemas/portable-cms-artifact-v1.schema.json'),
                $clock,
                $random,
            );
            if ($phase === 'publish-approve') {
                $session = new SessionContext('session', 'authenticated', $actor, 'capacity@example.test', 'Capacity', 'administrator', 'token', 'csrf', $clock->now()->modify('+1 hour'), false);
                $release = $publication->approve($environment('CMS_TEST_CAPACITY_PREVIEW_ID'), null, $session);
                return ['status' => $release->status, 'releaseId' => $release->id];
            }
            // As the worker does: up to 256 bounded batches until the invocation's deadline.
            $batches = 0;
            while ($batches < 256 && (hrtime(true) - $start) / 1e9 < $seconds && $publication->runnable()) {
                $publication->runBatch(PublicationService::BATCH_FILES);
                $batches++;
            }
            $head = $publication->head();
            return ['status' => $head->pendingId === null && $head->activeId !== null ? 'published' : 'publishing', 'batches' => $batches];
        })(),
        default => throw new RuntimeException('Unknown capacity phase'),
    };
} catch (RestoreRejected $error) {
    if (!OperationLimits::incomplete($error)) {
        throw $error;
    }
    $report = ['status' => 'incomplete', 'reason' => $error->reason];
} catch (ImportRejected $error) {
    $report = ['status' => 'rejected', 'reason' => $error->reason];
}
$status = is_readable('/proc/self/status') ? (string) file_get_contents('/proc/self/status') : '';
$resident = preg_match('/^VmHWM:\s+([0-9]+) kB$/m', $status, $match) === 1 ? (int) $match[1] * 1024 : 0;
$report = array_intersect_key($report, array_flip(['status', 'reason', 'records', 'revisions', 'media', 'files', 'bytes', 'preparedFiles', 'planSha256', 'actions', 'reportBytes', 'transferredMedia', 'updatedMedia', 'remainingMedia', 'skippedItems', 'issues', 'previewId', 'errorCode', 'releaseId', 'batches']));
fwrite(STDOUT, json_encode($report + ['milliseconds' => round((hrtime(true) - $start) / 1_000_000, 1), 'peakPhpBytes' => memory_get_peak_usage(true), 'peakResidentBytes' => $resident], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
