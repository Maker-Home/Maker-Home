<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Authorizer;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\NoShows\NoShows;
use App\Contracts\People\HouseholdRepository;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Models\People\ProfileField;
use App\Models\Sessions\Session;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipService;
use App\Services\Permissions\PersonMentions;
use App\Services\Permissions\RoleGrantService;
use App\Services\Sessions\SessionDays;
use App\Services\Sessions\SessionRules;
use App\Services\Violations\Violations;
use App\Support\Api\Caller;
use App\Support\People\NoShowWarningView;
use App\Support\People\PersonWhole;

/**
 * Works out what a person's own read says of them beyond a row of a list (docs/design.md R581, R585,
 * PRM-15), for one caller: each whole field only where the caller sees its visibility class of the
 * person, as the one permission function says, so a field the caller may not see is never read. Their
 * values of the organization's fields are of the classes profile and admin; the household and the
 * memberships not ended and the warning for a missed session not acknowledged (EVT-21), of the class account; the roles held now, of the class roles; and the balance,
 * of the class money, which is worked out only for a caller who sees it (D187). Each is read in a fixed
 * number of statements, none of them a call to an outside system.
 */
final readonly class PersonWholeFields
{
    /** The classes of the values of the organization's fields. */
    private const array PROFILE_CLASSES = [VisibilityClass::Profile, VisibilityClass::Admin];

    /**
     * @param  Authorizer  $permissions  Which of the person's classes the caller sees.
     * @param  ProfileFields  $fields  The values of the organization's fields.
     * @param  HouseholdRepository  $households  The household and its people.
     * @param  MembershipStatuses  $statuses  The plan the household's account is on.
     * @param  MembershipService  $memberships  The memberships not ended.
     * @param  RoleGrantService  $grants  The roles held now.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  LedgerReader  $ledger  What they owe and have in credit.
     * @param  NoShows  $noShows  Their warning for a missed session.
     * @param  SessionRules  $rules  The missed session's title.
     * @param  SessionDays  $days  The day it ended where the organization is.
     * @param  Violations  $violations  Their tally of violations.
     */
    public function __construct(
        private Authorizer $permissions,
        private ProfileFields $fields,
        private HouseholdRepository $households,
        private MembershipStatuses $statuses,
        private MembershipService $memberships,
        private RoleGrantService $grants,
        private PersonMentions $mentions,
        private LedgerReader $ledger,
        private NoShows $noShows,
        private SessionRules $rules,
        private SessionDays $days,
        private Violations $violations,
    ) {}

    /**
     * The whole fields of one person the caller sees, and the values of the organization's fields the
     * caller is given beyond their classes: those a program they teach the person in lists (EVT-1).
     *
     * @param  Person  $person  The person.
     * @param  Caller  $caller  Who is asking.
     * @param  list<string>  $listedKeys  The keys of the organization's fields the caller is given beyond their classes.
     */
    public function of(Person $person, Caller $caller, array $listedKeys = []): PersonWhole
    {
        $seen = $this->permissions->visibleClasses($caller, $person->publicId());
        $sees = static fn (VisibilityClass $class): bool => in_array($class, $seen, true);
        $mentionGiven = $this->mentions->givenTo($caller);
        $household = null;
        $payer = null;
        $people = [];
        $plan = null;
        if ($sees(VisibilityClass::Account)) {
            $household = $this->households->findForPerson($person);
            if ($household !== null) {
                $payer = $this->households->getPayer($household);
                $people = array_values(array_filter($this->households->getPeople($household), $mentionGiven));
                $plan = $this->statuses->getHouseholdPlanNow($household);
            }
        }
        $worked = array_values(array_filter([...self::PROFILE_CLASSES, VisibilityClass::Account, VisibilityClass::Roles, VisibilityClass::Money, VisibilityClass::Violations], $sees));
        // A field listed beyond the classes is one whose class the caller does not see; the rest they see whole.
        $listed = array_values(array_filter($listedKeys === [] ? [] : $this->fields->inUseByKeys($listedKeys), static fn (ProfileField $field): bool => ! $sees($field->visibility->visibilityClass())));

        return new PersonWhole(
            $worked,
            array_filter(self::PROFILE_CLASSES, $sees) === [] && $listed === [] ? [] : $this->fields->valuesOf($person),
            $household,
            $payer,
            $people,
            $plan,
            $sees(VisibilityClass::Account) ? $this->memberships->notEndedFor($person) : [],
            $sees(VisibilityClass::Roles) ? $this->grants->listGrantedRoles($person) : [],
            $mentionGiven,
            $sees(VisibilityClass::Money) ? $this->ledger->balance($person) : null,
            $sees(VisibilityClass::Account) ? $this->warningOf($person) : null,
            $listed,
            $sees(VisibilityClass::Violations) ? $this->violations->tallyOf($person) : null,
        );
    }

    /**
     * The person's warning for a missed session not acknowledged, with its class; null for none.
     *
     * @param  Person  $person  The person.
     */
    private function warningOf(Person $person): ?NoShowWarningView
    {
        $warning = $this->noShows->findWarning($person);
        if ($warning === null) {
            return null;
        }
        $session = Session::query()->whereKey($warning->registration->session_id)->firstOrFail();

        return new NoShowWarningView($warning->registration->publicId(), $session->publicId(), $this->rules->of([$session])[$session->id]->title, $this->days->dayOf($warning->sessionEndedAt));
    }
}
