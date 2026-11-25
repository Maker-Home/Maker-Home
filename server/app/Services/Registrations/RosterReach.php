<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\RecordReach;
use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Contracts\PersonReach;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\ReachedPerson;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * How far a caller reads a class's roster and changes its marks (docs/design.md EVT-9, EVT-11, PRM-15,
 * R129), as the permission function answers it. Whose people a caller is given is decided here alone
 * ({@see shown()}): every person registered for a caller who reaches the event through the relationship
 * `instructor`, a role beside it or not, and for anyone else only those whose names they may see, as
 * every other list keeps. The roster's lists, the answers of a check-in and of each mark, and the
 * roster's photo all ask it, and so does the repeat of a check-in kept for its idempotency key
 * ({@see stillGives()}). A caller who holds the permission to see who is registered for every event
 * reads each row whole; an instructor only what taking attendance needs. A caller who manages events
 * changes any mark after attendance is submitted.
 */
final readonly class RosterReach implements PersonReach
{
    /**
     * @param  PermissionAnswer  $permissions  The permission function.
     * @param  RecordReach  $reach  Whether the caller reaches the event through the relationship `instructor`.
     * @param  VisibleClassesOfMany  $many  Whose names the caller may see, for many people at once.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private RecordReach $reach,
        private VisibleClassesOfMany $many,
    ) {}

    /**
     * Whether the caller reads every event's roster whole, and not only as an instructor.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function whole(Caller $caller): bool
    {
        return $this->permissions->holdsForEveryRecord($caller, Permission::EventsEventRegistrationView) === true;
    }

    /**
     * Whether the caller manages the event, and so changes its marks after attendance is submitted.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Event  $event  The event.
     */
    public function manages(Caller $caller, Event $event): bool
    {
        return $this->permissions->forRecord($caller, Permission::EventsEventEdit, $event) === true;
    }

    /**
     * The registrations of an event whose people a caller is given, the one rule for the roster, the
     * check-ins, the answer of each mark and the roster's photo: every one for a caller who reaches the
     * event through the relationship `instructor`, and for the key of hardware pointed at the event, a
     * check-in tablet's, which checks them in as an instructor does (HW-11); and for anyone else those whose
     * names they may see. A tablet's key never holds what lists the roster, so it is given a person only
     * one at a time, by a scan or a name typed. A
     * list asks it before its page is cut, so neither a count nor an empty page tells of a person left out;
     * a mark or the photo asks it of its one registration and refuses one left out at the records.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Event  $event  The event whose roster it is.
     * @param  list<Registration>  $registrations  Registrations of the event.
     * @return list<Registration> Those given, in the order given.
     */
    public function shown(Caller $caller, Event $event, array $registrations): array
    {
        if ($registrations === [] || in_array(Relationship::Instructor, $this->reach->reachedThrough($caller, Permission::EventsEventRosterMineView, $event), true)
            || ($this->reach->pointedAt($caller, Permission::EventsEventCheckInCreate, $event) || $this->reach->pointedAt($caller, Permission::EventsEventRegistrationSearchView, $event))) {
            return $registrations;
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))))->get()->keyBy('id')->all();
        $seen = $this->many->visibleClassesOfMany($caller, array_values($people));

        return array_values(array_filter($registrations, static function (Registration $registration) use ($people, $seen): bool {
            $person = $people[$registration->person_id] ?? null;

            return $person !== null && in_array(VisibilityClass::Name, $seen[$person->public_id] ?? [], true);
        }));
    }

    /**
     * Of some people on an event's roster, those whose private photo the roster gives the caller (MEM-13, EVT-1):
     * every one for a caller who reaches the event through the relationship `instructor`, and for anyone else
     * those whose class `privatePhoto` they see. Any other reader of the roster is given the photo the person
     * gave in its place, and is not told there is a private photo.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Event  $event  The event whose roster it is.
     * @param  list<Person>  $people  People on its roster.
     * @return array<int, true> The row keys of those whose private photo is given.
     */
    public function privatePhotosGiven(Caller $caller, Event $event, array $people): array
    {
        if ($people === []) {
            return [];
        }
        if (in_array(Relationship::Instructor, $this->reach->reachedThrough($caller, Permission::EventsEventRosterMineView, $event), true)) {
            return array_fill_keys(array_map(static fn (Person $person): int => $person->id, $people), true);
        }
        $seen = $this->many->visibleClassesOfMany($caller, $people);
        $given = [];
        foreach ($people as $person) {
            if (in_array(VisibilityClass::PrivatePhoto, $seen[$person->public_id] ?? [], true)) {
                $given[$person->id] = true;
            }
        }

        return $given;
    }

    /**
     * Whether the caller is given a person who is not on the roster, as the roster would give them: a
     * person on the class's waiting list is named only where they would be named once registered.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Event  $event  The event whose roster it is.
     * @param  Person  $person  The person.
     */
    public function givesPerson(Caller $caller, Event $event, Person $person): bool
    {
        if (in_array(Relationship::Instructor, $this->reach->reachedThrough($caller, Permission::EventsEventRosterMineView, $event), true)) {
            return true;
        }

        return in_array(VisibilityClass::Name, $this->many->visibleClassesOfMany($caller, [$person])[$person->public_id] ?? [], true);
    }

    /**
     * Whether a person an answer kept for a repeat named on a roster is still given to the caller, as
     * {@see shown()} gives them: the registration it named, still of that person, still on a roster the
     * caller is given its person of.
     *
     * @param  Caller  $caller  Who repeats the call.
     * @param  ReachedPerson  $person  The person named, with the public id of their registration.
     */
    #[\Override]
    public function stillGives(Caller $caller, ReachedPerson $person): bool
    {
        $registration = Registration::query()->where('public_id', $person->reference)->first();
        $event = $registration === null ? null : Event::query()->whereKey($registration->event_id)->first();
        if ($registration === null || $event === null || $this->personOf($registration)->public_id !== $person->personId->value) {
            return false;
        }

        return $this->shown($caller, $event, [$registration]) !== [];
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
     * given, as {@see shown()} decides it: the refusal at the records naming the key that shows a person's
     * name to its holder for every person ({@see RecordPermissions::notPermitted()}), the request marked so the
     * refusal is counted as one is. Null where the caller is given them.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  Event  $event  The event whose roster it is.
     * @param  Registration  $registration  The registration.
     */
    public function withheld(Request $request, Event $event, Registration $registration): ?Refusal
    {
        if ($this->shown(Caller::of($request), $event, [$registration]) !== []) {
            return null;
        }

        return RecordPermissions::notPermitted($request, VisibilityClass::Name);
    }
}
