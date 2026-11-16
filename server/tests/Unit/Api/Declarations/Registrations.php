<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `registrations` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here, and a
 * declaration changed on a route is changed here too, on purpose. A row holds `namesPerson` always, and
 * says its answer status, `firstParty`, `ownTransactions`, `rateLimitTarget` and `idempotencyKeyRequired`
 * only where they hold: one it leaves out reads as the walk's default.
 */
final class Registrations
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'cancelEventRegistration' => [
            'permission' => 'events.registration.cancel',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'manageRegistrationLink'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => true,
            'refusals' => ['currencyRefused', 'notRefundableHere', 'partRefundNotOffered', 'paymentUnderWay', 'pluginNotOffered', 'refundOrderLapsed', 'refundTooLarge', 'registrationClosed', 'unknownReference'],
        ],
        'confirmRegistrationAddress' => [
            'permission' => 'events.registration.confirmAddress',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['confirmRegistrationAddressLink'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'cancelEventPurchase' => [
            'permission' => 'events.registration.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['paymentUnderWay'],
        ],
        'listEventPurchases' => [
            'permission' => 'events.registration.viewAll',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listEventRegistrations' => [
            'permission' => 'events.registration.viewAll',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPersonEventRegistrations' => [
            'permission' => 'events.registration.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readEventRegistration' => [
            'permission' => 'events.registration.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'manageRegistrationLink', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'registerForEvent' => [
            'permission' => 'events.registration.register',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => true,
            'refusals' => ['ageLineExcludes', 'agreementNeeded', 'alreadyRegistered', 'audienceExcludes', 'currencyRefused', 'eventCanceled', 'eventEnded', 'eventFull', 'guardianNeeded', 'guestsNotAllowed', 'inChargeElsewhere', 'noSavedMethod', 'notFound', 'paymentUnderWay', 'pluginNotOffered', 'priceUnavailable', 'registrationClosed', 'registrationNotHere', 'unknownReference'],
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
        'registerPersonForEvent' => [
            'permission' => 'events.registration.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['ageLineExcludes', 'agreementNeeded', 'alreadyRegistered', 'audienceExcludes', 'currencyRefused', 'eventCanceled', 'eventEnded', 'eventFull', 'guardianNeeded', 'guestsNotAllowed', 'notFound', 'paymentUnderWay', 'priceUnavailable', 'registrationClosed', 'registrationNotHere', 'unknownReference'],
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
        'startEventPurchase' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicWriting',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['ageLineExcludes', 'agreementNeeded', 'alreadyRegistered', 'audienceExcludes', 'currencyRefused', 'eventCanceled', 'eventEnded', 'eventFull', 'guardianNeeded', 'guestsNotAllowed', 'notFound', 'overLimit', 'paymentUnderWay', 'priceUnavailable', 'registrationClosed', 'registrationNotHere', 'unknownReference'],
            'answerStatus' => 201,
        ],
    ];
}
