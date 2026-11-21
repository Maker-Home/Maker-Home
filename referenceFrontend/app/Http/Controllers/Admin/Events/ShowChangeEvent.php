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
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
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
 * A general event's form also asks the tax class of its seat and of its materials fee
 * ({@see EventTaxClasses}), chosen as the event has them, and carries the event's version tag as this view
 * read it ({@see RecordTags}), which setting a class sends back.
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
     * @param  EventTaxClasses  $taxClasses  The tax classes a general event's lines are offered.
     */
    public function __construct(
        private ApiClient $api,
        private EventChoices $choices,
        private AdminAnswers $answers,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private AdminFeedback $feedback,
        private ListingChoices $listings,
        private EventTaxClasses $taxClasses,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): Response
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
            'taxChoices' => $courseId === null ? $this->taxClasses->choices() : null,
            'etag' => RecordTags::forForm($request, ChangeEvent::FORM, $event->etag),
        ])->render());
    }
}
