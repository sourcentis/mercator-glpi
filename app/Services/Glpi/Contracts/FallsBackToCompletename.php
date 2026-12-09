<?php

namespace App\Services\Glpi\Contracts;

/**
 * Marqueur pour les handlers dont les items GLPI, homonymes dans des branches
 * différentes de leur arbre, ciblent un endpoint Mercator où le nom est unique par
 * périmètre (Entity et Group → entities). Quand le nom d'un item est déjà porté par un
 * enregistrement Mercator tagué d'un AUTRE id GLPI de ce handler, GlpiSyncService
 * renomme l'item avec son chemin complet (completename) plutôt que de fusionner les
 * deux items sur un même enregistrement, et journalise un warning.
 */
interface FallsBackToCompletename
{
    /**
     * Nom de repli (chemin complet tronqué à la longueur maximale du nom Mercator),
     * ou null si l'item n'en a pas.
     */
    public function completenameFallback(array $glpiItem): ?string;
}
