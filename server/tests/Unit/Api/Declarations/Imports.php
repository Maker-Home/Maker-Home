<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `imports` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose.
 */
final class Imports
{
    /** @var array<string, array{permission: string, rateLimitClass: string, freshProof: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, idempotencyKey: bool, refusals: list<string>}> */
    public const array OPERATIONS = [
        'linkImportedRecord' => [
            'permission' => 'system.import.run',
            'rateLimitClass' => 'admin',
            'freshProof' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['runInProgress', 'unavailable', 'unknownReference'],
        ],
        'listImportRuns' => [
            'permission' => 'system.import.view',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listUnplacedRecords' => [
            'permission' => 'system.import.view',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readImportRun' => [
            'permission' => 'system.import.view',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readPersonImportRefresh' => [
            'permission' => 'members.person.refresh',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'refreshPersonFromImport' => [
            'permission' => 'members.person.refresh',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['runInProgress'],
        ],
        'settleGoneImportRecord' => [
            'permission' => 'system.import.run',
            'rateLimitClass' => 'admin',
            'freshProof' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['inChargeElsewhere', 'runInProgress', 'stillDependedOn', 'unavailable', 'unknownReference'],
        ],
        'startImportRun' => [
            'permission' => 'system.import.run',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['runInProgress', 'unknownReference'],
        ],
        'unlinkImportedRecord' => [
            'permission' => 'system.import.run',
            'rateLimitClass' => 'admin',
            'freshProof' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => ['runInProgress', 'unavailable'],
        ],
    ];
}
