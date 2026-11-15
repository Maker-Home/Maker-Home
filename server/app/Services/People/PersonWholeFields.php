<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\People\Households;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipService;
use App\Services\Permissions\HoldingNames;
use App\Services\Permissions\RoleGrantService;
use App\Support\Api\Caller;
use App\Support\People\PersonWhole;

/**
 * Works out what a person's own read says of them beyond a row of a list (docs/design.md R581, R585,
 * PRM-15), for one caller: each whole field only where the caller sees its visibility class of the
 * person, as the one permission function says, so a field the caller may not see is never read. Their
 * values of the organization's fields are of the classes name, profile and admin; the household and the
 * memberships not ended, of the class account; the roles held now, of the class roles; and the balance,
 * of the class money, which is worked out only for a caller who sees it (D187). Each is read in a fixed
 * number of statements, none of them a call to an outside system.
 */
final readonly class PersonWholeFields
{
    /** The classes of the values of the organization's fields. */
    private const array PROFILE_CLASSES = [VisibilityClass::Name, VisibilityClass::Profile, VisibilityClass::Admin];

    /**
     * @param  PermissionAnswer  $permissions  Which of the person's classes the caller sees.
     * @param  ProfileFields  $fields  The values of the organization's fields.
     * @param  Households  $households  The household and its people.
     * @param  MembershipStandings  $standings  The plan the household's account is on.
     * @param  MembershipService  $memberships  The memberships not ended.
     * @param  RoleGrantService  $grants  The roles held now.
     * @param  HoldingNames  $names  Whose names the caller may see.
     * @param  LedgerReader  $ledger  What they owe and have in credit.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private ProfileFields $fields,
        private Households $households,
        private MembershipStandings $standings,
        private MembershipService $memberships,
        private RoleGrantService $grants,
        private HoldingNames $names,
        private LedgerReader $ledger,
    ) {}

    /**
     * The whole fields of one person the caller sees.
     *
     * @param  Person  $person  The person.
     * @param  Caller  $caller  Who is asking.
     */
    public function of(Person $person, Caller $caller): PersonWhole
    {
        $seen = $this->permissions->visibleClasses($caller, $person->publicId());
        $sees = static fn (VisibilityClass $class): bool => in_array($class, $seen, true);
        $nameable = $this->names->shownTo($caller);
        $household = null;
        $payer = null;
        $people = [];
        $plan = null;
        if ($sees(VisibilityClass::Account)) {
            $household = $this->households->of($person);
            if ($household !== null) {
                $payer = $this->households->payer($household);
                $people = array_values(array_filter($this->households->people($household), $nameable));
                $plan = $this->standings->householdPlanNow($household);
            }
        }
        $worked = array_values(array_filter([...self::PROFILE_CLASSES, VisibilityClass::Account, VisibilityClass::Roles, VisibilityClass::Money], $sees));

        return new PersonWhole(
            $worked,
            array_filter(self::PROFILE_CLASSES, $sees) === [] ? [] : $this->fields->valuesOf($person),
            $household,
            $payer,
            $people,
            $plan,
            $sees(VisibilityClass::Account) ? $this->memberships->notEndedFor($person) : [],
            $sees(VisibilityClass::Roles) ? $this->grants->heldBy($person) : [],
            $nameable,
            $sees(VisibilityClass::Money) ? $this->ledger->balance($person) : null,
        );
    }
}
