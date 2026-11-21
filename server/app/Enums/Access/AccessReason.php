<?php

declare(strict_types=1);

namespace App\Enums\Access;

/**
 * Why the access check refused, as a fixed code (docs/design.md ACC-3): empty when it allowed. A reader
 * branches on whether it was allowed alone and shows the two lines of any reason, one it does not know
 * among them, since more reasons are added as more checks are built.
 */
enum AccessReason: string
{
    /** Nothing refused: the check allowed. */
    case None = '';

    /** The credential belongs to nobody: text that is no code, a code never made or no longer working, or a code of a person no longer on record. */
    case CredentialUnknown = 'credentialUnknown';

    /** The badge's code was made more than 15 seconds before the check, or more than 5 after it (ACC-5). */
    case BadgeExpired = 'badgeExpired';

    /** The badge's code, or a later one of the same phone, was accepted already (ACC-5). */
    case BadgeReplayed = 'badgeReplayed';

    /** The badge's code is signed by a phone whose enrollment was revoked (ACC-28). */
    case EnrollmentRevoked = 'enrollmentRevoked';

    /** The person is suspended. */
    case Suspended = 'suspended';

    /** No membership covers the person, or the one that did has ended. */
    case NoMembership = 'noMembership';

    /** The person's joining is not finished. */
    case MembershipPending = 'membershipPending';

    /** The membership is past its grace period. */
    case MembershipLapsed = 'membershipLapsed';

    /** A member at a place their plan does not include: no plan of a membership of theirs in good standing or grace includes the tool or the area (MEM-3, ACC-2 step 4). */
    case PlanNotValidHere = 'planNotValidHere';

    /** A member outside their plan's hours or an area's hours: a plan includes the place, and the moment is outside its hours or those of an area the place is in (ACC-16, ACC-2 step 4). */
    case OutsideHours = 'outsideHours';

    /** The key that asked is in a demonstration, during which every check from it is refused, whoever's the credential is (R576). */
    case KeyInDemonstration = 'keyInDemonstration';

    /** The tool or area the hardware is located at is out of service; the second line is the reason given with the mark (ACC-12). */
    case OutOfService = 'outOfService';

    /** The tool asked about has an open session that this scan does not belong to: someone else's, or the holder's at another reader of the tool (ACC-9). */
    case InUse = 'inUse';

    /**
     * Not a refusal of the person: the holder's scan again at the reader that opened their session at a
     * tool that runs on and off ended it (ACC-9). The decider is not asked, since ending opens nothing, so
     * the check never answers allowed for it: a reader that holds the session switches its tool off, and
     * one that does not leaves it as it is. It is no failure and changes nobody's standing.
     */
    case SessionEnded = 'sessionEnded';

    /** A class pass shown outside every window of its class's meetings: before the next opens, or after the last has closed (EVT-34). */
    case PassNotValidNow = 'passNotValidNow';

    /** A class pass shown at a tool or an area its class does not name (EVT-34). */
    case PassNotValidHere = 'passNotValidHere';

    /** A class pass whose registration is not confirmed, or is canceled, or whose class is canceled (EVT-35). */
    case RegistrationCanceled = 'registrationCanceled';

    /** A class pass shown at a door before the address its registration's confirmation went to was proven (EVT-4, EVT-34). */
    case AddressNotConfirmed = 'addressNotConfirmed';

    /** A place its class sets to wait for an instructor, and no instructor is there (EVT-34, D122). */
    case InstructorNotPresent = 'instructorNotPresent';

    /**
     * The person is not current in the liability waiver, or no agreement is set up as the waiver, so nobody
     * is (AGR-4, ACC-2 step 5).
     */
    case AgreementMissing = 'agreementMissing';

    /**
     * The line in force for the person's age band at the place does not let them in, or their date of birth
     * is not on record where a line there is not alone (AGE-1, AGE-4, ACC-2 step 6).
     */
    case AgeLimit = 'ageLimit';

    /** The line in force for the person's age band at the place asks their guardian to be present, and none is (AGE-5, AGE-10). */
    case GuardianRequired = 'guardianRequired';

    /**
     * A certification the place asks for is not held: never held, lapsed or revoked; or, at an area that
     * marks none as required, none is held of those attached to it or to anything inside it (CERT-2, ACC-2).
     */
    case CertificationMissing = 'certificationMissing';

    /** A certification the place asks for has expired, and can still be renewed (CERT-6, CERT-7). */
    case CertificationExpired = 'certificationExpired';

    /** A plugin's access rule refused, with a reason code of its own (INT-10, ACC-2 step 8). */
    case RuleDenied = 'ruleDenied';

    /** A plugin's access rule could not answer: it threw, ran past its time, answered nonsense or could not be made, which counts as a denial (INT-10, INT-11, ACC-2 step 8). */
    case RuleFailed = 'ruleFailed';

    /**
     * Whether the reason is one a credential that belongs to a person gives by itself, whoever the person
     * is: the first step of ACC-2, which the one decider answers.
     */
    public function isOfCredential(): bool
    {
        return match ($this) {
            self::BadgeExpired, self::BadgeReplayed, self::EnrollmentRevoked => true,
            self::None, self::CredentialUnknown, self::Suspended, self::NoMembership, self::MembershipPending,
            self::MembershipLapsed, self::PlanNotValidHere, self::OutsideHours, self::KeyInDemonstration, self::OutOfService, self::InUse, self::SessionEnded, self::PassNotValidNow, self::PassNotValidHere,
            self::RegistrationCanceled, self::AddressNotConfirmed, self::InstructorNotPresent, self::AgreementMissing,
            self::AgeLimit, self::GuardianRequired, self::CertificationMissing, self::CertificationExpired, self::RuleDenied, self::RuleFailed => false,
        };
    }
}
