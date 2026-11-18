<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `purchases` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here, and a
 * declaration changed on a route is changed here too, on purpose.
 */
final class Purchases
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'readPurchase' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicReading',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'signPurchaseAgreement' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicWriting',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['guardianNeeded', 'purchaseExpired', 'versionNotCurrent'],
        ],
        'setPurchaseDiscountCode' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicWriting',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['codeRefused', 'currencyRefused', 'overLimit', 'paymentUnderWay', 'priceUnavailable', 'purchaseExpired'],
        ],
        'clearPurchaseDiscountCode' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicWriting',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['currencyRefused', 'paymentUnderWay', 'priceUnavailable', 'purchaseExpired'],
        ],
        'setPurchaseDonation' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicWriting',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['codeRefused', 'currencyRefused', 'paymentUnderWay', 'priceUnavailable', 'purchaseExpired', 'unavailable', 'unknownReference'],
        ],
        'clearPurchaseDonation' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicWriting',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['codeRefused', 'currencyRefused', 'paymentUnderWay', 'priceUnavailable', 'purchaseExpired'],
        ],
        'completePurchase' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicWriting',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['accountExists', 'agreementNeeded', 'alreadyMember', 'alreadyRegistered', 'certificationRequired', 'codeRefused', 'eventCanceled', 'eventEnded', 'guestsNotAllowed', 'itemNotOffered', 'paymentNeeded', 'paymentUnderWay', 'purchaseExpired', 'registrationClosed', 'registrationNotHere', 'stillDependedOn', 'unavailable'],
        ],
        'cancelPurchase' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicWriting',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['paymentUnderWay'],
        ],
        'startPurchaseCheckout' => [
            'permission' => 'public',
            'rateLimitClass' => 'checkout',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['accountExists', 'agreementNeeded', 'alreadyMember', 'alreadyRegistered', 'certificationRequired', 'challengeNeeded', 'checkoutPaused', 'eventCanceled', 'eventEnded', 'guestsNotAllowed', 'itemNotOffered', 'methodAlreadySaved', 'nothingOwed', 'overLimit', 'paymentUnderWay', 'pluginNotOffered', 'purchaseExpired', 'registrationClosed', 'registrationNotHere', 'returnAddressRefused', 'stillDependedOn', 'unavailable'],
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
        'startItemPurchase' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicWriting',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['currencyRefused', 'notFound', 'overLimit', 'paymentUnderWay', 'priceUnavailable', 'unknownReference'],
            'answerStatus' => 201,
        ],
    ];
}
