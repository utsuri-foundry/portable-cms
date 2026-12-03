<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\View;

use Utsuri\PortableCms\Conventional\Content\ContentService;
use Utsuri\PortableCms\Conventional\Content\ProfileManifest;
use Utsuri\PortableCms\Conventional\Content\RecordSnapshot;
use Utsuri\PortableCms\Conventional\Content\RecordTypeDefinition;
use Utsuri\PortableCms\Conventional\Http\Html;
use Utsuri\PortableCms\Conventional\I18n\Translator;

/**
 * The way back to the record a media page was opened from. A link from a record's field carries the
 * record's own path; the media page accepts only the page of a record that exists in this CMS and
 * rebuilds the address from it, so the value can never lead anywhere else.
 */
final readonly class RecordReturn
{
    private function __construct(public string $path, public string $name) {}

    /** The path a saved record's page has, which its media links carry; empty before the record is kept. */
    public static function path(RecordTypeDefinition $type, ?RecordSnapshot $record): string
    {
        return $record === null ? '' : '/records/' . $type->id . '/' . $record->id;
    }

    /** A media item's page, carrying the way back to the record it is opened from when there is one. */
    public static function mediaUrl(string $mediaId, string $from): string
    {
        return '/media/' . $mediaId . ($from === '' ? '' : '?' . http_build_query(['from' => $from]));
    }

    public static function resolve(string $value, ProfileManifest $profile, ContentService $content, Translator $t): ?self
    {
        if (strlen($value) > 220 || preg_match('#\A/records/([a-z0-9_-]{1,160})/([a-f0-9]{32})\z#', $value, $match) !== 1) {
            return null;
        }
        $type = ProfileManifest::canonicalId($match[1]) ? $profile->type($match[1]) : null;
        $record = $type === null ? null : $content->find($type->id, $match[2]);
        return $type === null || $record === null ? null : new self(self::path($type, $record), self::name($record, $type, $profile, $t));
    }

    /** The record's title in the interface language when the website has it, else in another; else its type's name. */
    private static function name(RecordSnapshot $record, RecordTypeDefinition $type, ProfileManifest $profile, Translator $t): string
    {
        $language = explode('-', $t->locale())[0];
        $order = array_values(array_unique([
            ...array_filter($profile->locales, static fn(string $locale): bool => explode('-', $locale)[0] === $language),
            $profile->defaultLocale,
            ...$profile->locales,
        ]));
        foreach (['title', 'name', 'label'] as $key) {
            $value = $record->body[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
            foreach (is_array($value) ? $order : [] as $locale) {
                if (is_string($value[$locale] ?? null) && trim($value[$locale]) !== '') {
                    return trim($value[$locale]);
                }
            }
        }
        return $type->kind === 'singleton' ? $type->label : $type->singularLabel;
    }

    /** The way back, first on the page. */
    public function link(Translator $t): string
    {
        return '<p class="admin-back"><a href="' . Html::url($this->path) . '"><span aria-hidden="true">←</span> ' . $t->html('media.back', ['name' => $this->name]) . '</a></p>';
    }

    /** The page's form carries the way back, so the page saved keeps it. */
    public function field(): string
    {
        return '<input type="hidden" name="_from" value="' . Html::attribute($this->path) . '">';
    }
}
