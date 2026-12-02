<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Http\Request;
use Utsuri\PortableCms\Conventional\Http\RequestBody;
use Utsuri\PortableCms\Conventional\Http\UploadedFile;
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

$tests['the Mediateca says in place where a video is uploaded when it is chosen for the website'] = static function (): void {
    $f = editedFieldFixture();
    try {
        $empty = new MediaPage([], false, 1, '');
        $quiet = MediaLibraryPage::listing($empty, $f['profile'], adminTestChrome(), $f['service'], 'csrf');
        assertTrueValue(!str_contains($quiet, 'media-upload-refused') && str_contains($quiet, '<details class="admin-media-upload" id="media-upload"><summary'), 'the upload waits folded and says nothing');
        $refused = quietEditorDom(MediaLibraryPage::listing($empty, $f['profile'], adminTestChrome(), $f['service'], 'csrf', refusedVideo: true));
        assertTrueValue(quietEditorElement($refused, '//details[@id="media-upload"]')->hasAttribute('open'), 'the upload form is open again');
        $line = quietEditorElement($refused, '//details[@id="media-upload"]//form//*[@id="media-upload-refused"]');
        assertSameValue('alert', $line->getAttribute('role'), 'the refusal is announced where the files are chosen');
        assertSameValue('A video belongs to its page: choose that page under “Belongs to”, or upload the video from its video field (Project). The website itself takes only JPEG, PNG and WebP images.', $line->textContent, 'it names the label and the pages that take videos');
        foreach (['ca' => '«Pertany a»', 'es' => '«Pertenece a»', 'fr' => '« Appartient à »', 'de' => '„Gehört zu“'] as $language => $owner) {
            $translated = MediaLibraryPage::listing($empty, $f['profile'], new AdminChrome('csrf', 'Editor', translator: Translator::load($language)), $f['service'], 'csrf', refusedVideo: true);
            assertTrueValue(str_contains($translated, htmlspecialchars($owner, ENT_QUOTES)) && str_contains($translated, '(Project)'), 'the refusal is translated: ' . $language);
        }
        $listing = $f['app']->handle(new Request('GET', '/media', cookies: $f['cookies'], query: ['refused' => 'video']));
        assertTrueValue(str_contains($listing->body, 'id="media-upload-refused"'), 'the page the upload returns to says it');
        $video = new UploadedFile('clip.mp4', 'video/mp4', 4, RequestBody::fromString('clip'));
        $upload = $f['app']->handle(new Request('POST', '/media/upload', contentMutationHeaders(), ['_csrf' => $f['form']['_csrf'], 'owner' => 'website'], $f['cookies'], files: [$video]));
        if (MediaContract::profileVideoEnabled($f['profile'])) {
            assertSameValue([303, '/media?refused=video#media-upload'], [$upload->status, $upload->headers()['location'][0] ?? null], 'a video for the website goes back to the open form');
            assertSameValue([], $f['uploadRepository']->sessions, 'and nothing is received');
        } else {
            assertTrueValue($upload->status !== 303, 'without video support the ordinary refusal stands');
        }
    } finally {
        editedFieldCleanup($f);
    }
};
