<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `accessCards` declares, written by hand: the table the route walk
 * holds every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row
 * here, and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson`
 * always, and says its answer status, `firstParty`, `ownTransactions`, `rateLimitTarget` and
 * `idempotencyKeyRequired` only where they hold: one it leaves out reads as the walk's default.
 */
final class AccessCards
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'listAccessCards' => [
            'permission' => 'access.accessCard.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'assignAccessCard' => [
            'permission' => 'access.accessCard.assign',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['accessCardTaken', 'signInNotSetUp', 'unknownReference'],
            'answerStatus' => 201,
        ],
        'unassignAccessCard' => [
            'permission' => 'access.accessCard.unassign',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'recentForOthers',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
    ];
}
