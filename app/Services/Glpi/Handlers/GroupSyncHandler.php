<?php

namespace App\Services\Glpi\Handlers;

use App\Services\Glpi\Contracts\FallsBackToCompletename;
use App\Services\Glpi\Contracts\ReportsVanishedSources;
use App\Services\Glpi\Contracts\SupportsCustomExtRefsTag;
use App\Services\Glpi\Contracts\SyncHandler;
use App\Services\Glpi\Handlers\Concerns\MatchesGlpiDropdownType;
use App\Services\Glpi\Mappers\GroupMapper;
use Illuminate\Support\Facades\Log;

/**
 * Groupes GLPI → Entités Mercator (endpoint "entities", tag {GLPI-Group}<id>).
 *
 * Seuls les groupes pouvant être assignés (is_assign = 1, « maybe_assigned » en API v2)
 * sont synchronisés : ce sont eux qui peuvent être groupe technique d'un objet, donc
 * responsible_id côté Mercator. GLPI_GROUPS restreint encore la liste (noms, chemins
 * complets ou ids ; vide = tous les groupes assignables).
 *
 * Voir EntitySyncHandler pour le partage de l'endpoint "entities".
 */
class GroupSyncHandler implements FallsBackToCompletename, ReportsVanishedSources, SupportsCustomExtRefsTag, SyncHandler
{
    use MatchesGlpiDropdownType;

    public function __construct(private readonly GroupMapper $mapper) {}

    public function glpiItemType(): string
    {
        return 'Group';
    }

    public function mercatorEndpoint(): string
    {
        return 'entities';
    }

    public function extRefsTag(): string
    {
        return '{GLPI-Group}';
    }

    /**
     * expand_dropdowns=0 : groups_id doit rester l'id GLPI du groupe parent (cf.
     * EntitySyncHandler::glpiQueryParams()).
     */
    public function glpiQueryParams(): array
    {
        return [
            'range' => '0-999',
            'expand_dropdowns' => 0,
        ];
    }

    /**
     * Jamais de suppression ni de [OLD] (cf. EntitySyncHandler::processOrphans()).
     */
    public function processOrphans(): bool
    {
        return false;
    }

    public function vanishedSourceLabel(): string
    {
        return 'groupe GLPI disparu';
    }

    public function filterItem(array $item): bool
    {
        // Absent ou null (API v2 < 2.3 sans « maybe_assigned », ligne de collection
        // tronquée) : le groupe est conservé.
        if (isset($item['is_assign']) && ! (int) $item['is_assign']) {
            Log::debug("[entities] Groupe GLPI ignoré (non assignable) : {$item['name']}");

            return false;
        }

        $allowed = config('glpi.groups', []);

        if ($allowed !== []
            && ! $this->matchesType($item['id'] ?? null, $allowed)
            && ! $this->matchesType($item['name'] ?? null, $allowed)
            && ! $this->matchesType($item['completename'] ?? null, $allowed)) {
            Log::debug("[entities] Groupe GLPI ignoré (hors GLPI_GROUPS) : {$item['name']}");

            return false;
        }

        if ($this->mapper->entityName($item) === null) {
            Log::warning("[entities] Groupe GLPI #{$item['id']} ignoré : nom « ".($item['name'] ?? '').' » trop court pour Mercator ('.GroupMapper::MIN_NAME_LENGTH.' caractères minimum)');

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
