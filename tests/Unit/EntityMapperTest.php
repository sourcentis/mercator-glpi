<?php

use App\Services\Glpi\Mappers\EntityMapper;
use App\Services\Glpi\Mappers\GroupMapper;

// ── EntityMapper ──────────────────────────────────────────────────────────────

it('mappe une entité GLPI : nom, commentaire et coordonnées dans la description', function () {
    $payload = (new EntityMapper)->map([
        'id' => 3,
        'name' => 'Filiale A',
        'completename' => 'Entité racine > Filiale A',
        'comment' => 'Filiale historique',
        'entities_id' => 0,
        'town' => 'Lyon',
        'phonenumber' => '0102030405',
        'email' => 'contact@filiale.test',
        'admin_email' => 'ignored@filiale.test',
        'cartridges_alert_repeat' => -2,
        'level' => 2,
    ], ['glpi_id_map' => ['0' => 10]]);

    expect($payload)->toBe([
        'name' => 'Filiale A',
        'description' => 'Filiale historique<br>"town" : "Lyon"<br>"phonenumber" : "0102030405"<br>"email" : "contact@filiale.test"',
        'parent_entity_id' => 10,
    ]);
});

it("n'envoie pas de type, pour ne pas écraser un type saisi à la main", function () {
    expect((new EntityMapper)->map(['id' => 1, 'name' => 'Filiale A']))->not->toHaveKey('type');
});

it("traite l'entité racine comme sans parent, quel que soit son entities_id", function (mixed $parent) {
    $payload = (new EntityMapper)->map(['id' => 0, 'name' => 'Entité racine', 'entities_id' => $parent], ['glpi_id_map' => ['0' => 10]]);

    expect($payload['parent_entity_id'])->toBeNull();
})->with([null, -1, 0, '']);

it('résout un enfant direct de la racine (entities_id = 0)', function () {
    expect((new EntityMapper)->parentId(['id' => 5, 'entities_id' => 0]))->toBe(0);
});

it('envoie parent_entity_id null si le parent est absent de Mercator ou créé en dry-run', function () {
    $mapper = new EntityMapper;

    expect($mapper->map(['id' => 5, 'name' => 'Filiale', 'entities_id' => 2], ['glpi_id_map' => []])['parent_entity_id'])->toBeNull()
        ->and($mapper->map(['id' => 5, 'name' => 'Filiale', 'entities_id' => 2], ['glpi_id_map' => ['2' => -2]])['parent_entity_id'])->toBeNull();
});

it('utilise le chemin complet quand le nom est trop court, et tronque à 64 caractères', function () {
    $mapper = new EntityMapper;

    expect($mapper->entityName(['name' => 'IT', 'completename' => 'Siège > IT']))->toBe('Siège > IT')
        ->and($mapper->entityName(['name' => 'IT', 'completename' => 'IT']))->toBeNull()
        ->and(mb_strlen($mapper->entityName(['name' => str_repeat('é', 80)])))->toBe(64)
        ->and($mapper->completenameName(['completename' => 'Racine > '.str_repeat('x', 80)]))->toHaveLength(64);
});

it('décode les entités HTML des noms GLPI (API v1)', function () {
    expect((new EntityMapper)->entityName(['name' => 'R&amp;D']))->toBe('R&D');
});

// ── GroupMapper ───────────────────────────────────────────────────────────────

it('mappe un groupe GLPI et résout son groupe parent', function () {
    $payload = (new GroupMapper)->map([
        'id' => 7,
        'name' => 'Équipe réseau',
        'completename' => 'DSI > Équipe réseau',
        'comment' => ' Astreinte 24/7 ',
        'groups_id' => 4,
        'is_assign' => 1,
    ], ['glpi_id_map' => ['4' => 40]]);

    expect($payload)->toBe([
        'name' => 'Équipe réseau',
        'description' => 'Astreinte 24/7',
        'parent_entity_id' => 40,
    ]);
});

it('traite groups_id = 0 comme un groupe racine', function () {
    expect((new GroupMapper)->map(['id' => 7, 'name' => 'DSI', 'groups_id' => 0, 'comment' => ''], ['glpi_id_map' => ['0' => 1]]))
        ->toBe(['name' => 'DSI', 'description' => null, 'parent_entity_id' => null]);
});
