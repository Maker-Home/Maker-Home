<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\Registrations\WaitlistEntry;
use App\Models\Registrations\EventWaitlistEntry;
use App\Services\Registrations\WaitlistAnswers;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a place on an event's waitlist (docs/design.md EVT-31): its person's own, by its link, or any for a
 * role that manages events; one the caller may not reach is answered not found. Where it stands and its
 * place in line are worked out now.
 */
final readonly class ReadEventWaitlistEntry
{
    /**
     * @param  WaitlistAnswers  $answers  The answer.
     * @param  PermissionAnswer  $permissions  Whether the caller lists who is registered.
     */
    public function __construct(
        private WaitlistAnswers $answers,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The place.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  EventWaitlistEntry  $eventWaitlistEntryId  The place the path names.
     */
    public function __invoke(Request $request, EventWaitlistEntry $eventWaitlistEntryId): WaitlistEntry
    {
        return $this->answers->of([$eventWaitlistEntryId], true, $this->permissions->holdsForEveryRecord(Caller::of($request), Permission::EventsRegistrationViewAll) === true)[0];
    }
}
