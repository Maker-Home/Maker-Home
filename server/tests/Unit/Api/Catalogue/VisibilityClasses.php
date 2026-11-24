<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * Who sees each visibility class of a person's fields (docs/design.md SEC-10, API-5, PRM-15), written by
 * hand: the relationships to the person through which it is seen, and the permission that shows it to
 * everyone else. A class added to the catalogue adds its row here.
 */
final class VisibilityClasses
{
    /** @var array<string, array{relationships: list<string>, permission: string}> */
    public const array ROWS = [
        'name' => ['relationships' => ['own', 'payer', 'householdAdult', 'householdUnder18', 'guardian', 'child', 'student'], 'permission' => 'members.person.view'],
        'profile' => ['relationships' => ['own', 'guardian', 'child'], 'permission' => 'members.person.view'],
        'age' => ['relationships' => ['own'], 'permission' => 'members.dateOfBirth.view'],
        'account' => ['relationships' => ['own', 'payer', 'householdAdult'], 'permission' => 'members.membership.view'],
        'signIn' => ['relationships' => ['own'], 'permission' => 'members.person.view'],
        'roles' => ['relationships' => ['own'], 'permission' => 'system.role.view'],
        'messages' => ['relationships' => ['own'], 'permission' => 'messages.message.view'],
        'admin' => ['relationships' => [], 'permission' => 'members.person.view'],
        'privatePhoto' => ['relationships' => ['own'], 'permission' => 'members.privatePhoto.view'],
        'money' => ['relationships' => ['own', 'payer', 'householdAdult'], 'permission' => 'money.account.view'],
    ];
}
