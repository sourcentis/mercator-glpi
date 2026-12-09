<?php

use App\Services\Glpi\Contracts\GlpiClientInterface;
use App\Services\Glpi\GlpiSyncService;
use App\Services\Glpi\Handlers\EntitySyncHandler;
use App\Services\Glpi\Handlers\GroupSyncHandler;
use App\Services\Glpi\Mappers\EntityMapper;
use App\Services\Glpi\Mappers\GroupMapper;
use App\Services\Mercator\Contracts\MercatorClientInterface;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;

// ── Entités et groupes GLPI → Entités Mercator (endpoint "entities") ──────────

function entitiesGlpi(array $items, ?int $entityId = null, array $entityById = []): MockInterface
{
    $mock = Mockery::mock(GlpiClientInterface::class);
    $mock->shouldReceive('getItems')->andReturn($items);
    $mock->shouldReceive('getEntityId')->andReturn($entityId);
    $mock->shouldReceive('getItem')->andReturnUsing(fn (string $type, int $id) => $entityById[$id] ?? []);

    return $mock;
}

/**
 * Mercator "entities" en mémoire : create/update modifient $store, comme le ferait l'API.
 */
function entitiesMercator(array &$store, array &$calls): MockInterface
{
    $mock = Mockery::mock(MercatorClientInterface::class);
    $mock->shouldReceive('getBuildings')->andReturn([]);
    $mock->shouldReceive('getSites')->andReturn([]);
    $mock->shouldReceive('getAll')->with('entities')->andReturnUsing(fn () => array_values($store));
    $mock->shouldReceive('create')->andReturnUsing(function (string $ep, array $payload) use (&$store, &$calls) {
        $id = 100 + count($store);
        $store[$id] = ['id' => $id] + $payload;
        $calls[] = ['create', $id, $payload];

        return $store[$id];
    });
    $mock->shouldReceive('update')->andReturnUsing(function (string $ep, int $id, array $payload) use (&$store, &$calls) {
        $store[$id] = $payload + $store[$id];
        $calls[] = ['update', $id, $payload];

        return $store[$id];
    });
    $mock->shouldNotReceive('delete');

    return $mock;
}

function entityHandler(): EntitySyncHandler
{
    return new EntitySyncHandler(new EntityMapper);
}

function groupHandler(): GroupSyncHandler
{
    return new GroupSyncHandler(new GroupMapper);
}

$glpiEntities = [
    // Ordre volontairement inversé : le service trie par level.
    ['id' => 2, 'name' => 'Comptabilité', 'completename' => 'Entité racine > Filiale A > Comptabilité', 'entities_id' => 1, 'level' => 3],
    ['id' => 1, 'name' => 'Filiale A', 'completename' => 'Entité racine > Filiale A', 'entities_id' => 0, 'level' => 2],
    ['id' => 0, 'name' => 'Entité racine', 'completename' => 'Entité racine', 'entities_id' => null, 'level' => 1],
];

it('crée les entités parents avant les enfants et résout parent_entity_id', function () use ($glpiEntities) {
    $store = [];
    $calls = [];

    $stats = (new GlpiSyncService)->sync(entitiesGlpi($glpiEntities), entitiesMercator($store, $calls), entityHandler());

    expect($stats['created'])->toBe(3)
        ->and(array_column(array_column($calls, 2), 'name'))->toBe(['Entité racine', 'Filiale A', 'Comptabilité'])
        ->and($store[100])->toMatchArray(['parent_entity_id' => null, 'ext_refs' => '{GLPI-Entity}0'])
        ->and($store[101])->toMatchArray(['parent_entity_id' => 100, 'ext_refs' => '{GLPI-Entity}1'])
        ->and($store[102])->toMatchArray(['parent_entity_id' => 101, 'ext_refs' => '{GLPI-Entity}2']);
});

it('est idempotent : un second run ne crée rien', function () use ($glpiEntities) {
    $store = [];
    $calls = [];
    $service = new GlpiSyncService;
    $service->sync(entitiesGlpi($glpiEntities), entitiesMercator($store, $calls), entityHandler());

    $calls = [];
    $stats = $service->sync(entitiesGlpi($glpiEntities), entitiesMercator($store, $calls), entityHandler());

    expect($stats['created'])->toBe(0)
        ->and($stats['updated'])->toBe(3)
        ->and($store)->toHaveCount(3);
});

it('ne crée aucune entité en dry-run et ne résout pas de parent fictif', function () use ($glpiEntities) {
    $store = [];
    $calls = [];

    $stats = (new GlpiSyncService)->sync(entitiesGlpi($glpiEntities), entitiesMercator($store, $calls), entityHandler(), true);

    expect($stats['created'])->toBe(3)->and($calls)->toBe([]);
});

it("ne synchronise que l'entité configurée (--entity) et ses descendantes", function () use ($glpiEntities) {
    $store = [];
    $calls = [];
    $items = [...$glpiEntities, ['id' => 9, 'name' => 'Filiale AB', 'completename' => 'Entité racine > Filiale AB', 'entities_id' => 0, 'level' => 2]];

    (new GlpiSyncService)->sync(
        entitiesGlpi($items, 1, [1 => ['id' => 1, 'completename' => 'Entité racine > Filiale A']]),
        entitiesMercator($store, $calls),
        entityHandler()
    );

    expect(array_column($store, 'name'))->toBe(['Filiale A', 'Comptabilité'])
        // Le parent (racine) est hors périmètre : pas de parent_entity_id.
        ->and($store[100]['parent_entity_id'])->toBeNull()
        ->and($store[101]['parent_entity_id'])->toBe(100);
});

it("utilise le chemin complet pour une entité homonyme d'une autre entité GLPI déjà taguée", function () {
    $store = [50 => ['id' => 50, 'name' => 'Comptabilité', 'ext_refs' => '{GLPI-Entity}2']];
    $calls = [];
    Log::spy();

    (new GlpiSyncService)->sync(entitiesGlpi([
        ['id' => 2, 'name' => 'Comptabilité', 'completename' => 'Racine > A > Comptabilité', 'entities_id' => 1, 'level' => 3],
        ['id' => 3, 'name' => 'Comptabilité', 'completename' => 'Racine > B > Comptabilité', 'entities_id' => 4, 'level' => 3],
    ]), entitiesMercator($store, $calls), entityHandler());

    expect($store[50]['name'])->toBe('Comptabilité')
        ->and($store[101])->toMatchArray(['name' => 'Racine > B > Comptabilité', 'ext_refs' => '{GLPI-Entity}3']);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn ($msg) => str_contains($msg, 'Racine > B > Comptabilité'))
        ->once();
});

it('départage aussi deux homonymes créés dans le même run', function () {
    $store = [];
    $calls = [];

    (new GlpiSyncService)->sync(entitiesGlpi([
        ['id' => 2, 'name' => 'Comptabilité', 'completename' => 'Racine > A > Comptabilité', 'entities_id' => 1, 'level' => 3],
        ['id' => 3, 'name' => 'Comptabilité', 'completename' => 'Racine > B > Comptabilité', 'entities_id' => 4, 'level' => 3],
    ]), entitiesMercator($store, $calls), entityHandler());

    expect(array_column($store, 'name'))->toBe(['Comptabilité', 'Racine > B > Comptabilité']);
});

it('réconcilie un groupe et une entité homonymes sur la même Entité Mercator, avec les deux tags', function () {
    $store = [100 => ['id' => 100, 'name' => 'DSI', 'ext_refs' => '{GLPI-Entity}4']];
    $calls = [];

    $stats = (new GlpiSyncService)->sync(
        entitiesGlpi([['id' => 4, 'name' => 'DSI', 'completename' => 'DSI', 'groups_id' => 0, 'is_assign' => 1, 'level' => 1]]),
        entitiesMercator($store, $calls),
        groupHandler()
    );

    expect($stats['updated'])->toBe(1)
        ->and($store)->toHaveCount(1)
        ->and($store[100]['ext_refs'])->toBe('{GLPI-Entity}4|{GLPI-Group}4');
});

it("ne réconcilie pas un groupe sur l'entité de même id GLPI (tags distincts)", function () {
    $store = [100 => ['id' => 100, 'name' => 'Filiale A', 'ext_refs' => '{GLPI-Entity}4']];
    $calls = [];

    (new GlpiSyncService)->sync(
        entitiesGlpi([['id' => 4, 'name' => 'Support', 'completename' => 'Support', 'groups_id' => 0, 'is_assign' => 1, 'level' => 1]]),
        entitiesMercator($store, $calls),
        groupHandler()
    );

    expect($store[100]['name'])->toBe('Filiale A')
        ->and($store[101])->toMatchArray(['name' => 'Support', 'ext_refs' => '{GLPI-Group}4']);
});

it('ne synchronise que les groupes assignables et ceux de GLPI_GROUPS', function () {
    config(['glpi.groups' => ['Support', '8']]);
    $store = [];
    $calls = [];

    (new GlpiSyncService)->sync(entitiesGlpi([
        ['id' => 4, 'name' => 'Support', 'groups_id' => 0, 'is_assign' => 1, 'level' => 1],
        ['id' => 5, 'name' => 'Utilisateurs', 'groups_id' => 0, 'is_assign' => 0, 'level' => 1],
        ['id' => 6, 'name' => 'Réseau', 'groups_id' => 0, 'is_assign' => 1, 'level' => 1],
        ['id' => 8, 'name' => 'Systèmes', 'groups_id' => 0, 'level' => 1],
        ['id' => 9, 'name' => 'IT', 'completename' => 'IT', 'groups_id' => 0, 'is_assign' => 1, 'level' => 1],
    ]), entitiesMercator($store, $calls), groupHandler());

    expect(array_column($store, 'name'))->toBe(['Support', 'Systèmes']);
});

it("ne supprime jamais une entité, ni celle de l'autre handler, et signale une source disparue", function () {
    $store = [
        100 => ['id' => 100, 'name' => 'Ancienne filiale', 'ext_refs' => '{GLPI-Entity}7'],
        101 => ['id' => 101, 'name' => 'Équipe réseau', 'ext_refs' => '{GLPI-Group}7'],
        102 => ['id' => 102, 'name' => 'Saisie manuelle', 'ext_refs' => null],
    ];
    $calls = [];
    Log::spy();

    $stats = (new GlpiSyncService)->sync(
        entitiesGlpi([['id' => 0, 'name' => 'Entité racine', 'completename' => 'Entité racine', 'level' => 1]]),
        entitiesMercator($store, $calls),
        entityHandler()
    );

    expect($stats)->toMatchArray(['deleted' => 0, 'marked_old' => 0])
        ->and(array_column($store, 'name'))->toContain('Ancienne filiale', 'Équipe réseau', 'Saisie manuelle');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn ($msg) => str_contains($msg, 'entité GLPI disparue') && str_contains($msg, 'Ancienne filiale'))
        ->once();
    Log::shouldNotHaveReceived('warning', [Mockery::on(fn ($msg) => str_contains($msg, 'Équipe réseau') || str_contains($msg, 'Saisie manuelle'))]);
});

it('ne signale pas comme disparue une entité seulement exclue par --entity', function () use ($glpiEntities) {
    $store = [100 => ['id' => 100, 'name' => 'Entité racine', 'ext_refs' => '{GLPI-Entity}0']];
    $calls = [];
    Log::spy();

    (new GlpiSyncService)->sync(
        entitiesGlpi($glpiEntities, 1, [1 => ['id' => 1, 'completename' => 'Entité racine > Filiale A']]),
        entitiesMercator($store, $calls),
        entityHandler()
    );

    Log::shouldNotHaveReceived('warning', [Mockery::on(fn ($msg) => str_contains($msg, 'disparue'))]);
});

it('ignore les entités hors du périmètre cible et range les nouvelles dans le périmètre', function () {
    $store = [100 => ['id' => 100, 'name' => 'Filiale A', 'ext_refs' => '{GLPI-Entity}1', 'perimeter_id' => 9]];
    $calls = [];

    (new GlpiSyncService)->sync(
        entitiesGlpi([['id' => 1, 'name' => 'Filiale A', 'completename' => 'Filiale A', 'level' => 1]]),
        entitiesMercator($store, $calls),
        entityHandler(),
        false,
        2
    );

    expect($store[100]['perimeter_id'])->toBe(9)
        ->and($store[101])->toMatchArray(['name' => 'Filiale A', 'perimeter_id' => 2, 'ext_refs' => '{GLPI-Entity}1']);
});

it("ne répète pas le warning de collision quand l'entité porte déjà son chemin complet", function () {
    $store = [
        50 => ['id' => 50, 'name' => 'Comptabilité', 'ext_refs' => '{GLPI-Entity}2'],
        51 => ['id' => 51, 'name' => 'Racine > B > Comptabilité', 'ext_refs' => '{GLPI-Entity}3'],
    ];
    $calls = [];
    Log::spy();

    (new GlpiSyncService)->sync(entitiesGlpi([
        ['id' => 2, 'name' => 'Comptabilité', 'completename' => 'Racine > A > Comptabilité', 'entities_id' => 1, 'level' => 3],
        ['id' => 3, 'name' => 'Comptabilité', 'completename' => 'Racine > B > Comptabilité', 'entities_id' => 4, 'level' => 3],
    ]), entitiesMercator($store, $calls), entityHandler());

    expect($store[51]['name'])->toBe('Racine > B > Comptabilité')->and($store)->toHaveCount(2);
    Log::shouldNotHaveReceived('warning', [Mockery::on(fn ($m) => str_contains($m, 'déjà pris'))]);
});

it("ne signale aucune source disparue quand un filtre d'entité GLPI est actif", function () {
    // GLPI n'a renvoyé que le périmètre de l'entité 1 : la racine et le groupe tagués dans
    // Mercator sont hors périmètre, pas disparus.
    $store = [
        100 => ['id' => 100, 'name' => 'Entité racine', 'ext_refs' => '{GLPI-Entity}0'],
        101 => ['id' => 101, 'name' => 'DSI', 'ext_refs' => '{GLPI-Group}1'],
    ];
    $calls = [];
    Log::spy();

    (new GlpiSyncService)->sync(
        entitiesGlpi([], 1, [1 => ['id' => 1, 'completename' => 'Entité racine > Filiale A']]),
        entitiesMercator($store, $calls),
        groupHandler()
    );

    Log::shouldNotHaveReceived('warning', [Mockery::on(fn ($msg) => str_contains($msg, 'disparu'))]);
});
