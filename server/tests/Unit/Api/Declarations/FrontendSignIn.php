<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `frontendSignIn` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. Every operation of the tag is
 * first-party only, and the one that checks a password keeps its own transactions.
 */
final class FrontendSignIn
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'issueSignInCode' => [
            'permission' => 'public',
            'rateLimitClass' => 'signInStep',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['returnAddressRefused', 'signInNeeded'],
            'firstParty' => true,
            'ownTransactions' => false,
        ],
        'signInWithPassword' => [
            'permission' => 'public',
            'rateLimitClass' => 'signIn',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['passwordTooShort', 'signInRefused'],
            'firstParty' => true,
            'ownTransactions' => true,
        ],
        'signOutFrontendBrowser' => [
            'permission' => 'public',
            'rateLimitClass' => 'signIn',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
            'firstParty' => true,
            'ownTransactions' => false,
        ],
    ];
}
