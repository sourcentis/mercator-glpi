<?php

$parseIds = fn (?string $s): array => array_values(
    array_filter(array_map('trim', explode(',', $s ?? '')))
);

return [

    'glpi' => [
        'url' => env('GLPI_URL'),
        // Version de l'API GLPI : "v2" (High-Level API, GLPI ≥ 11, OAuth2 — défaut) ou
        // "v1" (apirest.php, jetons App-Token/user_token — GLPI 10 et antérieurs).
        'api_version' => env('GLPI_API_VERSION', 'v2'),
        // API v2 : client OAuth GLPI (Configuration > Clients OAuth) + compte GLPI
        'client_id' => env('GLPI_CLIENT_ID'),
        'client_secret' => env('GLPI_CLIENT_SECRET'),
        'username' => env('GLPI_USERNAME'),
        'password' => env('GLPI_PASSWORD'),
        'scope' => env('GLPI_OAUTH_SCOPE', 'api graphql'),
        // API v1 (legacy)
        'app_token' => env('GLPI_APP_TOKEN'),
        'user_token' => env('GLPI_USER_TOKEN'),
        'entity_id' => filled(env('GLPI_ENTITY_ID')) ? (int) env('GLPI_ENTITY_ID') : null,
    ],

    'mercator' => [
        'url' => env('MERCATOR_URL'),
        'login' => env('MERCATOR_LOGIN'),
        'password' => env('MERCATOR_PASSWORD'),
        // Périmètre Mercator de la synchronisation : seuls ses objets sont réconciliés,
        // mis à jour et nettoyés, et les objets créés y sont rangés. Vide = aucun
        // perimeter_id envoyé (défaut Mercator à la création, périmètre inchangé à la mise
        // à jour). Surchargé par l'option --perimeter.
        'perimeter_id' => filled(env('MERCATOR_PERIMETER_ID')) ? (int) env('MERCATOR_PERIMETER_ID') : null,
    ],

    'sync' => [
        'dry_run' => env('SYNC_DRY_RUN', false),
        // Import des liens VM (serveur logique) → serveur(s) physique(s) hôte(s) — opt-in
        'vm_links' => env('GLPI_SYNC_VM_LINKS', false),
        // Ne synchronise que les bases actives (glpi_databases.is_active = 1) — opt-in, cf. issue #17
        'only_active_databases' => env('GLPI_SYNC_ONLY_ACTIVE_DATABASES', false),
        // Entités et groupes GLPI → Entités Mercator, en tête de la synchronisation complète
        'entities' => (bool) env('GLPI_SYNC_ENTITIES', true),
        'groups' => (bool) env('GLPI_SYNC_GROUPS', true),
    ],

    // Groupes GLPI synchronisés vers les Entités Mercator — noms, chemins complets ou IDs ;
    // vide = tous les groupes assignables (is_assign = 1)
    'groups' => $parseIds(env('GLPI_GROUPS')),

    // Sources de owner_id / responsible_id (Mercator ≥ décembre 2026) :
    // owner_source "entity" (entité GLPI de l'objet) ou "none" ;
    // responsible_source "group" (groupe technique, groups_id_tech) ou "none".
    // "none" : la clé n'est pas envoyée (valeur Mercator laissée intacte).
    'ownership' => [
        'owner_source' => env('GLPI_OWNER_SOURCE', 'entity'),
        'responsible_source' => env('GLPI_RESPONSIBLE_SOURCE', 'group'),
    ],

    // Filtrage par statut GLPI (states_id) — vide = tous statuts acceptés
    'allowed_states' => [
        'default' => $parseIds(env('GLPI_ALLOWED_STATES')),
        'Computer' => $parseIds(env('GLPI_ALLOWED_STATES_COMPUTERS')),
        'Phone' => $parseIds(env('GLPI_ALLOWED_STATES_PHONES')),
        'Peripheral' => $parseIds(env('GLPI_ALLOWED_STATES_PERIPHERALS')),
        'NetworkEquipment' => $parseIds(env('GLPI_ALLOWED_STATES_NETWORK_EQUIPMENT')),
        'Rack' => $parseIds(env('GLPI_ALLOWED_STATES_RACKS')),
    ],

    // Routage des Computer par sous-type (computertypes_id) — IDs ou noms GLPI
    'computer_types' => [
        'workstations' => $parseIds(env('GLPI_COMPUTER_TYPES_WORKSTATIONS')),
        'logical_servers' => $parseIds(env('GLPI_COMPUTER_TYPES_LOGICAL_SERVERS')),
        'physical_servers' => $parseIds(env('GLPI_COMPUTER_TYPES_PHYSICAL_SERVERS')),
    ],

    // Routage des NetworkEquipment par sous-type (networkequipmenttypes_id) — IDs ou noms GLPI.
    // "switches" vide = comportement historique (catch-all : tout NetworkEquipment non
    // explicitement routé vers un autre sous-type devient un physical-switch Mercator).
    // Les autres sous-types sont opt-in : vide = désactivé.
    'network_device_types' => [
        'switches' => $parseIds(env('GLPI_NETWORK_DEVICE_TYPES_SWITCHES')),
        'routers' => $parseIds(env('GLPI_NETWORK_DEVICE_TYPES_ROUTERS')),
        'wifi_terminals' => $parseIds(env('GLPI_NETWORK_DEVICE_TYPES_WIFI_TERMINALS')),
        'physical_security_devices' => $parseIds(env('GLPI_NETWORK_DEVICE_TYPES_PHYSICAL_SECURITY_DEVICES')),
        'storage_devices' => $parseIds(env('GLPI_NETWORK_DEVICE_TYPES_STORAGE_DEVICES')),
    ],

    // Routage des Appliance GLPI (services numériques) : "activities" (historique) ou
    // "applications" (issue #12). Toute autre valeur retombe sur "activities" (cf.
    // ApplianceSyncHandler::resolveEndpoint()).
    'appliance_mercator_endpoint' => env('GLPI_APPLIANCE_MERCATOR_ENDPOINT', 'activities'),

    // Filtrage des Domain par type (domaintypes_id) — IDs ou noms GLPI, vide = tous types acceptés
    'domain_types' => $parseIds(env('GLPI_DOMAIN_TYPES')),

    // Filtrage des Software par catégorie (softwarecategories_id) — IDs ou noms GLPI, vide = toutes catégories acceptées
    'software_categories' => $parseIds(env('GLPI_SOFTWARE_CATEGORIES')),

];
