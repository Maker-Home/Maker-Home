<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `legacySubscriptions` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here, and a
 * declaration changed on a route is changed here too, on purpose.
 */
final class LegacySubscriptions
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'assignHeldPayment' => [
            'permission' => 'money.heldPayment.assign',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['alreadyAssigned', 'currencyRefused', 'inChargeElsewhere', 'membershipEnded', 'unknownReference'],
        ],
        'createLegacySubscription' => [
            'permission' => 'money.legacySubscription.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['alreadyAssigned', 'membershipEnded', 'notFound', 'unknownReference'],
            'answerStatus' => 201,
        ],
        'endLegacySubscription' => [
            'permission' => 'money.legacySubscription.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => false,
            'refusals' => ['paidAfterEnd'],
        ],
        'listLegacySubscriptionReports' => [
            'permission' => 'money.legacySubscription.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listLegacySubscriptions' => [
            'permission' => 'money.legacySubscription.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readHeldPayment' => [
            'permission' => 'money.heldPayment.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readLegacySubscription' => [
            'permission' => 'money.legacySubscription.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'setLegacySubscriptionMembership' => [
            'permission' => 'money.legacySubscription.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => false,
            'refusals' => ['membershipEnded', 'unknownReference'],
        ],
    ];
}
