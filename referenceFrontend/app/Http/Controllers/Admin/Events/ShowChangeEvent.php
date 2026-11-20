<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Events\Listings\ListingChoices;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Events\EventChoices;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/edit`: the form that changes an event's facts (changeEvent, docs/design.md
 * W-39 step 5): its title, text, categories, course, who it is for, how a person comes, its prices and
 * seats, and whether it asks the waiver, drawn with what the server holds now. A class's prices,
 * materials fee, seats and duration are its course's, drawn read only as readCourse answers them, the
 * one call a class's form adds. Its times and its place are another form's, the one writer of them; the
 * form shows the place, and leads to that form. A published event is not offered private. The form
 * carries the values it was drawn with, so only what is typed otherwise is sent ({@see EventInput}).
 * After the fields stands its picture ({@see EventPictureInput}): the one it has, the field that sets
 * another, and the tick that removes it. Then where it is posted ({@see ListingChoices}), as its listings say.
 */
final readonly class ShowChangeEvent
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  EventChoices  $choices  The categories and courses to choose from.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  Makes a refusal of the course fit to show.
     * @param  Factory  $views  Blade.
     * @param  AdminFeedback  $feedback  Whether the other changes were saved before the picture was refused.
     * @param  ListingChoices  $listings  Where the event is posted.
     */
    public function __construct(
        private ApiClient $api,
        private EventChoices $choices,
        private AdminAnswers $answers,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private AdminFeedback $feedback,
        private ListingChoices $listings,
    ) {}

    /**
     * The form.
     *
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(string $eventId): Response
    {
        $event = $this->api->readManagedEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readManagedEvent', 'Edit the event');
        }

        $courseId = $event->event->course?->id;
        $course = $courseId === null ? null : $this->api->readCourse($courseId);

        return new Response($this->views->make('admin.events.edit', [
            'managed' => $event,
            'classCourse' => $course instanceof Refusal ? $this->refusals->forPerson($course, 'readCourse') : $course,
            'event' => $event->event,
            'categories' => $this->choices->categories(),
            'courses' => $this->choices->courses(),
            'othersSaved' => EventPictureInput::othersSaved($this->feedback),
            'listingChoices' => $this->listings->forChange($event),
        ])->render());
    }
}
