<?php

namespace App\Services\Glpi\Handlers;

use App\Services\Glpi\Contracts\DisambiguatesHomonymNames;
use App\Services\Glpi\Contracts\ReclaimsStaleRecordsByName;
use App\Services\Glpi\Contracts\SupportsBayResolution;
use App\Services\Glpi\Contracts\SupportsGlpiItemDetail;
use App\Services\Glpi\Contracts\SupportsOwnership;
use App\Services\Glpi\Contracts\SyncHandler;
use App\Services\Glpi\Handlers\Concerns\DisambiguatesByAssetIdentity;
use App\Services\Glpi\Handlers\Concerns\MatchesGlpiDropdownType;
use App\Services\Glpi\Mappers\PhysicalSecurityDeviceMapper;

class PhysicalSecurityDeviceSyncHandler implements DisambiguatesHomonymNames, ReclaimsStaleRecordsByName, SupportsBayResolution, SupportsGlpiItemDetail, SupportsOwnership, SyncHandler
{
    use DisambiguatesByAssetIdentity;
    use MatchesGlpiDropdownType;

    public function __construct(private readonly PhysicalSecurityDeviceMapper $mapper) {}

    public function glpiItemType(): string
    {
        return 'NetworkEquipment';
    }

    public function mercatorEndpoint(): string
    {
        return 'physical-security-devices';
    }

    public function glpiQueryParams(): array
    {
        return [
            'range'             => '0-999',
            'expand_dropdowns'  => 1,
            'with_networkports' => 1,
        ];
    }

    /**
     * Infocom (mise en service, garantie, réforme — issue #19) : with_infocoms n'est
     * pas fiable sur la requête de collection, il est demandé item par item.
     * expand_dropdowns=1 pour que la fusion avec l'item de collection conserve les
     * libellés (fabricant, modèle, lieu…) et non des ids.
     */
    public function glpiDetailParams(): array
    {
        return [
            'expand_dropdowns' => 1,
            'with_infocoms' => 1,
        ];
    }

    public function processOrphans(): bool
    {
        // Supprime (ou marque [OLD]) les items Mercator absents de GLPI, cf. issue #13.
        return true;
    }

    /**
     * Inclut uniquement les NetworkEquipment dont le networkequipmenttypes_id est
     * dans GLPI_NETWORK_DEVICE_TYPES_PHYSICAL_SECURITY_DEVICES. Vide = aucun (opt-in explicite).
     */
    public function filterItem(array $item): bool
    {
        $allowed = config('glpi.network_device_types.physical_security_devices', []);

        if (empty($allowed)) {
            return false;
        }

        return $this->matchesType($item['networkequipmenttypes_id'] ?? null, $allowed);
    }

    public function map(array $glpiItem, array $context): array
    {
        return $this->mapper->map($glpiItem, $context);
    }
}
