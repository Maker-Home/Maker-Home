<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Declarations;

use Tests\Unit\Api\RouteWalkTest;

/**
 * What each operation of the tag `directory` declares, written by hand: the table the route walk holds
 * every route of the tag to ({@see RouteWalkTest}). An operation added to the tag adds its row here,
 * and a declaration changed on a route is changed here too, on purpose. A row holds `namesPerson`
 * always, and says the classes of its path's person it asks (`pathPersonClasses`), its answer status,
 * `firstParty`, `ownTransactions`, `rateLimitTarget` and `idempotencyKeyRequired` only where they hold:
 * one it leaves out reads as the walk's default.
 */
final class Directory
{
    /** @var array<string, array{permission: string, rateLimitClass: string, freshProof: string, scopes: list<string>, ownRecords: bool, namesPerson: bool, pathPersonClasses?: list<string>, idempotencyKey: bool, refusals: list<string>, answerStatus?: int, firstParty?: bool, ownTransactions?: bool, rateLimitTarget?: string, idempotencyKeyRequired?: bool}> */
    public const array OPERATIONS = [
        'changeDirectoryListing' => [
            'permission' => 'members.directory.own',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name', 'profile'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'changeProfileField' => [
            'permission' => 'members.profileField.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'createProfileField' => [
            'permission' => 'members.profileField.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => true,
            'refusals' => [],
            'answerStatus' => 201,
            'idempotencyKeyRequired' => true,
        ],
        'listProfileFields' => [
            'permission' => 'public',
            'rateLimitClass' => 'publicReading',
            'freshProof' => 'none',
            'scopes' => [],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'putPersonPhoto' => [
            'permission' => 'members.person.update',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['fileRefused', 'unavailable'],
        ],
        'readDirectoryEntry' => [
            'permission' => 'members.directory.search',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
            'rateLimitTarget' => 'caller',
        ],
        'readDirectoryListing' => [
            'permission' => 'members.directory.own',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name', 'profile'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'readDirectoryPhoto' => [
            'permission' => 'members.directory.search',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => ['unavailable'],
            'rateLimitTarget' => 'caller',
        ],
        'readPersonPhoto' => [
            'permission' => 'members.person.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => ['unavailable'],
        ],
        'readPersonProfileFields' => [
            'permission' => 'members.person.view',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'removePersonPhoto' => [
            'permission' => 'members.person.update',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'retireProfileField' => [
            'permission' => 'members.profileField.manage',
            'rateLimitClass' => 'admin',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
        ],
        'searchDirectory' => [
            'permission' => 'members.directory.search',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything'],
            'ownRecords' => false,
            'namesPerson' => false,
            'idempotencyKey' => false,
            'refusals' => [],
            'rateLimitTarget' => 'caller:directorySearchesPerMinute',
        ],
        'setPersonProfileFields' => [
            'permission' => 'members.person.update',
            'rateLimitClass' => 'signedInMember',
            'freshProof' => 'none',
            'scopes' => ['everything', 'personalToken'],
            'ownRecords' => false,
            'namesPerson' => true,
            'pathPersonClasses' => ['name'],
            'idempotencyKey' => false,
            'refusals' => [],
        ],
    ];
}
