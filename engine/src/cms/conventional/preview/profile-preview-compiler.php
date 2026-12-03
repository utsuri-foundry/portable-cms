<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Preview;

use Utsuri\PortableCms\Conventional\Compiler\CompilationRequest;
use Utsuri\PortableCms\Conventional\Compiler\CompilerSource;
use Utsuri\PortableCms\Conventional\Compiler\FilesystemMediaSource;
use Utsuri\PortableCms\Conventional\Compiler\FrozenSnapshot;
use Utsuri\PortableCms\Conventional\Compiler\ProfileBuildFailure;
use Utsuri\PortableCms\Conventional\Compiler\ProfileBuildFailures;
use Utsuri\PortableCms\Conventional\Compiler\ProfileBuildReason;
use Utsuri\PortableCms\Conventional\Compiler\ProfileSiteBuilder;
use Utsuri\PortableCms\Conventional\Compiler\StaticSiteCompiler;
use Utsuri\PortableCms\Conventional\Content\ProfilePackage;
use Utsuri\PortableCms\Conventional\Design\FilesystemFontStore;
use Utsuri\PortableCms\Conventional\JsonSchemaValidator;

final class PreviewPreflightFailure extends \RuntimeException
{
    /**
     * @param list<\Utsuri\PortableCms\Conventional\I18n\Message> $issues
     * @param list<string|null> $links
     */
    public function __construct(public readonly array $issues, public readonly ?string $reference = null, ?\Throwable $previous = null, public readonly ?\DateTimeImmutable $checkedAt = null, public readonly array $links = [])
    {
        parent::__construct('Saved website content needs attention before building.', previous: $previous);
    }
}

/** Adapts a frozen database projection to the ordinary static compiler, not a second renderer. */
final class ProfilePreviewCompiler implements PreparedPreviewCompiler
{
    private readonly ProfileSiteBuilder $builder;

    private ?\Utsuri\PortableCms\Conventional\Compiler\PreparedMedia $preparedMedia = null;

    /**
     * @param null|\Closure(\Throwable): string $report
     * @param string|null $preparedRoot Private storage for verified media and drawn sharing images, kept between builds.
     */
    public function __construct(private readonly ProfilePackage $package, private readonly string $mediaRoot, private readonly string $schemaRoot, private readonly ?\Closure $report = null, private readonly ?string $preparedRoot = null)
    {
        $this->builder = $package->siteBuilder();
    }

    /**
     * Verifies the media a build places and draws its sharing images before the build, while
     * $continue allows, so that a site with thousands of images builds within the worker's
     * budget over several invocations. Returns whether everything is prepared.
     */
    public function prepare(PreviewSnapshot $snapshot, \Closure $continue): bool
    {
        $prepared = $this->preparedMedia();
        if ($prepared === null) {
            return true;
        }
        // Content that cannot build fails here as it would in the build, never as unfinished work.
        try {
            $this->checkRequired($snapshot);
            $frozen = $this->freeze($snapshot);
            $snapshot = self::titles($snapshot);
            return $this->prepareFrozen($frozen, $prepared, $continue);
        } catch (\Throwable $error) {
            throw $this->failure($error, $snapshot);
        }
    }

    /** @param \Closure(): bool $continue */
    private function prepareFrozen(FrozenSnapshot $frozen, \Utsuri\PortableCms\Conventional\Compiler\PreparedMedia $prepared, \Closure $continue): bool
    {
        $source = new FilesystemMediaSource($this->mediaRoot, true, $prepared);
        foreach (self::renditions($frozen) as $rendition) {
            if ($prepared->path($rendition) !== null) {
                continue;
            }
            if (!$continue()) {
                return false;
            }
            $source->prepare($rendition);
        }
        $sharing = $this->sharingProcessor();
        foreach ($this->builder instanceof \Utsuri\PortableCms\Conventional\Compiler\SharingSiteBuilder && $frozen->publicUrlContext !== null ? $this->builder->sharingMediaIds($frozen) : [] as $id) {
            $media = $frozen->media($id);
            if ($media === null || $sharing->cached($media)) {
                continue;
            }
            if (!$continue()) {
                return false;
            }
            $sharing->process($media, $source->file($media));
        }
        return true;
    }

    /**
     * Every rendition of the media a build can publish: those of the records it draws and the website's own.
     * @return array<string, \Utsuri\PortableCms\Conventional\Compiler\FrozenMedia>
     */
    private static function renditions(FrozenSnapshot $frozen): array
    {
        $renditions = [];
        foreach ($frozen->media as $media) {
            $owner = $media->ownerRecordId === null ? null : $frozen->record($media->ownerRecordId);
            if ($owner !== null && !$frozen->includes($owner)) {
                continue;
            }
            foreach ($media->renditions() as $rendition) {
                $renditions[$rendition->checksum] = $rendition;
            }
        }
        return $renditions;
    }

    /**
     * What a failure needs to name records by their titles. Once the content is frozen, the
     * rest of the saved content is not kept in memory beside it while the site is built.
     */
    private static function titles(PreviewSnapshot $snapshot): PreviewSnapshot
    {
        return $snapshot->with(array_map(static fn(PreviewRecord $record): PreviewRecord => new PreviewRecord($record->id, $record->typeId, $record->revisionId, $record->revisionNumber, array_intersect_key($record->body, ['title' => true, 'name' => true, 'label' => true]), [], [], $record->workflowState), $snapshot->records), $snapshot->includeDrafts);
    }

    /** Passes a value on without keeping a reference to it here. */
    private static function handOver(mixed &$value): mixed
    {
        $handed = $value;
        $value = null;
        return $handed;
    }

    private function preparedMedia(): ?\Utsuri\PortableCms\Conventional\Compiler\PreparedMedia
    {
        return $this->preparedRoot === null ? null : $this->preparedMedia ??= new \Utsuri\PortableCms\Conventional\Compiler\PreparedMedia($this->preparedRoot . '/media');
    }

    private function sharingProcessor(): \Utsuri\PortableCms\Conventional\Compiler\ImagickSharingImageProcessor
    {
        return new \Utsuri\PortableCms\Conventional\Compiler\ImagickSharingImageProcessor($this->preparedRoot === null ? null : $this->preparedRoot . '/sharing');
    }

    public function preflight(PreviewSnapshot $snapshot): void
    {
        try {
            $this->checkRequired($snapshot);
            $frozen = $this->freeze($snapshot);
            $snapshot = self::titles($snapshot);
            $site = $this->builder->build($frozen);
            \Utsuri\PortableCms\Conventional\Compiler\MediaPublicationValidation::assertSite($site, $frozen);
            if ($frozen->publishedSlugHistory !== null) {
                if ($site->discovery === null) {
                    throw new \InvalidArgumentException('Published history requires verified route identities');
                }
                $frozen->publishedSlugHistory->redirectsFor($site->discovery, $frozen->profileId, $frozen->defaultLocale);
            }
        } catch (PreviewPreflightFailure|PreviewBuildFailure $error) {
            throw $error;
        } catch (\Throwable $error) {
            $diagnostics = $this->diagnostics($error, $snapshot);
            throw new PreviewPreflightFailure($diagnostics->issues, $diagnostics->reference, $error);
        }
    }

    /**
     * Values the profile requires on publication, checked before building so the reason names the field.
     * Languages in preparation never block: their missing values show the primary language.
     */
    public function checkRequired(PreviewSnapshot $snapshot): void
    {
        $issues = [];
        $links = [];
        foreach ($snapshot->records as $record) {
            if (!$snapshot->includes($record)) {
                continue;
            }
            $type = $this->profile($snapshot)->type($record->typeId);
            if ($type === null) {
                $issues[] = new \Utsuri\PortableCms\Conventional\I18n\Message('preflight.issue.unknown_record_type', ['type' => $record->typeId, 'title' => PreviewDiagnostics::title($record, $this->profile($snapshot))]);
                $links[] = null;
                continue;
            }
            foreach (self::gaps($type, $record, $snapshot) as ['field' => $field, 'locale' => $locale, 'error' => $error]) {
                $reason = $error !== null ? ProfileBuildReason::InvalidContent : ($locale === '' ? ProfileBuildReason::RequiredValue : ProfileBuildReason::MissingTranslation);
                $issues[] = PreviewDiagnostics::cause(new ProfileBuildFailure($reason, $record->id, $record->typeId, fieldId: $field->id, locale: $locale, previous: $error), $snapshot, $this->profile($snapshot));
                $links[] = '/records/' . $type->id . '/' . $record->id;
            }
        }
        foreach (self::missingWording($this->profile($snapshot), $snapshot) as $issue) {
            $issues[] = $issue;
            $links[] = '/settings/wording';
        }
        if ($issues !== []) {
            $error = new PreviewPreflightFailure(array_slice($issues, 0, 100), links: array_slice($links, 0, 100));
            throw new PreviewPreflightFailure($error->issues, $this->report === null ? null : ($this->report)($error), $error, links: $error->links);
        }
    }

    /**
     * Drawn records the required-value check refuses: 'empty' when required values are only
     * missing, 'invalid' when one cannot be read. The live preview leaves such drafts out instead.
     *
     * @return array<string, 'empty'|'invalid'>
     */
    public function incomplete(PreviewSnapshot $snapshot): array
    {
        $profile = $this->profile($snapshot);
        $incomplete = [];
        foreach ($snapshot->records as $record) {
            $type = $snapshot->includes($record) ? $profile->type($record->typeId) : null;
            $gaps = $type === null ? [] : self::gaps($type, $record, $snapshot);
            if ($gaps !== []) {
                $incomplete[$record->id] = array_filter($gaps, static fn(array $gap): bool => $gap['error'] !== null) === [] ? 'empty' : 'invalid';
            }
        }
        return $incomplete;
    }

    /**
     * The values one record still needs before it can be drawn, in profile order: each required
     * field with the public languages it is empty in ('' for an untranslated field).
     *
     * @return list<array{field: string, locales: list<string>}>
     */
    public function missing(PreviewSnapshot $snapshot, string $recordId): array
    {
        $missing = [];
        foreach ($snapshot->records as $record) {
            $type = $record->id === $recordId ? $this->profile($snapshot)->type($record->typeId) : null;
            if ($type === null) {
                continue;
            }
            foreach (self::gaps($type, $record, $snapshot) as ['field' => $field, 'locale' => $locale, 'error' => $error]) {
                if ($error === null) {
                    $missing[$field->id]['field'] = $field->id;
                    $missing[$field->id]['locales'][] = $locale;
                }
            }
        }
        return array_values(array_map(static fn(array $gap): array => ['field' => $gap['field'], 'locales' => array_values(array_filter($gap['locales'], static fn(string $locale): bool => $locale !== ''))], $missing));
    }

    /**
     * Required values a record lacks for publication, one per field and public language. A rich
     * text that cannot be read carries its error instead of counting as empty.
     *
     * @return list<array{field: \Utsuri\PortableCms\Conventional\Content\FieldDefinition, locale: string, error: ?\InvalidArgumentException}>
     */
    private static function gaps(\Utsuri\PortableCms\Conventional\Content\RecordTypeDefinition $type, PreviewRecord $record, PreviewSnapshot $snapshot): array
    {
        $gaps = [];
        foreach ($type->fields as $field) {
            if (!$field->requiredOnPublish) {
                continue;
            }
            foreach ($field->localized ? array_values(array_diff($snapshot->locales, $snapshot->preparationLocales)) : [''] as $locale) {
                $raw = $record->body[$field->id] ?? null;
                $value = $field->localized && is_array($raw) ? ($raw[$locale] ?? null) : $raw;
                $missing = $value === null || $value === [] || (is_string($value) && trim($value) === '');
                if ($field->type === 'rich_text' && is_array($value)) {
                    try {
                        $missing = !\Utsuri\PortableCms\Conventional\Content\RichText::from($value, $field)->hasText();
                    } catch (\InvalidArgumentException $error) {
                        $gaps[] = ['field' => $field, 'locale' => $locale, 'error' => $error];
                        continue;
                    }
                }
                if ($missing) {
                    $gaps[] = ['field' => $field, 'locale' => $locale, 'error' => null];
                }
            }
        }
        return $gaps;
    }

    /**
     * A public language is published only with its site wording complete; the issue names every
     * missing text. Languages in preparation show the primary language's wording instead.
     * @return list<\Utsuri\PortableCms\Conventional\I18n\Message>
     */
    public static function missingWording(\Utsuri\PortableCms\Conventional\Content\ProfileManifest $profile, PreviewSnapshot $snapshot): array
    {
        $wording = self::wording($profile, $snapshot);
        $issues = [];
        foreach (array_values(array_diff($snapshot->locales, $snapshot->preparationLocales)) as $locale) {
            $missing = $wording->missing($profile, $locale);
            if ($missing !== []) {
                $issues[] = new \Utsuri\PortableCms\Conventional\I18n\Message('preflight.issue.wording', ['language' => PreviewDiagnostics::language($profile, $locale), 'keys' => implode(', ', $missing)]);
            }
        }
        return $issues;
    }

    /** The installation's wording as the installed profile reads it, its defaults filling the rest. */
    private static function wording(\Utsuri\PortableCms\Conventional\Content\ProfileManifest $profile, PreviewSnapshot $snapshot): \Utsuri\PortableCms\Conventional\Content\SiteWording
    {
        return \Utsuri\PortableCms\Conventional\Content\SiteWording::stored(['formatVersion' => 1, 'profileId' => $profile->id, 'revision' => 0, 'values' => $snapshot->wording], $profile);
    }

    /** The profile with the languages the installation added, as the snapshot draws them. */
    private function profile(PreviewSnapshot $snapshot): \Utsuri\PortableCms\Conventional\Content\ProfileManifest
    {
        try {
            return $this->package->manifest->carrying($snapshot->locales);
        } catch (\InvalidArgumentException) {
            // Building refuses such a snapshot; explaining why needs only the profile's own languages.
            return $this->package->manifest;
        }
    }

    public function startup(): PreviewStartup
    {
        return new PreviewStartup($this->package->manifest, $this->builder instanceof PreviewStartupRequirements ? $this->builder->requiredSingletons() : []);
    }

    public function compile(PreviewSnapshot $snapshot, string $outputRoot): PreviewBuild
    {
        try {
            $this->checkRequired($snapshot);
            $frozen = $this->freeze($snapshot);
            $snapshot = self::titles($snapshot);
            return $this->compileChecked(self::handOver($frozen), $snapshot->createdAt, $outputRoot);
        } catch (\Throwable $error) {
            throw $this->failure($error, $snapshot);
        }
    }

    /** A build or preparation failure as the worker records it, with its safe diagnostics. */
    private function failure(\Throwable $error, PreviewSnapshot $snapshot): PreviewBuildFailure
    {
        return match (true) {
            $error instanceof PreviewPreflightFailure => new PreviewBuildFailure('preview_content_invalid', false, 'Saved website content needs attention.', $error, new PreviewDiagnostics($error->issues, $error->reference)),
            $error instanceof PreviewBuildFailure => $error,
            default => new PreviewBuildFailure('preview_build_failed', !$error instanceof \InvalidArgumentException, 'Preview build failed.', $error, $this->diagnostics($error, $snapshot)),
        };
    }

    public function diagnostics(\Throwable $error, PreviewSnapshot $snapshot): PreviewDiagnostics
    {
        if ($error instanceof ProfileBuildFailures) {
            $issues = array_map(fn(ProfileBuildFailure $failure): \Utsuri\PortableCms\Conventional\I18n\Message => PreviewDiagnostics::cause($failure, $snapshot, $this->profile($snapshot)), $error->failures);
        } elseif ($error instanceof \Utsuri\PortableCms\Conventional\I18n\InvalidInput) {
            $issues = [$error->text()];
        } else {
            $cause = $error instanceof ProfileBuildFailure ? $error : new ProfileBuildFailure(ProfileBuildReason::ProfileError, previous: $error);
            $issues = [PreviewDiagnostics::cause($cause, $snapshot, $this->profile($snapshot))];
        }
        return new PreviewDiagnostics($issues, $this->report === null ? null : ($this->report)($error));
    }

    private function compileChecked(FrozenSnapshot $frozen, \DateTimeImmutable $createdAt, string $outputRoot): PreviewBuild
    {
        $renditions = array_fill_keys(array_keys(self::renditions($frozen)), true);
        $sharing = $this->sharingProcessor();
        $sharingSources = [];
        foreach ($this->builder instanceof \Utsuri\PortableCms\Conventional\Compiler\SharingSiteBuilder && $frozen->publicUrlContext !== null ? $this->builder->sharingMediaIds($frozen) : [] as $id) {
            $sharingSources[$frozen->media($id)->checksum ?? ''] = true;
        }
        $request = new CompilationRequest($frozen->id, $createdAt, CompilerSource::identity());
        $result = (new StaticSiteCompiler($this->schemaRoot . '/portable-cms-artifact-v1.schema.json', $this->schemaRoot . '/portable-cms-search-v1.schema.json', $sharing, new \Utsuri\PortableCms\Conventional\Compiler\ImagickWebsiteIconProcessor()))->compile(
            $this->package,
            // The compiler alone holds the frozen content, so it is freed once every file is written.
            self::handOver($frozen),
            $this->builder,
            new FilesystemMediaSource($this->mediaRoot, privateDerivatives: true, prepared: $this->preparedMedia()),
            $request,
            $outputRoot,
            new FilesystemFontStore($this->mediaRoot . '/fonts'),
        );
        // What this build no longer uses leaves the prepared storage; the artifact keeps its own links.
        $this->preparedMedia()?->retain($renditions);
        $sharing->retain($sharingSources);
        $artifacts = array_map(static fn(array $file): PreviewArtifact => new PreviewArtifact($file['path'], $file['mime'], $file['byteSize'], $file['sha256']), $result->files);
        $manifestPath = $outputRoot . '/artifact.json';
        $size = filesize($manifestPath);
        $checksum = hash_file('sha256', $manifestPath);
        if (!is_int($size) || !is_string($checksum)) {
            throw new PreviewBuildFailure('preview_manifest_missing', false, 'The static artifact manifest is unavailable.');
        }
        $artifacts[] = new PreviewArtifact('artifact.json', 'application/json', $size, $checksum);
        return new PreviewBuild($artifacts, $result->placed);
    }

    public function freeze(PreviewSnapshot $snapshot): FrozenSnapshot
    {
        if ($snapshot->profileChecksum !== $this->package->checksum) {
            throw new PreviewBuildFailure('preview_profile_changed', false, 'The installed profile changed. Create a new preview.');
        }
        $languages = $snapshot->languages($this->profile($snapshot));
        $records = [];
        $media = [];
        $targetTypes = [];
        foreach ($snapshot->records as $record) {
            $targetTypes[$record->id] = $record->typeId;
        }
        foreach ($snapshot->records as $record) {
            $relations = [];
            $type = $this->profile($snapshot)->type($record->typeId);
            $sourceLocales = $this->profile($snapshot)->locales;
            foreach ($type->fields ?? [] as $definition) {
                if ($definition->type === 'blocks' && $definition->localized && is_array($record->body[$definition->id] ?? null)) {
                    $sourceLocales = array_values(array_unique([...$sourceLocales, ...array_keys($record->body[$definition->id])]));
                }
            }
            $sourceProfile = $this->package->manifest->carrying($sourceLocales);
            foreach ($record->relationships as $fieldId => $targets) {
                $field = null;
                foreach ($type->fields ?? [] as $definition) {
                    if ($definition->id === $fieldId) {
                        $field = $definition;
                    }
                }
                $field ??= $type === null ? null : \Utsuri\PortableCms\Conventional\Content\EditorialControls::nestedDefinition($type, $sourceProfile, $record->body, $fieldId);
                foreach ($targets as $position => $id) {
                    $relations[] = ['fieldId' => $fieldId, 'kind' => $field?->type === 'taxonomy_references' ? 'taxonomy' : 'record', 'targetRecordId' => $id, 'position' => $position, ...($field?->typedReferences() ? ['targetTypeId' => $targetTypes[$id] ?? 'unavailable'] : [])];
                }
            }
            if ($type !== null) {
                $relations = \Utsuri\PortableCms\Conventional\Content\Blocks::relationships($type->fields, $record->body, $languages->record($type, $record->body), $sourceProfile->locales, $languages->locales, $relations);
            }
            $records[] = ['id' => $record->id, 'typeId' => $record->typeId, 'workflowState' => $record->workflowState, 'revisionId' => $record->revisionId, 'revisionNumber' => $record->revisionNumber, 'body' => $type === null ? $record->body : $languages->record($type, $record->body), 'relationships' => $relations];
            foreach ($record->media as $asset) {
                $video = [];
                if (str_starts_with($asset->mime, 'video/')) {
                    $source = new \Utsuri\PortableCms\Conventional\Compiler\FrozenMedia($asset->id, $record->id, 'prepared_video', $asset->mime, $asset->byteSize, $asset->checksum, $asset->width, $asset->height);
                    $path = (new FilesystemMediaSource($this->mediaRoot, privateDerivatives: true))->file($source);
                    $facts = \Utsuri\PortableCms\Conventional\Media\PreencodedVideoProcessor::inspectFile($path, $asset->mime, $asset->byteSize);
                    if ($facts['width'] !== $asset->width || $facts['height'] !== $asset->height) {
                        throw new \InvalidArgumentException('Prepared video geometry changed');
                    }
                    $video = ['durationMilliseconds' => $facts['durationMilliseconds'], 'hasAudio' => $facts['hasAudio']];
                }
                $media[] = ['id' => $asset->id, 'ownerRecordId' => $record->id, ...$video, 'variant' => str_starts_with($asset->mime, 'video/') ? 'prepared_video' : 'display_960_webp', 'mime' => $asset->mime, 'byteSize' => $asset->byteSize, 'sha256' => $asset->checksum, 'width' => $asset->width, 'height' => $asset->height, 'focalPoint' => $asset->focalPoint->document(), 'text' => $languages->mediaText(($asset->text ?? \Utsuri\PortableCms\Conventional\Media\MediaText::from())->document()), 'widths' => array_map(static fn(\Utsuri\PortableCms\Conventional\Media\RasterImageWidth $width): array => $width->document(), $asset->widths)];
            }
        }
        foreach ($snapshot->websiteMedia as $asset) {
            $media[] = ['id' => $asset->id, 'ownerRecordId' => null, 'variant' => 'display_960_webp', 'mime' => $asset->mime, 'byteSize' => $asset->byteSize, 'sha256' => $asset->checksum, 'width' => $asset->width, 'height' => $asset->height, 'focalPoint' => $asset->focalPoint->document(), 'text' => $languages->mediaText(($asset->text ?? \Utsuri\PortableCms\Conventional\Media\MediaText::from())->document()), 'widths' => array_map(static fn(\Utsuri\PortableCms\Conventional\Media\RasterImageWidth $width): array => $width->document(), $asset->widths)];
        }
        $document = [
            'formatVersion' => 1,
            'snapshotId' => str_repeat('0', 32),
            'createdAt' => $snapshot->createdAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'profile' => ['id' => $snapshot->profileId, 'version' => $snapshot->profileVersion, 'packageSha256' => $snapshot->profileChecksum, 'defaultLocale' => $languages->primary, 'locales' => $languages->locales],
            'records' => $records,
            'media' => $media,
        ];
        if ($snapshot->includeDrafts) {
            $document['includeDrafts'] = true;
        }
        if ($snapshot->websiteIdentity !== null) {
            $document['websiteIdentity'] = $snapshot->websiteIdentity->document();
        }
        if ($languages->preparation !== []) {
            $document['preparationLocales'] = $languages->preparation;
        }
        if ($this->profile($snapshot)->wording !== []) {
            $document['wording'] = $languages->wording(self::wording($this->profile($snapshot), $snapshot)->entries($this->profile($snapshot), $languages->locales));
        }
        if ($snapshot->designRegistries !== null) {
            $document['designRegistries'] = $snapshot->designRegistries->document();
        }
        if ($snapshot->publicUrlContext !== null) {
            $document['publicUrlContext'] = $snapshot->publicUrlContext->document();
        }
        if ($snapshot->publishedSlugHistory !== null) {
            $document['publishedSlugHistory'] = $snapshot->publishedSlugHistory->document();
        }
        $document['snapshotId'] = substr(hash('sha256', json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 32);
        $schema = file_get_contents($this->schemaRoot . '/portable-cms-snapshot-v1.schema.json');
        if (!is_string($schema)) {
            throw new \RuntimeException('Preview snapshot schema is unavailable');
        }
        $json = json_encode($document, JSON_THROW_ON_ERROR);
        if (strlen($json) > PreviewCapacity::SNAPSHOT_BYTES) {
            throw new PreviewPreflightFailure([new \Utsuri\PortableCms\Conventional\I18n\Message('preflight.issue.capacity')]);
        }
        JsonSchemaValidator::validateSnapshotDocument($document, $json, $schema);
        unset($json);
        // Validation's decoded copy is gone: hand its memory back before the site is drawn.
        gc_mem_caches();
        return FrozenSnapshot::fromDocument($document, $this->package);
    }
}
