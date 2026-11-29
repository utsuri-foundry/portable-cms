<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\View;

use Utsuri\PortableCms\Conventional\Content\ContentService;
use Utsuri\PortableCms\Conventional\Content\ProfileManifest;
use Utsuri\PortableCms\Conventional\Content\RecordLabels;
use Utsuri\PortableCms\Conventional\Http\Html;
use Utsuri\PortableCms\Conventional\I18n\Translator;
use Utsuri\PortableCms\Conventional\Media\LibraryMedia;
use Utsuri\PortableCms\Conventional\Media\MediaUse;

/** Where a file is used, as links, and the one confirmation before files are deleted. */
final class MediaDeletionView
{
    /**
     * One list item per use: the record or Website settings as a link, with the field or setting.
     * @param list<MediaUse> $uses
     */
    public static function useItems(array $uses, ProfileManifest $profile, ContentService $content, Translator $t): string
    {
        $items = '';
        foreach (self::useParts($uses, $profile, $content, $t) as [$link, $meta]) {
            $items .= '<li class="admin-list__item">' . $link . '<span class="admin-meta">' . $meta . '</span></li>';
        }
        return $items;
    }

    /**
     * The same uses on one line, for a row that already names the file.
     * @param list<MediaUse> $uses
     */
    public static function useLine(array $uses, ProfileManifest $profile, ContentService $content, Translator $t): string
    {
        $parts = array_map(static fn(array $part): string => $part[0] . ' <span class="admin-meta">(' . $part[1] . ')</span>', self::useParts($uses, $profile, $content, $t));
        return '<span class="admin-media-delete__uses"><span class="admin-meta">' . $t->html('media.usage.title') . ':</span> ' . implode(', ', $parts) . '</span>';
    }

    /**
     * @param list<MediaUse> $uses
     * @return list<array{0: string, 1: string}> Trusted link markup and escaped detail text.
     */
    private static function useParts(array $uses, ProfileManifest $profile, ContentService $content, Translator $t): array
    {
        $parts = [];
        foreach ($uses as $use) {
            if ($use->setting !== null) {
                $parts[] = ['<a href="/settings/publication">' . $t->html('media.usage.website') . '</a>',
                    $t->html(match ($use->setting) {
                        'logo' => 'branding.logo', 'dark_logo' => 'branding.dark_logo', default => 'holding.icon'
                    })];
                continue;
            }
            $type = $profile->type((string) $use->typeId);
            $record = $type === null ? null : $content->find($type->id, (string) $use->recordId);
            if ($type === null || $record === null) {
                continue;
            }
            $field = (string) $use->fieldId;
            foreach ($type->fields as $candidate) {
                if ($candidate->id === $use->fieldId) {
                    $field = $candidate->label;
                }
            }
            $parts[] = ['<a href="' . Html::url('/records/' . $record->typeId . '/' . $record->id) . '">' . Html::text($type->kind === 'singleton' ? $type->label : RecordLabels::label($record, $profile)) . '</a>',
                $t->html($use->readyOnly ? 'media.usage.ready_only' : 'media.usage.item', ['type' => $type->singularLabel, 'field' => $field])];
        }
        return $parts;
    }

    /** A file as one row: thumbnail and name, linked to its page, with an optional line beneath. */
    public static function fileRow(LibraryMedia $media, string $detail = ''): string
    {
        return '<li class="admin-list__item"><div class="admin-table__record admin-media-delete__file">' . str_replace('class="admin-thumbnail', 'class="admin-thumbnail--small admin-thumbnail', ReferenceControls::thumbnail($media))
            . '<span><a class="admin-table__title" href="' . Html::url('/media/' . $media->id) . '">' . Html::text($media->name) . '</a>' . $detail . '</span></div></li>';
    }

    /**
     * The media page's quiet Delete: a disclosure that is the confirmation, shown only for a file nothing uses.
     * @param list<MediaUse> $uses
     */
    public static function detailControls(LibraryMedia $media, array $uses, bool $busy, Translator $t): string
    {
        if ($uses !== []) {
            return '<p class="admin-meta">' . $t->html('media.delete.used') . '</p>';
        }
        if ($busy) {
            return '<p class="admin-meta">' . $t->html('media.delete.busy') . '</p>';
        }
        return '<details class="admin-rail-more admin-media-delete"><summary>' . $t->html('media.delete.title') . '</summary><p>' . $t->html('media.delete.help') . '</p>'
            . '<div class="admin-actions"><button type="submit" form="media-delete-form" class="admin-button--danger">' . $t->html('media.delete.submit') . '</button></div></details>';
    }

    /** The form the detail page's Delete submits, outside the details form. */
    public static function detailForm(LibraryMedia $media, string $csrf): string
    {
        return '<form id="media-delete-form" method="post" action="' . Html::url('/media/' . $media->id . '/delete') . '"><input type="hidden" name="_csrf" value="' . Html::attribute($csrf) . '"><input type="hidden" name="_confirmed" value="1"></form>';
    }

    /**
     * The library's review of selected files: those that go, with one button, and those that stay, with why.
     * @param list<LibraryMedia> $items
     * @param array<string, list<MediaUse>> $uses
     * @param list<string> $busy
     */
    public static function review(array $items, array $uses, array $busy, ProfileManifest $profile, ContentService $content, string $csrf, ?AdminChrome $chrome): string
    {
        $t = AdminShell::translator($chrome);
        $going = '';
        $staying = '';
        $hidden = '';
        foreach ($items as $media) {
            $used = $uses[$media->id] ?? [];
            if ($used !== []) {
                $staying .= self::fileRow($media, self::useLine($used, $profile, $content, $t));
            } elseif (in_array($media->id, $busy, true)) {
                $staying .= self::fileRow($media, '<span class="admin-meta">' . $t->html('media.delete.busy') . '</span>');
            } else {
                $going .= self::fileRow($media);
                $hidden .= '<input type="hidden" name="media_ids[]" value="' . $media->id . '">';
            }
        }
        $count = substr_count($hidden, '<input');
        $body = AdminShell::breadcrumbs([[$t->text('shell.group.content'), null], [$t->text('media.title'), '/media'], [$t->text('media.delete.review_title'), null]], $t)
            . AdminShell::header($t->text('media.delete.review_title'));
        if ($going !== '') {
            $body .= '<p>' . $t->html('media.delete.review_lede', ['count' => $count]) . '</p><ul class="admin-list">' . $going . '</ul>';
        }
        if ($staying !== '') {
            $body .= '<h2 class="admin-media-delete__heading">' . $t->html('media.delete.staying', ['count' => count($items) - $count]) . '</h2><ul class="admin-list">' . $staying . '</ul>';
        }
        $body .= '<form method="post" action="/media/delete"><input type="hidden" name="_csrf" value="' . Html::attribute($csrf) . '"><input type="hidden" name="_confirmed" value="1">' . $hidden
            . '<div class="admin-actions">' . ($going === '' ? '' : '<button type="submit" class="admin-button--danger">' . $t->html('media.delete.submit_count', ['count' => $count]) . '</button>')
            . '<a class="admin-button admin-button--quiet" href="/media">' . $t->html('media.delete.cancel') . '</a></div></form>';
        return AdminShell::application($t->text('media.delete.review_title'), TrustedHtml::fromEngineMarkup($body), $profile, 'media', 'standard', $chrome);
    }
}
