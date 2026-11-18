<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\EventRegistration;
use App\ApiClient\PermissionKey;
use App\ApiClient\Registrant;
use App\ApiClient\RegistrantList;
use App\ApiClient\RegistrationState;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * An event's attendance, for the card of who is registered on the admins' page of it (docs/design.md
 * EVT-9, EVT-10): the way to take it ({@see ShowAttendance}), and when it was submitted. Both are the
 * calendar's answer to the admin (`readEvent`), which is read only for an event that takes registrations
 * here, with a confirmed registration on the list, for an admin the API says may read its roster. The
 * way is offered only where the server says the admin may take the attendance.
 */
final readonly class EventAttendance
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Whether the admin may read a roster.
     * @param  UrlGenerator  $urls  The attendance page's address.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private UrlGenerator $urls,
    ) {}

    /**
     * The event's attendance, for the card.
     *
     * @param  CalendarEvent  $event  The event, as readManagedEvent answers it.
     * @param  ?RegistrantList  $registrants  Who is registered, as the card lists them; null where it lists none.
     * @return array{take: ?string, submittedAt: ?\DateTimeImmutable} `take` is the attendance page's
     *                                                                address, or null where it is not offered.
     */
    public function of(CalendarEvent $event, ?RegistrantList $registrants): array
    {
        $none = ['take' => null, 'submittedAt' => null];
        if ($event->registration !== EventRegistration::Here || $registrants === null || ! $this->person->holds(PermissionKey::EventsRosterView)) {
            return $none;
        }
        $confirmed = array_filter($registrants->items, static fn (Registrant $registrant): bool => $registrant->state === RegistrationState::Confirmed);
        if ($confirmed === []) {
            return $none;
        }
        $calendar = $this->api->readEvent($event->id);
        if (! $calendar instanceof CalendarEvent) {
            return $none;
        }

        return [
            'take' => $calendar->yours?->mayTakeAttendance === true ? $this->urls->route('admin.events.attendance', ['eventId' => $event->id]) : null,
            'submittedAt' => $calendar->attendanceSubmittedAt,
        ];
    }
}
