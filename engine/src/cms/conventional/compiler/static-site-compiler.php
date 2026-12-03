<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Compiler;

use Utsuri\PortableCms\Conventional\Content\ProfilePackage;
use Utsuri\PortableCms\Conventional\JsonSchemaValidator;
use Utsuri\PortableCms\Conventional\Preview\PreviewArtifact;

final readonly class StaticCompilation
{
    /**
     * @param array<string, mixed> $manifest
     * @param list<array{path: string, mime: string, byteSize: int, sha256: string, cachePolicy: string}> $files
     * @param array<string, array{int, int, int, int}> $placed Media verified as they were placed: device, inode, size, modification time.
     */
    public function __construct(
        public string $outputRoot,
        public array $manifest,
        public array $files,
        public array $placed = [],
    ) {}
}

final class StaticSiteCompiler
{
    /** @var array<string, int> Each artifact path of the build in progress, by its position before sorting. */
    private array $paths = [];

    /** @var array<string, array{int, int, int, int}> Media linked to verified bytes: device, inode, size and modification time. */
    private array $placed = [];

    public function __construct(
        private readonly string $artifactSchemaPath,
        private readonly string $searchSchemaPath,
        private readonly ?SharingImageProcessor $sharingImageProcessor = null,
        private readonly ?WebsiteIconProcessor $websiteIconProcessor = null,
    ) {
        if (!is_file($artifactSchemaPath) || !is_file($searchSchemaPath)) {
            throw new \InvalidArgumentException('Compiler schemas are unavailable');
        }
    }

    public function compile(
        ProfilePackage $package,
        FrozenSnapshot $snapshot,
        ProfileSiteBuilder $builder,
        FilesystemMediaSource $mediaSource,
        CompilationRequest $request,
        string $outputRoot,
        ?\Utsuri\PortableCms\Conventional\Design\FontStore $fontStore = null,
    ): StaticCompilation {
        self::assertProfile($package, $snapshot);
        $vimeo = VimeoPresentation::enabled($package->manifest, $snapshot);
        foreach ($snapshot->media as $media) {
            if (!str_starts_with($media->mime, 'video/')) {
                continue;
            }
            $facts = \Utsuri\PortableCms\Conventional\Media\PreencodedVideoProcessor::inspectFile($mediaSource->file($media), $media->mime, $media->byteSize);
            if ($facts['width'] !== $media->width || $facts['height'] !== $media->height
                || ($media->durationMilliseconds !== null && ($facts['durationMilliseconds'] !== $media->durationMilliseconds || $facts['hasAudio'] !== $media->hasAudio))) {
                throw new \InvalidArgumentException('Frozen video metadata disagrees with verified bytes');
            }
        }
        if (file_exists($outputRoot) || is_link($outputRoot)) {
            throw new \RuntimeException('Compiler output root must not exist');
        }
        $parent = realpath(dirname($outputRoot));
        if ($parent === false || !is_dir($parent) || is_link(dirname($outputRoot))) {
            throw new \RuntimeException('Compiler output parent is unavailable');
        }
        $targetRoot = $parent . DIRECTORY_SEPARATOR . basename($outputRoot);
        $workingRoot = $targetRoot . '.working-' . $request->releaseId;
        if (file_exists($workingRoot) || is_link($workingRoot)) {
            throw new \RuntimeException('Compiler working root already exists');
        }
        if (!mkdir($workingRoot, 0755)) {
            throw new \RuntimeException('Compiler working root could not be created');
        }

        try {
            $files = [];
            $this->paths = [];
            $this->placed = [];
            // Every reference to a file with a stable name carries this build's version.
            $assetVersion = AssetVersion::of(AssetVersion::content($snapshot), $package->checksum, $request->compiler);
            $sharingImages = [];
            if ($builder instanceof SharingSiteBuilder && $snapshot->publicUrlContext !== null) {
                $selected = $builder->sharingMediaIds($snapshot);
                if (!array_is_list($selected) || count($selected) > 1000 || count(array_unique($selected)) !== count($selected)) {
                    throw new \InvalidArgumentException('Profile sharing media selection is invalid');
                }
                sort($selected, SORT_STRING);
                foreach ($selected as $id) {
                    $source = $snapshot->media($id);
                    if ($source === null || $this->sharingImageProcessor === null) {
                        throw new \InvalidArgumentException('Frozen sharing media or its processor is unavailable');
                    }
                    $output = $this->sharingImageProcessor->process($source, $mediaSource->file($source));
                    if ($output->image->mediaId !== $id || $output->image->sourceSha256 !== $source->checksum) {
                        throw new \InvalidArgumentException('Sharing processor returned a different source identity');
                    }
                    if (!isset($this->paths[$output->image->path])) {
                        $this->writeFile($workingRoot, $output->image->path, $output->bytes, 'image/jpeg', 'immutable', $files);
                    }
                    $image = $output->image;
                    $sharingImages[] = new SharingImage($image->mediaId, $image->sourceSha256, $image->sha256, $image->byteSize, $image->processorVersion, $source->text, $snapshot->defaultLocale);
                    unset($output);
                }
            }
            $icon = null;
            if ($builder instanceof WebsiteIconSiteBuilder && ($iconId = $builder->websiteIconMediaId($snapshot)) !== null) {
                $source = $snapshot->media($iconId);
                if ($source === null || $this->websiteIconProcessor === null) {
                    throw new \InvalidArgumentException('Frozen website icon or its processor is unavailable');
                }
                $output = $this->websiteIconProcessor->process($source, $mediaSource->file($source));
                $icon = $output->icon;
                if ($icon->mediaId !== $iconId || $icon->sourceSha256 !== $source->checksum) {
                    throw new \InvalidArgumentException('Website icon processor returned a different source identity');
                }
                foreach ($icon->files as $file) {
                    $this->writeFile($workingRoot, $file['path'], $output->bytes[$file['size']], 'image/png', 'immutable', $files);
                }
                unset($output);
            }
            $site = match (true) {
                $builder instanceof WebsiteIconSiteBuilder => $builder->buildWithAssets($snapshot, new SharingImages($sharingImages), $icon),
                $builder instanceof SharingSiteBuilder && $snapshot->publicUrlContext !== null => $builder->buildWithSharing($snapshot, new SharingImages($sharingImages)),
                default => $builder->build($snapshot),
            };
            MediaPublicationValidation::assertSite($site, $snapshot);
            if ($snapshot->publicUrlContext?->baseUrl !== $site->discovery?->context?->baseUrl) {
                throw new \InvalidArgumentException('Discovery graph does not identify the frozen public URL context');
            }
            if ($site->discovery !== null) {
                $this->writeFile($workingRoot, 'robots.txt', $site->discovery->robots(), 'text/plain; charset=utf-8', 'route', $files);
                if ($snapshot->publicUrlContext !== null) {
                    $this->writeFile($workingRoot, 'sitemap.xml', $site->discovery->sitemap(), 'application/xml; charset=utf-8', 'route', $files);
                    // The llms.txt Website settings ask for, over the published languages only.
                    $identity = $snapshot->websiteIdentity;
                    $public = array_values(array_diff($snapshot->locales, $snapshot->preparationLocales));
                    usort($public, static fn(string $a, string $b): int => ($b === $snapshot->defaultLocale) <=> ($a === $snapshot->defaultLocale));
                    $llms = $identity?->llmsTxt === null ? null : LlmsTxt::render(
                        $identity->name,
                        $identity->llmsTxt->only($public),
                        $public,
                        $site->discovery,
                        array_combine(array_map(static fn(CompiledRoute $route): string => $route->route, $site->routes), array_map(static fn(CompiledRoute $route): string => $route->html, $site->routes)),
                    );
                    if ($llms !== null) {
                        $this->writeFile($workingRoot, 'llms.txt', $llms, 'text/plain; charset=utf-8', 'route', $files);
                    }
                }
            }
            $speculationRulesPath = null;
            foreach ($vimeo ? VimeoPresentation::assets() : [] as $path => $asset) {
                $this->writeFile($workingRoot, $path, self::versionedText($asset['body'], $path, $asset['mime'], $assetVersion) ?? $asset['body'], $asset['mime'], 'immutable', $files);
            }
            foreach ($package->manifest->assets as $asset) {
                if (\Utsuri\PortableCms\Conventional\Content\SpeculationRules::asset($asset)) {
                    $speculationRulesPath = $asset->path;
                    $this->writeFile($workingRoot, $asset->path, \Utsuri\PortableCms\Conventional\Content\SpeculationRules::compile($package->assetBytes($asset->path, \Utsuri\PortableCms\Conventional\Content\SpeculationRules::MAX_BYTES)), $asset->mime, 'route', $files);
                    continue;
                }
                if (self::versionedText('', $asset->path, $asset->mime, $assetVersion) === null) {
                    $this->copyFile($workingRoot, $asset->path, $package->assetPath($asset->path), $asset->mime, 'immutable', $files);
                    continue;
                }
                $this->writeFile($workingRoot, $asset->path, (string) self::versionedText(self::read($package->assetPath($asset->path)), $asset->path, $asset->mime, $assetVersion), $asset->mime, 'immutable', $files);
            }
            if ($snapshot->designRegistries !== null) {
                $fonts = ArtifactStyles::fonts($package, $snapshot);
                foreach ($fonts['uploads'] as $font) {
                    if ($fontStore === null) {
                        throw new \RuntimeException('Frozen uploaded font source is unavailable');
                    }
                    $path = $font['path'];
                    if (!isset($this->paths[$path])) {
                        $this->copyFile($workingRoot, $path, $fontStore->file($font['sha256'], $font['byteSize']), 'font/woff2', 'immutable', $files);
                    }
                    $copied = $files[$this->paths[$path]];
                    if ($copied['byteSize'] !== $font['byteSize'] || $copied['sha256'] !== $font['sha256']) {
                        throw new \RuntimeException('Copied font differs from its frozen identity');
                    }
                }
                $this->writeFile($workingRoot, 'assets/design.css', AssetVersion::css((string) ArtifactStyles::design($snapshot, $fonts['paths']), 'assets/design.css', $assetVersion), 'text/css; charset=utf-8', 'immutable', $files);
            }
            $compositionCss = ArtifactStyles::composition($package, $snapshot);
            if ($compositionCss !== '') {
                $this->writeFile($workingRoot, 'assets/composition.css', AssetVersion::css($compositionCss, 'assets/composition.css', $assetVersion), 'text/css; charset=utf-8', 'immutable', $files);
            }
            foreach ($site->routes as $route) {
                $this->writeFile(
                    $workingRoot,
                    self::routePath($route->route),
                    AssetVersion::html(VimeoPresentation::document($route->html, $route->route, $vimeo), $route->route, $assetVersion),
                    'text/html; charset=utf-8',
                    'route',
                    $files,
                );
            }
            foreach ($site->searchIndexes as $index) {
                $json = self::json($index->document);
                JsonSchemaValidator::validateSearchDocument($index->document, $json, self::read($this->searchSchemaPath));
                $this->writeFile(
                    $workingRoot,
                    'search/' . $index->locale . '.json',
                    $json,
                    'application/json',
                    'immutable',
                    $files,
                );
            }
            // Every page is written: the rendered pages need not stay in memory while media are placed.
            $discovery = $site->discovery;
            $publicMediaIds = $site->publicMediaIds;
            $siteRedirects = $site->redirects;
            unset($site);
            gc_mem_caches();
            $publicMedia = [];
            $focalPoints = [];
            foreach ($publicMediaIds as $mediaId) {
                $media = $snapshot->media($mediaId);
                if (!$media instanceof FrozenMedia) {
                    throw new \InvalidArgumentException('Profile selected media outside the frozen snapshot');
                }
                if (str_starts_with($media->mime, 'image/')) {
                    $focalPoints[] = $media->focalPoint;
                }
                foreach ($media->renditions() as $rendition) {
                    $path = FilesystemMediaSource::publicPath($rendition);
                    $this->placeMedia($workingRoot, $path, $mediaSource, $rendition, $files);
                    $publicMedia[] = [
                        'mediaId' => $media->id,
                        'variant' => $rendition->variant,
                        'path' => $path,
                        'sha256' => $rendition->checksum,
                    ];
                }
            }
            $this->writeFile($workingRoot, 'assets/media-focal.css', AssetVersion::css(MediaFocalStyle::stylesheet($focalPoints), 'assets/media-focal.css', $assetVersion), 'text/css; charset=utf-8', 'immutable', $files);
            $feed = ContentFeedSnapshot::build($package->manifest, $snapshot);
            if ($feed !== null) {
                foreach ($feed->documents as $path => $json) {
                    $this->writeFile($workingRoot, $feed->directory() . $path, $json, 'application/json', 'immutable', $files);
                }
                foreach ($feed->media as $path => $image) {
                    $this->placeMedia($workingRoot, $path, $mediaSource, $image, $files);
                }
                $this->writeFile($workingRoot, $feed->directory() . 'manifest.json', ContentFeedSnapshot::json($feed->manifest), 'application/json', 'immutable', $files);
            }
            // Every file is written: keep what the manifest names, so the frozen content and the
            // feed's documents are freed before the large manifest is validated.
            [$history, $profileId, $defaultLocale, $context, $snapshotId, $includeDrafts, $preparationLocales, $design] = [$snapshot->publishedSlugHistory, $snapshot->profileId, $snapshot->defaultLocale, $snapshot->publicUrlContext, $snapshot->id, $snapshot->includeDrafts, $snapshot->preparationLocales, $snapshot->designRegistries];
            $feedManifest = $feed?->manifest;
            unset($snapshot, $feed);
            usort($files, static fn(array $left, array $right): int => $left['path'] <=> $right['path']);
            usort($publicMedia, static fn(array $left, array $right): int => $left['path'] <=> $right['path']);
            $redirects = array_map(
                static fn(CompiledRedirect $redirect): array => $redirect->toArray(),
                $siteRedirects,
            );
            if ($history !== null) {
                if ($discovery === null) {
                    throw new \InvalidArgumentException('Published history requires verified route identities');
                }
                foreach ($history->redirectsFor($discovery, $profileId, $defaultLocale) as $redirect) {
                    $redirects[] = $redirect->toArray();
                }
            }
            usort($redirects, static fn(array $left, array $right): int => $left['from'] <=> $right['from']);
            self::assertRedirects($redirects, $files);
            $delivery = null;
            if ($discovery !== null && $context !== null) {
                $rules = ApachePublicDelivery::configuration($context, array_map(static fn(array $redirect): CompiledRedirect => new CompiledRedirect($redirect['from'], $redirect['to'], $redirect['status']), $redirects), $discovery->paths(), $speculationRulesPath, $vimeo);
                $this->writeFile($workingRoot, 'delivery/apache24.conf', $rules, 'text/plain; charset=utf-8', 'route', $files);
                $delivery = ['formatVersion' => 1, 'target' => 'apache24', 'path' => 'delivery/apache24.conf', 'sha256' => hash('sha256', $rules)];
                usort($files, static fn(array $a, array $b): int => $a['path'] <=> $b['path']);
            }
            $manifest = [
                ...($vimeo ? ['frameSources' => [VimeoPresentation::ORIGIN]] : []),
                'formatVersion' => 1,
                'releaseId' => $request->releaseId,
                'snapshotId' => $snapshotId,
                'createdAt' => self::timestamp($request->createdAt),
                'profile' => [
                    'id' => $package->manifest->id,
                    'version' => $package->manifest->version,
                    'sha256' => $package->checksum,
                ],
                'compiler' => $request->compiler->toArray(),
                'searchFormatVersion' => 1,
                'files' => $files,
                'redirects' => $redirects,
                'publicMedia' => $publicMedia,
            ];
            if ($includeDrafts) {
                $manifest['includeDrafts'] = true;
            }
            if ($feedManifest !== null) {
                $manifest['contentFeed'] = $feedManifest;
            }
            if ($preparationLocales !== []) {
                $manifest['preparationLocales'] = $preparationLocales;
            }
            if ($design !== null) {
                $manifest['designRegistries'] = ['revision' => $design->revision(), 'sha256' => $design->checksum()];
            }
            if ($context !== null) {
                $manifest['publicUrlContext'] = [...$context->document(), 'sha256' => $context->checksum()];
            }
            if ($sharingImages !== []) {
                $manifest['sharingImages'] = array_map(static fn(SharingImage $image): array => $image->document(), $sharingImages);
            }
            if ($icon !== null) {
                $manifest['websiteIcon'] = $icon->document();
            }
            if ($discovery !== null) {
                $manifest['routeIdentities'] = $discovery->publicationRoutes();
            }
            if ($delivery !== null) {
                $manifest['delivery'] = $delivery;
            }
            $manifestJson = self::json($manifest);
            gc_mem_caches();
            JsonSchemaValidator::validateArtifactDocument($manifest, $manifestJson, self::read($this->artifactSchemaPath));
            $this->writeUntrackedManifest($workingRoot, $manifestJson);
            $this->verifyFiles($workingRoot, $files);
            if (!rename($workingRoot, $targetRoot)) {
                throw new \RuntimeException('Compiler artifact could not be committed');
            }
            return new StaticCompilation($targetRoot, $manifest, $files, $this->placed);
        } catch (\Throwable $error) {
            self::removeTree($workingRoot);
            throw $error;
        }
    }

    private static function assertProfile(ProfilePackage $package, FrozenSnapshot $snapshot): void
    {
        if (
            $snapshot->profileId !== $package->manifest->id
            || $snapshot->profileVersion !== $package->manifest->version
            || !hash_equals($package->checksum, $snapshot->profileChecksum)
        ) {
            throw new \InvalidArgumentException('Compiler inputs do not identify one profile package');
        }
    }

    /** A stylesheet or module with its references versioned; null for any other file, copied as is. */
    private static function versionedText(string $body, string $path, string $mime, string $version): ?string
    {
        return match (strtolower(explode(';', $mime)[0])) {
            'text/css' => AssetVersion::css($body, $path, $version),
            'text/javascript', 'application/javascript' => AssetVersion::js($body, $path, $version),
            default => null,
        };
    }

    /**
     * @param list<array{path: string, mime: string, byteSize: int, sha256: string, cachePolicy: string}> $files
     */
    private function writeFile(
        string $root,
        string $path,
        string $contents,
        string $mime,
        string $cachePolicy,
        array &$files,
    ): void {
        if ($contents === '') {
            throw new \InvalidArgumentException('Compiler refuses empty artifacts');
        }
        $target = self::target($root, $path);
        $bytes = file_put_contents($target, $contents, LOCK_EX);
        if (!is_int($bytes) || $bytes !== strlen($contents) || !chmod($target, 0644)) {
            throw new \RuntimeException('Compiler artifact could not be written');
        }
        $this->appendFile($files, $path, $mime, $bytes, hash('sha256', $contents), $cachePolicy);
    }

    /**
     * A frozen media rendition, verified against its frozen identity: a prepared rendition is linked
     * without reading it again, any other is read once as it is placed.
     * @param list<array{path: string, mime: string, byteSize: int, sha256: string, cachePolicy: string}> $files
     */
    private function placeMedia(string $root, string $path, FilesystemMediaSource $mediaSource, FrozenMedia $media, array &$files): void
    {
        $target = self::target($root, $path);
        $placed = $mediaSource->place($media, $target);
        // A hard link shares the private derivative's inode: its mode stays the derivative's own.
        if (!$placed['linked'] && !chmod($target, 0644)) {
            throw new \RuntimeException('Compiler artifact could not be copied');
        }
        clearstatcache(true, $target);
        $stat = stat($target);
        if (!is_array($stat) || $stat['size'] !== $placed['byteSize']) {
            throw new \RuntimeException('Compiler copied artifact could not be verified');
        }
        $this->appendFile($files, $path, $media->mime, $placed['byteSize'], $placed['sha256'], 'immutable');
        // A link's other name keeps its verified inode from reuse; a copy is read again when verified.
        if ($placed['linked']) {
            $this->placed[$path] = [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime']];
        }
    }

    /**
     * @param list<array{path: string, mime: string, byteSize: int, sha256: string, cachePolicy: string}> $files
     */
    private function copyFile(
        string $root,
        string $path,
        string $source,
        string $mime,
        string $cachePolicy,
        array &$files,
    ): void {
        $target = self::target($root, $path);
        if (!copy($source, $target) || !chmod($target, 0644)) {
            throw new \RuntimeException('Compiler artifact could not be copied');
        }
        $size = filesize($target);
        $checksum = hash_file('sha256', $target);
        if (!is_int($size) || !is_string($checksum)) {
            throw new \RuntimeException('Compiler copied artifact could not be verified');
        }
        $this->appendFile($files, $path, $mime, $size, $checksum, $cachePolicy);
    }

    /**
     * @param list<array{path: string, mime: string, byteSize: int, sha256: string, cachePolicy: string}> $files
     */
    private function appendFile(
        array &$files,
        string $path,
        string $mime,
        int $bytes,
        string $checksum,
        string $cachePolicy,
    ): void {
        if (isset($this->paths[$path])) {
            throw new \InvalidArgumentException('Compiler produced a duplicate artifact path');
        }
        if (count($files) >= \Utsuri\PortableCms\Conventional\Preview\PreviewCapacity::ARTIFACT_FILES) {
            throw new \InvalidArgumentException('Compiler artifact exceeds its file limit');
        }
        $this->paths[$path] = count($files);
        $files[] = [
            'path' => $path,
            'mime' => self::manifestMime($mime),
            'byteSize' => $bytes,
            'sha256' => $checksum,
            'cachePolicy' => $cachePolicy,
        ];
    }

    private function writeUntrackedManifest(string $root, string $json): void
    {
        $target = self::target($root, 'artifact.json');
        $bytes = file_put_contents($target, $json, LOCK_EX);
        if (!is_int($bytes) || $bytes !== strlen($json) || !chmod($target, 0644)) {
            throw new \RuntimeException('Compiler manifest could not be written');
        }
    }

    /**
     * @param list<array{path: string, mime: string, byteSize: int, sha256: string, cachePolicy: string}> $files
     */
    private function verifyFiles(string $root, array $files): void
    {
        foreach ($files as $file) {
            $path = self::target($root, $file['path'], false);
            if (isset($this->placed[$file['path']])) {
                // Linked media were verified against their frozen identity as they were placed. While
                // another name holds that inode it cannot be reused: the same file stands for those bytes.
                clearstatcache(true, $path);
                $stat = stat($path);
                if (!is_array($stat) || [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime']] !== $this->placed[$file['path']] || is_link($path)) {
                    throw new \RuntimeException('Compiler artifact verification failed');
                }
                continue;
            }
            $size = filesize($path);
            $checksum = hash_file('sha256', $path);
            if (
                !is_int($size)
                || !is_string($checksum)
                || $size !== $file['byteSize']
                || !hash_equals($file['sha256'], $checksum)
            ) {
                throw new \RuntimeException('Compiler artifact verification failed');
            }
        }
    }

    /**
     * @param list<array{from: string, to: string, status: int}> $redirects
     * @param list<array{path: string, mime: string, byteSize: int, sha256: string, cachePolicy: string}> $files
     */
    private static function assertRedirects(array $redirects, array $files): void
    {
        $routes = [];
        foreach ($files as $file) {
            if ($file['cachePolicy'] === 'route' && $file['mime'] === 'text/html; charset=utf-8') {
                $routes[self::pathRoute($file['path'])] = true;
            }
        }
        $targets = [];
        foreach ($redirects as $redirect) {
            if (isset($targets[$redirect['from']]) || isset($routes[$redirect['from']])) {
                throw new \InvalidArgumentException('Compiler redirect source is duplicated or occupied');
            }
            $targets[$redirect['from']] = $redirect['to'];
        }
        foreach (array_keys($targets) as $source) {
            $visited = [];
            $target = $source;
            while (isset($targets[$target])) {
                if (isset($visited[$target])) {
                    throw new \InvalidArgumentException('Compiler redirect graph contains a cycle');
                }
                $visited[$target] = true;
                $target = $targets[$target];
            }
            if (!isset($routes[$target])) {
                throw new \InvalidArgumentException('Compiler redirect target does not resolve');
            }
            if (count($visited) > 1) {
                throw new \InvalidArgumentException('Compiler redirects must resolve without chains');
            }
        }
    }

    private static function routePath(string $route): string
    {
        if (!CompiledRoute::validRoute($route)) {
            throw new \InvalidArgumentException('Compiler route is unsafe');
        }
        return ltrim($route, '/') . 'index.html';
    }

    private static function pathRoute(string $path): string
    {
        if ($path === 'index.html') {
            return '/';
        }
        if (!str_ends_with($path, '/index.html')) {
            throw new \InvalidArgumentException('Compiler route artifact is invalid');
        }
        return '/' . substr($path, 0, -strlen('index.html'));
    }

    private static function target(string $root, string $path, bool $create = true): string
    {
        PreviewArtifact::assertPath($path);
        $target = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path);
        $directory = dirname($target);
        if ($create && !is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('Compiler artifact directory could not be created');
        }
        if (!is_dir($directory) || is_link($directory) || !str_starts_with($directory, $root)) {
            throw new \RuntimeException('Compiler artifact directory is unsafe');
        }
        return $target;
    }

    /** @param array<string, mixed> $value */
    public static function json(array $value): string
    {
        return json_encode(
            $value,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n";
    }

    private static function manifestMime(string $mime): string
    {
        return match ($mime) {
            'text/css' => 'text/css; charset=utf-8',
            'text/javascript' => 'text/javascript; charset=utf-8',
            default => $mime,
        };
    }

    private static function timestamp(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private static function read(string $path): string
    {
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new \RuntimeException('Compiler schema could not be read');
        }
        return $contents;
    }

    private static function removeTree(string $root): void
    {
        if (!is_dir($root) || is_link($root)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $path = $entry->getPathname();
            if ($entry->isDir() && !$entry->isLink()) {
                if (!rmdir($path)) {
                    throw new \RuntimeException('Compiler cleanup failed');
                }
            } elseif (!unlink($path)) {
                throw new \RuntimeException('Compiler cleanup failed');
            }
        }
        if (!rmdir($root)) {
            throw new \RuntimeException('Compiler cleanup failed');
        }
    }
}
