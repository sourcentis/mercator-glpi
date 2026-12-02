<?php

namespace App\Services\Glpi;

use App\Services\Glpi\Concerns\FiltersMercatorPerimeter;
use App\Services\Glpi\Contracts\GlpiClientInterface;
use App\Services\Mercator\Contracts\MercatorClientInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Synchronise les membres des clusters (issue #23) : les Computer rattachés à un
 * Cluster GLPI (pivot Item_Cluster : clusters_id, itemtype, items_id) deviennent les
 * serveurs logiques / physiques du cluster Mercator correspondant.
 *
 * N'est PAS un SyncHandler : la liaison suppose que clusters, logical_servers et
 * physical_servers ont déjà été synchronisés côté Mercator (résolution ext_refs
 * {GLPI}<id> des deux côtés). Exécuté via --type=cluster_links, jamais par défaut
 * (clusters ne fait pas partie de la synchronisation complète).
 *
 * Seuls les membres Computer sont pris en charge : un Computer GLPI est routé vers
 * logical-servers ou physical-servers selon son computertypes_id, on le cherche donc
 * dans les deux. Les NetworkEquipment (switches/routeurs physiques) sont ignorés :
 * le cluster Mercator n'a pas (encore) de relation vers ces objets.
 *
 * L'API v2 de GLPI (11, 12) n'expose pas Item_Cluster : cette synchronisation
 * nécessite GLPI_API_VERSION=v1.
 */
class ClusterLinkSyncService
{
    use FiltersMercatorPerimeter;

    /**
     * @return array{updated: int, skipped: int, errors: int}
     */
    public function sync(
        GlpiClientInterface $glpi,
        MercatorClientInterface $mercator,
        bool $dryRun = false,
        ?int $perimeterId = null,
    ): array {
        $stats = ['updated' => 0, 'skipped' => 0, 'errors' => 0];

        // ── 1. Pivot Item_Cluster GLPI, en un seul appel (pas de requête par cluster) ──

        $computersByCluster = $this->fetchComputerMembers($glpi);

        // ── 2. Index Mercator par ext_refs ({GLPI}<id>), restreints au périmètre ──

        $clusters = $this->indexByGlpiId($this->onlyPerimeter($mercator->getAll('clusters'), $perimeterId));
        $logicalServers = $this->indexByGlpiId($this->onlyPerimeter($mercator->getAll('logical-servers'), $perimeterId));
        $physicalServers = $this->indexByGlpiId($this->onlyPerimeter($mercator->getAll('physical-servers'), $perimeterId));

        Log::info(sprintf(
            '[cluster-links] %d cluster(s) GLPI avec membres Computer, %d cluster(s) Mercator tagué(s) {GLPI}',
            count($computersByCluster),
            count($clusters),
        ));

        foreach (array_keys($computersByCluster) as $clusterGlpiId) {
            if (! isset($clusters[(string) $clusterGlpiId])) {
                Log::debug("[cluster-links] Cluster GLPI #{$clusterGlpiId} sans correspondance Mercator (ext_refs {GLPI}{$clusterGlpiId} absent) — ignoré");
            }
        }

        // ── 3. PUT clusters/{id} pour chaque cluster Mercator tagué {GLPI} ────────
        // Un cluster tagué sans membre GLPI résolu reçoit des listes vides (nettoyage
        // des liens obsolètes, comme vm_links). Un cluster Mercator non tagué n'est
        // jamais modifié ; les routeurs du cluster (champ "routers") ne sont pas
        // envoyés et restent donc inchangés.

        foreach ($clusters as $clusterGlpiId => $cluster) {
            $logicalIds = [];
            $physicalIds = [];

            foreach ($computersByCluster[(int) $clusterGlpiId] ?? [] as $computerGlpiId) {
                $ls = $logicalServers[(string) $computerGlpiId] ?? null;
                $ps = $physicalServers[(string) $computerGlpiId] ?? null;

                if ($ls === null && $ps === null) {
                    $stats['skipped']++;
                    Log::debug("[cluster-links] Computer GLPI #{$computerGlpiId} (cluster {$cluster['name']}) sans serveur logique ni physique Mercator correspondant — ignoré");

                    continue;
                }

                if ($ls !== null) {
                    $logicalIds[] = $ls['id'];
                }
                if ($ps !== null) {
                    $physicalIds[] = $ps['id'];
                }
            }

            $logicalIds = array_values(array_unique($logicalIds));
            $physicalIds = array_values(array_unique($physicalIds));

            try {
                if (! $dryRun) {
                    $mercator->update('clusters', $cluster['id'], [
                        'name' => $cluster['name'],
                        'logical_servers' => $logicalIds,
                        'physical_servers' => $physicalIds,
                    ]);
                }
                $stats['updated']++;
                Log::info(sprintf(
                    '[cluster-links] %s → %d serveur(s) logique(s) [%s], %d serveur(s) physique(s) [%s]',
                    $cluster['name'],
                    count($logicalIds),
                    implode(', ', $logicalIds),
                    count($physicalIds),
                    implode(', ', $physicalIds),
                ));
            } catch (Throwable $e) {
                $stats['errors']++;
                Log::error("[cluster-links] Erreur pour {$cluster['name']} : ".$e->getMessage());
            }
        }

        return $stats;
    }

    /**
     * Charge toute la collection Item_Cluster et l'indexe par cluster GLPI (ids des
     * Computer membres). Exécuté via withoutEntityRestriction(), comme les entrées VM
     * (issue #15) : glpi_items_clusters n'a ni entities_id ni is_recursive, et les
     * lignes sont de toute façon recoupées avec les clusters Mercator, eux issus de
     * la synchronisation filtrée par entité.
     *
     * @return array<int, list<int>> glpi_id cluster → [glpi_id Computer, ...]
     */
    private function fetchComputerMembers(GlpiClientInterface $glpi): array
    {
        $rows = $glpi->withoutEntityRestriction(
            fn () => $glpi->getItems('Item_Cluster', ['range' => '0-999', 'expand_dropdowns' => 0])
        );

        $byCluster = [];
        $ignored = [];

        foreach ($rows as $row) {
            $clusterId = (int) ($row['clusters_id'] ?? 0);
            $itemId = (int) ($row['items_id'] ?? 0);
            $itemType = (string) ($row['itemtype'] ?? '');

            if ($clusterId <= 0 || $itemId <= 0) {
                continue;
            }

            if ($itemType !== 'Computer') {
                $ignored[$itemType] = ($ignored[$itemType] ?? 0) + 1;

                continue;
            }

            $byCluster[$clusterId][] = $itemId;
        }

        foreach ($ignored as $itemType => $count) {
            Log::info("[cluster-links] {$count} membre(s) {$itemType} ignoré(s) : type non pris en charge par les clusters Mercator");
        }

        return array_map(fn (array $ids) => array_values(array_unique($ids)), $byCluster);
    }

    /**
     * @return array<string, array{id: mixed, name: string}>
     */
    private function indexByGlpiId(array $items): array
    {
        $map = [];

        foreach ($items as $item) {
            if (preg_match('/\{GLPI\}(\d+)/', (string) ($item['ext_refs'] ?? ''), $m)) {
                $map[$m[1]] = ['id' => $item['id'], 'name' => $item['name']];
            }
        }

        return $map;
    }
}
