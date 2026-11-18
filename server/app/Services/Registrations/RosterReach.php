<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Support\Api\Caller;

/**
 * How far a caller reads a class's roster and changes its marks (docs/design.md EVT-9, EVT-11, PRM-15,
 * R129), as the permission function answers it. A caller who holds the permission to see who is registered
 * for every event reads the roster whole, of each person whose name they may see. One who holds only the
 * permission to see the roster, as an instructor of the class does, reads every person registered, and
 * only what taking attendance needs. A caller who manages events changes any mark after attendance is
 * submitted.
 */
final readonly class RosterReach
{
    /**
     * @param  PermissionAnswer  $permissions  The permission function.
     * @param  VisibleClassesOfMany  $many  Whose names the caller may see, for many people at once.
     */
    public function __construct(
        private PermissionAnswer $permissions,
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
     * The registrations whose people a caller is given on the roster: every one for an instructor, and for
     * a caller who reads it whole those whose names they may see.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<Registration>  $registrations  The registrations.
     * @return list<Registration> In the order given.
     */
    public function given(Caller $caller, array $registrations): array
    {
        if ($registrations === [] || ! $this->whole($caller)) {
            return $registrations;
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $registrations))))->get()->keyBy('id')->all();
        $seen = $this->many->visibleClassesOfMany($caller, array_values($people));

        return array_values(array_filter($registrations, static function (Registration $registration) use ($people, $seen): bool {
            $person = $people[$registration->person_id] ?? null;

            return $person !== null && in_array(VisibilityClass::Name, $seen[$person->public_id] ?? [], true);
        }));
    }
}
