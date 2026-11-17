<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `payments` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson`
 * always, and says the classes of its path's person it asks (`pathPersonClasses`), its answer status,
 * `firstParty`, `ownTransactions`, `rateLimitTarget` and `idempotencyKeyRequired` only where they hold:
 * one it leaves out reads as the walk's default.
 */
final class Payments
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'listPersonPaymentMethods' => [
            'permission' => 'money.paymentMethod.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'payInvoiceWithSavedMethod' => [
            'permission' => 'money.invoice.pay',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'recentForOthers',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => true,
            'refusals' => ['currencyRefused', 'inChargeElsewhere', 'noSavedMethod', 'nothingOwed', 'pluginNotOffered', 'termEnded'],
            'answerStatus' => 202,
            'idempotencyKeyRequired' => true,
        ],
        'listCharges' => [
            'permission' => 'money.payment.list',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readCharge' => [
            'permission' => 'money.payment.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'recordHandedOverMethods' => [
            'permission' => 'money.switch.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['pluginNotOffered'],
            'answerStatus' => 202,
        ],
        'settleChargeByHand' => [
            'permission' => 'money.charge.settleByHand',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => true,
            'refusals' => ['chargeNotStuck'],
            'idempotencyKeyRequired' => true,
        ],
        'removePaymentMethod' => [
            'permission' => 'money.paymentMethod.change',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
    ];
}
