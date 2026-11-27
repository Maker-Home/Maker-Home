<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Courses\CourseTaxClasses;
use App\Http\Controllers\Admin\Events\Listings\ListingChoices;
use App\Http\Controllers\Admin\InstructorPay\InstructorPayGroup;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Events\EventChoices;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Events\EventActions;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}/edit`: the event's one Edit (docs/design.md W-39 step 5, EVT-15), drawn with
 * what the server holds now: its title, text, categories, course, who it is for, how a person comes, its
 * prices and seats, and whether it asks agreements. A class's prices, materials fee, seats and duration are
 * its course's, drawn read only as readCourse answers them, with the tax class of its course's lines where
 * the course's answer gives them ({@see CourseTaxClasses::forClass()}). A class's form adds readCourse, and
 * readTaxTable for the classes' names where the course sets a line apart. A published event is not offered
 * private. The form carries the values it was drawn with, so only what is typed otherwise is sent
 * ({@see EventInput}).
 *
 * After the facts, for an event that is not over, its Date and time, each meeting a row with how it repeats
 * under them, as New event asks them, and its Location, offered from the areas in use and the one it holds
 * already, read by listEventAreas for a person who may call `changeEvent`; a published event adds the Reason,
 * which people read on the calendar beside a move. The form carries the idempotency key its repeat is sent
 * with. Where its times were saved and a later call refused ({@see ChangeEvent::TIMES_SAVED}), or a new
 * event's repeat was refused ({@see CreateEvent}), the times and location are drawn as the event holds them
 * and the rule as sent, with what the new event's page would have said of its picture or tax classes. An
 * event that is over shows its location alone.
 *
 * After the fields stands its picture ({@see EventPictureInput}): the one it has, the field that sets
 * another, and the tick that removes it. Then where it is posted ({@see ListingChoices}), as its listings say.
 * A general event's form also asks the tax class of its seat and of its materials fee
 * ({@see EventTaxClasses}), chosen as the event has them, and carries the event's version tag as this view
 * read it ({@see RecordTags}), which the save sends back.
 *
 * For an event people register for here, after its prices and seats stands what a registration lets its
 * holder into (EVT-34, EVT-39), the fields the course form draws, offered from the areas and tools the admin
 * may see ({@see EventAccessChoices}), a door not kept unlocked yet starting at the first meeting's window.
 * They are drawn disabled with the kit's sentence for a person who may not call `changeEvent`, the permission
 * the server checks them against. For a class, after Access stands the group Instructor pay
 * ({@see InstructorPayGroup}, INS-3), where readEvent gives the arrangement: From the course first, then the
 * fields, drawn disabled with the kit's sentence for a person who may not set the pay. After them stands the
 * group Links ({@see EventLinksInput}, EVT-11), the event's own links as rows, where readEvent gives them,
 * drawn disabled with the kit's sentence where its answer says the person may not set them
 * (`yours.maySetLinks`). The event's own fields, its times and location, its listings and its picture are
 * drawn disabled for a person who may not call `changeEvent`, so a person who may set the pay or the links alone
 * opens the form for that. After a later call of the save was refused, the form says that the other changes
 * were saved ({@see SeveralCallSave}).
 */
final readonly class ShowChangeEvent
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  EventChoices  $choices  The categories, courses and areas to choose from.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  Makes a refusal of the course fit to show.
     * @param  Factory  $views  Blade.
     * @param  AdminFeedback  $feedback  Whether the other changes were saved before a later call was refused.
     * @param  ListingChoices  $listings  Where the event is posted.
     * @param  EventTaxClasses  $taxClasses  The tax classes a general event's lines are offered.
     * @param  CourseTaxClasses  $courseTaxClasses  The tax classes of a class's course, drawn read only.
     * @param  EventAccessChoices  $accessChoices  The areas and tools a registration may open.
     * @param  CurrentPerson  $person  Whether the person may call `changeEvent`, and so change the event and its access.
     * @param  InstructorPayGroup  $pay  A class's group Instructor pay.
     * @param  IdempotencyKeys  $keys  The key the repeat is sent with.
     * @param  ListedItemsChoice  $items  The Store items a general event may list, for its group Store items.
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
        private CourseTaxClasses $courseTaxClasses,
        private EventAccessChoices $accessChoices,
        private CurrentPerson $person,
        private InstructorPayGroup $pay,
        private IdempotencyKeys $keys,
        private ListedItemsChoice $items,
    ) {}

    /**
     * The form.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): Response
    {
        $unopened = $this->answers->unlessRoleGives('readEventNeighbors', 'Edit the event');
        if ($unopened !== null) {
            return $unopened;
        }
        $event = $this->api->readEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readEvent', 'Edit the event');
        }

        $courseId = $event->course?->id;
        $read = $courseId === null ? null : $this->api->readCourse($courseId);
        $course = $read instanceof Refusal ? $this->refusals->forPerson($read, 'readCourse') : $read;
        $mayManage = $this->person->mayCall('changeEvent');
        $timesOpen = (new EventActions($event))->meetings;
        $timesSaved = $this->feedback->kept(ChangeEvent::TIMES_SAVED);

        return new Response($this->views->make('admin.events.edit', [
            'classCourse' => $course,
            'classTaxClasses' => $this->courseTaxClasses->forClass($course),
            'event' => $event,
            'categories' => $this->choices->categories(),
            'courses' => $this->choices->courses(),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'accessChoices' => $event->access === null ? null : $this->accessChoices->around($event->access, self::firstMeetingSeconds($event)),
            'mayChangeAccess' => $this->person->mayCall('changeEvent'),
            'mayManage' => $this->person->mayCall('changeEvent'),
            'timesOpen' => $timesOpen,
            'areas' => $timesOpen && $mayManage ? $this->choices->areas() : [],
            'idempotencyKey' => $this->keys->forForm($request, ChangeEvent::FORM),
            'timesSaved' => $timesSaved !== null,
            'notices' => array_values(array_filter([$timesSaved['words'] ?? null, EventPictureInput::notSaved($this->feedback), EventTaxClasses::notSaved($this->feedback)], is_string(...))),
            'pay' => $this->pay->ofEvent($event),
            'links' => $event->links === null ? null : EventLinksInput::drawn($request, $event),
            'linksWhyOff' => $event->yours?->maySetLinks === true ? null : NoPermission::WORDS,
            'listingChoices' => $this->listings->forChange($event),
            'taxChoices' => $courseId === null ? $this->taxClasses->choices() : null,
            // A general event's Store items; a class's are its course's, chosen on the course (EVT-45).
            'itemRows' => $courseId === null ? $this->items->rows($event->itemIds ?? [], $request) : null,
            'itemsListed' => ListedItemsChoice::listed($event->itemIds),
            'itemsWhyOff' => $this->items->mayChoose() ? null : NoPermission::WORDS,
            'etag' => RecordTags::forForm($request, ChangeEvent::FORM, $event->etag),
        ])->render());
    }

    /**
     * The length of the event's first meeting, from which a door not kept unlocked yet starts.
     *
     * @param  CalendarEvent  $event  The event as readEvent answered it.
     * @return ?int Null for an event with no meeting yet.
     */
    private static function firstMeetingSeconds(CalendarEvent $event): ?int
    {
        $first = $event->meetings[0] ?? null;

        return $first === null ? null : max(0, $first->endsAt->getTimestamp() - $first->startsAt->getTimestamp());
    }
}
