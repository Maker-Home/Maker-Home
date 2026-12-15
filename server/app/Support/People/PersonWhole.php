<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\Catalogue\VisibilityClass;
use App\Enums\People\ProfileFieldVisibility;
use App\Models\Memberships\Plan;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Models\People\ProfileFieldValue;
use App\Support\Ledger\PayerBalance;
use App\Support\Memberships\MembershipView;
use App\Support\Permissions\RoleGrantView;
use App\Support\Violations\ViolationTally;

/**
 * What a person's own read says of them beyond what a row of a list says (docs/design.md R581, R585), read
 * for one caller and never stored: their values of the fields the organization defines, their household
 * with its people, the memberships that cover them and have not ended, the roles they hold now, and what
 * they owe and have in credit, and their warning for a missed session. Each is worked out only where the caller sees its visibility class of the
 * person, so what a caller may not see is never read, their money above all.
 */
final readonly class PersonWhole
{
    /**
     * @param  list<VisibilityClass>  $worked  The classes whose fields were worked out: the caller sees each of the person.
     * @param  list<array{0: ProfileField, 1: ProfileFieldValue}>  $profileValues  Their values of the fields in use, each with its field, in the fields' key order.
     * @param  ?Household  $household  The household they are in; null for none.
     * @param  ?Person  $householdPayer  Who pays for it; null with no household.
     * @param  list<Person>  $householdPeople  Its people whose mention the caller is given.
     * @param  ?Plan  $householdPlan  The plan its account is on now; null where none covers it, or with no household.
     * @param  list<MembershipView>  $memberships  The memberships that cover them and have not ended, the newest first.
     * @param  list<RoleGrantView>  $roles  The holdings of theirs that count now, oldest first.
     * @param  \Closure(Person): bool  $mentionGiven  Whether the caller is given a mention of a person, which decides whether who gave a role is named.
     * @param  ?PayerBalance  $balance  What they owe and have in credit; null where it was not worked out.
     * @param  ?NoShowWarningView  $noShowWarning  Their warning for a missed session not acknowledged; null for none, and where it was not worked out.
     * @param  ?ViolationTally  $violations  Their tally of violations; null where it was not worked out.
     * @param  list<ProfileField>  $listed  The organization's fields whose class the caller does not see that they are given the values of all the same, as a program they teach the person in lists them (EVT-1).
     */
    public function __construct(
        public array $worked,
        public array $profileValues,
        public ?Household $household,
        public ?Person $householdPayer,
        public array $householdPeople,
        public ?Plan $householdPlan,
        public array $memberships,
        public array $roles,
        public \Closure $mentionGiven,
        public ?PayerBalance $balance,
        public ?NoShowWarningView $noShowWarning = null,
        public array $listed = [],
        public ?ViolationTally $violations = null,
    ) {}

    /**
     * Whether a value of the organization's field is given: its class was worked out, or it is listed.
     *
     * @param  ProfileField  $field  The field.
     */
    public function givesValueOf(ProfileField $field): bool
    {
        if ($this->has($field->visibility->visibilityClass())) {
            return true;
        }
        foreach ($this->listed as $listed) {
            if ($listed->id === $field->id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the values of one visibility of the organization's fields are given: the class was worked
     * out, or a field of it is listed.
     *
     * @param  ProfileFieldVisibility  $visibility  The visibility.
     */
    public function givesValuesOf(ProfileFieldVisibility $visibility): bool
    {
        if ($this->has($visibility->visibilityClass())) {
            return true;
        }
        foreach ($this->listed as $listed) {
            if ($listed->visibility === $visibility) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the fields of a class were worked out.
     *
     * @param  VisibilityClass  $class  The class.
     */
    public function has(VisibilityClass $class): bool
    {
        return in_array($class, $this->worked, true);
    }
}
