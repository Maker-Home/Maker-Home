<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\RecordAuthorization;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Events\Event;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\Events\CalendarViewer;
use App\Support\Events\EventsForMembers;
use App\Support\Refusal;

/**
 * Whether a caller of the calendar is in the audience of the events for members (docs/design.md EVT-2,
 * PRM-11; decisions 12 to 14 of the plan): one ask of the permission function for the call, through the
 * relationship `audience` by the key `events.event.mine.view`, as a page's audience is asked. Nothing here
 * works out who is a member or reads a token's scope: a token whose scope reaches nobody else, and a
 * link's token that names no person, are answered as the permission function answers them, which is as a
 * visitor. A caller with no token, a key alone among them, is never asked about: it is a visitor, and is
 * answered here the refusal the permission function gives, in the same words.
 */
final readonly class EventAudiences
{
    /**
     * @param  Authorizer  $permissions  The one permission function.
     * @param  RecordAuthorization  $authorization  The same function's questions that stamp no use.
     */
    public function __construct(private Authorizer $permissions, private RecordAuthorization $authorization) {}

    /**
     * Who the caller is to the calendar on this call.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function viewerOf(Caller $caller): CalendarViewer
    {
        $members = new EventsForMembers;
        if (! $caller->hasToken()) {
            return new CalendarViewer(self::outside($members));
        }
        $result = $this->permissions->checkRecord($caller, Permission::EventsEventMineView, $members);

        return new CalendarViewer($result === true ? null : ($result->code === RefusalCode::AudienceExcludes ? $result : self::outside($members)));
    }

    /**
     * Whether the caller reads every event, as the admins who run events do (docs/design.md ADM-1, EVT-26,
     * API-18, API-25): the one place it is asked, for the read and the list of events alike. They hold the
     * permission to read every event for every record, live now, by a role or a key's grant, and their
     * credential reaches what it gives: a personal token of everything does, and a narrowed one given the
     * events area; a link's token, issued for one record, never does. Such a caller is answered every event
     * whole, drafts and private ones included, with the facts that manage it.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function readsEveryEvent(Caller $caller): bool
    {
        if ($caller->isNobody() || ! TokenChoice::admits($caller, Permission::EventsEventView, false)) {
            return false;
        }

        // Asked without stamping a use: only giving what no other caller is given stamps it (PRM-8).
        return $this->authorization->checkAllRecordsUnstamped($caller, Permission::EventsEventView) === true;
    }

    /**
     * Whether the caller reads every event ({@see readsEveryEvent()}) and is given by it what no other caller
     * would be, such as a draft's picture: then the use of what gives it is stamped (PRM-8).
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function readsEveryEventInUse(Caller $caller): bool
    {
        return $this->readsEveryEvent($caller) && $this->permissions->checkAllRecords($caller, Permission::EventsEventView) === true;
    }

    /**
     * Stamp the role that reads every event as used where the answer gives the caller an event they would
     * not otherwise have been given, a draft or a private one (PRM-8), once for the answer. The facts that
     * manage an event, given on one the caller would have been given anyway, stamp nothing: deciding what an
     * answer shows is no use of a role.
     *
     * @param  Caller  $caller  Who is calling, who reads every event ({@see readsEveryEvent()}).
     * @param  list<Event>  $events  The events the answer gives.
     */
    public function stampWhereHidden(Caller $caller, array $events): void
    {
        foreach ($events as $event) {
            if ($event->published_at === null || $event->private) {
                $this->permissions->checkAllRecords($caller, Permission::EventsEventView);

                return;
            }
        }
    }

    /**
     * The refusal of an event for members to a caller outside the audience, as the permission function
     * words it.
     *
     * @param  EventsForMembers  $members  The audience.
     */
    private static function outside(EventsForMembers $members): Refusal
    {
        $audience = $members->audience();

        return new Refusal(RefusalCode::AudienceExcludes, "This is for {$audience->key->words()}.", "The record is for the set {$audience->key->value}, and the caller is not in it.", audience: $audience);
    }
}
