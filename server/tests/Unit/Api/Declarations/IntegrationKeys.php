<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `integrationKeys` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson`
 * always, and says its answer status, `firstParty`, `ownTransactions`, `rateLimitTarget` and
 * `idempotencyKeyRequired` only where they hold: one it leaves out reads as the walk's default.
 */
final class IntegrationKeys
{
    /** @var array<string, array{permission: string, rateLimitClass: string, freshProof: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'changeIntegrationKey' => [
            'permission' => 'system.integrationKey.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'clearIntegrationKeyDemonstration' => [
            'permission' => 'system.integrationKey.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listIntegrationKeys' => [
            'permission' => 'system.integrationKey.view',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'makeIntegrationKey' => [
            'permission' => 'system.integrationKey.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['endDateNeeded', 'exportPermissionNeeded', 'permissionNotHeld', 'personOnlyPermission', 'unknownReference'],
            'answerStatus' => 201,
        ],
        'readCurrentIntegrationKey' => [
            'permission' => 'public',
            'rateLimitClass' => 'integration',
            'freshProof' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            // Public, since no permission is every key's: its own code refuses a call that brought no key.
            'refusals' => ['noCredential'],
        ],
        'readIntegrationKey' => [
            'permission' => 'system.integrationKey.view',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'replaceIntegrationKey' => [
            'permission' => 'system.integrationKey.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['endDateNeeded', 'exportPermissionNeeded', 'permissionNotHeld', 'personOnlyPermission'],
            'answerStatus' => 201,
        ],
        'revokeIntegrationKey' => [
            'permission' => 'system.integrationKey.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'setIntegrationKeyDemonstration' => [
            'permission' => 'system.integrationKey.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'setIntegrationKeyScreen' => [
            'permission' => 'system.integrationKey.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
    ];
}
