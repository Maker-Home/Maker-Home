<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The visibility classes of a person's fields (docs/design.md SEC-10): the catalogue
 * `x-catalogues.visibilityClasses`. A field of a person carries one, and an answer carries only the
 * fields whose class the caller may see. Who may see a class is what `seenBy` says, and the one
 * permission function is what decides it for a caller and a person.
 */
enum VisibilityClass: string
{
    /** The person's id and name. */
    case Name = 'name';

    /** Contact details, emergency contact, guardians and whether each channel works (MEM-13, PRM-15). */
    case Profile = 'profile';

    /** The date of birth. It is visible only to the roles that need it (SEC-6). */
    case Age = 'age';

    /** Memberships, plans, paid-through dates, standing and the household (PRM-15, D142). */
    case Account = 'account';

    /** How the person signs in. It is never part of an account another person can see (PRM-15). */
    case SignIn = 'signIn';

    /** The roles a person holds and what they allow (PRM-8). */
    case Roles = 'roles';

    /** The record of messages sent to the person (MSG-8). */
    case Messages = 'messages';

    /** What admins record about a person for their own work. */
    case Admin = 'admin';

    /**
     * The private photo the organization took in person, and whether one is on record (MEM-13): the person sees
     * their own, and only a caller who holds the permission to see a private photo sees anyone's.
     */
    case PrivatePhoto = 'privatePhoto';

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
    public function seenThrough(): array
    {
        return match ($this) {
            self::Name => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult, Relationship::HouseholdUnder18, Relationship::Guardian, Relationship::Child, Relationship::Student],
            self::Profile => [Relationship::Own, Relationship::Guardian, Relationship::Child],
            self::Age => [Relationship::Own],
            self::Account => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult],
            self::SignIn => [Relationship::Own],
            self::Roles => [Relationship::Own],
            self::Messages => [Relationship::Own],
            self::Admin => [],
            self::PrivatePhoto => [Relationship::Own],
            // The ledger part.
            self::Money => [Relationship::Own, Relationship::Payer, Relationship::HouseholdAdult],
        };
    }

    /**
     * The permission by which a caller sees the class for any person. Every admin who can look a person
     * up sees the whole of that person's record (D219): the name, the profile, how the person signs in
     * and what admins record for their own work are all seen with the one permission to read a person.
     * The date of birth, the private photo, the account, the roles, the messages and the money keep permissions of
     * their own.
     */
    public function seenWith(): Permission
    {
        return match ($this) {
            self::Name => Permission::MembersPersonView,
            self::Profile => Permission::MembersPersonView,
            self::Age => Permission::MembersDateOfBirthView,
            self::Account => Permission::MembersMembershipView,
            self::SignIn => Permission::MembersPersonView,
            self::Roles => Permission::SystemRoleView,
            self::Messages => Permission::MessagesMessageView,
            self::Admin => Permission::MembersPersonView,
            self::PrivatePhoto => Permission::MembersPrivatePhotoView,
            // The ledger part.
            self::Money => Permission::MoneyAccountView,
        };
    }
}
