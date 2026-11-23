<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Course;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Courses\CourseTaxClasses;
use App\Http\Controllers\Admin\Events\Listings\ListingChoices;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Events\EventChoices;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/new`: the form that makes an event (createEvent, docs/design.md W-39 steps 1 and
 * 2, W-54): a class of a course or a general event, its title, its categories as boxes that can each be
 * ticked, who it is for, how a person comes, its place, its first meeting, its prices and seats, and
 * whether it asks agreements. It opens in a modal over the list, and is a page of its own with script
 * off.
 *
 * Picking a course fills nothing here: a class's prices, materials fee, duration and seats are its
 * course's, and none is sent for it. `?course=` chooses a course, as Schedule a class on a course's page
 * does, and the course's prices and seats are then drawn read only, as readCourse answers them; so are
 * those of the course of a class started from. `?from=` starts the form from a previous event, which the server fills what is left
 * empty from (decision 24 of the events plan); the form then names that event and chooses nothing for
 * the person. `?hold=1` is Book an area: the same form, with private chosen and an area as its place, for a
 * private use of an area that holds it and that only admins see (decision 25). The areas, categories and
 * courses offered are those the API answers now. Last, where it is posted when it is published
 * ({@see ListingChoices}), but for Book an area, a private use that is posted nowhere. The form carries
 * an idempotency key, so a second press makes no second event, and a second key for the repeat its
 * Repeat may ask ({@see CreateEvent::REPEAT_KEY}), new at each drawing since no repeat was sent before
 * the event was made.
 *
 * A general event's form also asks the tax class of its seat and of its materials fee as the form that
 * changes one does ({@see EventTaxClasses::choices()}): each at the class of its type, or, on Duplicate, as
 * the event started from has it where the person may set them. A class's form draws its course's
 * two classes read only instead, and asks none.
 */
final readonly class ShowNewEvent
{
    /**
     * @param  ApiClient  $api  The API, which names the event it starts from.
     * @param  EventChoices  $choices  The areas, categories and courses to choose from.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  RefusalsForPeople  $refusals  Makes a refusal of the course fit to show.
     * @param  Factory  $views  Blade.
     * @param  ListingChoices  $listings  Where the event is posted when it is published.
     * @param  CourseTaxClasses  $courseTaxClasses  The tax classes of a class's course, drawn read only.
     * @param  EventTaxClasses  $taxClasses  The tax classes a general event's lines are offered.
     */
    public function __construct(
        private ApiClient $api,
        private EventChoices $choices,
        private AdminAnswers $answers,
        private IdempotencyKeys $keys,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private ListingChoices $listings,
        private CourseTaxClasses $courseTaxClasses,
        private EventTaxClasses $taxClasses,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with `from`, `hold` or `course` in its query.
     */
    public function __invoke(Request $request): Response
    {
        $fromId = FormInput::query($request, 'from');
        $from = null;
        if ($fromId !== null) {
            $unopened = $this->answers->unlessRoleGives(PermissionKey::EventsEventViewAll, 'New event');
            if ($unopened !== null) {
                return $unopened;
            }
            $from = $this->api->readEvent($fromId);
            if ($from instanceof Refusal) {
                return $this->answers->refusedPage($from, 'readEvent', 'New event');
            }
        }
        $hold = $from === null && FormInput::query($request, 'hold') === '1';
        $course = $from === null ? FormInput::query($request, 'course') : null;
        $classCourse = $this->classCourse($from?->course->id ?? $course);

        return new Response($this->views->make('admin.events.new', [
            'from' => $from,
            'course' => $course,
            'classCourse' => $classCourse,
            'classTaxClasses' => $this->courseTaxClasses->forClass($classCourse),
            'taxChoices' => $classCourse === null ? $this->taxClasses->choices() : null,
            'listingChoices' => $hold ? null : $this->listings->forNew($from, $classCourse !== null),
            'hold' => $hold,
            'areas' => $this->choices->areas(),
            'categories' => $this->choices->categories(),
            'courses' => $this->choices->courses(),
            'idempotencyKey' => $this->keys->forForm($request, CreateEvent::FORM),
            'repeatKey' => $this->keys->forForm($request, CreateEvent::REPEAT_KEY),
        ])->render());
    }

    /**
     * The course of the class scheduled or started from, whose prices and seats the form draws read only.
     *
     * @param  ?string  $courseId  The course's id; null where the form is for no class yet.
     */
    private function classCourse(?string $courseId): Course|ShownRefusal|null
    {
        if ($courseId === null || $courseId === '') {
            return null;
        }
        $course = $this->api->readCourse($courseId);

        return $course instanceof Refusal ? $this->refusals->forPerson($course, 'readCourse') : $course;
    }
}
