<?php

use App\Services\Glpi\Contracts\GlpiClientInterface;
use App\Services\Mercator\Contracts\MercatorClientInterface;

// ── Tests de câblage GlpiSyncCommand ↔ ClusterLinkSyncService (issue #23) ─────
// La logique métier est testée dans ClusterLinkSyncServiceTest ; ces tests
// vérifient seulement le câblage --type=cluster_links.

it('exécute cluster_links et affiche la ligne de stats quand demandé explicitement', function () {
    $this->mock(GlpiClientInterface::class, function ($mock) {
        $mock->shouldReceive('authenticate');
        $mock->shouldReceive('getEntityId')->andReturn(null);
        $mock->shouldReceive('killSession');
        $mock->shouldReceive('withoutEntityRestriction')->andReturnUsing(fn (callable $callback) => $callback());
        $mock->shouldReceive('getItems')->with('Item_Cluster', Mockery::type('array'))->once()->andReturn([]);
    });

    $this->mock(MercatorClientInterface::class, function ($mock) {
        $mock->shouldReceive('authenticate');
        $mock->shouldReceive('getBuildings')->andReturn([]);
        $mock->shouldReceive('getSites')->andReturn([]);
        $mock->shouldReceive('getAll')->with('clusters')->andReturn([]);
        $mock->shouldReceive('getAll')->with('logical-servers')->andReturn([]);
        $mock->shouldReceive('getAll')->with('physical-servers')->andReturn([]);
    });

    $this->artisan('glpi:sync --type=cluster_links')
        ->expectsOutputToContain('cluster_links')
        ->assertExitCode(0);
});

it('affiche une erreur et termine en échec quand Item_Cluster est indisponible (API v2)', function () {
    $this->mock(GlpiClientInterface::class, function ($mock) {
        $mock->shouldReceive('authenticate');
        $mock->shouldReceive('getEntityId')->andReturn(null);
        $mock->shouldReceive('killSession');
        $mock->shouldReceive('withoutEntityRestriction')->andReturnUsing(fn (callable $callback) => $callback());
        $mock->shouldReceive('getItems')->with('Item_Cluster', Mockery::type('array'))
            ->andThrow(new RuntimeException('cluster_links nécessite GLPI_API_VERSION=v1'));
    });

    $this->mock(MercatorClientInterface::class, function ($mock) {
        $mock->shouldReceive('authenticate');
        $mock->shouldReceive('getBuildings')->andReturn([]);
        $mock->shouldReceive('getSites')->andReturn([]);
        $mock->shouldNotReceive('update');
    });

    $this->artisan('glpi:sync --type=cluster_links')
        ->expectsOutputToContain('Erreur lors de la sync cluster_links')
        ->assertExitCode(1);
});

it('n\'appelle jamais Item_Cluster lors d\'une synchronisation complète par défaut (cluster_links non inclus)', function () {
    $this->mock(GlpiClientInterface::class, function ($mock) {
        $mock->shouldReceive('authenticate');
        $mock->shouldReceive('getEntityId')->andReturn(null);
        $mock->shouldReceive('killSession');
        $mock->shouldNotReceive('getItems')->with('Item_Cluster', Mockery::type('array'));
        $mock->shouldReceive('getItems')->andReturn([]);
    });

    $this->mock(MercatorClientInterface::class, function ($mock) {
        $mock->shouldReceive('authenticate');
        $mock->shouldReceive('getBuildings')->andReturn([]);
        $mock->shouldReceive('getSites')->andReturn([]);
        $mock->shouldReceive('getAll')->andReturn([]);
    });

    $this->artisan('glpi:sync')->assertExitCode(0);
});
