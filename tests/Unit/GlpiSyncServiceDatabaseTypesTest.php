<?php

use App\Services\Glpi\Contracts\GlpiClientInterface;
use App\Services\Glpi\Contracts\SyncHandler;
use App\Services\Glpi\GlpiSyncService;
use App\Services\Glpi\Handlers\DatabaseSyncHandler;
use App\Services\Glpi\Mappers\DatabaseMapper;
use App\Services\Mercator\Contracts\MercatorClientInterface;
use Mockery\MockInterface;

// ── Résolution du type de technologie (Database GLPI → DatabaseInstance → type) ──
// cf. SupportsDatabaseInstanceResolution, GlpiSyncService::buildDatabaseInstanceMaps().

function databaseTypesGlpiMock(array $databases, array $instances): MockInterface
{
    $mock = Mockery::mock(GlpiClientInterface::class);

    // Chargement principal (étape 1 de sync()) : expand_dropdowns=1, cf. DatabaseSyncHandler::glpiQueryParams().
    $mock->shouldReceive('getItems')
        ->with('Database', Mockery::on(fn ($p) => ($p['expand_dropdowns'] ?? null) === 1))
        ->andReturn($databases);

    // buildDatabaseInstanceMaps() : DatabaseInstance en expand_dropdowns=1 (type en nom).
    $mock->shouldReceive('getItems')
        ->with('DatabaseInstance', Mockery::on(fn ($p) => ($p['expand_dropdowns'] ?? null) === 1))
        ->andReturn($instances);

    // buildDatabaseInstanceMaps() : Database en expand_dropdowns=0 (databaseinstances_id numérique, cf. issue #8).
    $mock->shouldReceive('getItems')
        ->with('Database', Mockery::on(fn ($p) => ($p['expand_dropdowns'] ?? null) === 0))
        ->andReturn($databases);

    $mock->shouldReceive('getEntityId')->andReturn(null);

    return $mock;
}

function databaseTypesMercatorMock(): MockInterface
{
    $mock = Mockery::mock(MercatorClientInterface::class);
    $mock->shouldReceive('getBuildings')->andReturn([]);
    $mock->shouldReceive('getSites')->andReturn([]);
    $mock->shouldReceive('getAll')->with('databases')->andReturn([]);

    return $mock;
}

it('compose db-id → type via databaseinstances_id et databaseinstancetypes_id', function () {
    $glpi = databaseTypesGlpiMock(
        databases: [
            ['id' => 1, 'name' => 'prod-db', 'databaseinstances_id' => 10],
        ],
        instances: [
            ['id' => 10, 'databaseinstancetypes_id' => 'MariaDB'],
        ],
    );

    $mercator = databaseTypesMercatorMock();

    $created = null;
    $mercator->shouldReceive('create')->andReturnUsing(function (string $ep, array $payload) use (&$created) {
        $created = $payload;

        return ['id' => 99] + $payload;
    });

    (new GlpiSyncService)->sync($glpi, $mercator, new DatabaseSyncHandler(new DatabaseMapper));

    expect($created['type'])->toBe('MariaDB');
});

it('ne produit aucune entrée pour une base dont databaseinstances_id ne matche aucune instance', function () {
    $glpi = databaseTypesGlpiMock(
        databases: [
            ['id' => 1, 'name' => 'orphan-db', 'databaseinstances_id' => 999],
        ],
        instances: [
            ['id' => 10, 'databaseinstancetypes_id' => 'MariaDB'],
        ],
    );

    $mercator = databaseTypesMercatorMock();

    $created = null;
    $mercator->shouldReceive('create')->andReturnUsing(function (string $ep, array $payload) use (&$created) {
        $created = $payload;

        return ['id' => 99] + $payload;
    });

    (new GlpiSyncService)->sync($glpi, $mercator, new DatabaseSyncHandler(new DatabaseMapper));

    expect($created)->not->toHaveKey('type');
});

it('n\'injecte database_types que pour un handler SupportsDatabaseInstanceResolution', function () {
    $glpi = Mockery::mock(GlpiClientInterface::class);
    $glpi->shouldReceive('getItems')->with('Location', Mockery::any())->andReturn([
        ['id' => 1, 'name' => 'Site A', 'comment' => '', 'level' => 0, 'locations_id' => 0],
    ]);
    $glpi->shouldNotReceive('getItems')->with('DatabaseInstance', Mockery::any());
    $glpi->shouldReceive('getEntityId')->andReturn(null);

    $mercator = Mockery::mock(MercatorClientInterface::class);
    $mercator->shouldReceive('getBuildings')->andReturn([]);
    $mercator->shouldReceive('getSites')->andReturn([]);
    $mercator->shouldReceive('getAll')->with('buildings')->andReturn([]);

    $capturedContext = null;

    $handler = new class implements SyncHandler
    {
        public static $capturedContext;

        public function glpiItemType(): string
        {
            return 'Location';
        }

        public function mercatorEndpoint(): string
        {
            return 'buildings';
        }

        public function glpiQueryParams(): array
        {
            return [];
        }

        public function map(array $glpiItem, array $context): array
        {
            self::$capturedContext = $context;

            return ['name' => $glpiItem['name']];
        }

        public function processOrphans(): bool
        {
            return false;
        }

        public function filterItem(array $item): bool
        {
            return true;
        }
    };

    $mercator->shouldReceive('create')->andReturn(['id' => 1]);

    (new GlpiSyncService)->sync($glpi, $mercator, $handler);

    expect($handler::$capturedContext)->not->toHaveKey('database_types');
});

// ── Issue #19 : date de mise en service (Infocom de la Database, à défaut de l'instance) ──

/**
 * Infocom propre de chaque Database (getItem('Database', id, with_infocoms=1)) :
 * id GLPI → use_date (null : pas d'Infocom).
 */
function mockDatabaseInfocoms(MockInterface $glpi, array $useDates): void
{
    foreach ($useDates as $id => $useDate) {
        $glpi->shouldReceive('getItem')
            ->with('Database', $id, Mockery::on(fn ($p) => ($p['with_infocoms'] ?? null) === 1))
            ->andReturn(['id' => $id, '_infocoms' => $useDate === null ? [] : ['use_date' => $useDate]]);
    }
}

it('mappe install_date depuis l\'Infocom de la DatabaseInstance parente', function () {
    $glpi = databaseTypesGlpiMock(
        databases: [
            ['id' => 1, 'name' => 'prod-db', 'databaseinstances_id' => 10],
            ['id' => 2, 'name' => 'prod-db2', 'databaseinstances_id' => 10],
        ],
        instances: [
            ['id' => 10, 'databaseinstancetypes_id' => 'MariaDB'],
        ],
    );
    mockDatabaseInfocoms($glpi, [1 => null, 2 => null]);

    // Un seul appel pour les deux bases de la même instance (dédupliqué).
    $glpi->shouldReceive('getItem')
        ->once()
        ->with('DatabaseInstance', 10, Mockery::on(fn ($p) => ($p['with_infocoms'] ?? null) === 1))
        ->andReturn(['id' => 10, '_infocoms' => ['use_date' => '2020-01-15 00:00:00']]);

    $mercator = databaseTypesMercatorMock();

    $created = [];
    $mercator->shouldReceive('create')->andReturnUsing(function (string $ep, array $payload) use (&$created) {
        $created[$payload['name']] = $payload;

        return ['id' => 90 + count($created)] + $payload;
    });

    (new GlpiSyncService)->sync($glpi, $mercator, new DatabaseSyncHandler(new DatabaseMapper));

    expect($created['prod-db']['install_date'])->toBe('2020-01-15')
        ->and($created['prod-db2']['install_date'])->toBe('2020-01-15');
});

it('n\'envoie pas install_date si l\'Infocom de l\'instance est absent ou en erreur', function (bool $throws) {
    $glpi = databaseTypesGlpiMock(
        databases: [['id' => 1, 'name' => 'prod-db', 'databaseinstances_id' => 10]],
        instances: [['id' => 10, 'databaseinstancetypes_id' => 'MariaDB']],
    );
    mockDatabaseInfocoms($glpi, [1 => null]);
    $expectation = $glpi->shouldReceive('getItem')->with('DatabaseInstance', 10, Mockery::any())->once();
    $throws
        ? $expectation->andThrow(new RuntimeException('HTTP 404'))
        : $expectation->andReturn(['id' => 10, '_infocoms' => []]);

    $mercator = databaseTypesMercatorMock();

    $created = null;
    $mercator->shouldReceive('create')->andReturnUsing(function (string $ep, array $payload) use (&$created) {
        $created = $payload;

        return ['id' => 99] + $payload;
    });

    (new GlpiSyncService)->sync($glpi, $mercator, new DatabaseSyncHandler(new DatabaseMapper));

    expect($created)->not->toHaveKey('install_date')
        ->and($created['type'])->toBe('MariaDB');
})->with([
    'pas d\'Infocom' => [false],
    'instance en erreur' => [true],
]);

it('préfère la date de mise en service de la Database à celle de son instance', function () {
    $glpi = databaseTypesGlpiMock(
        databases: [
            ['id' => 1, 'name' => 'own-date-db', 'databaseinstances_id' => 10],
            ['id' => 2, 'name' => 'fallback-db', 'databaseinstances_id' => 10],
            ['id' => 3, 'name' => 'no-instance-db', 'databaseinstances_id' => 0],
        ],
        instances: [['id' => 10, 'databaseinstancetypes_id' => 'MariaDB']],
    );
    mockDatabaseInfocoms($glpi, [1 => '2023-03-10 00:00:00', 2 => '0000-00-00', 3 => '2024-09-01']);
    $glpi->shouldReceive('getItem')
        ->once()
        ->with('DatabaseInstance', 10, Mockery::any())
        ->andReturn(['id' => 10, '_infocoms' => ['use_date' => '2020-01-15']]);

    $mercator = databaseTypesMercatorMock();

    $created = [];
    $mercator->shouldReceive('create')->andReturnUsing(function (string $ep, array $payload) use (&$created) {
        $created[$payload['name']] = $payload;

        return ['id' => 90 + count($created)] + $payload;
    });

    (new GlpiSyncService)->sync($glpi, $mercator, new DatabaseSyncHandler(new DatabaseMapper));

    expect($created['own-date-db']['install_date'])->toBe('2023-03-10')
        ->and($created['fallback-db']['install_date'])->toBe('2020-01-15')
        ->and($created['no-instance-db']['install_date'])->toBe('2024-09-01');
});

it('se replie sur l\'instance si l\'Infocom de la Database est en erreur', function () {
    $glpi = databaseTypesGlpiMock(
        databases: [['id' => 1, 'name' => 'prod-db', 'databaseinstances_id' => 10]],
        instances: [['id' => 10, 'databaseinstancetypes_id' => 'MariaDB']],
    );
    $glpi->shouldReceive('getItem')->with('Database', 1, Mockery::any())->andThrow(new RuntimeException('HTTP 500'));
    $glpi->shouldReceive('getItem')
        ->with('DatabaseInstance', 10, Mockery::any())
        ->andReturn(['id' => 10, '_infocoms' => ['use_date' => '2020-01-15']]);

    $mercator = databaseTypesMercatorMock();

    $created = null;
    $mercator->shouldReceive('create')->andReturnUsing(function (string $ep, array $payload) use (&$created) {
        $created = $payload;

        return ['id' => 99] + $payload;
    });

    (new GlpiSyncService)->sync($glpi, $mercator, new DatabaseSyncHandler(new DatabaseMapper));

    expect($created['install_date'])->toBe('2020-01-15');
});
