<?php

namespace App\Services\Glpi\Mappers;

use App\Services\Glpi\Mappers\Concerns\AppendsUnmappedFields;
use App\Services\Glpi\Mappers\Concerns\MapsOwnership;

class SiteMapper
{
    use AppendsUnmappedFields;
    use MapsOwnership;

    /**
     * Mappe une Location GLPI racine (locations_id = 0) vers un payload Mercator sites.
     *
     * Mercator Site : name, description, owner_id (entité GLPI de la Location ; pas de
     * groupe technique sur une Location, donc pas de responsible_id).
     *
     * @param  array  $item  Location GLPI brut (racine)
     * @param  array  $context  ['entities_map', 'ownership'] (cf. MapsOwnership)
     */
    public function map(array $item, array $context = []): array
    {
        return $this->applyOwnership([
            'name' => $item['name'],
            'description' => $this->buildDescription($item, ['locations_id']),
        ], $item, $context, withResponsible: false);
    }
}
