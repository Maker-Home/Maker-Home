<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `mailingLists` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here, and a
 * declaration changed on a route is changed here too, on purpose. A row holds `namesPerson` always, and
 * says its answer status, `firstParty`, `ownTransactions`, `rateLimitTarget` and
 * `idempotencyKeyRequired` only where they hold: one it leaves out reads as the walk's default.
 */
final class MailingLists
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool, pathPersonClasses?: list<string>}> */
    public const array OPERATIONS = [
        'listPublicMailingLists' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicReading',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'requestListSubscription' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicWriting',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => [],
            'answerStatus' => 202,
            'rateLimitTarget' => 'typedAddress:address',
            'idempotencyKeyRequired' => true,
        ],
        'confirmListSubscription' => [
            'permission' => 'messages.subscription.own',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['confirmSubscriptionLink'],
            'ownRecords' => true,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['notFound'],
        ],
        'listAddressSubscriptions' => [
            'permission' => 'messages.subscription.own',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['subscriptionsLink'],
            'ownRecords' => true,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['notFound'],
        ],
        'changeAddressSubscriptions' => [
            'permission' => 'messages.subscription.own',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['subscriptionsLink'],
            'ownRecords' => true,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['inChargeElsewhere', 'notFound', 'unknownReference'],
        ],
        'unsubscribeOneClick' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicWriting',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['linkRefused'],
        ],
        'listPersonSubscriptions' => [
            'permission' => 'messages.subscription.own',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'changePersonSubscription' => [
            'permission' => 'messages.subscription.own',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['channelNeeded', 'inChargeElsewhere'],
        ],
        'listMailingLists' => [
            'permission' => 'messages.list.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'createMailingList' => [
            'permission' => 'messages.list.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['unknownReference'],
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
        'readMailingList' => [
            'permission' => 'messages.list.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'changeMailingList' => [
            'permission' => 'messages.list.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['inChargeElsewhere'],
        ],
        'listMailingListMembers' => [
            'permission' => 'messages.list.viewMembers',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPeopleSets' => [
            'permission' => 'messages.list.view',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
    ];
}
