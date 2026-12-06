<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\View;

use Utsuri\PortableCms\Conventional\Content\ContentService;
use Utsuri\PortableCms\Conventional\Content\ProfileManifest;
use Utsuri\PortableCms\Conventional\Content\RecordLabels;
use Utsuri\PortableCms\Conventional\Http\Html;
use Utsuri\PortableCms\Conventional\I18n\Translator;
use Utsuri\PortableCms\Conventional\Media\LibraryMedia;
use Utsuri\PortableCms\Conventional\Media\MediaContract;
use Utsuri\PortableCms\Conventional\Media\MediaLibrary;
use Utsuri\PortableCms\Conventional\Media\MediaPage;
use Utsuri\PortableCms\Conventional\Media\MediaPreparation;
use Utsuri\PortableCms\Conventional\Media\VideoUploadPolicy;

final class MediaLibraryPage
{
    /**
     * @param bool $cronOnly Uploads wait for the scheduled worker, so a pending card says minutes rather than a moment.
     * @param ?MediaPreparation $preparation When known, a pending card says when its file will be ready.
     * @param array{deleted: int, kept: int} $done What a deletion just did, said once above the grid.
     */
    public static function listing(MediaPage $page, ProfileManifest $profile, ?AdminChrome $chrome = null, ?ContentService $content = null, string $csrf = '', ?VideoUploadPolicy $policy = null, bool $cronOnly = false, ?MediaPreparation $preparation = null, array $done = ['deleted' => 0, 'kept' => 0]): string
    {
        $policy ??= new VideoUploadPolicy();
        $t = AdminShell::translator($chrome);
        $video = MediaContract::profileVideoEnabled($profile);
        $markup = AdminShell::breadcrumbs([[$t->text('shell.group.content'), null], [$t->text('media.title'), null]], $t)
            . AdminShell::header($t->text('media.title'), '<p class="admin-lede">' . $t->html('media.lede') . '</p>')
            . '<div class="admin-toolbar admin-media-toolbar">'
            . ($content === null ? '' : self::upload($profile, $content, $csrf, $policy, $video, $t, $cronOnly, $preparation?->pageWake()))
            . '<form class="admin-media-toolbar__search" method="get" action="/media" role="search">'
            . ($page->filter === 'all' ? '' : '<input type="hidden" name="show" value="' . Html::attribute($page->filter) . '">')
            . '<label class="admin-visually-hidden" for="media-query">' . $t->html('media.find') . '</label>'
            . '<input type="search" id="media-query" name="q" maxlength="100" placeholder="' . $t->html('media.find') . '" value="' . Html::attribute($page->query) . '"><button type="submit">' . $t->html('media.search') . '</button></form>'
            . self::filters($page, $video, $t) . '</div>';
        if ($done['deleted'] > 0 || $done['kept'] > 0) {
            $markup .= '<p class="admin-notice" role="status">' . ($done['deleted'] > 0 ? $t->html('media.deleted', ['count' => $done['deleted']]) : '') . ($done['kept'] > 0 ? ' ' . $t->html('media.deleted_kept', ['count' => $done['kept']]) : '') . '</p>';
        }
        $items = '';
        foreach ($page->items as $media) {
            $items .= self::card($media, $profile, $cronOnly, $t, $preparation, in_array($media->id, $page->decorative, true));
        }
        // Files being uploaded join the top of the whole library's first page as cards of their own.
        $cards = $content !== null && $page->page === 1 && $page->query === '' && $page->filter === 'all' ? ' data-media-upload-cards' : '';
        $markup .= $items === ''
            ? ($cards === '' ? '' : '<ul class="admin-media-grid"' . $cards . ' hidden></ul>') . self::empty($page, $t)
            : '<form method="post" action="/media/descriptions"><input type="hidden" name="_csrf" value="' . Html::attribute($csrf) . '"><ul class="admin-media-grid"' . $cards . '>' . $items . '</ul>'
                . '<div class="admin-actions admin-media-grid__foot"><button type="submit" name="_mode" value="open">' . $t->html('media.descriptions.selected') . '</button>'
                . '<button type="submit" formaction="/media/delete" class="admin-button--quiet admin-button--danger">' . $t->html('media.delete.selected') . '</button>'
                . FieldHelp::toggle('media-describe-help', $t->text('media.descriptions.selected'), $t) . '</div>' . FieldHelp::text('media-describe-help', $t->html('media.descriptions.help')) . '</form>';
        $parameters = array_filter(['q' => $page->query, 'show' => $page->filter === 'all' ? '' : $page->filter], static fn(string $value): bool => $value !== '');
        $markup .= '<nav class="admin-pagination" aria-label="' . $t->html('media.pages') . '"><span>' . $t->html('records.pages.current', ['page' => (string) $page->page]) . '</span>';
        foreach (['previous' => $page->page - 1, 'next' => $page->page + 1] as $label => $number) {
            if (($label === 'previous' && $number >= 1) || ($label === 'next' && $page->hasNext)) {
                $markup .= '<a class="admin-button admin-button--small" href="' . Html::url('/media?' . http_build_query([...$parameters, 'page' => $number])) . '">' . $t->html('records.pages.' . $label) . '</a>';
            }
        }
        // Descriptions of uploaded images keep themselves through their own form, after the page's others.
        $markup .= '</nav>' . ($content === null ? '' : '<form id="media-upload-descriptions" method="post" action="/media/descriptions"><input type="hidden" name="_csrf" value="' . Html::attribute($csrf) . '"><input type="hidden" name="_descriptions_end" value="1"></form>'
            . '<script type="module" src="' . Html::url(AdminAssets::url('resumable-upload.js')) . '"></script>');
        return AdminShell::application($t->text('media.title'), TrustedHtml::fromEngineMarkup($markup), $profile, 'media', 'wide', $chrome);
    }

    /**
     * The primary action: a disclosure that opens the upload form in place, with the rule in one line.
     * Without scripts the form sends the files natively. With scripts the upload island sends them in
     * resumable parts to the owner chosen under "Belongs to", the website or an entry, each file a
     * card at the top of the grid with its progress, then its preparation, as a field shows its rows.
     * @param ?string $wake How this host prepares media when a page asks (MediaPreparation::pageWake()).
     */
    private static function upload(ProfileManifest $profile, ContentService $content, string $csrf, VideoUploadPolicy $policy, bool $video, Translator $t, bool $cronOnly = false, ?string $wake = null): string
    {
        // The website's own video can serve any video field; an entry's, any video field of its type.
        $websiteVideo = $video ? min($policy->maximumBytes, MediaContract::websiteVideoMaximum($profile)) : 0;
        $options = '<option value="website" data-video-max-bytes="' . $websiteVideo . '">' . $t->html('media.upload.website') . '</option>';
        foreach ($profile->types as $type) {
            if ($type->kind !== 'collection') {
                continue;
            }
            $typeVideo = $video ? min($policy->maximumBytes, MediaContract::videoFieldMaximum($type->fields)) : 0;
            foreach ($content->list($type->id) as $record) {
                $options .= '<option value="' . Html::attribute($type->id . '/' . $record->id . '/' . $record->revisionNumber) . '" data-video-max-bytes="' . $typeVideo . '">' . Html::text($type->singularLabel . ': ' . RecordLabels::label($record, $profile)) . '</option>';
            }
        }
        $images = (string) (int) round(MediaContract::MAX_BYTES / 1_048_576);
        $rule = $websiteVideo > 0
            ? $t->html('media.upload.rule_video', ['images' => $images, 'videos' => (string) round($websiteVideo / 1_048_576, 2)])
            : $t->html('media.upload.rule', ['limit' => $images]);
        return '<details class="admin-media-upload" id="media-upload"><summary class="admin-button admin-button--primary">' . $t->html('media.upload.title') . '</summary>'
            . '<form class="admin-form admin-upload" method="post" action="/media/upload" enctype="multipart/form-data" data-media-upload data-library-upload data-upload-field=""'
            . ' data-messages="' . $t->bundleAttribute('client') . '" data-csrf-token="' . Html::attribute($csrf) . '" data-image-max-bytes="' . MediaContract::MAX_BYTES . '" data-video-max-bytes="' . $websiteVideo . '"'
            . ' data-pending-text="' . $t->html($cronOnly ? 'media.pending.minutes' : 'media.pending.moment') . '"' . ($wake === null ? '' : ' data-media-wake="' . Html::attribute($wake) . '"') . '>'
            . '<input type="hidden" name="_csrf" value="' . Html::attribute($csrf) . '">'
            . '<p class="admin-meta">' . $rule . '</p>'
            . '<div class="admin-field"><label for="media-files">' . $t->html('media.upload.files') . '</label><input id="media-files" type="file" name="images[]" accept="' . Html::attribute(implode(',', MediaContract::uploadTypes($websiteVideo > 0))) . '" multiple required data-media-upload-files></div>'
            . '<div class="admin-field"><div class="admin-help-row"><label for="media-owner">' . $t->html('media.upload.owner') . '</label>' . FieldHelp::toggle('media-owner-help', $t->text('media.upload.owner'), $t) . '</div>' . FieldHelp::text('media-owner-help', $t->html('media.upload.owner_help'))
            . '<select id="media-owner" name="owner" required data-media-upload-owner>' . $options . '</select></div>'
            . '<div class="admin-actions"><button type="submit" class="admin-button--primary" data-native-upload-start>' . $t->html('media.upload.submit') . '</button><button type="button" class="admin-button--primary" data-media-upload-start hidden>' . $t->html('media.upload.submit') . '</button></div>'
            . '<progress class="admin-progress" max="1" value="0" hidden data-media-upload-progress></progress>'
            . '<p class="admin-meta" role="status" aria-live="polite" data-media-upload-status></p>'
            . MediaDescriptionsForm::template($profile, $t, 'media-upload-descriptions') . '</form></details>';
    }
    /** All, Images, Videos and the images still to describe; a count of zero shows nothing. */
    private static function filters(MediaPage $page, bool $video, Translator $t): string
    {
        $links = '';
        foreach (['all', 'images', 'videos', 'undescribed'] as $filter) {
            if (($filter === 'videos' && !$video) || ($filter === 'undescribed' && $page->undescribed === 0 && $page->filter !== 'undescribed')) {
                continue;
            }
            $parameters = array_filter(['q' => $page->query, 'show' => $filter === 'all' ? '' : $filter], static fn(string $value): bool => $value !== '');
            $links .= '<a href="' . Html::url('/media' . ($parameters === [] ? '' : '?' . http_build_query($parameters))) . '"' . ($page->filter === $filter ? ' aria-current="page"' : '') . ' data-media-filter="' . $filter . '">'
                . $t->html('media.show.' . $filter) . ($filter === 'undescribed' ? ' <span class="admin-navigation__count">' . $page->undescribed . '</span>' : '') . '</a>';
        }
        return '<nav class="admin-segmented" aria-label="' . $t->html('media.show.label') . '">' . $links . '</nav>';
    }

    /** Thumbnail and name; a line only where the editor has something to do or to wait for. */
    private static function card(LibraryMedia $media, ProfileManifest $profile, bool $cronOnly, Translator $t, ?MediaPreparation $preparation = null, bool $decorative = false): string
    {
        $failed = $media->status === 'needs_attention' || $media->errorCode !== null;
        $pending = !$failed && $media->status !== 'ready';
        $warning = $failed || $pending || $decorative ? '' : MediaDescriptionsForm::warning($media, $profile, $t);
        // A ready video says how long it lasts over its frame; a file being prepared says when it will be ready, and the page asks.
        $duration = VideoPreview::ready($media) ? '<small class="admin-media-card__duration"><span class="admin-visually-hidden">' . $t->html('video.kind') . ', </span>' . Html::text(VideoPreview::duration($media, $t)) . '</small>' : '';
        return '<li class="admin-card admin-media-card" data-media-card="' . ($failed ? 'failed' : ($pending ? 'pending' : 'ready')) . '"' . ($pending ? ' data-media-pending="' . $media->id . '"' . (str_starts_with($media->mime, 'video/') ? ' data-media-kind="video"' : '') : '') . '><a href="' . Html::url('/media/' . $media->id) . '">'
            . ($duration === '' ? ReferenceControls::thumbnail($media, true) : '<span class="admin-media-card__picture">' . ReferenceControls::thumbnail($media, true) . $duration . '</span>')
            . '<strong>' . Html::text($media->name) . '</strong></a>'
            . ($pending ? '<p class="admin-meta" role="status" data-media-state>' . ($preparation === null ? $t->html($cronOnly ? 'media.pending.minutes' : 'media.pending.moment') : Html::text($t->message($preparation->message($media)))) . '</p>' : '')
            . ($failed ? '<p class="admin-field__error">' . $t->html('media.processing_attention') . '</p>' : '')
            . ($warning === '' ? '' : '<p class="admin-field__error">' . Html::text($warning) . '</p>')
            . '<label class="admin-checkbox"><input type="checkbox" name="media_ids[]" value="' . $media->id . '"><span class="admin-visually-hidden">' . $t->html('media.choose', ['name' => $media->name]) . '</span></label>'
            . '</li>';
    }

    private static function empty(MediaPage $page, Translator $t): string
    {
        if ($page->query !== '') {
            return '<div class="admin-section admin-empty"><h2>' . $t->html('media.empty.search') . '</h2><p class="admin-meta">' . $t->html('media.empty.filtered_help') . '</p></div>';
        }
        return match ($page->filter) {
            'undescribed' => '<div class="admin-section admin-empty"><h2>' . $t->html('media.empty.described') . '</h2></div>',
            'images', 'videos' => '<div class="admin-section admin-empty"><h2>' . $t->html('media.empty.' . $page->filter) . '</h2></div>',
            default => '<div class="admin-section admin-empty"><h2>' . $t->html('media.empty.title') . '</h2><p class="admin-meta">' . $t->html('media.empty.help') . '</p></div>',
        };
    }

    /** @param ?array<string, mixed> $submittedText
     * @param ?array{x: string, y: string, reset: bool} $submittedPoint
     */
    public static function detail(LibraryMedia $media, ProfileManifest $profile, ContentService $content, MediaLibrary $library, string $csrf, ?string $error = null, ?string $submittedName = null, ?AdminChrome $chrome = null, ?array $submittedText = null, ?array $submittedPoint = null, ?RecordReturn $return = null): string
    {
        $t = AdminShell::translator($chrome);
        $uses = $library->uses([$media->id])[$media->id] ?? [];
        $usage = MediaDeletionView::useItems($uses, $profile, $content, $t);
        $image = str_starts_with($media->mime, 'image/');
        $failed = $media->status === 'needs_attention' || $media->errorCode !== null;
        // The picture column: the image with its important point and a square crop beside it, or the video player.
        $picture = match (true) {
            $failed => ReferenceControls::thumbnail($media) . '<p class="admin-field__error">' . $t->html('media.processing_attention') . '</p>',
            $media->status !== 'ready' => ReferenceControls::thumbnail($media) . '<p class="admin-meta" role="status">' . $t->html('media.pending.detail') . '</p>',
            VideoPreview::ready($media) => VideoPreview::player($media, preload: 'metadata'),
            $image => FocalPointForm::render($media, $t, $submittedPoint),
            default => ReferenceControls::thumbnail($media),
        };
        $picture .= '<p class="admin-meta">' . Html::text(ReferenceControls::metadata($media, $t)) . '</p>';
        // A prepared image or video a record uploaded can stay with the website whatever happens to the record.
        $keep = $media->ownerRecordId !== null && in_array($chrome?->role, ['owner', 'administrator'], true) && !$failed && $media->status === 'ready' && in_array($media->mime, MediaContract::uploadTypes(true), true)
            ? '<div class="admin-help-row"><button type="submit" name="_website_owner" value="1" formnovalidate class="admin-button--quiet" aria-describedby="media-keep-help">' . $t->html('website_media.keep') . '</button>' . FieldHelp::toggle('media-keep-help', $t->text('website_media.keep'), $t) . '</div>' . FieldHelp::text('media-keep-help', $t->html('website_media.keep_help'))
            : '';
        // Opened from a record, the way back to it takes the trail's place; from the library the trail leads back.
        $markup = ($return?->link($t) ?? AdminShell::breadcrumbs([[$t->text('shell.group.content'), null], [$t->text('media.title'), '/media'], [$media->name, null]], $t))
            . AdminShell::header($media->name)
            . '<form class="admin-form admin-media-detail" method="post" action="' . Html::url('/media/' . $media->id) . '"><input type="hidden" name="_csrf" value="' . Html::attribute($csrf) . '"><input type="hidden" name="_revision" value="' . $media->metadataRevision . '">' . ($return?->field() ?? '')
            . '<div class="admin-media-detail__picture">' . $picture . '</div><div class="admin-media-detail__side">'
            . ($error === null ? '' : '<p role="alert" class="admin-field__error">' . Html::text($error) . '</p>')
            . '<div class="admin-field"><div class="admin-help-row"><label for="media-name">' . $t->html('media.name.label') . '</label>' . FieldHelp::toggle('media-name-help', $t->text('media.name.label'), $t) . '</div>' . FieldHelp::text('media-name-help', $t->html('media.name.help'))
            . '<input type="text" id="media-name" name="name" maxlength="180" required value="' . Html::attribute($submittedName ?? $media->name) . '"></div>'
            . ($image ? MediaTextForm::render($media->text, $profile, $t, $submittedText) : '')
            . '<div class="admin-actions"><button type="submit" class="admin-button--primary">' . $t->html('media.save') . '</button></div>' . $keep
            . '<section class="admin-media-usage" aria-labelledby="media-usage-heading">' . FieldHelp::heading('<h2 id="media-usage-heading">' . $t->html('media.usage.title') . '</h2>', 'media-usage-help', $t->text('media.usage.title'), $t)
            . FieldHelp::text('media-usage-help', $t->html('media.usage.help') . ' ' . $t->html('media.replace_help'))
            . ($usage === '' ? '<p class="admin-meta">' . $t->html('media.usage.empty') . '</p>' : '<ul class="admin-list">' . $usage . '</ul>')
            . ($library->deletable() ? MediaDeletionView::detailControls($media, $uses, $uses === [] && $library->busy([$media->id]) !== [], $t) : '')
            . '</section></div></form>' . ($library->deletable() ? MediaDeletionView::detailForm($media, $csrf) : '');
        return AdminShell::application($media->name, TrustedHtml::fromEngineMarkup($markup), $profile, 'media', 'wide', $chrome);
    }
}
