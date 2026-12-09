<?php

use App\Services\Glpi\Contracts\GlpiClientInterface;
use App\Services\Glpi\GlpiSyncService;
use App\Services\Glpi\Handlers\ApplianceSyncHandler;
use App\Services\Glpi\Handlers\PeripheralSyncHandler;
use App\Services\Glpi\Handlers\PhoneSyncHandler;
use App\Services\Glpi\Mappers\ApplianceMapper;
use App\Services\Glpi\Mappers\PeripheralMapper;
use App\Services\Glpi\Mappers\PhoneMapper;
use App\Services\Mercator\Contracts\MercatorClientInterface;
use App\Services\Mercator\MercatorClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;

// ── Compatibilité : Mercator avec ou sans owner_id / responsible_id ───────────
// TODO(2027-06) : supprimer avec la compatibilité (cf. GlpiSyncService::detectOwnershipSupport()).

function capabilityGlpi(array $itemsByType, array &$fetched = []): MockInterface
{
    $mock = Mockery::mock(GlpiClientInterface::class);
    $mock->shouldReceive('getItems')->andReturnUsing(function (string $type) use ($itemsByType, &$fetched) {
        $fetched[] = $type;

        return $itemsByType[$type] ?? [];
    });
    $mock->shouldReceive('getItem')->andReturn([]);
    $mock->shouldReceive('getEntityId')->andReturn(null);

    return $mock;
}

function capabilityMercator(array $collections, array &$created): MockInterface
{
    $mock = Mockery::mock(MercatorClientInterface::class);
    $mock->shouldReceive('getBuildings')->andReturn([]);
    $mock->shouldReceive('getSites')->andReturn([]);
    $mock->shouldReceive('getAll')->andReturnUsing(fn (string $ep) => $collections[$ep] ?? []);
    $mock->shouldReceive('create')->andReturnUsing(function (string $ep, array $payload) use (&$created) {
        $created[$ep][$payload['name']] = $payload;

        return ['id' => 900];
    });
    $mock->shouldReceive('update')->andReturn([]);

    return $mock;
}

$referential = [
    'Entity' => [['id' => 0, 'name' => 'Entité racine', 'completename' => 'Entité racine']],
    'Group' => [['id' => 4, 'name' => 'Support', 'completename' => 'Support']],
    'Peripheral' => [['id' => 7, 'name' => 'Imprimante', 'entities_id' => 'Entité racine', 'users_id_tech' => 'jdupont', 'groups_id_tech' => 'Support']],
];
$entities = [['id' => 20, 'name' => 'Entité racine', 'ext_refs' => '{GLPI-Entity}0'], ['id' => 30, 'name' => 'Support', 'ext_refs' => '{GLPI-Group}4']];

it('renseigne owner_id / responsible_id sur un Mercator récent (clés présentes)', function () use ($referential, $entities) {
    $created = [];

    (new GlpiSyncService)->sync(capabilityGlpi($referential), capabilityMercator([
        'entities' => $entities,
        'peripherals' => [['id' => 1, 'name' => 'Autre', 'owner_id' => null, 'responsible_id' => null]],
    ], $created), new PeripheralSyncHandler(new PeripheralMapper));

    expect($created['peripherals']['Imprimante'])->toMatchArray(['owner_id' => 20, 'responsible_id' => 30])
        ->not->toHaveKey('responsible');
});

it('garde le responsable texte sur un Mercator ancien, avec un warning par endpoint', function () use ($referential, $entities) {
    Log::spy();
    $created = [];
    $fetched = [];
    $glpi = capabilityGlpi($referential, $fetched);
    $mercator = capabilityMercator([
        'entities' => $entities,
        'peripherals' => [['id' => 1, 'name' => 'Autre', 'responsible' => 'x']],
    ], $created);
    $service = new GlpiSyncService;

    $service->sync($glpi, $mercator, new PeripheralSyncHandler(new PeripheralMapper));
    $service->sync($glpi, $mercator, new PeripheralSyncHandler(new PeripheralMapper));

    expect($created['peripherals']['Imprimante'])->toHaveKey('responsible', 'jdupont')
        ->not->toHaveKey('owner_id')->not->toHaveKey('responsible_id')
        ->and($created['peripherals']['Imprimante']['description'])->toBe('"Groupes techniques" : "Support"')
        // Référentiel GLPI inutile : jamais chargé.
        ->and($fetched)->not->toContain('Entity')->not->toContain('Group');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn ($m) => str_contains($m, '[peripherals] Mercator ne gère pas owner_id / responsible_id'))
        ->once();
});

it('reprend la détection d\'un autre endpoint quand l\'endpoint est vide', function () use ($referential, $entities) {
    $created = [];
    $glpi = capabilityGlpi($referential + ['Phone' => [['id' => 2, 'name' => 'TEL-1', 'entities_id' => 'Entité racine']]]);
    $mercator = capabilityMercator([
        'entities' => $entities,
        'peripherals' => [['id' => 1, 'name' => 'Autre']],
    ], $created);
    $service = new GlpiSyncService;

    $service->sync($glpi, $mercator, new PeripheralSyncHandler(new PeripheralMapper));
    $service->sync($glpi, $mercator, new PhoneSyncHandler(new PhoneMapper));

    expect($created['phones']['TEL-1'])->not->toHaveKey('owner_id');
});

it('suppose un Mercator récent quand rien ne permet de détecter, et le journalise', function () use ($referential, $entities) {
    Log::spy();
    $created = [];

    (new GlpiSyncService)->sync(capabilityGlpi($referential), capabilityMercator(['entities' => $entities], $created), new PeripheralSyncHandler(new PeripheralMapper));

    expect($created['peripherals']['Imprimante'])->toHaveKey('owner_id', 20);
    Log::shouldHaveReceived('info')->withArgs(fn ($m) => str_contains($m, 'version récente de Mercator supposée'))->once();
});

it('ne détecte rien pour les Appliance en mode activities (pas de owner_id côté Mercator)', function () {
    config(['glpi.appliance_mercator_endpoint' => 'activities']);
    Log::spy();
    $created = [];
    $fetched = [];

    (new GlpiSyncService)->sync(
        capabilityGlpi(['Appliance' => [['id' => 3, 'name' => 'Paie', 'users_id_tech' => 'jdupont', 'entities_id' => 'Entité racine']]], $fetched),
        capabilityMercator(['activities' => [['id' => 1, 'name' => 'Compta', 'responsible' => 'x']]], $created),
        new ApplianceSyncHandler(new ApplianceMapper)
    );

    expect($created['activities']['Paie'])->toBe(['name' => 'Paie', 'responsible' => 'jdupont', 'ext_refs' => '{GLPI}3'])
        ->and($fetched)->toBe(['Appliance']);
    Log::shouldNotHaveReceived('warning', [Mockery::on(fn ($m) => str_contains($m, 'owner_id'))]);
});

it('détecte la version de Mercator à travers l\'API HTTP (ancien puis récent)', function (array $existing, array $expected, array $absent) use ($referential, $entities) {
    $posted = [];

    Http::fake(function (Request $request) use ($existing, $entities, &$posted) {
        $path = parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            $path === '/api/login' => Http::response(['access_token' => 'tok']),
            $request->method() === 'POST' => Http::response(['id' => 900] + ($posted[] = $request->data()), 201),
            $path === '/api/peripherals' => Http::response($existing),
            $path === '/api/entities' => Http::response($entities),
            default => Http::response([]),
        };
    });

    $mercator = new MercatorClient(['url' => 'http://mercator.test', 'login' => 'a', 'password' => 'b']);
    $mercator->authenticate();

    (new GlpiSyncService)->sync(capabilityGlpi($referential), $mercator, new PeripheralSyncHandler(new PeripheralMapper));

    expect($posted[0])->toMatchArray($expected);
    foreach ($absent as $key) {
        expect($posted[0])->not->toHaveKey($key);
    }
})->with([
    'Mercator ancien' => [
        [['id' => 1, 'name' => 'Autre', 'responsible' => 'x', 'ext_refs' => null]],
        ['responsible' => 'jdupont'],
        ['owner_id', 'responsible_id'],
    ],
    'Mercator récent' => [
        [['id' => 1, 'name' => 'Autre', 'owner_id' => 20, 'responsible_id' => null, 'ext_refs' => null]],
        ['owner_id' => 20, 'responsible_id' => 30],
        ['responsible'],
    ],
]);
