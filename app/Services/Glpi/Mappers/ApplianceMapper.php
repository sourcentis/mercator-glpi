<?php

namespace App\Services\Glpi\Mappers;

use App\Services\Glpi\Mappers\Concerns\AppendsUnmappedFields;
use App\Services\Glpi\Mappers\Concerns\MapsInfocomLifecycle;
use App\Services\Glpi\Mappers\Concerns\MapsOwnership;
use Illuminate\Support\Facades\Log;

class ApplianceMapper
{
    use AppendsUnmappedFields;
    use MapsInfocomLifecycle;
    use MapsOwnership;

    /**
     * Endpoints Mercator valides pour GLPI_APPLIANCE_MERCATOR_ENDPOINT — dupliqué
     * depuis ApplianceSyncHandler::VALID_ENDPOINTS (même liste, pas de dépendance
     * croisée entre Mapper et Handler).
     */
    private const VALID_ENDPOINTS = ['activities', 'applications'];

    /**
     * Longueur max du champ "name" côté Mercator (applications.name), cf.
     * ApplicationMapper::MAX_NAME_LENGTH. Ne s'applique qu'en mode "applications" :
     * le payload "activities" n'a pas cette contrainte côté Mercator.
     */
    private const MAX_NAME_LENGTH = 64;

    /**
     * Mappe une Appliance GLPI (expand_dropdowns=1) vers un payload Mercator.
     *
     * L'endpoint cible ("activities" historique, ou "applications" — cf.
     * GLPI_APPLIANCE_MERCATOR_ENDPOINT, issue #12) est lu directement en config,
     * cohérent avec ApplianceSyncHandler::mercatorEndpoint() : le choix du payload
     * est piloté par la configuration, pas par une détection heuristique du contenu
     * de l'item.
     *
     * @param  array  $item  Appliance GLPI brut
     * @param  array  $context  ['entities_map', 'ownership'] (cf. MapsOwnership, mode applications seulement)
     */
    public function map(array $item, array $context = []): array
    {
        return $this->resolveEndpoint() === 'applications'
            ? $this->mapToApplication($item, $context)
            : $this->mapToActivity($item);
    }

    // -------------------------------------------------------------------------
    // Payloads
    // -------------------------------------------------------------------------

    /**
     * Payload Mercator Activity (comportement historique, inchangé) : name,
     * description, responsible.
     */
    private function mapToActivity(array $item): array
    {
        return array_filter([
            'name' => $item['name'],
            'description' => $this->buildDescription($item, ['users_id_tech']),
            'responsible' => $this->nullable($item['users_id_tech'] ?? null),
        ], fn ($v) => $v !== null);
    }

    /**
     * Payload Mercator Application. Contrairement à Software (cf. ApplicationMapper),
     * l'Appliance GLPI n'a pas de manufacturers_id : vendor et editor ne sont pas mappés.
     *
     * install_date ← Infocom use_date (date de mise en service, issue #19), récupéré item
     * par item (cf. ApplianceSyncHandler::glpiDetailParams()). Mercator applications n'a
     * ni date de fin de garantie ni date de fin de vie : seule la mise en service est
     * reprise. Absente côté GLPI : non envoyée (pas d'écrasement d'une saisie Mercator).
     *
     * owner_id / responsible_id (cf. MapsOwnership) ; le payload activities, lui, garde
     * responsible en texte (Mercator activities n'a pas de owner_id / responsible_id).
     */
    private function mapToApplication(array $item, array $context): array
    {
        $payload = array_filter([
            'name' => $this->truncateName($item['name']),
            'description' => $this->buildDescription($item, [...$this->ownershipSourceFields(), 'appliancetypes_id']),
            'type' => $this->nullable($item['appliancetypes_id'] ?? null),
            'install_date' => $this->infocomLifecycle($item)['install_date'] ?? null,
        ], fn ($v) => $v !== null);

        return $this->applyOwnership($payload, $item, $context, legacyResponsibleText: true);
    }

    // -------------------------------------------------------------------------
    // Utilitaires
    // -------------------------------------------------------------------------

    private function truncateName(string $name): string
    {
        if (mb_strlen($name) <= self::MAX_NAME_LENGTH) {
            return $name;
        }

        $truncated = mb_substr($name, 0, self::MAX_NAME_LENGTH);

        Log::debug('[appliances] Nom tronqué à '.self::MAX_NAME_LENGTH." caractères : \"{$name}\" → \"{$truncated}\"");

        return $truncated;
    }

    private function resolveEndpoint(): string
    {
        $configured = config('glpi.appliance_mercator_endpoint', 'activities');

        return in_array($configured, self::VALID_ENDPOINTS, true) ? $configured : 'activities';
    }

    /**
     * Retourne null si la valeur est vide, 0, ou "0".
     * GLPI retourne 0 pour les dropdowns non renseignés avec expand_dropdowns.
     */
    private function nullable(mixed $value): mixed
    {
        if ($value === null || $value === 0 || $value === '0' || $value === '') {
            return null;
        }

        return $value;
    }
}
