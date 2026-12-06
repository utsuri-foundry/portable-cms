<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\View;

use Utsuri\PortableCms\Conventional\Content\ContentService;
use Utsuri\PortableCms\Conventional\Content\EditorialControls;
use Utsuri\PortableCms\Conventional\Content\FieldDefinition;
use Utsuri\PortableCms\Conventional\Content\ProfileManifest;
use Utsuri\PortableCms\Conventional\Content\RecordLabels;
use Utsuri\PortableCms\Conventional\Content\RecordTypeDefinition;
use Utsuri\PortableCms\Conventional\Content\TaxonomyTerms;
use Utsuri\PortableCms\Conventional\Content\TermMatches;
use Utsuri\PortableCms\Conventional\Http\Html;
use Utsuri\PortableCms\Conventional\Http\Request;
use Utsuri\PortableCms\Conventional\I18n\Message;
use Utsuri\PortableCms\Conventional\I18n\Translator;

/**
 * A record's taxonomy field: the selected terms as chips and one box that finds a term, offers the
 * existing one for a look-alike and creates a new one. The native form path is complete; the
 * browser island (taxonomy-picker.js) adds matches while typing and attaches without a round trip.
 */
final class TaxonomyPicker
{
    public static function render(
        FieldDefinition $field,
        mixed $value,
        ?string $error,
        ?Message $notice,
        ContentService $content,
        ProfileManifest $profile,
        Request $request,
        Translator $t,
        string $focus,
    ): string {
        $target = $profile->type((string) $field->targetType);
        if ($target === null) {
            throw new \InvalidArgumentException('Taxonomy field target is unavailable');
        }
        $id = Html::attribute($field->id);
        $singular = $t->inlineLabel($target->singularLabel);
        $selected = EditorialControls::selections($value, $field);
        $action = explode(':', $request->formValue('_editor_action'));
        $mine = ($action[1] ?? '') === $field->id;
        $query = mb_substr($request->formValue('_query_' . $field->id), 0, 100);
        // A label already written for a new term (by an assistant's suggestion, say) is what the box looks for.
        foreach (array_unique([$profile->defaultLocale, ...$profile->locales]) as $locale) {
            $query = $query === '' ? mb_substr(trim($request->formValue('_term_' . $field->id . '__' . $locale)), 0, 100) : $query;
        }
        $page = filter_var($request->formValue('_page_' . $field->id), FILTER_VALIDATE_INT);
        $page = is_int($page) ? max(1, min(1000, $page)) : 1;
        if ($action[0] === 'page' && $mine) {
            $page = max(1, min(1000, (int) ($action[2] ?? 1)));
        } elseif ($mine) {
            $page = 1;
        }
        $full = $field->maximumItems !== null && count($selected) >= $field->maximumItems;
        $markup = '<fieldset class="admin-field admin-picker admin-picker--terms" id="field-' . $id . '" data-reference-control data-term-picker="' . $id . '"'
            . ' data-term-endpoint="' . Html::attribute('/records/' . $target->id) . '" data-term-maximum="' . (int) $field->maximumItems . '"' . $focus . '><legend>'
            . Html::text($field->label) . ($field->required ? FieldHelp::required($t) : '') . '</legend>'
            . '<input type="hidden" name="_present_' . $id . '" value="1">';
        if ($error !== null) {
            $markup .= '<p class="admin-field__error" role="alert">' . Html::text($error) . '</p>';
        }
        if ($notice !== null) {
            $markup .= '<p class="admin-help admin-picker__notice" role="status">' . Html::text($t->message($notice)) . '</p>';
        }
        $markup .= '<ol class="admin-selections" aria-label="' . $t->html('picker.selected', ['field' => $field->label]) . '" data-term-selections>';
        foreach ($selected as $index => $termId) {
            $term = $content->find($target->id, $termId);
            $markup .= self::chip($field, $termId, $term === null ? $t->text('picker.unavailable_record') : RecordLabels::label($term, $profile), $index > 0, $index + 1 < count($selected), $t, $term !== null && ($term->body['deprecated'] ?? false) === true);
        }
        // The island copies this chip for a term it attaches; {name} and {id} are its placeholders, and
        // its value is nameless until then, so no parser of the page reads it as a selection.
        $markup .= '</ol><template data-term-chip>' . str_replace(' name="' . Html::attribute($field->id . '[]') . '"', ' data-term-name="' . Html::attribute($field->id . '[]') . '"', self::chip($field, '{id}', '{name}', true, true, $t, false)) . '</template>';
        if ($full) {
            return $markup . '<p class="admin-help">' . $t->html('validation.term.limit') . '</p></fieldset>';
        }
        $markup .= '<div class="admin-picker__search admin-term-search"><label for="query-' . $id . '">' . $t->html('picker.term.find', ['singular' => $singular]) . '</label>'
            . '<div class="admin-term-search__box"><input type="search" id="query-' . $id . '" name="_query_' . $id . '" maxlength="100" autocomplete="off" spellcheck="false" value="' . Html::attribute($query) . '" data-term-query>'
            . '<input type="hidden" name="_page_' . $id . '" value="' . $page . '">'
            . ReferenceControls::button('search:' . $field->id, $t->text('picker.search')) . '</div></div>';
        // Results appear once something was asked here: a search, a page, a choice or a new term.
        if ($query === '' && !($mine && $request->method === 'POST' && in_array($action[0], ['search', 'page'], true))) {
            return $markup . '</fieldset>';
        }
        $matches = $content->terms()->matches($target, $query, $page);
        $markup .= '<div class="admin-term-results" data-term-results>' . self::existing($matches, $target, $profile, $t)
            . '<ul class="admin-picker__results">';
        foreach ($matches->matches as $match) {
            $markup .= '<li><div><span>' . Html::text($match->label) . '</span><small class="admin-meta">' . Html::text(self::meta($match->uses, $match->detail, $t)) . '</small></div>';
            if (in_array($match->record->id, $selected, true)) {
                $markup .= '<span class="admin-meta">' . $t->html('picker.selected_state') . '</span>';
            } elseif ($match->deprecated) {
                $markup .= '<span class="admin-meta">' . $t->html('picker.deprecated') . '</span>';
            } else {
                $markup .= ReferenceControls::button('select:' . $field->id . ':' . $match->record->id, $t->text('picker.add'), $t->text('picker.select', ['name' => $match->label]));
            }
            $markup .= '</li>';
        }
        $markup .= '</ul>' . ($matches->matches === [] ? '<p class="admin-meta">' . $t->html('picker.no_matches') . '</p>' : '');
        if ($page > 1 || $matches->hasNext) {
            $markup .= '<div class="admin-picker__pagination"><span>' . $t->html('records.pages.current', ['page' => (string) $page]) . '</span>'
                . ($page > 1 ? ReferenceControls::button('page:' . $field->id . ':' . ($page - 1), $t->text('records.pages.previous')) : '')
                . ($matches->hasNext ? ReferenceControls::button('page:' . $field->id . ':' . ($page + 1), $t->text('records.pages.next')) : '') . '</div>';
        }
        return $markup . ($matches->creatable ? self::create($field, $target, $matches->query, TaxonomyTerms::clean($request->formValue('_query_' . $field->id)), $profile, $request, $t) : '') . '</div></fieldset>';
    }

    /** "Used by 12 entries · other names", for a match. */
    public static function meta(int $uses, string $detail, Translator $t): string
    {
        return implode(' · ', array_filter([$t->text('picker.term.uses', ['count' => $uses]), $detail], static fn(string $part): bool => $part !== ''));
    }

    /**
     * What the field says while typing, for the island: ranked matches, the existing term a
     * look-alike would duplicate and whether the text can become a new term.
     *
     * @return array<string, mixed>
     */
    public static function json(TermMatches $matches, RecordTypeDefinition $target, ProfileManifest $profile, Translator $t): array
    {
        $singular = $t->inlineLabel($target->singularLabel);
        $items = [];
        foreach ($matches->matches as $match) {
            $items[] = ['id' => $match->record->id, 'label' => $match->label, 'meta' => self::meta($match->uses, $match->detail, $t), 'uses' => $match->uses, 'exact' => $match->exact, 'deprecated' => $match->deprecated];
        }
        return [
            'query' => $matches->query,
            'matches' => $items,
            'existing' => $matches->existing === null ? null : ['id' => $matches->existing->id, 'text' => self::existingText($matches, $target, $profile, $t)],
            'create' => $matches->creatable ? $t->text('picker.term.create_named', ['singular' => $singular, 'label' => $matches->query]) : null,
            'status' => $t->text('picker.term.matches', ['count' => count($items)]),
            'selected' => $t->text('picker.selected_state'),
            'deprecated' => $t->text('picker.deprecated'),
            'added' => $t->text('picker.term.added', ['label' => '{label}']),
            'more' => $matches->hasNext,
        ];
    }

    private static function chip(FieldDefinition $field, string $termId, string $name, bool $earlier, bool $later, Translator $t, bool $deprecated): string
    {
        return '<li class="admin-selection"><span>' . Html::text($name) . ($deprecated ? ' <small>' . $t->html('picker.deprecated') . '</small>' : '') . '</span>'
            . '<input type="hidden" name="' . Html::attribute($field->id . '[]') . '" value="' . Html::attribute($termId) . '">'
            . '<span class="admin-selection__actions">'
            . ReferenceControls::button('remove:' . $field->id . ':' . $termId, '×', $t->text('picker.remove', ['name' => $name]))
            . ($earlier ? ReferenceControls::button('up:' . $field->id . ':' . $termId, '↑', $t->text('picker.move_earlier', ['name' => $name])) : '')
            . ($later ? ReferenceControls::button('down:' . $field->id . ':' . $termId, '↓', $t->text('picker.move_later', ['name' => $name])) : '')
            . '</span></li>';
    }

    private static function existing(TermMatches $matches, RecordTypeDefinition $target, ProfileManifest $profile, Translator $t): string
    {
        $text = self::existingText($matches, $target, $profile, $t);
        return $text === '' ? '' : '<p class="admin-help">' . Html::text($text) . '</p>';
    }

    /**
     * Why there is nothing to create: said only when the existing term is not plainly the first
     * match, as when its label differs but its page would be the same.
     */
    private static function existingText(TermMatches $matches, RecordTypeDefinition $target, ProfileManifest $profile, Translator $t): string
    {
        foreach ($matches->matches as $match) {
            if ($match->record->id === $matches->existing?->id && $match->exact) {
                return '';
            }
        }
        return $matches->existing === null ? '' : $t->text('picker.term.exists', ['typed' => $matches->query, 'singular' => $t->inlineLabel($target->singularLabel), 'label' => RecordLabels::label($matches->existing, $profile)]);
    }

    /**
     * Creating from the typed text: one button in a one-language website; with several languages,
     * the label in each, the typed text in the first.
     */
    private static function create(FieldDefinition $field, RecordTypeDefinition $target, string $query, string $typed, ProfileManifest $profile, Request $request, Translator $t): string
    {
        $singular = $t->inlineLabel($target->singularLabel);
        $help = '<p class="admin-help">' . $t->html('picker.term.help', ['singular' => $singular]) . '</p>';
        if (count($profile->locales) === 1) {
            return '<div class="admin-term-create">' . ReferenceControls::button('term:' . $field->id, $t->text('picker.term.create_named', ['singular' => $singular, 'label' => $query]), class: 'admin-button--quiet') . $help . '</div>';
        }
        $markup = '<fieldset class="admin-term-create"><legend>' . $t->html('picker.term.create', ['singular' => $singular]) . '</legend>' . $help;
        foreach ($profile->localeDefinitions as $locale) {
            $name = '_term_' . $field->id . '__' . $locale->id;
            $value = $request->formValue($name);
            $value = $value === '' && $locale->id === $profile->defaultLocale ? $typed : $value;
            $markup .= '<label for="' . Html::attribute($name) . '">' . Html::text($locale->label) . '</label><input type="text" id="' . Html::attribute($name) . '" name="' . Html::attribute($name) . '" maxlength="100" value="' . Html::attribute($value) . '">';
        }
        return $markup . ReferenceControls::button('term:' . $field->id, $t->text('picker.term.submit')) . '</fieldset>';
    }
}
