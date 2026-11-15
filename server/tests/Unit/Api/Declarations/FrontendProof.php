<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `frontendProof` declares, written by hand: the table the route walk
 * holds every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. Every operation of the tag is
 * first-party only, and those that check a secret or send a link keep their own transactions.
 */
final class FrontendProof
{
    /** @var array<string, array{permission: string, rateLimitClass: string, freshProof: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'beginFreshProof' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signIn',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => true,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['noProofAsked'],
            'firstParty' => true,
            'ownTransactions' => false,
        ],
        'giveFreshProof' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signIn',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['passwordTooShort'],
            'firstParty' => true,
            'ownTransactions' => true,
        ],
        'giveFreshProofByLink' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signIn',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => true,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['linkNotWorking'],
            'firstParty' => true,
            'ownTransactions' => true,
        ],
        'openFreshProofLink' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signIn',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => true,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['linkNotWorking'],
            'firstParty' => true,
            'ownTransactions' => false,
        ],
        'sendFreshProofLink' => [
            'permission' => 'members.signIn.own',
            'rateLimitClass' => 'signIn',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['linkNotWorking'],
            'answerStatus' => 202,
            'firstParty' => true,
            'ownTransactions' => true,
        ],
    ];
}
