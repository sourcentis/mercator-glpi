# mercator-glpi — Connecteur GLPI → Mercator

[![PHP](https://img.shields.io/badge/PHP-8.2%2B-blue)](https://php.net)
[![Laravel Zero](https://img.shields.io/badge/Laravel%20Zero-11.x-red)](https://laravel-zero.com)
[![Licence GPL](https://img.shields.io/badge/Licence-GPL-green)](LICENSE)

---

## Table des matières

- [À propos](#à-propos)
- [Architecture](#architecture)
- [Prérequis](#prérequis)
- [Installation](#installation)
- [Configuration](#configuration)
  - [Fichier .env — référence complète](#fichier-env--référence-complète)
  - [Configuration côté GLPI](#configuration-côté-glpi)
  - [API GLPI v2 : différences et limites](#api-glpi-v2--différences-et-limites)
  - [Configuration côté Mercator](#configuration-côté-mercator)
  - [Périmètre Mercator](#périmètre-mercator)
  - [Plusieurs instances GLPI vers un même Mercator](#plusieurs-instances-glpi-vers-un-même-mercator)
  - [Compatibilité Mercator](#compatibilité-mercator)
- [Utilisation](#utilisation)
  - [Synchronisation complète](#synchronisation-complète)
  - [Ordre d'exécution et dépendances](#ordre-dexécution-et-dépendances)
  - [Synchronisation par type](#synchronisation-par-type)
  - [Options disponibles](#options-disponibles)
  - [Exemples de commandes courantes](#exemples-de-commandes-courantes)
- [Types d'actifs synchronisés](#types-dactifs-synchronisés)
  - [Tableau de correspondance GLPI → Mercator](#tableau-de-correspondance-glpi--mercator)
  - [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)
  - [Détail des champs par type](#détail-des-champs-par-type)
  - [Liens VM ↔ serveur physique](#liens-serveur-logique-vm--serveur-physique-glpi_sync_vm_links)
  - [Membres des clusters](#membres-des-clusters-cluster_links)
- [Filtrage des actifs](#filtrage-des-actifs)
  - [Par entité GLPI](#par-entité-glpi)
  - [Par statut](#par-statut)
  - [Par sous-type (Computer)](#par-sous-type-computer)
  - [Par sous-type (NetworkEquipment)](#par-sous-type-networkequipment)
- [Planification automatique](#planification-automatique)
- [Logs et diagnostic](#logs-et-diagnostic)
  - [Activer les logs debug](#activer-les-logs-debug)
  - [Lire les logs](#lire-les-logs)
  - [Cas d'erreurs fréquents et solutions](#cas-derreurs-fréquents-et-solutions)
- [Étendre le connecteur](#étendre-le-connecteur)
- [Tests](#tests)
- [Licence](#licence)

---

## À propos

`mercator-glpi` est une application PHP en ligne de commande qui synchronise les actifs de votre inventaire **GLPI** vers la cartographie du système d'information **Mercator**.

La synchronisation est **unidirectionnelle** : GLPI est la source de vérité, Mercator est la destination. Aucune écriture n'est jamais effectuée dans GLPI.

Les actifs présents dans Mercator mais absents de GLPI sont **conservés** (comportement non-destructif par défaut). Ils peuvent avoir été créés manuellement ou provenir d'une autre source.

---

## Architecture

Le connecteur repose sur le patron **Strategy** : chaque type d'actif est géré par un Handler + un Mapper indépendants, orchestrés par un service central.

```
GlpiSyncCommand              — Commande CLI (glpi:sync), options, affichage
GlpiSyncService              — Orchestration : récupération, filtrage, création/mise à jour
  ├── SyncHandler             — Interface de chaque type d'actif
  │   ├── EntitySyncHandler                 → endpoint: entities (tag {GLPI-Entity})
  │   ├── GroupSyncHandler                  → endpoint: entities (tag {GLPI-Group})
  │   ├── WorkstationSyncHandler            → endpoint: workstations
  │   ├── ApplicationSyncHandler            → endpoint: applications
  │   ├── PeripheralSyncHandler             → endpoint: peripherals
  │   ├── PhoneSyncHandler                  → endpoint: phones
  │   ├── NetworkDeviceSyncHandler          → endpoint: physical-switches
  │   ├── RouterSyncHandler                 → endpoint: physical-routers
  │   ├── WifiTerminalSyncHandler           → endpoint: wifi-terminals
  │   ├── PhysicalSecurityDeviceSyncHandler → endpoint: physical-security-devices
  │   ├── StorageDeviceSyncHandler          → endpoint: storage-devices
  │   ├── RackSyncHandler                   → endpoint: bays
  │   ├── ApplianceSyncHandler              → endpoint: activities (ou applications, cf. GLPI_APPLIANCE_MERCATOR_ENDPOINT)
  │   ├── SiteSyncHandler                   → endpoint: sites
  │   ├── LocationSyncHandler               → endpoint: buildings
  │   ├── LogicalServerSyncHandler          → endpoint: logical-servers
  │   ├── PhysicalServerSyncHandler         → endpoint: physical-servers
  │   ├── CertificateSyncHandler            → endpoint: certificates
  │   └── ClusterSyncHandler                → endpoint: clusters
  ├── syncLinks()             — Liens workstation ↔ application (via Computer._softwares)
  ├── syncActivityLinks()     — Liens activité ↔ application (via pivot Appliance_Item, itemtype=Software)
  ├── syncApplianceLinks()    — Liens application ↔ serveur logique (via pivot Appliance_Item, itemtype=Computer, mode applications)
  └── Mapper                  — Transformation champ à champ GLPI → Mercator
VmLinkSyncService             — Liens serveur logique (VM) ↔ serveur(s) physique(s) hôte(s)
                                (opt-in GLPI_SYNC_VM_LINKS, invoqué après logical_servers/physical_servers)
GlpiV2Client                 — Client HTTP GLPI API v2 (High-Level API /api.php/v2, OAuth2) — défaut
  └── V2\ItemNormalizer       — Conversion des réponses v2 dans la forme v1 attendue par les Mappers
GlpiClient                   — Client HTTP GLPI API v1 legacy (apirest.php, session-token) — GLPI_API_VERSION=v1
MercatorClient               — Client HTTP Mercator (API REST, Bearer token)
```

**Clé de réconciliation** : les actifs sont mis en correspondance prioritairement via le champ Mercator `ext_refs`, qui porte un tag `{GLPI}<id>` (valeur multivaluée, séparée par `|`, ex. `{PROXMOX}vm123|{GLPI}42`). `strtolower(name)` n'est utilisé qu'en fallback, pour les items Mercator pas encore tagués (premier sync après migration, ou items créés manuellement portant le même nom). Une fois la correspondance établie, `ext_refs` est renseigné/mis à jour, ce qui garantit que les synchronisations suivantes (y compris après un renommage côté GLPI) continuent de cibler le même enregistrement Mercator. `ext_refs` est calculé de façon centralisée par `GlpiSyncService` (pas par les Mappers) et fusionné pour préserver les références issues d'autres sources.

**Traçabilité** : l'identifiant GLPI n'est jamais inscrit dans le champ `description` ; il est uniquement porté par `ext_refs`. `description` ne contient que le `comment` GLPI suivi des champs non mappés sérialisés.

**Doublons de nom au sein d'un même run** : deux items GLPI distincts peuvent porter le même nom (ex. un même logiciel `Software` enregistré séparément dans plusieurs entités GLPI, cf. issue #12). Comme Mercator impose un nom unique sur certains endpoints (ex. `applications`), le premier item crée l'enregistrement Mercator et le second réconcilie dessus (`UPDATE`) au lieu de tenter une seconde création — sans quoi Mercator rejetterait la seconde création avec une erreur HTTP 422 `"name" attribute has already been taken`. Les deux items GLPI finissent donc mappés sur le même enregistrement Mercator ; seul le dernier traité dans l'ordre détermine le contenu final du payload (et le tag `{GLPI}<id>` conservé dans `ext_refs`).

**Exception : bases de données homonymes** (`--type=databases`, cf. issue #17). Deux `Database` GLPI de même nom sur des `DatabaseInstance` différentes (ex. une base `prod` sur deux serveurs) sont des bases **indépendantes** : chacune a son propre enregistrement Mercator et son propre tag `{GLPI}<id>`. Comme Mercator impose un nom unique, **tous** les homonymes sont suffixés par le nom de leur hôte — `prod (srv-db01)`, `prod (srv-db02)` —, puis par `hôte / instance` s'ils partagent le même serveur (`glpi (srv-a / MariaDB)`), et en dernier recours par l'id GLPI (`prod (#80)`). Le suffixe ne dépend pas de l'ordre de traitement et disparaît dès que le nom redevient unique dans GLPI. Le repli par nom n'est utilisé que pour les enregistrements Mercator non tagués et les noms non homonymes (y compris pour `--type=database_links`). Un enregistrement fusionné par une version précédente (`ext_refs` = `{GLPI}4|{GLPI}80`) est automatiquement séparé en deux au premier sync.

**Exception : équipements homonymes** (postes de travail, serveurs logiques et physiques, périphériques, téléphones, switchs, routeurs, terminaux wifi, équipements de sécurité physique, stockage, baies — cf. issue #26). Deux équipements GLPI de même nom (doublon d'inventaire, poste réinstallé, même hostname dans deux entités…) sont des actifs **distincts** : chacun a son propre enregistrement Mercator. Tous les homonymes sont suffixés par leur numéro de série — `PC-001 (SN-A)`, `PC-001 (SN-B)` —, puis par leur numéro d'inventaire (`otherserial`) si les numéros de série ne les distinguent pas, et en dernier recours par l'id GLPI (`PC-001 (#42)`). Le repli par nom ne reprend jamais l'enregistrement tagué d'un autre équipement GLPI encore présent ; il reprend en revanche celui d'un équipement disparu de GLPI (supprimé puis recréé sous un nouvel id), pour conserver ses relations Mercator. Un enregistrement fusionné par une version précédente est automatiquement séparé au premier sync. Pour les autres types (applications, sites…), la fusion des homonymes reste le comportement attendu ; elle est signalée par un warning en fin d'étape (`N item(s) GLPI fusionné(s)…`, détail en `LOG_LEVEL=debug`).

**Tag ext_refs par handler (`SupportsCustomExtRefsTag`)** : le tag `{GLPI}` est utilisé par défaut par tous les handlers. Un handler dont l'endpoint Mercator cible est configurable, et peut donc entrer en collision avec un autre handler sur le même endpoint (ex. `ApplianceSyncHandler` en mode `applications`, cf. section « Routage configurable des Appliances » plus bas), implémente `SupportsCustomExtRefsTag::extRefsTag()` pour utiliser un tag distinct (ex. `{GLPI-Appliance}`). `GlpiSyncService` construit alors ses index de réconciliation et son nettoyage d'orphelins en ne considérant que le tag du handler courant — les items tagués par un autre handler sont ignorés (log debug), ni supprimés ni marqués `[OLD]`.

**Réconciliation des liens (`syncLinks`/`syncActivityLinks`/`syncApplianceLinks`)** : comme pour `sync()`, la correspondance Computer/appliance ↔ workstation/activité/application et logiciel ↔ application/serveur logique se fait prioritairement via `ext_refs` (tag `{GLPI}<id>`), le nom (lowercase, trim) ne servant que de repli pour les items pas encore tagués. Cela évite qu'un homonyme (même nom, GLPI ids différents — cf. « Doublons de nom » ci-dessus, cas réel Notepad++ de l'issue #12) ne fasse hériter à tort ses liens à la workstation, l'application ou l'activité d'un autre item. Les entrées `_softwares` (`syncLinks`) sont résolues par id en priorité, nom en repli via `extractSoftwareName()`. Les entrées du pivot `Appliance_Item` (`syncActivityLinks`/`syncApplianceLinks`) ne portent que l'id GLPI numérique (`items_id`), jamais de nom : le repli par nom y déclenche donc un appel GLPI complémentaire (`getItem()`) pour récupérer le nom de l'item avant de le chercher dans l'index Mercator (`GlpiSyncService::resolveLinkedItemMatch()`) — un coût payé uniquement sur un parc pas encore tagué.

**Champs non mappés** : les champs GLPI qui n'ont pas de champ Mercator dédié (ex. numéro de série alternatif, statut, type de baie…) sont automatiquement sérialisés à la suite de la description au format `"nom_champ" : "valeur"`. Les champs vides, nuls ou à 0 sont ignorés. Les structures complexes (`_networkports`, `_devices`…) sont également ignorées.

**Pagination** : les collections GLPI sont lues par pages de 1000 items (`start`/`limit` en API v2, `range=0-999` en v1), et `getItems()` boucle automatiquement sur les pages suivantes en s'appuyant sur le header `Content-Range` renvoyé par GLPI (`start-end/total`) jusqu'à récupérer la collection complète (même principe pour les requêtes GraphQL, via `total_count`). Aucune collection GLPI (Software, Computer…) n'est donc tronquée au-delà de 1000 items ; il n'y a pas de réglage à activer, c'est automatique.

---

## Prérequis

| Composant | Version minimale |
|---|---|
| PHP | 8.2 (8.3 pour exécuter les tests et Pint) |
| Composer | 2.x |
| GLPI | 12.x / 11.x (API v2) — ou 10.x avec `GLPI_API_VERSION=v1` |
| Mercator | dernière version stable |
| Extension PHP `curl` | — |
| Extension PHP `json` | — |

L'API GLPI doit être activée et un client OAuth configuré (voir [Configuration côté GLPI](#configuration-côté-glpi)).

**Mémoire** : la commande `application` relève automatiquement `memory_limit` à 512M pour son propre process si la valeur PHP CLI configurée est inférieure (sans jamais abaisser une valeur déjà plus haute, ni toucher à une limite illimitée `-1`) — un sync complet charge en mémoire des collections GLPI entières (paginées au-delà de 1000 items, cf. [Filtrage des actifs](#filtrage-des-actifs)), ce qui peut dépasser le défaut PHP courant (souvent 128M). Ce réglage ne s'applique qu'à ce process CLI, jamais au PHP-FPM/Apache qui sert vos autres applications. Pour un très gros parc GLPI, si 512M ne suffit toujours pas, augmentez `memory_limit` dans le php.ini utilisé par la CLI (ou lancez avec `php -d memory_limit=1G application glpi:sync`).

---

## Installation

### Où installer le connecteur ?

`mercator-glpi` est une **application PHP en ligne de commande autonome** (Laravel Zero).
Ce n'est ni un plugin GLPI, ni un module Mercator : il n'embarque aucun fichier de
Mercator et ne dépend d'aucun code de Mercator ou de GLPI. Il dialogue avec les deux
**exclusivement via leurs API REST** (HTTP).

Concrètement, cela veut dire :

- **Il n'a pas d'interface web** → inutile de le placer dans `/var/www`.
- **Il s'installe dans son propre répertoire**, n'importe où sur une machine disposant de
  PHP 8.2+ (ex. `/opt/mercator-glpi`).
- **Il n'a pas besoin d'être co-localisé** avec Mercator ni avec GLPI. Il lui suffit de
  pouvoir **joindre les deux API par le réseau** et de disposer des identifiants/tokens
  correspondants (voir [Configuration](#configuration)).

Vous pouvez donc l'installer indifféremment :

- sur le serveur Mercator,
- sur le serveur GLPI,
- ou sur une troisième machine (serveur d'ordonnancement, VM d'administration…),

pourvu que `MERCATOR_URL` et `GLPI_URL` y soient accessibles.

> ❌ **À éviter** — les deux placements suivants ne sont **pas** nécessaires et sont source
> de confusion : `/var/www/mercator-glpi` (pas d'interface web) et un dépôt imbriqué dans
> le dossier `mercator/` (aucun couplage de fichiers entre les deux projets).

**Topologie type :**

```
┌──────────────┐        API REST        ┌──────────────┐
│ GLPI         │◄───────(lecture)───────│              │
│ (source de   │                        │ mercator-glpi│ ← app CLI, ex. /opt/mercator-glpi
│ vérité)      │                        │ (cron/CLI)   │ n'importe où avec PHP 8.2+
└──────────────┘                        │              │
                                        └──────┬───────┘
┌──────────────┐ API REST                      │
│ Mercator     │◄──────(écriture)──────────────┘
│ (destination)│
└──────────────┘
```

---

## Configuration

### Fichier .env — référence complète

Copiez `.env.sample` vers `.env` et renseignez les valeurs :

| Variable | Défaut | Description                                                                                                                                                               | Exemple                                                |
|---|---|---------------------------------------------------------------------------------------------------------------------------------------------------------------------------|--------------------------------------------------------|
| `GLPI_URL` | — | URL de base de l'instance GLPI (sans slash final)                                                                                                                         | `http://127.0.0.1:8080` ou `https://glpi.domain.local` |
| `GLPI_API_VERSION` | `v2` | API GLPI utilisée : `v2` (High-Level API, GLPI 11+, OAuth2) ou `v1` (API REST legacy `apirest.php`, GLPI 10)                                                              | `v2`                                                   |
| `GLPI_CLIENT_ID` | — | **v2** — Client ID du client OAuth GLPI (Configuration → Clients OAuth)                                                                                                   | `9635198…`                                             |
| `GLPI_CLIENT_SECRET` | — | **v2** — Secret client du client OAuth GLPI                                                                                                                              | `f1e2d3…`                                              |
| `GLPI_USERNAME` | — | **v2** — Identifiant du compte GLPI utilisé par le connecteur (grant OAuth « Mot de passe »)                                                                              | `svc-mercator`                                         |
| `GLPI_PASSWORD` | — | **v2** — Mot de passe de ce compte                                                                                                                                       | `motdepasse`                                           |
| `GLPI_OAUTH_SCOPE` | `api graphql` | **v2** — Scopes OAuth demandés (`graphql` est nécessaire pour les liens, ports réseau, VM — voir [API GLPI v2](#api-glpi-v2--différences-et-limites))                     | `api graphql`                                          |
| `GLPI_APP_TOKEN` | — | **v1 uniquement** — Token applicatif GLPI (Configuration → Générale → API → Clients de l'API)                                                                           | `abc123…`                                              |
| `GLPI_USER_TOKEN` | — | **v1 uniquement** — Token utilisateur GLPI (Mes préférences → Accès distant)                                                                                            | `xyz789…`                                              |
| `GLPI_ENTITY_ID` | _(vide)_ | ID de l'entité GLPI à synchroniser ; vide = toutes les entités                                                                                                            | `3`                                                    |
| `GLPI_ALLOWED_STATES` | _(vide)_ | Noms ou IDs de statuts autorisés, séparés par virgules ; vide = tous                                                                                                      | `En production,En stock`                               |
| `GLPI_ALLOWED_STATES_COMPUTERS` | _(vide)_ | Surcharge du filtre statut pour les `Computer`                                                                                                                            | `En production`                                        |
| `GLPI_ALLOWED_STATES_PHONES` | _(vide)_ | Surcharge du filtre statut pour les `Phone`                                                                                                                               | `En production`                                        |
| `GLPI_ALLOWED_STATES_PERIPHERALS` | _(vide)_ | Surcharge du filtre statut pour les `Peripheral`                                                                                                                          | —                                                      |
| `GLPI_ALLOWED_STATES_NETWORK_EQUIPMENT` | _(vide)_ | Surcharge du filtre statut pour les `NetworkEquipment`                                                                                                                    | —                                                      |
| `GLPI_ALLOWED_STATES_RACKS` | _(vide)_ | Surcharge du filtre statut pour les `Rack`                                                                                                                                | —                                                      |
| `GLPI_COMPUTER_TYPES_WORKSTATIONS` | _(vide)_ | Noms ou IDs de `computertypes` routés vers `workstations` ; vide = tous                                                                                                   | `Poste de travail,Laptop`                              |
| `GLPI_COMPUTER_TYPES_LOGICAL_SERVERS` | _(vide)_ | Noms ou IDs de `computertypes` routés vers `logical-servers` ; vide = désactivé                                                                                           | `Machine virtuelle`                                    |
| `GLPI_COMPUTER_TYPES_PHYSICAL_SERVERS` | _(vide)_ | Noms ou IDs de `computertypes` routés vers `physical-servers` ; vide = désactivé                                                                                          | `Serveur physique`                                     |
| `GLPI_NETWORK_DEVICE_TYPES_SWITCHES` | _(vide)_ | Noms ou IDs de `networkequipmenttypes` routés vers `physical-switches` ; vide = **tous** les `NetworkEquipment` non repris par les filtres ci-dessous (comportement historique) | `Switch`                                               |
| `GLPI_NETWORK_DEVICE_TYPES_ROUTERS` | _(vide)_ | Noms ou IDs de `networkequipmenttypes` routés vers `physical-routers` ; vide = désactivé                                                                                  | `Routeur`                                              |
| `GLPI_NETWORK_DEVICE_TYPES_WIFI_TERMINALS` | _(vide)_ | Noms ou IDs de `networkequipmenttypes` routés vers `wifi-terminals` ; vide = désactivé                                                                                    | `Borne Wifi`                                           |
| `GLPI_NETWORK_DEVICE_TYPES_PHYSICAL_SECURITY_DEVICES` | _(vide)_ | Noms ou IDs de `networkequipmenttypes` routés vers `physical-security-devices` ; vide = désactivé                                                                         | `Caméra IP`                                            |
| `GLPI_NETWORK_DEVICE_TYPES_STORAGE_DEVICES` | _(vide)_ | Noms ou IDs de `networkequipmenttypes` routés vers `storage-devices` ; vide = désactivé                                                                                   | `Baie de stockage`                                     |
| `GLPI_DOMAIN_TYPES` | _(vide)_ | Noms ou IDs de `domaintypes` autorisés pour les `Domain` ; vide = tous                                                                                                    | `Interne,Externe`                                      |
| `GLPI_SYNC_ENTITIES` | `true` | Synchronise les entités GLPI vers les Entités Mercator, en tête de la synchronisation complète (voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) | `false` |
| `GLPI_SYNC_GROUPS` | `true` | Synchronise les groupes GLPI assignables vers les Entités Mercator, juste après les entités | `false` |
| `GLPI_GROUPS` | _(vide)_ | Noms, chemins complets ou IDs des groupes GLPI synchronisés ; vide = tous les groupes assignables (`is_assign`) | `DSI,Support > Réseau` |
| `GLPI_OWNER_SOURCE` | `entity` | Source de `owner_id` : `entity` (entité GLPI de l'objet) ou `none` (champ non envoyé) | `none` |
| `GLPI_RESPONSIBLE_SOURCE` | `group` | Source de `responsible_id` : `group` (groupe technique `groups_id_tech`) ou `none` (champ non envoyé) | `none` |
| `GLPI_SOFTWARE_CATEGORIES` | _(vide)_ | Noms ou IDs de `softwarecategories` autorisés pour les `Software` ; vide = toutes                                                                                        | `Bureautique,Navigateur`                               |
| `MERCATOR_URL` | — | URL de base de l'instance Mercator (sans slash final)                                                                                                                     | `https://mercator.acme.fr`                             |
| `MERCATOR_LOGIN` | — | Email du compte Mercator utilisé pour l'API                                                                                                                               | `sync@acme.fr`                                         |
| `MERCATOR_PASSWORD` | — | Mot de passe du compte Mercator                                                                                                                                           | `motdepasse`                                           |
| `MERCATOR_PERIMETER_ID` | _(vide)_ | ID du périmètre Mercator de la synchronisation : seuls les objets de ce périmètre sont réconciliés, mis à jour et nettoyés, les objets créés y sont rangés ; vide = périmètre non géré par le connecteur. Surchargé par `--perimeter` (voir [Périmètre Mercator](#périmètre-mercator)) | `2`                                                    |
| `SYNC_DRY_RUN` | `false` | Si `true`, simule sans écrire dans Mercator                                                                                                                               | `true`                                                 |
| `GLPI_SYNC_VM_LINKS` | `false` | Si `true`, importe les liens serveur logique (VM) ↔ serveur(s) physique(s) hôte(s) (voir [Liens VM ↔ serveur physique](#liens-serveur-logique-vm--serveur-physique-glpi_sync_vm_links)) | `true`                                                 |
| `GLPI_SYNC_ONLY_ACTIVE_DATABASES` | `false` | Si `true`, ne synchronise que les bases de données dont `is_active = 1` dans GLPI ; `false` = toutes les bases | `true`                                                 |
| `LOG_LEVEL` | `info` | Niveau de verbosité des logs (`debug`, `info`, `warning`, `error`)                                                                                                        | `debug`                                                |

### Configuration côté GLPI

Le connecteur utilise par défaut l'**API GLPI v2** (« High-Level API », `/api.php/v2`, disponible à partir de GLPI 11). L'authentification n'utilise plus les jetons `App-Token`/`user_token` de l'API v1 : elle passe par **OAuth2**, avec un *client OAuth* déclaré dans GLPI et un compte GLPI (grant « Mot de passe »). Le connecteur obtient un jeton d'accès (valable 1 h) et le renouvelle automatiquement pendant les longues synchronisations.

#### 1. Activer l'API

> **Configuration → Générale → API**
> - Section **API** : **Activer l'API** → **Oui**
>
> L'URL de l'API (`https://glpi.example/api.php`) et sa documentation interactive (Swagger) sont affichées sur cette même page. L'« API Legacy » (v1) n'a **pas** besoin d'être activée.

#### 2. Créer un compte de service GLPI

Créez un compte GLPI dédié (ex. `svc-mercator`) avec un mot de passe, et rattachez-lui un **profil disposant des droits de lecture** sur les types synchronisés (Ordinateurs, Logiciels, Périphériques, Téléphones, Matériels réseau, Baies, Appliances, Certificats, Clusters, Domaines, Bases de données, Lieux, **Entités et Groupes**) sur les entités concernées. Le connecteur utilise le **profil par défaut** de ce compte.

Pour la récupération des adresses IP (voir [API GLPI v2](#api-glpi-v2--différences-et-limites)), ce profil doit aussi avoir le droit de **lecture sur les Agents** (Administration → Profils → *profil* → onglet Administration → ligne *Agent* → *Lire*). ⚠️ Dans une installation standard, **seul le profil Super-Admin** a ce droit (pas même Admin) : pensez à l'ajouter au profil du compte de service. Sans lui, la synchronisation se poursuit sans IP et un avertissement est journalisé (`Agents d'inventaire illisibles`).

> Ligne de commande (sur le serveur GLPI) : `php bin/console user:create svc-mercator` puis `php bin/console user:grant svc-mercator`.

#### 3. Créer le client OAuth

> **Configuration → Clients OAuth → Ajouter**
> - **Nom** : `mercator-glpi`
> - **Grants** : **Mot de passe** (*password*)
> - **Scopes** : **api** et **graphql**
> - Enregistrez, puis rouvrez le client : copiez **Client ID** → `GLPI_CLIENT_ID` et **Secret client** → `GLPI_CLIENT_SECRET` dans `.env`
> - (Optionnel) restreignez **Allowed IPs** à l'adresse de la machine qui exécute le connecteur

Le scope `graphql` est nécessaire : l'API v2 n'expose certaines relations (pivot `Appliance_Item`, ports réseau, logiciels installés, machines virtuelles) que via son endpoint GraphQL. Sans lui, la synchronisation des actifs fonctionne, mais les liens (`links`, `activity_links`, `appliance_links`, `vm_links`) échouent avec un message `scope OAuth manquant` et les adresses MAC/types de ports ne sont pas renseignés.

#### 4. Renseigner `.env`

```dotenv
GLPI_URL=https://glpi.example
GLPI_API_VERSION=v2
GLPI_CLIENT_ID=<Client ID>
GLPI_CLIENT_SECRET=<Secret client>
GLPI_USERNAME=svc-mercator
GLPI_PASSWORD=<mot de passe du compte>
```

#### 5. Vérifier la connexion

```bash
# Obtenir un jeton
TOKEN=$(curl -s -X POST "$GLPI_URL/api.php/token" \
  -d grant_type=password \
  -d client_id="$GLPI_CLIENT_ID" -d client_secret="$GLPI_CLIENT_SECRET" \
  -d username="$GLPI_USERNAME" -d password="$GLPI_PASSWORD" \
  --data-urlencode "scope=api graphql" | jq -r .access_token)

# Tester un appel : informations de session (utilisateur, profil, entités actives)
curl -s -H "Authorization: Bearer $TOKEN" "$GLPI_URL/api.php/v2/session" | jq '{name, active_profile: .active_profile.name, active_entities}'
```

Puis lancez une simulation complète : `php application glpi:sync --dry-run`.

#### GLPI 10 : API v1 (legacy)

L'API v2 n'existe pas sur GLPI 10. Pour ces versions, conservez l'ancien mode :

> 1. **Configuration → Générale → API** : activer l'API REST et la connexion avec credentials
> 2. **Configuration → Générale → API → Clients de l'API → Ajouter** : copier le token → `GLPI_APP_TOKEN`
> 3. **Mon compte → Mes préférences → Accès distant (API) → Régénérer** : copier le token → `GLPI_USER_TOKEN`
> 4. Dans `.env` : `GLPI_API_VERSION=v1`

```bash
curl -H "Authorization: user_token $GLPI_USER_TOKEN" \
     -H "App-Token: $GLPI_APP_TOKEN" \
     "$GLPI_URL/apirest.php/initSession"
# Attendu : {"session_token": "..."}
```

### API GLPI v2 : différences et limites

Le client v2 (`GlpiV2Client`) convertit les réponses de l'API v2 dans la forme de l'API v1 (`V2\ItemNormalizer` : relations `{"id", "name"}` → colonnes `*_id`, dates ISO 8601 → `Y-m-d H:i:s`, booléens → `0/1`), si bien que les Mappers, filtres et règles de réconciliation sont strictement les mêmes. Une synchronisation comparative v1/v2 sur un même GLPI 11.0.8 produit des payloads Mercator identiques, aux différences suivantes près :

| Sujet | API v1 | API v2 |
|---|---|---|
| Adresse IP (`address_ip`) | lue sur les ports réseau (`NetworkName`/`IPAddress`) | GLPI 11 (API 2.3) n'expose les adresses IP ni en REST ni en GraphQL. Le connecteur les lit dans le **dernier fichier d'inventaire du GLPI Agent** de l'item (`/Inventory/Agent/{id}/InventoryFile`, JSON ou XML FusionInventory) et les rattache aux ports par adresse MAC. Sont donc couverts les postes et serveurs remontés par un agent. **Non couverts** : IP saisies manuellement dans GLPI, items sans agent propre (switchs/routeurs/bornes inventoriés en SNMP, téléphones, périphériques), fichier d'inventaire absent. Dans ces cas le champ n'est pas envoyé et la valeur existante dans Mercator est conservée. |
| Disque (`disk`) | non renseigné (format `_disks` v1 non exploité) | somme des volumes (`Volume`) |
| Description : champs non mappés | inclut `ticket_tco "0.0000"`, `ancestors_cache`… | ces champs internes à zéro/vides disparaissent ; l'ordre des champs peut différer |
| Filtre `GLPI_SYNC_ONLY_ACTIVE_DATABASES` | appliqué (`is_active` de `Database`) | **sans effet** : `is_active` n'est pas exposé sur `Database` en v2 (un warning est journalisé et toutes les bases sont conservées) |
| Composants (`_devices`) | tous types | processeurs uniquement (seul composant exploité) |
| Entité (`--entity`, `GLPI_ENTITY_ID`) | `changeActiveEntities` sur la session | en-têtes `GLPI-Entity` / `GLPI-Entity-Recursive: true` à chaque requête (respectés aussi pour `Domain`) |

Contournement intégré : GLPI 11.0.8 renvoie `completename` et `level` à `null`, dans les réponses de collection, pour les lieux et entités **ayant des enfants**. Le connecteur les recalcule à partir de la chaîne des parents — indispensable pour créer les Building parents avant leurs enfants et pour le filtrage par entité.

Correspondance des ressources : `Computer`, `NetworkEquipment`, `Phone`, `Peripheral`, `Rack`, `Software`, `Appliance`, `Certificate` → `/Assets/…` ; `Cluster`, `Database`, `DatabaseInstance`, `Domain` → `/Management/…` ; `Location`, `State` → `/Dropdowns/…` ; `Entity` → `/Administration/Entity` ; système d'exploitation → `/Assets/{type}/{id}/OSInstallation` ; volumes, processeurs, infos financières → sous-routes `Volume`, `Component/Processor`, `Infocom` (GraphQL `Infocom` pour `Database`/`DatabaseInstance`, sans sous-route) ; `Item_Rack` → champ `items` des `Rack` ; `Appliance_Item`, ports réseau, logiciels installés, machines virtuelles → GraphQL.

### Configuration côté Mercator

Le compte Mercator utilisé doit disposer des droits d'écriture (création + modification) sur tous les endpoints synchronisés, y compris **lecture, création et modification des Entités** (`entities`) pour les types `entities` / `groups` et la résolution de `owner_id` / `responsible_id`. Aucune configuration supplémentaire n'est requise côté Mercator.

### Périmètre Mercator

Mercator peut cloisonner sa cartographie en **périmètres** : chaque objet porte un `perimeter_id`, et les rôles des utilisateurs donnent accès à un ou plusieurs périmètres. Le connecteur peut ranger les objets issus de GLPI dans un périmètre donné, via l'option `--perimeter=<id>` ou la variable `MERCATOR_PERIMETER_ID` (l'option est prioritaire).

| Configuration | Objets Mercator pris en compte (réconciliation, nettoyage, bâtiments/sites/baies, liens) | Création | Mise à jour |
|---|---|---|---|
| Aucun périmètre (défaut) | tous les objets visibles par le compte API | pas de `perimeter_id` envoyé : Mercator applique son défaut (périmètre actif du compte API, à défaut le premier de ses rôles, à défaut le périmètre 1 « Défaut ») | périmètre **inchangé** |
| `--perimeter=N` | **uniquement les objets du périmètre N** | `perimeter_id = N` | `perimeter_id = N` |

Avec un périmètre défini, **tout ce qui se trouve hors du périmètre N est ignoré** par l'ensemble des traitements du connecteur :

- la réconciliation par tag `ext_refs` (`{GLPI}<id>`) et par nom ne retient que les objets du périmètre N. Un objet d'un autre périmètre portant le même tag ou le même nom n'est jamais modifié ni déplacé : un nouvel objet est créé dans N (Mercator n'impose l'unicité des noms que par périmètre) ;
- le nettoyage des orphelins (suppression / `[OLD]`) ne touche que le périmètre N ;
- les bâtiments, sites (`building_id`, `site_id`, par nom) et baies (`bay_id`, par tag) sont recherchés dans le périmètre N uniquement : un objet dont le lieu n'existe que dans un autre périmètre reste sans bâtiment/site ;
- un objet sans `perimeter_id` (Mercator sans gestion des périmètres) est considéré comme appartenant au périmètre N ;
- les synchronisations de liens (`links`, `activity_links`, `appliance_links`, `database_links`, `vm_links`, `cluster_links`) ne résolvent et ne mettent à jour que des objets du périmètre N : un lien n'est jamais écrit vers ou sur un objet d'un autre périmètre, et `vm_links` et `cluster_links` ne nettoient que les serveurs logiques / clusters du périmètre N. Ces synchronisations ne modifient jamais le périmètre des objets ;
- au démarrage, le connecteur vérifie que le périmètre existe (`GET /api/perimeters/{id}`) et s'arrête sinon (`Le périmètre Mercator N n'existe pas`). Cette vérification requiert la permission `configure` ; sans elle, elle est ignorée (warning dans les logs).

> **Changement de périmètre d'objets déjà synchronisés** : un objet déjà présent dans un autre périmètre n'étant plus retrouvé, lancer pour la première fois la synchronisation avec `--perimeter=N` sur un parc déjà synchronisé ailleurs (ex. dans le périmètre 1 par défaut) **crée des doublons** dans N, et laisse les anciens objets intacts dans leur périmètre d'origine. Déplacez d'abord ces objets dans le périmètre N depuis Mercator (ou supprimez-les), puis lancez la synchronisation.

Prérequis côté Mercator : le compte `MERCATOR_LOGIN` doit avoir un **rôle sur le périmètre N** (avec les droits de lecture, création, modification et suppression sur les objets synchronisés). Sinon Mercator rejette chaque objet avec une erreur HTTP 422 sur `perimeter_id`.

```bash
# Ranger les actifs de l'entité GLPI 3 dans le périmètre Mercator 2
php application glpi:sync --entity=3 --perimeter=2
```

### Plusieurs instances GLPI vers un même Mercator

Le connecteur identifie un objet GLPI par son tag `{GLPI}<id>` dans `ext_refs`. Ce tag **ne contient pas d'identifiant d'instance** : chaque GLPI numérotant ses objets à partir de 1, le Computer n°2 de l'instance A et le Computer n°2 de l'instance B portent le même tag `{GLPI}2`. Synchroniser deux instances dans un même Mercator **sans cloisonnement** provoque donc des conflits :

| Conflit | Conséquence |
|---|---|
| Même tag `{GLPI}<id>` | le run de B retrouve l'objet de A et l'**écrase** (nom, description, IP…) ; au run suivant A le reprend : les objets alternent à chaque passage |
| Nettoyage des orphelins | un objet tagué `{GLPI}<id>` absent de la synchronisation en cours est **supprimé** : le run de B supprime les objets de A dont l'id n'existe pas dans B, et inversement |
| Liens | `links`, `activity_links`, `appliance_links`, `database_links`, `vm_links` se résolvent par ce même tag : un poste de A peut recevoir les logiciels d'un poste de B ; `vm_links` vide les liens VM des serveurs logiques tagués qu'il ne retrouve pas (ceux de l'autre instance) |
| Même nom | deux objets homonymes (un logiciel « Firefox », un bâtiment « Siège »…) sont fusionnés en un seul objet Mercator, mis à jour alternativement par A et B |

**Configuration recommandée — un périmètre et un compte Mercator dédiés par instance :**

1. Activer la gestion des périmètres dans Mercator et créer un périmètre par instance GLPI (ex. 2 = « Siège », 3 = « Filiale »).
2. Créer **un compte Mercator par instance**, dont le(s) rôle(s) ne portent **que sur le périmètre de cette instance** (lecture, création, modification et suppression des objets synchronisés). Ne pas utiliser de compte administrateur ayant accès à tous les périmètres.
3. Configurer le connecteur de chaque instance avec son compte et son périmètre (un `.env` par répertoire d'installation, ou des variables d'environnement par tâche cron) :

```dotenv
# /opt/mercator-glpi-siege/.env — instance « Siège »
GLPI_URL=https://glpi-siege.example
MERCATOR_LOGIN=svc-glpi-siege@acme.fr
MERCATOR_PERIMETER_ID=2
```

```dotenv
# /opt/mercator-glpi-filiale/.env — instance « Filiale »
GLPI_URL=https://glpi-filiale.example
MERCATOR_LOGIN=svc-glpi-filiale@acme.fr
MERCATOR_PERIMETER_ID=3
```

Les deux mécanismes se complètent :

| Mécanisme | Ce qu'il protège |
|---|---|
| Compte Mercator dédié au périmètre (gestion des périmètres activée) | l'API Mercator ne renvoie à ce compte que les objets de son périmètre : **tous** les traitements du connecteur — objets, baies, bâtiments/sites **et liens** — ne voient que ce périmètre, et Mercator refuse toute écriture hors de ce périmètre |
| `--perimeter` / `MERCATOR_PERIMETER_ID` | côté connecteur, tous les traitements (réconciliation par tag et par nom, nettoyage, bâtiments/sites/baies, liens) ignorent tout objet hors du périmètre, même si le compte en voit davantage ; les objets créés sont rangés dans le bon périmètre |

Avec cette configuration, les conflits du tableau ci-dessus ne peuvent plus se produire : les tags identiques des deux instances ne se rencontrent jamais, le nettoyage d'une instance ne touche pas les objets de l'autre, et des objets de même nom (ex. « Firefox ») coexistent dans les deux périmètres, chacun alimenté par son instance.

> Le filtrage par l'API Mercator n'est effectif que si la **gestion des périmètres est activée** dans Mercator. Désactivée, tous les comptes voient tous les objets : seule la restriction `--perimeter` du connecteur s'applique (voir ci-dessous).

**Compte Mercator partagé entre instances (déconseillé)** : si chaque instance est synchronisée avec son propre `--perimeter`, le connecteur cloisonne à lui seul l'ensemble des traitements (objets, nettoyage, bâtiments/sites/baies, liens) : les conflits du tableau ci-dessus ne se produisent pas. Les comptes dédiés restent néanmoins recommandés, car ils protègent aussi contre les erreurs de configuration — une exécution **oubliant `--perimeter`** (ou avec un mauvais périmètre) sur un compte partagé voit et modifie tous les périmètres, y compris le nettoyage des objets de l'autre instance ; avec un compte dédié, c'est Mercator qui l'en empêche.

---

### Compatibilité Mercator

`owner_id` (Entité propriétaire) et `responsible_id` (Entité responsable) n'existent que dans **Mercator ≥ la version de décembre 2026** (migration `add_owner_responsible_entities`, qui renomme aussi `workstations.entity_id` en `owner_id` et `applications.entity_resp_id` / `databases.entity_resp_id` en `responsible_id`). Cette version recommandée est la seule où le responsable d'un objet est synchronisé sous forme d'Entité.

Le connecteur détecte la version **endpoint par endpoint**, sans requête supplémentaire, à partir des objets Mercator qu'il charge déjà : l'API Mercator renvoie toutes les colonnes de chaque objet.

| Mercator | Comportement |
|---|---|
| Récent (`owner_id` / `responsible_id` présents) | `owner_id` et `responsible_id` renseignés (voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) ; plus de `responsible` texte sur `peripherals` / `applications` |
| Ancien (clés absentes) | Comportement antérieur : `responsible` texte ← technicien (`users_id_tech`) sur `peripherals` / `applications`, technicien et groupes techniques dans `description` ; warning une fois par endpoint : `Mercator ne gère pas owner_id / responsible_id : mettez Mercator à jour` |
| Endpoint vide (rien à inspecter) | Résultat d'un autre endpoint du même run ; à défaut, version récente supposée (log info). L'API Mercator n'expose pas sa version. |

Cette compatibilité est **temporaire** et sera retirée dans une version ultérieure du connecteur (prévue en juin 2027, cf. CHANGELOG) : mettez Mercator à jour.

## Utilisation

### Synchronisation complète

```bash
php application glpi:sync
```

Lance la synchronisation de tous les types dans l'ordre recommandé (voir ci-dessous).

### Ordre d'exécution et dépendances

Certains types doivent être synchronisés avant d'autres pour que les liens et résolutions de FK fonctionnent correctement :

```
 0a. entities                   → crée les Entités Mercator depuis les entités GLPI (owner_id des types suivants) — GLPI_SYNC_ENTITIES
 0b. groups                     → crée les Entités Mercator depuis les groupes GLPI assignables (responsible_id) — GLPI_SYNC_GROUPS
 1. sites                       → crée les sites Mercator (racines des locations GLPI)
 2. locations                   → crée les buildings Mercator (building_id/site_id utilisés par les autres types)
 3. racks                       → crée les bays Mercator (bay_id résolu par network_devices/routers/physical_security_devices/storage_devices ci-dessous)
 4. applications                → crée le catalogue applicatif (nécessaire pour links et activity_links)
 5. appliances                  → crée les activities, ou des applications si GLPI_APPLIANCE_MERCATOR_ENDPOINT=applications (nécessaire pour activity_links ; exécuté après applications, cf. tag ext_refs {GLPI-Appliance})
 6. workstations                ┐
 7. peripherals                 │
 8. phones                      │
 9. network_devices             │ peuvent s'exécuter dans n'importe quel ordre
10. routers                     │ une fois que sites/locations/racks sont faits
11. wifi_terminals              │
12. physical_security_devices   │
13. storage_devices             │
14. logical_servers             │
15. physical_servers            ┘
16. links                       → lie les workstations ↔ applications (nécessite 4 et 6)
17. activity_links               → lie les activities ↔ applications (nécessite 4 et 5)
18. appliance_links              → lie les applications ↔ serveurs logiques / databases (nécessite 5 en mode applications, 14 et databases)
19. database_links               → lie les databases ↔ serveur logique hôte (nécessite databases et 14)
20. vm_links (GLPI_SYNC_VM_LINKS) → lie les serveurs logiques (VM) ↔ serveurs physiques hôtes (nécessite 14 et 15)
21. cluster_links               → lie les clusters ↔ serveurs logiques / physiques membres (nécessite clusters, 14 et 15 ; API v1 uniquement)
```

Cet ordre est appliqué automatiquement lors de la synchronisation complète (`php application glpi:sync`).

`entities` et `groups` passent en premier parce que tous les types suivants y résolvent leur `owner_id` / `responsible_id`. Un run partiel (`--type=workstations`) ne les resynchronise pas : il utilise les Entités Mercator déjà créées par un run précédent. `GLPI_SYNC_ENTITIES=false` / `GLPI_SYNC_GROUPS=false` les retire de la synchronisation complète ; un `--type=entities` explicite les exécute quand même.

`vm_links` n'est **pas** une valeur `--type` sélectionnable : contrairement aux autres étapes ci-dessus, c'est un service distinct (`VmLinkSyncService`), invoqué automatiquement par `GlpiSyncCommand` après la boucle des types, uniquement si `GLPI_SYNC_VM_LINKS=true` **et** que `logical_servers` et `physical_servers` ont tous les deux été synchronisés dans ce run (synchronisation complète, ou `--type=logical_servers --type=physical_servers` explicite). Dans les autres cas (ex. `--type=workstations` seul), l'étape est silencieusement ignorée (log info), sans erreur.

`certificates`, `clusters`, `databases`, `database_links` et `cluster_links` ne font **pas** partie de la synchronisation complète par défaut : ils ne sont exécutés que si on les demande explicitement via `--type=certificates` / `--type=clusters` / `--type=databases` / `--type=database_links` / `--type=cluster_links`.

### Synchronisation par type

```bash
php application glpi:sync --type=entities         # entités GLPI → Entités Mercator
php application glpi:sync --type=groups           # groupes GLPI assignables → Entités Mercator
php application glpi:sync --type=sites
php application glpi:sync --type=locations
php application glpi:sync --type=applications
php application glpi:sync --type=appliances
php application glpi:sync --type=workstations
php application glpi:sync --type=peripherals
php application glpi:sync --type=phones
php application glpi:sync --type=network_devices
php application glpi:sync --type=routers
php application glpi:sync --type=wifi_terminals
php application glpi:sync --type=physical_security_devices
php application glpi:sync --type=storage_devices
php application glpi:sync --type=racks
php application glpi:sync --type=logical_servers
php application glpi:sync --type=physical_servers
php application glpi:sync --type=certificates     # pas inclus dans la sync complète, opt-in
php application glpi:sync --type=clusters         # pas inclus dans la sync complète, opt-in
php application glpi:sync --type=databases        # pas inclus dans la sync complète, opt-in
php application glpi:sync --type=links            # liens workstation ↔ application
php application glpi:sync --type=activity_links   # liens activité ↔ application
php application glpi:sync --type=appliance_links  # liens application ↔ serveur logique (mode applications uniquement)
php application glpi:sync --type=database_links   # liens database ↔ serveur logique (pas inclus dans la sync complète, opt-in)
php application glpi:sync --type=cluster_links    # membres cluster ↔ serveurs logiques/physiques (pas inclus dans la sync complète, API v1 uniquement)
```

### Options disponibles

| Option | Défaut | Description |
|---|---|---|
| `--type=<type>` | tous les types | Type d'actif à synchroniser (répétable) |
| `--dry-run` | `false` | Simule la synchronisation sans écrire dans Mercator |
| `--entity=<id>` | valeur de `GLPI_ENTITY_ID` | Filtre sur une entité GLPI précise (récursif) |
| `--perimeter=<id>` | valeur de `MERCATOR_PERIMETER_ID` | Périmètre Mercator synchronisé : seuls ses objets sont réconciliés et nettoyés, les objets créés y sont rangés (voir [Périmètre Mercator](#périmètre-mercator)) |

### Exemples de commandes courantes

```bash
# Synchronisation complète en simulation (valider avant le premier run réel)
php application glpi:sync --dry-run

# Synchroniser uniquement les postes de travail de l'entité 3
php application glpi:sync --type=workstations --entity=3

# Synchroniser l'entité GLPI 3 dans le périmètre Mercator 2
php application glpi:sync --entity=3 --perimeter=2

# Synchroniser plusieurs types sans toucher aux autres
php application glpi:sync --type=workstations --type=applications

# Rafraîchir uniquement les liens (après ajout de logiciels dans GLPI)
php application glpi:sync --type=links --type=activity_links

# Vérifier que les équipements réseau sont bien mappés (simulation)
php application glpi:sync --dry-run --type=network_devices

# Synchroniser les serveurs logiques et physiques
php application glpi:sync --type=logical_servers --type=physical_servers

# Rafraîchir les liens VM ↔ serveur physique (GLPI_SYNC_VM_LINKS=true dans .env)
php application glpi:sync --type=logical_servers --type=physical_servers
```

---

## Types d'actifs synchronisés

### Tableau de correspondance GLPI → Mercator

| Option `--type` | Source GLPI | Endpoint Mercator | Nature |
|---|---|---|---|
| `entities` | `Entity` (entité configurée et descendantes) | `entities` (tag `{GLPI-Entity}<id>`) | référentiel |
| `groups` | `Group` (assignables, filtrés par `GLPI_GROUPS`) | `entities` (tag `{GLPI-Group}<id>`) | référentiel |
| `sites` | `Location` (racines, sans parent) | `sites` | actifs |
| `locations` | `Location` | `buildings` | actifs |
| `applications` | `Software` | `applications` | actifs |
| `appliances` | `Appliance` | `activities` (défaut) ou `applications` — cf. `GLPI_APPLIANCE_MERCATOR_ENDPOINT` | actifs |
| `workstations` | `Computer` (filtré par `GLPI_COMPUTER_TYPES_WORKSTATIONS`) | `workstations` | actifs |
| `peripherals` | `Peripheral` | `peripherals` | actifs |
| `phones` | `Phone` | `phones` | actifs |
| `network_devices` | `NetworkEquipment` (filtré par `GLPI_NETWORK_DEVICE_TYPES_SWITCHES` ; vide = tous les `NetworkEquipment` non repris par les filtres routers/wifi_terminals/physical_security_devices/storage_devices) | `physical-switches` | actifs |
| `routers` | `NetworkEquipment` (filtré par `GLPI_NETWORK_DEVICE_TYPES_ROUTERS`, opt-in) | `physical-routers` | actifs |
| `wifi_terminals` | `NetworkEquipment` (filtré par `GLPI_NETWORK_DEVICE_TYPES_WIFI_TERMINALS`, opt-in) | `wifi-terminals` | actifs |
| `physical_security_devices` | `NetworkEquipment` (filtré par `GLPI_NETWORK_DEVICE_TYPES_PHYSICAL_SECURITY_DEVICES`, opt-in) | `physical-security-devices` | actifs |
| `storage_devices` | `NetworkEquipment` (filtré par `GLPI_NETWORK_DEVICE_TYPES_STORAGE_DEVICES`, opt-in) | `storage-devices` | actifs |
| `racks` | `Rack` | `bays` | actifs |
| `logical_servers` | `Computer` (filtré par `GLPI_COMPUTER_TYPES_LOGICAL_SERVERS`) | `logical-servers` | actifs |
| `physical_servers` | `Computer` (filtré par `GLPI_COMPUTER_TYPES_PHYSICAL_SERVERS`) | `physical-servers` | actifs |
| `certificates` | `Certificate` (pas dans la sync complète par défaut) | `certificates` | actifs |
| `clusters` | `Cluster` (pas dans la sync complète par défaut) | `clusters` | actifs |
| `databases` | `Database` (pas dans la sync complète par défaut, filtrée par `GLPI_SYNC_ONLY_ACTIVE_DATABASES`) — `type` résolu via `DatabaseInstance.databaseinstancetypes_id` | `databases` | actifs |
| `links` | `Computer_SoftwareVersion` | pivot `workstation_application` | liens |
| `activity_links` | `Appliance_Item` (itemtype=Software) | pivot `activity_application` | liens |
| `appliance_links` | `Appliance_Item` (itemtype=Computer, Database) | `applications.logical_servers`, `applications.databases` | liens (mode `applications` uniquement) |
| `database_links` | `DatabaseInstance.itemtype`/`items_id` (hôte, itemtype=Computer uniquement, pas dans la sync complète par défaut) | `databases.logical_servers` | liens |
| `cluster_links` | `Item_Cluster` (itemtype=Computer uniquement, pas dans la sync complète par défaut, API v1 uniquement) | `clusters.logical_servers`, `clusters.physical_servers` | liens |

### Entités propriétaire et responsable

Les Entités Mercator (`entities`) sont alimentées par les **entités** et les **groupes** GLPI, puis référencées par les autres objets :

- `owner_id` (Entité propriétaire ou bénéficiaire) ← entité GLPI de l'objet (`entities_id`) → Entité taguée `{GLPI-Entity}<id>` ;
- `responsible_id` (Entité responsable de l'administration) ← groupe technique GLPI (`groups_id_tech`) → Entité taguée `{GLPI-Group}<id>`.

| Type | `owner_id` | `responsible_id` |
|---|---|---|
| `workstations`, `logical_servers`, `physical_servers` | oui | oui |
| `peripherals`, `phones` | oui | oui |
| `network_devices`, `routers`, `wifi_terminals`, `physical_security_devices`, `storage_devices` | oui | oui |
| `racks` (`bays`), `clusters`, `databases` | oui | oui |
| `applications` (Software), `appliances` en mode `applications` | oui | oui |
| `appliances` en mode `activities` | non | non : `responsible` reste en texte (technicien) |
| `sites`, `locations` (`buildings`) | oui (entité de la Location) | non : pas de groupe technique sur une Location |
| `certificates`, `domains` | non : pas de champ côté Mercator | |

Règles :

- **Résolution par tag uniquement**, jamais par nom : l'Entité doit avoir été créée par `entities` / `groups` (même run ou run précédent). Introuvable : la valeur envoyée est `null`, avec un warning (une fois par valeur) — l'Entité n'est jamais créée à la volée.
- **Clé toujours envoyée**, même `null`, pour que la suppression d'un groupe ou le déplacement d'un objet dans une autre entité GLPI soient répercutés. `GLPI_OWNER_SOURCE=none` / `GLPI_RESPONSIBLE_SOURCE=none` retirent la clé du payload : la valeur Mercator est alors laissée intacte.
- **Plusieurs groupes techniques** (GLPI 11) : le premier par id GLPI est retenu, les autres sont listés dans `description` (« Autres groupes techniques »).
- **Technicien** (`users_id_tech`) : il n'est plus envoyé dans `responsible` mais ajouté à `description` (« Technicien responsable »), pour ne pas lier l'objet à une personne. Exception : les bases de données, dont la description n'est pas synchronisée.
- **API v2** : seul le nom propre du groupe technique est exposé ; un nom porté par plusieurs groupes GLPI est ambigu et donne `responsible_id = null` (warning).
- **Périmètre** : seules les Entités du périmètre cible (`--perimeter`) sont utilisées.

### Détail des champs par type

#### Entités (`Entity` → `entities`, tag `{GLPI-Entity}<id>`)

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` (chemin complet `completename` si le nom est déjà pris par une autre entité GLPI, ou s'il fait moins de 3 caractères ; tronqué à 64 caractères) |
| `comment` | `description` |
| Adresse, code postal, ville, région, pays, site web, téléphone, fax, e-mail, SIRET | sérialisés dans `description` |
| `entities_id` (entité parente) | `parent_entity_id` (résolu par tag `{GLPI-Entity}`) |

> Les entités sont traitées par profondeur croissante (`level`) : un parent est toujours créé avant ses enfants. Avec `GLPI_ENTITY_ID` / `--entity`, seules l'entité configurée et ses descendantes sont synchronisées ; l'entité racine GLPI (id 0) l'est comme les autres si elle est dans ce périmètre.
>
> **Homonymes** : GLPI accepte deux entités de même nom dans des branches différentes, Mercator non (nom unique par périmètre). La seconde prend son chemin complet (`Racine > Filiale B > Comptabilité`), avec un warning.
>
> **Jamais de suppression** : une Entité Mercator peut être référencée par des objets d'autres sources ou saisis à la main, et sa suppression mettrait leurs `owner_id` / `responsible_id` à `null`. Une Entité dont l'entité GLPI a disparu est laissée en place et signalée (`entité GLPI disparue`) ; ce signalement est désactivé avec `--entity`, où une source absente peut simplement être hors périmètre. Le champ `type` n'est pas envoyé (vide à la création, une saisie manuelle n'est pas écrasée).

#### Groupes (`Group` → `entities`, tag `{GLPI-Group}<id>`)

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` (mêmes règles que les entités) |
| `comment` | `description` |
| `groups_id` (groupe parent) | `parent_entity_id` (résolu par tag `{GLPI-Group}` ; `null` si le parent n'est pas synchronisé) |

> Seuls les groupes **assignables** (`is_assign = 1`, « Peut être assigné » ; `maybe_assigned` en API v2 ≥ 2.3) sont synchronisés : ce sont eux qui peuvent être groupe technique d'un objet. `GLPI_GROUPS` restreint encore la liste (noms, chemins complets ou IDs).
>
> Un groupe et une entité GLPI **homonymes** sont réconciliés sur la **même** Entité Mercator (repli par nom), qui cumule les deux tags (`{GLPI-Entity}4|{GLPI-Group}7`) : c'est voulu. Les deux types ont des tags distincts, la réconciliation de l'un ignore donc les Entités de l'autre. Comme pour les entités, aucune Entité n'est supprimée (`groupe GLPI disparu`).

#### Sites (`Location` racine → `sites`)

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` |
| `comment` | `description` |
| Champs non mappés | sérialisés dans `description` |
| `entities_id` (entité GLPI) | `owner_id` (Entité Mercator taguée `{GLPI-Entity}<id>`, voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) |

> Seules les `Location` GLPI sans parent (`locations_id` vide ou `0`) deviennent un Site Mercator. Les `Location` (`buildings`) racines pointent vers le Site créé pour la même racine — **synchroniser `sites` avant `locations`.**

#### Bâtiments (`Location` → `buildings`)

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` |
| `comment` | `description` |
| `locations_id` (location parente) | `building_id` (résolution par nom) ; hérite aussi `site_id` du parent (ou du Site racine si la Location est elle-même une racine) |
| Champs non mappés (adresse, ville…) | sérialisés dans `description` |
| `entities_id` (entité GLPI) | `owner_id` (Entité Mercator taguée `{GLPI-Entity}<id>`, voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) |

> Les bâtiments créés ici servent de référence pour résoudre `building_id` et `site_id` dans tous les autres types d'actifs (workstations, physical-switches…). **Synchroniser `sites` puis `locations` en premier.**
>
> La hiérarchie des localisations GLPI (salle → bâtiment parent) est préservée via `building_id`. Les données géographiques n'ayant pas de champ dédié dans le modèle `buildings` Mercator (adresse, code postal, ville, pays, GPS) sont sérialisées dans `description`.

#### Logiciels (`Software` → `applications`)

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` + `product` |
| `comment` | `description` |
| `manufacturers_id` | `vendor` + `editor` |
| `softwarecategories_id` | `type` |
| `entities_id` (entité GLPI) | `owner_id` (Entité Mercator taguée `{GLPI-Entity}<id>`, voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) |
| `groups_id_tech` (groupe technique ; le premier par id GLPI s'il y en a plusieurs) | `responsible_id` (Entité Mercator taguée `{GLPI-Group}<id>`) ; les autres groupes vont dans `description` |
| `users_id_tech` (technicien) | `description` (« Technicien responsable ») |
| `date` | `install_date` |

> Le champ Mercator `applications.name` est limité à 64 caractères : un nom de logiciel GLPI plus long est automatiquement tronqué à 64 caractères avant envoi (évite un rejet HTTP 422 "max characters"). `product` conserve le nom GLPI complet, non tronqué. La troncature est journalisée en `LOG_LEVEL=debug`.
>
> Le catalogue applicatif doit exister avant de synchroniser `links` et `activity_links`. **Synchroniser `applications` avant ces deux types.**
>
> `GLPI_SOFTWARE_CATEGORIES` filtre les `Software` par `softwarecategories_id` (noms ou IDs, séparés par virgules) ; vide = toutes catégories acceptées.
>
> **Attention** : un logiciel importé automatiquement par un agent d'inventaire GLPI n'a en général **aucune catégorie assignée** (`softwarecategories_id` vide/0) — assigner une catégorie est une action manuelle dans GLPI. Si vous configurez `GLPI_SOFTWARE_CATEGORIES` alors qu'aucun logiciel n'a de catégorie renseignée côté GLPI, **tous les `Software` seront exclus** (`Filtre sous-type : N item(s) exclus, 0 conservé(s)` dans les logs). En `LOG_LEVEL=debug`, chaque exclusion liste la valeur `softwarecategories_id` reçue pour diagnostiquer. Laissez la variable vide si vos logiciels ne sont pas catégorisés dans GLPI.

#### Activités (`Appliance` → `activities`, par défaut)

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` |
| `comment` | `description` |
| `users_id_tech` | `responsible` (texte, inchangé : pas de `owner_id` / `responsible_id` sur les activités Mercator) |

#### Routage configurable des Appliances (`GLPI_APPLIANCE_MERCATOR_ENDPOINT`, issue #12)

Par défaut, les `Appliance` GLPI sont importées comme `activities` Mercator (table ci-dessus). Certains usages de GLPI utilisent plutôt les Appliances pour inventorier des **services numériques**, qui correspondent conceptuellement à des `applications` Mercator plutôt qu'à des activités. La variable d'environnement `GLPI_APPLIANCE_MERCATOR_ENDPOINT` permet de router les Appliances vers l'un ou l'autre endpoint :

```
GLPI_APPLIANCE_MERCATOR_ENDPOINT=activities    # défaut, comportement historique
GLPI_APPLIANCE_MERCATOR_ENDPOINT=applications  # Appliance → application Mercator
```

Toute autre valeur est ignorée (warning journalisé) et retombe sur `activities` — le connecteur ne plante jamais sur une erreur de configuration.

En mode `applications`, le payload mappé est :

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` (tronqué à 64 caractères, cf. troncature `Software` ci-dessus) |
| `comment` | `description` |
| `appliancetypes_id` | `type` |
| `entities_id` (entité GLPI) | `owner_id` (Entité Mercator taguée `{GLPI-Entity}<id>`, voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) |
| `groups_id_tech` (groupe technique ; le premier par id GLPI s'il y en a plusieurs) | `responsible_id` (Entité Mercator taguée `{GLPI-Group}<id>`) ; les autres groupes vont dans `description` |
| `users_id_tech` (technicien) | `description` (« Technicien responsable ») |
| `_infocoms.use_date` | `install_date` (date de mise en service) |

`vendor` et `editor` ne sont **pas** mappés : l'itemtype GLPI `Appliance` n'a pas de champ `manufacturers_id` (contrairement à `Software`).

La date de mise en service vient de l'onglet Infocom de l'Appliance (issue #19), récupéré item par item (un appel API supplémentaire par Appliance, uniquement en mode `applications`). Mercator `applications` n'ayant ni date de fin de garantie ni date de fin de vie, seule la mise en service est reprise. En mode `activities`, aucune date n'est synchronisée : une activité Mercator n'a pas de champ de date.

> **Réconciliation `ext_refs` et cohabitation avec les `Software`** : si `applications` reçoit à la fois des `Software` (sync `applications`) et des `Appliance` (sync `appliances` en mode `applications`), les deux syncs doivent utiliser des tags `ext_refs` distincts pour éviter toute collision d'id entre itemtypes GLPI différents et tout nettoyage d'orphelins croisé. Le connecteur tague donc les Appliance importées `{GLPI-Appliance}<id>` (au lieu de `{GLPI}<id>` utilisé par les Software et par le mode `activities`) ; chaque sync ignore silencieusement (log debug) les items Mercator tagués par l'autre. **Cela ne dispense pas d'un risque résiduel** : le nom Mercator (`applications.name`) reste unique, et une Appliance et un Software homonymes seront réconciliés sur **le même enregistrement** Mercator via le repli par nom (comportement documenté, pas un bug — cf. « Doublons de nom au sein d'un même run » plus haut). Si ce n'est pas souhaité, nommez différemment vos Appliances et vos Software dans GLPI.

#### Postes de travail / serveurs logiques / serveurs physiques (`Computer` → `workstations` / `logical-servers` / `physical-servers`)

`LogicalServerMapper` et `PhysicalServerMapper` délèguent entièrement à `WorkstationMapper` — seul le filtre de sous-type (`GLPI_COMPUTER_TYPES_*`) et l'endpoint Mercator changent.

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` |
| `comment` | `description` |
| `computertypes_id` | `type` |
| `manufacturers_id` | `manufacturer` |
| `computermodels_id` | `model` |
| `serial` | `serial_number` |
| `operatingsystems_id` | `operating_system` |
| `states_id` | `status` |
| `users_id` | `other_user` |
| `locations_id` | `building_id` + `site_id` (résolution par nom) |
| Premier port IPv4 | `address_ip` |
| Premier port MAC | `mac_address` |
| Type de port (Ethernet/Wifi) | `network_port_type` |
| `ram` | `memory` (formaté en Go ou Mo) |
| Premier CPU (`_devices`) | `cpu` |
| Somme des disques | `disk` |
| `date_last_boot` | `last_inventory_date` |
| `_infocoms.buy_date` | `purchase_date` |
| `_infocoms.use_date` | `install_date` (date de mise en service) |
| `_infocoms.warranty_date` | `warranty_start_date` |
| `_infocoms.warranty_date` + `warranty_duration` | `warranty_end_date` (calculée comme GLPI : début + durée en mois ; rien pour une garantie à vie) |
| `_infocoms.warranty_duration` | `warranty_period` (formaté en mois, `-1` → « À vie ») |
| `_infocoms.warranty_info` | `warranty` |
| `_infocoms.decommission_date` | `end_of_life_date` (date de réforme) |
| `_infocoms.value` | `fin_value` |
| `"GLPI"` | `update_source` |
| `entities_id` (entité GLPI) | `owner_id` (Entité Mercator taguée `{GLPI-Entity}<id>`, voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) |
| `groups_id_tech` (groupe technique ; le premier par id GLPI s'il y en a plusieurs) | `responsible_id` (Entité Mercator taguée `{GLPI-Group}<id>`) ; les autres groupes vont dans `description` |
| `users_id_tech` (technicien) | `description` (« Technicien responsable ») |

> **Infocom (issue #19)** : les dates de cycle de vie (mise en service, fin de garantie, réforme) sont lues dans l'onglet « Informations financières et administratives » de chaque actif. `with_infocoms` n'étant pas fiable sur les requêtes de collection, l'Infocom est récupéré item par item (un appel API supplémentaire par équipement). Infocom ne stocke pas de date de fin de garantie : elle est calculée comme dans GLPI (`warranty_date` + `warranty_duration` mois). Une date absente côté GLPI n'est jamais envoyée, pour ne pas écraser une saisie manuelle dans Mercator. Ces champs nécessitent Mercator ≥ la version qui ajoute le bloc « Cycle de vie » aux équipements.

#### Équipements réseau — switches (`NetworkEquipment` → `physical-switches`)

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` |
| `comment` | `description` |
| `networkequipmenttypes_id` | `type` |
| `manufacturers_id` | `manufacturer` |
| `networkequipmentmodels_id` | `model` |
| `serial` | `serial_number` |
| `locations_id` | `building_id` + `site_id` (résolution par nom) |
| Rack GLPI (relation `Item_Rack`) | `bay_id` (résolu via la bay Mercator déjà synchronisée) |
| `_infocoms.use_date` | `install_date` (date de mise en service) |
| `_infocoms.warranty_date` + `warranty_duration` | `warranty_end_date` (calculée comme GLPI) |
| `_infocoms.decommission_date` | `end_of_life_date` (date de réforme) |
| Champs non mappés (statut…) | sérialisés dans `description` |
| `entities_id` (entité GLPI) | `owner_id` (Entité Mercator taguée `{GLPI-Entity}<id>`, voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) |
| `groups_id_tech` (groupe technique ; le premier par id GLPI s'il y en a plusieurs) | `responsible_id` (Entité Mercator taguée `{GLPI-Group}<id>`) ; les autres groupes vont dans `description` |
| `users_id_tech` (technicien) | `description` (« Technicien responsable ») |

#### Équipements réseau — routeurs (`NetworkEquipment` → `physical-routers`)

Filtré par `GLPI_NETWORK_DEVICE_TYPES_ROUTERS` (opt-in, vide = aucun équipement synchronisé).

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` |
| `comment` | `description` |
| `networkequipmenttypes_id` | `type` |
| `manufacturers_id` | `manufacturer` |
| `networkequipmentmodels_id` | `model` |
| `serial` | `serial_number` |
| `locations_id` | `building_id` + `site_id` (résolution par nom) |
| Rack GLPI (relation `Item_Rack`) | `bay_id` (résolu via la bay Mercator déjà synchronisée) |
| `_infocoms.use_date` | `install_date` (date de mise en service) |
| `_infocoms.warranty_date` + `warranty_duration` | `warranty_end_date` (calculée comme GLPI) |
| `_infocoms.decommission_date` | `end_of_life_date` (date de réforme) |
| `entities_id` (entité GLPI) | `owner_id` (Entité Mercator taguée `{GLPI-Entity}<id>`, voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) |
| `groups_id_tech` (groupe technique ; le premier par id GLPI s'il y en a plusieurs) | `responsible_id` (Entité Mercator taguée `{GLPI-Group}<id>`) ; les autres groupes vont dans `description` |
| `users_id_tech` (technicien) | `description` (« Technicien responsable ») |

#### Équipements réseau — bornes Wifi (`NetworkEquipment` → `wifi-terminals`)

Filtré par `GLPI_NETWORK_DEVICE_TYPES_WIFI_TERMINALS` (opt-in, vide = aucun équipement synchronisé).

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` |
| `comment` | `description` |
| `networkequipmenttypes_id` | `type` |
| `manufacturers_id` | `vendor` |
| `networkequipmentmodels_id` | `product` |
| `serial` | `serial_number` |
| `locations_id` | `building_id` + `site_id` (résolution par nom) |
| Premier port IPv4 | `address_ip` |
| `_infocoms.use_date` | `install_date` (date de mise en service) |
| `_infocoms.warranty_date` + `warranty_duration` | `warranty_end_date` (calculée comme GLPI) |
| `_infocoms.decommission_date` | `end_of_life_date` (date de réforme) |
| `entities_id` (entité GLPI) | `owner_id` (Entité Mercator taguée `{GLPI-Entity}<id>`, voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) |
| `groups_id_tech` (groupe technique ; le premier par id GLPI s'il y en a plusieurs) | `responsible_id` (Entité Mercator taguée `{GLPI-Group}<id>`) ; les autres groupes vont dans `description` |
| `users_id_tech` (technicien) | `description` (« Technicien responsable ») |

#### Équipements réseau — dispositifs de sécurité physique (`NetworkEquipment` → `physical-security-devices`)

Filtré par `GLPI_NETWORK_DEVICE_TYPES_PHYSICAL_SECURITY_DEVICES` (opt-in, vide = aucun équipement synchronisé).

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` |
| `comment` | `description` |
| `networkequipmenttypes_id` | `type` |
| `manufacturers_id` | `manufacturer` |
| `networkequipmentmodels_id` | `model` |
| `serial` | `serial_number` |
| `locations_id` | `building_id` + `site_id` (résolution par nom) |
| Rack GLPI (relation `Item_Rack`) | `bay_id` (résolu via la bay Mercator déjà synchronisée) |
| Premier port IPv4 | `address_ip` |
| `_infocoms.use_date` | `install_date` (date de mise en service) |
| `_infocoms.warranty_date` + `warranty_duration` | `warranty_end_date` (calculée comme GLPI) |
| `_infocoms.decommission_date` | `end_of_life_date` (date de réforme) |
| `entities_id` (entité GLPI) | `owner_id` (Entité Mercator taguée `{GLPI-Entity}<id>`, voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) |
| `groups_id_tech` (groupe technique ; le premier par id GLPI s'il y en a plusieurs) | `responsible_id` (Entité Mercator taguée `{GLPI-Group}<id>`) ; les autres groupes vont dans `description` |
| `users_id_tech` (technicien) | `description` (« Technicien responsable ») |

#### Équipements réseau — dispositifs de stockage (`NetworkEquipment` → `storage-devices`)

Filtré par `GLPI_NETWORK_DEVICE_TYPES_STORAGE_DEVICES` (opt-in, vide = aucun équipement synchronisé).

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` |
| `comment` | `description` |
| `networkequipmenttypes_id` | `type` |
| `manufacturers_id` | `manufacturer` |
| `networkequipmentmodels_id` | `model` |
| `serial` | `serial_number` |
| `locations_id` | `building_id` + `site_id` (résolution par nom) |
| Rack GLPI (relation `Item_Rack`) | `bay_id` (résolu via la bay Mercator déjà synchronisée) |
| Premier port IPv4 | `address_ip` |
| `_infocoms.use_date` | `install_date` (date de mise en service) |
| `_infocoms.warranty_date` + `warranty_duration` | `warranty_end_date` (calculée comme GLPI) |
| `_infocoms.decommission_date` | `end_of_life_date` (date de réforme) |
| `entities_id` (entité GLPI) | `owner_id` (Entité Mercator taguée `{GLPI-Entity}<id>`, voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) |
| `groups_id_tech` (groupe technique ; le premier par id GLPI s'il y en a plusieurs) | `responsible_id` (Entité Mercator taguée `{GLPI-Group}<id>`) ; les autres groupes vont dans `description` |
| `users_id_tech` (technicien) | `description` (« Technicien responsable ») |

#### Baies (`Rack` → `bays`)

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` |
| `comment` | `description` |
| `locations_id` | `building_id` + `site_id` (résolution par nom) |
| `entities_id` (entité GLPI) | `owner_id` (Entité Mercator taguée `{GLPI-Entity}<id>`, voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) |
| `groups_id_tech` (groupe technique ; le premier par id GLPI s'il y en a plusieurs) | `responsible_id` (Entité Mercator taguée `{GLPI-Group}<id>`) ; les autres groupes vont dans `description` |
| `users_id_tech` (technicien) | `description` (« Technicien responsable ») |

#### Certificats (`Certificate` → `certificates`)

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` |
| `comment` | `description` |
| `certificatetypes_id` | `type` |
| `states_id` | `status` |
| `date_expiration` | `expiration_date` |
| `"GLPI"` | `update_source` |

#### Clusters (`Cluster` → `clusters`)

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` |
| `comment` | `description` |
| `clustertypes_id` | `type` |
| `states_id` | `status` |
| `"GLPI"` | `update_source` |
| `entities_id` (entité GLPI) | `owner_id` (Entité Mercator taguée `{GLPI-Entity}<id>`, voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) |
| `groups_id_tech` (groupe technique ; le premier par id GLPI s'il y en a plusieurs) | `responsible_id` (Entité Mercator taguée `{GLPI-Group}<id>`) ; les autres groupes vont dans `description` |
| `users_id_tech` (technicien) | `description` (« Technicien responsable ») |

#### Bases de données (`Database` → `databases`)

| Champ GLPI | Champ Mercator |
|---|---|
| `name` | `name` |
| `DatabaseInstance.databaseinstancetypes_id` (via `databaseinstances_id`) | `type` |
| Infocom de la `Database` : `use_date`, à défaut celui de sa `DatabaseInstance` | `install_date` |
| `"GLPI"` | `update_source` |
| `entities_id` (entité GLPI) | `owner_id` (Entité Mercator taguée `{GLPI-Entity}<id>`, voir [Entités propriétaire et responsable](#entités-propriétaire-et-responsable)) |
| `groups_id_tech` (groupe technique ; le premier par id GLPI s'il y en a plusieurs) | `responsible_id` (Entité Mercator taguée `{GLPI-Group}<id>`) ; les autres groupes vont dans `description` |

Une `Database` GLPI ne porte pas directement son type de technologie (MariaDB, PostgreSQL, Oracle…) : celui-ci vit sur la `DatabaseInstance` parente, pointée par `databaseinstances_id`. Le connecteur résout ce type pour toutes les bases en un aller-retour supplémentaire (`DatabaseInstance` avec `expand_dropdowns=1`, puis jointure avec `Database` en `expand_dropdowns=0` pour garder `databaseinstances_id` numérique, cf. issue #8) et l'injecte dans le mapper via `SupportsDatabaseInstanceResolution`.

**Date de mise en service (issue #19)** : une `Database` GLPI a son propre onglet « Gestion » (Infocom), distinct de celui de son instance — une base peut être mise en service bien après son instance. La date de la base est prioritaire ; celle de la `DatabaseInstance` parente ne sert que de repli quand la base n'en a pas. Un appel `with_infocoms` par base, plus un par instance référencée (dédupliqué). En API v2, l'Infocom de ces deux itemtypes (servis sous `/Management/…`, sans sous-route `Infocom`) est lu via GraphQL : le scope `graphql` est nécessaire, sinon la date n'est pas synchronisée (warning unique).

Si le type ne peut pas être résolu (base sans instance, instance sans type), le champ `type` est **omis** du payload — jamais envoyé à `null`/`''` — afin de ne pas écraser une valeur déjà présente côté Mercator.

Filtrage opt-in par `GLPI_SYNC_ONLY_ACTIVE_DATABASES` (cf. [Filtrage des actifs](#filtrage-des-actifs)). Pas dans la sync complète par défaut : `--type=databases`.

#### Liens workstation ↔ application (`links`)

Pour chaque poste de travail présent dans Mercator, récupère individuellement ses logiciels installés depuis GLPI (`with_softwares=1`, `expand_dropdowns=0` — l'id numérique du logiciel est requis pour le matching `ext_refs`) et met à jour le pivot `workstation_application`.

Source GLPI : `Computer._softwares[].softwares_id`. La correspondance Computer ↔ workstation et logiciel ↔ application se fait via `ext_refs` (`{GLPI}<id>`) en priorité, nom (lowercase, trim) en repli pour les objets pas encore tagués (cf. « Réconciliation des liens » plus haut).

#### Liens activité ↔ application (`activity_links`)

Pour chaque appliance présente dans Mercator en tant qu'activité, récupère individuellement ses logiciels liés depuis GLPI via le sous-endpoint `Appliance/{id}/Appliance_Item` et met à jour le pivot `activity_application` côté application.

Source GLPI : pivot `Appliance_Item` filtré sur `itemtype=Software` (logiciels directement rattachés à l'appliance dans GLPI). La correspondance appliance ↔ activité et Software ↔ application se fait via `ext_refs` (`{GLPI}<id>`) en priorité, nom en repli (cf. « Réconciliation des liens » plus haut) — le repli par nom nécessite un appel GLPI complémentaire (`getItem`), le pivot ne portant jamais le nom de l'item lié.

> **Historique** : les premières versions de `activity_links`/`appliance_links` s'appuyaient sur un paramètre `with_items=1` supposé renvoyer les items liés dans une clé `_items` du détail Appliance. Ce paramètre n'existe pas dans l'API REST GLPI (seuls `with_softwares`, `with_devices`, `with_disks`, `with_networkports`, `with_infocoms`… sont reconnus) : `_items` n'était donc jamais renseigné, et aucun lien n'était jamais importé, silencieusement (aucune erreur, juste 0 lien). Le sous-endpoint `Appliance_Item` est la seule façon fiable d'obtenir les items liés à une Appliance.

**Prérequis** : `applications` et `appliances` doivent avoir été synchronisés au préalable.

**Résolution de la localisation** : le champ `locations_id` GLPI (nom de bâtiment ou salle) est mis en correspondance par nom (insensible à la casse) avec les bâtiments Mercator. Si le nom correspond, `building_id` et `site_id` sont renseignés automatiquement. Il est donc recommandé de synchroniser `locations` en premier.

#### Liens application ↔ serveur logique / database (`appliance_links`)

Pour chaque Appliance GLPI ayant une application Mercator correspondante (`GLPI_APPLIANCE_MERCATOR_ENDPOINT=applications`), récupère individuellement ses éléments liés depuis GLPI via le sous-endpoint `Appliance/{id}/Appliance_Item` et met à jour, en un seul `PUT`, les champs `logical_servers` (`Computer` liés) et `databases` (`Database` liées) de l'application.

Source GLPI : pivot `Appliance_Item` filtré sur `itemtype=Computer` (ordinateurs directement rattachés à l'appliance dans GLPI). La correspondance appliance ↔ application se fait via `ext_refs` (`{GLPI-Appliance}<id>`, tag propre au mode `applications` — cf. `SupportsCustomExtRefsTag`) en priorité, nom en repli ; la correspondance Computer ↔ serveur logique via `ext_refs` (`{GLPI}<id>`) en priorité, nom en repli (repli nécessitant un appel GLPI complémentaire, cf. note sur `activity_links` ci-dessus).

**Bases de données** (cf. issue #17) : les `Database` rattachées directement à l'Appliance (onglet « Éléments liés » → Base de données) sont liées à l'application. Seule la base elle-même est prise en compte, pas la `DatabaseInstance` : une instance peut héberger plusieurs bases utilisées par des applications différentes. La correspondance Database ↔ database Mercator suit les mêmes règles que `database_links` : `ext_refs` (`{GLPI}<id>`) en priorité, repli par nom réservé aux noms GLPI non homonymes et aux enregistrements Mercator non tagués (les bases homonymes, suffixées par leur hôte côté Mercator, se résolvent par `ext_refs`), et filtre `GLPI_SYNC_ONLY_ACTIVE_DATABASES` respecté. Les collections `Database` (GLPI) et `databases` (Mercator) ne sont chargées que si au moins une Appliance a une base liée. `databases` ne faisant pas partie de la synchronisation complète par défaut, lancer `php application glpi:sync --type=databases --type=appliance_links` pour que les bases existent dans Mercator avant d'être liées.

**Prérequis** :
- `GLPI_APPLIANCE_MERCATOR_ENDPOINT=applications` — en mode `activities` (défaut), `appliance_links` n'a rien à lier et journalise un simple warning, sans erreur.
- `appliances` et `applications` doivent avoir été synchronisés au préalable (catalogue applicatif issu des Appliances).
- `databases` doit avoir été synchronisé au préalable pour les liens application ↔ database ; sinon les `Database` liées sont simplement ignorées (log debug).
- `logical_servers` doit avoir été synchronisé au préalable : seuls les `Computer` déjà présents comme serveur logique Mercator (routés via `GLPI_COMPUTER_TYPES_LOGICAL_SERVERS`) sont liés. Un `Computer` lié à l'Appliance mais non retenu par ce filtre (ex. simple poste de travail) est ignoré silencieusement (log debug), sans compter comme erreur.

**Remplacement, pas fusion** : les tableaux `logical_servers` et `databases` envoyés à chaque exécution **remplacent** la liste des serveurs logiques / bases liés à l'application. Chacun n'est envoyé que s'il contient au moins un lien résolu : une relation sans aucun élément résolu côté GLPI est laissée intacte dans Mercator. Comportement standard des champs de relation Mercator, identique à `activities`/`applications` sur `links`/`activity_links` : un `Computer` ou une `Database` retiré de l'Appliance côté GLPI est délié à la synchronisation suivante, tant qu'il reste au moins un autre élément du même type.

#### Liens database ↔ serveur logique (`database_links`)

Pour chaque `Database` GLPI ayant une database Mercator correspondante, résout sa `DatabaseInstance` parente (via `databaseinstances_id`) puis l'hôte de cette instance (`itemtype`/`items_id`), et met à jour le champ `logical_servers` du pivot côté database.

Source GLPI : `Database.databaseinstances_id → DatabaseInstance.itemtype/items_id`. La correspondance database ↔ database Mercator et Computer (hôte) ↔ serveur logique se fait via `ext_refs` (`{GLPI}<id>`) en priorité, nom en repli (repli nécessitant un appel GLPI complémentaire pour l'hôte, cf. note sur `activity_links` plus haut).

> **`itemtype`/`items_id` résolus via `getItem`, pas `getItems`** : la collection `DatabaseInstance` (`getItems`) ne renvoie que les champs d'affichage par défaut de cet itemtype dans GLPI — `itemtype`/`items_id` (la référence polymorphe vers l'hôte) n'en font pas partie et sont silencieusement absents de la réponse (`itemtype` ne vaut alors jamais `Computer`, aucune base n'est jamais liée). Chaque `DatabaseInstance` réellement référencée par une `Database` est donc résolue individuellement via `getItem('DatabaseInstance', id)` (enregistrement brut complet), dédupliqué par instance — la collection GLPI est connue pour omettre ainsi des champs non affichés par défaut (même constat que pour `with_networkports`/`with_disks`… sur `Computer`, cf. section Postes de travail plus haut).

**Limitation — hôtes serveur physique non supportés** : `App\Models\Database` (Mercator) n'expose qu'un pivot `logicalServers()`, pas de pivot vers `physical-servers`. Une `DatabaseInstance` dont l'hôte (`itemtype`) n'est pas `Computer`, ou dont le `Computer` hôte a été synchronisé comme serveur **physique** plutôt que logique, est ignorée (log debug), sans compter comme erreur.

**Prérequis** :
- `databases` doit avoir été synchronisé au préalable (catalogue de databases Mercator taguées `{GLPI}`).
- `logical_servers` doit avoir été synchronisé au préalable : seul un `Computer` hôte déjà présent comme serveur logique Mercator est lié.

**Remplacement par base individuelle, pas de nettoyage global** : à chaque exécution, seules les bases dont l'hôte se résout sont réécrites (`logical_servers` remplace la liste existante pour cette base, comme `appliance_links`) — contrairement à `vm_links`, il n'y a **pas** de passage de nettoyage sur l'ensemble des bases taguées `{GLPI}` : si l'hôte d'une base cesse de se résoudre, un lien déjà écrit à une exécution précédente n'est **pas** retiré.

Pas dans la sync complète par défaut (opt-in, comme `databases`) :

```bash
php application glpi:sync --type=databases --type=database_links
```

#### Membres des clusters (`cluster_links`)

Cf. issue #23. Les `Computer` rattachés à un `Cluster` GLPI (onglet « Éléments » du cluster, pivot `Item_Cluster`) deviennent les serveurs logiques et/ou physiques du cluster Mercator correspondant. Un `Computer` étant routé vers `logical-servers` ou `physical-servers` selon son `computertypes_id`, il est cherché dans les deux. La correspondance cluster ↔ cluster Mercator et `Computer` ↔ serveur se fait **uniquement** via `ext_refs` (`{GLPI}<id>`), sans repli par nom.

Le pivot `Item_Cluster` est chargé en un seul appel (pas de requête par cluster), sans restriction d'entité de session (la table `glpi_items_clusters` n'a pas de colonne d'entité, cf. `vm_links`) : les lignes sont recoupées avec les clusters Mercator, eux issus de la synchronisation filtrée par entité.

**Limitations** :
- **API v1 uniquement** : l'API v2 de GLPI (11, 12) n'expose pas `Item_Cluster`, ni en REST ni en GraphQL. Avec `GLPI_API_VERSION=v2`, l'étape échoue avec un message explicite, sans rien modifier.
- **Membres équipements réseau non supportés** : les `NetworkEquipment` (switches, routeurs) membres d'un cluster sont ignorés (comptage journalisé au niveau `info`), le cluster Mercator n'ayant pas de relation vers les switches et routeurs physiques.

**Remplacement et nettoyage** : pour chaque cluster Mercator tagué `{GLPI}`, les listes `logical_servers` et `physical_servers` envoyées **remplacent** les membres existants ; un cluster tagué sans membre résolu est vidé (comme `vm_links`). Un serveur ajouté à la main à un cluster tagué est donc retiré à la synchronisation suivante. Les clusters Mercator non tagués ne sont jamais modifiés, et le champ `routers` n'est pas envoyé (routeurs logiques saisis dans Mercator conservés).

**Prérequis** : `clusters`, `logical_servers` et `physical_servers` synchronisés au préalable.

```bash
php application glpi:sync --type=clusters --type=logical_servers --type=physical_servers --type=cluster_links
```

#### Liens serveur logique (VM) ↔ serveur physique (`GLPI_SYNC_VM_LINKS`)

GLPI permet de rattacher une machine virtuelle à l'hyperviseur (Computer physique) qui l'héberge (table `glpi_itemvirtualmachines`, onglet "Virtualisation" d'un Computer). Cette fonctionnalité **opt-in** (désactivée par défaut) importe ces liens vers le pivot `logical_server_physical_server` de Mercator.

```ini
GLPI_SYNC_VM_LINKS=true
```

Contrairement à `links`/`activity_links`/`appliance_links`, ce n'est **pas** une valeur `--type` : le service `VmLinkSyncService` est invoqué automatiquement par `glpi:sync` après les types `logical_servers`/`physical_servers`, uniquement si les deux ont été synchronisés dans le run courant (voir [Ordre d'exécution et dépendances](#ordre-dexécution-et-dépendances)).

**Fonctionnement** :
1. Les entrées VM de tous les Computer sont récupérées en **un seul appel** sur la collection complète — `ItemVirtualMachine` en **GLPI 11**, `ComputerVirtualMachine` en **GLPI 10** (le connecteur tente d'abord `ItemVirtualMachine` et retombe sur `ComputerVirtualMachine` en cas d'échec HTTP), puis indexées côté connecteur par Computer hôte. On évite volontairement la route sous-item `/Computer/{id}/…` (une requête par hôte) pour éviter le N+1. Les entrées marquées supprimées (`is_deleted=1`) sont ignorées.
2. Cet appel est effectué avec la restriction d'entité de session **temporairement levée**, puis restaurée juste après. Sur GLPI 10.0.20 (confirmé, issue #15), la table `glpi_computervirtualmachines` n'a pas de colonne `is_recursive` : dès qu'une entité active restreinte est définie sur la session (`GLPI_ENTITY_ID` ou `--entity`), GLPI tente d'y filtrer dessus et l'appel échoue avec une erreur SQL (`Unknown column 'glpi_computervirtualmachines.is_recursive'`, renvoyée par l'API comme un générique `ERROR_UNKNOWN`/HTTP 500) — un bug GLPI côté serveur, indépendant des paramètres envoyés par le connecteur. Lever temporairement la restriction contourne ce bug sans risque de fuite inter-entités : les entrées VM sont de toute façon recoupées avec les `Computer` hôtes/serveurs logiques, eux correctement filtrés par entité.
3. Chaque entrée VM est mise en correspondance avec un `Computer` routé vers `logical-servers` (`GLPI_COMPUTER_TYPES_LOGICAL_SERVERS`) : par **uuid** en priorité (en tenant compte d'une éventuelle inversion d'endianness des 3 premiers groupes de l'uuid, un écart connu selon l'hyperviseur — GLPI lui-même gère les deux variantes), puis par **nom** (insensible à la casse) en repli. Si plusieurs `Computer` candidats partagent le même nom sans qu'aucun n'ait matché par uuid, aucune liaison n'est faite pour cette VM (ambiguïté journalisée en warning).
4. Les deux côtés sont ensuite résolus vers leurs enregistrements Mercator via `ext_refs` (`{GLPI}<id>`), puis `PUT logical-servers/{id}` avec `physical_servers: [...]` (IDs Mercator des serveurs physiques hôtes).

**Prérequis** : `logical_servers` et `physical_servers` doivent avoir été synchronisés au préalable (les deux filtres `GLPI_COMPUTER_TYPES_*` correspondants doivent être configurés). Une VM qui existe dans GLPI mais n'est pas un `Computer` routé vers `logical-servers` (ex. simple poste de travail) n'est jamais liée.

Si ni `ItemVirtualMachine` ni `ComputerVirtualMachine` ne sont accessibles (erreur HTTP sur les deux), la synchronisation `vm_links` échoue entièrement pour ce run (erreur journalisée dans le résumé) — les autres types (`logical_servers`, `physical_servers`, etc.) ne sont pas affectés.

> **Remplacement, pas fusion** : `physical_servers` **remplace** la liste des serveurs physiques hôtes à chaque exécution — un lien ajouté manuellement dans Mercator sur un serveur logique déjà synchronisé (tagué `{GLPI}`) sera **écrasé** au run suivant si la fonctionnalité est active. Un serveur logique Mercator qui n'a pas encore été tagué `{GLPI}` (jamais synchronisé par ce connecteur) n'est en revanche jamais modifié.
>
> Un serveur logique tagué `{GLPI}` pour lequel aucun hôte n'est (plus) résolu reçoit `physical_servers: []` (nettoyage des liens obsolètes, ex. VM migrée ou débranchée dans GLPI).

---

## Filtrage des actifs

### Par entité GLPI

Pour synchroniser uniquement les actifs d'une entité GLPI précise, renseignez son ID. L'ID est visible dans **Administration → Entités** dans GLPI.

```bash
# Via option CLI (priorité absolue sur .env)
php application glpi:sync --entity=3

# Via .env (appliqué à toutes les exécutions)
GLPI_ENTITY_ID=3
```

Le filtrage est **récursif** : les sous-entités sont également incluses (`is_recursive=1`).

### Par statut

Permet de n'importer que les actifs dans des états précis (ex : exclure les actifs "Mis au rebut").

Les valeurs peuvent être des **noms de statuts** (tels qu'ils apparaissent dans GLPI avec dropdowns expandés) ou des **IDs numériques**.

```ini
# Accepter uniquement les actifs en production et en stock
GLPI_ALLOWED_STATES=En production,En stock

# Surcharger pour les ordinateurs seulement (prioritaire sur GLPI_ALLOWED_STATES)
GLPI_ALLOWED_STATES_COMPUTERS=En production

# Laisser vide pour désactiver le filtre sur les téléphones
GLPI_ALLOWED_STATES_PHONES=
```

**Priorité** : la config spécifique au type (`GLPI_ALLOWED_STATES_COMPUTERS`) est prioritaire sur la config globale (`GLPI_ALLOWED_STATES`). Si les deux sont vides, aucun filtrage n'est appliqué (tous les statuts sont acceptés).

> **Itemtypes sans statut** : `Location`, `Domain` et `Software` ne possèdent pas d'attribut `states_id` dans GLPI (pour les `Software`, le statut existe au niveau `SoftwareVersion`, non synchronisé). Le filtre statut est donc ignoré pour ces types — un avertissement est journalisé si `GLPI_ALLOWED_STATES` (ou une variante spécifique) est configuré alors qu'il ne peut pas s'appliquer. Pour filtrer les `Software`, utilisez `GLPI_SOFTWARE_CATEGORIES` (filtrage par `softwarecategories_id`, noms ou IDs).

### Par sous-type (Computer)

Dans GLPI, le type `Computer` regroupe des actifs hétérogènes (postes de travail, laptops, serveurs physiques, VMs…). Ce filtrage permet de router chaque sous-type vers le bon endpoint Mercator.

Les valeurs peuvent être des **noms de types** (tels qu'ils apparaissent dans GLPI) ou des **IDs numériques**.

```ini
# Postes de travail et laptops → workstations
GLPI_COMPUTER_TYPES_WORKSTATIONS=Poste de travail,Laptop

# VMs et conteneurs → logical-servers
GLPI_COMPUTER_TYPES_LOGICAL_SERVERS=Machine virtuelle,Conteneur

# Serveurs physiques → physical-servers
GLPI_COMPUTER_TYPES_PHYSICAL_SERVERS=Serveur physique
```

> **Important** : `GLPI_COMPUTER_TYPES_WORKSTATIONS` vide = tous les `Computer` vont dans `workstations` (rétrocompatible). En revanche, `GLPI_COMPUTER_TYPES_LOGICAL_SERVERS` et `GLPI_COMPUTER_TYPES_PHYSICAL_SERVERS` vides = **désactivé** (opt-in explicite requis).

**Combinaison des filtres :**

```bash
# Synchroniser uniquement les serveurs physiques en production de l'entité 1
php application glpi:sync \
  --type=physical_servers \
  --entity=1
```

```ini
# .env correspondant
GLPI_COMPUTER_TYPES_PHYSICAL_SERVERS=Serveur physique
GLPI_ALLOWED_STATES_COMPUTERS=En production
GLPI_ENTITY_ID=1
```

### Par sous-type (NetworkEquipment)

De façon symétrique, le type GLPI `NetworkEquipment` regroupe switches, routeurs, bornes Wifi, dispositifs de sécurité physique et dispositifs de stockage. Chaque sous-type est routé vers son propre endpoint Mercator via `GLPI_NETWORK_DEVICE_TYPES_*`.

```ini
# Switches → physical-switches
GLPI_NETWORK_DEVICE_TYPES_SWITCHES=Switch

# Routeurs → physical-routers
GLPI_NETWORK_DEVICE_TYPES_ROUTERS=Routeur

# Bornes Wifi → wifi-terminals
GLPI_NETWORK_DEVICE_TYPES_WIFI_TERMINALS=Borne Wifi

# Caméras / contrôleurs d'accès → physical-security-devices
GLPI_NETWORK_DEVICE_TYPES_PHYSICAL_SECURITY_DEVICES=Caméra IP

# Baies de stockage réseau → storage-devices
GLPI_NETWORK_DEVICE_TYPES_STORAGE_DEVICES=Baie de stockage
```

> **Important** : `GLPI_NETWORK_DEVICE_TYPES_SWITCHES` vide = tous les `NetworkEquipment` non capturés par les autres filtres vont dans `physical-switches` (comportement historique, rétrocompatible). `GLPI_NETWORK_DEVICE_TYPES_ROUTERS`, `_WIFI_TERMINALS`, `_PHYSICAL_SECURITY_DEVICES` et `_STORAGE_DEVICES` vides = **désactivé** (opt-in explicite requis) — aucun `NetworkEquipment` n'est routé vers ces endpoints.

### Par type (Domain)

```ini
# Ne synchroniser que les domaines internes
GLPI_DOMAIN_TYPES=Interne
```

Vide = tous les `Domain` sont acceptés, quel que soit leur `domaintypes_id`.

> **Note sur `--entity`/`GLPI_ENTITY_ID` et `Domain`** : l'API GLPI v1 ne restreint pas toujours les `Domain` retournés à l'entité active de la session, contrairement aux autres itemtypes (l'API v2 les restreint correctement ; le filtre client reste appliqué par sécurité). Le connecteur applique donc un filtrage explicite côté client pour ce type (comparaison de l'entité de chaque domaine avec l'entité configurée, y compris ses sous-entités) — aucune configuration supplémentaire n'est nécessaire, `--entity`/`GLPI_ENTITY_ID` suffit.

### Par statut actif (Database)

```ini
# Ne synchroniser que les bases de données actives
GLPI_SYNC_ONLY_ACTIVE_DATABASES=true
```

Opt-in (défaut `false` = toutes les bases sont synchronisées, comportement historique). Ce filtre porte sur `glpi_databases.is_active` et est **distinct** de `GLPI_ALLOWED_STATES*` : la table `glpi_databases` n'a pas de colonne `states_id`, ce filtre ne peut donc pas s'appliquer aux `Database` via le mécanisme de statut générique. Comme pour les autres filtres de sous-type, les exclusions sont journalisées en `debug` (`Filtre sous-type : N item(s) exclus`).

---

## Planification automatique

Pour une synchronisation quotidienne à 02h00 via le planificateur Laravel :

```bash
# Ajouter au crontab du serveur
* * * * * cd /opt/mercator-glpi && php application schedule:run >> /dev/null 2>&1
```

La fréquence est configurable dans `app/Console/Kernel.php` :

```php
$schedule->command('glpi:sync')->dailyAt('02:00');
```

Les logs sont écrits dans `storage/logs/laravel.log`.

---

## Logs et diagnostic

### Activer les logs debug

Renseignez dans `.env` :

```ini
LOG_LEVEL=debug
```

En mode debug, chaque requête HTTP (URL, code retour, corps en cas d'erreur) et chaque item traité (action CREATE/UPDATE, payload tronqué à 500 caractères) sont journalisés.

### Lire les logs

```bash
# Suivre les logs en temps réel
tail -f storage/logs/laravel.log

# Filtrer par type d'actif
grep "\[workstations\]" storage/logs/laravel.log

# Filtrer les erreurs uniquement
grep "ERROR" storage/logs/laravel.log

# Filtrer les liens workstation↔application
grep "\[links\]" storage/logs/laravel.log

# Filtrer les liens activité↔application
grep "\[activity_links\]" storage/logs/laravel.log

# Filtrer les liens application↔serveur logique
grep "\[appliance_links\]" storage/logs/laravel.log
```

**Exemples de messages debug et leur interprétation :**

```
[2024-06-01 02:00:01] DEBUG: [GLPI] GET Computer {"params":{"entities_id":3,"is_recursive":1}}
→ Requête vers GLPI pour les ordinateurs de l'entité 3

[2024-06-01 02:00:02] DEBUG: [workstations] Filtre statut [Computer] : 5 item(s) exclus, 37 conservé(s)
→ 5 ordinateurs exclus car leur statut n'est pas dans GLPI_ALLOWED_STATES_COMPUTERS

[2024-06-01 02:00:03] DEBUG: [workstations] CREATE PC-NOUVEAU-01 — payload: {"name":"PC-NOUVEAU-01",...}
→ Ce poste n'existe pas encore dans Mercator — il sera créé

[2024-06-01 02:00:04] INFO:  [links] PC-DIDIER-01 → 3 application(s) : [20, 21, 22]
→ 3 applications liées au poste dans Mercator

[2024-06-01 02:00:05] INFO:  [activity_links] ERP → 2 activité(s) : [100, 101]
→ L'application ERP est liée à 2 activités dans Mercator

[2024-06-01 02:00:06] DEBUG: [activity_links] Appliance sans activité Mercator : MON-APP
→ L'appliance "MON-APP" n'a pas de correspondance dans les activités Mercator
   (vérifier que --type=appliances a bien été exécuté avant)

[2024-06-01 02:00:07] INFO:  [appliance_links] ERP → 2 serveur(s) logique(s) : [300, 301]
→ L'application ERP (issue de l'Appliance GLPI) est liée à 2 serveurs logiques dans Mercator

[2024-06-01 02:00:08] WARNING: [appliance_links] appliance_links nécessite GLPI_APPLIANCE_MERCATOR_ENDPOINT=applications — synchronisation ignorée
→ appliance_links n'a rien à faire tant que les Appliances sont routées vers activities (mode par défaut)
```

### Cas d'erreurs fréquents et solutions

#### Authentification GLPI échoue

```
Échec de l'authentification : Authentification GLPI (OAuth2) échouée : 401 — Client authentication failed
Échec de l'authentification : Authentification GLPI (OAuth2) échouée : 400 — The user credentials were incorrect.
Échec de l'authentification : Configuration GLPI API v2 incomplète : GLPI_CLIENT_ID manquant
```

Vérifications (API v2) :
- L'API est activée dans GLPI (**Configuration → Générale → API → Activer l'API**)
- `GLPI_CLIENT_ID` / `GLPI_CLIENT_SECRET` correspondent à un client OAuth **actif** (sinon 401 `Client authentication failed`), dont les grants incluent **Mot de passe** (sinon 400 `The authenticated client is not authorized to use this authorization grant type.`)
- `GLPI_USERNAME` / `GLPI_PASSWORD` permettent de se connecter à GLPI avec ce compte
- Le client OAuth autorise les scopes demandés (`GLPI_OAUTH_SCOPE`, par défaut `api graphql`). Attention : GLPI **ignore silencieusement** un scope non autorisé (le jeton est délivré sans lui) — l'erreur n'apparaît qu'aux appels suivants, en 403 « scope OAuth manquant » (cf. ci-dessous)
- Si **Allowed IPs** est renseigné sur le client OAuth, l'adresse du connecteur y figure
- `GLPI_URL` est l'URL racine de GLPI (le connecteur ajoute lui-même `/api.php/v2`)

Test manuel : voir [Vérifier la connexion](#5-vérifier-la-connexion). En API v1 (`GLPI_API_VERSION=v1`), vérifiez `GLPI_APP_TOKEN`/`GLPI_USER_TOKEN` avec l'appel `initSession`.

#### Erreur 403 « scope OAuth manquant » (API v2)

```
Erreur lors de la récupération de GraphQL Appliance_Item : 403 — You don't have permission to perform this action. (scope OAuth manquant : le client GLPI doit autoriser « api » et « graphql »)
```

Le client OAuth GLPI n'autorise pas le scope `graphql`. Ajoutez-le dans **Configuration → Clients OAuth → (client) → Scopes**, et vérifiez que `GLPI_OAUTH_SCOPE` le contient.

#### Erreur 403 sur un type d'actif (API v2)

Le profil par défaut du compte `GLPI_USERNAME` n'a pas le droit de lecture sur ce type, ou sur l'entité demandée. Vérifiez le profil attribué au compte (et qu'il s'agit bien de son profil par défaut).

#### Erreur 429 — « Too Many Attempts. »

**Symptôme**
L'API de Mercator renvoie un code HTTP `429 Too Many Attempts.`. La synchronisation
s'interrompt et un lot d'assets peut ne pas être transmis.

**Cause**
Le connecteur effectue de nombreux appels successifs (un ou plusieurs par asset).
Lorsque le volume dépasse le quota de requêtes autorisé par Mercator sur une fenêtre
de temps donnée, le limiteur de débit (*rate limiter*) de l'API rejette les requêtes
excédentaires.

**Résolution**
Augmentez le quota de l'API limiter dans le fichier `.env` **de Mercator**
(et non celui du connecteur), puis videz le cache de configuration.

```env
# Nombre maximal de requêtes autorisées par unité de temps
API_RATE_LIMIT=600
# Unité de temps (en minutes)
API_RATE_LIMIT_DECAY=1
```

Ces deux paramètres se lisent ainsi : **600 requêtes par tranche de 1 minute**.
Adaptez `API_RATE_LIMIT` à votre volumétrie d'inventaire et à la capacité du serveur
Mercator.

Après modification, rechargez la configuration côté Mercator :

```bash
php artisan config:clear
```

> **Note** — Si l'erreur persiste malgré un quota élevé, vérifiez qu'aucun reverse
> proxy ou WAF en amont de Mercator n'applique sa propre limitation de débit.

#### Workstations non synchronisées (mauvais filtre de type ou de statut)

Les ordinateurs existent dans GLPI mais n'apparaissent pas dans Mercator.

Vérifications :
1. Si `GLPI_COMPUTER_TYPES_WORKSTATIONS` est renseigné, les noms doivent correspondre exactement aux `computertypes` GLPI (avec `expand_dropdowns=1`, le nom est retourné, pas l'ID numérique).
2. Si `GLPI_ALLOWED_STATES` ou `GLPI_ALLOWED_STATES_COMPUTERS` est renseigné, vérifiez les valeurs autorisées.
3. Activez `LOG_LEVEL=debug` pour voir les items filtrés.

```bash
php application glpi:sync --dry-run --type=workstations
```

#### `building_id` null (correspondance localisation)

Le champ `building_id` reste vide dans Mercator après la sync.

**Cause** : le nom de la localisation GLPI (`locations_id`) ne correspond à aucun bâtiment Mercator.

Vérifiez que les `Location` GLPI ont bien été synchronisées vers `buildings` Mercator en premier :

```bash
php application glpi:sync --type=locations
```

Puis comparez les noms :

```bash
# Noms des localisations GLPI (API v2, $TOKEN obtenu comme dans « Vérifier la connexion »)
curl -H "Authorization: Bearer $TOKEN" \
  "$GLPI_URL/api.php/v2/Dropdowns/Location?limit=1000" | jq '.[].name'

# Noms des bâtiments Mercator
curl -H "Authorization: Bearer $TOKEN" \
  "$MERCATOR_URL/api/buildings" | jq '.data[].name'
```

Les noms doivent correspondre exactement (insensible à la casse).

#### `owner_id` / `responsible_id` null

Le connecteur résout ces champs **par tag uniquement**. Un warning `[owner] Entité GLPI « … » introuvable dans Mercator` ou `[responsible] Groupe technique GLPI « … » introuvable` indique que l'Entité Mercator correspondante n'existe pas (ou pas dans le périmètre cible). Vérifier, dans l'ordre :

1. **Version de Mercator** : un warning `Mercator ne gère pas owner_id / responsible_id` signifie que Mercator est antérieur à décembre 2026 (voir [Compatibilité Mercator](#compatibilité-mercator)).
2. **Types `entities` / `groups` exécutés** au moins une fois (synchronisation complète, ou `--type=entities --type=groups`), sans `GLPI_SYNC_ENTITIES=false` / `GLPI_SYNC_GROUPS=false`.
3. **Groupe assignable** : seuls les groupes « Peut être assigné » sont synchronisés, et seulement ceux de `GLPI_GROUPS` si la variable est renseignée.
4. **Droits** : le compte GLPI doit lire `Entity` et `Group` (`Entités GLPI illisibles` / `Groupes GLPI illisibles` dans les logs), le compte Mercator lire les Entités.
5. **Run filtré par `--entity`** : il ne synchronise que les entités et groupes visibles dans ce périmètre GLPI. Un groupe technique défini dans une entité parente est bien résolu, mais seulement si son Entité Mercator existe déjà (créée par une synchronisation complète, sans `--entity`). Le compte de service GLPI doit avoir un profil **récursif** sur l'entité configurée, sinon les objets des sous-entités sont invisibles (et donc traités comme disparus).
6. **API v2, nom de groupe ambigu** : deux groupes GLPI de même nom dans des branches différentes (`nom ambigu dans GLPI`) ; renommer l'un d'eux.
7. **Sources désactivées** : `GLPI_OWNER_SOURCE=none` / `GLPI_RESPONSIBLE_SOURCE=none` n'envoient pas la clé du tout.

#### Aucun lien workstation↔application créé

Prérequis :
1. La sync `workstations` doit avoir été exécutée avant `links`
2. La sync `applications` doit avoir été exécutée avant `links`
3. Les logiciels doivent être installés sur les postes dans GLPI (via GLPI Agent ou saisie manuelle)

```bash
LOG_LEVEL=debug php application glpi:sync --type=links
grep "\[links\]" storage/logs/laravel.log
```

#### Aucun lien activité↔application créé

Prérequis :
1. La sync `appliances` doit avoir été exécutée avant `activity_links` (pour créer les activités)
2. La sync `applications` doit avoir été exécutée avant `activity_links` (pour créer le catalogue)
3. Les logiciels doivent être **directement rattachés aux Appliances** dans GLPI (onglet "Éléments liés" → Software)

```bash
LOG_LEVEL=debug php application glpi:sync --type=activity_links
grep "\[activity_links\]" storage/logs/laravel.log
```

> Si vous confirmez qu'un lien existe bien côté GLPI (Appliance → onglet "Éléments liés") mais que le log affiche quand même `Appliance sans logiciels liés`/`Appliance sans Computer lié`, vérifiez la version du connecteur : les versions antérieures au correctif `with_items` (cf. note « Historique » plus haut) ne détectaient jamais aucun lien, silencieusement. Mettez à jour vers la dernière version.

#### Aucun lien application↔serveur logique / database créé (`appliance_links`)

Prérequis :
1. `GLPI_APPLIANCE_MERCATOR_ENDPOINT=applications` — en mode `activities` (défaut), `appliance_links` ne fait rien (warning journalisé, ce n'est pas une erreur)
2. Les syncs `appliances`, `applications` et `logical_servers` doivent avoir été exécutées avant `appliance_links`
3. Les `Computer` doivent être **directement rattachés aux Appliances** dans GLPI (onglet "Éléments liés" → Ordinateur) et routés vers `logical-servers` via `GLPI_COMPUTER_TYPES_LOGICAL_SERVERS`
4. Pour les liens application ↔ database : les `Database` (et non leur `DatabaseInstance`) doivent être rattachées aux Appliances, et `--type=databases` exécuté avant `appliance_links`

```bash
LOG_LEVEL=debug php application glpi:sync --type=appliance_links
grep "\[appliance_links\]" storage/logs/laravel.log
```

#### Aucun lien database↔serveur logique créé (`database_links`)

Prérequis :
1. `databases` et `logical_servers` doivent avoir été synchronisés au préalable (catalogue de databases et de serveurs logiques Mercator taguées `{GLPI}`)
2. Chaque `Database` GLPI doit avoir une `DatabaseInstance` parente (`databaseinstances_id` renseigné) elle-même rattachée à un `Computer` (onglet "Éléments liés" de la Database — la `DatabaseInstance` doit apparaître sous un `Computer`, pas sous un autre itemtype)
3. Ce `Computer` hôte doit être routé vers `logical-servers` via `GLPI_COMPUTER_TYPES_LOGICAL_SERVERS` (un hôte synchronisé comme `physical-servers` n'est **pas** lié, cf. limitation ci-dessus)

`database_links` journalise, au niveau `info` (donc **sans** avoir besoin de `LOG_LEVEL=debug`), une ligne de répartition des bases ignorées par cause exacte (`sans database Mercator`, `sans instance résolue`, `hôte non-Computer`, `instance sans hôte`, `hôte sans serveur logique Mercator`) — c'est le premier réflexe pour savoir où la chaîne casse :

```bash
php application glpi:sync --type=databases --type=database_links
grep "\[database_links\] Répartition" storage/logs/laravel.log
```

Pour le détail base par base (id GLPI, id Mercator résolu, `itemtype`/`items_id` bruts de chaque `DatabaseInstance`, méthode de résolution ext_refs/nom…) :

```bash
LOG_LEVEL=debug php application glpi:sync --type=databases --type=database_links
grep "\[database_links\]" storage/logs/laravel.log
```

#### Aucun lien VM ↔ serveur physique créé (`GLPI_SYNC_VM_LINKS`)

Prérequis :
1. `GLPI_SYNC_VM_LINKS=true`
2. `logical_servers` et `physical_servers` doivent être synchronisés dans le **même run** (`php application glpi:sync` complet, ou `--type=logical_servers --type=physical_servers` explicite) — sinon l'étape est silencieusement ignorée (log info, pas une erreur)
3. Les VM doivent être rattachées à leur hôte dans GLPI (onglet "Virtualisation" du Computer hôte)
4. Les `Computer` hôte et VM doivent être routés respectivement vers `physical-servers`/`logical-servers` via `GLPI_COMPUTER_TYPES_PHYSICAL_SERVERS`/`GLPI_COMPUTER_TYPES_LOGICAL_SERVERS`

```bash
LOG_LEVEL=debug php application glpi:sync --type=logical_servers --type=physical_servers
grep "\[vm-links\]" storage/logs/laravel.log
```

> Un warning `plusieurs Computer serveur logique candidats... ambiguïté` signifie que le repli par nom (uuid absent ou non concluant) a trouvé plusieurs `Computer` candidats homonymes : aucune liaison n'est faite pour cette VM tant que l'ambiguïté existe.

---

## Étendre le connecteur

Pour ajouter un nouveau type d'actif GLPI (ex. `Monitor` → `monitors`) :

**1. Créer le mapper** `app/Services/Glpi/Mappers/MonitorMapper.php`

```php
use App\Services\Glpi\Mappers\Concerns\AppendsUnmappedFields;

class MonitorMapper
{
    use AppendsUnmappedFields;

    public function map(array $item, array $context): array
    {
        return array_filter([
            'name'        => $item['name'],
            // ext_refs (tag {GLPI}N) est ajouté automatiquement par GlpiSyncService —
            // ne pas l'inclure ici, ni l'identifiant GLPI dans description.
            'description' => $this->buildDescription($item, [/* champs déjà mappés ci-dessous */]),
            // ... autres champs
        ], fn($v) => $v !== null);
    }
}
```

**2. Créer le handler** `app/Services/Glpi/Handlers/MonitorSyncHandler.php`

```php
class MonitorSyncHandler implements SyncHandler
{
    public function __construct(private readonly MonitorMapper $mapper) {}
    public function glpiItemType(): string        { return 'Monitor'; }
    public function mercatorEndpoint(): string    { return 'monitors'; }
    public function glpiQueryParams(): array      { return ['range' => '0-999', 'expand_dropdowns' => 1]; }
    public function processOrphans(): bool        { return true; }
    public function filterItem(array $item): bool { return true; }
    public function map(array $glpiItem, array $context): array { return $this->mapper->map($glpiItem, $context); }
}
```

**3. Enregistrer** dans `AppServiceProvider::register()` :

```php
$this->app->singleton(MonitorMapper::class);
$this->app->singleton(MonitorSyncHandler::class, fn($app) =>
    new MonitorSyncHandler($app->make(MonitorMapper::class))
);
```

**4. Ajouter au tableau** `$handlers` de `GlpiSyncCommand` (et à `$defaultTypes` si le type doit faire partie de la synchronisation complète — `certificates` et `clusters` n'y figurent volontairement pas, voir [Ordre d'exécution et dépendances](#ordre-dexécution-et-dépendances)) :

```php
'monitors' => MonitorSyncHandler::class,
```

**5. API v2** : déclarer la route v2 de l'itemtype dans `GlpiV2Client::RESOURCES` (`'Monitor' => 'Assets/Monitor'`) et, si besoin, la correspondance de ses relations v2 vers les colonnes v1 dans `V2\ItemNormalizer::TYPE_RELATIONS` (`'Monitor' => ['type' => 'monitortypes_id', 'model' => 'monitormodels_id']`). Le schéma exact de chaque ressource est consultable dans la documentation interactive de l'API (`$GLPI_URL/api.php/doc`).

---

## Tests

```bash
# Tous les tests
./vendor/bin/pest

# Fichier spécifique
./vendor/bin/pest tests/Unit/WorkstationMapperTest.php
./vendor/bin/pest tests/Unit/GlpiActivityLinksTest.php
./vendor/bin/pest tests/Unit/GlpiStatusFilterTest.php
./vendor/bin/pest tests/Unit/ComputerTypeFilterTest.php

# Avec couverture de code
./vendor/bin/pest --coverage
```

Les tests utilisent **Mockery** et `Http::fake()` — aucun appel réseau réel. La CI GitHub Actions (`.github/workflows/tests.yml`) lance Pint et Pest sous PHP 8.3 et 8.4 à chaque pull request, et vérifie qu'une installation de production fonctionne sous PHP 8.2. Les fixtures JSON réalistes se trouvent dans `tests/Fixtures/`.

| Suite | Ce qui est testé |
|---|---|
| `WorkstationMapperTest` | Mapping complet d'un Computer GLPI |
| `ApplicationMapperTest` | Mapping d'un Software GLPI |
| `PeripheralMapperTest` | Mapping d'un Peripheral GLPI |
| `PhoneMapperTest` | Mapping d'un Phone GLPI |
| `NetworkDeviceMapperTest` | Mapping d'un NetworkEquipment → PhysicalSwitch |
| `RouterMapperTest` | Mapping d'un NetworkEquipment → PhysicalRouter |
| `WifiTerminalMapperTest` | Mapping d'un NetworkEquipment → WifiTerminal |
| `PhysicalSecurityDeviceMapperTest` | Mapping d'un NetworkEquipment → PhysicalSecurityDevice |
| `StorageDeviceMapperTest` | Mapping d'un NetworkEquipment → StorageDevice |
| `RackMapperTest` | Mapping d'un Rack → Bay |
| `ApplianceMapperTest` | Mapping d'une Appliance → Activity (défaut) ou Application (`GLPI_APPLIANCE_MERCATOR_ENDPOINT=applications`) |
| `ApplianceSyncHandlerTest` | Résolution/validation de `GLPI_APPLIANCE_MERCATOR_ENDPOINT`, tag `extRefsTag()` |
| `SiteMapperTest` | Mapping d'une Location racine → Site |
| `LocationMapperTest` | Mapping d'une Location → Building |
| `GlpiSyncServiceTest` | Logique create / update / orphelins |
| `GlpiSyncServiceApplianceRoutingTest` | Réconciliation/orphelins scopés par tag ext_refs entre Appliance et Software sur l'endpoint `applications` (issue #12) |
| `GlpiSyncServiceLinksTest` | Liens workstation ↔ application (`syncLinks`), y compris réconciliation par `ext_refs` et homonymes |
| `GlpiSyncServiceLocationHierarchyTest` | Résolution `building_id`/`site_id` à travers la hiérarchie Location → Site |
| `GlpiActivityLinksTest` | Liens activité ↔ application (`syncActivityLinks`), y compris réconciliation par `ext_refs` et homonymes |
| `GlpiApplianceLinksTest` | Liens application ↔ serveur logique (`syncApplianceLinks`), mode `applications` requis |
| `VmLinkSyncServiceTest` | Liens serveur logique (VM) ↔ serveur physique : détection GLPI 10/11, résolution uuid (dont endianness inversée) et nom, ambiguïtés, nettoyage |
| `VmLinksCommandTest` (`tests/Feature/`) | Câblage `GlpiSyncCommand` ↔ `VmLinkSyncService` selon `GLPI_SYNC_VM_LINKS` et les `--type` synchronisés |
| `ClusterLinkSyncServiceTest` | Membres des clusters (issue #23) : résolution `ext_refs` vers serveurs logiques/physiques, membres non-Computer ignorés, nettoyage, périmètre, `routers` jamais envoyé |
| `ClusterLinksCommandTest` (`tests/Feature/`) | Câblage `--type=cluster_links`, échec explicite en API v2, absent de la sync complète |
| `GlpiEntityFilterTest` | Filtrage par entité GLPI (`--entity`, `GLPI_ENTITY_ID`) |
| `GlpiClientPaginationTest` | Pagination automatique de `GlpiClient::getItems()` (API v1) au-delà de 1000 items (`Content-Range`) |
| `GlpiV2ClientTest` | Client API v2 : OAuth2 (grant password, renouvellement du jeton, rejeu sur 401), routage des itemtypes, pagination REST et GraphQL, en-têtes d'entité, enrichissements `with_*`, `Appliance_Item`, `Item_Rack`, VM, contournement completename/level null |
| `GlpiV2ItemNormalizerTest` | Conversion réponse v2 → forme v1 (relations, ids/noms, chemins complets, dates, booléens, champs renommés) |
| `GlpiV2SyncNonRegressionTest` | Non-régression bout en bout sur réponses réelles GLPI 11.0.8 (`tests/Fixtures/glpi_v2_api.json`) : payloads workstation/serveur physique identiques au mode v1, bay, hiérarchie des Building, filtre entité Domain, liens links/activity_links/database_links/vm_links |
| `GlpiStatusFilterTest` | Filtrage par statut (`GLPI_ALLOWED_STATES*`) |
| `ComputerTypeFilterTest` | Filtrage par sous-type Computer (`GLPI_COMPUTER_TYPES_*`) |
| `NetworkDeviceTypeFilterTest` | Filtrage par sous-type NetworkEquipment (`GLPI_NETWORK_DEVICE_TYPES_*`) |
| `SoftwareCategoryFilterTest` | Filtrage par catégorie Software (`GLPI_SOFTWARE_CATEGORIES`) |
| `SiteSyncHandlerTest` | Filtre `filterItem()` du `SiteSyncHandler` (Location racine uniquement) |
| `GlpiSyncCommandTest` (`tests/Feature/`) | Intégration commande CLI |
| `PerimeterOptionCommandTest` (`tests/Feature/`) | Option `--perimeter` / `MERCATOR_PERIMETER_ID` : priorité, validation, arrêt si périmètre inexistant |
| `GlpiPerimeterLinksTest` | Périmètre Mercator : liens (`links`, `activity_links`, `appliance_links`, `database_links`, `vm_links`) et bâtiments/sites restreints au périmètre |
| `GlpiSyncServicePerimeterTest` | Périmètre Mercator : `perimeter_id` à la création et à la mise à jour, réconciliation (tag et nom), nettoyage et baies limités au périmètre, même tag dans un autre périmètre (autre instance), building/site |
| `MercatorClientPerimeterTest` | Vérification d'existence d'un périmètre (`perimeterExists()`) |

> Il n'existe pas (encore) de test dédié pour `CertificateMapper`/`CertificateSyncHandler` ni `ClusterMapper`/`ClusterSyncHandler`.

---

## Licence

Ce projet est distribué sous licence **GPL**. Voir le fichier [LICENSE](LICENSE) pour les détails.
