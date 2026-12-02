<?php

namespace App\Services\Glpi\Handlers\Concerns;

use App\Services\Glpi\Contracts\DisambiguatesHomonymNames;

/**
 * Libellés de désambiguïsation des équipements homonymes (cf. issue #26) : deux
 * équipements GLPI de même nom (doublon d'inventaire, poste réinstallé, même hostname
 * dans deux entités…) sont des actifs DISTINCTS, chacun son enregistrement Mercator.
 *
 * Suffixe retenu, du plus lisible au plus précis : numéro de série, puis numéro
 * d'inventaire (otherserial) ; à défaut, GlpiSyncService retombe sur "#<id GLPI>".
 *
 * Les handlers qui l'utilisent implémentent aussi ReclaimsStaleRecordsByName : un
 * équipement recréé dans GLPI reprend son enregistrement Mercator (comportement
 * historique, relations conservées).
 *
 * @see DisambiguatesHomonymNames
 */
trait DisambiguatesByAssetIdentity
{
    public function homonymLabels(array $glpiItem, array $context): array
    {
        return [
            $glpiItem['serial'] ?? null,
            $glpiItem['otherserial'] ?? null,
        ];
    }
}
