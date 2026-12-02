<?php

declare(strict_types=1);

return [
    'media.text.title' => 'Descripció',
    'media.text.help' => 'Explica què mostra la imatge, en cada idioma de la web, per a qui no la pot veure i per als cercadors. Un idioma buit utilitza el text en {locale}. Fins a 500 caràcters cadascuna. Els canvis s’apliquen a tots els usos de la imatge.',
    'media.text.decorative' => 'Imatge decorativa, no necessita descripció',
    'media.text.decorative_help' => 'Per a imatges que no aporten res al text, com un fons o un separador. Els lectors de pantalla les salten.',
    'media.text.alternative' => 'Descripció',
    'media.text.more' => 'Peu i crèdit',
    'media.text.caption' => 'Peu',
    'media.text.credit' => 'Crèdit',
    'media.text.invalid' => 'Utilitza text pla de fins a 500 caràcters per a cada descripció, peu i crèdit.',
    'media.upload.title' => 'Pujar',
    'media.upload.rule' => 'Imatges de fins a {limit} MB.',
    'media.upload.rule_video' => 'Imatges i vídeos curts de fins a {limit} MB.',
    'media.upload.owner' => 'Pertany a',
    'media.upload.owner_help' => 'D’on venen els fitxers. Totes les pàgines els poden utilitzar igualment.',
    'media.upload.website' => 'La web',
    'media.upload.files' => 'Fitxers',
    'media.upload.submit' => 'Pujar els fitxers',
    'media.upload.video_elsewhere' => 'Un vídeo pertany a la seva pàgina: tria aquesta pàgina a «{owner}», o puja el vídeo des del seu camp de vídeo ({types}). La web només admet imatges JPEG, PNG i WebP.',
    'preflight.issue.media_text' => 'La pàgina {route} mostra la imatge {id} sense el text alternatiu escrit ni la marca decorativa en {locale}.',
    'workflow.media_text' => '{field} necessita un text alternatiu escrit o la marca decorativa en {locale}.',
];
