<?php

declare(strict_types=1);

namespace Utsuri\PortableCms\Conventional\View;

use Utsuri\PortableCms\Conventional\Content\FieldDefinition;
use Utsuri\PortableCms\Conventional\Content\ProfileManifest;
use Utsuri\PortableCms\Conventional\Http\Html;
use Utsuri\PortableCms\Conventional\I18n\Translator;
use Utsuri\PortableCms\Conventional\Media\LibraryMedia;
use Utsuri\PortableCms\Conventional\Media\MediaPreparation;
use Utsuri\PortableCms\Conventional\Media\MediaText;

/** One native description form, also used as the enhanced uploader's inert template. */
final class MediaDescriptionsForm
{
    public const LIMIT = 8;
    public const TEMPLATE_ID = '00000000000000000000000000000000';
    /** The record page's own description form, apart from the record's. */
    public const FORM = 'media-descriptions-form';

    public static function warning(LibraryMedia $media, ProfileManifest $profile, Translator $t): string
    {
        if (!str_starts_with($media->mime, 'image/')) {
            return '';
        }
        $missing = [];
        foreach ($profile->localeDefinitions as $locale) {
            if (in_array($locale->id, $profile->locales, true) && !($media->text ?? MediaText::from())->publishable($locale->id, $profile->defaultLocale)) {
                $missing[] = $locale->label;
            }
        }
        return $missing === [] ? '' : $t->text('media.descriptions.missing', ['languages' => self::languages($missing, $t)]);
    }

    /** Language names read as a sentence: "Catalan", "Catalan and English", "Catalan, Spanish and English".
     * @param list<string> $names
     */
    public static function languages(array $names, Translator $t): string
    {
        if (count($names) < 2) {
            return implode('', $names);
        }
        $last = array_pop($names);
        return $t->text('media.descriptions.pair', ['first' => implode(', ', $names), 'second' => $last]);
    }

    /** A card leaves the picture and the missing description to the image's row when it opens in that
     * row (or follows the rows' order); its name stays for screen readers. A card opened in a row says
     * there whether its description is kept.
     * @param ?array<string, mixed> $submitted
     */
    public static function card(LibraryMedia $media, ProfileManifest $profile, Translator $t, string $form = '', ?array $submitted = null, ?string $error = null, bool $saved = false, bool $standalone = true): string
    {
        $prefix = 'description_' . $media->id . '__';
        $association = $form === '' ? '' : ' form="' . Html::attribute($form) . '"';
        $missing = $standalone ? self::warning($media, $profile, $t) : '';
        return '<fieldset class="admin-section admin-media-description" data-media-description="' . $media->id . '"><legend data-description-name' . ($standalone ? '' : ' class="admin-visually-hidden"') . '>' . Html::text($media->name) . '</legend>'
            . ($standalone ? ReferenceControls::thumbnail($media) : '')
            . '<input type="hidden" name="media_ids[]" value="' . $media->id . '"' . $association . '>'
            . '<input type="hidden" data-description-revision name="' . $prefix . 'revision" value="' . $media->metadataRevision . '"' . $association . '>'
            . '<p data-description-result role="' . ($error === null ? 'status' : 'alert') . '"' . ($error === null && !$saved ? ' hidden' : '') . '>' . Html::text($error ?? ($saved ? $t->text('media.descriptions.saved') : '')) . '</p>'
            . ($standalone ? '<p class="admin-field__error" data-description-warning' . ($missing === '' ? ' hidden' : '') . '>' . Html::text($missing) . '</p>' : '')
            . ($error === null ? '' : '<p><a href="' . Html::url('/media/' . $media->id) . '" target="_blank" rel="noopener">' . $t->html('media.descriptions.review') . '</a></p>')
            . MediaTextForm::render($media->text, $profile, $t, $submitted, $prefix, $form, instructions: false)
            . ($standalone ? '' : '<p class="admin-meta" role="status" data-card-status></p>') . '</fieldset>';
    }

    /** @param list<LibraryMedia> $items
     * @param array<string, array<string, mixed>> $submitted
     * @param array<string, string> $errors
     * @param list<string> $saved
     */
    public static function form(array $items, ProfileManifest $profile, Translator $t, string $csrf, array $submitted = [], array $errors = [], array $saved = []): string
    {
        $markup = '<form class="admin-form" method="post" action="/media/descriptions" data-media-descriptions-form><input type="hidden" name="_csrf" value="' . Html::attribute($csrf) . '">';
        foreach ($items as $item) {
            $markup .= self::card($item, $profile, $t, submitted: $submitted[$item->id] ?? null, error: $errors[$item->id] ?? null, saved: in_array($item->id, $saved, true));
        }
        return $markup . '<input type="hidden" name="_descriptions_end" value="1"><button type="submit" class="admin-button--primary">' . $t->html('media.descriptions.save') . '</button></form>';
    }

    /**
     * The cards a record's library upload adds for the images it uploaded, which no field shows. With
     * scripts they keep themselves as the record does, so the Save button stays for the native form only.
     */
    public static function template(ProfileManifest $profile, Translator $t, string $form = 'media-descriptions-form'): string
    {
        return '<template data-media-description-template>' . self::card(self::placeholder(), $profile, $t, $form) . '</template>'
            . '<section data-upload-descriptions data-descriptions-form="' . Html::attribute($form) . '" hidden data-messages="' . self::messages($t) . '"><h3>' . $t->html('media.descriptions.title') . '</h3>'
            . '<div data-description-cards></div><button type="submit" form="' . Html::attribute($form) . '">' . $t->html('media.descriptions.save') . '</button>'
            . '<p class="admin-meta" role="status" data-descriptions-status></p></section>';
    }

    /**
     * What a record page needs to describe an image in its row: the separate description form, so
     * descriptions never travel with the record, and the card the describe island opens in a row.
     */
    public static function host(ProfileManifest $profile, Translator $t, string $csrf): string
    {
        return '<form id="' . self::FORM . '" method="post" action="/media/descriptions"><input type="hidden" name="_csrf" value="' . Html::attribute($csrf) . '"><input type="hidden" name="_descriptions_end" value="1"></form>'
            . '<div data-describe-host hidden><template data-media-description-template>' . self::card(self::placeholder(), $profile, $t, self::FORM, standalone: false) . '</template>'
            . '<section data-upload-descriptions data-descriptions-form="' . self::FORM . '" data-messages="' . self::messages($t) . '"><div data-description-cards></div><p data-descriptions-status></p></section></div>';
    }

    /**
     * The line an image's row carries while its description is missing in a website language. It is
     * the row's control for describing the image there: a link to the image's page, leading back to
     * the record, which the describe island turns into the button that opens the card in the row. It
     * stays hidden once the image is described, so a description kept on the page updates it; a row
     * that may later hold an image keeps an empty one. A row whose field asks no description has none.
     */
    public static function rowLine(?LibraryMedia $media, ?FieldDefinition $field, ProfileManifest $profile, Translator $t, string $from, bool $open = false): string
    {
        if (($field !== null && !$field->describesMedia()) || ($media !== null && (MediaPreparation::failed($media) || !str_starts_with($media->mime, 'image/')))) {
            return '';
        }
        $warning = $media === null ? '' : self::warning($media, $profile, $t);
        // While the image is being prepared the line is a quiet hint, not an error yet.
        return '<a class="admin-describe ' . ($media !== null && $media->status !== 'ready' ? 'admin-meta' : 'admin-field__error') . '"' . ($media === null ? '' : ' href="' . Html::url(RecordReturn::mediaUrl($media->id, $from)) . '"')
            . ' data-describe data-description-warning="' . ($media->id ?? '') . '"' . ($open && $warning !== '' ? ' data-describe-open' : '') . ($warning === '' ? ' hidden' : '') . '>' . Html::text($warning) . '</a>';
    }

    private static function placeholder(): LibraryMedia
    {
        return new LibraryMedia(self::TEMPLATE_ID, self::TEMPLATE_ID, '', 'uploaded', 'image/webp', 0, null, null, 1, null, null);
    }

    /** Automatic keeping speaks the record keeper's words: "Saving", "Saved at" and its failures. */
    private static function messages(Translator $t): string
    {
        $keep = array_intersect_key($t->bundle('client.keep'), array_flip(['saving', 'saved', 'failed', 'network', 'sign_in']));
        $messages = array_combine(array_map(static fn(string $key): string => 'keep.' . $key, array_keys($keep)), $keep)
            + ['load_failed' => $t->text('media.descriptions.load_failed'), 'title' => $t->text('media.descriptions.title'), 'review' => $t->text('media.descriptions.review'), 'close' => $t->text('media.descriptions.close')];
        return Html::attribute(json_encode($messages, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
