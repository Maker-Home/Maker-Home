<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Contracts\PathRecordAnswer;
use App\Http\Controllers\Api\Registrations\ListEventRegistrations;
use App\Http\Resources\Registrations\Registrant;
use App\Models\Registrations\Registration;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * A registration as the roster gives it to the caller, its row of `/events/{eventId}/registrations`, built
 * again under its row's lock, for the check of a write's `If-Match` (docs/design.md API-26, EVT-10). It is
 * the record a mark of completion is made from, by an instructor of the class, who is not given the
 * registration's read, or by an admin who takes attendance, and so is registered under its type,
 * `registrant`. Its event is held, shared, and then the registration's row is locked, in the order a mark of
 * completion locks them. Nothing is answered to a caller the roster would not give the row: one without the
 * permission the roster declares for the event, or one the roster does not give the person registered.
 */
final readonly class RegistrantRecordAnswer implements PathRecordAnswer
{
    /** The name a row of an event's roster is registered under, the record's type. */
    public const string NAME = 'registrant';

    /**
     * @param  RegistrationAnswers  $answers  The roster's row.
     * @param  RosterReach  $reach  Whether the roster gives the caller the person registered, and how much of them.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the roster declares for the event.
     */
    public function __construct(
        private RegistrationAnswers $answers,
        private RosterReach $reach,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the registration the path names, and answer it as the roster would; nothing where the roster
     * would not give it to the caller.
     *
     * @param  ResolvedPath  $path  The path's records, the registration among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?Registrant
    {
        $named = $path->records[RegistrationRecordAnswer::PARAMETER] ?? null;
        if (! $named instanceof Registration) {
            return null;
        }
        $event = CheckIns::lockedEvent($named->event_id);
        if (! $this->reads->holdsFor($caller, ListEventRegistrations::class, $event)) {
            return null;
        }
        $locked = Registration::query()->whereKey($named->id)->lockForUpdate()->first();
        if ($locked === null || $this->reach->shown($caller, $event, [$locked]) === []) {
            return null;
        }

        return $this->answers->registrants($event, [$locked], $this->reach->whole($caller), $caller)[0];
    }
}
