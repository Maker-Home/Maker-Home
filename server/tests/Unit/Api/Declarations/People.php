<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `people` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. A row says the answer status it
 * declares only where it declares one.
 */
final class People
{
    /** @var array<string, array{permission: string, rateLimitClass: string, freshProof: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool}> */
    public const array OPERATIONS = [
        'addGuardian' => [
            'permission' => 'members.guardian.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['guardianNotAdult', 'notUnder18', 'sameRecord'],
        ],
        'changePersonDateOfBirth' => [
            'permission' => 'members.person.correct',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => ['inChargeElsewhere', 'ownRecord'],
        ],
        'changePersonName' => [
            'permission' => 'members.person.correct',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => ['inChargeElsewhere'],
        ],
        'createPerson' => [
            'permission' => 'members.person.create',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['notFound'],
            'answerStatus' => 201,
        ],
        'listPeople' => [
            'permission' => 'members.person.list',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPossibleDuplicates' => [
            'permission' => 'members.person.list',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'mergePeople' => [
            'permission' => 'members.person.merge',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => ['billingDayConflict', 'dateOfBirthConflict', 'householdConflict', 'ownRecord', 'roleHolder', 'sameRecord', 'signInOnRecord', 'unknownReference'],
        ],
        'mergePeopleWithSignIn' => [
            'permission' => 'members.person.mergeWithSignIn',
            'rateLimitClass' => 'admin',
            'freshProof' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => ['billingDayConflict', 'dateOfBirthConflict', 'householdConflict', 'ownRecord', 'roleHolder', 'sameRecord', 'unknownReference'],
        ],
        'readHousehold' => [
            'permission' => 'members.membership.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readPerson' => [
            'permission' => 'members.person.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'reinstatePerson' => [
            'permission' => 'members.person.suspend',
            'rateLimitClass' => 'admin',
            'freshProof' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'removeGuardian' => [
            'permission' => 'members.guardian.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'suspendPerson' => [
            'permission' => 'members.person.suspend',
            'rateLimitClass' => 'admin',
            'freshProof' => 'each',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => ['alreadySuspended'],
        ],
        'updatePersonDetails' => [
            'permission' => 'members.person.update',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'idempotencyKey' => false,
            'refusals' => ['inChargeElsewhere'],
        ],
    ];
}
