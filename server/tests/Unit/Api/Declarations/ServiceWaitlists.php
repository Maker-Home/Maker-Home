<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `serviceWaitlists` declares, written by hand: the table the route walk
 * holds every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson` always,
 * and says its answer status, `firstParty`, `ownTransactions`, `rateLimitTarget` and
 * `idempotencyKeyRequired` only where they hold: one it leaves out reads as the walk's default.
 */
final class ServiceWaitlists
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'joinServiceWaitlist' => [
            'permission' => 'members.serviceWaitlist.join',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['account', 'name'],
            'idempotencyKey' => true,
            'refusals' => ['notInGoodStanding', 'serviceNotFull', 'serviceNotNumbered', 'unknownReference'],
            'answerStatus' => 201,
        ],
        'leaveServiceWaitlist' => [
            'permission' => 'members.serviceWaitlist.leave',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['account', 'name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPersonServiceWaitlistEntries' => [
            'permission' => 'members.serviceWaitlist.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listServiceWaitlistEntries' => [
            'permission' => 'members.serviceHolding.list',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readServiceWaitlistEntry' => [
            'permission' => 'members.serviceWaitlist.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['account', 'name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
    ];
}
