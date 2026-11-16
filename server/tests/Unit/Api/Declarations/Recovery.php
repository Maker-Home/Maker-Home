<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `recovery` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson`
 * always, and says the classes of its path's person it asks (`pathPersonClasses`), its answer status,
 * `firstParty`, `ownTransactions`, `rateLimitTarget` and `idempotencyKeyRequired` only where they hold:
 * one it leaves out reads as the walk's default.
 */
final class Recovery
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'closeRecoveryCase' => [
            'permission' => 'money.recovery.work',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => false,
            'refusals' => ['caseNotOpen'],
        ],
        'listMethodRequests' => [
            'permission' => 'money.recovery.list',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPersonRecoveryCases' => [
            'permission' => 'money.recovery.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readRecoveryCase' => [
            'permission' => 'money.recovery.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'payLink', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'startMethodRequests' => [
            'permission' => 'money.recovery.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['unknownReference'],
            'answerStatus' => 202,
            'idempotencyKeyRequired' => true,
        ],
        'startMethodRequestCheckout' => [
            'permission' => 'money.paymentMethod.change',
            'rateLimitClass' => 'checkout',
            'reauthentication' => 'none',
            'scopes' => ['saveMethodLink'],
            'ownRecords' => true,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['challengeNeeded', 'checkoutPaused', 'methodAlreadySaved', 'notFound', 'overLimit', 'pluginNotOffered', 'returnAddressRefused', 'unavailable'],
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
        'sendMethodRequestReminder' => [
            'permission' => 'money.recovery.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['money', 'name'],
            'idempotencyKey' => true,
            'refusals' => [],
            'answerStatus' => 202,
            'idempotencyKeyRequired' => true,
        ],
    ];
}
