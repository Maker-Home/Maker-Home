<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `frontendSecondFactorAgain` declares, written by hand: the table the
 * route walk holds every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds
 * its row here, and a declaration changed on a route is changed here too, on purpose.
 */
final class FrontendSecondFactorAgain
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'beginSecondFactorAgain' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signIn',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => true,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['noSecondFactor'],
            'firstParty' => true,
            'ownTransactions' => false,
        ],
        'giveSecondFactorAgain' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signIn',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => true,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['notFound'],
            'firstParty' => true,
            'ownTransactions' => true,
        ],
    ];
}
