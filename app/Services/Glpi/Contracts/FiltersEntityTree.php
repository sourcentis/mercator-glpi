<?php

namespace App\Services\Glpi\Contracts;

/**
 * Marqueur pour le handler des entités GLPI elles-mêmes (itemtype Entity). Le filtre
 * GLPI_ENTITY_ID / --entity ne peut pas s'appuyer sur le entities_id de l'item (c'est
 * l'entité PARENTE, cf. SupportsExplicitEntityFilter) : GlpiSyncService ne conserve que
 * l'entité configurée et ses descendantes, par comparaison de leur propre completename.
 */
interface FiltersEntityTree {}
