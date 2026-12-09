<?php

use App\Services\Glpi\Mappers\ApplianceMapper;
use App\Services\Glpi\Mappers\ApplicationMapper;
use App\Services\Glpi\Mappers\DatabaseMapper;
use App\Services\Glpi\Mappers\LocationMapper;
use App\Services\Glpi\Mappers\NetworkDeviceMapper;
use App\Services\Glpi\Mappers\PeripheralMapper;
use App\Services\Glpi\Mappers\PhysicalServerMapper;
use App\Services\Glpi\Mappers\RackMapper;
use App\Services\Glpi\Mappers\SiteMapper;
use App\Services\Glpi\Mappers\WorkstationMapper;
use Illuminate\Support\Facades\Log;

// ── owner_id / responsible_id (Mappers\Concerns\MapsOwnership) ────────────────

function ownershipContext(array $ownership = []): array
{
    return [
        'entities_map' => [
            'tags' => ['{GLPI-Entity}0' => 20, '{GLPI-Entity}1' => 21, '{GLPI-Group}4' => 30, '{GLPI-Group}9' => 31],
            'entity_paths' => ['entité racine' => 0, 'entité racine > filiale a' => 1, 'entité racine > filiale b' => 2],
            'group_names' => ['support' => 4, 'support > réseau' => 9, 'réseau' => 9, 'doublon' => null, 'a > doublon' => 11],
        ],
        'ownership' => $ownership + ['owner' => true, 'responsible' => true, 'supported' => true],
    ];
}

function computer(array $fields = []): array
{
    return $fields + ['id' => 1, 'name' => 'PC-001', 'comment' => '', 'entities_id' => 'Entité racine > Filiale A'];
}

it('renseigne owner_id depuis l\'entité GLPI et responsible_id depuis le groupe technique', function () {
    $payload = (new WorkstationMapper)->map(computer(['groups_id_tech' => 'Support', 'users_id_tech' => 'jdupont']), ownershipContext());

    expect($payload)->toMatchArray([
        'owner_id' => 21,
        'responsible_id' => 30,
        'description' => '"Technicien responsable" : "jdupont"',
    ])->not->toHaveKey('responsible');
});

it('envoie toujours les clés, à null sans entité ni groupe résolus', function () {
    $payload = (new WorkstationMapper)->map(computer(['groups_id_tech' => 0]), ownershipContext());

    expect($payload)->toHaveKey('owner_id', 21)->toHaveKey('responsible_id', null);
});

it('envoie null et journalise un warning (une fois par valeur) si l\'entité ou le groupe est introuvable', function () {
    Log::spy();
    $mapper = new WorkstationMapper;

    $first = $mapper->map(computer(['entities_id' => 'Entité racine > Filiale B', 'groups_id_tech' => 'Inconnu']), ownershipContext());
    $mapper->map(computer(['id' => 2, 'entities_id' => 'Entité racine > Filiale B']), ownershipContext());

    expect($first)->toMatchArray(['owner_id' => null, 'responsible_id' => null]);
    Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'Filiale B') && str_contains($m, '{GLPI-Entity}2'))->once();
    Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, '« Inconnu »'))->once();
});

it('retient le groupe technique de plus petit id GLPI et liste les autres en description', function () {
    $payload = (new WorkstationMapper)->map(computer(['groups_id_tech' => ['Support > Réseau', 'Support']]), ownershipContext());

    expect($payload)->toMatchArray([
        'responsible_id' => 30,
        'description' => '"Autres groupes techniques" : "Support > Réseau"',
    ]);
});

it('ne résout pas un nom de groupe ambigu (API v2 : nom propre seulement)', function () {
    Log::spy();

    $payload = (new WorkstationMapper)->map(computer(['groups_id_tech' => 'Doublon']), ownershipContext());

    expect($payload['responsible_id'])->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'ambigu'))->once();
});

it('accepte des ids bruts (expand_dropdowns=0)', function () {
    $payload = (new WorkstationMapper)->map(computer(['entities_id' => 0, 'groups_id_tech' => [9]]), ownershipContext());

    expect($payload)->toMatchArray(['owner_id' => 20, 'responsible_id' => 31]);
});

it('décode les entités HTML des chemins GLPI (API v1)', function () {
    $context = ownershipContext();
    $context['entities_map']['entity_paths']['r&d'] = 1;

    expect((new WorkstationMapper)->map(computer(['entities_id' => 'R&amp;D']), $context)['owner_id'])->toBe(21);
});

it('n\'envoie pas la clé quand la source est désactivée (GLPI_*_SOURCE=none)', function () {
    $payload = (new WorkstationMapper)->map(
        computer(['groups_id_tech' => 'Support']),
        ownershipContext(['owner' => false, 'responsible' => false])
    );

    expect($payload)->not->toHaveKey('owner_id')->not->toHaveKey('responsible_id')
        ->and($payload['description'])->toBe('"Groupes techniques" : "Support"');
});

it('remplace responsible texte par owner_id / responsible_id', function (object $mapper, array $item) {
    config(['glpi.appliance_mercator_endpoint' => 'applications']);

    $payload = $mapper->map($item + ['users_id_tech' => 'jdupont', 'groups_id_tech' => 'Support', 'entities_id' => 'Entité racine'], ownershipContext());

    expect($payload)->not->toHaveKey('responsible')
        ->toMatchArray(['owner_id' => 20, 'responsible_id' => 30])
        ->and($payload['description'])->toContain('"Technicien responsable" : "jdupont"');
})->with([
    'peripherals' => [new PeripheralMapper, ['id' => 1, 'name' => 'Imprimante']],
    'applications (Software)' => [new ApplicationMapper, ['id' => 1, 'name' => 'Firefox']],
    'applications (Appliance)' => [new ApplianceMapper, ['id' => 1, 'name' => 'Portail RH']],
]);

it('laisse le payload activities inchangé (responsible texte, pas de owner_id)', function () {
    config(['glpi.appliance_mercator_endpoint' => 'activities']);

    $payload = (new ApplianceMapper)->map(['id' => 1, 'name' => 'Paie', 'users_id_tech' => 'jdupont', 'entities_id' => 'Entité racine'], ownershipContext());

    expect($payload)->toBe(['name' => 'Paie', 'responsible' => 'jdupont']);
});

it('applique owner_id et responsible_id aux équipements, racks et serveurs physiques', function (object $mapper) {
    $payload = $mapper->map(computer(['groups_id_tech' => 'Support']), ownershipContext());

    expect($payload)->toMatchArray(['owner_id' => 21, 'responsible_id' => 30]);
})->with([
    'network' => [new NetworkDeviceMapper],
    'rack' => [new RackMapper],
    'physical server' => [new PhysicalServerMapper(new WorkstationMapper)],
]);

it('ne renseigne que owner_id pour les sites et buildings', function () {
    $location = ['id' => 3, 'name' => 'Siège', 'comment' => '', 'locations_id' => 0, 'entities_id' => 'Entité racine'];

    expect((new SiteMapper)->map($location, ownershipContext()))
        ->toBe(['name' => 'Siège', 'description' => null, 'owner_id' => 20])
        ->and((new LocationMapper)->map(['locations_id' => 'Siège'] + $location, ownershipContext()))
        ->toHaveKey('owner_id', 20)->not->toHaveKey('responsible_id');
});

it('ne touche pas à la description des bases de données', function () {
    $payload = (new DatabaseMapper)->map(['id' => 1, 'name' => 'erp', 'users_id_tech' => 'jdupont', 'groups_id_tech' => ['Support', 'Réseau'], 'entities_id' => 'Entité racine'], ownershipContext());

    expect($payload)->toMatchArray(['owner_id' => 20, 'responsible_id' => 30])->not->toHaveKey('description');
});

// ── Mercator antérieur à owner_id / responsible_id (compatibilité) ────────────

it('garde le comportement historique quand Mercator ne gère pas owner_id / responsible_id', function () {
    $context = ownershipContext(['supported' => false]);

    $peripheral = (new PeripheralMapper)->map(['id' => 1, 'name' => 'Imprimante', 'users_id_tech' => 'jdupont', 'entities_id' => 'Entité racine'], $context);
    $workstation = (new WorkstationMapper)->map(computer(['users_id_tech' => 'jdupont', 'groups_id_tech' => 'Support']), $context);

    expect($peripheral)->toHaveKey('responsible', 'jdupont')->not->toHaveKey('owner_id')->not->toHaveKey('responsible_id')
        ->and($workstation)->not->toHaveKey('owner_id')->not->toHaveKey('responsible')
        ->and($workstation['description'])->toBe('"Technicien responsable" : "jdupont"<br>"Groupes techniques" : "Support"');
});
