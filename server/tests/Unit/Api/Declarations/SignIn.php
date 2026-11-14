<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `signIn` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose.
 */
final class SignIn
{
    /** @var array<string, array{permission: string, rateLimitClass: string, freshProof: string, scopes: list<string>, ownRecords: bool, idempotencyKey: bool, refusals: list<string>}> */
    public const array OPERATIONS = [
        'changeClient' => [
            'permission' => 'system.client.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'idempotencyKey' => false,
            'refusals' => ['unknownReference'],
        ],
        'changeSignInAddressForPerson' => [
            'permission' => 'members.signInAddress.changeForAnother',
            'rateLimitClass' => 'admin',
            'freshProof' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'idempotencyKey' => true,
            'refusals' => ['ownRecord', 'roleHolder', 'unavailable'],
        ],
        'endAllSignInSessions' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'endSignInSession' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listClients' => [
            'permission' => 'system.client.view',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPersonalTokens' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listSignInSessions' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'makePersonalToken' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readClient' => [
            'permission' => 'system.client.view',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readCurrentToken' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => true,
            'idempotencyKey' => false,
            'refusals' => ['notFound'],
        ],
        'registerClient' => [
            'permission' => 'system.client.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'idempotencyKey' => false,
            'refusals' => ['unknownReference'],
        ],
        'removeClient' => [
            'permission' => 'system.client.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'requestFreshProof' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => true,
            'idempotencyKey' => false,
            'refusals' => ['noProofAsked', 'returnAddressRefused'],
        ],
        'resetSecondFactor' => [
            'permission' => 'members.secondFactor.reset',
            'rateLimitClass' => 'admin',
            'freshProof' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'idempotencyKey' => false,
            'refusals' => ['noSecondFactor', 'ownSecondFactor'],
        ],
        'revokeCurrentToken' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => true,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'revokePersonalToken' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'sendEmailConfirmationLink' => [
            'permission' => 'members.person.update',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'idempotencyKey' => true,
            'refusals' => [],
        ],
    ];
}
