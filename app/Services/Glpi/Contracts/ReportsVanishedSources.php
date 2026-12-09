<?php

namespace App\Services\Glpi\Contracts;

/**
 * Pour les handlers sans nettoyage des orphelins (processOrphans() = false) : un
 * enregistrement Mercator tagué par ce handler dont l'item GLPI source a disparu est
 * laissé en place, mais signalé par un warning (ex. une entité Mercator référencée par
 * des owner_id/responsible_id d'autres objets ne doit jamais être supprimée).
 */
interface ReportsVanishedSources
{
    /**
     * Libellé du warning, ex. "entité GLPI disparue".
     */
    public function vanishedSourceLabel(): string;
}
