<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `pricing` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson`
 * always, and says its answer status, `firstParty`, `ownTransactions`, `rateLimitTarget` and
 * `idempotencyKeyRequired` only where they hold: one it leaves out reads as the walk's default.
 */
final class Pricing
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'addTaxRate' => [
            'permission' => 'money.taxTable.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
            'answerStatus' => 201,
        ],
        'changeDiscountCode' => [
            'permission' => 'money.discountCode.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['unknownReference'],
        ],
        'changeTaxClass' => [
            'permission' => 'money.taxTable.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['taxRateNeeded'],
        ],
        'createDiscountCode' => [
            'permission' => 'money.discountCode.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['codeTaken', 'currencyRefused', 'unknownReference'],
            'answerStatus' => 201,
        ],
        'listDiscountCodeClaims' => [
            'permission' => 'money.discountCode.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listDiscountCodes' => [
            'permission' => 'money.discountCode.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'quotePrice' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicWriting',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['codeRefused', 'currencyRefused', 'priceUnavailable', 'unknownReference'],
        ],
        'readDiscountCode' => [
            'permission' => 'money.discountCode.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readTaxTable' => [
            'permission' => 'money.taxTable.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'releaseDiscountCodeClaim' => [
            'permission' => 'money.discountCode.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'setLineTypeTaxClass' => [
            'permission' => 'money.taxTable.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['unknownReference'],
        ],
        'setServiceTaxClass' => [
            'permission' => 'money.taxTable.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['unknownReference'],
        ],
    ];
}
