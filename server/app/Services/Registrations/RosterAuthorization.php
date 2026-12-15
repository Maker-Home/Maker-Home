<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\BatchVisibility;
use App\Contracts\Permissions\RecordAuthorization;
use App\Contracts\PersonAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\AuthorizedPerson;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * How far a caller reads a session's roster and changes its marks (docs/design.md EVT-9, EVT-11, PRM-15,
 * R129), as the permission function answers it. Whose people a caller is given is decided here alone
 * ({@see shown()}): every person registered, to whoever reads the roster by its own permission, which the step
 * for records asked of the session; a person registered is a mention, which hides no row. The roster's lists, the answers of a check-in and of each mark, and the
 * roster's photo all ask it, and so does the repeat of a check-in kept for its idempotency key
 * ({@see isStillGranted()}). A caller who holds the permission to see who is registered for every session
 * reads each row whole; an instructor only what taking attendance needs. A caller who manages sessions
 * changes any mark after attendance is submitted.
 */
final readonly class RosterAuthorization implements PersonAuthorization
{
    /**
     * @param  Authorizer  $permissions  The permission function.
     * @param  RecordAuthorization  $authorization  Whether the caller reaches the session through the relationship `instructor`.
     * @param  BatchVisibility  $many  Which classes of each person the caller sees, for many people at once.
     */
    public function __construct(
        private Authorizer $permissions,
        private RecordAuthorization $authorization,
        private BatchVisibility $many,
    ) {}

    /**
     * Whether the caller reads every session's roster whole, and not only as an instructor.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function whole(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, Permission::EventsRegistrationView) === true;
    }

    /**
     * Whether the caller manages the session, and so changes its marks after attendance is submitted.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Session  $session  The session.
     */
    public function manages(Caller $caller, Session $session): bool
    {
        return $this->permissions->checkRecord($caller, Permission::EventsSessionEdit, $session) === true;
    }

    /**
     * The registrations of a session whose people a caller is given, the one rule for the roster, the
     * check-ins, the answer of each mark and the roster's photo: every one, to a caller the roster's own
     * permission, its limits and its relationships gave the session (an instructor, the key of hardware pointed
     * at the session, a check-in tablet's, HW-11, or a role), since the person a registration is for only
     * mentions them. A tablet's key never holds what lists the roster, so it is given a person only one at a
     * time, by a scan or a name typed.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Session  $session  The session whose roster it is.
     * @param  list<Registration>  $registrations  Registrations of the session.
     * @return list<Registration> Those given, in the order given.
     */
    public function shown(Caller $caller, Session $session, array $registrations): array
    {
        return $registrations;
    }

    /**
     * Of some people on a session's roster, those whose private photo the roster gives the caller (MEM-13, EVT-1):
     * every one for a caller who reaches the event through the relationship `instructor`, and for anyone else
     * those whose class `private` they see. Any other reader of the roster is given the photo the person
     * gave in its place, and is not told there is a private photo.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Session  $session  The session whose roster it is.
     * @param  list<Person>  $people  People on its roster.
     * @return array<int, true> The row keys of those whose private photo is given.
     */
    public function privatePhotosGiven(Caller $caller, Session $session, array $people): array
    {
        if ($people === []) {
            return [];
        }
        if (in_array(Relationship::Instructor, $this->authorization->listGrantingRelationships($caller, Permission::EventsRosterMineView, $session), true)) {
            return array_fill_keys(array_map(static fn (Person $person): int => $person->id, $people), true);
        }
        $seen = $this->many->listVisibleClasses($caller, $people);
        $given = [];
        foreach ($people as $person) {
            if (in_array(VisibilityClass::Private, $seen[$person->public_id] ?? [], true)) {
                $given[$person->id] = true;
            }
        }

        return $given;
    }

    /**
     * Whether the caller is given a person who is not on the roster, as the roster would give them: a
     * person on the session's waiting list is a mention, named as they would be once registered.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Session  $session  The session whose roster it is.
     * @param  Person  $person  The person.
     */
    public function givesPerson(Caller $caller, Session $session, Person $person): bool
    {
        return true;
    }

    /**
     * Whether a person an answer kept for a repeat named on a roster is still given to the caller, as
     * {@see shown()} gives them: the registration it named, still of that person, still on a roster the
     * caller is given its person of.
     *
     * @param  Caller  $caller  Who repeats the call.
     * @param  AuthorizedPerson  $person  The person named, with the public id of their registration.
     */
    #[\Override]
    public function isStillGranted(Caller $caller, AuthorizedPerson $person): bool
    {
        $registration = Registration::query()->where('public_id', $person->reference)->first();
        $session = $registration === null ? null : Session::query()->whereKey($registration->session_id)->first();
        if ($registration === null || $session === null || $this->personOf($registration)->public_id !== $person->personId->value) {
            return false;
        }

        return $this->shown($caller, $session, [$registration]) !== [];
    }

    /**
     * The person a registration is for.
     *
     * @param  Registration  $registration  The registration.
     */
    public function personOf(Registration $registration): Person
    {
        return Person::query()->whereKey($registration->person_id)->firstOrFail();
    }

    /**
     * The refusal of a mark, or of the roster's photo, of a registration whose person the caller is not
     * given, as {@see shown()} decides it: the refusal at the records naming the key that reads every person
     * ({@see RecordPermissions::notPermitted()}), the request marked so the refusal is counted as one is. Null
     * where the caller is given them.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Session  $session  The session whose roster it is.
     * @param  Registration  $registration  The registration.
     */
    public function withheld(Request $request, Session $session, Registration $registration): ?Refusal
    {
        if ($this->shown(Caller::of($request), $session, [$registration]) !== []) {
            return null;
        }

        return RecordPermissions::notPermitted($request, Permission::MembersPersonView);
    }
}
