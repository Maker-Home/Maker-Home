<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `ledger` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose.
 */
final class Ledger
{
    /** @var array<string, array{permission: string, rateLimitClass: string, freshProof: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, idempotencyKey: bool, refusals: list<string>}> */
    public const array OPERATIONS = [
        'adjustInvoice' => [
            'permission' => 'money.invoice.adjust',
            'rateLimitClass' => 'admin',
            'freshProof' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => true,
            'refusals' => ['currencyRefused', 'nothingOwed', 'unknownReference'],
        ],
        'confirmCreditPayout' => [
            'permission' => 'money.credit.payOut',
            'rateLimitClass' => 'admin',
            'freshProof' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => true,
            'refusals' => ['notEnoughCredit'],
        ],
        'listInvoices' => [
            'permission' => 'money.invoice.list',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPayments' => [
            'permission' => 'money.payment.list',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPersonInvoices' => [
            'permission' => 'money.invoice.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPersonPayments' => [
            'permission' => 'money.payment.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'orderCreditPayout' => [
            'permission' => 'money.credit.payOut',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => true,
            'refusals' => ['currencyRefused', 'notEnoughCredit'],
        ],
        'raiseInvoice' => [
            'permission' => 'money.invoice.raise',
            'rateLimitClass' => 'admin',
            'freshProof' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['currencyRefused', 'notFound', 'priceUnavailable', 'unknownReference'],
        ],
        'readInvoice' => [
            'permission' => 'money.invoice.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'payLink', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readPayment' => [
            'permission' => 'money.payment.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readPersonBalance' => [
            'permission' => 'money.invoice.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'recordOutsidePayment' => [
            'permission' => 'money.payment.recordOutside',
            'rateLimitClass' => 'admin',
            'freshProof' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => true,
            'refusals' => ['currencyRefused', 'nothingOwed'],
        ],
    ];
}
