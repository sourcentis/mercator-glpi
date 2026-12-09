<?php

namespace App\Services\Glpi;

use App\Services\Glpi\Concerns\FiltersMercatorPerimeter;
use App\Services\Glpi\Contracts\DisambiguatesHomonymNames;
use App\Services\Glpi\Contracts\FallsBackToCompletename;
use App\Services\Glpi\Contracts\FiltersEntityTree;
use App\Services\Glpi\Contracts\GlpiClientInterface;
use App\Services\Glpi\Contracts\ReclaimsStaleRecordsByName;
use App\Services\Glpi\Contracts\ReportsVanishedSources;
use App\Services\Glpi\Contracts\SupportsBayResolution;
use App\Services\Glpi\Contracts\SupportsCustomExtRefsTag;
use App\Services\Glpi\Contracts\SupportsDatabaseInstanceResolution;
use App\Services\Glpi\Contracts\SupportsExplicitEntityFilter;
use App\Services\Glpi\Contracts\SupportsGlpiItemDetail;
use App\Services\Glpi\Contracts\SupportsGlpiOperatingSystem;
use App\Services\Glpi\Contracts\SupportsOwnership;
use App\Services\Glpi\Contracts\SyncHandler;
use App\Services\Mercator\Contracts\MercatorClientInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

class GlpiSyncService
{
    use FiltersMercatorPerimeter;

    /**
     * Itemtypes GLPI ne possédant pas d'attribut "statut" (states_id).
     * Le filtrage par statut est ignoré pour ces types, quelle que soit
     * la config GLPI_ALLOWED_STATES / GLPI_ALLOWED_STATES_<TYPE>.
     * Software : le statut n'existe qu'au niveau SoftwareVersion, non synchronisé
     * (cf. issue #12).
     */
    private const STATELESS_ITEM_TYPES = ['Location', 'Domain', 'Software', 'Database'];

    /**
     * Index GLPI des entités et groupes (chemin / nom → id GLPI), par client GLPI : chargé
     * une seule fois par run, ces données ne changent pas d'un handler à l'autre.
     *
     * @var array<int, array{entity_paths: array<string, int>, group_names: array<string, ?int>}>
     */
    private array $glpiOwnershipIndex = [];

    /**
     * Endpoints Mercator portant owner_id / responsible_id (migration Mercator
     * add_owner_responsible_entities, décembre 2026), parmi ceux de ce connecteur. Un
     * handler SupportsOwnership dont l'endpoint n'y figure pas (Appliance en mode
     * activities) est traité sans owner_id / responsible_id ni détection.
     */
    private const OWNERSHIP_ENDPOINTS = [
        'sites', 'buildings', 'bays', 'workstations', 'logical-servers', 'physical-servers',
        'peripherals', 'phones', 'physical-switches', 'physical-routers', 'wifi-terminals',
        'physical-security-devices', 'storage-devices', 'clusters', 'databases', 'applications',
    ];

    /**
     * TODO(2027-06) : supprimer la compatibilité avec les Mercator antérieurs à owner_id /
     * responsible_id (detectOwnershipSupport(), mode historique de MapsOwnership, cf.
     * CHANGELOG).
     *
     * Dernier résultat de détection sur un endpoint non vide (même Mercator pour tout le
     * run) : sert de repli pour un endpoint vide. null tant que rien n'est détecté.
     */
    private ?bool $ownershipSupported = null;

    /** @var array<string, true> endpoints déjà signalés « Mercator sans owner_id / responsible_id » */
    private array $ownershipUnsupportedWarned = [];

    /**
     * Synchronise un type d'item GLPI vers Mercator.
     *
     * Retourne un tableau de stats. Si l'endpoint Mercator n'existe pas (HTTP 404),
     * retourne les stats vides avec 'endpoint_missing' => true afin que la commande
     * puisse afficher un avertissement sans comptabiliser d'erreur.
     *
     * $perimeterId (option --perimeter / MERCATOR_PERIMETER_ID) : périmètre Mercator
     * imposé aux items créés ET mis à jour (il remplace le périmètre existant). null =
     * aucun perimeter_id envoyé : Mercator applique son défaut à la création et le
     * périmètre d'un item existant n'est pas modifié. Quand il est défini, seuls les
     * items de ce périmètre sont réconciliés (par ext_refs comme par nom) et nettoyés,
     * et les buildings, sites et bays sont résolus dans ce périmètre uniquement.
     *
     * @return array{created: int, updated: int, deleted: int, marked_old: int, errors: int, endpoint_missing: bool}
     */
    public function sync(
        GlpiClientInterface $glpi,
        MercatorClientInterface $mercator,
        SyncHandler $handler,
        bool $dryRun = false,
        ?int $perimeterId = null,
    ): array {
        $stats = ['created' => 0, 'updated' => 0, 'deleted' => 0, 'marked_old' => 0, 'errors' => 0, 'endpoint_missing' => false];
        $endpoint = $handler->mercatorEndpoint();

        // Tag ext_refs de ce handler ({GLPI} par défaut). Distinct pour les handlers dont
        // l'endpoint cible est configurable et peut donc entrer en collision avec un autre
        // handler sur le même endpoint (ex. Appliance/Software → applications, cf.
        // SupportsCustomExtRefsTag, issue #12).
        $extRefsTag = $handler instanceof SupportsCustomExtRefsTag ? $handler->extRefsTag() : '{GLPI}';

        // ── 1. Chargement des données ─────────────────────────────────────────

        $buildingsMap = $this->buildBuildingsMap($mercator, $perimeterId);
        $sitesMap = $this->buildSitesMap($mercator, $perimeterId);

        $glpiItems = $glpi->getItems(
            $handler->glpiItemType(),
            $handler->glpiQueryParams()
        );

        Log::debug("[{$endpoint}] {$handler->glpiItemType()} GLPI : ".count($glpiItems).' item(s) reçu(s)');

        // Ids GLPI reçus avant tout filtrage : un enregistrement Mercator tagué d'un id
        // absent de cette liste a vraiment perdu sa source (cf. ReportsVanishedSources,
        // étape 7) — et non simplement été écarté par un filtre de ce run.
        $fetchedGlpiIds = array_fill_keys(array_map(fn ($item) => (string) $item['id'], $glpiItems), true);

        // ── 2. Filtrage par statut (Évolution 2) ──────────────────────────────

        $itemType = $handler->glpiItemType();
        $isStateless = in_array($itemType, self::STATELESS_ITEM_TYPES, true);

        if ($isStateless && ! empty($this->resolveAllowedStates($itemType))) {
            $detail = $itemType === 'Software'
                ? ' (le statut existe au niveau SoftwareVersion, non synchronisé)'
                : '';
            Log::warning("[{$endpoint}] Filtre statut [{$itemType}] : configuration ignorée — {$itemType} ne possède pas d'attribut states_id dans GLPI{$detail}");
        }

        $allowedStates = $isStateless ? [] : $this->resolveAllowedStates($itemType);

        if (! empty($allowedStates)) {
            $before = count($glpiItems);
            $glpiItems = array_values(array_filter(
                $glpiItems,
                fn ($item) => $this->matchesState($item, $allowedStates)
            ));
            $filtered = $before - count($glpiItems);
            Log::debug("[{$endpoint}] Filtre statut [{$handler->glpiItemType()}] : {$filtered} item(s) exclus, ".count($glpiItems).' conservé(s)');
        }

        // ── 2b. Filtrage explicite par entité ─────────────────────────────────
        // GLPI restreint normalement les items retournés à l'entité active de la
        // session (changeActiveEntities, cf. GlpiClient::authenticate()). Certains
        // itemtypes (Domain) ignorent cette restriction côté serveur : on retente
        // alors un filtrage explicite ici, par comparaison de chemin (completename).

        if ($handler instanceof SupportsExplicitEntityFilter) {
            $entityId = $glpi->getEntityId();

            if ($entityId !== null) {
                $entityPath = $this->resolveEntityPath($glpi, $entityId);

                Log::debug("[{$endpoint}] Filtre entité [{$handler->glpiItemType()}] : entité configurée #{$entityId} → chemin résolu : ".($entityPath ?? '(non résolu)'));

                if ($entityPath !== null) {
                    $before = count($glpiItems);
                    $excludedNames = [];
                    $glpiItems = array_values(array_filter(
                        $glpiItems,
                        function ($item) use ($entityPath, &$excludedNames) {
                            $keep = $this->matchesEntity($item['entities_id'] ?? null, $entityPath);
                            if (! $keep) {
                                $excludedNames[] = ($item['name'] ?? '?').' (entities_id='.($item['entities_id'] ?? '?').')';
                            }

                            return $keep;
                        }
                    ));
                    $filtered = $before - count($glpiItems);
                    Log::debug("[{$endpoint}] Filtre entité [{$handler->glpiItemType()}] : {$filtered} item(s) exclus, ".count($glpiItems).' conservé(s)'.($excludedNames !== [] ? ' — exclus : '.implode(', ', $excludedNames) : ''));
                } else {
                    Log::warning("[{$endpoint}] Filtre entité [{$handler->glpiItemType()}] : entité #{$entityId} non résolue (getItem Entity vide) — filtrage explicite ignoré, tous les items sont conservés");
                }
            }
        }

        // ── 2c. Filtrage de l'arbre des entités (itemtype Entity) ─────────────
        // Pour les entités elles-mêmes, entities_id désigne le PARENT : on compare le
        // chemin complet de l'entité (completename), pour garder l'entité configurée et
        // ses descendantes (cf. FiltersEntityTree).

        if ($handler instanceof FiltersEntityTree && ($entityId = $glpi->getEntityId()) !== null) {
            $entityPath = $this->resolveEntityPath($glpi, $entityId);

            if ($entityPath !== null) {
                $before = count($glpiItems);
                $glpiItems = array_values(array_filter(
                    $glpiItems,
                    fn ($item) => (int) $item['id'] === $entityId
                        || $this->matchesEntity($item['completename'] ?? null, $entityPath)
                ));
                Log::debug("[{$endpoint}] Filtre entité [{$handler->glpiItemType()}] : ".($before - count($glpiItems)).' entité(s) hors de « '.$entityPath.' » exclue(s), '.count($glpiItems).' conservée(s)');
            } else {
                Log::warning("[{$endpoint}] Filtre entité [{$handler->glpiItemType()}] : entité #{$entityId} non résolue — filtrage ignoré, toutes les entités sont conservées");
            }
        }

        // ── 3. Filtrage par sous-type (handler::filterItem) ───────────────────

        $before = count($glpiItems);
        $glpiItems = array_values(array_filter($glpiItems, fn ($item) => $handler->filterItem($item)));
        $excluded = $before - count($glpiItems);

        if ($excluded > 0) {
            Log::debug("[{$endpoint}] Filtre sous-type : {$excluded} item(s) exclus, ".count($glpiItems).' conservé(s)');
        }

        // ── 3c. Tri hiérarchique (Location) ────────────────────────────────────
        // Sur une installation Mercator vierge, les Building doivent être créés
        // racine d'abord, puis enfants : sinon une Location de niveau 2 ne trouve
        // pas encore son Building parent dans buildings_map (cf. étape 6) et se
        // retrouve orpheline (building_id/site_id absents). GLPI fournit "level"
        // (profondeur dans l'arbre) sur chaque Location ; les autres itemtypes
        // n'ont pas ce champ, le tri est alors un no-op (usort est stable).
        usort($glpiItems, fn ($a, $b) => ($a['level'] ?? 0) <=> ($b['level'] ?? 0));

        // ── 3b. Enrichissement item par item (with_networkports, with_disks…) ─

        // Un handler peut renvoyer [] pour se passer de l'enrichissement selon sa
        // configuration (ex. Appliance en mode activities : aucun champ à enrichir).
        $detailParams = $handler instanceof SupportsGlpiItemDetail ? $handler->glpiDetailParams() : [];

        if ($detailParams !== []) {
            foreach ($glpiItems as &$item) {
                $item = array_merge(
                    $item,
                    $glpi->getItem($handler->glpiItemType(), $item['id'], $detailParams)
                );
            }
            unset($item);

            Log::debug("[{$endpoint}] Enrichissement détaillé : ".count($glpiItems).' item(s)');
        }

        // ── 3c. Enrichissement système d'exploitation (Item_OperatingSystem) ───
        // operatingsystems_id n'est pas un champ natif de Computer depuis GLPI 10
        // (relation glpi_items_operatingsystems) : sous-endpoint dédié, item par item.

        if ($handler instanceof SupportsGlpiOperatingSystem) {
            foreach ($glpiItems as &$item) {
                $osItems = $glpi->getSubItems(
                    $handler->glpiItemType(),
                    $item['id'],
                    'Item_OperatingSystem',
                    ['expand_dropdowns' => 1]
                );
                $item['_os'] = $osItems[0] ?? null;
            }
            unset($item);

            Log::debug("[{$endpoint}] Enrichissement OS : ".count($glpiItems).' item(s)');
        }

        // ── 4. Chargement Mercator ────────────────────────────────────────────

        try {
            $mercatorItems = $mercator->getAll($endpoint);
        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), ': 404')) {
                Log::warning("[{$endpoint}] Endpoint non disponible dans Mercator (404) — synchronisation ignorée");
                $stats['endpoint_missing'] = true;

                return $stats;
            }
            throw $e;
        }

        Log::debug("[{$endpoint}] Mercator : ".count($mercatorItems).' item(s) existant(s)');

        // ── 5. Construction des index ─────────────────────────────────────────
        // La réconciliation se fait prioritairement via ext_refs ({GLPI}id) ; le nom
        // (en minuscules) ne sert que de filet de sécurité pour les items Mercator
        // pas encore tagués (migration, création manuelle déjà nommée à l'identique).
        //
        // Handlers DisambiguatesHomonymNames (ex. Database, cf. issue #17) : des items
        // GLPI homonymes sont des ressources INDÉPENDANTES, chacune son enregistrement
        // Mercator. Le repli par nom est restreint aux items Mercator non tagués
        // ($untaggedByName), et $reservedNames (nom → id Mercator) sert à éviter un 422
        // "already been taken" lors d'une création ou d'un renommage. Mercator n'imposant
        // l'unicité des noms que par périmètre, seuls les noms du périmètre cible sont
        // réservés quand --perimeter est défini (tous sinon).
        $disambiguates = $handler instanceof DisambiguatesHomonymNames;

        $mercByGlpiId = [];
        $mercByName = [];
        $untaggedByName = [];
        $reservedNames = [];

        $reclaimsStale = $disambiguates && $handler instanceof ReclaimsStaleRecordsByName;
        $currentGlpiIds = $reclaimsStale
            ? array_fill_keys(array_map(fn ($item) => (string) $item['id'], $glpiItems), true)
            : [];

        if ($disambiguates) {
            foreach ($mercatorItems as $item) {
                if ($perimeterId === null || $this->inPerimeter($item, $perimeterId)) {
                    $reservedNames[strtolower($item['name'])] = $item['id'];
                }
            }
        }
        // Ordre historique : pour un même tag ext_refs, le dernier item lu l'emporte ; pour
        // un même nom, le premier.
        //
        // Avec un périmètre cible (--perimeter), seuls les items de ce périmètre sont
        // candidats à la réconciliation, par tag comme par nom : un item d'un autre
        // périmètre (ex. alimenté par une autre instance GLPI, dont les ids — donc les tags
        // {GLPI}<id> — recoupent ceux de cette instance) n'est jamais modifié, déplacé ni
        // nettoyé. Mercator n'imposant l'unicité des noms que par périmètre, un nouvel item
        // est créé dans le périmètre cible.
        foreach ($mercatorItems as $item) {
            if ($perimeterId !== null && ! $this->inPerimeter($item, $perimeterId)) {
                continue;
            }

            $entry = [
                'id' => $item['id'],
                'name' => $item['name'],
                'ext_refs' => $item['ext_refs'] ?? null,
                'perimeter_id' => $item['perimeter_id'] ?? null,
            ];

            // Un seul tag {GLPI} par enregistrement : un enregistrement fusionné par une
            // version précédente ("{GLPI}4|{GLPI}80", cf. issue #17) n'est rattaché qu'au
            // premier id ; buildExtRefs() le ramène à "{GLPI}4" et l'item 80 obtient son
            // propre enregistrement.
            //
            // Repli par nom ($untaggedByName) : enregistrements non tagués et, pour les
            // handlers ReclaimsStaleRecordsByName, tagués d'un id GLPI absent du lot courant
            // (item recréé dans GLPI sous un nouvel id, cf. issue #26). Un enregistrement
            // tagué d'un item GLPI encore présent n'est jamais repris par un homonyme.
            $glpiId = $this->extractGlpiId($entry['ext_refs'], $extRefsTag);
            if ($glpiId !== null) {
                $mercByGlpiId[(string) $glpiId] = $entry;
            }

            if ($disambiguates && ! $this->hasForeignGlpiTag($entry['ext_refs'], $extRefsTag)
                && ($glpiId === null || ($reclaimsStale && ! isset($currentGlpiIds[(string) $glpiId])))) {
                $untaggedByName[strtolower($item['name'])] ??= $entry;
            }

            $mercByName[strtolower($item['name'])] ??= $entry;
        }

        // glpi_id_map : id GLPI → id Mercator des items de CE handler, mis à jour en
        // cours de boucle (étape 6). Sert aux items arborescents (Entity, Group) à
        // résoudre leur parent, créé plus tôt dans le même run (tri par level, étape 3c).
        $context = [
            'buildings_map' => $buildingsMap,
            'sites_map' => $sitesMap,
            'glpi_id_map' => array_map(fn ($entry) => $entry['id'], $mercByGlpiId),
        ];

        // owner_id / responsible_id (Entités Mercator) : index de résolution par tag
        // {GLPI-Entity} / {GLPI-Group}, centralisé ici comme building_id / site_id —
        // les mappers lisent la map sans appel HTTP (cf. Mappers\Concerns\MapsOwnership).
        //
        // Compatibilité : un Mercator antérieur (clés absentes des objets de l'endpoint)
        // garde le payload historique (supported = false, cf. MapsOwnership) — et l'index
        // n'est alors pas construit.
        if ($handler instanceof SupportsOwnership && in_array($endpoint, self::OWNERSHIP_ENDPOINTS, true)) {
            $context['ownership'] = ['supported' => $this->detectOwnershipSupport($endpoint, $mercatorItems)] + $this->ownershipOptions();

            if ($context['ownership']['supported']) {
                $context['entities_map'] = $this->buildEntitiesMap($glpi, $mercator, $perimeterId);
            }
        }

        // Résolution du bay_id (Item_Rack GLPI → Rack Mercator) : opt-in (cf.
        // SupportsBayResolution) car elle implique de charger tous les Item_Rack
        // GLPI et toutes les bays Mercator. Les Rack doivent avoir été
        // synchronisés (cf. ordre dans GlpiSyncCommand, après les buildings) pour
        // que racks_map contienne leur bay_id Mercator.
        if ($handler instanceof SupportsBayResolution) {
            $context['item_rack_map'] = $this->buildItemRackMap($glpi);
            $context['racks_map'] = $this->buildRacksMap($mercator, $perimeterId);
        }

        // Résolution du type de technologie (DatabaseInstance GLPI → databases.type
        // Mercator) : opt-in (cf. SupportsDatabaseInstanceResolution) car elle implique
        // de charger toutes les DatabaseInstance/Database GLPI en plus de la collection
        // Database déjà chargée à l'étape 1.
        if ($handler instanceof SupportsDatabaseInstanceResolution) {
            [
                'types' => $context['database_types'],
                'install_dates' => $context['database_install_dates'],
                'instances' => $context['database_instances'],
            ] = $this->buildDatabaseInstanceMaps($glpi);
        }

        // Homonymes GLPI (handlers DisambiguatesHomonymNames) : id GLPI → libellé de
        // suffixe, calculé une fois pour tout le lot (indépendant de l'ordre de la boucle).
        $homonymLabels = [];

        if ($disambiguates) {
            $homonymGroups = $this->groupHomonyms($glpiItems);

            if ($homonymGroups !== [] && $handler instanceof SupportsDatabaseInstanceResolution) {
                $context['database_hosts'] = $this->resolveDatabaseHostNames(
                    $glpi,
                    array_merge(...array_values($homonymGroups)),
                    $context['database_instances'] ?? []
                );
            }

            $homonymLabels = $this->computeHomonymLabels($handler, $homonymGroups, $context);
        }

        // ── 6. GLPI → Mercator : créer ou mettre à jour ───────────────────────

        // id Mercator → id GLPI du premier item réconcilié dessus pendant ce run. Un second
        // item GLPI réconcilié sur le même enregistrement (homonymes d'un handler sans
        // DisambiguatesHomonymNames, cf. issue #12) y est FUSIONNÉ : le dernier traité
        // l'emporte. Compté pour être signalé en fin d'étape (cf. issue #26).
        $matchedMercIds = [];
        $merged = 0;

        foreach ($glpiItems as $glpiItem) {
            $glpiId = (string) $glpiItem['id'];

            try {
                $payload = $handler->map($glpiItem, $context);

                if ($disambiguates) {
                    $existing = $this->resolveHomonymSafeMatch(
                        $endpoint, $glpiItem, $payload, $homonymLabels, $mercByGlpiId, $untaggedByName, $reservedNames
                    );
                } elseif ($handler instanceof FallsBackToCompletename) {
                    $existing = $this->resolveCompletenameFallbackMatch(
                        $endpoint, $handler, $glpiItem, $payload, $mercByGlpiId, $mercByName, $extRefsTag
                    );
                } else {
                    $existing = $mercByGlpiId[$glpiId] ?? $mercByName[strtolower($glpiItem['name'])] ?? null;
                }

                $action = $existing ? 'UPDATE' : 'CREATE';
                $payload['ext_refs'] = $this->buildExtRefs($existing['ext_refs'] ?? null, $glpiItem['id'], $extRefsTag);

                if ($perimeterId !== null) {
                    $payload['perimeter_id'] = $perimeterId;
                }

                // Pas de troncature : ce log n'est émis qu'en LOG_LEVEL=debug (opt-in) et
                // sert justement à inspecter des champs en fin de payload (cpu, memory, disk…).
                $payloadDebug = json_encode($payload, JSON_UNESCAPED_UNICODE);

                Log::debug("[{$endpoint}] {$action} {$glpiItem['name']} — payload: {$payloadDebug}");

                $mercId = null;

                if ($action === 'UPDATE') {
                    if (isset($matchedMercIds[$existing['id']])) {
                        $merged++;
                        Log::debug("[{$endpoint}] Fusion : {$glpiItem['name']} (GLPI #{$glpiId}) réconcilié sur l'enregistrement Mercator #{$existing['id']} déjà mis à jour par GLPI #{$matchedMercIds[$existing['id']]}");
                    }
                    $matchedMercIds[$existing['id']] ??= $glpiId;
                    $mercId = $existing['id'];

                    if (! $dryRun) {
                        $mercator->update($endpoint, $existing['id'], $payload);
                    }
                    $stats['updated']++;
                    Log::info("[{$endpoint}] Mis à jour : {$glpiItem['name']}");
                } else {
                    if (! $dryRun) {
                        $created = $mercator->create($endpoint, $payload);
                        $mercId = $created['id'] ?? null;
                    } else {
                        // Pas d'ID réel en dry-run : un ID négatif local permet quand même
                        // aux Location enfants de ce même run de résoudre leur parent.
                        $mercId = -(int) $glpiItem['id'];
                    }
                    $stats['created']++;
                    Log::info("[{$endpoint}] Créé : {$glpiItem['name']}");

                    if ($mercId !== null) {
                        $matchedMercIds[$mercId] = $glpiId;
                    }
                }

                // Pour les Location (endpoint "buildings"), met à jour buildings_map en
                // mémoire pour ce run : les Location enfants traitées plus loin dans la
                // même boucle (cf. tri par "level" à l'étape 3c) doivent pouvoir résoudre
                // leur Building parent même s'il vient d'être créé à l'instant.
                if ($endpoint === 'buildings' && $mercId !== null) {
                    $context['buildings_map'][strtolower($glpiItem['name'])] = [
                        'id' => $mercId,
                        'site_id' => $payload['site_id'] ?? null,
                    ];
                }

                // Met à jour mercByGlpiId/mercByName en mémoire pour ce run : deux items
                // GLPI distincts peuvent partager le même nom (ex. un même logiciel
                // enregistré séparément dans deux entités GLPI, cf. issue #12). Sans cette
                // mise à jour, le second item ne "voit" pas l'item Mercator tout juste créé
                // par le premier (les index ont été construits une fois avant la boucle) et
                // tente une seconde création en doublon, rejetée par Mercator ("name" est
                // unique → HTTP 422 "already been taken"). En mettant à jour l'index ici,
                // le second item est réconcilié (UPDATE) sur le même enregistrement Mercator.
                if ($mercId !== null) {
                    $mercEntry = [
                        'id' => $mercId,
                        'name' => $glpiItem['name'],
                        'ext_refs' => $payload['ext_refs'],
                        'perimeter_id' => $perimeterId ?? $existing['perimeter_id'] ?? null,
                    ];
                    $mercByGlpiId[$glpiId] = $mercEntry;
                    $mercByName[strtolower($glpiItem['name'])] = $mercEntry;
                    $context['glpi_id_map'][$glpiId] = $mercId;

                    // Nom effectivement envoyé (nom propre ou chemin complet) : un homonyme
                    // traité plus loin doit voir ce nom comme pris (cf. FallsBackToCompletename).
                    if ($handler instanceof FallsBackToCompletename && isset($payload['name'])) {
                        $mercByName[strtolower($payload['name'])] = ['name' => $payload['name']] + $mercEntry;
                    }

                    if ($disambiguates && isset($payload['name'])) {
                        $reservedNames[strtolower($payload['name'])] = $mercId;
                    }
                }
            } catch (Throwable $e) {
                $stats['errors']++;
                Log::error("[{$endpoint}] Erreur sur {$glpiItem['name']} : ".$e->getMessage());
            }
        }

        if ($merged > 0) {
            Log::warning("[{$endpoint}] {$merged} item(s) GLPI fusionné(s) sur un enregistrement Mercator déjà mis à jour par un autre item GLPI de même nom (LOG_LEVEL=debug pour le détail)");
        }

        // ── 7. Mercator → nettoyage : supprimer ou marquer OLD ────────────────

        // Sans nettoyage (ex. entities) : signaler les enregistrements dont la source GLPI
        // a disparu, sans les toucher (cf. ReportsVanishedSources).
        // Avec un filtre d'entité GLPI (--entity), GLPI ne renvoie que le périmètre : une
        // source absente peut simplement être hors périmètre, rien n'est donc signalé.
        if (! $handler->processOrphans() && $handler instanceof ReportsVanishedSources && $glpi->getEntityId() !== null) {
            Log::debug("[{$endpoint}] Filtre d'entité GLPI actif : sources disparues non signalées (indiscernables des sources hors périmètre)");
        } elseif (! $handler->processOrphans() && $handler instanceof ReportsVanishedSources) {
            foreach ($mercatorItems as $mercItem) {
                if ($perimeterId !== null && ! $this->inPerimeter($mercItem, $perimeterId)) {
                    continue;
                }

                $tagId = $this->extractGlpiId($mercItem['ext_refs'] ?? null, $extRefsTag);

                if ($tagId !== null && ! isset($fetchedGlpiIds[(string) $tagId]) && ! isset($matchedMercIds[$mercItem['id']])) {
                    Log::warning("[{$endpoint}] {$handler->vanishedSourceLabel()} : {$mercItem['name']} ({$extRefsTag}{$tagId}) — conservé dans Mercator");
                }
            }
        }

        if ($handler->processOrphans()) {
            foreach ($mercatorItems as $mercItem) {
                if (isset($matchedMercIds[$mercItem['id']])) {
                    continue;
                }

                // Périmètre cible défini : les items des autres périmètres ne relèvent pas
                // de cette synchronisation (ni suppression, ni [OLD]).
                if ($perimeterId !== null && ! $this->inPerimeter($mercItem, $perimeterId)) {
                    continue;
                }

                $itemExtRefs = $mercItem['ext_refs'] ?? null;
                $glpiTagId = $this->extractGlpiId($itemExtRefs, $extRefsTag);

                // Un item non réconcilié qui porte un tag {GLPI...} d'un AUTRE handler
                // (ex. {GLPI}5 alors que la sync courante utilise {GLPI-Appliance}) n'est
                // pas orphelin : il appartient à un autre sync, sur le même endpoint
                // Mercator (cf. SupportsCustomExtRefsTag, issue #12). Ni suppression, ni [OLD].
                if ($glpiTagId === null && $this->hasForeignGlpiTag($itemExtRefs, $extRefsTag)) {
                    Log::debug("[{$endpoint}] Nettoyage ignoré (tag ext_refs d'un autre handler) : {$mercItem['name']}");

                    continue;
                }

                try {
                    if ($glpiTagId !== null) {
                        if (! $dryRun) {
                            $mercator->delete($endpoint, $mercItem['id']);
                        }
                        $stats['deleted']++;
                        Log::info("[{$endpoint}] Supprimé : {$mercItem['name']}");
                    } else {
                        $oldName = $mercItem['name'];
                        if (! str_starts_with($oldName, '[OLD]')) {
                            if (! $dryRun) {
                                $mercator->update($endpoint, $mercItem['id'], ['name' => '[OLD] '.$oldName]);
                            }
                            $stats['marked_old']++;
                            Log::info("[{$endpoint}] Marqué OLD : {$oldName}");
                        }
                    }
                } catch (Throwable $e) {
                    $stats['errors']++;
                    Log::error("[{$endpoint}] Erreur nettoyage {$mercItem['name']} : ".$e->getMessage());
                }
            }
        }

        Log::debug(sprintf(
            '[%s] Stats : +%d créés, ~%d mis à jour, -%d supprimés, %d OLD, %d erreurs',
            $endpoint,
            $stats['created'],
            $stats['updated'],
            $stats['deleted'],
            $stats['marked_old'],
            $stats['errors'],
        ));

        return $stats;
    }

    /**
     * Synchronise les liens workstation↔application depuis GLPI vers Mercator.
     *
     * Réconciliation Computer↔workstation et logiciel↔application via ext_refs
     * ({GLPI}<id>) en priorité, nom (lowercase, trim) en repli pour les items
     * Mercator pas encore tagués (cf. buildMercatorIndexes()).
     *
     * @return array{updated: int, skipped: int, errors: int}
     */
    public function syncLinks(
        GlpiClientInterface $glpi,
        MercatorClientInterface $mercator,
        bool $dryRun = false,
        ?int $perimeterId = null,
    ): array {
        $stats = ['updated' => 0, 'skipped' => 0, 'errors' => 0];

        // ── 1. Chargement ─────────────────────────────────────────────────────

        $computers = $glpi->getItems('Computer', [
            'range' => '0-999',
            'expand_dropdowns' => 1,
        ]);

        $wsItems = $this->onlyPerimeter($mercator->getAll('workstations'), $perimeterId);
        $appItems = $this->onlyPerimeter($mercator->getAll('applications'), $perimeterId);

        // ── 2. Index Mercator ─────────────────────────────────────────────────
        // Tag {GLPI} : sur l'endpoint "applications", des items peuvent aussi être
        // tagués {GLPI-Appliance}<id> (Appliance routées en mode applications, cf.
        // issue #12) — extractGlpiId() avec le tag {GLPI} ne les matche pas (le
        // littéral "{GLPI}" n'apparaît pas dans "{GLPI-Appliance}..."), ils sont donc
        // naturellement ignorés par cet index.

        $wsIndex = $this->buildMercatorIndexes($wsItems, '{GLPI}');
        $appIndex = $this->buildMercatorIndexes($appItems, '{GLPI}');

        Log::info(sprintf(
            '[links] %d computers GLPI, %d workstations Mercator, %d applications Mercator',
            count($computers),
            count($wsItems),
            count($appItems),
        ));

        // ── 3. Pour chaque computer présent dans Mercator : récupérer ses logiciels ──

        foreach ($computers as $computer) {
            $ws = $this->resolveMercatorMatch(
                $wsIndex,
                (string) $computer['id'],
                strtolower(trim($computer['name'] ?? ''))
            );

            if ($ws === null) {
                continue;
            }

            // expand_dropdowns=0 : softwares_id doit rester l'id GLPI numérique pour
            // le matching ext_refs (cf. buildItemRackMap()/Item_Rack, issue #8) — la
            // valeur par défaut (1) l'expanse en nom et casse la résolution par id.
            $detail = $glpi->getItem('Computer', $computer['id'], [
                'with_softwares' => 1,
                'expand_dropdowns' => 0,
            ]);

            $softwares = $detail['_softwares']
                ?? $detail['softwares']
                ?? $detail['_Computer_SoftwareVersion']
                ?? [];

            $applicationIds = [];

            foreach ($softwares as $software) {
                $softwaresId = $software['softwares_id'] ?? null;

                $app = null;
                if (is_numeric($softwaresId)) {
                    $app = $appIndex['byGlpiId'][(string) (int) $softwaresId] ?? null;

                    if ($app !== null) {
                        Log::debug("[links] Logiciel #{$softwaresId} résolu via ext_refs {GLPI}{$softwaresId}");
                    }
                }

                if ($app === null) {
                    $softwareName = $this->extractSoftwareName($software);

                    if (! $softwareName) {
                        continue;
                    }

                    $app = $appIndex['byName'][$softwareName] ?? null;

                    if ($app !== null) {
                        Log::debug("[links] Logiciel résolu via nom : {$softwareName}");
                    } else {
                        $stats['skipped']++;
                        Log::debug("[links] Logiciel absent de Mercator : {$softwareName}");

                        continue;
                    }
                }

                $applicationIds[] = $app['id'];
            }

            if (empty($applicationIds)) {
                continue;
            }

            $uniqueAppIds = array_values(array_unique($applicationIds));
            $workstationId = $ws['id'];
            $workstationName = $ws['name'];

            try {
                if (! $dryRun) {
                    $payload = [
                        'name' => $workstationName,
                        'applications' => $uniqueAppIds,
                    ];

                    Log::debug(sprintf(
                        '[links] PUT workstations/%d payload: %s',
                        $workstationId,
                        json_encode($payload)
                    ));

                    $mercator->update('workstations', $workstationId, $payload);
                }
                $stats['updated']++;
                Log::info(sprintf('[links] %s → %d application(s) : [%s]',
                    $workstationName,
                    count($uniqueAppIds),
                    implode(', ', $uniqueAppIds)
                ));
            } catch (Throwable $e) {
                $stats['errors']++;
                Log::error("[links] Erreur pour {$workstationName} : ".$e->getMessage());
            }
        }

        return $stats;
    }

    /**
     * Synchronise les liens activité↔application depuis GLPI vers Mercator.
     *
     * Chaque Appliance GLPI est interrogée individuellement via le pivot
     * Appliance_Item (cf. fetchApplianceLinkedItems() — with_items n'existe pas
     * côté API GLPI). Les logiciels liés (Software) sont mis en correspondance avec
     * les Application Mercator. La mise à jour passe par le côté Application
     * (ApplicationController.update → activities()->sync([...])).
     *
     * Réconciliation appliance↔activité et software↔application via ext_refs
     * ({GLPI}<id>) en priorité, nom (lowercase, trim) en repli pour les items
     * Mercator pas encore tagués (cf. buildMercatorIndexes()).
     *
     * @return array{updated: int, skipped: int, errors: int}
     */
    public function syncActivityLinks(
        GlpiClientInterface $glpi,
        MercatorClientInterface $mercator,
        bool $dryRun = false,
        ?int $perimeterId = null,
    ): array {
        $stats = ['updated' => 0, 'skipped' => 0, 'errors' => 0];

        // ── 1. Chargement ─────────────────────────────────────────────────────

        $appliances = $glpi->getItems('Appliance', [
            'range' => '0-999',
            'expand_dropdowns' => 1,
        ]);

        $activityItems = $this->onlyPerimeter($mercator->getAll('activities'), $perimeterId);
        $appItems = $this->onlyPerimeter($mercator->getAll('applications'), $perimeterId);

        // ── 2. Index Mercator ─────────────────────────────────────────────────

        $activityIndex = $this->buildMercatorIndexes($activityItems, '{GLPI}');
        $appIndex = $this->buildMercatorIndexes($appItems, '{GLPI}');

        Log::info(sprintf(
            '[activity_links] %d appliances GLPI, %d activités Mercator, %d applications Mercator',
            count($appliances),
            count($activityItems),
            count($appItems),
        ));

        // ── 3. Construire le map application_mercator_id → [activity_ids] ─────
        // Pour chaque Appliance, on récupère individuellement ses Software liés
        // via le pivot Appliance_Item (cf. fetchApplianceLinkedItems()).

        $appToActivities = []; // application_mercator_id → [activity_id, ...]
        $appNames = []; // application_mercator_id → name (pour le payload)

        foreach ($appliances as $appliance) {
            $activity = $this->resolveMercatorMatch(
                $activityIndex,
                (string) $appliance['id'],
                strtolower(trim($appliance['name'] ?? ''))
            );

            if ($activity === null) {
                $stats['skipped']++;
                Log::debug("[activity_links] Appliance sans activité Mercator : {$appliance['name']}");

                continue;
            }

            $softwarePivotRows = $this->fetchApplianceLinkedItems($glpi, (int) $appliance['id'], 'Software');

            if (empty($softwarePivotRows)) {
                Log::debug("[activity_links] Appliance sans logiciels liés : {$appliance['name']}");

                continue;
            }

            foreach ($softwarePivotRows as $pivotRow) {
                $app = $this->resolveLinkedItemMatch($glpi, $appIndex, 'Software', $pivotRow, '[activity_links]');

                if ($app === null) {
                    Log::debug('[activity_links] Logiciel (items_id='.($pivotRow['items_id'] ?? '?').") lié à l'appliance {$appliance['name']} sans application Mercator correspondante");

                    continue;
                }

                $appToActivities[$app['id']][] = $activity['id'];
                $appNames[$app['id']] = $app['name'];
            }
        }

        // ── 4. Pour chaque Application Mercator concernée : synchroniser ses activités ──

        foreach ($appToActivities as $appId => $activityIds) {
            $appName = $appNames[$appId];
            $uniqueActivityIds = array_values(array_unique($activityIds));

            try {
                if (! $dryRun) {
                    $mercator->update('applications', $appId, [
                        'name' => $appName,
                        'activities' => $uniqueActivityIds,
                    ]);
                }
                $stats['updated']++;
                Log::info(sprintf(
                    '[activity_links] %s → %d activité(s) : [%s]',
                    $appName,
                    count($uniqueActivityIds),
                    implode(', ', $uniqueActivityIds),
                ));
            } catch (Throwable $e) {
                $stats['errors']++;
                Log::error("[activity_links] Erreur pour {$appName} : ".$e->getMessage());
            }
        }

        return $stats;
    }

    /**
     * Synchronise les liens application↔serveur logique et application↔database
     * depuis GLPI vers Mercator, via les Computer (cf. issue #12, suite) et les
     * Database (cf. issue #17) rattachés à chaque Appliance GLPI.
     *
     * Ne s'exécute utilement qu'en mode GLPI_APPLIANCE_MERCATOR_ENDPOINT=applications
     * (sans quoi il n'existe pas d'application Mercator issue d'une Appliance à lier).
     * En mode "activities" (ou configuration invalide), retourne des stats vides sans
     * erreur : le connecteur peut tourner en cron et ne doit pas planter.
     *
     * @return array{updated: int, skipped: int, errors: int}
     */
    public function syncApplianceLinks(
        GlpiClientInterface $glpi,
        MercatorClientInterface $mercator,
        bool $dryRun = false,
        ?int $perimeterId = null,
    ): array {
        $stats = ['updated' => 0, 'skipped' => 0, 'errors' => 0];

        $configuredEndpoint = config('glpi.appliance_mercator_endpoint', 'activities');

        if ($configuredEndpoint !== 'applications') {
            Log::warning('[appliance_links] appliance_links nécessite GLPI_APPLIANCE_MERCATOR_ENDPOINT=applications — synchronisation ignorée');

            return $stats;
        }

        // ── 1. Chargement ─────────────────────────────────────────────────────

        $appliances = $glpi->getItems('Appliance', [
            'range' => '0-999',
            'expand_dropdowns' => 1,
        ]);

        $appItems = $this->onlyPerimeter($mercator->getAll('applications'), $perimeterId);
        $logicalServerItems = $this->onlyPerimeter($mercator->getAll('logical-servers'), $perimeterId);

        // ── 2. Index Mercator ─────────────────────────────────────────────────

        $appIndex = $this->buildMercatorIndexes($appItems, '{GLPI-Appliance}');
        $lsIndex = $this->buildMercatorIndexes($logicalServerItems, '{GLPI}');

        Log::info(sprintf(
            '[appliance_links] %d appliances GLPI, %d applications Mercator, %d serveurs logiques Mercator',
            count($appliances),
            count($appItems),
            count($logicalServerItems),
        ));

        // ── 3. Pour chaque Appliance : lier son application à ses serveurs logiques
        //       et à ses bases de données ──────────────────────────────────────

        $dbResolver = null;

        foreach ($appliances as $appliance) {
            $app = $this->resolveMercatorMatch(
                $appIndex,
                (string) $appliance['id'],
                strtolower(trim($appliance['name'] ?? ''))
            );

            if ($app === null) {
                $stats['skipped']++;
                Log::debug("[appliance_links] Appliance sans application Mercator correspondante : {$appliance['name']}");

                continue;
            }

            // Un seul appel pivot par Appliance, filtré ensuite localement par itemtype.
            $pivotRows = $this->fetchAppliancePivotRows($glpi, (int) $appliance['id']);
            $computerPivotRows = $this->filterPivotRows($pivotRows, 'Computer');
            $databasePivotRows = $this->filterPivotRows($pivotRows, 'Database');

            if (empty($computerPivotRows) && empty($databasePivotRows)) {
                Log::debug("[appliance_links] Appliance sans Computer ni Database lié : {$appliance['name']}");

                continue;
            }

            $logicalServerIds = [];

            foreach ($computerPivotRows as $pivotRow) {
                $ls = $this->resolveLinkedItemMatch($glpi, $lsIndex, 'Computer', $pivotRow, '[appliance_links]');

                if ($ls === null) {
                    Log::debug('[appliance_links] Computer (items_id='.($pivotRow['items_id'] ?? '?').") lié à l'appliance {$appliance['name']} sans serveur logique Mercator correspondant");

                    continue;
                }

                $logicalServerIds[] = $ls['id'];
            }

            // Bases liées directement à l'Appliance (Appliance_Item itemtype=Database,
            // cf. issue #17) : chargement GLPI/Mercator paresseux, au premier pivot
            // Database rencontré — rien n'est chargé si aucune Appliance n'en a.
            $databaseIds = [];

            if ($databasePivotRows !== []) {
                $dbResolver ??= $this->buildApplianceDatabaseResolver($glpi, $mercator, $perimeterId);

                foreach ($databasePivotRows as $pivotRow) {
                    $db = $this->resolveApplianceDatabase($dbResolver, $pivotRow);

                    if ($db === null) {
                        Log::debug('[appliance_links] Database (items_id='.($pivotRow['items_id'] ?? '?').") liée à l'appliance {$appliance['name']} sans database Mercator correspondante");

                        continue;
                    }

                    $databaseIds[] = $db['id'];
                }
            }

            // Chaque relation n'est envoyée que si elle a au moins un lien résolu : l'API
            // Mercator ne synchronise que les relations présentes dans le payload
            // ($request->has()), les autres sont laissées intactes.
            $payload = ['name' => $app['name']];

            if ($logicalServerIds !== []) {
                $payload['logical_servers'] = array_values(array_unique($logicalServerIds));
            }

            if ($databaseIds !== []) {
                $payload['databases'] = array_values(array_unique($databaseIds));
            }

            if (count($payload) === 1) {
                continue;
            }

            try {
                if (! $dryRun) {
                    $mercator->update('applications', $app['id'], $payload);
                }
                $stats['updated']++;
                Log::info(sprintf(
                    '[appliance_links] %s → %d serveur(s) logique(s) : [%s], %d database(s) : [%s]',
                    $app['name'],
                    count($payload['logical_servers'] ?? []),
                    implode(', ', $payload['logical_servers'] ?? []),
                    count($payload['databases'] ?? []),
                    implode(', ', $payload['databases'] ?? []),
                ));
            } catch (Throwable $e) {
                $stats['errors']++;
                Log::error("[appliance_links] Erreur pour {$app['name']} : ".$e->getMessage());
            }
        }

        return $stats;
    }

    /**
     * Synchronise les liens base de données ↔ serveur logique depuis GLPI vers
     * Mercator, via l'hôte (Computer) de la DatabaseInstance parente de chaque
     * Database GLPI (cf. issue #17).
     *
     * Une Database GLPI ne porte ni son hôte ni son type directement : les deux
     * vivent sur la DatabaseInstance pointée par databaseinstances_id. Seuls les
     * hôtes de type Computer sont supportés — App\Models\Database ne possède pas
     * de pivot vers physical-servers côté Mercator.
     *
     * Réconciliation database↔database et Computer↔serveur logique via ext_refs
     * ({GLPI}<id>) en priorité, nom (lowercase, trim) en repli pour les items
     * Mercator pas encore tagués (cf. buildMercatorIndexes()). Pour les databases, ce
     * repli par nom est réservé aux items Mercator SANS tag {GLPI} et aux noms GLPI
     * non homonymes : deux bases GLPI homonymes sont indépendantes et ont chacune leur
     * enregistrement Mercator au nom suffixé (cf. DisambiguatesHomonymNames, issue #17).
     *
     * Remplacement, pas nettoyage global : seules les bases dont l'hôte se résout
     * sont réécrites (pas de passage de nettoyage sur toutes les bases taguées
     * {GLPI}, contrairement à vm_links) — un lien déjà écrit n'est pas retiré si
     * l'hôte cesse de se résoudre à une exécution suivante.
     *
     * @return array{updated: int, skipped: int, errors: int}
     */
    public function syncDatabaseLinks(
        GlpiClientInterface $glpi,
        MercatorClientInterface $mercator,
        bool $dryRun = false,
        ?int $perimeterId = null,
    ): array {
        $stats = ['updated' => 0, 'skipped' => 0, 'errors' => 0];

        // Répartition des "skipped" par cause, journalisée en résumé à la fin (niveau
        // info, donc visible sans LOG_LEVEL=debug) pour diagnostiquer en un coup d'œil
        // où la chaîne Database → DatabaseInstance → Computer → serveur logique casse.
        $skipReasons = [
            'no_mercator_database' => 0,
            'no_instance' => 0,
            'instance_not_computer' => 0,
            'instance_no_host_id' => 0,
            'no_logical_server' => 0,
        ];

        // ── 1. Chargement ─────────────────────────────────────────────────────

        // expand_dropdowns=0 : databaseinstances_id doit rester l'id GLPI numérique
        // pour la jointure ci-dessous (cf. issue #8).
        $databases = $glpi->getItems('Database', ['range' => '0-999', 'expand_dropdowns' => 0]);

        // Même filtre "is_active" que DatabaseSyncHandler::filterItem() (cf. issue #17) :
        // les liens ne doivent porter que sur les bases retenues par --type=databases,
        // sans quoi database_links tente de lier des bases exclues du sync principal
        // (pas de database Mercator correspondante → "ignorée", cf. skipReasons ci-dessus).
        $databases = $this->filterActiveDatabases($databases, '[database_links]');

        Log::debug('[database_links] Database bruts reçus de GLPI : '.json_encode(array_map(
            fn ($d) => ['id' => $d['id'] ?? null, 'name' => $d['name'] ?? null, 'databaseinstances_id' => $d['databaseinstances_id'] ?? null],
            $databases
        ), JSON_UNESCAPED_UNICODE));

        // La collection DatabaseInstance (getItems) ne renvoie que les champs
        // d'affichage par défaut de cet itemtype — itemtype/items_id (la référence
        // polymorphe vers l'hôte) n'en font pas partie et sont alors silencieusement
        // absents, ce qui fait échouer TOUTE résolution d'hôte (cf. WorkstationSyncHandler
        // ::glpiDetailParams() : « la requête de collection n'est pas fiable »). getItem()
        // (item par item) renvoie l'enregistrement brut complet, itemtype/items_id inclus
        // — un seul appel par instance réellement référencée, dédupliqué.
        //
        // Enveloppé en try/catch par instance : une DatabaseInstance introuvable ou en
        // erreur côté GLPI (ex. supprimée entre-temps) ne doit pas faire échouer tout le
        // run — seules les Database qui en dépendent sont ignorées (skip "no_instance").
        $instancesById = [];
        foreach ($databases as $database) {
            $instanceId = (int) ($database['databaseinstances_id'] ?? 0);

            if ($instanceId === 0 || array_key_exists($instanceId, $instancesById)) {
                continue;
            }

            try {
                $instance = $glpi->getItem('DatabaseInstance', $instanceId, ['expand_dropdowns' => 0]);
                $instancesById[$instanceId] = $instance;

                Log::debug(sprintf(
                    '[database_links] DatabaseInstance #%d : itemtype=%s, items_id=%s',
                    $instanceId,
                    var_export($instance['itemtype'] ?? null, true),
                    var_export($instance['items_id'] ?? null, true),
                ));
            } catch (Throwable $e) {
                $instancesById[$instanceId] = null;
                Log::warning("[database_links] DatabaseInstance #{$instanceId} : échec de résolution (getItem) — ".$e->getMessage());
            }
        }

        $dbItems = $this->onlyPerimeter($mercator->getAll('databases'), $perimeterId);
        $logicalServerItems = $this->onlyPerimeter($mercator->getAll('logical-servers'), $perimeterId);

        // ── 2. Index Mercator ─────────────────────────────────────────────────

        $dbIndex = $this->buildMercatorIndexes($dbItems, '{GLPI}');
        $lsIndex = $this->buildMercatorIndexes($logicalServerItems, '{GLPI}');

        Log::info(sprintf(
            '[database_links] %d databases GLPI, %d instances GLPI résolues, %d databases Mercator (%d taguées {GLPI}), %d serveurs logiques Mercator (%d tagués {GLPI})',
            count($databases),
            count(array_filter($instancesById)),
            count($dbItems),
            count($dbIndex['byGlpiId']),
            count($logicalServerItems),
            count($lsIndex['byGlpiId']),
        ));

        // ── 3. Pour chaque Database : résoudre son serveur logique hôte ────────

        // Liens accumulés par id de database Mercator puis envoyés en une seule mise à
        // jour (étape 4) : garde-fou si deux Database GLPI venaient à se résoudre sur le
        // même enregistrement (ex. enregistrement encore fusionné "{GLPI}4|{GLPI}80" par
        // une version précédente, avant le prochain --type=databases) — sans quoi chaque
        // PUT écraserait le lien du précédent.
        $linksByMercDbId = [];

        // Noms GLPI portés par plusieurs bases (cf. issue #17) : pas de repli par nom
        // pour ces bases, le nom brut ne désigne aucune d'elles de façon sûre.
        $homonymNames = array_flip(array_keys($this->groupHomonyms($databases)));

        foreach ($databases as $database) {
            $glpiDbId = (string) $database['id'];
            $nameKey = strtolower(trim($database['name'] ?? ''));
            $db = $dbIndex['byGlpiId'][$glpiDbId] ?? null;

            if ($db === null && ! isset($homonymNames[$nameKey])) {
                $candidate = $dbIndex['byName'][$nameKey] ?? null;

                // Un enregistrement tagué {GLPI}N appartient à la Database GLPI N : il
                // n'est jamais « volé » par une autre base via son nom.
                if ($candidate !== null && $this->extractGlpiId($candidate['ext_refs'], '{GLPI}') === null) {
                    $db = $candidate;
                }
            }

            if ($db === null) {
                $stats['skipped']++;
                $skipReasons['no_mercator_database']++;
                Log::debug("[database_links] Database GLPI #{$glpiDbId} '{$database['name']}' : aucune database Mercator correspondante (ni ext_refs {GLPI}{$glpiDbId}, ni nom non ambigu sur un enregistrement non tagué)");

                continue;
            }

            Log::debug("[database_links] Database GLPI #{$glpiDbId} '{$database['name']}' → Mercator #{$db['id']}");

            $instanceId = (int) ($database['databaseinstances_id'] ?? 0);
            $instance = $instancesById[$instanceId] ?? null;

            if ($instance === null) {
                $stats['skipped']++;
                $skipReasons['no_instance']++;
                Log::debug("[database_links] '{$database['name']}' : databaseinstances_id={$instanceId} — instance introuvable ou non résolue (cf. warning ci-dessus si échec getItem)");

                continue;
            }

            if (($instance['itemtype'] ?? null) !== 'Computer') {
                $stats['skipped']++;
                $skipReasons['instance_not_computer']++;
                Log::debug('[database_links] \''.$database['name']."' : hôte non-Computer (itemtype=".var_export($instance['itemtype'] ?? null, true).'), non supporté (physical-server/autre itemtype)');

                continue;
            }

            $hostId = (int) ($instance['items_id'] ?? 0);

            if ($hostId === 0) {
                $stats['skipped']++;
                $skipReasons['instance_no_host_id']++;
                Log::debug("[database_links] '{$database['name']}' : instance #{$instanceId} sans hôte (items_id vide ou 0)");

                continue;
            }

            $ls = $this->resolveLinkedItemMatch($glpi, $lsIndex, 'Computer', $instance, '[database_links]');

            if ($ls === null) {
                $stats['skipped']++;
                $skipReasons['no_logical_server']++;
                Log::debug("[database_links] Computer #{$hostId} hôte de la base '{$database['name']}' : aucun serveur logique Mercator correspondant (ni ext_refs {GLPI}{$hostId}, ni nom — vérifier que ce Computer a bien été synchronisé via --type=logical_servers)");

                continue;
            }

            $group = $linksByMercDbId[$db['id']] ??= [
                'db' => $db,
                'glpi_names' => [],
                'logical_server_ids' => [],
                'logical_server_names' => [],
            ];

            $linksByMercDbId[$db['id']]['glpi_names'][] = $database['name'];

            if (! in_array($ls['id'], $group['logical_server_ids'], true)) {
                $linksByMercDbId[$db['id']]['logical_server_ids'][] = $ls['id'];
                $linksByMercDbId[$db['id']]['logical_server_names'][] = $ls['name'];
            }
        }

        // ── 4. Une mise à jour par database Mercator (union des serveurs logiques) ──

        foreach ($linksByMercDbId as $mercDbId => $group) {
            try {
                if (! $dryRun) {
                    // $group['db']['name'] (nom déjà stocké côté Mercator, éventuellement
                    // complété par DatabaseMapper::padName() lors du sync principal), pas le
                    // nom GLPI brut : un nom GLPI de moins de 3 caractères (ex. "bj") est
                    // rejeté par la validation Mercator (min:3) si on le renvoie tel quel ici,
                    // cf. issue #17.
                    $payload = [
                        'name' => $group['db']['name'],
                        'logical_servers' => $group['logical_server_ids'],
                    ];

                    Log::debug(sprintf(
                        '[database_links] PUT databases/%d payload: %s',
                        $mercDbId,
                        json_encode($payload)
                    ));

                    $mercator->update('databases', $mercDbId, $payload);
                }
                $stats['updated']++;
                Log::info(sprintf(
                    '[database_links] %s → serveur(s) logique(s) %s',
                    implode(', ', array_unique($group['glpi_names'])),
                    implode(', ', $group['logical_server_names']),
                ));
            } catch (Throwable $e) {
                $stats['errors']++;
                Log::error("[database_links] Erreur pour {$group['db']['name']} : ".$e->getMessage());
            }
        }

        Log::info(sprintf(
            '[database_links] Répartition des %d ignorées : sans database Mercator=%d, sans instance résolue=%d, hôte non-Computer=%d, instance sans hôte=%d, hôte sans serveur logique Mercator=%d',
            $stats['skipped'],
            $skipReasons['no_mercator_database'],
            $skipReasons['no_instance'],
            $skipReasons['instance_not_computer'],
            $skipReasons['instance_no_host_id'],
            $skipReasons['no_logical_server'],
        ));

        return $stats;
    }

    // -------------------------------------------------------------------------
    // Helpers — filtrage statut (Évolution 2)
    // -------------------------------------------------------------------------

    /**
     * Retourne la liste des states_id autorisés pour un itemtype GLPI.
     * Priorité : config spécifique au type → config globale → [] (aucun filtre).
     */
    private function resolveAllowedStates(string $itemType): array
    {
        $typeStates = config("glpi.allowed_states.{$itemType}", []);

        if (! empty($typeStates)) {
            return array_map('strval', $typeStates);
        }

        $defaultStates = config('glpi.allowed_states.default', []);

        return array_map('strval', $defaultStates);
    }

    /**
     * Vérifie si l'item GLPI correspond à un statut autorisé.
     * Gère le cas où states_id est 0 (non renseigné) ou une chaîne expandée.
     */
    private function matchesState(array $item, array $allowedStates): bool
    {
        $stateValue = (string) ($item['states_id'] ?? '');

        // states_id = 0 ou vide = statut non défini dans GLPI
        if ($stateValue === '' || $stateValue === '0') {
            return in_array('0', $allowedStates, true);
        }

        return in_array($stateValue, $allowedStates, true);
    }

    // -------------------------------------------------------------------------
    // Helpers — filtrage explicite par entité (cf. SupportsExplicitEntityFilter)
    // -------------------------------------------------------------------------

    /**
     * Résout le chemin complet (completename, ex. "Entité racine > Filiale") de
     * l'entité configurée, pour comparaison avec le entities_id (expand_dropdowns=1,
     * donc déjà expansé en chemin) des items GLPI. Retourne null si non résolu
     * (ex. entité supprimée) : le filtrage est alors ignoré, pas plus permissif ni
     * restrictif que le comportement actuel.
     */
    private function resolveEntityPath(GlpiClientInterface $glpi, int $entityId): ?string
    {
        $entity = $glpi->getItem('Entity', $entityId);

        $path = $entity['completename'] ?? $entity['name'] ?? null;

        return $path !== null ? (string) $path : null;
    }

    /**
     * Vérifie que le entities_id (chemin complet) d'un item GLPI est l'entité
     * configurée elle-même ou une de ses entités filles (sémantique "is_recursive",
     * cf. GlpiClient::changeActiveEntities).
     */
    private function matchesEntity(mixed $itemEntityPath, string $entityPath): bool
    {
        if ($itemEntityPath === null || $itemEntityPath === '') {
            return false;
        }

        $itemEntityPath = html_entity_decode((string) $itemEntityPath, ENT_QUOTES | ENT_HTML5);

        return $itemEntityPath === $entityPath
            || str_starts_with($itemEntityPath, $entityPath.' > ');
    }

    // -------------------------------------------------------------------------
    // Helpers — liens
    // -------------------------------------------------------------------------

    /**
     * Extrait le nom du logiciel depuis un enregistrement _softwares GLPI.
     */
    private function extractSoftwareName(array $software): string
    {
        $softwaresId = $software['softwares_id'] ?? null;
        if (is_string($softwaresId) && ! is_numeric($softwaresId)) {
            return strtolower(trim($softwaresId));
        }

        if (! empty($software['softname'])) {
            return strtolower(trim($software['softname']));
        }

        if (! empty($software['name'])) {
            return strtolower(trim($software['name']));
        }

        return '';
    }

    /**
     * Indexe une collection d'items Mercator par ext_refs (tag donné, extraction de
     * l'id GLPI) et par nom (lowercase, trim) en repli. Reprend la logique de
     * réconciliation de l'étape 5 de sync() ; utilisée par syncActivityLinks() et
     * syncApplianceLinks() (non utilisée par sync() lui-même, qui gère sa propre
     * mise à jour d'index en cours de boucle — cf. commentaire de l'étape 6).
     *
     * @return array{byGlpiId: array<string, array{id: mixed, name: string, ext_refs: ?string}>, byName: array<string, array{id: mixed, name: string, ext_refs: ?string}>}
     */
    private function buildMercatorIndexes(array $items, string $extRefsTag = '{GLPI}'): array
    {
        $byGlpiId = [];
        $byName = [];

        foreach ($items as $item) {
            $entry = [
                'id' => $item['id'],
                'name' => $item['name'],
                'ext_refs' => $item['ext_refs'] ?? null,
            ];

            $glpiId = $this->extractGlpiId($entry['ext_refs'], $extRefsTag);
            if ($glpiId !== null) {
                $byGlpiId[(string) $glpiId] = $entry;
            }

            $byName[strtolower(trim($item['name'] ?? ''))] ??= $entry;
        }

        return ['byGlpiId' => $byGlpiId, 'byName' => $byName];
    }

    /**
     * Cherche une correspondance dans un index construit par buildMercatorIndexes() :
     * id GLPI en priorité, nom (lowercase, trim) en repli.
     */
    private function resolveMercatorMatch(array $index, string $glpiIdKey, string $nameKey): ?array
    {
        return $index['byGlpiId'][$glpiIdKey] ?? $index['byName'][$nameKey] ?? null;
    }

    /**
     * Récupère les items GLPI (Computer, Software…) liés à une Appliance pour un
     * itemtype donné, via le pivot Appliance_Item.
     *
     * ⚠️ GLPI n'implémente PAS de paramètre "with_items" sur Appliance : quelle que
     * soit la valeur envoyée, la réponse ne contient jamais de clé `_items` (vérifié
     * contre une instance GLPI 11.0.8 réelle — seuls with_softwares, with_devices,
     * with_disks, with_networkports, with_infocoms, with_contracts… sont reconnus,
     * cf. Glpi\Api\API::getItem()). Les éléments liés à une Appliance ne sont donc
     * accessibles que via ce sous-endpoint `/Appliance/{id}/Appliance_Item`, qui
     * renvoie des lignes pivot (id du pivot, appliances_id, items_id, itemtype) —
     * jamais le nom de l'item lié.
     *
     * expand_dropdowns=0 est requis pour que items_id/appliances_id restent des ids
     * numériques (cf. buildItemRackMap()/Item_Rack, issue #8) : avec la valeur par
     * défaut (1), GLPI remplace items_id par le NOM de l'item lié, ce qui casse tout
     * matching par id (et, plus grave, fait passer silencieusement à côté du lien
     * réel — cf. issue #12, rapport "Appliance sans Computer lié" alors que le lien
     * existe bien côté GLPI).
     *
     * Réutilisable pour d'autres itemtypes (Computer, Software, Database…) : il
     * suffit de changer $itemType.
     *
     * @return array<int, array{id: int, appliances_id: int, items_id: int, itemtype: string}>
     */
    private function fetchApplianceLinkedItems(GlpiClientInterface $glpi, int $applianceId, string $itemType): array
    {
        return $this->filterPivotRows($this->fetchAppliancePivotRows($glpi, $applianceId), $itemType);
    }

    /**
     * Toutes les lignes pivot Appliance_Item d'une Appliance, tous itemtypes
     * confondus (cf. fetchApplianceLinkedItems() pour le format et expand_dropdowns=0).
     *
     * @return array<int, array{id: int, appliances_id: int, items_id: int, itemtype: string}>
     */
    private function fetchAppliancePivotRows(GlpiClientInterface $glpi, int $applianceId): array
    {
        $pivotRows = $glpi->getSubItems('Appliance', $applianceId, 'Appliance_Item', [
            'range' => '0-999',
            'expand_dropdowns' => 0,
        ]);

        Log::debug("[Appliance/{$applianceId}] Appliance_Item : ".count($pivotRows).' ligne(s) pivot reçue(s) au total');

        return $pivotRows;
    }

    private function filterPivotRows(array $pivotRows, string $itemType): array
    {
        return array_values(array_filter(
            $pivotRows,
            fn ($row) => ($row['itemtype'] ?? null) === $itemType
        ));
    }

    /**
     * Données nécessaires pour résoudre une Database GLPI liée à une Appliance vers
     * sa database Mercator (cf. resolveApplianceDatabase()).
     *
     * @return array{index: array, glpiById: array<string, array>, homonyms: array<string, int>}
     */
    private function buildApplianceDatabaseResolver(
        GlpiClientInterface $glpi,
        MercatorClientInterface $mercator,
        ?int $perimeterId,
    ): array {
        $databases = $this->filterActiveDatabases(
            $glpi->getItems('Database', ['range' => '0-999', 'expand_dropdowns' => 0]),
            '[appliance_links]'
        );

        $glpiById = [];
        foreach ($databases as $database) {
            $glpiById[(string) $database['id']] = $database;
        }

        $dbItems = $this->onlyPerimeter($mercator->getAll('databases'), $perimeterId);

        Log::info(sprintf(
            '[appliance_links] %d databases GLPI retenues, %d databases Mercator',
            count($glpiById),
            count($dbItems),
        ));

        return [
            'index' => $this->buildMercatorIndexes($dbItems, '{GLPI}'),
            'glpiById' => $glpiById,
            'homonyms' => array_flip(array_keys($this->groupHomonyms($databases))),
        ];
    }

    /**
     * Database Mercator correspondant à une ligne pivot Appliance_Item itemtype=Database.
     *
     * Mêmes règles que syncDatabaseLinks() : la base doit faire partie des bases
     * retenues par --type=databases (filtre is_active), ext_refs {GLPI}<id> en
     * priorité, repli par nom réservé aux noms GLPI non homonymes et aux
     * enregistrements Mercator non tagués — deux bases homonymes sont indépendantes
     * et portent un nom suffixé côté Mercator (cf. DisambiguatesHomonymNames, issue #17).
     */
    private function resolveApplianceDatabase(array $resolver, array $pivotRow): ?array
    {
        $itemsId = $pivotRow['items_id'] ?? null;

        if (! is_numeric($itemsId)) {
            return null;
        }

        $glpiId = (string) (int) $itemsId;
        $database = $resolver['glpiById'][$glpiId] ?? null;

        if ($database === null) {
            Log::debug("[appliance_links] Database #{$glpiId} absente des bases GLPI retenues (inactive, hors entité ou supprimée)");

            return null;
        }

        $match = $resolver['index']['byGlpiId'][$glpiId] ?? null;

        if ($match !== null) {
            return $match;
        }

        $nameKey = strtolower(trim((string) ($database['name'] ?? '')));

        if ($nameKey === '' || isset($resolver['homonyms'][$nameKey])) {
            return null;
        }

        $candidate = $resolver['index']['byName'][$nameKey] ?? null;

        if ($candidate !== null && $this->extractGlpiId($candidate['ext_refs'], '{GLPI}') === null) {
            return $candidate;
        }

        return null;
    }

    /**
     * Filtre "is_active" de DatabaseSyncHandler::filterItem() (GLPI_SYNC_ONLY_ACTIVE_DATABASES,
     * cf. issue #17), partagé par les synchronisations de liens portant sur des Database.
     */
    private function filterActiveDatabases(array $databases, string $logPrefix): array
    {
        if (! config('glpi.sync.only_active_databases', false)) {
            return $databases;
        }

        $before = count($databases);
        $databases = array_values(array_filter($databases, function ($item) use ($logPrefix) {
            if (! array_key_exists('is_active', $item)) {
                Log::warning("{$logPrefix} GLPI_SYNC_ONLY_ACTIVE_DATABASES=true mais champ is_active absent — base \"".($item['name'] ?? '?').'" conservée');

                return true;
            }

            return (int) $item['is_active'] === 1;
        }));
        Log::debug("{$logPrefix} Filtre is_active : ".($before - count($databases)).' base(s) exclue(s), '.count($databases).' conservée(s)');

        return $databases;
    }

    /**
     * Résout la correspondance Mercator d'un item lié via pivot Appliance_Item : id
     * GLPI numérique (items_id) en priorité, nom en repli. Le pivot ne portant jamais
     * le nom de l'item lié (cf. fetchApplianceLinkedItems()), le nom n'est récupéré
     * par un appel GLPI complémentaire ($glpi->getItem()) que si la résolution par id
     * a échoué — pour ne payer ce coût que sur un parc pas encore tagué ext_refs.
     */
    private function resolveLinkedItemMatch(
        GlpiClientInterface $glpi,
        array $index,
        string $itemType,
        array $pivotRow,
        string $logPrefix,
    ): ?array {
        $itemsId = $pivotRow['items_id'] ?? null;

        if (! is_numeric($itemsId)) {
            Log::debug("{$logPrefix} Ligne pivot {$itemType} sans items_id numérique exploitable");

            return null;
        }

        $itemsId = (int) $itemsId;

        $match = $index['byGlpiId'][(string) $itemsId] ?? null;

        if ($match !== null) {
            Log::debug("{$logPrefix} {$itemType} #{$itemsId} résolu via ext_refs {GLPI}{$itemsId}");

            return $match;
        }

        $detail = $glpi->getItem($itemType, $itemsId);
        $name = isset($detail['name']) ? strtolower(trim((string) $detail['name'])) : null;

        if ($name === null || $name === '') {
            Log::debug("{$logPrefix} {$itemType} #{$itemsId} : pas de correspondance ext_refs et nom introuvable (repli par nom impossible)");

            return null;
        }

        $match = $index['byName'][$name] ?? null;

        if ($match !== null) {
            Log::debug("{$logPrefix} {$itemType} #{$itemsId} résolu via nom : {$name}");
        } else {
            Log::debug("{$logPrefix} {$itemType} #{$itemsId} (nom : {$name}) : aucune correspondance ext_refs ni nom côté Mercator");
        }

        return $match;
    }

    // -------------------------------------------------------------------------
    // Helpers — buildings
    // -------------------------------------------------------------------------

    /**
     * Index nom (lowercase) → building ; sur homonymie, le dernier lu l'emporte. Avec un
     * périmètre cible, seuls les buildings de ce périmètre sont candidats.
     */
    private function buildBuildingsMap(MercatorClientInterface $mercator, ?int $perimeterId = null): array
    {
        $map = [];

        foreach ($this->onlyPerimeter($mercator->getBuildings(), $perimeterId) as $building) {
            $map[strtolower($building['name'])] = [
                'id' => $building['id'],
                'site_id' => $building['site_id'] ?? null,
            ];
        }

        return $map;
    }

    private function buildSitesMap(MercatorClientInterface $mercator, ?int $perimeterId = null): array
    {
        $map = [];

        foreach ($this->onlyPerimeter($mercator->getSites(), $perimeterId) as $site) {
            $map[strtolower($site['name'])] = $site['id'];
        }

        return $map;
    }

    // -------------------------------------------------------------------------
    // Helpers — owner_id / responsible_id (Entités Mercator)
    // -------------------------------------------------------------------------

    /**
     * Index de résolution owner_id / responsible_id (cf. Mappers\Concerns\MapsOwnership) :
     * - tags         : '{GLPI-Entity}<id>' / '{GLPI-Group}<id>' → id Mercator, lus sur les
     *                  Entités Mercator du périmètre (créées par les types entities / groups
     *                  de ce run ou d'un run précédent) ;
     * - entity_paths : chemin complet GLPI (minuscules) → id GLPI de l'entité ;
     * - group_names  : chemin complet et nom GLPI (minuscules) → id GLPI du groupe (null si
     *                  le nom désigne plusieurs groupes).
     * Pas de repli par nom côté Mercator : une Entité non taguée n'est jamais reprise.
     */
    private function buildEntitiesMap(GlpiClientInterface $glpi, MercatorClientInterface $mercator, ?int $perimeterId): array
    {
        $tags = [];

        try {
            foreach ($this->onlyPerimeter($mercator->getAll('entities'), $perimeterId) as $entity) {
                foreach (['{GLPI-Entity}', '{GLPI-Group}'] as $tag) {
                    $glpiId = $this->extractGlpiId($entity['ext_refs'] ?? null, $tag);

                    if ($glpiId !== null) {
                        $tags[$tag.$glpiId] ??= $entity['id'];
                    }
                }
            }
        } catch (Throwable $e) {
            Log::warning('[owner] Entités Mercator illisibles — owner_id / responsible_id non résolus : '.$e->getMessage());
        }

        return ['tags' => $tags] + $this->glpiOwnershipIndex($glpi);
    }

    /**
     * @return array{entity_paths: array<string, int>, group_names: array<string, ?int>}
     */
    private function glpiOwnershipIndex(GlpiClientInterface $glpi): array
    {
        $key = spl_object_id($glpi);

        if (isset($this->glpiOwnershipIndex[$key])) {
            return $this->glpiOwnershipIndex[$key];
        }

        $normalize = fn (string $v) => mb_strtolower(trim(html_entity_decode($v, ENT_QUOTES | ENT_HTML5)));
        $params = ['range' => '0-999', 'expand_dropdowns' => 0];

        // Avec un filtre d'entité (--entity), GLPI ne renverrait que les entités et groupes
        // du périmètre : un objet de la sous-entité dont le groupe technique est défini plus
        // haut (groupe récursif de l'entité parente) ne serait pas résolu. L'index est donc
        // chargé sans restriction ; seules les Entités Mercator déjà taguées sont utilisées.
        $fetch = fn (string $type) => $glpi->getEntityId() === null
            ? $glpi->getItems($type, $params)
            : $glpi->withoutEntityRestriction(fn () => $glpi->getItems($type, $params));

        $entityPaths = [];
        try {
            foreach ($fetch('Entity') as $entity) {
                $path = $entity['completename'] ?? $entity['name'] ?? null;
                if (is_string($path) && $path !== '') {
                    $entityPaths[$normalize($path)] = (int) $entity['id'];
                }
            }
        } catch (Throwable $e) {
            Log::warning('[owner] Entités GLPI illisibles (droit de lecture Entity ?) — owner_id non résolus : '.$e->getMessage());
        }

        $groupNames = [];
        try {
            foreach ($fetch('Group') as $group) {
                $id = (int) $group['id'];

                if (is_string($group['completename'] ?? null) && $group['completename'] !== '') {
                    $groupNames[$normalize($group['completename'])] = $id;
                }

                // L'API v2 n'expose que le nom propre du groupe technique : indexé aussi,
                // mais un nom porté par deux groupes (branches différentes) est ambigu.
                if (is_string($group['name'] ?? null) && $group['name'] !== '') {
                    $name = $normalize($group['name']);
                    $groupNames[$name] = array_key_exists($name, $groupNames) && $groupNames[$name] !== $id
                        ? null
                        : $id;
                }
            }
        } catch (Throwable $e) {
            Log::warning('[responsible] Groupes GLPI illisibles (droit de lecture Group ?) — responsible_id non résolus : '.$e->getMessage());
        }

        return $this->glpiOwnershipIndex[$key] = ['entity_paths' => $entityPaths, 'group_names' => $groupNames];
    }

    /**
     * Mercator gère-t-il owner_id / responsible_id sur cet endpoint ? Détecté sur les
     * objets déjà chargés (étape 4, aucune requête supplémentaire) : l'API Mercator
     * renvoie toutes les colonnes de chaque objet. Endpoint vide : résultat d'un autre
     * endpoint de ce run, à défaut nouvelle version supposée (l'API n'expose pas la
     * version de Mercator, et /api/entities existe dans les deux versions).
     */
    private function detectOwnershipSupport(string $endpoint, array $mercatorItems): bool
    {
        $sample = $mercatorItems[array_key_first($mercatorItems) ?? 0] ?? null;

        if (is_array($sample)) {
            $supported = array_key_exists('owner_id', $sample) || array_key_exists('responsible_id', $sample);
            $this->ownershipSupported = $supported;
        } elseif ($this->ownershipSupported !== null) {
            $supported = $this->ownershipSupported;
            Log::debug("[{$endpoint}] Aucun objet Mercator : support de owner_id / responsible_id repris d'un autre endpoint (".($supported ? 'oui' : 'non').')');
        } else {
            Log::info("[{$endpoint}] Aucun objet Mercator pour détecter owner_id / responsible_id — version récente de Mercator supposée");

            return true;
        }

        if (! $supported && ! isset($this->ownershipUnsupportedWarned[$endpoint])) {
            $this->ownershipUnsupportedWarned[$endpoint] = true;
            Log::warning("[{$endpoint}] Mercator ne gère pas owner_id / responsible_id : mettez Mercator à jour (responsable synchronisé en texte, comme avant)");
        }

        return $supported;
    }

    /**
     * Sources actives de owner_id / responsible_id (GLPI_OWNER_SOURCE /
     * GLPI_RESPONSIBLE_SOURCE). Une valeur invalide retombe sur le défaut, avec un warning.
     *
     * @return array{owner: bool, responsible: bool}
     */
    private function ownershipOptions(): array
    {
        $source = function (string $key, string $default) {
            $value = strtolower(trim((string) config("glpi.ownership.{$key}", $default)));

            if (! in_array($value, [$default, 'none'], true)) {
                Log::warning("[owner] glpi.ownership.{$key} invalide (« {$value} ») — repli sur « {$default} » (valeurs acceptées : {$default}, none)");

                return $default;
            }

            return $value;
        };

        return [
            'owner' => $source('owner_source', 'entity') === 'entity',
            'responsible' => $source('responsible_source', 'group') === 'group',
        ];
    }

    // -------------------------------------------------------------------------
    // Helpers — bays (Rack GLPI → bays Mercator)
    // -------------------------------------------------------------------------

    /**
     * Indexe les Item_Rack GLPI (relation item↔rack, table glpi_items_racks) :
     * "{itemtype}_{items_id}" → racks_id. GLPI ne place pas cette relation sur
     * l'item lui-même, il faut donc l'itemtype Item_Rack pour la résoudre.
     */
    private function buildItemRackMap(GlpiClientInterface $glpi): array
    {
        $map = [];

        // expand_dropdowns=0 est indispensable ici : avec la valeur par défaut (1),
        // l'API GLPI renvoie items_id et racks_id sous forme de NOM au lieu d'ID,
        // ce qui brise les clés "{itemtype}_{id}" attendues par resolveBayId().
        foreach ($glpi->getItems('Item_Rack', ['range' => '0-999', 'expand_dropdowns' => 0]) as $itemRack) {
            $itemType = $itemRack['itemtype'] ?? null;
            $rawItemsId = $itemRack['items_id'] ?? null;
            $rawRacksId = $itemRack['racks_id'] ?? null;

            if ($itemType === null || $rawItemsId === null || $rawRacksId === null) {
                continue;
            }

            $map[$itemType.'_'.(int) $rawItemsId] = (int) $rawRacksId;
        }

        return $map;
    }

    /**
     * Indexe les bays Mercator déjà synchronisées par leur Rack GLPI d'origine
     * (tag {GLPI}id de ext_refs) : racks_id GLPI (chaîne) → bay_id Mercator.
     */
    private function buildRacksMap(MercatorClientInterface $mercator, ?int $perimeterId = null): array
    {
        $map = [];

        foreach ($mercator->getAll('bays') as $bay) {
            // Périmètre cible : seules les bays de ce périmètre (cf. sync(), étape 5).
            if ($perimeterId !== null && ! $this->inPerimeter($bay, $perimeterId)) {
                continue;
            }

            $glpiId = $this->extractGlpiId($bay['ext_refs'] ?? null);

            if ($glpiId !== null) {
                $map[(string) $glpiId] = $bay['id'];
            }
        }

        return $map;
    }

    // -------------------------------------------------------------------------
    // Helpers — types de technologie (DatabaseInstance GLPI → databases.type Mercator)
    // -------------------------------------------------------------------------

    /**
     * Indexe le type de technologie (ex. MariaDB, PostgreSQL) de chaque Database GLPI,
     * résolu via sa DatabaseInstance parente (databaseinstances_id → databaseinstancetypes_id).
     * Une Database GLPI ne porte ni son type ni son hôte directement : les deux vivent
     * sur la DatabaseInstance pointée par databaseinstances_id.
     *
     * Indexe aussi la date de mise en service (Infocom use_date, issue #19). Une Database
     * GLPI a son propre onglet Gestion (Infocom), distinct de celui de sa DatabaseInstance :
     * la date de la base elle-même est prioritaire, celle de l'instance parente ne sert
     * que de repli quand la base n'en a pas. L'Infocom n'est fiable qu'item par item
     * (with_infocoms, cf. SupportsGlpiItemDetail) : un getItem() par base, plus un par
     * instance réellement référencée (dédupliqué). Un item en erreur (supprimé, droits…)
     * est ignoré sans faire échouer le run.
     *
     * Indexe enfin, pour chaque Database, le nom de sa DatabaseInstance et la référence
     * de son hôte (itemtype/items_id, absents de la collection mais présents dans le
     * getItem() ci-dessus) : de quoi distinguer deux bases homonymes (issue #17, cf.
     * resolveDatabaseHostNames() / DatabaseSyncHandler::homonymLabels()).
     *
     * @return array{
     *     types: array<int, string>,
     *     install_dates: array<int, string>,
     *     instances: array<int, array{name: ?string, itemtype: ?string, items_id: int}>,
     * } id GLPI de la Database → nom du type / date « Y-m-d » / instance parente
     */
    private function buildDatabaseInstanceMaps(GlpiClientInterface $glpi): array
    {
        // expand_dropdowns=1 : databaseinstancetypes_id doit être le NOM du type
        // (MariaDB, PostgreSQL…), l'id lui-même de la DatabaseInstance reste numérique.
        $instances = $glpi->getItems('DatabaseInstance', ['range' => '0-999', 'expand_dropdowns' => 1]);

        $typeByInstanceId = [];
        $nameByInstanceId = [];
        foreach ($instances as $instance) {
            $typeByInstanceId[(int) $instance['id']] = trim((string) ($instance['databaseinstancetypes_id'] ?? ''));
            $nameByInstanceId[(int) $instance['id']] = trim((string) ($instance['name'] ?? ''));
        }

        // expand_dropdowns=0 : databaseinstances_id doit rester l'id GLPI numérique pour
        // la jointure ci-dessous (cf. issue #8) — la valeur par défaut (1) l'expanse en
        // nom et casse la résolution par id.
        $databases = $glpi->getItems('Database', ['range' => '0-999', 'expand_dropdowns' => 0]);

        $typeByDbId = [];
        foreach ($databases as $database) {
            $type = $typeByInstanceId[(int) ($database['databaseinstances_id'] ?? 0)] ?? null;

            if ($type !== null && $type !== '') {
                $typeByDbId[(int) $database['id']] = $type;
            }
        }

        Log::info('[databases] '.count($typeByDbId).' type(s) de technologie résolus via DatabaseInstance');

        $installDateByInstanceId = [];
        $installDateByDbId = [];
        $instanceInfoById = [];
        $instanceByDbId = [];
        $ownDates = 0;
        foreach ($databases as $database) {
            $dbId = (int) $database['id'];
            $instanceId = (int) ($database['databaseinstances_id'] ?? 0);

            // Infocom propre à la base : prioritaire sur celui de l'instance.
            try {
                $detail = $glpi->getItem('Database', $dbId, ['expand_dropdowns' => 0, 'with_infocoms' => 1]);
                $ownDate = $this->infocomUseDate($detail);
            } catch (Throwable $e) {
                $ownDate = null;
                Log::warning("[databases] Database #{$dbId} : Infocom non récupéré — ".$e->getMessage());
            }

            if ($ownDate !== null) {
                $installDateByDbId[$dbId] = $ownDate;
                $ownDates++;
            }

            if ($instanceId === 0) {
                continue;
            }

            if (! array_key_exists($instanceId, $installDateByInstanceId)) {
                try {
                    $instance = $glpi->getItem('DatabaseInstance', $instanceId, ['expand_dropdowns' => 0, 'with_infocoms' => 1]);
                    $instanceInfoById[$instanceId] = [
                        'name' => trim((string) ($instance['name'] ?? '')) ?: null,
                        'itemtype' => is_string($instance['itemtype'] ?? null) ? $instance['itemtype'] : null,
                        'items_id' => (int) ($instance['items_id'] ?? 0),
                    ];
                    $installDateByInstanceId[$instanceId] = $this->infocomUseDate($instance);
                } catch (Throwable $e) {
                    $installDateByInstanceId[$instanceId] = null;
                    Log::warning("[databases] DatabaseInstance #{$instanceId} : Infocom non récupéré — ".$e->getMessage());
                }
            }

            // Repli : date de mise en service de l'instance parente.
            if (! isset($installDateByDbId[$dbId]) && $installDateByInstanceId[$instanceId] !== null) {
                $installDateByDbId[$dbId] = $installDateByInstanceId[$instanceId];
            }

            $info = $instanceInfoById[$instanceId] ?? ['name' => null, 'itemtype' => null, 'items_id' => 0];
            $info['name'] ??= ($nameByInstanceId[$instanceId] ?? '') ?: null;
            $instanceByDbId[$dbId] = $info;
        }

        Log::info('[databases] '.count($installDateByDbId).' date(s) de mise en service résolues ('
            .$ownDates.' depuis la base, '.(count($installDateByDbId) - $ownDates).' depuis la DatabaseInstance)');

        return ['types' => $typeByDbId, 'install_dates' => $installDateByDbId, 'instances' => $instanceByDbId];
    }

    /**
     * Date de mise en service (Infocom use_date) d'un item récupéré avec with_infocoms=1,
     * normalisée en « Y-m-d ». Absente, vide ou « 0000-00-00 » : null.
     */
    private function infocomUseDate(array $item): ?string
    {
        $useDate = $item['_infocoms']['use_date'] ?? null;

        return is_string($useDate) && $useDate !== '' && ! str_starts_with($useDate, '0000-00-00')
            ? substr($useDate, 0, 10)
            : null;
    }

    // -------------------------------------------------------------------------
    // Helpers — homonymes (DisambiguatesHomonymNames, cf. issue #17)
    // -------------------------------------------------------------------------

    /**
     * Regroupe les items GLPI portant le même nom (insensible à la casse et aux
     * espaces de bord). Seuls les groupes d'au moins deux items sont renvoyés.
     *
     * @return array<string, array<int, array>> nom normalisé → items homonymes
     */
    private function groupHomonyms(array $glpiItems): array
    {
        $groups = [];
        foreach ($glpiItems as $item) {
            $groups[strtolower(trim((string) ($item['name'] ?? '')))][] = $item;
        }

        return array_filter($groups, fn ($group, $name) => $name !== '' && count($group) > 1, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Nom de l'hôte (Computer…) de la DatabaseInstance de chaque Database fournie.
     * Appelé pour les seules bases homonymes : un getItem() par hôte distinct, mis en
     * cache ; un hôte introuvable est ignoré (le libellé se rabat sur l'instance).
     *
     * @param  array<int, array{name: ?string, itemtype: ?string, items_id: int}>  $instancesByDbId
     * @return array<int, string> id GLPI de la Database → nom de l'hôte
     */
    private function resolveDatabaseHostNames(GlpiClientInterface $glpi, array $databases, array $instancesByDbId): array
    {
        $hostNames = [];
        $cache = [];

        foreach ($databases as $database) {
            $dbId = (int) $database['id'];
            $itemtype = $instancesByDbId[$dbId]['itemtype'] ?? null;
            $itemsId = (int) ($instancesByDbId[$dbId]['items_id'] ?? 0);

            if ($itemtype === null || $itemtype === '' || $itemsId === 0) {
                continue;
            }

            $key = "{$itemtype}#{$itemsId}";

            if (! array_key_exists($key, $cache)) {
                try {
                    $cache[$key] = trim((string) ($glpi->getItem($itemtype, $itemsId)['name'] ?? '')) ?: null;
                } catch (Throwable $e) {
                    $cache[$key] = null;
                    Log::warning("[databases] Hôte {$key} : nom non récupéré — ".$e->getMessage());
                }
            }

            if ($cache[$key] !== null) {
                $hostNames[$dbId] = $cache[$key];
            }
        }

        return $hostNames;
    }

    /**
     * Choisit, pour chaque groupe d'homonymes, le libellé de suffixe de chaque item :
     * le premier niveau de DisambiguatesHomonymNames::homonymLabels() qui donne des
     * libellés deux à deux distincts dans le groupe (un item sans libellé à ce niveau
     * prend "#<id GLPI>"), sinon "#<id GLPI>" pour tous. Indépendant de l'ordre des items.
     *
     * @param  array<string, array<int, array>>  $homonymGroups
     * @return array<string, string> id GLPI → libellé (sans parenthèses)
     */
    private function computeHomonymLabels(DisambiguatesHomonymNames $handler, array $homonymGroups, array $context): array
    {
        $labels = [];

        foreach ($homonymGroups as $group) {
            $candidates = [];
            foreach ($group as $item) {
                $candidates[(string) $item['id']] = array_values(array_map(
                    fn ($label) => trim((string) $label),
                    $handler->homonymLabels($item, $context)
                ));
            }

            $levels = max(array_map('count', $candidates));
            $chosen = null;

            for ($level = 0; $level < $levels && $chosen === null; $level++) {
                $attempt = [];
                foreach ($candidates as $id => $list) {
                    $label = $list[$level] ?? '';
                    $attempt[$id] = $label !== '' ? $label : '#'.$id;
                }

                if (count(array_unique(array_map('strtolower', $attempt))) === count($attempt)) {
                    $chosen = $attempt;
                }
            }

            foreach ($candidates as $id => $_) {
                $labels[$id] = $chosen[$id] ?? '#'.$id;
            }
        }

        return $labels;
    }

    /**
     * Réconciliation et nommage d'un item d'un handler DisambiguatesHomonymNames :
     *  1. suffixe le nom du payload si l'item a des homonymes GLPI (ex. "prod (srv-a)") ;
     *  2. cherche l'enregistrement Mercator par ext_refs, puis par nom (final) parmi les
     *     seuls enregistrements non tagués ;
     *  3. si le nom voulu est déjà pris par un AUTRE enregistrement Mercator, ajoute
     *     l'id GLPI ("prod (#80)") pour éviter un 422 "already been taken".
     * Le nom finalement retenu est réservé pour la suite du run.
     *
     * @return array|null enregistrement Mercator existant, null s'il faut le créer
     */
    private function resolveHomonymSafeMatch(
        string $endpoint,
        array $glpiItem,
        array &$payload,
        array $homonymLabels,
        array $mercByGlpiId,
        array &$untaggedByName,
        array &$reservedNames,
    ): ?array {
        $glpiId = (string) $glpiItem['id'];

        if (isset($payload['name'], $homonymLabels[$glpiId])) {
            $payload['name'] = $this->withNameSuffix($payload['name'], $homonymLabels[$glpiId]);
            Log::info("[{$endpoint}] Homonyme GLPI : {$glpiItem['name']} (GLPI #{$glpiId}) → \"{$payload['name']}\"");
        }

        $existing = $mercByGlpiId[$glpiId] ?? null;

        if ($existing === null && isset($payload['name'])) {
            $existing = $untaggedByName[strtolower($payload['name'])] ?? null;

            if ($existing !== null) {
                unset($untaggedByName[strtolower($payload['name'])]);
            }
        }

        if (isset($payload['name'])) {
            $owner = $reservedNames[strtolower($payload['name'])] ?? null;

            if ($owner !== null && $owner !== ($existing['id'] ?? null)) {
                $base = $payload['name'];
                $payload['name'] = $this->withNameSuffix($payload['name'], '#'.$glpiId);
                Log::warning("[{$endpoint}] Nom \"{$base}\" déjà pris dans Mercator (#{$owner}) → GLPI #{$glpiId} renommé \"{$payload['name']}\"");
            }

            if ($existing !== null) {
                $currentName = strtolower($existing['name']);
                if (($reservedNames[$currentName] ?? null) === $existing['id']) {
                    unset($reservedNames[$currentName]);
                }
            }

            $reservedNames[strtolower($payload['name'])] = $existing['id'] ?? 'pending:'.$glpiId;
        }

        return $existing;
    }

    /**
     * Réconciliation des handlers FallsBackToCompletename (Entity, Group → entities).
     *
     * Par tag d'abord, par nom ensuite (repli historique). Mais si le nom de l'item est
     * déjà porté par un enregistrement Mercator tagué d'un AUTRE id GLPI de ce handler
     * (deux entités GLPI homonymes dans des branches différentes), ou par un autre
     * enregistrement que celui déjà rattaché à l'item, l'item prend son chemin complet
     * (completename) comme nom — Mercator n'accepte qu'un nom par périmètre — et un
     * warning est journalisé. $payload['name'] est modifié en conséquence.
     *
     * Un enregistrement tagué seulement par l'AUTRE handler de l'endpoint (une entité
     * Mercator {GLPI-Group} pour un item Entity, et inversement) reste candidat au repli
     * par nom : groupe et entité homonymes partagent volontairement une même Entité.
     */
    private function resolveCompletenameFallbackMatch(
        string $endpoint,
        FallsBackToCompletename $handler,
        array $glpiItem,
        array &$payload,
        array $mercByGlpiId,
        array $mercByName,
        string $extRefsTag,
    ): ?array {
        $glpiId = (string) $glpiItem['id'];
        $own = $mercByGlpiId[$glpiId] ?? null;

        // Enregistrement porteur du nom $name qui empêche l'item de le prendre.
        $blocker = function (string $name) use ($own, $mercByName, $extRefsTag, $glpiId): ?array {
            $holder = $mercByName[strtolower($name)] ?? null;

            if ($holder === null || ($own !== null && $holder['id'] === $own['id'])) {
                return null;
            }

            if ($own !== null) {
                return $holder;
            }

            $holderGlpiId = $this->extractGlpiId($holder['ext_refs'] ?? null, $extRefsTag);

            return $holderGlpiId !== null && (string) $holderGlpiId !== $glpiId ? $holder : null;
        };

        $name = (string) ($payload['name'] ?? $glpiItem['name']);
        $taken = $blocker($name);

        if ($taken !== null) {
            // id négatif : enregistrement « créé » plus tôt dans ce run en dry-run.
            $holder = $taken['id'] > 0 ? "l'entité Mercator #{$taken['id']}" : 'une entité créée dans ce run';
            $fallback = $handler->completenameFallback($glpiItem);

            if ($fallback !== null && strtolower($fallback) !== strtolower($name) && $blocker($fallback) === null) {
                // Warning seulement au changement de nom : un item déjà synchronisé sous son
                // chemin complet par un run précédent ne le répète pas à chaque run.
                $level = $own !== null && strtolower($own['name']) === strtolower($fallback) ? 'debug' : 'warning';
                Log::{$level}("[{$endpoint}] Nom « {$name} » déjà pris par {$holder} : GLPI #{$glpiId} synchronisé sous son chemin complet « {$fallback} »");
                $payload['name'] = $name = $fallback;
            } else {
                Log::warning("[{$endpoint}] Nom « {$name} » déjà pris par {$holder} et chemin complet indisponible : GLPI #{$glpiId} risque d'être refusé par Mercator");
            }
        }

        if ($own !== null) {
            return $own;
        }

        return $blocker($name) === null ? ($mercByName[strtolower($name)] ?? null) : null;
    }

    /**
     * Ajoute " (<label>)" à un nom en tronquant la partie de base si nécessaire pour
     * respecter la longueur maximale d'un nom Mercator (64 caractères).
     */
    private function withNameSuffix(string $name, string $label): string
    {
        $suffix = " ({$label})";
        $room = 64 - mb_strlen($suffix);

        if ($room < 3) {
            $suffix = mb_substr($suffix, 0, 61);
            $room = 3;
        }

        return rtrim(mb_substr($name, 0, $room)).$suffix;
    }

    /**
     * Extrait l'identifiant GLPI depuis le champ ext_refs Mercator, pour un tag donné
     * (ex. "{GLPI}" ou "{GLPI-Appliance}", cf. SupportsCustomExtRefsTag, issue #12).
     */
    private function extractGlpiId(?string $extRefs, string $tag = '{GLPI}'): ?int
    {
        if (! $extRefs) {
            return null;
        }

        preg_match('/'.preg_quote($tag, '/').'(\d+)/', $extRefs, $matches);

        return isset($matches[1]) ? (int) $matches[1] : null;
    }

    /**
     * Vérifie si ext_refs porte un tag {GLPI...} distinct de $tag (ex. {GLPI} alors que
     * le handler courant utilise {GLPI-Appliance}, cf. SupportsCustomExtRefsTag, issue
     * #12). Un tel item appartient à un autre sync handler ciblant le même endpoint
     * Mercator : il ne doit être ni supprimé, ni marqué [OLD] par le nettoyage courant.
     */
    private function hasForeignGlpiTag(?string $extRefs, string $tag): bool
    {
        if (! $extRefs) {
            return false;
        }

        foreach (explode('|', $extRefs) as $ref) {
            $ref = trim($ref);

            if ($ref === '' || str_starts_with($ref, $tag)) {
                continue;
            }

            if (preg_match('/^\{GLPI[^}]*\}\d+$/', $ref)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Construit la valeur ext_refs à envoyer à Mercator : remplace/ajoute le tag de ce
     * handler ({GLPI}id par défaut) tout en préservant les éventuelles références
     * d'autres sources — y compris les tags {GLPI...} d'un AUTRE handler (format
     * différent de $tag, cf. SupportsCustomExtRefsTag, issue #12).
     */
    private function buildExtRefs(?string $existingExtRefs, int|string $glpiId, string $tag = '{GLPI}'): string
    {
        $otherRefs = [];

        if ($existingExtRefs) {
            foreach (explode('|', $existingExtRefs) as $ref) {
                $ref = trim($ref);
                if ($ref !== '' && ! str_starts_with($ref, $tag)) {
                    $otherRefs[] = $ref;
                }
            }
        }

        return implode('|', array_merge($otherRefs, [$tag.$glpiId]));
    }
}
