<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Content\ProfilePackage;
use Utsuri\PortableCms\Conventional\Export\ExportDataset;

/**
 * A generated, streamed installation shaped like a photo-heavy site: projects with owned image
 * galleries, many taxonomy terms, retained history and current/published relationship heads.
 * Rows are produced on demand; only file facts and current-revision positions stay in memory.
 */
final class SiteCapacityFixture implements ExportDataset
{
    private const TIME = '2026-10-04T09:00:00.000000Z';
    private const RATIO = [480 => 320, 960 => 640, 1600 => 1067, 2400 => 1600];
    /** The singletons a website preview of the profile needs, published with one revision each. */
    private const SINGLETONS = ['home', 'about'];

    /** @var array<int, array{string, int, int}> Original checksum, size and geometry class by media index. */
    private array $originals = [];
    /** @var array<int, list<array{int, string, int}>> Derivative width, checksum and size by media index. */
    private array $derivatives = [];
    /** @var array<string, array{string, int, int}> Current revision ID to kind, index and number. */
    private array $current = [];
    private readonly string $actor;

    /**
     * @param list<array{int, int}> $classes Original geometry classes, assigned to media round-robin by weight.
     * @param list<int> $weights
     */
    public function __construct(
        private readonly ProfilePackage $package,
        public readonly int $projects,
        public readonly int $terms,
        public readonly int $media,
        private readonly int $projectRevisions,
        private readonly int $termRevisions,
        private readonly bool $photographic,
        private readonly bool $boundary = false,
        private readonly array $classes = [[2400, 1600]],
        private readonly array $weights = [1],
        private readonly bool $website = false,
        private readonly int $publishedEvery = 0,
        private readonly int $relatedProjects = 0,
    ) {
        $this->actor = str_repeat('a', 32);
        for ($project = 0; $project < $projects; $project++) {
            $this->current[self::id('revision', $project, $projectRevisions)] = ['project', $project, $projectRevisions];
        }
        for ($term = 0; $term < $terms; $term++) {
            $this->current[self::id('term-revision', $term, $termRevisions)] = ['term', $term, $termRevisions];
        }
        foreach ($this->singletons() as $index => $type) {
            $this->current[self::id('singleton-revision', $index, 1)] = ['singleton', $index, 1];
        }
    }

    /** The same site with the home and about pages its website preview needs. */
    public function withWebsite(): self
    {
        return new self($this->package, $this->projects, $this->terms, $this->media, $this->projectRevisions, $this->termRevisions, $this->photographic, $this->boundary, $this->classes, $this->weights, true, $this->publishedEvery, $this->relatedProjects);
    }

    /**
     * The site's shape grown to the website preview's count bounds: 2,200 records (900 projects,
     * 1,298 tags and the two singletons) and 7,000 media records, each in all four widths: 28,000
     * derivatives. Plain generated images keep the fixture fast; the content, galleries, tags,
     * drafts and history follow the site.
     */
    public static function previewLimits(ProfilePackage $package): self
    {
        return new self($package, 900, 1_298, 7_000, 6, 2, false, false, website: true);
    }

    /** The exact v2 count boundary: 10,000 records, 100,000 revisions, 100,000 relationships, 20,000 media. */
    public static function limits(ProfilePackage $package): self
    {
        return new self($package, 4_000, 6_000, 20_000, 22, 2, false, true);
    }

    /** Current content near the content-import bound that a 256 MiB plan admits. */
    public static function importBound(ProfilePackage $package): self
    {
        return new self($package, 1_200, 2_000, 8_000, 3, 2, false, true);
    }

    /** About 6,000 images of typical sizes, 695 entries and 1,001 tags with several revisions each. */
    public static function site(ProfilePackage $package): self
    {
        return new self($package, 695, 1_001, 5_891, 6, 2, true, false, [[1600, 1067], [2400, 1600], [3000, 2000], [4000, 2667]], [3, 4, 2, 1]);
    }

    /** Writes every original and derivative once, recording only checksum facts.
     * @return array{files: int, bytes: int}
     */
    public function writeFiles(string $root): array
    {
        $bases = $this->bases();
        $files = $bytes = 0;
        $pattern = [];
        foreach ($this->weights as $class => $weight) {
            array_push($pattern, ...array_fill(0, $weight, $class));
        }
        for ($index = 0; $index < $this->media; $index++) {
            $class = $pattern[$index % count($pattern)];
            [$width, $height] = $this->classes[$class];
            $id = self::id('media', $index);
            $original = self::unique($bases['original'][$class], $id . ':source', 'jpeg');
            $this->originals[$index] = [hash('sha256', $original), strlen($original), $class];
            self::put($root . '/originals/' . $id . '/source', $original);
            $files++;
            $bytes += strlen($original);
            $this->derivatives[$index] = [];
            foreach (self::RATIO as $derivativeWidth => $derivativeHeight) {
                if ($derivativeWidth !== 960 && $derivativeWidth > max($width, $height)) {
                    continue;
                }
                $derivative = self::unique($bases['webp'][$derivativeWidth], $id . ':' . $derivativeWidth, 'webp');
                $this->derivatives[$index][] = [$derivativeWidth, hash('sha256', $derivative), strlen($derivative)];
                self::put($root . '/derivatives/' . $id . '/' . $id . '-' . $derivativeWidth . '-webp.webp', $derivative);
                $files++;
                $bytes += strlen($derivative);
            }
        }
        return ['files' => $files, 'bytes' => $bytes];
    }

    public function metadata(): array
    {
        $manifest = $this->package->manifest;
        return ['formatVersion' => 1, 'siteSequence' => $this->count('revisions'), 'exportId' => str_repeat('c', 32), 'createdAt' => self::TIME,
            'profile' => ['id' => $manifest->id, 'version' => $manifest->version, 'locales' => $manifest->locales]];
    }

    public function count(string $collection): int
    {
        return match ($collection) {
            'records' => $this->projects + $this->terms + count($this->singletons()),
            'revisions' => $this->projects * $this->projectRevisions + $this->terms * $this->termRevisions + count($this->singletons()),
            'relationships' => array_sum(array_map(fn(int $project): int => count($this->heads($project)) * (count($this->disciplines($project)) + count($this->related($project))), range(0, max(0, $this->projects - 1)))),
            'media' => $this->media,
            default => throw new InvalidArgumentException('Unknown export collection'),
        };
    }

    public function rows(string $collection): iterable
    {
        return match ($collection) {
            'records' => $this->records(),
            'revisions' => $this->revisions(),
            'relationships' => $this->relationships(),
            'media' => $this->mediaRows(),
            default => throw new InvalidArgumentException('Unknown export collection'),
        };
    }

    public function revision(string $id): array
    {
        [$kind, $index, $number] = $this->current[$id] ?? throw new InvalidArgumentException('Fixture revision unavailable');
        return match ($kind) {
            'project' => $this->projectRevision($index, $number),
            'term' => $this->termRevision($index, $number),
            default => $this->singletonRevision($index),
        };
    }

    /** @return iterable<array<string, mixed>> */
    private function records(): iterable
    {
        for ($project = 0; $project < $this->projects; $project++) {
            $heads = $this->heads($project);
            yield ['id' => self::id('project', $project), 'typeId' => 'project', 'workflowState' => $this->draft($project) ? 'draft' : 'published',
                'currentRevisionId' => self::id('revision', $project, $this->projectRevisions), 'publishedRevisionId' => $this->draft($project) ? null : $heads[array_key_last($heads)],
                'currentRevisionNumber' => $this->projectRevisions, 'createdBy' => $this->actor, 'createdAt' => self::TIME, 'updatedBy' => $this->actor, 'updatedAt' => self::TIME];
        }
        for ($term = 0; $term < $this->terms; $term++) {
            yield ['id' => self::id('term', $term), 'typeId' => 'discipline', 'workflowState' => 'published',
                'currentRevisionId' => self::id('term-revision', $term, $this->termRevisions), 'publishedRevisionId' => self::id('term-revision', $term, $this->termRevisions),
                'currentRevisionNumber' => $this->termRevisions, 'createdBy' => $this->actor, 'createdAt' => self::TIME, 'updatedBy' => $this->actor, 'updatedAt' => self::TIME];
        }
        foreach ($this->singletons() as $index => $type) {
            yield ['id' => self::id('singleton', $index), 'typeId' => $type, 'workflowState' => 'published',
                'currentRevisionId' => self::id('singleton-revision', $index, 1), 'publishedRevisionId' => self::id('singleton-revision', $index, 1),
                'currentRevisionNumber' => 1, 'createdBy' => $this->actor, 'createdAt' => self::TIME, 'updatedBy' => $this->actor, 'updatedAt' => self::TIME];
        }
    }

    /** @return iterable<array<string, mixed>> */
    private function revisions(): iterable
    {
        for ($project = 0; $project < $this->projects; $project++) {
            for ($number = 1; $number <= $this->projectRevisions; $number++) {
                yield $this->projectRevision($project, $number);
            }
        }
        for ($term = 0; $term < $this->terms; $term++) {
            for ($number = 1; $number <= $this->termRevisions; $number++) {
                yield $this->termRevision($term, $number);
            }
        }
        foreach (array_keys($this->singletons()) as $index) {
            yield $this->singletonRevision($index);
        }
    }

    /** @return list<string> */
    private function singletons(): array
    {
        return $this->website ? self::SINGLETONS : [];
    }

    /** @return array<string, mixed> */
    private function singletonRevision(int $index): array
    {
        $words = ['ca' => 'Un estudi fictici de fotografia i arquitectura.', 'es' => 'Un estudio ficticio de fotografía y arquitectura.', 'en' => 'A fictional studio of photography and architecture.'];
        $body = [];
        foreach ($this->package->manifest->locales as $locale) {
            $body[$locale] = self::SINGLETONS[$index] === 'home' ? $words[$locale] : ['formatVersion' => 1, 'nodes' => [['type' => 'paragraph', 'children' => [['text' => $words[$locale], 'marks' => []]]]]];
        }
        return ['id' => self::id('singleton-revision', $index, 1), 'recordId' => self::id('singleton', $index), 'revisionNumber' => 1,
            'siteSequence' => $this->projects * $this->projectRevisions + $this->terms * $this->termRevisions + $index + 1, 'profileId' => $this->package->manifest->id, 'profileVersion' => $this->package->manifest->version,
            'body' => [self::SINGLETONS[$index] === 'home' ? 'introduction' : 'body' => $body], 'createdBy' => $this->actor, 'createdAt' => self::TIME];
    }

    /** @return iterable<array<string, mixed>> */
    private function relationships(): iterable
    {
        for ($project = 0; $project < $this->projects; $project++) {
            foreach ($this->heads($project) as $revision) {
                foreach (['disciplines' => [$this->disciplines($project), 'taxonomy'], 'related' => [$this->related($project), 'record']] as $field => [$targets, $kind]) {
                    foreach ($targets as $position => $target) {
                        yield ['recordId' => self::id('project', $project), 'revisionId' => $revision, 'fieldId' => $field, 'kind' => $kind, 'targetRecordId' => $target, 'position' => $position];
                    }
                }
            }
        }
    }

    /** @return iterable<array<string, mixed>> */
    private function mediaRows(): iterable
    {
        for ($index = 0; $index < $this->media; $index++) {
            [$sha256, $size, $class] = $this->originals[$index] ?? throw new LogicException('Write fixture files first');
            [$width, $height] = $this->classes[$class];
            $id = self::id('media', $index);
            $derivatives = [];
            foreach ($this->derivatives[$index] as [$derivativeWidth, $derivativeSha256, $derivativeSize]) {
                $derivatives[] = ['variant' => $derivativeWidth . '-webp', 'fileName' => $id . '-' . $derivativeWidth . '-webp.webp', 'mime' => 'image/webp',
                    'width' => $derivativeWidth, 'height' => self::RATIO[$derivativeWidth], 'byteSize' => $derivativeSize, 'sha256' => $derivativeSha256,
                    'processorId' => 'imagick-raster', 'processorVersion' => 'fixture', 'recipeVersion' => 1, 'parameters' => ['quality' => 80, 'width' => $derivativeWidth], 'createdAt' => self::TIME];
            }
            yield ['id' => $id, 'ownerRecordId' => self::id('project', $this->owner($index)), 'status' => 'ready', 'originalName' => 'image-' . $index . '.jpg',
                'text' => ['formatVersion' => 1, 'decorative' => false, 'translations' => [
                    ['locale' => 'ca', 'alternativeText' => 'Fotografia ' . $index . ' del projecte, llum de tarda.', 'caption' => 'Vista ' . $index, 'credit' => 'Estudi de referència'],
                    ['locale' => 'es', 'alternativeText' => 'Fotografía ' . $index . ' del proyecto, luz de tarde.', 'caption' => 'Vista ' . $index, 'credit' => 'Estudio de referencia'],
                    ['locale' => 'en', 'alternativeText' => 'Photograph ' . $index . ' of the project, afternoon light.', 'caption' => 'View ' . $index, 'credit' => 'Reference studio'],
                ]],
                'metadataRevision' => 1, 'focalPoint' => ['x' => 50, 'y' => 40], 'declaredType' => 'image/jpeg', 'detectedType' => 'image/jpeg', 'width' => $width, 'height' => $height,
                'original' => ['mime' => 'image/jpeg', 'byteSize' => $size, 'sha256' => $sha256], 'derivatives' => $derivatives,
                'createdBy' => $this->actor, 'createdAt' => self::TIME, 'updatedAt' => self::TIME];
        }
    }

    /** @return array<string, mixed> */
    private function projectRevision(int $project, int $number): array
    {
        $words = ['ca' => 'Un recorregut per la llum, els materials i la memòria del lloc. ', 'es' => 'Un recorrido por la luz, los materiales y la memoria del lugar. ', 'en' => 'A walk through light, materials and the memory of the place. '];
        $title = $text = $slug = $credits = [];
        foreach ($this->package->manifest->locales as $locale) {
            $title[$locale] = ['ca' => 'Projecte ', 'es' => 'Proyecto ', 'en' => 'Project '][$locale] . $project;
            $slug[$locale] = ['ca' => 'projecte-', 'es' => 'proyecto-', 'en' => 'project-'][$locale] . $project;
            $text[$locale] = ['formatVersion' => 1, 'nodes' => [
                ['type' => 'paragraph', 'children' => [['text' => str_repeat($words[$locale], 4) . 'Versió ' . $number . '.', 'marks' => []]]],
                ['type' => 'paragraph', 'children' => [['text' => str_repeat($words[$locale], 2), 'marks' => ['italic']]]],
            ]];
            $credits[$locale] = [['role' => ['ca' => 'Fotografia', 'es' => 'Fotografía', 'en' => 'Photography'][$locale], 'name' => 'Iris Soler']];
        }
        $gallery = array_map(static fn(int $index): string => self::id('media', $index), $this->gallery($project));
        return ['id' => self::id('revision', $project, $number), 'recordId' => self::id('project', $project), 'revisionNumber' => $number,
            'siteSequence' => $project * $this->projectRevisions + $number, 'profileId' => $this->package->manifest->id, 'profileVersion' => $this->package->manifest->version,
            'body' => ['title' => $title, 'slug' => $slug, 'year' => 2000 + $project % 26, 'sortOrder' => $project, 'featured' => false, 'publishedOn' => '2026-03-14', 'status' => 'complete',
                'body' => $text, 'gallery' => $gallery, 'trailer' => null, 'related' => $this->related($project), 'disciplines' => $this->disciplines($project), 'credits' => $credits,
                'layout' => ['formatVersion' => 1, 'rows' => [['id' => 'intro', 'columns' => [['share' => 7, 'content' => ['kind' => 'media', 'id' => $gallery[0]]], ['share' => 5, 'content' => ['kind' => 'rich_text', 'field' => 'body']]]]]]],
            'createdBy' => $this->actor, 'createdAt' => self::TIME];
    }

    /** @return array<string, mixed> */
    private function termRevision(int $term, int $number): array
    {
        $label = [];
        foreach ($this->package->manifest->locales as $locale) {
            $label[$locale] = ['ca' => 'Etiqueta ', 'es' => 'Etiqueta ', 'en' => 'Tag '][$locale] . $term . ($number > 1 ? '' : ' (esborrany)');
        }
        return ['id' => self::id('term-revision', $term, $number), 'recordId' => self::id('term', $term), 'revisionNumber' => $number,
            'siteSequence' => $this->projects * $this->projectRevisions + $term * $this->termRevisions + $number, 'profileId' => $this->package->manifest->id, 'profileVersion' => $this->package->manifest->version,
            'body' => ['label' => $label], 'createdBy' => $this->actor, 'createdAt' => self::TIME];
    }

    /** Published projects publish their previous revision when the history allows, so both heads project.
     * @return list<string>
     */
    private function heads(int $project): array
    {
        $current = self::id('revision', $project, $this->projectRevisions);
        if ($this->draft($project) || $this->projectRevisions < 2) {
            return [$current];
        }
        return [$current, self::id('revision', $project, $this->projectRevisions - 1)];
    }

    private function draft(int $project): bool
    {
        return $this->publishedEvery > 0 ? $project % $this->publishedEvery !== 0 : !$this->boundary && $project % 10 === 9;
    }

    /** @return list<string> */
    private function disciplines(int $project): array
    {
        $count = $this->boundary ? 8 : 1 + $project % 8;
        return array_map(fn(int $offset): string => self::id('term', ($project * 7 + $offset * 131) % $this->terms), range(0, $count - 1));
    }

    /** @return list<string> */
    private function related(int $project): array
    {
        $count = $this->relatedProjects > 0 ? $this->relatedProjects : ($this->boundary ? 4 + $project % 2 : $project % 3);
        return array_map(fn(int $offset): string => self::id('project', ($project + 1 + $offset) % $this->projects), range(0, $count - 1));
    }

    /** @return list<int> Media indexes owned by one project, in gallery order. */
    private function gallery(int $project): array
    {
        $base = intdiv($this->media, $this->projects);
        $extra = $this->media % $this->projects;
        $start = $project * $base + min($project, $extra);
        return range($start, $start + $base + ($project < $extra ? 1 : 0) - 1);
    }

    private function owner(int $index): int
    {
        $base = intdiv($this->media, $this->projects);
        $extra = $this->media % $this->projects;
        return $index < $extra * ($base + 1) ? intdiv($index, $base + 1) : $extra + intdiv($index - $extra * ($base + 1), $base);
    }

    /** @return array{original: array<int, string>, webp: array<int, string>} */
    private function bases(): array
    {
        $bases = ['original' => [], 'webp' => []];
        foreach ($this->classes as $class => [$width, $height]) {
            $bases['original'][$class] = self::image($width, $height, 'jpeg', $this->photographic ? 85 : 30);
        }
        foreach (self::RATIO as $width => $height) {
            $bases['webp'][$width] = self::image($width, $height, 'webp', $this->photographic ? 78 : 10);
        }
        return $bases;
    }

    private function image(int $width, int $height, string $format, int $quality): string
    {
        $image = new Imagick();
        if ($this->photographic) {
            $image->newPseudoImage($width, $height, 'plasma:fractal');
            $image->addNoiseImage(Imagick::NOISE_GAUSSIAN);
            $image->blurImage(0, 0.6);
        } else {
            $image->newImage($width, $height, new ImagickPixel('#a3b4c5'));
        }
        $image->setImageFormat($format);
        $image->setImageCompressionQuality($quality);
        $image->stripImage();
        return $image->getImageBlob();
    }

    /** Distinct valid bytes from one encoded base: a JPEG comment or an ignored RIFF chunk. */
    private static function unique(string $bytes, string $marker, string $format): string
    {
        if ($format === 'jpeg') {
            return "\xFF\xD8\xFF\xFE" . pack('n', strlen($marker) + 2) . $marker . substr($bytes, 2);
        }
        $chunk = 'XUID' . pack('V', strlen($marker)) . $marker . (strlen($marker) % 2 === 1 ? "\0" : '');
        return substr($bytes, 0, 4) . pack('V', strlen($bytes) - 8 + strlen($chunk)) . substr($bytes, 8) . $chunk;
    }

    private static function put(string $path, string $bytes): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        if (file_put_contents($path, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Fixture file write failed');
        }
    }

    private static function id(string $kind, int $index, ?int $number = null): string
    {
        return md5('site-capacity:' . $kind . ':' . $index . ($number === null ? '' : ':' . $number));
    }
}
