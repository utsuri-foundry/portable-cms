<?php

declare(strict_types=1);

return [
    'media.text.title' => 'Beschreibung',
    'media.text.help' => 'Sagen Sie in jeder Website-Sprache, was das Bild zeigt, für Menschen, die es nicht sehen können, und für Suchmaschinen. Eine leere Sprache verwendet den Text in {locale}. Bis zu 500 Zeichen je Feld. Änderungen gelten überall, wo das Bild verwendet wird.',
    'media.text.decorative' => 'Dekoratives Bild, braucht keine Beschreibung',
    'media.text.decorative_help' => 'Für Bilder, die dem Text nichts hinzufügen, etwa ein Hintergrund oder ein Trenner. Screenreader überspringen sie.',
    'media.text.alternative' => 'Beschreibung',
    'media.text.more' => 'Bildunterschrift und Nachweis',
    'media.text.caption' => 'Bildunterschrift',
    'media.text.credit' => 'Bildnachweis',
    'media.text.invalid' => 'Verwenden Sie Klartext mit höchstens 500 Zeichen für jede Beschreibung, Bildunterschrift und jeden Nachweis.',
    'media.upload.title' => 'Hochladen',
    'media.upload.rule' => 'Bilder bis {limit} MB.',
    'media.upload.rule_video' => 'Bilder und kurze Videos bis {limit} MB.',
    'media.upload.owner' => 'Gehört zu',
    'media.upload.owner_help' => 'Woher die Dateien stammen. Jede Seite kann sie so oder so verwenden.',
    'media.upload.website' => 'Die Website',
    'media.upload.files' => 'Dateien',
    'media.upload.submit' => 'Dateien hochladen',
    'media.upload.video_elsewhere' => 'Ein Video gehört zu seiner Seite: Wählen Sie diese Seite unter „{owner}“ oder laden Sie das Video in ihrem Videofeld hoch ({types}). Die Website selbst nimmt nur JPEG-, PNG- und WebP-Bilder an.',
    'preflight.issue.media_text' => 'Die Seite {route} zeigt Bild {id} ohne seine verfasste Textalternative oder dekorative Kennzeichnung in {locale}.',
    'workflow.media_text' => '{field} benötigt eine verfasste Bildalternative oder die dekorative Kennzeichnung in {locale}.',
];
