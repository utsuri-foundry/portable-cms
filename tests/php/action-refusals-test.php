<?php

declare(strict_types=1);

use Utsuri\PortableCms\Conventional\Content\ProfileManifest;
use Utsuri\PortableCms\Conventional\Content\RecordSnapshot;
use Utsuri\PortableCms\Conventional\I18n\Message;
use Utsuri\PortableCms\Conventional\I18n\Translator;
use Utsuri\PortableCms\Conventional\View\AdminChrome;
use Utsuri\PortableCms\Conventional\View\Pages;
use Utsuri\PortableCms\Conventional\View\RecordWorkflowPage;

$tests['an action that waits for a refused value says so beside the record actions in every language'] = static function (): void {
    $profile = ProfileManifest::gateZero();
    $type = $profile->type('portfolio-entry');
    $record = new RecordSnapshot(str_repeat('a', 32), $type->id, 'draft', str_repeat('b', 32), 3, ['title' => 'Fictional record'], new DateTimeImmutable('2026-10-30T12:00:00Z'));
    foreach (['en', 'ca', 'es', 'fr', 'de'] as $locale) {
        $t = Translator::load($locale);
        $html = Pages::recordForm('csrf', $profile, $type, $record->body, $record, chrome: new AdminChrome('csrf', 'Fictional editor', translator: $t));
        $xpath = quietEditorDom($html);
        $sentence = quietEditorElement($xpath, '//*[@data-action-blocked]');
        assertSameValue('status', $sentence->getAttribute('role'), 'the sentence is announced where it appears: ' . $locale);
        assertSameValue('', $sentence->textContent, 'it stays empty until an action waits');
        assertSameValue(1, $xpath->query('//*[contains(@class, "admin-save-bar")]//*[@data-action-blocked]')->length, 'it sits with Mark as ready, the status change and Duplicate');
        foreach (['client.keep.blocked', 'client.exact.blocked'] as $key) {
            assertTrueValue(substr_count($t->catalog()[$key], '{fields}') === 1, 'the field names are buttons placed in the sentence: ' . $locale . ' ' . $key);
        }
    }
    $new = quietEditorDom(Pages::recordForm('csrf', $profile, $type, [], null, chrome: new AdminChrome('csrf', 'Fictional editor')));
    $shown = '[not(ancestor-or-self::*[@hidden])]';
    assertSameValue(0, $new->query('//*[@data-action-blocked or @data-record-state or @form="record-status-form" or @form="record-duplicate-form" or @form="record-publish-form"]' . $shown)->length, 'a record not yet kept shows no such actions');
    assertSameValue(1, $new->query('//*[contains(@class, "admin-save-bar")]//*[@data-after-create][@hidden]//*[@data-action-blocked]')->length, 'its first keep reveals them in place, without a reload');
};

$tests['a new record\'s page holds what its first keep reveals, under the new record\'s address'] = static function (): void {
    $profile = ProfileManifest::gateZero();
    $type = $profile->type('portfolio-entry');
    $xpath = quietEditorDom(Pages::recordForm('csrf', $profile, $type, [], null, chrome: new AdminChrome('csrf', 'Fictional editor')));
    $base = '/records/portfolio-entry/new';
    assertSameValue($base, quietEditorElement($xpath, '//form[@data-editorial-form]')->getAttribute('data-new-address'), 'the keeper knows which addresses name the new record');
    foreach (['record-publish-form' => '/status', 'record-status-form' => '/status', 'record-duplicate-form' => '/duplicate', 'record-exact-preview-form' => '/exact-preview'] as $id => $suffix) {
        assertSameValue($base . $suffix, quietEditorElement($xpath, '//form[@id="' . $id . '"]')->getAttribute('action'), 'the keeper gives this form the record\'s address: ' . $id);
    }
    assertSameValue(['1', '0'], [quietEditorElement($xpath, '//form[@id="record-status-form"]/input[@name="_revision"]')->getAttribute('value'), quietEditorElement($xpath, '//form[@id="record-status-form"]/input[@name="_edit_sequence"]')->getAttribute('value')], 'the keeper gives every form the latest revision and sequence');
    assertSameValue('Draft', trim(quietEditorElement($xpath, '//*[@data-after-create][@hidden]//*[@data-record-state]')->textContent), 'the state a new record is kept in');
    $header = quietEditorElement($xpath, '//header[contains(@class, "admin-page-header")]');
    assertSameValue(1, $xpath->query('.//p[@data-before-create][not(ancestor-or-self::*[@hidden])]', $header)->length, 'until then the header says nothing is kept');
    assertSameValue(1, $xpath->query('.//*[@data-after-create][@hidden]//time[@data-record-saved-time]', $header)->length, 'then when it was saved');
    $editor = quietEditorDom(Pages::recordForm('csrf', $profile, $type, [], null, chrome: new AdminChrome('csrf', 'Fictional editor', role: 'editor')));
    assertSameValue(0, $editor->query('//form[@id="record-status-form"] | //*[@form="record-status-form"]')->length, 'an editor is offered no status change, as on a kept record');
    $record = new RecordSnapshot(str_repeat('a', 32), $type->id, 'draft', str_repeat('b', 32), 3, ['title' => 'Fictional record'], new DateTimeImmutable('2026-10-30T12:00:00Z'));
    $kept = quietEditorDom(Pages::recordForm('csrf', $profile, $type, $record->body, $record, chrome: new AdminChrome('csrf', 'Fictional editor')));
    assertSameValue(0, $kept->query('//*[@data-after-create or @data-before-create or @data-new-address]')->length, 'a kept record\'s page shows everything at once');
};

$tests['a refused status change names each field and leads to it without scripts'] = static function (): void {
    $profile = ProfileManifest::gateZero();
    $type = $profile->type('portfolio-entry');
    $record = new RecordSnapshot(str_repeat('a', 32), $type->id, 'draft', str_repeat('b', 32), 3, ['title' => 'Fictional record'], new DateTimeImmutable('2026-10-30T12:00:00Z'));
    $errors = ['summary' => new Message('workflow.media'), 'title' => new Message('workflow.required', ['field' => 'Title']), 'unknown' => new Message('workflow.media')];
    $xpath = quietEditorDom(RecordWorkflowPage::failure($profile, $type, $record, 'csrf', 'published', $errors, false, new AdminChrome('csrf', 'Fictional editor')));
    $path = '/records/portfolio-entry/' . $record->id;
    $summary = quietEditorElement($xpath, '//a[@href="' . $path . '#field-summary"]');
    assertSameValue('Summary: ' . rtrim(Translator::english()->text('workflow.media'), '.') . '.', $summary->textContent, 'a refusal without its field is named by the field');
    assertSameValue(Translator::english()->text('workflow.required', ['field' => 'Title']), quietEditorElement($xpath, '//a[@href="' . $path . '#field-title"]')->textContent, 'a refusal that names its field keeps its words');
    assertSameValue(1, $xpath->query('//li[not(a)]')->length, 'a refusal for no field of the type stays plain text');
};

$tests['a sentence set before the pattern full stop ends once'] = static function (): void {
    foreach (['en', 'ca', 'es', 'fr', 'de'] as $locale) {
        $t = Translator::load($locale);
        $text = $t->message(new Message('validation.detail', ['field' => 'Film', 'detail' => new Message('workflow.media')]));
        assertTrueValue(str_ends_with($text, '.') && !str_ends_with($text, '..'), 'one full stop: ' . $locale);
    }
    assertSameValue('Film: Rich text is required.', Translator::english()->message(new Message('validation.detail', ['field' => 'Film', 'detail' => new Message('validation.rich.required')])), 'a detail without its own full stop gets the pattern\'s');
};
