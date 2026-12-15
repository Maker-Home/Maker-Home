<?php

declare(strict_types=1);

namespace App\Enums\Programs;

use App\Enums\Catalogue\Permission;

/**
 * A field of a person that a program may let its instructors set for its students (docs/design.md EVT-1,
 * MEM-13): one of a person's own built-in fields, or one of the fields the organization defines. A
 * program starts listing none.
 */
enum InstructorEditableField: string
{
    /** The private photo the organization takes of the person in person. */
    case PrivatePhoto = 'privatePhoto';

    /** The day the person was born. */
    case DateOfBirth = 'dateOfBirth';

    /** Who to call in an emergency. */
    case EmergencyContact = 'emergencyContact';

    /** One of the fields the organization defines, named by its key. */
    case ProfileField = 'profileField';

    /**
     * The permission the field's own set asks, for every person: what a caller who puts the field on a
     * program's list must hold, since nobody gives what they do not hold (PRM-7).
     */
    public function ownSetPermission(): Permission
    {
        return match ($this) {
            self::PrivatePhoto => Permission::MembersPrivatePhotoEdit,
            self::DateOfBirth => Permission::MembersDateOfBirthEdit,
            self::EmergencyContact, self::ProfileField => Permission::MembersPersonEdit,
        };
    }
}
