<?php

namespace App\Services\Glpi\Mappers;

use App\Services\Glpi\Mappers\Concerns\MapsMercatorEntity;

class GroupMapper
{
    use MapsMercatorEntity;

    /**
     * Mappe un Group GLPI (expand_dropdowns=0 : groups_id = id du groupe parent) vers
     * un payload Entité Mercator.
     *
     * @param  array  $context  ['glpi_id_map' => [id GLPI => id Mercator]]
     */
    public function map(array $item, array $context = []): array
    {
        $comment = trim((string) ($item['comment'] ?? ''));

        return [
            'name' => $this->entityName($item) ?? (string) ($item['name'] ?? ''),
            'description' => $comment === '' ? null : $comment,
            'parent_entity_id' => $this->resolveParentId($this->parentId($item), $context),
        ];
    }

    /**
     * id GLPI du groupe parent ; 0 = groupe racine (les ids de groupe commencent à 1).
     */
    public function parentId(array $item): ?int
    {
        $parent = $item['groups_id'] ?? null;

        return is_numeric($parent) && (int) $parent > 0 ? (int) $parent : null;
    }
}
