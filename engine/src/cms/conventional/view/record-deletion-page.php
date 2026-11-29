<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\View;

use Utsuri\PortableCms\Conventional\Content\ContentService;
use Utsuri\PortableCms\Conventional\Content\ProfileManifest;
use Utsuri\PortableCms\Conventional\Content\RecordDeletionPlan;
use Utsuri\PortableCms\Conventional\Content\RecordLabels;
use Utsuri\PortableCms\Conventional\Content\RecordSnapshot;
use Utsuri\PortableCms\Conventional\Content\RecordTypeDefinition;
use Utsuri\PortableCms\Conventional\Http\Html;
use Utsuri\PortableCms\Conventional\Media\MediaLibrary;

/**
 * The only confirmation before an archived entry is deleted. It says what goes with it and what
 * stays, and names the pages that point to it, with links, when they stop the deletion.
 */
final class RecordDeletionPage
{
    public static function render(ProfileManifest $profile, RecordTypeDefinition $type, RecordSnapshot $record, RecordDeletionPlan $plan, ContentService $content, ?MediaLibrary $media, string $csrf, ?AdminChrome $chrome, bool $conflict = false): string
    {
        $t = AdminShell::translator($chrome);
        $title = RecordLabels::label($record, $profile);
        $list = '/records/' . $type->id;
        $body = AdminShell::breadcrumbs([[RecordPages::groupLabel($type, $t), null], [$type->label, $list], [$title, $list . '/' . $record->id], [$t->text('records.delete'), null]], $t)
            . AdminShell::header($t->text('record_delete.title', ['title' => $title]))
            . ($conflict ? '<p class="admin-notice admin-notice--warning" role="alert">' . $t->html('record_delete.conflict') . '</p>' : '');
        $back = '<p><a class="admin-button" href="' . Html::url($list) . '">' . $t->html('record_delete.back') . '</a></p>';
        if ($plan->blocked() === 'references') {
            $items = '';
            foreach ($plan->references as $reference) {
                $referencing = $profile->type($reference['typeId']);
                $source = $referencing === null ? null : $content->find($referencing->id, $reference['recordId']);
                if ($referencing !== null && $source !== null) {
                    // A single page such as the home page is named by its type; others by their title and type.
                    $single = $referencing->kind === 'singleton';
                    $items .= '<li class="admin-list__item"><a href="' . Html::url('/records/' . $referencing->id . '/' . $source->id) . '">' . Html::text($single ? $referencing->label : RecordLabels::label($source, $profile)) . '</a>' . ($single ? '' : '<span class="admin-meta">' . Html::text($referencing->singularLabel) . '</span>') . '</li>';
                }
            }
            $body .= '<section class="admin-notice admin-notice--warning" role="alert"><p>' . $t->html('record_delete.blocked.references') . '</p></section><ul class="admin-list">' . $items . '</ul>' . $back;
            return AdminShell::application($t->text('record_delete.title', ['title' => $title]), TrustedHtml::fromEngineMarkup($body), $profile, $type->id, 'standard', $chrome);
        }
        if ($plan->blocked() === 'busy') {
            $body .= '<p class="admin-notice admin-notice--warning" role="alert">' . $t->html('record_delete.blocked.busy') . '</p>' . $back;
            return AdminShell::application($t->text('record_delete.title', ['title' => $title]), TrustedHtml::fromEngineMarkup($body), $profile, $type->id, 'standard', $chrome);
        }
        $body .= '<p>' . $t->html('record_delete.lede') . '</p>';
        $deleted = '';
        foreach ($plan->deletes as $id) {
            $item = $media?->find($id);
            $deleted .= $item === null ? '' : MediaDeletionView::fileRow($item);
        }
        if ($deleted !== '') {
            $body .= '<h2 class="admin-media-delete__heading">' . $t->html('record_delete.files_deleted', ['count' => count($plan->deletes)]) . '</h2><ul class="admin-list">' . $deleted . '</ul>';
        }
        $kept = '';
        foreach ($plan->keeps as $id => $uses) {
            $item = $media?->find($id);
            $kept .= $item === null ? '' : MediaDeletionView::fileRow($item, MediaDeletionView::useLine($uses, $profile, $content, $t));
        }
        if ($kept !== '') {
            $body .= '<h2 class="admin-media-delete__heading">' . $t->html('record_delete.files_kept', ['count' => count($plan->keeps)]) . '</h2><ul class="admin-list">' . $kept . '</ul>';
        }
        if ($plan->uploads > 0) {
            $body .= '<p class="admin-meta">' . $t->html('record_delete.uploads', ['count' => $plan->uploads]) . '</p>';
        }
        $body .= '<form method="post" action="' . Html::url($list . '/' . $record->id . '/delete') . '"><input type="hidden" name="_csrf" value="' . Html::attribute($csrf) . '">'
            . '<input type="hidden" name="_revision" value="' . $record->revisionNumber . '"><input type="hidden" name="_edit_sequence" value="' . $record->editSequence . '">'
            . '<div class="admin-actions"><button type="submit" class="admin-button--danger">' . $t->html('record_delete.submit') . '</button>'
            . '<a class="admin-button admin-button--quiet" href="' . Html::url($list) . '">' . $t->html('record_delete.cancel') . '</a></div></form>';
        return AdminShell::application($t->text('record_delete.title', ['title' => $title]), TrustedHtml::fromEngineMarkup($body), $profile, $type->id, 'standard', $chrome);
    }
}
