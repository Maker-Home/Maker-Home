<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `frontendClaims` declares, written by hand: the table the route walk
 * holds every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row
 * here, and a declaration changed on a route is changed here too, on purpose. A row says the answer
 * status it declares only where it declares one.
 */
final class FrontendClaims
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'claimRecord' => [
            'permission' => 'public',
            'rateLimitClass' => 'signIn',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['claimNeedsOwnAddress', 'linkNotWorking', 'permissionMissing'],
            'firstParty' => true,
            'ownTransactions' => true,
        ],
        'openClaimLink' => [
            'permission' => 'public',
            'rateLimitClass' => 'signIn',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['linkNotWorking', 'permissionMissing'],
            'firstParty' => true,
            'ownTransactions' => false,
        ],
        'requestClaimLink' => [
            'permission' => 'public',
            'rateLimitClass' => 'signIn',
            'reauthentication' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['linkNotWorking', 'permissionMissing'],
            'answerStatus' => 202,
            'firstParty' => true,
            'ownTransactions' => false,
        ],
    ];
}
