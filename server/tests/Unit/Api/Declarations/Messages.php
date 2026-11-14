<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `messages` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson`
 * always, and says the classes of its path's person it asks (`pathPersonClasses`), its answer status,
 * `firstParty`, `ownTransactions`, `rateLimitTarget` and `idempotencyKeyRequired` only where they hold:
 * one it leaves out reads as the walk's default.
 */
final class Messages
{
    /** @var array<string, array{permission: string, rateLimitClass: string, freshProof: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'changeNotification' => [
            'permission' => 'messages.notification.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['unknownReference', 'wordingDropsParameter'],
        ],
        'listChatTransports' => [
            'permission' => 'messages.chatAccount.tie',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listNotifications' => [
            'permission' => 'messages.notification.view',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPersonMessages' => [
            'permission' => 'messages.record.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'previewNotification' => [
            'permission' => 'messages.notification.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['wordingDropsParameter'],
        ],
        'readNotification' => [
            'permission' => 'messages.notification.view',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'sendNotificationTest' => [
            'permission' => 'messages.notification.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['noWorkingChannel', 'unavailable'],
            'answerStatus' => 202,
        ],
        'tieChatAccount' => [
            'permission' => 'messages.chatAccount.tie',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['chatAccountTaken', 'chatTransportWindingDown'],
        ],
        'untieChatAccount' => [
            'permission' => 'messages.chatAccount.tie',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'changePersonNotificationPreference' => [
            'permission' => 'messages.preference.change',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['messages'],
            'idempotencyKey' => false,
            'refusals' => ['channelNeeded', 'consentNeeded'],
        ],
        'giveTextConsent' => [
            'permission' => 'messages.textConsent.give',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'handOver'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['profile'],
            'idempotencyKey' => false,
            'refusals' => ['consentWordingChanged', 'phoneNotConfirmed'],
        ],
        'listPersonNotificationPreferences' => [
            'permission' => 'messages.preference.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readPersonTextConsent' => [
            'permission' => 'messages.preference.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['profile'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'withdrawTextConsent' => [
            'permission' => 'messages.textConsent.withdraw',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['profile'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
    ];
}
