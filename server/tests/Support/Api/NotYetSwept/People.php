<?php

declare(strict_types=1);

namespace Tests\Support\Api\NotYetSwept;

/**
 * The writes of the operations in `app/Http/Controllers/Api/People` that declare nothing yet of the record's
 * version tag, waiting for their sweep ({@see NotYetSweptTable}).
 */
final class People
{
    /** @var list<string> The operations, by id. */
    public const array OPERATIONS = [
        'addGuardian',
        'changePerson',
        'changePersonDateOfBirth',
        'createPerson',
        'identifyPerson',
        'mergePeople',
        'mergePeopleWithSignIn',
        'reinstatePerson',
        'removeGuardian',
        'setPersonCourseFields',
        'setPersonLegalName',
        'suspendPerson',
    ];
}
