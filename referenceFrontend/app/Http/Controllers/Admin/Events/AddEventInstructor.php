<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\Support\Admin\FormInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events/{eventId}/instructors`: name one more person as an instructor of an event
 * (docs/design.md EVT-11, setEventInstructors), from Add on its Instructors card, where a class chooses
 * among its course's instructors, or from Add on the page that finds a person, for an event with no
 * course. The person is added after those named already; one named already is left where they are. A
 * refusal is shown at the card in the server's words.
 */
final readonly class AddEventInstructor
{
    /** The form's field that names the person. */
    public const string PERSON = 'personId';

    /** What the page says once it is done. */
    public const string DONE = 'Instructor added.';

    /**
     * @param  EventInstructorList  $list  Reads the list, changes it and sends it.
     */
    public function __construct(private EventInstructorList $list) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form: the person's id.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $personId = trim(FormInput::text($request, self::PERSON));

        return $this->list->change($request, $eventId, static fn (array $now): array => in_array($personId, $now, true) ? $now : [...$now, $personId], self::DONE);
    }
}
