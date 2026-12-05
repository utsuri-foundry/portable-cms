<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\View;

use Utsuri\PortableCms\Conventional\Content\EditorialControls;
use Utsuri\PortableCms\Conventional\Content\EditorialForm;
use Utsuri\PortableCms\Conventional\Content\FieldDefinition;
use Utsuri\PortableCms\Conventional\Content\LocaleCoverage;
use Utsuri\PortableCms\Conventional\Content\ProfileManifest;
use Utsuri\PortableCms\Conventional\Content\RecordLabels;
use Utsuri\PortableCms\Conventional\Content\RecordSnapshot;
use Utsuri\PortableCms\Conventional\Content\RecordTypeDefinition;
use Utsuri\PortableCms\Conventional\Http\Html;
use Utsuri\PortableCms\Conventional\Http\Request;
use Utsuri\PortableCms\Conventional\I18n\Message;
use Utsuri\PortableCms\Conventional\I18n\Translator;

/** One page of a collection list after native search and status filtering. */
final readonly class RecordListing
{
    /**
     * @param list<RecordSnapshot> $records
     * @param array<string, int> $states Totals by workflow state before filtering.
     * @param ?\Closure(RecordSnapshot): string $thumbnail Trusted engine thumbnail markup.
     * @param array<string, int> $usage Incoming references for taxonomy terms.
     * @param string $done What the row menu just did: draft, archived or deleted.
     */
    public function __construct(
        public array $records,
        public string $query = '',
        public string $state = '',
        public array $states = [],
        public int $page = 1,
        public bool $hasNext = false,
        public ?\Closure $thumbnail = null,
        public array $usage = [],
        public string $done = '',
    ) {}
}

final class RecordPages
{
    /** Every record type, whatever its kind, is listed under Content in the sidebar and in breadcrumbs. */
    public static function groupLabel(RecordTypeDefinition $type, ?Translator $translator = null): string
    {
        return ($translator ?? Translator::english())->text('shell.group.content');
    }

    public static function listing(ProfileManifest $profile, RecordTypeDefinition $type, RecordListing $listing, ?AdminChrome $chrome, string $csrfToken = ''): string
    {
        $t = AdminShell::translator($chrome);
        $taxonomy = $type->kind === 'taxonomy';
        $languages = !$taxonomy && count($profile->locales) > 1 && LocaleCoverage::localized($type);
        $base = '/records/' . $type->id;
        $rows = '';
        foreach ($listing->records as $record) {
            $url = $base . '/' . $record->id;
            $title = RecordLabels::label($record, $profile);
            $thumbnail = $listing->thumbnail === null ? '' : ($listing->thumbnail)($record);
            $rows .= '<tr><td data-column="title"><div class="admin-table__record">' . $thumbnail . '<span><a class="admin-table__title" href="' . Html::url($url) . '">'
                . Html::text($title) . '</a><span class="admin-table__sub">' . Html::text(self::subtitle($record, $profile, $t)) . '</span></span></div></td>';
            if ($languages) {
                $rows .= '<td data-column="languages">' . self::coverage($type, $record->body, $profile, $t) . '</td>';
            }
            if ($taxonomy) {
                $rows .= '<td data-column="used_by">' . $t->html('records.used_by_count', ['count' => $listing->usage[$record->id] ?? 0]) . '</td>';
            }
            $rows .= '<td data-column="status">' . AdminShell::status($record->hasUnpublishedChanges() ? 'published_changes' : $record->workflowState, null, $t) . '</td>'
                . '<td data-column="updated">' . AdminShell::time($record->updatedAt, $chrome?->now, $t) . '</td>'
                . '<td data-column="actions">' . ($csrfToken === '' ? '' : self::rowMenu($record, $type, $url, $title, $csrfToken, $t, $type->kind !== 'singleton' && $chrome?->role !== 'editor')) . '</td></tr>';
        }
        $singular = $t->inlineLabel($type->singularLabel);
        $plural = $t->inlineLabel($type->label);
        $filtered = $listing->query !== '' || $listing->state !== '';
        $records = $rows === ''
            ? '<div class="admin-section admin-empty"><h2>' . $t->html($filtered ? 'records.empty.filtered' : 'records.empty.title', ['plural' => $plural]) . '</h2>'
                . '<p class="admin-meta">' . ($filtered ? $t->html('records.empty.filtered_help') : $t->html('records.empty.help', ['singular' => $singular])) . '</p>'
                . ($filtered ? '<a class="admin-button" href="' . Html::url($base) . '">' . $t->html('records.clear_filters') . '</a>' : '') . '</div>'
            : '<div class="admin-table-wrap"><table class="admin-table"><thead><tr><th scope="col">' . $t->html('records.column.title') . '</th>'
                . ($languages ? '<th scope="col">' . $t->html('records.column.languages') . '</th>' : '') . ($taxonomy ? '<th scope="col">' . $t->html('records.column.used_by') . '</th>' : '')
                . '<th scope="col">' . $t->html('records.column.status') . '</th><th scope="col">' . $t->html('records.column.updated') . '</th><th scope="col"><span class="admin-visually-hidden">' . $t->html('records.column.actions') . '</span></th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        $total = array_sum(array_intersect_key($listing->states, array_flip(['draft', 'published', 'archived'])));
        $toolbar = '<form class="admin-toolbar" method="get" action="' . Html::url($base) . '" role="search">'
            . '<label class="admin-visually-hidden" for="record-query">' . $t->html('records.search.label', ['plural' => $plural]) . '</label>'
            . '<input type="search" id="record-query" name="q" maxlength="100" placeholder="' . $t->html('records.search.label', ['plural' => $plural]) . '" value="' . Html::attribute($listing->query) . '">'
            . ($listing->state === '' ? '' : '<input type="hidden" name="status" value="' . Html::attribute($listing->state) . '">')
            . '<button type="submit">' . $t->html('records.search.submit') . '</button>';
        if (count($listing->states) > 1) {
            $toolbar .= '<span class="admin-toolbar__spacer"></span><nav class="admin-segmented" aria-label="' . $t->html('records.filter.label') . '">'
                . self::filterLink($base, $listing->query, '', $t->text('records.filter.all'), $total, $listing->state === '');
            foreach ($listing->states as $state => $count) {
                $toolbar .= self::filterLink($base, $listing->query, $state, AdminShell::stateLabel($state, $t), $count, $listing->state === $state);
            }
            $toolbar .= '</nav>';
        }
        $toolbar .= '</form>';
        $pagination = $listing->page > 1 || $listing->hasNext
            ? '<nav class="admin-pagination" aria-label="' . $t->html('records.pages.label') . '"><span>' . $t->html('records.pages.current', ['page' => (string) $listing->page]) . '</span>'
                . ($listing->page > 1 ? '<a class="admin-button admin-button--small" href="' . Html::url($base . '?' . http_build_query(['q' => $listing->query, 'status' => $listing->state, 'page' => $listing->page - 1])) . '">' . $t->html('records.pages.previous') . '</a>' : '')
                . ($listing->hasNext ? '<a class="admin-button admin-button--small" href="' . Html::url($base . '?' . http_build_query(['q' => $listing->query, 'status' => $listing->state, 'page' => $listing->page + 1])) . '">' . $t->html('records.pages.next') . '</a>' : '') . '</nav>'
            : '';
        $intro = '<p class="admin-meta">' . $t->html('records.total', ['count' => (string) $total, 'noun' => $total === 1 ? $singular : $plural]) . '</p>';
        $body = AdminShell::breadcrumbs([[self::groupLabel($type, $t), null], [$type->label, null]], $t)
            . AdminShell::header($type->label, $intro, '<a class="admin-button admin-button--primary" href="' . Html::url($base . '/new') . '">' . $t->html('records.new', ['singular' => $singular]) . '</a>')
            . ($listing->done === '' ? '' : '<p class="admin-notice" role="status">' . $t->html('records.done.' . $listing->done) . '</p>')
            . $toolbar . $records . $pagination;
        return AdminShell::application($type->label, TrustedHtml::fromEngineMarkup($body), $profile, $type->id, 'wide', $chrome);
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, Message> $errors
     * @param array<string, list<RecordSnapshot>> $choices
     * @param array<string, list<array{media: \Utsuri\PortableCms\Conventional\Media\LibraryMedia, jobId: ?string}>> $uploadDescriptions
     */
    public static function form(
        string $csrfToken,
        ProfileManifest $profile,
        RecordTypeDefinition $type,
        array $values,
        ?RecordSnapshot $record,
        array $errors,
        ?RecordSnapshot $conflict,
        ?int $submittedRevision,
        array $choices,
        bool $mediaUploadEnabled,
        bool $technicalData,
        ?ReferenceControls $referenceControls,
        bool $pendingControls,
        bool $structureChanged,
        ?CompositionEditor $compositionEditor,
        ?AdminChrome $chrome,
        string $assistancePanel = '',
        ?Message $mediaNotice = null,
        array $uploadDescriptions = [],
        string $scheduleNotice = '',
        ?int $submittedEditSequence = null,
        ?bool $exactHasPage = null,
    ): string {
        $t = AdminShell::translator($chrome);
        $editing = $record !== null;
        $singular = $t->inlineLabel($type->singularLabel);
        $label = $editing ? RecordLabels::label($record, $profile) : $t->text('records.new', ['singular' => $singular]);
        if ($editing && $type->kind === 'singleton') {
            $label = $type->label;
        }
        $action = '/records/' . $type->id . ($editing ? '/' . $record->id : '');
        $summary = $scheduleNotice;
        if ($errors !== []) {
            $items = '';
            foreach ($errors as $fieldId => $message) {
                $field = null;
                foreach ($type->fields as $candidate) {
                    $field = $candidate->id === $fieldId ? $candidate : $field;
                }
                $field ??= EditorialControls::nestedDefinition($type, $profile, $values, $fieldId);
                $items .= '<li><a href="#field-' . Html::attribute($fieldId) . '">' . Html::text(EditorialRecordLayout::fieldMessage($message, $field, $t)) . '</a></li>';
            }
            $summary .= '<section class="admin-notice admin-notice--danger" role="alert" tabindex="-1" data-validation-summary aria-labelledby="validation-heading">'
                . '<h2 id="validation-heading">' . $t->html('editor.validation.title') . '</h2><ul>' . $items . '</ul></section>';
        }
        $conflictMarkup = $conflict === null ? '' : self::conflict($profile, $type, $record, $conflict, $submittedRevision, $referenceControls, $t);
        $compositionEditor ??= new CompositionEditor($profile, $type, new Request('GET', $action), null, $profile->designRegistries, translator: $t);
        // Media links lead back to this record; images just uploaded open their description cards in their rows.
        $opened = [];
        foreach ($uploadDescriptions as $items) {
            foreach ($items as $item) {
                $opened[] = $item['media']->id;
            }
        }
        $referenceControls = $referenceControls?->forRecord($type, $record, $opened);
        // A new record's fields upload as a saved record's do: the first upload keeps the record first.
        $uploads = $mediaUploadEnabled;
        // Each image and video field owns its upload; the library panel appears only when no field does.
        $tileFields = [];
        $videoTiles = false;
        foreach ($uploads && $referenceControls !== null ? $type->fields : [] as $candidate) {
            if ($candidate->type === 'media_references' && !$candidate->localized) {
                $tileFields[] = $candidate->id;
            }
            $videoTiles = $videoTiles || $candidate->type === 'video_reference';
        }
        // A new record becomes its own page in place when automatic keeping creates it, never by a
        // reload a later keep could race: what only a kept record offers is drawn for the Draft it
        // will be, hidden, at addresses under the new record's, which keeping turns into the record's.
        $kept = $record ?? new RecordSnapshot('new', $type->id, 'draft', '', 1, [], new \DateTimeImmutable('@0'));
        $later = static fn(string $markup): string => $record === null && $markup !== '' ? '<div class="admin-after-create" data-after-create hidden>' . $markup . '</div>' : $markup;
        $unbound = $uploads && $tileFields === [] && !$videoTiles;
        $describing = $referenceControls !== null || $unbound;
        // The slug is edited inside the address it makes; a draft's slug follows its title until the editor writes one.
        $slugField = \Utsuri\PortableCms\Conventional\Content\RecordSlugs::field($type);
        $titleField = \Utsuri\PortableCms\Conventional\Content\RecordSlugs::titleField($type);
        $addressPrefix = '…/' . ($type->route === null ? '' : $type->route . '/');
        $slugFrom = $titleField !== null && ($record === null || $record->workflowState === 'draft') ? 'field-' . $titleField->id . ($titleField->localized ? '-' : '') : '';
        $parts = EditorialRecordLayout::parts(
            $type,
            $values,
            $errors,
            static fn(FieldDefinition $field, mixed $value, ?string $error): string => match (true) {
                $uploads && $field->type === 'video_reference' && $referenceControls !== null => FieldHint::render($referenceControls->field($field, $value, $error, self::uploadPanel($csrfToken, $type, $record, $t, $profile, $referenceControls->videoUploads(), $field->id, $submittedRevision, wake: $referenceControls->pageWake())), $field, $t),
                in_array($field->id, $tileFields, true) && $referenceControls !== null => FieldHint::render($referenceControls->field($field, $value, $error, self::uploadPanel($csrfToken, $type, $record, $t, $profile, $referenceControls->videoUploads(), $field->id, $submittedRevision, $referenceControls->pageWake())), $field, $t),
                $field->type === 'group' && isset($field->settings['searchSharing']) && $referenceControls !== null => FieldHint::render($referenceControls->searchSharing($type, $field, $values, $error, static fn(FieldDefinition $child, mixed $childValue): string => self::field($child, $childValue, null, $profile, [], $referenceControls, null, $t)), $field, $t),
                default => self::field($field, $value, $error, $profile, $choices[$field->id] ?? [], $referenceControls, $compositionEditor, $t, $field === $slugField ? $addressPrefix : '', $errors, $field === $slugField ? $slugFrom : '')
                    // A term's label says, under it, where else the term shows and what a new label does to its page.
                    . ($type->kind === 'taxonomy' && $field->id === 'label' && $record !== null && $referenceControls !== null ? $referenceControls->termNote($type, $record, $values) : ''),
            },
            $technicalData,
            $errors !== [] || $conflict !== null ? ($record === null ? [] : $record->body) : null,
            [...($unbound ? ['media' => $later(self::uploadPanel($csrfToken, $type, $record, $t, $profile, $referenceControls?->videoUploads(), wake: $referenceControls?->pageWake()))] : [])],
            $t,
        );
        $revision = $editing
            ? '<input type="hidden" name="_revision" value="' . Html::attribute((string) ($conflict === null ? ($submittedRevision ?? $record->revisionNumber) : $record->revisionNumber)) . '">'
            : '';
        $revision .= '<input type="hidden" name="_edit_sequence" value="' . ($record->editSequence ?? 0) . '">';
        if ($conflict !== null) {
            $revision .= '<input type="hidden" name="_editor_base_revision" value="' . Html::attribute((string) ($submittedRevision ?? $record->revisionNumber)) . '">';
            $revision .= '<input type="hidden" name="_editor_base_sequence" value="' . ($submittedEditSequence ?? $record->editSequence) . '">';
        }
        $status = $errors !== [] ? $t->text('editor.status.invalid')
            : ($conflict !== null ? $t->text('editor.status.conflict')
            : ($structureChanged ? $t->text('client.editor.unsaved')
            : ($pendingControls ? $t->text('editor.status.pending')
            : ($editing ? $t->text('editor.status.saved', ['time' => self::lowered(AdminShell::timeText($record->updatedAt, $chrome?->now, $t))]) : $t->text('editor.status.new')))));
        // The state with one sentence on what it means; the header already says when the record was saved.
        $state = $kept->hasUnpublishedChanges() ? 'published_changes' : $kept->workflowState;
        $stateHelp = match ($state) {
            'draft' => $t->html('editor.state_help.draft'),
            'published' => $t->html('editor.state_help.published'),
            'published_changes' => $t->html('editor.state_help.published_changes'),
            'archived' => $t->html('editor.state_help.archived'),
            default => '',
        };
        $facts = '<div class="admin-rail-state"><span class="admin-rail-state__label">' . $t->html('editor.state') . '</span><strong data-record-state>' . Html::text(AdminShell::stateLabel($state, $t)) . '</strong>'
                . '<span class="admin-meta" data-record-state-help>' . $stateHelp . '</span></div>';
        $localized = count($profile->locales) > 1 && LocaleCoverage::localized($type);
        $live = $chrome !== null && !in_array('live-preview', $chrome->unavailable, true);
        $liveEndpoint = '/records/' . $type->id . '/' . $kept->id . '/live-preview';
        // Without scripts the fallback opens the same render in a new tab; the island swaps it for the workspace toggle.
        $liveControls = $live ? '<button type="button" data-live-toggle data-script-control="editor" aria-pressed="false" aria-controls="live-preview" aria-describedby="record-live-help" hidden>' . $t->html('live.toggle') . '</button>'
            . '<button type="submit" class="admin-button--quiet" data-live-fallback data-script-fallback="editor" formaction="' . Html::url($liveEndpoint) . '" formtarget="_blank" formnovalidate aria-describedby="record-live-help">' . $t->html('live.fallback') . '</button><span id="record-live-help" class="admin-visually-hidden">' . $t->html('exact.live_help') . '</span>' : '';
        $exact = $chrome !== null && !in_array('previews', $chrome->unavailable, true);
        $exactControl = $exact ? '<button type="submit" data-exact-preview form="record-exact-preview-form" formnovalidate aria-describedby="record-exact-help record-save-status">'
            . $t->html($exactHasPage === false ? 'exact.open_home' : 'exact.open') . '</button><span id="record-exact-help" class="admin-visually-hidden">' . $t->html('exact.description') . '</span>' : '';
        $previewControls = $liveControls === '' && $exactControl === '' ? '' : '<div class="admin-preview-actions">' . $liveControls . $exactControl . '</div>';
        if ($exact) {
            $previewControls .= '<span class="admin-help" role="status" aria-live="polite" data-exact-status></span><p class="admin-help" data-exact-save-first' . ($conflict === null ? ' data-script-fallback="editor"' : '') . '>' . $t->html('exact.save_first') . '</p>';
        }
        $scriptStatus = $record !== null && $errors === [] && $conflict === null && !$structureChanged && !$pendingControls
            ? $t->text('client.keep.saved', ['time' => $t->date($record->updatedAt, 'format.time', $chrome?->now?->getTimezone() ?? $record->updatedAt->getTimezone())]) : null;
        $statusMarkup = $scriptStatus === null ? Html::text($status)
            : '<span data-script-fallback="editor">' . Html::text($status) . '</span><span data-script-control="editor" hidden>' . Html::text($scriptStatus) . '</span>';
        // One card for saving and the state with its next step, one for the two previews, then the sections and languages.
        $duplicable = $type->kind !== 'singleton' && $conflict === null;
        $rail = '<aside class="admin-editor__rail" aria-label="' . $t->html('editor.rail') . '"><div class="admin-save-bar"><p id="record-save-status" tabindex="-1" class="admin-save-bar__status" role="status" data-save-status>' . $statusMarkup . '</p>'
            . '<button type="submit" class="admin-button--primary" data-record-save' . ($conflict === null ? ' data-script-fallback="editor"' : '') . '>' . ($conflict === null ? $t->html($record !== null && $record->workflowState !== 'draft' ? 'workflow.save' : 'editor.save') : $t->html('editor.save_over', ['revision' => (string) $conflict->revisionNumber])) . '</button>'
            . '<button type="button" data-keep-retry hidden>' . $t->html('client.keep.retry') . '</button><span class="admin-visually-hidden" role="status" aria-live="polite" data-keep-announcement></span>'
            . $later($facts . ($chrome?->role === 'editor' ? '' : RecordWorkflowPage::controls($kept, $t, allowDelete: $type->kind === 'collection'))
            . ($duplicable ? '<button type="submit" class="admin-rail-action" form="record-duplicate-form">' . $t->html('records.duplicate') . '</button>' : '')
            // With scripts, an action that would leave a value keeping refused says here why it waits.
            . '<p class="admin-help" role="status" data-action-blocked></p>') . '</div>'
            . ($previewControls === '' ? '' : '<div class="admin-rail-card admin-preview-card">' . $previewControls . '</div>') . $parts['properties']
            . '<nav class="admin-outline admin-rail-card" aria-label="' . $t->html('editor.sections') . '"><h2>' . $t->html('editor.outline') . '</h2><ul>' . $parts['outline'] . '</ul></nav>'
            . ($localized ? self::coverageCard($type, $values, $profile, $t) : '') . '</aside>';
        $switcher = '';
        if ($localized) {
            foreach ($profile->localeDefinitions as $locale) {
                $switcher .= '<button type="button" data-locale-tab="' . Html::attribute($locale->id) . '" aria-pressed="' . ($locale->id === $profile->locales[0] ? 'true' : 'false') . '" tabindex="' . ($locale->id === $profile->locales[0] ? '0' : '-1') . '">'
                    . '<span class="admin-dot" data-locale-dot aria-hidden="true"></span>' . Html::text($locale->label) . '</button>';
            }
            $switcher = '<div class="admin-segmented admin-record-locales" role="group" aria-label="' . $t->html('editor.language') . '" data-record-locale-switcher data-script-control="editor" hidden>' . $switcher . '</div>';
        }
        $meta = '<p class="admin-meta-line">' . AdminShell::status($state, null, $t) . '<span aria-hidden="true">·</span><span>'
            . $t->markup('editor.meta.saved', [], ['time' => $editing ? AdminShell::time($record->updatedAt, $chrome?->now, $t) : '<time data-record-saved-time></time>']) . '</span></p>';
        if (!$editing) {
            $meta = '<p class="admin-meta-line" data-before-create>' . $t->html('editor.meta.unsaved', ['type' => $type->singularLabel]) . '</p>' . $later($meta);
        }
        $trail = [[self::groupLabel($type, $t), null]];
        if ($type->kind !== 'singleton') {
            $trail[] = [$type->label, '/records/' . $type->id];
        }
        $trail[] = [$label, null];
        $upload = $unbound ? '<form id="media-upload-form" method="post" enctype="multipart/form-data" action="' . Html::url('/records/' . $type->id . '/' . $kept->id . '/upload') . '">'
            . '<input type="hidden" name="_csrf" value="' . Html::attribute($csrfToken) . '"><input type="hidden" name="_revision" value="' . $kept->revisionNumber . '"></form>' : '';
        if ($unbound && !in_array('media', $parts['placed'], true)) {
            $upload .= $later('<section class="admin-section" aria-label="' . $t->html('editor.upload.section') . '">' . self::uploadPanel($csrfToken, $type, $record, $t, $profile, $referenceControls?->videoUploads(), wake: $referenceControls?->pageWake()) . '</section>');
        }
        $body = AdminShell::breadcrumbs($trail, $t) . AdminShell::header($label, $meta, $switcher) . $summary . $conflictMarkup
            . ($mediaNotice === null ? '' : '<p class="admin-notice" role="status" data-media-upload-result>' . Html::text($t->message($mediaNotice)) . '</p>')
            . '<form class="admin-form" data-editorial-form data-autosave="true" data-saved-at="' . ($record === null ? '' : Html::attribute($record->updatedAt->format(DATE_ATOM))) . '" data-messages="' . $t->bundleAttribute('client') . '"' . ($editing ? '' : ' data-new-address="' . Html::url('/records/' . $type->id . '/' . $kept->id) . '"') . ' data-pending-input="' . ($errors !== [] || $conflict !== null || $pendingControls || $structureChanged ? 'true' : 'false') . '" method="post" action="' . Html::url($action) . '">'
            . '<input type="hidden" name="_csrf" value="' . Html::attribute($csrfToken) . '">' . $revision
            . '<div class="admin-editor"><div class="admin-editor__main">' . $parts['sections'] . $assistancePanel . '</div>' . $rail . '</div>'
            . (array_filter($type->fields, static fn(FieldDefinition $field): bool => $field->required) === [] ? '' : FieldHelp::requiredLegend($t))
            . '<input type="hidden" name="_editorial_end" value="1"></form>'
            . ($exact ? '<form id="record-exact-preview-form" method="post" action="' . Html::url('/records/' . $type->id . '/' . $kept->id . '/exact-preview') . '" target="_blank" rel="noopener"><input type="hidden" name="_csrf" value="' . Html::attribute($csrfToken) . '"><input type="hidden" name="_exact_locale" value="' . Html::attribute($profile->defaultLocale) . '"></form>' : '')
            . ($live ? self::livePane($liveEndpoint, $profile, $t) : '') . ($chrome?->role === 'editor' ? '' : RecordWorkflowPage::form($kept, $csrfToken)) . $upload
            . ($duplicable ? '<form id="record-duplicate-form" method="post" action="' . Html::url('/records/' . $type->id . '/' . $kept->id . '/duplicate') . '"><input type="hidden" name="_csrf" value="' . Html::attribute($csrfToken) . '"></form>' : '')
            // Descriptions are media data: they keep themselves through their own form, never with the record.
            . ($describing ? MediaDescriptionsForm::host($profile, $t, $csrfToken) . '<script type="module" src="' . Html::url(AdminAssets::url('media-descriptions.js')) . '"></script>' : '')
            . '<script type="module" data-admin-enhancement="editor" src="' . Html::url(AdminAssets::url('editorial-form.js')) . '"></script>'
            . ($uploads ? '<script type="module" src="' . Html::url(AdminAssets::url('resumable-upload.js')) . '"></script>' : '');
        return AdminShell::application($label, TrustedHtml::fromEngineMarkup(self::languageVisibility($body, $profile, $errors === [])), $profile, $type->id, 'editor', $chrome);
    }

    /**
     * The live preview workspace, inert until the island opens it. Frames run the site's own
     * scripts in an opaque origin; the token documents also carry a sandbox policy of their own.
     */
    private static function livePane(string $endpoint, ProfileManifest $profile, Translator $t): string
    {
        $frames = '';
        foreach (['a', 'b'] as $index => $name) {
            $frames .= '<iframe name="live-preview-' . $name . '" title="' . $t->html('live.frame') . '" sandbox="allow-scripts allow-popups allow-popups-to-escape-sandbox"'
                . ' referrerpolicy="no-referrer" data-live-frame' . ($index === 0 ? '' : ' hidden') . '></iframe>';
        }
        $screens = '';
        foreach (['desktop' => 1440, 'tablet' => 768, 'phone' => 390] as $screen => $width) {
            $screens .= '<button type="button" data-live-screen="' . $width . '" aria-pressed="' . ($screen === 'desktop' ? 'true' : 'false') . '">' . $t->html('live.screen.' . $screen) . '</button>';
        }
        return '<link rel="stylesheet" href="' . Html::url(AdminAssets::url('live-preview.css')) . '"><section class="admin-live" id="live-preview" data-live-preview data-endpoint="' . Html::url($endpoint) . '" data-default-locale="' . Html::attribute($profile->defaultLocale) . '"'
            . ' aria-labelledby="live-preview-heading" hidden><h2 class="admin-visually-hidden" id="live-preview-heading">' . $t->html('live.region') . '</h2>'
            . '<div class="admin-live__bar">'
            . '<div class="admin-segmented admin-live__modes" role="group" aria-label="' . $t->html('live.mode.label') . '">'
            . '<button type="button" data-live-mode="edit" aria-pressed="false">' . $t->html('live.mode.edit') . '</button>'
            . '<button type="button" data-live-mode="preview" aria-pressed="true">' . $t->html('live.mode.preview') . '</button></div>'
            . '<label class="admin-live__page"><span>' . $t->html('live.page.label') . '</span><select data-live-page>'
            . '<option value="record">' . $t->html('live.page.record') . '</option><option value="home">' . $t->html('live.page.home') . '</option></select></label>'
            . '<div class="admin-segmented admin-live__screens" role="group" aria-label="' . $t->html('live.screen.label') . '">' . $screens . '</div>'
            . '<span class="admin-live__actions"><a class="admin-button admin-button--small" data-live-open target="_blank" rel="noopener" aria-disabled="true">' . $t->html('live.open') . '</a>'
            . '<button type="button" class="admin-button--small admin-button--quiet" data-live-close>' . $t->html('live.close') . '</button></span></div>'
            . '<div class="admin-live__state"><p class="admin-live__status" role="status" data-live-status></p>'
            . '<button type="button" class="admin-button--small" data-live-update hidden>' . $t->html('live.update') . '</button></div>'
            . '<div class="admin-live__stage" data-live-stage><div class="admin-live__box" data-live-box>' . $frames . '</div></div></section>'
            . '<div class="admin-live-separator" role="separator" aria-orientation="vertical" tabindex="0" aria-label="' . $t->html('live.separator') . '"'
            . ' aria-controls="live-preview" aria-valuemin="20" aria-valuemax="60" aria-valuenow="30" data-live-separator hidden></div>';
    }

    /**
     * A row's native actions menu. Its forms leave the row's link alone and work without scripts.
     * Owners and administrators also archive, bring back to draft and, once archived, delete a collection entry.
     */
    private static function rowMenu(RecordSnapshot $record, RecordTypeDefinition $type, string $url, string $title, string $csrfToken, Translator $t, bool $statusActions): string
    {
        $csrf = '<input type="hidden" name="_csrf" value="' . Html::attribute($csrfToken) . '">';
        $actions = '<form method="post" action="' . Html::url($url . '/duplicate') . '">' . $csrf . '<button type="submit" class="admin-button--small">' . $t->html('records.duplicate') . '</button></form>';
        if ($statusActions) {
            $state = $record->workflowState === 'archived' ? 'draft' : 'archived';
            $actions .= '<form method="post" action="' . Html::url($url . '/status') . '">' . $csrf . '<input type="hidden" name="_revision" value="' . $record->revisionNumber . '"><input type="hidden" name="_edit_sequence" value="' . $record->editSequence . '">'
                . '<input type="hidden" name="_workflow_state" value="' . $state . '"><input type="hidden" name="_return" value="list"><button type="submit" class="admin-button--small">' . $t->html($state === 'draft' ? 'workflow.unpublish' : 'records.archive') . '</button></form>';
            if ($record->workflowState === 'archived' && $type->kind === 'collection') {
                $actions .= '<a class="admin-button admin-button--small admin-button--danger" href="' . Html::url($url . '/delete') . '">' . $t->html('records.delete') . '</a>';
            }
        }
        return '<details class="admin-table__menu" data-row-menu><summary aria-label="' . $t->html('records.row_actions', ['title' => $title]) . '"><span aria-hidden="true">⋯</span></summary>'
            . '<div class="admin-table__actions">' . $actions . '</div></details>';
    }

    /** @param list<RecordSnapshot> $choices
     * @param array<string, Message> $errors
     */
    public static function field(
        FieldDefinition $field,
        mixed $value,
        ?string $error,
        ProfileManifest $profile,
        array $choices = [],
        ?ReferenceControls $referenceControls = null,
        ?CompositionEditor $compositionEditor = null,
        ?Translator $translator = null,
        string $addressPrefix = '',
        array $errors = [],
        string $slugFrom = '',
    ): string {
        return self::languageVisibility(FieldHint::render(self::control($field, $value, $error, $profile, $choices, $referenceControls, $compositionEditor, $translator, $addressPrefix, $errors, $slugFrom), $field, $translator), $profile);
    }

    /** @param list<RecordSnapshot> $choices
     * @param array<string, Message> $errors
     */
    private static function control(FieldDefinition $field, mixed $value, ?string $error, ProfileManifest $profile, array $choices, ?ReferenceControls $referenceControls, ?CompositionEditor $compositionEditor, ?Translator $translator, string $addressPrefix, array $errors, string $slugFrom = ''): string
    {
        $t = $translator ?? Translator::english();
        if ($field->type === 'blocks') {
            return BlocksControls::field(
                $field,
                $value,
                $profile,
                static fn(FieldDefinition $child, mixed $childValue, ?string $childError, FieldDefinition $group): string => self::field($child, $childValue, $childError, $profile, [], $referenceControls, $compositionEditor?->within($group->fields), $t),
                $error,
                $errors,
                $t,
            );
        }
        if ($field->type === 'composition' && $compositionEditor !== null) {
            return $compositionEditor->field($field, $value, $error);
        }
        if (in_array($field->type, ['group', 'repeatable_group'], true)) {
            return GroupControls::field(
                $field,
                $value,
                $profile,
                static fn(FieldDefinition $child, mixed $childValue): string => self::field($child, $childValue, null, $profile, [], $referenceControls, null, $t),
                $error,
                $referenceControls?->focusAttributes($field->id) ?? '',
                $t,
            );
        }
        if ($referenceControls !== null && in_array($field->type, ['record_reference', 'record_references', 'taxonomy_references', 'media_references', 'video_reference', 'vimeo_video'], true)) {
            return $referenceControls->field($field, $value, $error);
        }
        if ($field->type === 'video_reference') {
            return VideoReferenceControl::field($field, $value, $error, $profile, new Request('GET', '/'), null, $t);
        }
        if ($field->type === 'vimeo_video') {
            return VimeoVideoControl::field($field, $value, $error, $profile, new Request('GET', '/'), null, $t);
        }
        if ($field->type === 'web_address') {
            return WebAddressControl::field($field, $value, $error, $profile, $t);
        }
        if ($field->type === 'rich_text') {
            return RichTextEditor::field($field, $value, $error, $profile, $t);
        }
        $fieldId = 'field-' . $field->id;
        $required = $field->required ? ' required' : '';
        $invalid = $error !== null ? ' aria-invalid="true" aria-describedby="error-' . Html::attribute($field->id) . '"' : '';
        $errorMarkup = $error !== null ? '<p class="admin-field__error" id="error-' . Html::attribute($field->id) . '">' . Html::text($error) . '</p>' : '';
        $label = Html::text($field->label) . ($field->required ? FieldHelp::required($t) : '');
        // A slug control normalizes as it is typed and, with a source, proposes the address from a title control (`field-title-` takes the language).
        $slug = static fn(string $locale): string => $addressPrefix === '' ? '' : ' data-slug spellcheck="false" autocapitalize="off" autocomplete="off"'
            . ($slugFrom === '' ? '' : ' data-slug-from="' . Html::attribute(str_ends_with($slugFrom, '-') ? $slugFrom . ($locale === '' ? $profile->defaultLocale : $locale) : $slugFrom) . '"');

        if ($field->localized && in_array($field->type, ['localized_short_text', 'multiline_text'], true)) {
            $localized = is_array($value) ? $value : [];
            $controls = '';
            foreach ($profile->localeDefinitions as $localeDefinition) {
                $locale = $localeDefinition->id;
                $localeValue = is_string($localized[$locale] ?? null) ? $localized[$locale] : '';
                $controlId = $fieldId . '-' . $locale;
                $control = $field->type === 'multiline_text'
                    ? '<textarea id="' . Html::attribute($controlId) . '" name="' . Html::attribute($field->id . '__' . $locale) . '" maxlength="'
                        . $field->maximumLength . '" rows="5"' . ($localeDefinition->preparation ? '' : $required) . $invalid . '>' . Html::text($localeValue) . '</textarea>'
                    : '<input id="' . Html::attribute($controlId) . '" name="' . Html::attribute($field->id . '__' . $locale) . '" type="text" maxlength="'
                        . $field->maximumLength . '" value="' . Html::attribute($localeValue) . '"' . $slug($locale) . ($localeDefinition->preparation ? '' : $required) . $invalid . '>';
                if ($addressPrefix !== '') {
                    // The page address is edited inside the route prefix it produces.
                    $control = '<div class="admin-input-group admin-address"><span class="admin-input-unit" aria-hidden="true">' . Html::text($addressPrefix) . '</span>' . $control . '</div>';
                }
                $controls .= '<div class="admin-locale" data-locale-panel="' . Html::attribute($locale) . '" lang="' . Html::attribute($locale) . '"><label for="'
                    . Html::attribute($controlId) . '">' . Html::text($localeDefinition->label) . '</label>' . $control . '</div>';
            }
            return '<fieldset class="admin-field" id="' . Html::attribute($fieldId) . '"><legend>' . $label . self::localeTag() . '</legend>'
                . '<div class="admin-locales">' . $controls . '</div>' . $errorMarkup . '</fieldset>';
        }

        if (in_array($field->type, ['record_reference', 'record_references', 'taxonomy_references'], true)) {
            $multiple = in_array($field->type, ['record_references', 'taxonomy_references'], true);
            $selected = $multiple ? array_fill_keys(is_array($value) ? array_values($value) : [], true) : [is_string($value) ? $value : '' => true];
            $options = $multiple ? '' : '<option value="">' . $t->html('field.none') . '</option>';
            foreach ($choices as $choice) {
                $options .= '<option value="' . Html::attribute($choice->id) . '"' . (isset($selected[$choice->id]) ? ' selected' : '') . '>'
                    . Html::text(RecordLabels::label($choice, $profile)) . '</option>';
            }
            $markup = '<div class="admin-field"><label for="' . Html::attribute($fieldId) . '">' . $label . '</label>'
                . ($multiple ? FieldHelp::toggle($fieldId . '-help', $field->label, $t) . FieldHelp::text($fieldId . '-help', $t->html('field.select_many')) : '')
                . '<select id="' . Html::attribute($fieldId) . '" name="' . Html::attribute($field->id . ($multiple ? '[]' : '')) . '"'
                . ($multiple ? ' multiple size="' . max(2, min(8, count($choices))) . '"' : '') . $required . $invalid . '>'
                . $options . '</select>' . $errorMarkup . '</div>';
            return $multiple ? FieldHint::describe($markup, $fieldId . '-help') : $markup;
        }

        if ($field->type === 'boolean') {
            $checked = $value === true || $value === '1' ? ' checked' : '';
            return '<div class="admin-field admin-field--short" id="' . Html::attribute($fieldId) . '"><label class="admin-checkbox admin-switch"><input name="'
                . Html::attribute($field->id) . '" type="checkbox" role="switch" value="1"' . $checked . $invalid . '> '
                . '<span>' . $label . '</span></label>' . $errorMarkup . '</div>';
        }

        if ($field->type === 'enum') {
            $options = $required ? '' : '<option value="">' . $t->html('field.none') . '</option>';
            foreach ($field->settings['options'] ?? [] as $option) {
                if (!is_array($option) || !is_string($option['value'] ?? null) || !is_string($option['label'] ?? null)) {
                    continue;
                }
                $options .= '<option value="' . Html::attribute($option['value']) . '"' . ($value === $option['value'] ? ' selected' : '') . '>'
                    . Html::text($option['label']) . '</option>';
            }
            return '<div class="admin-field admin-field--short"><label for="' . Html::attribute($fieldId) . '">' . $label . '</label>'
                . '<select id="' . Html::attribute($fieldId) . '" name="' . Html::attribute($field->id) . '"'
                . $required . $invalid . '>' . $options . '</select>' . $errorMarkup . '</div>';
        }

        if (in_array($field->type, ['integer', 'decimal', 'date'], true)) {
            $text = is_scalar($value) ? (string) $value : '';
            $bounds = '';
            foreach (['minimum' => 'min', 'maximum' => 'max'] as $setting => $attribute) {
                $bound = $field->settings[$setting] ?? null;
                if (is_int($bound) || is_float($bound)) {
                    $bounds .= ' ' . $attribute . '="' . Html::attribute((string) $bound) . '"';
                }
            }
            if ($field->type === 'decimal') {
                $bounds .= ' step="any"';
            }
            return '<div class="admin-field admin-field--short"><label for="' . Html::attribute($fieldId) . '">' . $label . '</label>'
                . '<input id="' . Html::attribute($fieldId) . '" name="' . Html::attribute($field->id)
                . '" type="' . ($field->type === 'date' ? 'date' : 'number') . '" value="' . Html::attribute($text) . '"' . $bounds
                . $required . $invalid . '>' . $errorMarkup . '</div>';
        }

        $text = is_string($value) ? $value : '';
        $multiline = $field->type === 'multiline_text';
        $control = $multiline
            ? '<textarea id="' . Html::attribute($fieldId) . '" name="' . Html::attribute($field->id) . '" maxlength="' . $field->maximumLength . '" rows="6"' . $required . $invalid . '>'
                . Html::text($text) . '</textarea>'
            : '<input id="' . Html::attribute($fieldId) . '" name="' . Html::attribute($field->id) . '" type="text" maxlength="' . $field->maximumLength . '" value="'
                . Html::attribute($text) . '"' . $slug('') . $required . $invalid . '>';
        if ($addressPrefix !== '' && !$multiline) {
            $control = '<div class="admin-input-group admin-address"><span class="admin-input-unit" aria-hidden="true">' . Html::text($addressPrefix) . '</span>' . $control . '</div>';
        }
        return '<div class="admin-field' . ($multiline || $field->maximumLength > 160 ? '' : ' admin-field--short') . '"><label for="' . Html::attribute($fieldId) . '">' . $label . '</label>'
            . $control . $errorMarkup . '</div>';
    }

    /** A relative day in the middle of a sentence: "today, 17:53" rather than "Today, 17:53". */
    private static function lowered(string $text): string
    {
        return mb_strtolower(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    /** Filled by the editorial island with the active language; absent without script. */
    public static function localeTag(): string
    {
        return ' <span class="admin-locale-tag" data-locale-tag hidden></span>';
    }

    private static function languageVisibility(string $markup, ProfileManifest $profile, bool $primeLocale = false): string
    {
        if (count($profile->locales) > 1) {
            return $primeLocale ? str_replace('data-locale-panel="' . Html::attribute($profile->locales[0]) . '"', 'data-script-initial-locale data-locale-panel="' . Html::attribute($profile->locales[0]) . '"', $markup) : $markup;
        }
        return str_replace([self::localeTag(), 'class="admin-locale"', 'class="admin-group-cell__locale"'], ['', 'class="admin-locale admin-locale--single"', 'class="admin-group-cell__locale admin-locale--single"'], $markup);
    }

    /** @param array<string, mixed> $body */
    public static function coverage(RecordTypeDefinition $type, array $body, ProfileManifest $profile, ?Translator $translator = null): string
    {
        $t = $translator ?? Translator::english();
        $markup = '<span class="admin-coverage">';
        foreach (LocaleCoverage::missing($type, $body, $profile) as $locale => $fields) {
            $list = implode(', ', $fields);
            $markup .= '<span title="' . ($fields === [] ? $t->html('coverage.complete') : $t->html('coverage.missing_title', ['fields' => $list])) . '"><span class="admin-dot'
                . ($fields === [] ? '' : ' admin-dot--missing') . '" aria-hidden="true"></span>' . Html::text(mb_strtoupper($locale))
                . '<span class="admin-visually-hidden"> ' . ($fields === [] ? $t->html('coverage.complete_spoken') : $t->html('coverage.missing_spoken', ['fields' => $list])) . '</span></span>';
        }
        return $markup . '</span>';
    }

    /** @param array<string, mixed> $values */
    private static function coverageCard(RecordTypeDefinition $type, array $values, ProfileManifest $profile, Translator $t): string
    {
        $missing = LocaleCoverage::missing($type, $values, $profile);
        $rows = '';
        foreach ($profile->localeDefinitions as $locale) {
            $fields = $missing[$locale->id] ?? [];
            $rows .= '<dt>' . Html::text($locale->label) . '</dt><dd data-locale-coverage="' . Html::attribute($locale->id) . '"' . ($fields === [] ? '' : ' class="admin-facts__missing"') . '>'
                . ($fields === [] ? '<span class="admin-dot" aria-hidden="true"></span>' . $t->html('coverage.complete') : $t->html('client.editor.missing', ['fields' => implode(', ', $fields)])) . '</dd>';
        }
        return '<section class="admin-rail-card admin-coverage-card" aria-labelledby="coverage-heading"><h2 id="coverage-heading">' . $t->html('editor.languages') . '</h2><dl class="admin-facts">' . $rows . '</dl></section>';
    }

    private static function subtitle(RecordSnapshot $record, ProfileManifest $profile, Translator $t): string
    {
        $slug = $record->body['slug'] ?? null;
        if (is_array($slug)) {
            $slug = $slug[$profile->defaultLocale] ?? null;
        }
        return is_string($slug) && $slug !== '' ? '/' . $slug : $t->text('editor.meta.revision', ['revision' => (string) $record->revisionNumber]);
    }

    private static function filterLink(string $base, string $query, string $state, string $label, int $count, bool $current): string
    {
        $parameters = array_filter(['q' => $query, 'status' => $state], static fn(string $value): bool => $value !== '');
        return '<a href="' . Html::url($base . ($parameters === [] ? '' : '?' . http_build_query($parameters))) . '"' . ($current ? ' aria-current="page"' : '') . '>'
            . Html::text($label) . ' <span class="admin-navigation__count">' . $count . '</span></a>';
    }

    private static function conflict(ProfileManifest $profile, RecordTypeDefinition $type, ?RecordSnapshot $record, RecordSnapshot $conflict, ?int $submittedRevision, ?ReferenceControls $referenceControls, Translator $t): string
    {
        $current = '';
        foreach ($type->fields as $field) {
            if (!EditorialForm::supported($field)) {
                continue;
            }
            $current .= '<dt>' . Html::text($field->label) . '</dt><dd>'
                . ($field->type === 'rich_text' ? RichTextEditor::saved($field, $conflict->body[$field->id] ?? null, $profile, $t)
                    : EditorialValueSummary::field($field, $conflict->body[$field->id] ?? null, $profile, $referenceControls, $t)) . '</dd>';
        }
        return '<section class="admin-notice admin-notice--warning" role="alert" tabindex="-1" data-conflict-summary aria-labelledby="conflict-heading">'
            . '<h2 id="conflict-heading">' . $t->html('editor.conflict.title') . '</h2>'
            . '<p>' . $t->html('editor.conflict.detail', ['submitted' => (string) ($submittedRevision ?? $record?->revisionNumber), 'current' => (string) $conflict->revisionNumber]) . '</p>'
            . '<details><summary>' . $t->html('editor.conflict.current') . '</summary><dl>' . $current . '</dl></details>'
            . '<p>' . $t->html('editor.conflict.next') . '</p></section>';
    }

    /** A field's upload, or the record's library upload when no field takes uploads, whose images get cards of their own. */
    private static function uploadPanel(string $csrfToken, RecordTypeDefinition $type, ?RecordSnapshot $record, Translator $t, ProfileManifest $profile, ?\Utsuri\PortableCms\Conventional\Media\VideoUploadPolicy $policy = null, ?string $field = null, ?int $revision = null, ?string $wake = null): string
    {
        $policy ??= new \Utsuri\PortableCms\Conventional\Media\VideoUploadPolicy();
        $maximum = min($policy->maximumBytes, \Utsuri\PortableCms\Conventional\Media\MediaContract::videoFieldMaximum($type->fields));
        $videoField = null;
        $single = false;
        foreach ($type->fields as $candidate) {
            if ($candidate->id === $field && $candidate->type === 'video_reference') {
                $videoField = $candidate;
                $maximum = min($policy->maximumBytes, \Utsuri\PortableCms\Conventional\Media\MediaContract::videoFieldMaximum([$candidate]));
            }
            $single = $single || ($candidate->id === $field && $candidate->maximumItems === 1);
        }
        // A field uploads in one step: its button opens the file chooser and choosing starts the upload.
        // A video field has two such buttons, one for the video and one for its poster image.
        $direct = $field !== null;
        $messages = $t->bundleAttribute('client');
        $videoData = '';
        $choose = '';
        if ($videoField !== null) {
            // The browser checks what it can measure before uploading, in the server's words.
            $bundle = $t->bundle('client');
            foreach (['duration', 'width', 'height'] as $limit) {
                $bundle['video.limit_' . $limit] = $t->text('video.limit_' . $limit, ['field' => $videoField->label, 'actual' => '{actual}', 'limit' => '{limit}']);
            }
            $messages = Html::attribute(json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $limits = array_filter(['duration' => $videoField->settings['maximumDurationSeconds'] ?? null, 'width' => $videoField->settings['maximumWidth'] ?? null, 'height' => $videoField->settings['maximumHeight'] ?? null], 'is_int');
            $videoData = ' data-upload-kind="video" data-video-limits="' . Html::attribute(json_encode($limits, JSON_THROW_ON_ERROR)) . '"'
                . ' data-video-types="' . Html::attribute(implode(',', array_values(array_filter(\Utsuri\PortableCms\Conventional\Media\MediaContract::uploadTypes(true), static fn(string $type): bool => str_starts_with($type, 'video/'))))) . '"'
                . ' data-image-types="' . Html::attribute(implode(',', \Utsuri\PortableCms\Conventional\Media\MediaContract::uploadTypes(false))) . '"';
            foreach (['video', 'poster'] as $kind) {
                $choose .= '<button type="button" class="admin-picker__upload-button" data-media-upload-choose="' . $kind . '" aria-describedby="media-upload-help' . Html::attribute('-' . $field) . '" hidden>' . $t->html('video.upload_' . $kind) . '</button>';
            }
        } elseif ($direct) {
            $choose = '<button type="button" class="admin-picker__upload-button" data-media-upload-choose aria-describedby="media-upload-help' . Html::attribute('-' . $field) . '" hidden>' . $t->html($single ? 'picker.upload_image' : 'picker.upload_images') . '</button>';
        }
        $video = ($field === null || $videoField !== null) && \Utsuri\PortableCms\Conventional\Media\MediaContract::profileVideoEnabled($profile) && $maximum > 0;
        $suffix = $field === null ? '' : '-' . $field;
        $form = $field === null ? ' form="media-upload-form"' : '';
        $native = $field === null ? $form : ' name="_upload_field" value="' . Html::attribute($field) . '" formaction="' . Html::url('/records/' . $type->id . '/' . ($record->id ?? 'new') . '/upload') . '" formenctype="multipart/form-data" formnovalidate';
        $types = implode(',', \Utsuri\PortableCms\Conventional\Media\MediaContract::uploadTypes($video));
        return ($field === null ? '<details class="admin-library-upload"><summary>' . $t->html('editor.upload.section') . '</summary>' : '') . '<div class="admin-upload" data-media-upload data-upload-field="' . Html::attribute($field ?? '') . '"' . ($direct ? ' data-upload-direct' : '') . $videoData . ' data-messages="' . $messages . '" data-record-type="' . Html::attribute($type->id) . '" data-record-id="' . Html::attribute($record->id ?? '') . '"'
            . ' data-image-max-bytes="41943040" data-video-max-bytes="' . $maximum . '" data-record-revision="' . Html::attribute((string) ($revision ?? $record->revisionNumber ?? '')) . '" data-csrf-token="' . Html::attribute($csrfToken) . '"' . ($wake === null ? '' : ' data-media-wake="' . Html::attribute($wake) . '"') . '>'
            . '<label class="admin-upload__label' . ($field !== null ? ' admin-visually-hidden' : '') . '" for="media-upload-files' . Html::attribute($suffix) . '">' . $t->html($video ? 'video.upload_label' : 'editor.upload.label') . '</label>'
            . '<div class="admin-upload__controls"><input id="media-upload-files' . Html::attribute($suffix) . '" name="' . Html::attribute($field === null ? 'images' : 'images_' . $field) . '[]" type="file" accept="' . Html::attribute($types) . '"' . ($single ? '' : ' multiple') . $form . ' data-media-upload-files aria-describedby="media-upload-help' . Html::attribute($suffix) . '">'
            . $choose
            . '<button type="button" data-media-upload-start hidden>' . $t->html($video ? 'video.upload_submit' : 'editor.upload.submit') . '</button>'
            . '<button type="submit"' . $native . ' data-native-upload-start>' . $t->html($video ? 'video.upload_submit' : 'editor.upload.submit') . '</button></div>'
            . '<small class="admin-upload__limits" id="media-upload-help' . Html::attribute($suffix) . '">' . $t->html('editor.upload.limits') . ($video ? ' ' . VideoUploadHelp::limits($t, $policy, $maximum) : '') . '</small>'
            . '<progress class="admin-progress" max="1" value="0" hidden data-media-upload-progress></progress>'
            . '<p class="admin-meta" role="status" aria-live="polite" data-media-upload-status></p>' . ($field === null ? MediaDescriptionsForm::template($profile, $t) : '') . '</div>' . ($field === null ? '</details>' : '');
    }
}
