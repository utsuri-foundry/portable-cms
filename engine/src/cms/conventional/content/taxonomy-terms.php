<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\Content;

use Utsuri\PortableCms\Conventional\TextNormalizer;

/** Bounded reads of one taxonomy namespace: its terms for ranking and duplicates, and their usage. */
interface TaxonomyTermDirectory
{
    /** @return list<RecordSnapshot> The namespace's terms in ID order, at most `$limit + 1`, so a caller can tell the bound was passed. */
    public function terms(string $typeId, int $limit): array;

    /** @return array<string, int> How many records refer to each term of the namespace; terms nothing uses are absent. */
    public function termUsage(string $typeId): array;
}

/** Marking a record as ready together with the new terms it brings along. */
interface RecordReadyTogether
{
    /**
     * Runs `$work` in one transaction: every write it makes commits together, or an exception it
     * throws rolls all of them back and is thrown again.
     */
    public function atomically(\Closure $work): mixed;

    /** Whether the record has ever been marked as ready, from its audit trail. */
    public function everReady(string $recordId): bool;
}

final readonly class TermMatch
{
    public function __construct(
        public RecordSnapshot $record,
        public string $label,
        /** Its other labels and aliases, as one line. */
        public string $detail,
        public int $uses,
        /** The typed text names this term, apart from case and spacing. */
        public bool $exact,
        public bool $deprecated,
    ) {}
}

final readonly class TermMatches
{
    /** @param list<TermMatch> $matches */
    public function __construct(
        public array $matches,
        public bool $hasNext,
        public int $page,
        public string $query,
        /** The existing term that creating the typed label would duplicate, by its label or its page. */
        public ?RecordSnapshot $existing,
        /** Whether the typed label can become a new term. */
        public bool $creatable,
    ) {}
}

/** What renaming a term does to its page in one language. */
final readonly class TermAddressChange
{
    /**
     * @param list<RecordSnapshot> $keepingOld Other terms whose page is still the old address.
     * @param list<RecordSnapshot> $joining Other terms already at the new address.
     */
    public function __construct(
        public string $locale,
        public ?string $from,
        public ?string $to,
        public array $keepingOld,
        public array $joining,
    ) {}
}

final readonly class TermRenameNote
{
    /** @param list<TermAddressChange> $addresses One per public language whose address is known. */
    public function __construct(
        public int $uses,
        public bool $published,
        public bool $pending,
        public bool $redirects,
        public array $addresses,
    ) {}
}

/**
 * Finding, reusing and creating taxonomy terms from a record's field, and explaining a rename. Labels
 * name the same term apart from case and spacing; matching also ignores accents and punctuation. A
 * profile that states where a
 * term's page is (TaxonomyTermAddresses) also makes two labels with one page the same term here.
 */
final class TaxonomyTerms
{
    /** Namespaces up to this size are ranked and checked whole; larger ones keep the plain search. */
    public const BOUND = 5000;
    public const PAGE = 20;
    private const NEW_TERM = '00000000000000000000000000000000';

    /** @var array<string, list<RecordSnapshot>|null> */
    private array $terms = [];
    /** @var array<string, array<string, int>> */
    private array $usage = [];
    private TaxonomyTermAddresses|false|null $addresses = null;

    /**
     * @param null|\Closure(): ?TaxonomyTermAddresses $addressSource
     * @param list<string> $locales The public languages, whose labels and addresses count.
     */
    public function __construct(
        private readonly RecordRepository $repository,
        private readonly ProfileManifest $profile,
        private readonly array $locales,
        private readonly ?\Closure $addressSource = null,
    ) {}

    /** A label as it is stored: no space at either end and every run of white space one space. */
    public static function clean(string $label): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}\x{1680}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}\x{FEFF}]+/u', ' ', $label));
    }

    /** What makes two labels the same: compared apart from case and spacing. */
    public static function key(string $label): string
    {
        $normal = \Normalizer::normalize($label, \Normalizer::FORM_KC);
        return mb_strtolower(self::clean(is_string($normal) ? $normal : $label));
    }

    /** What finds a label while typing: lower case, no accents or punctuation, words separated by one space. */
    public static function fold(string $label): string
    {
        return TextNormalizer::search($label);
    }

    public function matches(RecordTypeDefinition $type, string $query, int $page): TermMatches
    {
        $query = self::clean(mb_substr($query, 0, 100));
        $page = max(1, min(1000, $page));
        $terms = $this->terms($type->id);
        $usage = $this->usage($type->id);
        if ($terms === null) {
            // Above the bound the plain search pages the namespace, and only that page is checked.
            if (!$this->repository instanceof RecordBrowser) {
                throw new \LogicException('The record browser is unavailable');
            }
            $result = $this->repository->search($type->id, $query, $page);
            $existing = $query === '' ? null : $this->duplicateAmong($result->records, $type, [$this->profile->defaultLocale => $query], true);
            return new TermMatches(array_map(fn(RecordSnapshot $term): TermMatch => $this->match($term, $query, $usage), $result->records), $result->hasNext, $page, $query, $existing, $query !== '' && $existing === null);
        }
        $ranked = [];
        foreach ($terms as $term) {
            if ($term->workflowState === 'archived') {
                continue;
            }
            $rank = $query === '' ? 0 : self::rank($term, $query);
            if ($rank !== null) {
                $ranked[] = [$rank, $query === '' ? -($usage[$term->id] ?? 0) : 0, self::fold(RecordLabels::label($term, $this->profile)), $term->id, $term];
            }
        }
        usort($ranked, static fn(array $a, array $b): int => [$a[0], $a[1], $a[2], $a[3]] <=> [$b[0], $b[1], $b[2], $b[3]]);
        $existing = $query === '' ? null : $this->duplicate($type, [$this->profile->defaultLocale => $query], anyLanguage: true);
        if ($existing !== null && $existing->workflowState !== 'archived') {
            // A term with the same page is what the typed text means, even when its label differs: it leads.
            $ranked = [[-1, 0, '', $existing->id, $existing], ...array_values(array_filter($ranked, static fn(array $row): bool => $row[3] !== $existing->id))];
        }
        $slice = array_slice($ranked, ($page - 1) * self::PAGE, self::PAGE);
        return new TermMatches(
            array_map(fn(array $row): TermMatch => $this->match($row[4], $query, $usage), $slice),
            count($ranked) > $page * self::PAGE,
            $page,
            $query,
            $existing,
            $query !== '' && $existing === null,
        );
    }

    /**
     * The existing term a new one with these labels would duplicate: one whose label in the same
     * language is the same apart from case and spacing, or, when the profile states addresses, whose
     * page in a public language is the same. Archived terms count too: reusing one is better than a
     * twin. Text typed in a search box may be in any language, so with `$anyLanguage` it is compared
     * with every label of a term and placed in every language for its page.
     *
     * @param array<string, string> $labels Language to label.
     */
    public function duplicate(RecordTypeDefinition $type, array $labels, ?string $except = null, bool $anyLanguage = false): ?RecordSnapshot
    {
        $terms = $this->terms($type->id);
        if ($terms === null) {
            if (!$this->repository instanceof RecordBrowser) {
                return null;
            }
            $terms = [];
            foreach ($labels as $label) {
                $terms = [...$terms, ...$this->repository->search($type->id, self::clean($label), 1)->records];
            }
        }
        return $this->duplicateAmong(array_values(array_filter($terms, static fn(RecordSnapshot $term): bool => $term->id !== $except)), $type, $labels, $anyLanguage);
    }

    /** @return array<string, int> */
    public function usage(string $typeId): array
    {
        return $this->usage[$typeId] ??= $this->repository instanceof TaxonomyTermDirectory ? $this->repository->termUsage($typeId) : [];
    }

    /**
     * What saving `$body` over the term changes: how many records show it, and where its page is in
     * each public language, compared with the version the website shows (its ready version).
     *
     * @param array<string, mixed> $body
     */
    public function renameNote(RecordTypeDefinition $type, RecordSnapshot $term, array $body): TermRenameNote
    {
        $addresses = $this->addresses();
        $ready = $term->workflowState === 'published' && $this->repository instanceof PublishedRecordRepository ? ($this->repository->published($term) ?? $term) : null;
        $changes = [];
        if ($addresses !== null) {
            $others = array_values(array_filter($this->terms($type->id) ?? [], static fn(RecordSnapshot $other): bool => $other->id !== $term->id && $other->workflowState !== 'archived'));
            foreach ($this->locales as $locale) {
                $from = $ready === null ? null : $addresses->taxonomyTermPath($type->id, $term->id, $ready->body, $locale);
                $to = $addresses->taxonomyTermPath($type->id, $term->id, $body, $locale);
                if ($from === null && $to === null) {
                    continue;
                }
                $at = fn(?string $path): array => $path === null ? [] : array_values(array_filter($others, fn(RecordSnapshot $other): bool => $addresses->taxonomyTermPath($type->id, $other->id, $other->body, $locale) === $path));
                $changes[] = new TermAddressChange($locale, $from, $to, $from !== $to ? $at($from) : [], $from !== $to ? $at($to) : []);
            }
        }
        return new TermRenameNote($this->usage($type->id)[$term->id] ?? 0, $ready !== null, $term->hasUnpublishedChanges(), $addresses !== null && $addresses->taxonomyTermRedirects($type->id), $changes);
    }

    /** @return list<RecordSnapshot>|null Null above the bound. */
    private function terms(string $typeId): ?array
    {
        if (!array_key_exists($typeId, $this->terms)) {
            $terms = $this->repository instanceof TaxonomyTermDirectory ? $this->repository->terms($typeId, self::BOUND) : null;
            $this->terms[$typeId] = $terms === null || count($terms) > self::BOUND ? null : $terms;
        }
        return $this->terms[$typeId];
    }

    private function addresses(): ?TaxonomyTermAddresses
    {
        if ($this->addresses === null) {
            $this->addresses = ($this->addressSource === null ? null : ($this->addressSource)()) ?? false;
        }
        return $this->addresses === false ? null : $this->addresses;
    }

    /**
     * @param list<RecordSnapshot> $terms
     * @param array<string, string> $labels
     */
    private function duplicateAmong(array $terms, RecordTypeDefinition $type, array $labels, bool $anyLanguage = false): ?RecordSnapshot
    {
        $usage = $this->usage($type->id);
        // The most used of several candidates is the one editors mean.
        usort($terms, static fn(RecordSnapshot $a, RecordSnapshot $b): int => [$a->workflowState === 'archived', -($usage[$a->id] ?? 0), $a->id] <=> [$b->workflowState === 'archived', -($usage[$b->id] ?? 0), $b->id]);
        $keys = [];
        foreach ($labels as $locale => $label) {
            $key = self::key($label);
            if ($key !== '') {
                $keys[$locale] = $key;
            }
        }
        foreach ($terms as $term) {
            $theirs = $anyLanguage ? array_map(self::key(...), array_filter(is_array($term->body['label'] ?? null) ? $term->body['label'] : [$term->body['label'] ?? null], 'is_string')) : [];
            foreach ($keys as $locale => $key) {
                if ($anyLanguage ? in_array($key, $theirs, true) : self::key(self::text($term->body['label'] ?? null, $locale)) === $key) {
                    return $term;
                }
            }
        }
        $addresses = $this->addresses();
        if ($addresses === null) {
            return null;
        }
        $body = ['label' => array_map(self::clean(...), $anyLanguage && $labels !== [] ? array_fill_keys($this->locales, (string) reset($labels)) : $labels)];
        foreach ($this->locales as $locale) {
            $path = $addresses->taxonomyTermPath($type->id, self::NEW_TERM, $body, $locale);
            if ($path === null) {
                continue;
            }
            foreach ($terms as $term) {
                if ($addresses->taxonomyTermPath($type->id, $term->id, $term->body, $locale) === $path) {
                    return $term;
                }
            }
        }
        return null;
    }

    /** @param array<string, int> $usage */
    private function match(RecordSnapshot $term, string $query, array $usage): TermMatch
    {
        $label = RecordLabels::label($term, $this->profile);
        $others = array_values(array_filter(array_unique(self::names($term->body)), static fn(string $name): bool => $name !== $label));
        return new TermMatch($term, $label, implode(' · ', $others), $usage[$term->id] ?? 0, $query !== '' && self::rank($term, $query) === 0, ($term->body['deprecated'] ?? false) === true);
    }

    /**
     * 0 names it apart from case and spacing; 1 a name starts with it, or is it apart from accents and
     * punctuation; 2 a word starts with it; 3 it appears inside; null otherwise.
     */
    private static function rank(RecordSnapshot $term, string $query): ?int
    {
        $best = null;
        $key = self::key($query);
        $folded = self::fold($query);
        foreach (self::names($term->body) as $name) {
            $found = self::fold($name);
            $rank = match (true) {
                self::key($name) === $key => 0,
                $folded === '' => null,
                str_starts_with($found, $folded) => 1,
                str_contains(' ' . $found, ' ' . $folded) => 2,
                str_contains($found, $folded) => 3,
                default => null,
            };
            if ($rank !== null && ($best === null || $rank < $best)) {
                $best = $rank;
            }
        }
        return $best;
    }

    /**
     * Every label and alias of a term, in every language.
     * @param array<string, mixed> $body
     * @return list<string>
     */
    private static function names(array $body): array
    {
        $names = [];
        foreach (['label', 'aliases'] as $key) {
            $value = $body[$key] ?? null;
            foreach (is_array($value) ? $value : [$value] as $text) {
                foreach (is_string($text) ? preg_split('/\R/u', $text) ?: [] : [] as $line) {
                    $line = self::clean($line);
                    if ($line !== '') {
                        $names[] = $line;
                    }
                }
            }
        }
        return $names;
    }

    private static function text(mixed $value, string $locale): string
    {
        return is_string($value) ? $value : (is_array($value) && is_string($value[$locale] ?? null) ? $value[$locale] : '');
    }
}
