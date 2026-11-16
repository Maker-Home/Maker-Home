<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `frontendSignInLinks` declares, written by hand: the table the route
 * walk holds every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its
 * row here, and a declaration changed on a route is changed here too, on purpose. A row says the answer
 * status it declares only where it declares one.
 */
final class FrontendSignInLinks
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'openSignInLink' => [
            'permission' => 'public',
            'rateLimitClass' => 'signInStep',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['linkNotWorking', 'permissionMissing'],
            'firstParty' => true,
            'ownTransactions' => false,
        ],
        'pressSignInLink' => [
            'permission' => 'public',
            'rateLimitClass' => 'signIn',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['anotherLinkOpened', 'linkNotWorking', 'permissionMissing'],
            'firstParty' => true,
            'ownTransactions' => true,
        ],
        'requestSignInLink' => [
            'permission' => 'public',
            'rateLimitClass' => 'signIn',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['permissionMissing'],
            'answerStatus' => 202,
            'firstParty' => true,
            'ownTransactions' => true,
        ],
        'setPasswordFromLink' => [
            'permission' => 'public',
            'rateLimitClass' => 'signIn',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['anotherLinkOpened', 'linkNotWorking', 'permissionMissing'],
            'firstParty' => true,
            'ownTransactions' => true,
        ],
    ];
}
