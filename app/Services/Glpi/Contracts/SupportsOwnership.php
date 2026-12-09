<?php

namespace App\Services\Glpi\Contracts;

/**
 * Marqueur pour les handlers dont l'endpoint Mercator accepte owner_id / responsible_id
 * (Entités propriétaire et responsable). GlpiSyncService place alors dans le contexte
 * des mappers :
 * - 'entities_map' : index de résolution par tag {GLPI-Entity} / {GLPI-Group} (cf.
 *   GlpiSyncService::buildEntitiesMap(), Mappers\Concerns\MapsOwnership) ;
 * - 'ownership'    : sources actives (GLPI_OWNER_SOURCE / GLPI_RESPONSIBLE_SOURCE).
 */
interface SupportsOwnership {}
