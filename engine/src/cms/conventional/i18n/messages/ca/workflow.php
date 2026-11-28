<?php

declare(strict_types=1);

return [
    'workflow.delete' => 'Elimina l’entrada arxivada',
    'workflow.delete_help' => 'Eliminar suprimeix l’entrada i el seu historial de revisions. Les previsualitzacions i publicacions existents no canvien. Les entrades amb referències entrants, mitjans propis, pujades o tasques d’IA no es poden eliminar; mantén-les arxivades.',
    'workflow.delete_confirm' => 'Confirmo l’eliminació permanent d’aquesta entrada i del seu historial de revisions.',
    'workflow.delete_blocked' => 'Només es poden eliminar entrades arxivades de col·lecció sense referències, mitjans propis, pujades ni tasques d’IA.',
    'workflow.save' => 'Desar els canvis',
    'workflow.change' => 'Canvia l’estat',
    'workflow.help' => 'Les publicacions fan servir la versió preparada per publicar de cada registre. Desa les edicions per revisar-les i marca-les com a «preparades per publicar». Res no arriba a la web pública fins que s’aprova una publicació.',
    'workflow.state' => 'Nou estat',
    'workflow.confirm' => 'Confirmo aquest canvi d’estat del registre desat.',
    'workflow.submit' => 'Confirma el canvi d’estat',
    'workflow.failed' => 'L’estat no s’ha canviat',
    'workflow.conflict' => 'El registre ha canviat. Comprova la revisió desada actual abans de tornar a confirmar.',
    'workflow.invalid' => 'Revisa el contingut desat abans de marcar-lo com a «preparat per publicar».',
    'workflow.current' => 'Estat actual: {state}. Revisió desada: {revision}.',
    'workflow.back' => 'Torna al registre',
    'workflow.required' => '{field} és obligatori en tots els idiomes de la web perquè el registre estigui preparat per publicar.',
    'workflow.relationship' => 'Marca primer com a «preparats per publicar» els registres referenciats o elimina la referència.',
    'workflow.media' => 'Els mitjans seleccionats han d’haver acabat de processar-se. Els mitjans no compatibles no s’hi poden incloure.',
    'preview.mode.drafts' => 'Inclou esborranys desats. Només revisió; no es pot publicar a la web.',
    'preview.include_preparation' => 'Inclou els idiomes en preparació: {languages} (només revisió)',
    'preview.mode.preparation' => 'Inclou idiomes en preparació. Només revisió; no es pot publicar a la web.',
    'preview.mode.published' => 'Només contingut preparat per publicar; és el que surt a la web en publicar.',
];
