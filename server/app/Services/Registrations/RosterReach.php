<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\RecordReach;
use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Support\Api\AnswerWithheld;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * How far a caller reads a class's roster and changes its marks (docs/design.md EVT-9, EVT-11, PRM-15,
 * R129), as the permission function answers it. Whose people a caller is given is decided here alone
 * ({@see shown()}): every person registered for a caller who reaches the event through the relationship
 * `instructor`, a role beside it or not, and for anyone else only those whose names they may see, as
 * every other list keeps. The roster's lists, the answers of a check-in and of each mark, and the
 * roster's photo all ask it. A caller who holds the permission to see who is registered for every event
 * reads each row whole; an instructor only what taking attendance needs. A caller who manages events
 * changes any mark after attendance is submitted.
 */
final readonly class RosterReach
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
        return $this->permissions->holdsForEveryRecord($caller, Permission::EventsRegistrationViewAll) === true;
    }

    /**
     * Whether the caller manages the event, and so changes its marks after attendance is submitted.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Event  $event  The event.
     */
    public function manages(Caller $caller, Event $event): bool
    {
        return $this->permissions->forRecord($caller, Permission::EventsEventManage, $event) === true;
    }

    /**
     * The registrations of an event whose people a caller is given, the one rule for the roster, the
     * check-ins, the answer of each mark and the roster's photo: every one for a caller who reaches the
     * event through the relationship `instructor`, and for anyone else those whose names they may see. A
     * list asks it before its page is cut, so neither a count nor an empty page tells of a person left out;
     * a mark or the photo asks it of its one registration and answers one left out as not found.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Event  $event  The event whose roster it is.
     * @param  list<Registration>  $registrations  Registrations of the event.
     * @return list<Registration> Those given, in the order given.
     */
    public function shown(Caller $caller, Event $event, array $registrations): array
    {
        if ($registrations === [] || in_array(Relationship::Instructor, $this->reach->reachedThrough($caller, Permission::EventsRosterView, $event), true)) {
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
     * given, as {@see shown()} decides it: not found, exactly as an id that names nothing, the request
     * marked so the refusal is counted as one is. Null where the caller is given them.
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
        AnswerWithheld::mark($request);

        return StandardRefusals::notFound();
    }
}
