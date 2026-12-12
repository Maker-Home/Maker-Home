<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The visibility classes of a person's private fields (docs/design.md SEC-10): the catalogue
 * `x-catalogues.visibilityClasses`. A private field of a person's record carries one, and an answer carries
 * only the private fields whose class the caller may see. A field with no class goes with its record, which is
 * read by its own permission; the person it belongs to or mentions never hides it. Who may see a class is what `seenBy` says, and the one
 * permission function is what decides it for a caller and a person.
 */
enum VisibilityClass: string
{
    /** Contact details, emergency contact, guardians and whether each channel works (MEM-13, PRM-15). */
    case Profile = 'profile';

    /** Memberships, plans, paid-through dates, standing and the household (PRM-15, D142). */
    case Account = 'account';

    /**
     * What only the person and a holder of the permission to view people see (SEC-6, MEM-13, PRM-15): how
     * the person signs in, the date of birth, and the private photo the organization took in person with
     * whether one is on record. It is never part of an account another person can see.
     */
    case Private = 'private';

    /** The roles a person holds and what they allow (PRM-8). */
    case Roles = 'roles';

    /** The record of messages sent to the person (MSG-8). */
    case Messages = 'messages';

    /** What admins record about a person for their own work. */
    case Admin = 'admin';

    /** An admin's note on the person (ADM-2), seen only with the note's own permission and never by the person. */
    case Note = 'note';

    /** A person's tally of violations (VIO-3, VIO-7) and, in the audit trail, the texts of their violations (AUD-7, VIO-8), seen only with the permission to read violations for every person and never through a relationship. */
    case Violations = 'violations';

    // The ledger part.

    /**
     * Money: what a payer was invoiced and paid, what they owe, their credit and their saved method's
     * hints (PAY-5, PAY-32). A person under 18 on the account sees none of it (D187).
     */
    case Money = 'money';

    /**
     * The relationships to the person through which a caller sees the class.
     *
     * @return list<Relationship>
     */
    public function listVisibleThrough(): array
    {
        return match ($this) {
            self::Profile => [Relationship::Own, Relationship::Guardian, Relationship::Child],
            self::Account => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult],
            self::Private => [Relationship::Own],
            self::Roles => [Relationship::Own],
            self::Messages => [Relationship::Own],
            self::Admin => [],
            self::Note => [],
            self::Violations => [],
            // The ledger part.
            self::Money => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult],
        };
    }

    /**
     * The permission by which a caller sees the class for any person. Every admin who can look a person
     * up sees the whole of that person's record (D219): the profile, the private class and what admins
     * record for their own work are all seen with the one permission to view people. The account, the
     * roles, the messages, an admin's note, the violations and the money are other records, and keep permissions of their own.
     */
    public function getVisibilityPermission(): Permission
    {
        return match ($this) {
            self::Profile => Permission::MembersPersonView,
            self::Account => Permission::MembersMembershipView,
            self::Private => Permission::MembersPersonView,
            self::Roles => Permission::SystemRoleView,
            self::Messages => Permission::MessagesMessageView,
            self::Admin => Permission::MembersPersonView,
            self::Note => Permission::MembersPersonNoteView,
            self::Violations => Permission::MembersViolationView,
            // The ledger part.
            self::Money => Permission::MoneyAccountView,
        };
    }
}
