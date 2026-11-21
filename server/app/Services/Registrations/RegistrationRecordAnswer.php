<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PermissionAnswer;
use App\Contracts\ShapedPathRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Controllers\Api\NoShows\ListPersonNoShows;
use App\Http\Controllers\Api\Registrations\ListEventRegistrations;
use App\Http\Controllers\Api\Registrations\ListPersonEventRegistrations;
use App\Http\Controllers\Api\Registrations\ReadEventRegistration;
use App\Http\Resources\NoShows\PersonNoShow;
use App\Http\Resources\Registrations\Registrant;
use App\Http\Resources\Registrations\Registration as RegistrationAnswer;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\NoShows\PersonNoShowHistory;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\RecordShape;
use App\Support\Api\RecordShapes;
use App\Support\Api\ResolvedPath;

/**
 * A registration in every shape it is given to clients, built again under its rows' locks, for the check of a
 * write's `If-Match` (docs/design.md API-26, EVT-3, EVT-10, EVT-21): a write takes the tag of any of them the
 * caller is given. Its event is held first, shared, as the writes of a registration hold it, and then the
 * registration's row is locked. Its shapes, in the order they are tried, each with the mark its tag carries
 * where it is given, `r` for a read and for an item of a list of its own class, `l` for a row of a page:
 *
 * 1. its read, as {@see ReadEventRegistration} answers it, and its item of its person's registrations, as
 *    {@see ListPersonEventRegistrations} gives it, each `r`, each to a caller the read or the list gives it;
 * 2. its item of its event's roster, as {@see ListEventRegistrations} gives it, `r`: to a caller who holds the
 *    roster's permission for the event, and whom the roster gives the person registered, as an instructor of the
 *    class who is not given the read;
 * 3. its row of its person's history of no-shows, a page, as {@see ListPersonNoShows} gives it, `l`, to a caller
 *    the list gives that person, where it is a no-show.
 *
 * A caller given none of them drew no version and is asked no tag.
 */
final readonly class RegistrationRecordAnswer implements ShapedPathRecordAnswer
{
    /** The path parameter that names a registration. */
    public const string PARAMETER = 'eventRegistrationId';

    /**
     * @param  RegistrationAnswers  $answers  The read's answer, the person's list's rows and the roster's rows.
     * @param  ReadPermission  $reads  Whether the caller holds the permission each read or list declares for its record.
     * @param  RosterReach  $reach  Whether the roster gives the caller the person registered, and how much of them.
     * @param  PersonNoShowHistory  $noShows  The rows of a person's history of no-shows.
     * @param  PermissionAnswer  $permissions  Whether the caller sees the name of the person a list of a person names.
     */
    public function __construct(
        private RegistrationAnswers $answers,
        private ReadPermission $reads,
        private RosterReach $reach,
        private PersonNoShowHistory $noShows,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The classes the registration's shapes are built as, in the order they are tried.
     *
     * @return non-empty-list<class-string>
     */
    #[\Override]
    public function shapes(): array
    {
        return [RegistrationAnswer::class, Registrant::class, PersonNoShow::class];
    }

    /**
     * Hold the registration's event, shared, and lock the registration the path names, then give its shapes
     * for the caller, each built when it is reached.
     *
     * @param  ResolvedPath  $path  The path's records, the registration among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?RecordShapes
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Registration) {
            return null;
        }
        $event = CheckIns::lockedEvent($named->event_id);
        $locked = Registration::query()->whereKey($named->id)->lockForUpdate()->first();
        if ($locked === null) {
            return null;
        }

        return new RecordShapes([
            new RecordShape(RegistrationAnswer::class, false, fn (): ?RegistrationAnswer => $this->reads->holdsFor($caller, ReadEventRegistration::class, $named) ? $this->answers->read($locked, $caller) : null),
            new RecordShape(RegistrationAnswer::class, false, fn (): ?RegistrationAnswer => $this->listsPerson($caller, ListPersonEventRegistrations::class, $locked) ? $this->answers->registrations([$locked], presentedTo: $caller)[0] : null),
            new RecordShape(Registrant::class, false, fn (): ?Registrant => $this->rosterRow($event, $locked, $caller)),
            new RecordShape(PersonNoShow::class, true, fn (): ?PersonNoShow => $this->listsPerson($caller, ListPersonNoShows::class, $locked) ? $this->noShows->rowOf($locked) : null),
        ]);
    }

    /**
     * The registration as the roster gives it to the caller; null where the roster does not: without the
     * roster's permission for the event, or where it does not give the caller the person registered.
     *
     * @param  Event  $event  Its event, held.
     * @param  Registration  $registration  The registration, locked.
     * @param  Caller  $caller  Who is calling.
     */
    private function rosterRow(Event $event, Registration $registration, Caller $caller): ?Registrant
    {
        if (! $this->reads->holdsFor($caller, ListEventRegistrations::class, $event) || $this->reach->shown($caller, $event, [$registration]) === []) {
            return null;
        }

        return $this->answers->registrants($event, [$registration], $this->reach->whole($caller), $caller)[0];
    }

    /**
     * Whether a list of the registration's person gives the caller that person: the permission it declares for
     * them, and their name, which such a list asks to see.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  class-string  $list  The list's controller.
     * @param  Registration  $registration  The registration.
     */
    private function listsPerson(Caller $caller, string $list, Registration $registration): bool
    {
        $person = Person::query()->whereKey($registration->person_id)->firstOrFail();

        return $this->reads->holdsFor($caller, $list, $person)
            && in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $person->publicId()), true);
    }
}
