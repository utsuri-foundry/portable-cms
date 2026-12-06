<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Http\Request;
use Utsuri\PortableCms\Conventional\I18n\Translator;
use Utsuri\PortableCms\Conventional\Media\MediaContract;
use Utsuri\PortableCms\Conventional\Media\MediaPage;
use Utsuri\PortableCms\Conventional\View\AdminChrome;
use Utsuri\PortableCms\Conventional\View\MediaLibraryPage;
use Utsuri\PortableCms\Conventional\View\Pages;
use Utsuri\PortableCms\Conventional\View\ReferenceControls;

$tests['a new record offers its fields\' uploads from the start and keeps nothing until one is sent'] = static function (): void {
    $f = editedFieldFixture();
    try {
        $type = $f['profile']->type('project');
        $controls = new ReferenceControls($f['service'], $f['profile'], new Request('GET', '/records/project/new'), $f['media']['library']);
        $xpath = quietEditorDom(Pages::recordForm('csrf', $f['profile'], $type, [], null, mediaUploadEnabled: true, referenceControls: $controls));
        foreach (['gallery', 'otherImages', 'trailer'] as $field) {
            $panel = quietEditorElement($xpath, '//*[@data-media-upload][@data-upload-field="' . $field . '"]');
            assertSameValue(['', ''], [$panel->getAttribute('data-record-id'), $panel->getAttribute('data-record-revision')], 'the panel waits for the record its first upload keeps: ' . $field);
            assertSameValue('/records/project/new/upload', quietEditorElement($xpath, '//*[@data-upload-field="' . $field . '"]//button[@data-native-upload-start]')->getAttribute('formaction'), 'without scripts the upload keeps the record first: ' . $field);
        }
        assertSameValue(2, $xpath->query('//*[@data-upload-field="trailer"]//button[@data-media-upload-choose="video" or @data-media-upload-choose="poster"]')->length, 'a new record\'s video field uploads its video and poster in one step');
        assertSameValue(0, $xpath->query('//form[@id="media-upload-form"]')->length, 'the record\'s own library panel still waits for the record');
        $before = count($f['service']->list('project'));
        $empty = $f['app']->handle(new Request('POST', '/records/project/new/upload', contentMutationHeaders(), [...$f['form'], '_revision' => '', '_upload_field' => 'gallery'], $f['cookies']));
        assertSameValue(422, $empty->status, 'an upload without a file says so in the field');
        assertTrueValue(str_contains($empty->body, 'value="Unsaved title"') && str_contains($empty->body, 'Select up to eight valid images'), 'the form and the reason stay on the page');
        assertSameValue($before, count($f['service']->list('project')), 'nothing is kept without a file');
    } finally {
        editedFieldCleanup($f);
    }
};

$tests['the Mediateca uploads videos for the website in resumable parts within the installation video policy'] = static function (): void {
    $f = editedFieldFixture();
    try {
        $empty = new MediaPage([], false, 1, '');
        $policy = new \Utsuri\PortableCms\Conventional\Media\VideoUploadPolicy(52_428_800);
        $html = MediaLibraryPage::listing($empty, $f['profile'], adminTestChrome(), $f['service'], 'csrf', $policy);
        $page = quietEditorDom($html);
        assertTrueValue(!str_contains($html, 'media-upload-refused') && !quietEditorElement($page, '//details[@id="media-upload"]')->hasAttribute('open'), 'the upload waits folded and refuses nothing in advance');
        $form = quietEditorElement($page, '//details[@id="media-upload"]/form[@data-media-upload]');
        assertSameValue(['/media/upload', 'multipart/form-data', ''], [$form->getAttribute('action'), $form->getAttribute('enctype'), $form->getAttribute('data-upload-field')], 'without scripts the files go natively; with them the island uploads in parts');
        assertTrueValue($form->hasAttribute('data-library-upload') && $form->getAttribute('data-csrf-token') === 'csrf', 'the island knows it is the Mediateca and how to send');
        $website = quietEditorElement($page, '//select[@id="media-owner"]/option[@value="website"]');
        $video = MediaContract::profileVideoEnabled($f['profile']);
        $allowance = $video ? min(52_428_800, MediaContract::websiteVideoMaximum($f['profile'])) : 0;
        assertSameValue((string) $allowance, $website->getAttribute('data-video-max-bytes'), 'the website takes videos up to the greatest video field allowance the host permits');
        assertSameValue((string) $allowance, $form->getAttribute('data-video-max-bytes'), 'the website is the first owner offered');
        $accept = quietEditorElement($page, '//input[@id="media-files"]')->getAttribute('accept');
        if ($video && $allowance > 0) {
            assertTrueValue(str_contains($accept, 'video/mp4') && str_contains($accept, 'video/webm'), 'videos can be chosen');
            assertTrueValue(str_contains($html, 'Images up to 40 MB, videos up to ' . round($allowance / 1_048_576, 2) . ' MB.'), 'the rule says both allowances in one line');
        } else {
            assertSameValue('image/jpeg,image/png,image/webp', $accept, 'without video support the website takes images');
        }
        assertTrueValue(str_contains($html, 'data-media-upload-cards') && str_contains($html, 'data-pending-text="Being prepared. Ready in a moment."'), 'uploads become cards of the library while they are prepared');
        assertTrueValue(str_contains($html, 'id="media-upload-descriptions"') && str_contains($html, 'data-media-description-template'), 'uploaded images are described in place');
        assertTrueValue(str_contains($html, 'resumable-upload.js'), 'the page loads the upload island');
        $filtered = MediaLibraryPage::listing(new MediaPage([], false, 1, '', 'images'), $f['profile'], adminTestChrome(), $f['service'], 'csrf', $policy);
        assertTrueValue(!str_contains($filtered, 'data-media-upload-cards'), 'a filtered page shows the upload in its panel, not among other files');
        foreach (['ca', 'es', 'fr', 'de'] as $language) {
            $translated = MediaLibraryPage::listing($empty, $f['profile'], new AdminChrome('csrf', 'Editor', translator: Translator::load($language)), $f['service'], 'csrf', $policy);
            assertTrueValue(!str_contains($translated, 'media.upload.'), 'the upload is translated: ' . $language);
        }
    } finally {
        editedFieldCleanup($f);
    }
};
