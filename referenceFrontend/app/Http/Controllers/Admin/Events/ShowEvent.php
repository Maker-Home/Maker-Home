<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\InstructorPay\InstructorPayCard;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Events\EventActions;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}`: one event as readManagedEvent answers it, a draft or a private one
 * among them (docs/design.md W-39, W-54, EVT-8, EVT-15), led by what can be done to it now: publish,
 * move or give it its times and place, cancel, repeat, change its facts, and start a new event from it,
 * each offered only for a state that takes it ({@see EventActions}) and drawn disabled for a person the
 * API does not say may manage events. Below them, everything the server holds for it: its type, its text, its meetings, who
 * teaches it ({@see EventInstructorCard}) and, for a class, how they are paid ({@see InstructorPayCard}), its place with the online link, who it is for, how a person comes, its seats and prices, what it asks, a
 * move or a canceling with its reason, and for an event of a run the day the run ends, as the server
 * answers it. A canceled event shows why and offers nothing. Under them, for an admin the API says may
 * see every registration, who is registered ({@see EventRegistrants}), with Add a person and Cancel for
 * one it says may manage them, and, where the server says the admin may, the way to take its attendance
 * with when it was submitted ({@see EventAttendance}); where it has a waiting list, who is waiting, in
 * order ({@see EventWaitlist}); and the seats being held ({@see EventHolds}), with Let go. Above its head
 * stands the way back: opened from the list of events, Back, Previous and Next through that list with the
 * same filters, with its place and the total (readManagedEventNeighbors, {@see Stepping}); opened any
 * other way, Back alone, to the list with nothing set.
 *
 * Publishing and canceling are each an "are you sure" box on this page; canceling asks its reason there.
 * Each carries an idempotency key, so a second press does it once.
 */
final readonly class ShowEvent
{
    /** The name of the publish box's form, as its refusal names it. */
    public const string PUBLISH_FORM = 'publish';

    /** The name of the cancel box's form, as its refusal names it. */
    public const string CANCEL_FORM = 'cancel';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $answers  The page when the API refuses.
     * @param  CurrentPerson  $person  What the person may do.
     * @param  IdempotencyKeys  $keys  The boxes' idempotency keys.
     * @param  Factory  $views  Blade.
     * @param  EventRegistrants  $registrants  Who is registered.
     * @param  EventHolds  $holds  The seats being held.
     * @param  EventInstructorCard  $instructors  Who teaches it.
     * @param  EventAttendance  $attendance  The way to take its attendance, and when it was submitted.
     * @param  EventWaitlist  $waitlist  Who is waiting.
     * @param  InstructorPayCard  $pay  How its instructors are paid.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list's address, for Back alone.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $answers,
        private CurrentPerson $person,
        private IdempotencyKeys $keys,
        private Factory $views,
        private EventRegistrants $registrants,
        private EventHolds $holds,
        private EventInstructorCard $instructors,
        private EventAttendance $attendance,
        private EventWaitlist $waitlist,
        private InstructorPayCard $pay,
        private Stepping $stepping,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's address in `from`.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): Response
    {
        $event = $this->api->readManagedEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readManagedEvent', 'Event');
        }

        $steps = $this->stepping->steps($request, EventList::ROUTE, $eventId, 'admin.events.show', 'eventId') ?? Steps::backAlone($this->urls->route(EventList::ROUTE));
        $registrants = $this->registrants->of($eventId, FormInput::query($request, EventRegistrants::CURSOR));

        return new Response($this->views->make('admin.events.show', [
            'managed' => $event,
            'event' => $event->event,
            'steps' => $steps,
            'actions' => new EventActions($event),
            'mayManage' => $this->person->holds(PermissionKey::EventsEventManage),
            'publishKey' => $this->keys->forForm($request, self::PUBLISH_FORM),
            'cancelKey' => $this->keys->forForm($request, self::CANCEL_FORM),
            'registrants' => $registrants,
            'attendance' => $this->attendance->of($event),
            'registrantKey' => $this->keys->forForm($request, CancelRegistrant::FORM),
            'holds' => $this->holds->of($eventId),
            'instructors' => $this->instructors->of($event->event),
            'waitlist' => $this->waitlist->of($event->event),
            'pay' => $this->pay->ofEvent($event),
        ])->render());
    }
}
