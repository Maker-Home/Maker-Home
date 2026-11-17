<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `paymentReports` declares, written by hand: the table the route walk
 * holds every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row
 * here, and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson`
 * always, and says the classes of its path's person it asks (`pathPersonClasses`), its answer status and
 * `idempotencyKeyRequired` only where they hold: one it leaves out reads as the walk's default.
 */
final class PaymentReports
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'setPaymentCompanyReference' => [
            'permission' => 'money.payment.refund',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => false,
            'refusals' => ['chargeNotMatched', 'notRefundableHere', 'pluginNotOffered', 'refundUnderWay', 'unavailable'],
        ],
        'orderRefund' => [
            'permission' => 'money.payment.refund',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => true,
            'refusals' => ['currencyRefused', 'notRefundableHere', 'paidThroughStays', 'partRefundNotOffered', 'paymentDisputed', 'pluginNotOffered', 'refundTooLarge', 'unknownReference'],
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
        'listRefundOrders' => [
            'permission' => 'money.payment.list',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readRefundOrder' => [
            'permission' => 'money.payment.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'confirmRefundOrder' => [
            'permission' => 'money.payment.refund',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => true,
            'refusals' => ['paymentDisputed', 'refundOrderLapsed', 'refundTooLarge'],
            'answerStatus' => 202,
            'idempotencyKeyRequired' => true,
        ],
        'settleRefundByHand' => [
            'permission' => 'money.payment.refund',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => true,
            'refusals' => ['refundNotStuck'],
            'idempotencyKeyRequired' => true,
        ],
        'listDisputes' => [
            'permission' => 'money.dispute.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readDispute' => [
            'permission' => 'money.dispute.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'addDisputeNote' => [
            'permission' => 'money.dispute.work',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => true,
            'refusals' => [],
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
    ];
}
