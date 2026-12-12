<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/instructors/choose`: the form that adds an instructor to a class
 * (docs/design.md EVT-11, setEventInstructors), a choice among its course's instructors not named on it
 * yet ({@see EventInstructorCard}), which Add instructor in the head of the event's card Instructors opens
 * in a modal, and which is a page of its own with script off. It reads the event (readEvent), for its
 * version tag and, for an event of a run, which events the change can reach, and the course's instructors
 * (listCourseInstructors). For an event of a run it first asks which events take the person
 * (admin/events/rangeChoice.blade.php, EVT-15). Its press is {@see AddEventInstructor}, which sends a
 * refusal back here.
 */
final readonly class ShowChooseEventInstructor
{
    /** The form's title. */
    public const string TITLE = 'Add an instructor';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  EventInstructorCard  $card  The instructors offered.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private EventInstructorCard $card,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): Response
    {
        $this->access->token();
        $event = $this->pool->readEvent($eventId)->answer();
        if ($event instanceof Refusal) {
            return $this->pages->refusedPage($event, 'readEvent', self::TITLE);
        }

        return new Response($this->views->make('admin.events.chooseInstructor', [
            'event' => $event,
            'offered' => $this->card->offered($event),
            'etag' => RecordTags::forForm($request, EventInstructorCard::FORM, $event->etag),
        ])->render());
    }
}
