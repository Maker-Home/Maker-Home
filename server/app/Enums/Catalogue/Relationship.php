<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

use App\Contracts\Programs\ProgramStudents;

/**
 * A caller's relationship to a record, through which a permission is held for that record
 * (docs/design.md PRM-15, SEC-10): the catalogue `x-catalogues.relationships`.
 */
enum Relationship: string
{
    /** The record is the caller's own (SEC-10). */
    case Own = 'own';

    /** The caller is the payer of the household the record's person is in (PRM-15). */
    case Payer = 'payer';

    /**
     * The caller is another adult on the account of the household the record's person is in (PRM-15,
     * D142).
     */
    case HouseholdAdult = 'householdAdult';

    /**
     * The caller is on the account of the household the record's person is in and is under 18: by the date
     * of birth, else the age saved on them, else the band a plan added them as (PRM-15, AGE-1, D187, R75).
     */
    case HouseholdUnder18 = 'householdUnder18';

    /** The caller is a guardian on record of the record's person, who is under 18 (PRM-15, AGE-8). */
    case Guardian = 'guardian';

    /**
     * The caller is under 18 and the record's person is their guardian on record (PRM-15, AGE-8, D186).
     */
    case Child = 'child';

    /**
     * The caller registered the record's person for this registration, as a person and not as an admin,
     * and paid for it (PRM-15, EVT-3, EVT-7). It reaches that registration alone, and nothing of its person.
     */
    case Registrar = 'registrar';

    /** The caller holds a role the task list is given to (QUE-1). */
    case TaskListRole = 'taskListRole';

    // The permissions part.

    /**
     * The caller is in the set of people the record is for, as a person in a page's audience is for that
     * page (CNT-1, CNT-2).
     */
    case Audience = 'audience';

    /**
     * The caller's token was issued for one record, by a single-purpose link or a hand-over, and the
     * record is that one or is under it (API-24, SEC-32, SEC-33).
     */
    case ScopeSubject = 'scopeSubject';

    // The documents part.

    /**
     * The record is a document that must be signed, and the caller holds `messages.documentSigning.edit` for every
     * record: such a document is written by whoever manages agreements, and by nobody else (CNT-7). It holds as a
     * role's power holds: only while the caller's roles' powers are live.
     */
    case AgreementManager = 'agreementManager';

    /**
     * The record is a document that goes with one certification or more and with no program, need not be signed
     * and is not in the menu, and the caller holds `certifications.certification.edit` for every certification it goes with, as
     * the permission function answers it for that certification, through a role or a certification that carries
     * it, whole or limited to an area or a program (PRM-5): such a document is written by its certifications'
     * stewards as well (CNT-7). It holds while the caller's roles' powers are live.
     */
    case CertificationSteward = 'certificationSteward';

    // The sessions part.

    /**
     * The caller teaches the session the record is, or is under: an instructor of a session (EVT-11). It holds
     * only while the caller's roles' powers are live, as a role's do, a personal token's among them (SEC-2).
     */
    case Instructor = 'instructor';

    /**
     * The caller is on the list of instructors of the program the record is (EVT-11, CERT-11): they hold the
     * certification the program names for its teachers. It holds as `instructor` holds: only while the
     * caller's roles' powers are live, a personal token's among them, and never for a key or a token issued
     * for one record (SEC-2).
     */
    case ProgramInstructor = 'programInstructor';

    // The programs part.

    /**
     * The record's person is a student of the caller through a program (EVT-1, PRM-15): registered for a
     * session of it that the caller teaches now, or, where the program's roster scope is `notCompleted` and
     * the caller is on its list of instructors, a member in good standing who has not completed it, as the
     * programs part answers it ({@see ProgramStudents}). It shows the person's name
     * and what a roster shows of them, and nothing else of the member roll. It holds as `instructor`
     * holds: only while the caller's roles' powers are live, a personal token's among them, and never for
     * a key or a token issued for one record (SEC-2).
     */
    case Student = 'student';

    /**
     * Whether the relationship holds only while a person is under 18 (PRM-15, AGE-1, AGE-8, D187): the
     * catalogue's `onlyUnder18`, so no screen works it out. It ends by itself on the eighteenth birthday
     * where a date of birth is on record; where only a saved age or a plan's band says so, it ends once a
     * date of birth or another age is recorded.
     */
    public function onlyUnder18(): bool
    {
        return match ($this) {
            self::HouseholdUnder18, self::Guardian, self::Child => true,
            self::Own, self::Payer, self::HouseholdAdult, self::Registrar, self::TaskListRole, self::Audience, self::ScopeSubject, self::AgreementManager, self::CertificationSteward, self::Instructor, self::ProgramInstructor, self::Student => false,
        };
    }

    /**
     * The words a screen shows for whoever stands in the relationship, as the holder of a built-in permission.
     */
    public function title(): string
    {
        return match ($this) {
            self::Own => 'The person themselves',
            self::Payer => 'The payer',
            self::HouseholdAdult => 'An adult of the household',
            self::HouseholdUnder18 => 'A person under 18 of the household',
            self::Guardian => 'A guardian, for their child under 18',
            self::Child => 'A child under 18, for their guardian',
            self::Registrar => 'Whoever registered the person, for that registration',
            self::TaskListRole => 'A holder of a role the task list is given to',
            self::Audience => 'A person in its audience',
            self::ScopeSubject => 'A person with a link sent for it',
            self::AgreementManager => "Whoever may set a document's signing, for a document that is signed",
            self::CertificationSteward => 'Whoever may edit a certification, for its documents',
            self::Instructor => 'An instructor of the class',
            self::ProgramInstructor => 'An instructor of the program',
            self::Student => 'An instructor, for their students',
        };
    }
}
