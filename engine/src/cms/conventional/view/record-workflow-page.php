<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\View;

use Utsuri\PortableCms\Conventional\Content\ProfileManifest;
use Utsuri\PortableCms\Conventional\Content\RecordSnapshot;
use Utsuri\PortableCms\Conventional\Content\RecordTypeDefinition;
use Utsuri\PortableCms\Conventional\Http\Html;
use Utsuri\PortableCms\Conventional\I18n\Message;
use Utsuri\PortableCms\Conventional\I18n\Translator;

final class RecordWorkflowPage
{
    public static function controls(RecordSnapshot $record, Translator $t, ?string $selected = null, bool $allowDelete = false): string
    {
        $options = '';
        foreach (['draft', 'published', 'archived'] as $state) {
            $options .= '<option value="' . $state . '"' . ($state === ($selected ?? $record->workflowState) ? ' selected' : '') . '>' . Html::text(AdminShell::stateLabel($state, $t)) . '</option>';
        }
        // Mark as ready is the next step; once scripts hide the native Save, the stylesheet makes it the primary action.
        $publish = $record->workflowState !== 'archived'
            ? '<button type="submit" class="admin-workflow__publish" form="record-publish-form" data-publish-changes' . ($record->workflowState === 'published' && !$record->hasUnpublishedChanges() ? ' hidden' : '') . '>' . $t->html($record->workflowState === 'published' ? 'workflow.publish_changes' : 'workflow.publish') . '</button>' : '';
        $draft = $record->workflowState === 'published' ? '<button type="submit" class="admin-button--quiet" form="record-draft-form" data-back-to-draft>' . $t->html('workflow.unpublish') . '</button>' : '';
        $discard = $record->workflowState === 'published' ? '<details class="admin-rail-more" data-keep-discard' . ($record->hasUnpublishedChanges() ? '' : ' hidden') . '><summary>' . $t->html('workflow.discard') . '</summary><p>' . $t->html('workflow.discard_help') . '</p><label><input type="checkbox" form="record-discard-form" name="_confirmed" value="1" required> ' . $t->html('workflow.discard_confirm') . '</label><button form="record-discard-form" type="submit">' . $t->html('workflow.discard') . '</button></details>' : '';
        return $publish . $draft . $discard . '<details class="admin-rail-more"' . ($selected === null ? '' : ' open') . '><summary>' . $t->html('workflow.change') . '</summary><p class="admin-meta">' . $t->html('workflow.help') . '</p>'
            . '<label>' . $t->html('workflow.state') . '<select form="record-status-form" name="_workflow_state">' . $options . '</select></label>'
            . '<button form="record-status-form" type="submit">' . $t->html('workflow.submit') . '</button></details>'
            . ($allowDelete && $record->workflowState === 'archived' ? '<a class="admin-rail-action admin-button--danger" href="' . Html::url('/records/' . $record->typeId . '/' . $record->id . '/delete') . '">' . $t->html('records.delete') . '</a>' : '');
    }

    public static function form(RecordSnapshot $record, string $csrf): string
    {
        $saved = '<input type="hidden" name="_edit_sequence" value="' . $record->editSequence . '"><input type="hidden" name="_csrf" value="' . Html::attribute($csrf) . '"><input type="hidden" name="_revision" value="' . $record->revisionNumber . '">';
        $intent = $saved . '<input type="hidden" name="_workflow_state" value="published">';
        $path = '/records/' . $record->typeId . '/' . $record->id . '/status';
        $publish = $record->workflowState !== 'archived' ? '<form id="record-publish-form" method="post" action="' . Html::url($path) . '">' . $intent . '</form>' : '';
        $draft = $record->workflowState === 'published' ? '<form id="record-draft-form" method="post" action="' . Html::url($path) . '">' . $saved . '<input type="hidden" name="_workflow_state" value="draft"></form>' : '';
        $discard = $record->workflowState === 'published' ? '<form id="record-discard-form" method="post" action="' . Html::url($path) . '">' . $intent . '<input type="hidden" name="_workflow_action" value="discard"></form>' : '';
        return $publish . $draft . $discard . '<form id="record-status-form" method="post" action="' . Html::url('/records/' . $record->typeId . '/' . $record->id . '/status') . '">'
            . '<input type="hidden" name="_edit_sequence" value="' . $record->editSequence . '"><input type="hidden" name="_csrf" value="' . Html::attribute($csrf) . '"><input type="hidden" name="_revision" value="' . $record->revisionNumber . '"></form>';
    }

    /** @param array<string, Message> $errors */
    public static function failure(ProfileManifest $profile, RecordTypeDefinition $type, RecordSnapshot $record, string $csrf, string $selected, array $errors, bool $conflict, ?AdminChrome $chrome): string
    {
        $t = AdminShell::translator($chrome);
        $path = '/records/' . $type->id . '/' . $record->id;
        $items = '';
        foreach ($errors as $fieldId => $message) {
            // Each refusal names its field and leads to it in the editor, as the editor's own summary does.
            $field = null;
            foreach ($type->fields as $candidate) {
                $field = $candidate->id === $fieldId ? $candidate : $field;
            }
            if ($field !== null && !isset($message->parameters['field']) && !str_starts_with($message->key, 'validation.detail')) {
                $message = new Message('validation.detail', ['field' => $field->label, 'detail' => $message]);
            }
            $text = Html::text(EditorialRecordLayout::fieldMessage($message, $field, $t));
            $items .= '<li>' . ($field === null ? $text : '<a href="' . Html::url($path . '#field-' . $field->id) . '">' . $text . '</a>') . '</li>';
        }
        $body = AdminShell::header($t->text('workflow.failed'))
            . '<section class="admin-notice admin-notice--danger" role="alert"><p>' . $t->html($conflict ? 'workflow.conflict' : 'workflow.invalid') . '</p><ul>' . $items . '</ul></section>'
            . '<p>' . $t->html('workflow.current', ['state' => AdminShell::stateLabel($record->workflowState, $t), 'revision' => (string) $record->revisionNumber]) . '</p>'
            . self::controls($record, $t, $selected) . self::form($record, $csrf)
            . '<p><a class="admin-button" href="' . Html::url($path) . '">' . $t->html('workflow.back') . '</a></p>';
        return AdminShell::application($t->text('workflow.failed'), TrustedHtml::fromEngineMarkup($body), $profile, $type->id, 'standard', $chrome);
    }
}
