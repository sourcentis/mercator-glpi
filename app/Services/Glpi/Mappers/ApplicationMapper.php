<?php

namespace App\Services\Glpi\Mappers;

use App\Services\Glpi\Mappers\Concerns\AppendsUnmappedFields;
use App\Services\Glpi\Mappers\Concerns\MapsOwnership;
use Illuminate\Support\Facades\Log;

class ApplicationMapper
{
    use AppendsUnmappedFields;
    use MapsOwnership;

    /**
     * Longueur max du champ "name" côté Mercator (applications.name). Les noms de
     * logiciels GLPI plus longs sont tronqués pour éviter un rejet HTTP 422
     * ("attribute cannot be greater than: max characters").
     */
    private const MAX_NAME_LENGTH = 64;

    /**
     * Mappe un Software GLPI (expand_dropdowns=1) vers un payload Application Mercator.
     *
     * @param  array  $item  Software GLPI brut
     * @param  array  $context  ['entities_map', 'ownership'] (cf. MapsOwnership)
     */
    public function map(array $item, array $context = []): array
    {
        $payload = array_filter([
            'name' => $this->truncateName($item['name']),
            'description' => $this->buildDescription($item, [...$this->ownershipSourceFields(),
                'manufacturers_id', 'softwarecategories_id', 'users_id_tech', 'date', 'locations_id',
            ]),
            'product' => $item['name'],
            'vendor' => $this->nullable($item['manufacturers_id'] ?? null),
            'editor' => $this->nullable($item['manufacturers_id'] ?? null),
            'type' => $this->nullable($item['softwarecategories_id'] ?? null),
            'install_date' => $this->parseDate($item['date'] ?? null),
        ], fn ($v) => $v !== null);

        return $this->applyOwnership($payload, $item, $context, legacyResponsibleText: true);
    }

    // -------------------------------------------------------------------------
    // Utilitaires
    // -------------------------------------------------------------------------

    /**
     * Retourne null si la valeur est vide, 0, ou "0".
     * GLPI retourne 0 pour les dropdowns non renseignés avec expand_dropdowns.
     */
    private function truncateName(string $name): string
    {
        if (mb_strlen($name) <= self::MAX_NAME_LENGTH) {
            return $name;
        }

        $truncated = mb_substr($name, 0, self::MAX_NAME_LENGTH);

        Log::debug('[applications] Nom tronqué à '.self::MAX_NAME_LENGTH." caractères : \"{$name}\" → \"{$truncated}\"");

        return $truncated;
    }

    private function nullable(mixed $value): mixed
    {
        if ($value === null || $value === 0 || $value === '0' || $value === '') {
            return null;
        }

        return $value;
    }

    private function parseDate(?string $date): ?string
    {
        if (! $date || $date === '0000-00-00') {
            return null;
        }

        return $date;
    }
}
