<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Http\Request;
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

