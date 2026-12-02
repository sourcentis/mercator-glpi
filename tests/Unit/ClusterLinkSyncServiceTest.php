<?php

use App\Services\Glpi\ClusterLinkSyncService;
use App\Services\Glpi\Contracts\GlpiClientInterface;
use App\Services\Mercator\Contracts\MercatorClientInterface;
use Mockery\MockInterface;

// ── Fixtures ──────────────────────────────────────────────────────────────────
// Membres des clusters GLPI (issue #23) : pivot Item_Cluster (clusters_id, itemtype,
// items_id), récupéré en un seul appel sur la collection complète. Les objets
// Mercator sont résolus par ext_refs {GLPI}<id>.

function clusterItem(int $clusterId, int $itemId, string $itemType = 'Computer'): array
{
    return ['id' => $clusterId * 1000 + $itemId, 'clusters_id' => $clusterId, 'itemtype' => $itemType, 'items_id' => $itemId];
}

function clusterMercatorItem(int $mercId, string $name, ?int $glpiId, ?int $perimeterId = null): array
{
    return [
        'id' => $mercId,
        'name' => $name,
        'ext_refs' => $glpiId !== null ? "{GLPI}{$glpiId}" : null,
        'perimeter_id' => $perimeterId,
    ];
}

function clusterLinksGlpiMock(array $itemClusterRows): MockInterface
{
    $mock = Mockery::mock(GlpiClientInterface::class);
    $mock->shouldReceive('getItems')->with('Item_Cluster', Mockery::type('array'))->once()->andReturn($itemClusterRows);
    $mock->shouldReceive('withoutEntityRestriction')->andReturnUsing(fn (callable $callback) => $callback());

    return $mock;
}

function clusterLinksMercatorMock(array $clusters, array $logicalServers, array $physicalServers): MockInterface
{
    $mock = Mockery::mock(MercatorClientInterface::class);
    $mock->shouldReceive('getAll')->with('clusters')->andReturn($clusters);
    $mock->shouldReceive('getAll')->with('logical-servers')->andReturn($logicalServers);
    $mock->shouldReceive('getAll')->with('physical-servers')->andReturn($physicalServers);

    return $mock;
}

// ── Tests ─────────────────────────────────────────────────────────────────────

it('lie les Computer membres d\'un cluster GLPI aux serveurs logiques et physiques du cluster Mercator', function () {
    $glpi = clusterLinksGlpiMock([
        clusterItem(5, 10),
        clusterItem(5, 11),
        clusterItem(5, 20),
    ]);

    $mercator = clusterLinksMercatorMock(
        [clusterMercatorItem(100, 'CLUSTER-A', 5)],
        [clusterMercatorItem(300, 'VM-1', 10), clusterMercatorItem(301, 'VM-2', 11)],
        [clusterMercatorItem(400, 'HOST-1', 20)],
    );
    $mercator->shouldReceive('update')->once()->with('clusters', 100, [
        'name' => 'CLUSTER-A',
        'logical_servers' => [300, 301],
        'physical_servers' => [400],
    ])->andReturn([]);

    $stats = (new ClusterLinkSyncService)->sync($glpi, $mercator);

    expect($stats)->toBe(['updated' => 1, 'skipped' => 0, 'errors' => 0]);
});

it('récupère Item_Cluster en un seul appel sans restriction d\'entité, quel que soit le nombre de clusters', function () {
    $glpi = Mockery::mock(GlpiClientInterface::class);
    $glpi->shouldReceive('withoutEntityRestriction')->once()->andReturnUsing(fn (callable $callback) => $callback());
    $glpi->shouldReceive('getItems')->with('Item_Cluster', Mockery::on(fn ($p) => ($p['expand_dropdowns'] ?? null) === 0))
        ->once()->andReturn([clusterItem(5, 10), clusterItem(6, 11)]);
    $glpi->shouldNotReceive('getSubItems');

    $mercator = clusterLinksMercatorMock(
        [clusterMercatorItem(100, 'CLUSTER-A', 5), clusterMercatorItem(101, 'CLUSTER-B', 6)],
        [clusterMercatorItem(300, 'VM-1', 10), clusterMercatorItem(301, 'VM-2', 11)],
        [],
    );
    $mercator->shouldReceive('update')->twice()->andReturn([]);

    expect((new ClusterLinkSyncService)->sync($glpi, $mercator)['updated'])->toBe(2);
});

it('ignore les membres non-Computer (NetworkEquipment) sans les compter comme erreurs', function () {
    $glpi = clusterLinksGlpiMock([
        clusterItem(5, 10),
        clusterItem(5, 77, 'NetworkEquipment'),
    ]);

    $mercator = clusterLinksMercatorMock(
        [clusterMercatorItem(100, 'CLUSTER-A', 5)],
        [clusterMercatorItem(300, 'VM-1', 10)],
        // Un physical-server tagué {GLPI}77 (id GLPI d'un autre itemtype) ne doit pas être lié.
        [clusterMercatorItem(400, 'HOST-77', 77)],
    );
    $mercator->shouldReceive('update')->once()->with('clusters', 100, [
        'name' => 'CLUSTER-A',
        'logical_servers' => [300],
        'physical_servers' => [],
    ])->andReturn([]);

    $stats = (new ClusterLinkSyncService)->sync($glpi, $mercator);

    expect($stats['errors'])->toBe(0);
    expect($stats['updated'])->toBe(1);
});

it('compte comme ignoré un Computer membre sans serveur Mercator correspondant, et lie quand même les autres', function () {
    $glpi = clusterLinksGlpiMock([
        clusterItem(5, 10),
        clusterItem(5, 99),
    ]);

    $mercator = clusterLinksMercatorMock(
        [clusterMercatorItem(100, 'CLUSTER-A', 5)],
        [clusterMercatorItem(300, 'VM-1', 10)],
        [],
    );
    $mercator->shouldReceive('update')->once()->with('clusters', 100, [
        'name' => 'CLUSTER-A',
        'logical_servers' => [300],
        'physical_servers' => [],
    ])->andReturn([]);

    expect((new ClusterLinkSyncService)->sync($glpi, $mercator))
        ->toBe(['updated' => 1, 'skipped' => 1, 'errors' => 0]);
});

it('vide les membres d\'un cluster tagué {GLPI} sans membre GLPI, sans jamais toucher un cluster non tagué', function () {
    $glpi = clusterLinksGlpiMock([]);

    $mercator = clusterLinksMercatorMock(
        [clusterMercatorItem(100, 'CLUSTER-A', 5), clusterMercatorItem(101, 'MANUEL', null)],
        [],
        [],
    );
    $mercator->shouldReceive('update')->once()->with('clusters', 100, [
        'name' => 'CLUSTER-A',
        'logical_servers' => [],
        'physical_servers' => [],
    ])->andReturn([]);
    $mercator->shouldNotReceive('update')->with('clusters', 101, Mockery::any());

    expect((new ClusterLinkSyncService)->sync($glpi, $mercator)['updated'])->toBe(1);
});

it('n\'envoie jamais le champ routers (liens routeurs saisis dans Mercator conservés)', function () {
    $glpi = clusterLinksGlpiMock([clusterItem(5, 10)]);

    $mercator = clusterLinksMercatorMock(
        [clusterMercatorItem(100, 'CLUSTER-A', 5)],
        [clusterMercatorItem(300, 'VM-1', 10)],
        [],
    );
    $mercator->shouldReceive('update')->once()
        ->with('clusters', 100, Mockery::on(fn ($payload) => ! array_key_exists('routers', $payload)))
        ->andReturn([]);

    (new ClusterLinkSyncService)->sync($glpi, $mercator);
});

it('ne lie que les objets du périmètre demandé', function () {
    $glpi = clusterLinksGlpiMock([
        clusterItem(5, 10),
        clusterItem(5, 11),
        clusterItem(6, 12),
    ]);

    $mercator = clusterLinksMercatorMock(
        [clusterMercatorItem(100, 'CLUSTER-A', 5, 2), clusterMercatorItem(101, 'CLUSTER-B', 6, 3)],
        [clusterMercatorItem(300, 'VM-1', 10, 2), clusterMercatorItem(301, 'VM-2', 11, 3), clusterMercatorItem(302, 'VM-3', 12, 3)],
        [],
    );
    $mercator->shouldReceive('update')->once()->with('clusters', 100, [
        'name' => 'CLUSTER-A',
        'logical_servers' => [300],
        'physical_servers' => [],
    ])->andReturn([]);
    $mercator->shouldNotReceive('update')->with('clusters', 101, Mockery::any());

    $stats = (new ClusterLinkSyncService)->sync($glpi, $mercator, false, 2);

    expect($stats)->toBe(['updated' => 1, 'skipped' => 1, 'errors' => 0]);
});

it('ne fait aucune écriture en mode dry-run', function () {
    $glpi = clusterLinksGlpiMock([clusterItem(5, 10)]);

    $mercator = clusterLinksMercatorMock(
        [clusterMercatorItem(100, 'CLUSTER-A', 5)],
        [clusterMercatorItem(300, 'VM-1', 10)],
        [],
    );
    $mercator->shouldNotReceive('update');

    expect((new ClusterLinkSyncService)->sync($glpi, $mercator, true)['updated'])->toBe(1);
});

it('compte une erreur Mercator sur un cluster et traite quand même les suivants', function () {
    $glpi = clusterLinksGlpiMock([clusterItem(5, 10), clusterItem(6, 11)]);

    $mercator = clusterLinksMercatorMock(
        [clusterMercatorItem(100, 'CLUSTER-A', 5), clusterMercatorItem(101, 'CLUSTER-B', 6)],
        [clusterMercatorItem(300, 'VM-1', 10), clusterMercatorItem(301, 'VM-2', 11)],
        [],
    );
    $mercator->shouldReceive('update')->with('clusters', 100, Mockery::any())->andThrow(new RuntimeException('HTTP 422'));
    $mercator->shouldReceive('update')->with('clusters', 101, Mockery::any())->once()->andReturn([]);

    expect((new ClusterLinkSyncService)->sync($glpi, $mercator))
        ->toBe(['updated' => 1, 'skipped' => 0, 'errors' => 1]);
});
