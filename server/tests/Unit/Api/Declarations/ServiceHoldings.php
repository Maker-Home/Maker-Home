<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `serviceHoldings` declares, written by hand: the table the route walk
 * holds every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson` always,
 * and says its answer status, `firstParty`, `ownTransactions`, `rateLimitTarget` and
 * `idempotencyKeyRequired` only where they hold: one it leaves out reads as the walk's default.
 */
final class ServiceHoldings
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'assignService' => [
            'permission' => 'members.serviceHolding.assign',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['currencyRefused', 'inChargeElsewhere', 'noSavedMethod', 'noUnitFree', 'notFound', 'offerRanOut', 'pluginNotOffered', 'priceUnavailable', 'unknownReference'],
            'answerStatus' => 202,
            'idempotencyKeyRequired' => true,
        ],
        'confirmUnitEmpty' => [
            'permission' => 'members.serviceUnit.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['holdingStillRuns', 'unitNotHeld'],
            'idempotencyKeyRequired' => true,
        ],
        'endServiceHolding' => [
            'permission' => 'members.serviceHolding.take',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['account', 'name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPersonServiceHoldings' => [
            'permission' => 'members.serviceHolding.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listServiceHoldings' => [
            'permission' => 'members.serviceHolding.list',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['unknownReference'],
        ],
        'previewServiceTake' => [
            'permission' => 'members.serviceHolding.take',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['currencyRefused', 'notInGoodStanding', 'priceUnavailable', 'unknownReference'],
        ],
        'readServiceHolding' => [
            'permission' => 'members.serviceHolding.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['account', 'name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readServiceUnit' => [
            'permission' => 'members.serviceUnit.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'takeService' => [
            'permission' => 'members.serviceHolding.take',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'recentForOthers',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => true,
            'refusals' => ['currencyRefused', 'inChargeElsewhere', 'noSavedMethod', 'noUnitFree', 'notFound', 'notInGoodStanding', 'offerRanOut', 'pluginNotOffered', 'priceUnavailable', 'unknownReference'],
            'answerStatus' => 202,
            'idempotencyKeyRequired' => true,
        ],
    ];
}
