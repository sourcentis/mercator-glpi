<?php

use App\Services\Glpi\Contracts\GlpiClientInterface;
use App\Services\Glpi\GlpiSyncService;
use App\Services\Glpi\Handlers\ApplicationSyncHandler;
use App\Services\Glpi\Handlers\LogicalServerSyncHandler;
use App\Services\Glpi\Handlers\NetworkDeviceSyncHandler;
use App\Services\Glpi\Handlers\PeripheralSyncHandler;
use App\Services\Glpi\Handlers\PhoneSyncHandler;
use App\Services\Glpi\Handlers\RackSyncHandler;
use App\Services\Glpi\Handlers\WorkstationSyncHandler;
use App\Services\Glpi\Mappers\ApplicationMapper;
use App\Services\Glpi\Mappers\LogicalServerMapper;
use App\Services\Glpi\Mappers\NetworkDeviceMapper;
use App\Services\Glpi\Mappers\PeripheralMapper;
use App\Services\Glpi\Mappers\PhoneMapper;
use App\Services\Glpi\Mappers\RackMapper;
use App\Services\Glpi\Mappers\WorkstationMapper;
use App\Services\Mercator\Contracts\MercatorClientInterface;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;

// ── Équipements homonymes (cf. issue #26) ────────────────────────────────────
// Deux équipements GLPI de même nom (doublon d'inventaire, poste réinstallé, même
// hostname dans deux entités…) sont des actifs DISTINCTS. Avant le correctif, le repli
// par nom les réconciliait sur un même enregistrement Mercator, écrasé par le dernier
// traité, sans aucune erreur (216 mises à jour pour 153 enregistrements).

function equipmentGlpiMock(array $items): MockInterface
{
    $mock = Mockery::mock(GlpiClientInterface::class);
    $mock->shouldReceive('getItems')->andReturn($items);
    $mock->shouldReceive('getItem')->andReturn([]);
    $mock->shouldReceive('getSubItems')->andReturn([]);

    return $mock;
}

function equipmentMercatorMock(array $records, ?array &$log): MockInterface
{
    $log = ['create' => [], 'update' => [], 'delete' => []];
    $mock = Mockery::mock(MercatorClientInterface::class);
    $mock->shouldReceive('getBuildings')->andReturn([]);
    $mock->shouldReceive('getSites')->andReturn([]);
    $mock->shouldReceive('getAll')->andReturnUsing(fn (string $ep) => $ep === 'bays' ? [] : $records);
    $mock->shouldReceive('create')->andReturnUsing(function (string $ep, array $payload) use (&$log) {
        $log['create'][] = $payload;

        return ['id' => 900 + count($log['create'])];
    });
    $mock->shouldReceive('update')->andReturnUsing(function (string $ep, int $id, array $payload) use (&$log) {
        $log['update'][] = compact('id', 'payload');

        return [];
    });
    $mock->shouldReceive('delete')->andReturnUsing(function (string $ep, int $id) use (&$log) {
        $log['delete'][] = $id;
    });

    return $mock;
}

function equipmentComputer(int $id, string $name, ?string $serial = null, ?string $otherserial = null): array
{
    return ['id' => $id, 'name' => $name, 'serial' => $serial, 'otherserial' => $otherserial, 'computertypes_id' => 'Laptop'];
}

function syncHomonymWorkstations(MockInterface $glpi, MockInterface $mercator): array
{
    return (new GlpiSyncService)->sync($glpi, $mercator, new WorkstationSyncHandler(new WorkstationMapper));
}

// ── Tests ─────────────────────────────────────────────────────────────────────

it('crée un enregistrement Mercator par poste homonyme, suffixé de son numéro de série', function () {
    $mercator = equipmentMercatorMock([], $log);

    $stats = syncHomonymWorkstations(equipmentGlpiMock([
        equipmentComputer(1, 'PC-001', 'SN-A'),
        equipmentComputer(2, 'pc-001', 'SN-B'),
        equipmentComputer(3, 'PC-002', 'SN-C'),
    ]), $mercator);

    expect($stats['created'])->toBe(3)
        ->and($stats['updated'])->toBe(0)
        ->and(array_column($log['create'], 'name'))->toBe(['PC-001 (SN-A)', 'pc-001 (SN-B)', 'PC-002'])
        ->and(array_column($log['create'], 'ext_refs'))->toBe(['{GLPI}1', '{GLPI}2', '{GLPI}3']);
});

it('sépare un enregistrement fusionné par une version précédente (reproduction de l\'issue #26)', function () {
    // État laissé par l'ancien repli par nom : un seul enregistrement "PC-001", écrasé
    // par le dernier homonyme traité (GLPI 2).
    $mercator = equipmentMercatorMock([
        ['id' => 500, 'name' => 'PC-001', 'ext_refs' => '{GLPI}2'],
    ], $log);

    $stats = syncHomonymWorkstations(equipmentGlpiMock([
        equipmentComputer(1, 'PC-001', 'SN-A'),
        equipmentComputer(2, 'PC-001', 'SN-B'),
    ]), $mercator);

    expect($stats)->toMatchArray(['created' => 1, 'updated' => 1, 'deleted' => 0, 'errors' => 0])
        ->and($log['update'])->toHaveCount(1)
        ->and($log['update'][0]['id'])->toBe(500)
        ->and($log['update'][0]['payload']['name'])->toBe('PC-001 (SN-B)')
        ->and($log['update'][0]['payload']['ext_refs'])->toBe('{GLPI}2')
        ->and($log['create'][0]['name'])->toBe('PC-001 (SN-A)')
        ->and($log['create'][0]['ext_refs'])->toBe('{GLPI}1')
        ->and($log['delete'])->toBe([]);
});

it('ne reprend jamais par son nom l\'enregistrement d\'un autre équipement GLPI encore présent', function () {
    // "PC-001" {GLPI}1 appartient à GLPI 1 ; GLPI 7 s'appelle aussi "PC-001" mais ne
    // doit pas le reprendre, même si ses libellés le désignent par le même nom final.
    $mercator = equipmentMercatorMock([
        ['id' => 500, 'name' => 'PC-001 (SN-A)', 'ext_refs' => '{GLPI}1'],
    ], $log);

    syncHomonymWorkstations(equipmentGlpiMock([
        equipmentComputer(1, 'PC-001', 'SN-A'),
        equipmentComputer(7, 'PC-001', 'SN-B'),
    ]), $mercator);

    expect(array_column($log['update'], 'id'))->toBe([500])
        ->and($log['update'][0]['payload']['ext_refs'])->toBe('{GLPI}1')
        ->and($log['create'])->toHaveCount(1)
        ->and($log['create'][0]['ext_refs'])->toBe('{GLPI}7');
});

it('reprend l\'enregistrement d\'un équipement recréé dans GLPI sous un nouvel id', function () {
    // GLPI 999 n'existe plus ; GLPI 42 porte le même nom : l'enregistrement est conservé
    // (relations Mercator, références d'autres sources), pas supprimé puis recréé.
    $mercator = equipmentMercatorMock([
        ['id' => 500, 'name' => 'PC-001', 'ext_refs' => '{PROXMOX}vm123|{GLPI}999'],
    ], $log);

    $stats = syncHomonymWorkstations(equipmentGlpiMock([equipmentComputer(42, 'PC-001', 'SN-A')]), $mercator);

    expect($stats)->toMatchArray(['created' => 0, 'updated' => 1, 'deleted' => 0])
        ->and($log['update'][0]['id'])->toBe(500)
        ->and($log['update'][0]['payload']['ext_refs'])->toBe('{PROXMOX}vm123|{GLPI}42');
});

it('se rabat sur le numéro d\'inventaire puis sur l\'id GLPI quand le numéro de série ne distingue pas', function () {
    $mercator = equipmentMercatorMock([], $log);

    syncHomonymWorkstations(equipmentGlpiMock([
        equipmentComputer(1, 'PC-001', 'SN-X', 'INV-1'),
        equipmentComputer(2, 'PC-001', 'SN-X', 'INV-2'),
        equipmentComputer(3, 'PC-002'),
        equipmentComputer(4, 'PC-002'),
    ]), $mercator);

    expect(array_column($log['create'], 'name'))
        ->toBe(['PC-001 (INV-1)', 'PC-001 (INV-2)', 'PC-002 (#3)', 'PC-002 (#4)']);
});

it('désambiguïse les homonymes de tous les types d\'équipements', function (Closure $handler, array $extra) {
    $mercator = equipmentMercatorMock([], $log);

    (new GlpiSyncService)->sync(equipmentGlpiMock([
        ['id' => 1, 'name' => 'EQ-01', 'serial' => 'SN-A'] + $extra,
        ['id' => 2, 'name' => 'EQ-01', 'serial' => 'SN-B'] + $extra,
    ]), $mercator, $handler());

    expect(array_column($log['create'], 'name'))->toBe(['EQ-01 (SN-A)', 'EQ-01 (SN-B)']);
})->with([
    'peripherals' => [fn () => new PeripheralSyncHandler(new PeripheralMapper), []],
    'phones' => [fn () => new PhoneSyncHandler(new PhoneMapper), []],
    'switches' => [fn () => new NetworkDeviceSyncHandler(new NetworkDeviceMapper), []],
    'racks' => [fn () => new RackSyncHandler(new RackMapper), []],
    'logical servers' => [function () {
        config(['glpi.computer_types.logical_servers' => ['VM']]);

        return new LogicalServerSyncHandler(new LogicalServerMapper(new WorkstationMapper));
    }, ['computertypes_id' => 'VM']],
]);

it('signale les items GLPI fusionnés par un handler sans désambiguïsation', function () {
    Log::spy();

    $software = fn (int $id) => ['id' => $id, 'name' => 'Notepad++', 'comment' => '', 'manufacturers_id' => 0,
        'softwarecategories_id' => 0, 'users_id_tech' => 0, 'locations_id' => 0, 'date' => null];

    (new GlpiSyncService)->sync(
        equipmentGlpiMock([$software(10), $software(11)]),
        equipmentMercatorMock([], $log),
        new ApplicationSyncHandler(new ApplicationMapper),
    );

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message) => str_contains($message, '1 item(s) GLPI fusionné(s)'))
        ->once();
});
