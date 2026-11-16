<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `frontendAuthenticators` declares, written by hand: the table the route
 * walk holds every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row
 * here, and a declaration changed on a route is changed here too, on purpose. A row says the answer
 * status it declares only where it declares one.
 */
final class FrontendAuthenticators
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'beginAuthenticatorSetUp' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
            'firstParty' => true,
            'ownTransactions' => false,
        ],
        'confirmAuthenticatorSetUp' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signIn',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['signIn'],
            'idempotencyKey' => false,
            'refusals' => [],
            'answerStatus' => 201,
            'firstParty' => true,
            'ownTransactions' => true,
        ],
        'makeRecoveryCodes' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['noSecondFactor'],
            'answerStatus' => 201,
            'firstParty' => true,
            'ownTransactions' => false,
        ],
        'readSecondFactors' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['signIn'],
            'idempotencyKey' => false,
            'refusals' => [],
            'firstParty' => true,
            'ownTransactions' => false,
        ],
        'removeAuthenticator' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
            'firstParty' => true,
            'ownTransactions' => false,
        ],
    ];
}
