# Changelog

Toutes les évolutions notables de mercator-glpi. Versions datées (`AAAA.MM.JJ`), comme les tags git.

## [Non publié]

### Mercator recommandé

**Mercator ≥ version de décembre 2026** (migration `add_owner_responsible_entities` : `owner_id` / `responsible_id`
vers les Entités). Avec un Mercator antérieur, le connecteur garde son comportement précédent (voir
« Compatibilité temporaire »).

### Ajouté

- Types `entities` (entités GLPI) et `groups` (groupes GLPI assignables) vers les Entités Mercator, tags
  `{GLPI-Entity}<id>` / `{GLPI-Group}<id>`, exécutés en tête de la synchronisation complète. Hiérarchie conservée
  (`parent_entity_id`), homonymes départagés par le chemin complet, filtre `--entity` respecté. Une Entité Mercator
  n'est **jamais supprimée** par le connecteur : une source GLPI disparue est seulement signalée.
- `owner_id` (← entité GLPI de l'objet) et `responsible_id` (← groupe technique GLPI) sur les postes de travail,
  serveurs logiques et physiques, périphériques, téléphones, équipements réseau, baies, clusters, bases de données,
  applications (Software et Appliance en mode `applications`) ; `owner_id` seul sur les sites et bâtiments.
- Variables `GLPI_SYNC_ENTITIES`, `GLPI_SYNC_GROUPS`, `GLPI_GROUPS`, `GLPI_OWNER_SOURCE` (`entity` | `none`),
  `GLPI_RESPONSIBLE_SOURCE` (`group` | `none`).
- API v2 : route `Administration/Group`.

### Modifié

- **Responsable** : c'est désormais le **groupe technique** GLPI (`groups_id_tech`), envoyé dans `responsible_id`,
  et non plus le technicien (`users_id_tech`) envoyé en texte dans `responsible` (périphériques, applications).
  Le technicien est ajouté à la description (« Technicien responsable »), comme les groupes techniques
  supplémentaires (« Autres groupes techniques »). Les activités (Appliance en mode `activities`) gardent
  `responsible` en texte.
- Dans la description, le technicien apparaît sous « Technicien responsable » au lieu de `"users_id_tech"`, et
  les groupes techniques sous « Groupes techniques » (ou « Autres groupes techniques »).

### Corrigé

- API v2 (GLPI 11.0.8) : les nœuds d'arbre ayant des enfants (entités, groupes, lieux parents) sont tronqués à
  id / name / parent / entity dans les collections ; ils sont désormais relus un par un. Un groupe parent n'est
  plus exclu faute de « maybe_assigned », et le commentaire et les coordonnées des entités et lieux parents sont
  synchronisés.
- Installation sous PHP 8.2 et 8.3 : le lock imposait PHP ≥ 8.4 (`symfony/clock`, `symfony/string` et
  `symfony/translation` en 8.0) malgré `"php": "^8.2"`. `config.platform.php` est fixé à 8.3.0 et ces paquets
  reviennent en 7.4. Une CI GitHub Actions lance Pint et Pest (PHP 8.3 et 8.4) et vérifie l'installation de
  production sous PHP 8.2.

### Compatibilité temporaire

Le connecteur détecte, endpoint par endpoint, si Mercator connaît `owner_id` / `responsible_id`. S'il ne les
connaît pas, `responsible` reste envoyé en texte (technicien), et un warning invite à mettre Mercator à jour.
**Cette compatibilité sera supprimée dans une version ultérieure, prévue en juin 2027** (`TODO(2027-06)` dans le
code).

### Droits requis

- Compte de service GLPI : lecture des Entités et des Groupes.
- Compte Mercator : lecture, création et modification des Entités (`entities`).
