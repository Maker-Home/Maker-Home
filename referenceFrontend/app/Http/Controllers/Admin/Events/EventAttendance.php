<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ManagedEvent;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * An event's attendance, for the card of who is registered on the admins' page of it (docs/design.md
 * EVT-9, EVT-10): the way to take it ({@see ShowAttendance}), and when it was submitted. Both come from
 * the admins' read of the event that the page already made (`readManagedEvent`), so nothing more is read.
 * The way is drawn where the server says whether the admin may take the attendance (`offered`), and has
 * an address only where it says they may.
 */
final readonly class EventAttendance
{
    /**
     * @param  UrlGenerator  $urls  The attendance page's address.
     */
    public function __construct(
        private UrlGenerator $urls,
    ) {}

    /**
     * The event's attendance, for the card.
     *
     * @param  ManagedEvent  $managed  The event, as readManagedEvent answers it.
     * @return array{offered: bool, take: ?string, submittedAt: ?\DateTimeImmutable} `offered` is false
     *                                                                               where the server does not
     *                                                                               say; `take` is the
     *                                                                               attendance page's address,
     *                                                                               or null where the admin
     *                                                                               may not take it.
     */
    public function of(ManagedEvent $managed): array
    {
        return [
            'offered' => $managed->mayTakeAttendance !== null,
            'take' => $managed->mayTakeAttendance === true ? $this->urls->route('admin.events.attendance', ['eventId' => $managed->event->id]) : null,
            'submittedAt' => $managed->event->attendanceSubmittedAt,
        ];
    }
}
