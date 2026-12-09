<?php

namespace App\Services\Glpi\Mappers\Concerns;

/**
 * Règles communes aux items GLPI (Entity, Group) synchronisés vers les Entités
 * Mercator (endpoint "entities").
 */
trait MapsMercatorEntity
{
    /**
     * Contraintes de entities.name côté Mercator (StoreEntityRequest : min:3, max:64).
     */
    public const MIN_NAME_LENGTH = 3;

    public const MAX_NAME_LENGTH = 64;

    /**
     * Nom Mercator d'un item : son nom propre, ou son chemin complet (completename)
     * quand le nom propre est trop court pour Mercator (ex. groupe « IT »). Tronqué à
     * MAX_NAME_LENGTH. null si aucun des deux n'atteint MIN_NAME_LENGTH : l'item est
     * alors exclu par le handler (cf. filterItem()).
     */
    public function entityName(array $item): ?string
    {
        foreach ([$item['name'] ?? null, $item['completename'] ?? null] as $candidate) {
            $candidate = $this->cleanName($candidate);

            if ($candidate !== null && mb_strlen($candidate) >= self::MIN_NAME_LENGTH) {
                return $this->truncateName($candidate);
            }
        }

        return null;
    }

    /**
     * Chemin complet tronqué, pour lever une collision de nom (cf. FallsBackToCompletename).
     */
    public function completenameName(array $item): ?string
    {
        $completename = $this->cleanName($item['completename'] ?? null);

        return $completename !== null && mb_strlen($completename) >= self::MIN_NAME_LENGTH
            ? $this->truncateName($completename)
            : null;
    }

    /**
     * id Mercator du parent, résolu via les items de ce handler déjà synchronisés
     * (context['glpi_id_map'] : id GLPI → id Mercator, mis à jour en cours de run par
     * GlpiSyncService ; les items sont traités par level croissant). null si le parent
     * n'est pas (encore) dans Mercator : hors filtre, non assignable…
     */
    protected function resolveParentId(?int $parentGlpiId, array $context): ?int
    {
        if ($parentGlpiId === null) {
            return null;
        }

        $mercId = $context['glpi_id_map'][(string) $parentGlpiId] ?? null;

        // ids négatifs : items "créés" en dry-run, sans id Mercator réel.
        return is_int($mercId) && $mercId > 0 ? $mercId : null;
    }

    private function cleanName(mixed $name): ?string
    {
        if (! is_string($name)) {
            return null;
        }

        $name = trim(html_entity_decode($name, ENT_QUOTES | ENT_HTML5));

        return $name === '' ? null : $name;
    }

    private function truncateName(string $name): string
    {
        return mb_strlen($name) > self::MAX_NAME_LENGTH
            ? rtrim(mb_substr($name, 0, self::MAX_NAME_LENGTH))
            : $name;
    }
}
