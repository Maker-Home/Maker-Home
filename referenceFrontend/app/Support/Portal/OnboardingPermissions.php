<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Services\Admin\CurrentPerson;

/**
 * The calls the steps of onboarding make (docs/design.md MEM-22): recording an ID check, setting the
 * private photo, setting a student's fields their program lists, assigning an access card and granting a
 * certification. Orientation in the home's Utilities card (POR-22), the tool's first page and the Onboard
 * of a class of an Onboarding program are open to a person who may make any of them, however limited, as
 * the read of who is calling lists their permissions; each step still asks its own.
 */
final readonly class OnboardingPermissions
{
    /** The calls the steps make, by their ids. */
    public const array STEPS = ['recordIdentityCheck', 'setPersonPrivatePhoto', 'setPersonProgramFields', 'assignAccessCard', self::GRANT];

    /** The call of the step that grants a certification, which acts on what the tool grants, not on the person. */
    private const string GRANT = 'grantCertification';

    /**
     * Whether the signed-in person may make any of them.
     *
     * @param  CurrentPerson  $caller  Who is signed in, and what the API says they may do.
     */
    public static function canCallAny(CurrentPerson $caller): bool
    {
        foreach (self::STEPS as $operation) {
            if ($caller->mayCall($operation)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the signed-in person may make any of them but the grant: a step that acts on the person, which opens
     * the read of what the tool grants for one who may not grant.
     *
     * @param  CurrentPerson  $caller  Who is signed in, and what the API says they may do.
     */
    public static function actsOnThePerson(CurrentPerson $caller): bool
    {
        foreach (self::STEPS as $operation) {
            if ($operation !== self::GRANT && $caller->mayCall($operation)) {
                return true;
            }
        }

        return false;
    }
}
