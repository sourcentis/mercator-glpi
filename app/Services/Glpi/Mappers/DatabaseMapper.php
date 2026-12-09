<?php

namespace App\Services\Glpi\Mappers;

use App\Services\Glpi\Mappers\Concerns\MapsOwnership;

class DatabaseMapper
{
    use MapsOwnership;

    /**
     * Mappe une Database GLPI vers un payload Mercator databases.
     *
     * L'identifiant GLPI n'est plus porté par description : il est géré par
     * ext_refs (tag {GLPI}N), calculé de façon centralisée par GlpiSyncService.
     */
    public function map(array $item, array $context): array
    {
        // Type de technologie résolu via la DatabaseInstance parente (cf.
        // GlpiSyncService::buildDatabaseInstanceMaps(), SupportsDatabaseInstanceResolution).
        // Absent du contexte ou vide : la clé 'type' est omise (pas envoyée à null/'')
        // afin de ne jamais écraser une valeur déjà présente côté Mercator.
        $type = $context['database_types'][$item['id']] ?? null;

        // Date de mise en service : Infocom de la DatabaseInstance parente (issue #19),
        // même résolution que le type. Absente : non envoyée (pas d'écrasement).
        $installDate = $context['database_install_dates'][$item['id']] ?? null;

        $payload = array_filter([
            'name' => $this->padName($item['name'] ?? null),
            'type' => $type !== '' ? $type : null,
            'install_date' => $installDate,
            'update_source' => 'GLPI',
        ], fn ($v) => $v !== null);

        // Pas de description envoyée pour les bases (saisie Mercator préservée) : le
        // technicien et les groupes techniques supplémentaires n'y sont pas reportés.
        return $this->applyOwnership($payload, $item, $context, describe: false);
    }

    /**
     * Mercator exige un nom d'au moins 3 caractères : complète avec des "_" les noms
     * GLPI plus courts (ex. "db" → "db_", "x" → "x__") plutôt que de rejeter la base.
     */
    private function padName(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return $name;
        }

        $missing = 3 - mb_strlen($name);

        return $missing > 0 ? $name.str_repeat('_', $missing) : $name;
    }
}
