<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/events/{eventId}/instructors/{personId}`: take a person off an event's instructors
 * (docs/design.md EVT-11, setEventInstructors), from the "are you sure" of Remove on their row of the
 * Instructors card: the list is sent without them. A refusal is shown at the card in the server's words.
 */
final readonly class RemoveEventInstructor
{
    /** What the page says once it is done. */
    public const string DONE = 'Instructor removed.';

    /**
     * @param  EventInstructorList  $list  Reads the list, changes it and sends it.
     */
    public function __construct(private EventInstructorList $list) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The box's form, which carries nothing but its path.
     * @param  string  $eventId  The event's id, from the path.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $personId): RedirectResponse
    {
        return $this->list->change($request, $eventId, static fn (array $now): array => array_values(array_filter($now, static fn (string $id): bool => $id !== $personId)), ShowEvent::INSTRUCTORS);
    }
}
