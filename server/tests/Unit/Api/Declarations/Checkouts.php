<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `checkouts` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson`
 * always, and says the classes of its path's person it asks (`pathPersonClasses`), its answer status,
 * `firstParty`, `ownTransactions`, `rateLimitTarget` and `idempotencyKeyRequired` only where they hold:
 * one it leaves out reads as the walk's default.
 */
final class Checkouts
{
    /** The refusals of beginning a checkout at a plugin. */
    private const array BEGINNING = ['challengeNeeded', 'checkoutPaused', 'overLimit', 'pluginNotOffered', 'returnAddressRefused', 'unavailable'];

    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'listPaymentPlugins' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicReading',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readPaymentPluginCheckoutScript' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicReading',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'startCheckout' => [
            'permission' => 'money.invoice.pay',
            'rateLimitClass' => 'checkout',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'handOver', 'payLink'],
            'ownRecords' => true,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['challengeNeeded', 'checkoutPaused', 'currencyRefused', 'inChargeElsewhere', 'methodAlreadySaved', 'nothingOwed', 'overLimit', 'pluginNotOffered', 'returnAddressRefused', 'termEnded', 'unavailable', 'unknownReference'],
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
        'completeCheckout' => [
            'permission' => 'public',
            'rateLimitClass' => 'checkout',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['accountExists', 'agreementNeeded', 'alreadyMember', 'alreadyRegistered', 'certificationRequired', 'checkoutExpired', 'checkoutPaused', 'codeRefused', 'currencyRefused', 'eventCanceled', 'eventEnded', 'guestsNotAllowed', 'inChargeElsewhere', 'itemNotOffered', 'nothingOwed', 'overLimit', 'paymentUnderWay', 'pluginNotOffered', 'purchaseExpired', 'registrationClosed', 'registrationNotHere', 'stillDependedOn', 'termEnded', 'unavailable'],
            'answerStatus' => 202,
            'idempotencyKeyRequired' => true,
        ],
        'readCheckout' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicReading',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'retryCheckout' => [
            'permission' => 'public',
            'rateLimitClass' => 'checkout',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['accountExists', 'agreementNeeded', 'alreadyMember', 'alreadyRegistered', 'certificationRequired', 'challengeNeeded', 'checkoutExpired', 'checkoutPaused', 'eventCanceled', 'eventEnded', 'guestsNotAllowed', 'itemNotOffered', 'notFailed', 'nothingOwed', 'overLimit', 'paymentUnderWay', 'pluginNotOffered', 'purchaseExpired', 'registrationClosed', 'registrationNotHere', 'returnAddressRefused', 'stillDependedOn', 'unavailable'],
            'idempotencyKeyRequired' => true,
        ],
        'savePaymentMethod' => [
            'permission' => 'money.paymentMethod.change',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'handOver'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => true,
            'refusals' => ['challengeNeeded', 'checkoutPaused', 'methodAlreadySaved', 'overLimit', 'pluginNotOffered', 'returnAddressRefused', 'unavailable'],
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
        'replacePaymentMethod' => [
            'permission' => 'money.paymentMethod.change',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => true,
            'refusals' => self::BEGINNING,
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
    ];
}
