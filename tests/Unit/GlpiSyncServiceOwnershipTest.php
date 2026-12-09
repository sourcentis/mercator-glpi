<?php

use App\Services\Glpi\Contracts\GlpiClientInterface;
use App\Services\Glpi\GlpiSyncService;
use App\Services\Glpi\Handlers\CertificateSyncHandler;
use App\Services\Glpi\Handlers\PhoneSyncHandler;
use App\Services\Glpi\Handlers\WorkstationSyncHandler;
use App\Services\Glpi\Mappers\CertificateMapper;
use App\Services\Glpi\Mappers\PhoneMapper;
use App\Services\Glpi\Mappers\WorkstationMapper;
use App\Services\Mercator\Contracts\MercatorClientInterface;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;

// ── entities_map : résolution centralisée de owner_id / responsible_id ────────

function ownershipGlpi(array $itemsByType, array &$fetched = []): MockInterface
{
    $mock = Mockery::mock(GlpiClientInterface::class);
    $mock->shouldReceive('getItems')->andReturnUsing(function (string $type) use ($itemsByType, &$fetched) {
        $fetched[] = $type;

        return $itemsByType[$type] ?? [];
    });
    $mock->shouldReceive('getItem')->andReturn([]);
    $mock->shouldReceive('getSubItems')->andReturn([]);
    $mock->shouldReceive('getEntityId')->andReturn(null);

    return $mock;
}

function ownershipMercator(array $collections, array &$created): MockInterface
{
    $mock = Mockery::mock(MercatorClientInterface::class);
    $mock->shouldReceive('getBuildings')->andReturn([]);
    $mock->shouldReceive('getSites')->andReturn([]);
    $mock->shouldReceive('getAll')->andReturnUsing(fn (string $ep) => $collections[$ep] ?? []);
    $mock->shouldReceive('create')->andReturnUsing(function (string $ep, array $payload) use (&$created) {
        $created[$ep][$payload['name']] = $payload;

        return ['id' => 500 + count($created[$ep])];
    });

    return $mock;
}

$glpiReferential = [
    'Entity' => [
        ['id' => 0, 'name' => 'Entité racine', 'completename' => 'Entité racine'],
        ['id' => 1, 'name' => 'Filiale A', 'completename' => 'Entité racine > Filiale A'],
    ],
    'Group' => [
        ['id' => 4, 'name' => 'Support', 'completename' => 'Support'],
    ],
];

it('résout owner_id et responsible_id par tag, sans repli par nom', function () use ($glpiReferential) {
    config(['glpi.computer_types.workstations' => []]);
    $created = [];
    $glpi = ownershipGlpi($glpiReferential + ['Computer' => [
        ['id' => 1, 'name' => 'PC-1', 'entities_id' => 'Entité racine > Filiale A', 'groups_id_tech' => 'Support'],
        ['id' => 2, 'name' => 'PC-2', 'entities_id' => 'Entité racine', 'groups_id_tech' => 0],
    ]]);

    (new GlpiSyncService)->sync($glpi, ownershipMercator(['entities' => [
        ['id' => 21, 'name' => 'Filiale A', 'ext_refs' => '{GLPI-Entity}1'],
        ['id' => 30, 'name' => 'Support', 'ext_refs' => '{PROXMOX}x|{GLPI-Group}4'],
        // Homonyme non tagué : jamais utilisé pour owner_id.
        ['id' => 99, 'name' => 'Entité racine', 'ext_refs' => null],
    ]], $created), new WorkstationSyncHandler(new WorkstationMapper));

    expect($created['workstations']['PC-1'])->toMatchArray(['owner_id' => 21, 'responsible_id' => 30])
        ->and($created['workstations']['PC-2'])->toMatchArray(['owner_id' => null, 'responsible_id' => null]);
});

it('ne retient que les Entités Mercator du périmètre cible', function () use ($glpiReferential) {
    $created = [];
    $glpi = ownershipGlpi($glpiReferential + ['Phone' => [['id' => 1, 'name' => 'TEL-1', 'entities_id' => 'Entité racine']]]);

    (new GlpiSyncService)->sync($glpi, ownershipMercator(['entities' => [
        ['id' => 20, 'name' => 'Entité racine', 'ext_refs' => '{GLPI-Entity}0', 'perimeter_id' => 9],
    ]], $created), new PhoneSyncHandler(new PhoneMapper), false, 2);

    expect($created['phones']['TEL-1']['owner_id'])->toBeNull();
});

it('ne charge le référentiel GLPI (Entity, Group) qu\'une fois par run', function () use ($glpiReferential) {
    $created = [];
    $fetched = [];
    $glpi = ownershipGlpi($glpiReferential + ['Phone' => [['id' => 1, 'name' => 'TEL-1', 'entities_id' => 'Entité racine']]], $fetched);
    $mercator = ownershipMercator(['entities' => [['id' => 20, 'name' => 'Entité racine', 'ext_refs' => '{GLPI-Entity}0']]], $created);
    $service = new GlpiSyncService;

    $service->sync($glpi, $mercator, new PhoneSyncHandler(new PhoneMapper));
    $service->sync($glpi, $mercator, new PhoneSyncHandler(new PhoneMapper));

    expect(array_count_values($fetched))->toMatchArray(['Entity' => 1, 'Group' => 1, 'Phone' => 2])
        ->and($created['phones']['TEL-1']['owner_id'])->toBe(20);
});

it('ne charge rien pour un handler sans owner_id / responsible_id', function () use ($glpiReferential) {
    $created = [];
    $fetched = [];
    $glpi = ownershipGlpi($glpiReferential + ['Certificate' => [['id' => 1, 'name' => 'www.example.test', 'states_id' => 0, 'entities_id' => 'Entité racine']]], $fetched);

    (new GlpiSyncService)->sync($glpi, ownershipMercator([], $created), new CertificateSyncHandler(new CertificateMapper));

    expect($fetched)->toBe(['Certificate'])
        ->and($created['certificates']['www.example.test'])->not->toHaveKey('owner_id');
});

it('retombe sur la source par défaut si GLPI_OWNER_SOURCE est invalide', function () use ($glpiReferential) {
    config(['glpi.ownership.owner_source' => 'user', 'glpi.ownership.responsible_source' => 'none']);
    Log::spy();
    $created = [];
    $glpi = ownershipGlpi($glpiReferential + ['Phone' => [['id' => 1, 'name' => 'TEL-1', 'entities_id' => 'Entité racine', 'groups_id_tech' => 'Support']]]);

    (new GlpiSyncService)->sync($glpi, ownershipMercator(['entities' => [['id' => 20, 'name' => 'Entité racine', 'ext_refs' => '{GLPI-Entity}0']]], $created), new PhoneSyncHandler(new PhoneMapper));

    expect($created['phones']['TEL-1'])->toHaveKey('owner_id', 20)->not->toHaveKey('responsible_id');
    Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'owner_source invalide'))->once();
});

it('continue sans owner_id si les entités GLPI sont illisibles', function () {
    $created = [];
    $glpi = Mockery::mock(GlpiClientInterface::class);
    $glpi->shouldReceive('getItems')->with('Phone', Mockery::any())->andReturn([['id' => 1, 'name' => 'TEL-1', 'entities_id' => 'Entité racine']]);
    $glpi->shouldReceive('getItems')->with(Mockery::anyOf('Entity', 'Group'), Mockery::any())->andThrow(new RuntimeException('403'));
    $glpi->shouldReceive('getItem')->andReturn([]);
    $glpi->shouldReceive('getEntityId')->andReturn(null);

    $stats = (new GlpiSyncService)->sync($glpi, ownershipMercator([], $created), new PhoneSyncHandler(new PhoneMapper));

    expect($stats['errors'])->toBe(0)
        ->and($created['phones']['TEL-1']['owner_id'])->toBeNull();
});

it("charge le référentiel GLPI sans restriction d'entité quand --entity est actif", function () use ($glpiReferential) {
    $created = [];
    $unrestricted = false;
    $glpi = Mockery::mock(GlpiClientInterface::class);
    $glpi->shouldReceive('getEntityId')->andReturn(1);
    $glpi->shouldReceive('getItem')->andReturn([]);
    $glpi->shouldReceive('withoutEntityRestriction')->andReturnUsing(function (callable $callback) use (&$unrestricted) {
        $unrestricted = true;
        try {
            return $callback();
        } finally {
            $unrestricted = false;
        }
    });
    $glpi->shouldReceive('getItems')->andReturnUsing(function (string $type) use (&$unrestricted, $glpiReferential) {
        return match ($type) {
            'Phone' => [['id' => 1, 'name' => 'TEL-1', 'entities_id' => 'Entité racine > Filiale A', 'groups_id_tech' => 'Support']],
            // Restreint à l'entité 1 : ni la racine ni le groupe « Support » (défini à la racine).
            'Entity' => $unrestricted ? $glpiReferential['Entity'] : [$glpiReferential['Entity'][1]],
            'Group' => $unrestricted ? $glpiReferential['Group'] : [],
        };
    });

    (new GlpiSyncService)->sync($glpi, ownershipMercator(['entities' => [
        ['id' => 21, 'name' => 'Filiale A', 'ext_refs' => '{GLPI-Entity}1'],
        ['id' => 30, 'name' => 'Support', 'ext_refs' => '{GLPI-Group}4'],
    ]], $created), new PhoneSyncHandler(new PhoneMapper));

    expect($created['phones']['TEL-1'])->toMatchArray(['owner_id' => 21, 'responsible_id' => 30]);
});
