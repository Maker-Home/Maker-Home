<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Registrations\WaitlistEntry;
use App\Models\Registrations\EventWaitlistEntry;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Registrations\WaitlistAnswers;
use App\Services\Registrations\Waitlists;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Leave an event's waitlist (docs/design.md EVT-31): the place ends as left. With a seat offered this says
 * no to it, and the seat passes on at once. An admin of events removes a place this way. One ended is
 * answered as it stands.
 *
 * An integration key given the permission removes any place as an admin does, and the place records the
 * key as who ended it (API-22). Until the migration that keeps the key has run, a key is refused as
 * unavailable. A link's token of an address, which names no person, ends the place in nobody's name, as
 * before.
 */
final readonly class LeaveEventWaitlist
{
    /**
     * @param  Waitlists  $waitlists  Leaves it.
     * @param  WaitlistAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who leaves it: the caller's person, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the place keeps the key yet.
     * @param  PermissionAnswer  $permissions  Whether the caller lists who is registered.
     */
    public function __construct(
        private Waitlists $waitlists,
        private WaitlistAnswers $answers,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Leave it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  EventWaitlistEntry  $eventWaitlistEntryId  The place the path names.
     * @return WaitlistEntry|Refusal A refusal with code `unavailable` for a key while the update that keeps it has not run.
     */
    public function __invoke(Request $request, EventWaitlistEntry $eventWaitlistEntryId): WaitlistEntry|Refusal
    {
        $caller = Caller::of($request);
        // A link's token of an address names no person, and ends the place in nobody's name.
        $by = $this->actors->of($caller) ?? ($caller->hasToken() ? ActedBy::system() : null);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'remove people from an event\'s waitlist', ['event_waitlist_entries.ended_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $left = $this->waitlists->leave($eventWaitlistEntryId, $by);

        return $this->answers->of([$left], true, $this->permissions->holdsForEveryRecord($caller, Permission::EventsRegistrationViewAll) === true)[0];
    }
}
