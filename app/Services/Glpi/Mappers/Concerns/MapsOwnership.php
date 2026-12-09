<?php

namespace App\Services\Glpi\Mappers\Concerns;

use Illuminate\Support\Facades\Log;

/**
 * owner_id / responsible_id Mercator (Entités) d'un objet GLPI.
 *
 * - owner_id       ← entities_id de l'objet (entité GLPI) → Entité taguée {GLPI-Entity}<id> ;
 * - responsible_id ← groups_id_tech (groupe technique)     → Entité taguée {GLPI-Group}<id>.
 *
 * Résolution par tag uniquement, via context['entities_map'] construit par
 * GlpiSyncService::buildEntitiesMap() (aucun appel HTTP ici) :
 *   'tags'         => ['{GLPI-Entity}3' => id Mercator, '{GLPI-Group}4' => id Mercator]
 *   'entity_paths' => [chemin complet GLPI (minuscules) => id GLPI de l'entité]
 *   'group_names'  => [chemin complet ou nom GLPI (minuscules) => id GLPI du groupe, null si ambigu]
 * Les items GLPI étant lus avec expand_dropdowns=1, entities_id et groups_id_tech sont
 * des chemins / noms, d'où les index entity_paths / group_names.
 *
 * context['ownership'] : ['owner' => bool, 'responsible' => bool, 'supported' => bool].
 * supported = false (Mercator antérieur à owner_id / responsible_id, ou contexte sans
 * entities_map) : comportement historique — responsible texte ← users_id_tech pour les
 * mappers qui l'envoyaient, technicien et groupes techniques dans la description.
 */
trait MapsOwnership
{
    /** @var array<string, true> clés déjà signalées par un warning (un seul par valeur et par run) */
    private array $ownershipWarned = [];

    /**
     * Champs GLPI portés par applyOwnership() : à exclure de buildDescription().
     */
    protected function ownershipSourceFields(): array
    {
        return ['users_id_tech', 'groups_id_tech'];
    }

    /**
     * @param  bool  $withResponsible  false pour les objets sans groupe technique (Location → sites, buildings)
     * @param  bool  $legacyResponsibleText  le mapper envoyait historiquement responsible ← users_id_tech
     * @param  bool  $describe  ajouter technicien / groupes à la description (false : description non gérée)
     */
    protected function applyOwnership(
        array $payload,
        array $item,
        array $context,
        bool $withResponsible = true,
        bool $legacyResponsibleText = false,
        bool $describe = true,
    ): array {
        $options = ($context['ownership'] ?? []) + [
            'owner' => true,
            'responsible' => true,
            'supported' => isset($context['entities_map']),
        ];

        $technician = $this->ownershipValue($item['users_id_tech'] ?? null);
        $groups = $this->ownershipGroupValues($item['groups_id_tech'] ?? null);
        $lines = [];

        if (! $options['supported']) {
            // TODO(2027-06) : supprimer ce mode quand plus aucun Mercator sans owner_id /
            // responsible_id n'est supporté (cf. CHANGELOG).
            if ($withResponsible) {
                if ($legacyResponsibleText && $technician !== null) {
                    $payload['responsible'] = $technician;
                } elseif ($technician !== null) {
                    $lines[] = $this->descriptionLine('Technicien responsable', $technician);
                }
                if ($groups !== []) {
                    $lines[] = $this->descriptionLine('Groupes techniques', implode(', ', $groups));
                }
            }

            return $describe ? $this->appendOwnershipLines($payload, $lines) : $payload;
        }

        $map = $context['entities_map'] ?? [];

        if ($options['owner']) {
            $payload['owner_id'] = $this->resolveOwnerId($item, $map);
        }

        if ($withResponsible) {
            if ($options['responsible']) {
                [$payload['responsible_id'], $others] = $this->resolveResponsibleId($item, $groups, $map);

                if ($others !== []) {
                    $lines[] = $this->descriptionLine('Autres groupes techniques', implode(', ', $others));
                }
            } elseif ($groups !== []) {
                $lines[] = $this->descriptionLine('Groupes techniques', implode(', ', $groups));
            }

            if ($technician !== null) {
                $lines[] = $this->descriptionLine('Technicien responsable', $technician);
            }
        }

        return $describe ? $this->appendOwnershipLines($payload, $lines) : $payload;
    }

    private function resolveOwnerId(array $item, array $map): ?int
    {
        $entity = $item['entities_id'] ?? null;

        if ($entity === null || $entity === '' || $entity === -1 || $entity === '-1') {
            return null;
        }

        $glpiId = is_numeric($entity)
            ? (int) $entity
            : ($map['entity_paths'][$this->ownershipKey((string) $entity)] ?? null);

        $mercId = $glpiId !== null ? ($map['tags']['{GLPI-Entity}'.$glpiId] ?? null) : null;

        if ($mercId === null) {
            $this->warnOwnershipOnce(
                'entity|'.$entity,
                "[owner] Entité GLPI « {$entity} » introuvable dans Mercator ({GLPI-Entity}".($glpiId ?? '?').') — owner_id = null (synchronisez le type entities)'
            );
        }

        return $mercId;
    }

    /**
     * Premier groupe technique (par id GLPI croissant) → responsible_id ; les autres
     * sont renvoyés pour la description.
     *
     * @param  list<string>  $groups
     * @return array{0: ?int, 1: list<string>}
     */
    private function resolveResponsibleId(array $item, array $groups, array $map): array
    {
        if ($groups === []) {
            return [null, []];
        }

        // id GLPI de chaque groupe ; un nom inconnu ou ambigu est classé en dernier.
        $resolved = [];
        foreach ($groups as $group) {
            $resolved[] = [
                'label' => $group,
                'id' => is_numeric($group) ? (int) $group : ($map['group_names'][$this->ownershipKey($group)] ?? null),
            ];
        }
        usort($resolved, fn ($a, $b) => [$a['id'] === null, $a['id']] <=> [$b['id'] === null, $b['id']]);

        $first = array_shift($resolved);
        $others = array_column($resolved, 'label');

        if ($others !== []) {
            Log::debug("[responsible] {$item['name']} : ".(count($others) + 1)." groupes techniques, « {$first['label']} » retenu (plus petit id GLPI)");
        }

        $mercId = $first['id'] !== null ? ($map['tags']['{GLPI-Group}'.$first['id']] ?? null) : null;

        if ($mercId === null) {
            $reason = $first['id'] === null && array_key_exists($this->ownershipKey($first['label']), $map['group_names'] ?? [])
                ? 'nom ambigu dans GLPI'
                : 'introuvable dans Mercator ({GLPI-Group}'.($first['id'] ?? '?').')';
            $this->warnOwnershipOnce(
                'group|'.$first['label'],
                "[responsible] Groupe technique GLPI « {$first['label']} » {$reason} — responsible_id = null (synchronisez le type groups)"
            );
        }

        return [$mercId, $others];
    }

    /**
     * groups_id_tech : nom / chemin (expand_dropdowns=1), id, ou liste (GLPI 11 : plusieurs
     * groupes techniques, liste en API v2). Valeurs vides (0, '', []) ignorées.
     *
     * @return list<string>
     */
    private function ownershipGroupValues(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];

        return array_values(array_unique(array_filter(
            array_map(fn ($v) => $this->ownershipValue($v), $values),
            fn ($v) => $v !== null
        )));
    }

    private function ownershipValue(mixed $value): ?string
    {
        if (! is_scalar($value) || is_bool($value)) {
            return null;
        }

        $value = trim(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5));

        return $value === '' || $value === '0' ? null : $value;
    }

    private function ownershipKey(string $value): string
    {
        return mb_strtolower(trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5)));
    }

    private function descriptionLine(string $label, string $value): string
    {
        return '"'.$label.'" : "'.$value.'"';
    }

    private function appendOwnershipLines(array $payload, array $lines): array
    {
        if ($lines === []) {
            return $payload;
        }

        $base = trim((string) ($payload['description'] ?? ''));
        $payload['description'] = trim($base.($base === '' ? '' : '<br>').implode('<br>', $lines));

        return $payload;
    }

    private function warnOwnershipOnce(string $key, string $message): void
    {
        if (isset($this->ownershipWarned[$key])) {
            Log::debug($message);

            return;
        }

        $this->ownershipWarned[$key] = true;
        Log::warning($message);
    }
}
