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
    $new = Pages::recordForm('csrf', $profile, $type, [], null, chrome: new AdminChrome('csrf', 'Fictional editor'));
    assertTrueValue(!str_contains($new, 'data-action-blocked'), 'a record not yet kept has no such actions');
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
