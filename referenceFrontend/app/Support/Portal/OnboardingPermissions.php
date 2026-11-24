<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\PermissionKey;
use App\Services\Admin\CurrentPerson;

/**
 * The permissions the steps of onboarding act with (docs/design.md MEM-22): recording an ID check,
 * setting the private photo, setting a student's fields their course lists, assigning an access card
 * and granting a certification. Orientation in the home's Utilities card (POR-22), the tool's first page
 * and the Onboard of a class of an Onboarding course are open to a person who holds any of them, however limited, as the read of who is
 * calling lists them; each step still asks its own.
 */
final readonly class OnboardingPermissions
{
    /** The permissions the steps act with. */
    public const array STEPS = [
        PermissionKey::MembersIdentityCheckCreate,
        PermissionKey::MembersPrivatePhotoEdit,
        PermissionKey::MembersCourseFieldEdit,
        PermissionKey::AccessAccessCardCreate,
        PermissionKey::CertificationsCertificationHoldingCreate,
    ];

    /**
     * Whether the signed-in person holds any of them.
     *
     * @param  CurrentPerson  $caller  Who is signed in, and what the API says they may do.
     */
    public static function anyHeld(CurrentPerson $caller): bool
    {
        foreach (self::STEPS as $permission) {
            if ($caller->holds($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the signed-in person holds any of them but the grant: a step that acts on the person, which opens
     * the read of what the tool grants for one who may not grant.
     *
     * @param  CurrentPerson  $caller  Who is signed in, and what the API says they may do.
     */
    public static function actsOnThePerson(CurrentPerson $caller): bool
    {
        foreach (self::STEPS as $permission) {
            if ($permission !== PermissionKey::CertificationsCertificationHoldingCreate && $caller->holds($permission)) {
                return true;
            }
        }

        return false;
    }
}
