<?php

namespace App\Services\Glpi\Mappers;

use App\Services\Glpi\Mappers\Concerns\MapsMercatorEntity;

class EntityMapper
{
    use MapsMercatorEntity;

    /**
     * Champs GLPI de l'entité reportés dans la description Mercator. Liste fermée :
     * l'itemtype Entity porte en API v1 une centaine de colonnes de configuration
     * (notifications, alertes, gabarits…) sans intérêt pour la cartographie.
     * Noms v1 ; ItemNormalizer renomme les champs v2 (city → town, phone → phonenumber).
     */
    private const DESCRIPTION_FIELDS = [
        'registration_number', 'address', 'postcode', 'town', 'state', 'country',
        'website', 'phonenumber', 'fax', 'email',
    ];

    /**
     * Mappe une Entity GLPI (expand_dropdowns=0 : entities_id = id du parent) vers un
     * payload Entité Mercator.
     *
     * "type" n'est pas envoyé : vide à la création (défaut Mercator), il n'écrase pas
     * un type saisi à la main sur une entité existante reprise par le repli par nom.
     *
     * @param  array  $context  ['glpi_id_map' => [id GLPI => id Mercator]]
     */
    public function map(array $item, array $context = []): array
    {
        return [
            'name' => $this->entityName($item) ?? (string) ($item['name'] ?? ''),
            'description' => $this->buildDescription($item),
            'parent_entity_id' => $this->resolveParentId($this->parentId($item), $context),
        ];
    }

    /**
     * id GLPI de l'entité parente. L'entité racine (id 0) n'a pas de parent : selon la
     * version de GLPI et l'API, son entities_id vaut null, -1 ou 0 (son propre id). Un
     * enfant direct de la racine a, lui, entities_id = 0 : 0 est donc un parent valide.
     */
    public function parentId(array $item): ?int
    {
        $parent = $item['entities_id'] ?? null;

        if (! is_numeric($parent) || (int) $parent < 0 || (int) $parent === (int) ($item['id'] ?? -1)) {
            return null;
        }

        return (int) $parent;
    }

    private function buildDescription(array $item): ?string
    {
        $base = trim((string) ($item['comment'] ?? ''));

        $extras = [];
        foreach (self::DESCRIPTION_FIELDS as $field) {
            $value = $item[$field] ?? null;

            if (is_scalar($value) && ! is_bool($value) && trim((string) $value) !== '' && (string) $value !== '0') {
                $extras[] = '"'.$field.'" : "'.trim((string) $value).'"';
            }
        }

        $description = $extras === [] ? $base : trim($base.'<br>'.implode('<br>', $extras));

        return $description === '' ? null : $description;
    }
}
