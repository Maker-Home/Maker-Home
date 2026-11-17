<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `recurringItems` declares, written by hand: the table the route walk
 * holds every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson` always,
 * and says its answer status, `firstParty`, `ownTransactions`, `rateLimitTarget` and
 * `idempotencyKeyRequired` only where they hold: one it leaves out reads as the walk's default.
 */
final class RecurringItems
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'assignItem' => [
            'permission' => 'members.recurringItem.assign',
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
            'permission' => 'members.itemUnit.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['recurringItemStillRuns', 'unitNotHeld'],
            'idempotencyKeyRequired' => true,
        ],
        'endRecurringItem' => [
            'permission' => 'members.recurringItem.take',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'stopDonationLink'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['account', 'name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPersonRecurringItems' => [
            'permission' => 'members.recurringItem.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listRecurringItems' => [
            'permission' => 'members.recurringItem.list',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['unknownReference'],
        ],
        'previewItemTake' => [
            'permission' => 'members.recurringItem.take',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['currencyRefused', 'notInGoodStanding', 'priceUnavailable', 'unknownReference'],
        ],
        'readRecurringItem' => [
            'permission' => 'members.recurringItem.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken', 'stopDonationLink'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['account', 'name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readItemUnit' => [
            'permission' => 'members.itemUnit.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'takeItem' => [
            'permission' => 'members.recurringItem.take',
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
