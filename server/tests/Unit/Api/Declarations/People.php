<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `people` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson`
 * always, and says the classes of its path's person it asks (`pathPersonClasses`), its answer status,
 * `firstParty`, `ownTransactions`, `rateLimitTarget` and `idempotencyKeyRequired` only where they hold:
 * one it leaves out reads as the walk's default. A read that takes includes holds each under
 * `includable`, by name: its permission, reauthentication, scopes, largest number of statements, and for a
 * list its size and the operation that goes on from it.
 */
final class People
{
    /** @var array<string, array{permission: string, rateLimitClass: string, reauthentication: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool, includable?: array<string, array{permission: string, reauthentication: string, scopes: list<string>, statements: int, size?: int, continuedBy?: string}>}> */
    public const array OPERATIONS = [
        'addGuardian' => [
            'permission' => 'members.guardian.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['guardianNotAdult', 'notUnder18', 'sameRecord'],
        ],
        'changePersonDateOfBirth' => [
            'permission' => 'members.person.correct',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['inChargeElsewhere', 'ownRecord'],
        ],
        'changePersonName' => [
            'permission' => 'members.person.correct',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['inChargeElsewhere'],
        ],
        'createPerson' => [
            'permission' => 'members.person.create',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => ['notFound'],
            'answerStatus' => 201,
        ],
        'listPeople' => [
            'permission' => 'members.person.list',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'listPossibleDuplicates' => [
            'permission' => 'members.person.list',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'mergePeople' => [
            'permission' => 'members.person.merge',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['alreadyRegistered', 'billingDayConflict', 'dateOfBirthConflict', 'householdConflict', 'ownRecord', 'roleHolder', 'sameRecord', 'signInOnRecord', 'unknownReference'],
        ],
        'mergePeopleWithSignIn' => [
            'permission' => 'members.person.mergeWithSignIn',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['alreadyRegistered', 'billingDayConflict', 'dateOfBirthConflict', 'householdConflict', 'ownRecord', 'roleHolder', 'sameRecord', 'unknownReference'],
        ],
        'readHousehold' => [
            'permission' => 'members.membership.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readPerson' => [
            'permission' => 'members.person.view',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
            'includable' => [
                'messages' => ['permission' => 'messages.record.view', 'reauthentication' => 'none', 'scopes' => ['everything', 'personalToken'], 'statements' => 2, 'size' => 10, 'continuedBy' => 'listPersonMessages'],
                'agreements' => ['permission' => 'members.agreement.view', 'reauthentication' => 'none', 'scopes' => ['everything', 'personalToken'], 'statements' => 6, 'size' => 50, 'continuedBy' => 'listPersonAgreements'],
                'identityChecks' => ['permission' => 'members.identityCheck.view', 'reauthentication' => 'none', 'scopes' => ['everything'], 'statements' => 3, 'size' => 50, 'continuedBy' => 'listIdentityChecks'],
                'accessCards' => ['permission' => 'access.accessCard.view', 'reauthentication' => 'none', 'scopes' => ['everything'], 'statements' => 1, 'size' => 50, 'continuedBy' => 'listAccessCards'],
            ],
        ],
        'readPersonNeighbors' => [
            'permission' => 'members.person.list',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'reinstatePerson' => [
            'permission' => 'members.person.suspend',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'removeGuardian' => [
            'permission' => 'members.guardian.manage',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'suspendPerson' => [
            'permission' => 'members.person.suspend',
            'rateLimitClass' => 'admin',
            'reauthentication' => 'recent',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['alreadySuspended'],
        ],
        'changePerson' => [
            'permission' => 'members.person.update',
            'rateLimitClass' => 'signedInMember',
            'reauthentication' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['inChargeElsewhere'],
        ],
    ];
}
