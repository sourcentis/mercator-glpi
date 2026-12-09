<?php

namespace App\Services\Glpi\Handlers;

use App\Services\Glpi\Contracts\FallsBackToCompletename;
use App\Services\Glpi\Contracts\FiltersEntityTree;
use App\Services\Glpi\Contracts\ReportsVanishedSources;
use App\Services\Glpi\Contracts\SupportsCustomExtRefsTag;
use App\Services\Glpi\Contracts\SyncHandler;
use App\Services\Glpi\Mappers\EntityMapper;
use Illuminate\Support\Facades\Log;

/**
 * Entités GLPI → Entités Mercator (endpoint "entities", tag {GLPI-Entity}<id>).
 *
 * Partage l'endpoint avec GroupSyncHandler ({GLPI-Group}<id>) : tags distincts pour que
 * réconciliation et nettoyage de l'un ignorent les entités de l'autre (cf.
 * SupportsCustomExtRefsTag). Une entité GLPI et un groupe GLPI homonymes sont
 * volontairement réconciliés sur la même Entité Mercator (repli par nom) et y cumulent
 * leurs deux tags.
 */
class EntitySyncHandler implements FallsBackToCompletename, FiltersEntityTree, ReportsVanishedSources, SupportsCustomExtRefsTag, SyncHandler
{
    public function __construct(private readonly EntityMapper $mapper) {}

    public function glpiItemType(): string
    {
        return 'Entity';
    }

    public function mercatorEndpoint(): string
    {
        return 'entities';
    }

    public function extRefsTag(): string
    {
        return '{GLPI-Entity}';
    }

    /**
     * expand_dropdowns=0 : entities_id doit rester l'id GLPI du parent, résolu en
     * parent_entity_id via le tag {GLPI-Entity} (un chemin expansé ne suffirait pas à
     * distinguer deux entités homonymes).
     */
    public function glpiQueryParams(): array
    {
        return [
            'range' => '0-999',
            'expand_dropdowns' => 0,
        ];
    }

    /**
     * Jamais de suppression ni de [OLD] : une Entité Mercator peut être référencée par
     * des objets d'autres sources ou saisis à la main (owner_id / responsible_id
     * passeraient à null). Une entité dont la source GLPI a disparu est seulement
     * signalée (cf. ReportsVanishedSources).
     */
    public function processOrphans(): bool
    {
        return false;
    }

    public function vanishedSourceLabel(): string
    {
        return 'entité GLPI disparue';
    }

    public function filterItem(array $item): bool
    {
        if ($this->mapper->entityName($item) === null) {
            Log::warning("[entities] Entité GLPI #{$item['id']} ignorée : nom « ".($item['name'] ?? '').' » trop court pour Mercator ('.EntityMapper::MIN_NAME_LENGTH.' caractères minimum)');

            return false;
        }

        return true;
    }

    public function completenameFallback(array $glpiItem): ?string
    {
        return $this->mapper->completenameName($glpiItem);
    }

    public function map(array $glpiItem, array $context): array
    {
        return $this->mapper->map($glpiItem, $context);
    }
}
