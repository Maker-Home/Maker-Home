<?php

declare(strict_types=1);

namespace App\Services\Events;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Support\Api\Caller;
use App\Support\Events\CalendarViewer;
use App\Support\Events\EventsForMembers;
use App\Support\Refusal;

/**
 * Whether a caller of the calendar is in the audience of the events for members (docs/design.md EVT-2,
 * PRM-11; decisions 12 to 14 of the plan): one ask of the permission function for the call, through the
 * relationship `audience` by the key `events.event.read`, as a page's audience is asked. Nothing here
 * works out who is a member or reads a token's scope: a token whose scope reaches nobody else, and a
 * link's token that names no person, are answered as the permission function answers them, which is as a
 * visitor. A caller with no token, a key alone among them, is never asked about: it is a visitor, and is
 * answered here the refusal the permission function gives, in the same words.
 */
final readonly class EventAudiences
{
    /**
     * @param  PermissionAnswer  $permissions  The one permission function.
     */
    public function __construct(private PermissionAnswer $permissions) {}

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
        $answer = $this->permissions->forRecord($caller, Permission::EventsEventRead, $members);

        return new CalendarViewer($answer === true ? null : ($answer->code === RefusalCode::AudienceExcludes ? $answer : self::outside($members)));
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
