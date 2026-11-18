<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\EventRegistration;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\WaitlistEntry;
use App\Http\Controllers\Public\Events\WaitlistWords;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * An event's waiting list, for the admins' page of it (docs/design.md EVT-31, `listEventWaitlistEntries`):
 * the people waiting or with a seat offered, in the order they joined, as the server lists them. It is
 * drawn only where the event has a waiting list, a limit of seats on an event people register for here,
 * and only for a person the API says may see every registration.
 */
final readonly class EventWaitlist
{
    /** How many places the card lists. */
    public const int PAGE = 100;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  What the admin may do.
     * @param  RefusalsForPeople  $refusals  A refused list as the page shows it.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The places for the page, where the card is drawn.
     *
     * @param  CalendarEvent  $event  The event, as readManagedEvent answered it.
     * @return list<WaitlistEntry>|ShownRefusal|null The places waiting or offered; the refusal of their
     *                                               list; null where the card is not drawn.
     */
    public function of(CalendarEvent $event): array|ShownRefusal|null
    {
        if ($event->registration !== EventRegistration::Here || $event->seats?->limit === null || ! $this->person->holds(PermissionKey::EventsRegistrationViewAll)) {
            return null;
        }
        $list = $this->api->listEventWaitlistEntries($event->id, null, null, self::PAGE);
        if ($list instanceof Refusal) {
            return $this->refusals->forPerson($list, 'listEventWaitlistEntries');
        }

        return array_values(array_filter($list->items, static fn (WaitlistEntry $entry): bool => WaitlistWords::standing($entry)));
    }
}
