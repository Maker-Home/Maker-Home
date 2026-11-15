<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `roles` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson`
 * always, and says the classes of its path's person it asks (`pathPersonClasses`), its answer status,
 * `firstParty`, `ownTransactions`, `rateLimitTarget` and `idempotencyKeyRequired` only where they hold:
 * one it leaves out reads as the walk's default.
 */
final class Roles
{
    /** @var array<string, array{permission: string, rateLimitClass: string, freshProof: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'changeGivenRole' => [
            'permission' => 'system.globalAdmin',
            'rateLimitClass' => 'admin',
            'freshProof' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name', 'roles'],
            'idempotencyKey' => false,
            'refusals' => ['lastSystemAdmin', 'limitNotAllowed', 'ownRoles', 'roleAlreadyHeld', 'unknownReference'],
        ],
        'changeRole' => [
            'permission' => 'system.globalAdmin',
            'rateLimitClass' => 'admin',
            'freshProof' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['lastSystemAdmin', 'ownRoles'],
        ],
        'createRole' => [
            'permission' => 'system.globalAdmin',
            'rateLimitClass' => 'admin',
            'freshProof' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
            'answerStatus' => 201,
        ],
        'endGivenRole' => [
            'permission' => 'system.globalAdmin',
            'rateLimitClass' => 'admin',
            'freshProof' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['lastSystemAdmin', 'ownRoles'],
        ],
        'giveRole' => [
            'permission' => 'system.globalAdmin',
            'rateLimitClass' => 'admin',
            'freshProof' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name', 'roles'],
            'idempotencyKey' => false,
            'refusals' => ['limitNotAllowed', 'ownRoles', 'roleAlreadyHeld', 'unknownReference'],
            'answerStatus' => 201,
        ],
        'listGivenRoles' => [
            'permission' => 'system.role.view',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPermissionHolders' => [
            'permission' => 'system.role.view',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPermissions' => [
            'permission' => 'system.role.view',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPersonGivenRoles' => [
            'permission' => 'system.role.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPersonPermissions' => [
            'permission' => 'system.role.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listRoles' => [
            'permission' => 'system.role.view',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readRole' => [
            'permission' => 'system.role.view',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'retireRole' => [
            'permission' => 'system.globalAdmin',
            'rateLimitClass' => 'admin',
            'freshProof' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['noticesGoToRole', 'roleStillHeld'],
        ],
    ];
}
