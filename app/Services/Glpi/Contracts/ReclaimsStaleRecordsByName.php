<?php

namespace App\Services\Glpi\Contracts;

/**
 * Complément de DisambiguatesHomonymNames : le repli par nom peut aussi reprendre un
 * enregistrement Mercator tagué d'un id GLPI ABSENT du lot courant — typiquement un
 * équipement supprimé puis recréé dans GLPI sous un nouvel id (cf. issue #26). Le
 * même enregistrement Mercator est conservé (relations, références d'autres sources)
 * au lieu d'être supprimé puis recréé.
 *
 * Un enregistrement tagué d'un item GLPI encore présent n'est jamais repris.
 *
 * Non implémentée par Database (issue #17) : deux bases homonymes sont indépendantes,
 * l'enregistrement d'une base disparue ne doit pas être réattribué.
 */
interface ReclaimsStaleRecordsByName {}
