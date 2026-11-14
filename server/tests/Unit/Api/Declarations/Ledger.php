<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `ledger` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson`
 * always, and says its answer status, `firstParty`, `ownTransactions`, `rateLimitTarget` and
 * `idempotencyKeyRequired` only where they hold: one it leaves out reads as the walk's default.
 */
final class Ledger
{
    /** @var array<string, array{permission: string, rateLimitClass: string, freshProof: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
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
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
        'confirmCreditPayout' => [
            'permission' => 'money.credit.payOut',
            'rateLimitClass' => 'admin',
            'freshProof' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => true,
            'refusals' => ['notEnoughCredit', 'payoutOrderLapsed'],
            'answerStatus' => 201,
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
        'listPersonCreditPayoutOrders' => [
            'permission' => 'money.credit.payOut',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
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
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => true,
            'refusals' => ['currencyRefused', 'notEnoughCredit'],
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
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
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
        'readCreditPayoutOrder' => [
            'permission' => 'money.credit.payOut',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readInvoice' => [
            'permission' => 'money.invoice.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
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
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
    ];
}
