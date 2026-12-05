<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\View;

use Utsuri\PortableCms\Conventional\Content\ProfileManifest;
use Utsuri\PortableCms\Conventional\Content\RecordLabels;
use Utsuri\PortableCms\Conventional\Content\RecordSnapshot;
use Utsuri\PortableCms\Conventional\Content\RecordTypeDefinition;
use Utsuri\PortableCms\Conventional\Content\TermRenameNote;
use Utsuri\PortableCms\Conventional\Http\Html;
use Utsuri\PortableCms\Conventional\I18n\Translator;

/**
 * Under a term's label on its own page: how many records show it, that a new label changes it on
 * all of them, and what the new label does to its page address, as the profile routes it.
 */
final class TaxonomyTermNote
{
    public static function render(TermRenameNote $note, RecordTypeDefinition $type, RecordSnapshot $term, ProfileManifest $profile, Translator $t): string
    {
        $markup = '<div class="admin-term-note" data-term-note="' . Html::attribute('/records/' . $type->id . '/' . $term->id) . '" role="status" aria-live="polite">';
        foreach (self::lines($note, $type, $profile, $t) as $line) {
            $markup .= '<p>' . Html::text($line) . '</p>';
        }
        return $markup . '</div>';
    }

    /** @return list<string> */
    public static function lines(TermRenameNote $note, RecordTypeDefinition $type, ProfileManifest $profile, Translator $t): array
    {
        $singular = $t->inlineLabel($type->singularLabel);
        $lines = [$t->text('term.note.uses', ['count' => $note->uses, 'singular' => $singular])];
        if ($note->pending) {
            $lines[] = $t->text('term.note.pending');
        }
        $languages = [];
        foreach ($profile->localeDefinitions as $definition) {
            $languages[$definition->id] = $definition->label;
        }
        foreach ($note->addresses as $change) {
            if (!$note->published || $change->from === null) {
                $text = $change->to === null ? '' : $t->text('term.note.address', ['path' => $change->to]);
            } elseif ($change->from === $change->to) {
                $text = $t->text('term.note.address_same', ['path' => $change->from]);
            } else {
                $text = ($change->to === null ? $t->text('term.note.address_gone', ['path' => $change->from]) : $t->text('term.note.address_moves', ['from' => $change->from, 'to' => $change->to]))
                    . ' ' . ($change->keepingOld !== []
                        ? $t->text('term.note.old_kept', ['count' => count($change->keepingOld), 'path' => $change->from, 'name' => RecordLabels::label($change->keepingOld[0], $profile), 'terms' => $t->inlineLabel($type->label)])
                        : $t->text($note->redirects ? 'term.note.redirect' : 'term.note.no_redirect'))
                    . ($change->joining === [] || $change->to === null ? '' : ' ' . $t->text('term.note.joins', ['path' => $change->to, 'name' => RecordLabels::label($change->joining[0], $profile)]));
            }
            if ($text !== '') {
                $lines[] = count($note->addresses) > 1 ? $t->text('term.note.language', ['language' => $languages[$change->locale] ?? $change->locale, 'text' => $text]) : $text;
            }
        }
        return $lines;
    }
}
