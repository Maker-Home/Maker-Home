<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `classRequests` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here, and a
 * declaration changed on a route is changed here too, on purpose. A row holds `namesPerson` always, and
 * says its answer status only where it declares one: one it leaves out reads as the walk's default.
 */
final class ClassRequests
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'changeClassRequest' => [
            'permission' => 'events.classRequest.manage',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['alreadyRequested', 'classScheduled', 'unknownReference'],
        ],
        'listClassRequests' => [
            'permission' => 'events.classRequest.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPersonClassRequests' => [
            'permission' => 'events.classRequest.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'requestClass' => [
            'permission' => 'events.classRequest.request',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => true,
            'refusals' => ['alreadyRequested', 'audienceExcludes', 'classScheduled', 'overLimit', 'unknownReference'],
            'answerStatus' => 201,
        ],
        'withdrawClassRequest' => [
            'permission' => 'events.classRequest.manage',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
    ];
}
