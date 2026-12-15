<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\ShapedPathRecordResource;
use App\Http\Controllers\Api\NoShows\ListPersonNoShows;
use App\Http\Controllers\Api\Registrations\ListPersonRegistrations;
use App\Http\Controllers\Api\Registrations\ListSessionRegistrations;
use App\Http\Controllers\Api\Registrations\ReadRegistration;
use App\Http\Resources\NoShows\PersonNoShow;
use App\Http\Resources\Registrations\Registrant;
use App\Http\Resources\Registrations\Registration as RegistrationResource;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\NoShows\PersonNoShowHistory;
use App\Services\Permissions\PersonReads;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\RecordShape;
use App\Support\Api\RecordShapes;
use App\Support\Api\ResolvedPath;

/**
 * A registration in every shape it is given to clients, built again under its rows' locks, for the check of a
 * write's `If-Match` (docs/design.md API-26, EVT-3, EVT-10, EVT-21): a write takes the tag of any of them the
 * caller is given. Its session is held first, shared, as the writes of a registration hold it, and then the
 * registration's row is locked. Its shapes, in the order they are tried, each with the mark its tag carries
 * where it is given, `r` for a read and for an item of a list of its own class, `l` for a row of a page:
 *
 * 1. its read, as {@see ReadRegistration} answers it, and its item of its person's registrations, as
 *    {@see ListPersonRegistrations} gives it, each `r`, each to a caller the read or the list gives it;
 * 2. its item of its session's roster, as {@see ListSessionRegistrations} gives it, `r`: to a caller who holds the
 *    roster's permission for the event, and whom the roster gives the person registered, as an instructor of the
 *    class who is not given the read;
 * 3. its row of its person's history of no-shows, a page, as {@see ListPersonNoShows} gives it, `l`, to a caller
 *    the list gives that person, where it is a no-show.
 *
 * A caller given none of them drew no version and is asked no tag.
 */
final readonly class RegistrationRecordResource implements ShapedPathRecordResource
{
    /** The path parameter that names a registration. */
    public const string PARAMETER = 'registrationId';

    /**
     * @param  RegistrationResources  $resources  The read's answer, the person's list's rows and the roster's rows.
     * @param  ReadPermission  $reads  Whether the caller holds the permission each read or list declares for its record.
     * @param  RosterAuthorization  $authorization  Whether the roster gives the caller the person registered, and how much of them.
     * @param  PersonNoShowHistory  $noShows  The rows of a person's history of no-shows.
     * @param  PersonReads  $people  Whether the caller may address the person a list of a person names.
     */
    public function __construct(
        private RegistrationResources $resources,
        private ReadPermission $reads,
        private RosterAuthorization $authorization,
        private PersonNoShowHistory $noShows,
        private PersonReads $people,
    ) {}

    /**
     * The classes the registration's shapes are built as, in the order they are tried.
     *
     * @return non-empty-list<class-string>
     */
    #[\Override]
    public function shapes(): array
    {
        return [RegistrationResource::class, Registrant::class, PersonNoShow::class];
    }

    /**
     * Hold the registration's session, shared, and lock the registration the path names, then give its shapes
     * for the caller, each built when it is reached.
     *
     * @param  ResolvedPath  $path  The path's records, the registration among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?RecordShapes
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Registration) {
            return null;
        }
        $session = CheckIns::lockedSession($named->session_id);
        $locked = Registration::query()->whereKey($named->id)->lockForUpdate()->first();
        if ($locked === null) {
            return null;
        }

        return new RecordShapes([
            new RecordShape(RegistrationResource::class, false, fn (): ?RegistrationResource => $this->reads->isGrantedFor($caller, ReadRegistration::class, $named) ? $this->resources->read($locked, $caller) : null),
            new RecordShape(RegistrationResource::class, false, fn (): ?RegistrationResource => $this->listsPerson($caller, ListPersonRegistrations::class, $locked) ? $this->resources->registrations([$locked], presentedTo: $caller)[0] : null),
            new RecordShape(Registrant::class, false, fn (): ?Registrant => $this->rosterRow($session, $locked, $caller)),
            new RecordShape(PersonNoShow::class, true, fn (): ?PersonNoShow => $this->listsPerson($caller, ListPersonNoShows::class, $locked) ? $this->noShows->rowOf($locked) : null),
        ]);
    }

    /**
     * The registration as the roster gives it to the caller; null where the roster does not: without the
     * roster's permission for the session, or where it does not give the caller the person registered.
     *
     * @param  Session  $session  Its session, held.
     * @param  Registration  $registration  The registration, locked.
     * @param  Caller  $caller  Who is calling.
     */
    private function rosterRow(Session $session, Registration $registration, Caller $caller): ?Registrant
    {
        if (! $this->reads->isGrantedFor($caller, ListSessionRegistrations::class, $session) || $this->authorization->shown($caller, $session, [$registration]) === []) {
            return null;
        }

        return $this->resources->registrants($session, [$registration], $this->authorization->whole($caller), $caller)[0];
    }

    /**
     * Whether a list of the registration's person gives the caller that person: the permission it declares for
     * them, and the person, whom such a list addresses ({@see PersonReads}).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  class-string  $list  The list's controller.
     * @param  Registration  $registration  The registration.
     */
    private function listsPerson(Caller $caller, string $list, Registration $registration): bool
    {
        $person = Person::query()->whereKey($registration->person_id)->firstOrFail();

        return $this->reads->isGrantedFor($caller, $list, $person)
            && $this->people->isAuthorized($caller, $person);
    }
}
