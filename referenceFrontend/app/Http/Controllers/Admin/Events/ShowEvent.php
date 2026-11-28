<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\EventRegistration;
use App\ApiClient\Refusal;
use App\ApiClient\Registrant;
use App\ApiClient\RegistrationState;
use App\Http\Controllers\Admin\InstructorPay\InstructorPayCard;
use App\Http\Controllers\Admin\InstructorPay\InstructorPayGroup;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Events\CheckInTabletsCard;
use App\Support\Admin\Events\EventActions;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\Relationships;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}`: one event as readEvent answers it, a draft or a private one
 * among them (docs/design.md W-39, W-54, EVT-8, EVT-15), led by what can be done to it now: publish,
 * cancel, edit it, its times, place and how it repeats among its fields, and start a new event from it,
 * each offered only for a state that takes it ({@see EventActions}) and drawn disabled for a person who may
 * not make its call. Below them, everything the server holds for it: its type, its text, its meetings, who
 * teaches it ({@see EventInstructorCard}) and, for a class, how they are paid ({@see InstructorPayCard}), its place with the online link, who it is for, how a person comes, its seats and prices, what it asks, a
 * move or a canceling with its reason, and for an event of a run the day the run ends, as the server
 * answers it, and the card of the check-in tablets, from which one is pointed at the event and released
 * ({@see CheckInTabletsCard}). The summary lists its documents: a class's course's, then the event's own
 * links (EVT-11), each opening in a new tab with its host, with no press of their own, since Edit sets the
 * links. A canceled event shows why and offers nothing. Under them, for an admin the API says may
 * see every registration, who is registered ({@see EventRegistrants}), with Add a person and Cancel for
 * one it says may manage them and Send a new pass on a row with a working class pass
 * ({@see ReissueRegistrantPass}), and, where the server says the admin may, the way to take its attendance
 * with when it was submitted ({@see EventAttendance}); where it has a waiting list, who is waiting, in
 * order ({@see EventWaitlist}); and the seats being held ({@see EventHolds}), with Let go. Above its head
 * stands the way back: opened from the list of events, Back, Previous and Next through that list with the
 * same filters, with its place and the total (readEventNeighbors, {@see Stepping}); opened any
 * other way, Back alone, to the list with nothing set. For an event people register for here, what a
 * registration lets its holder into, after its place, which Edit sets ({@see ShowChangeEvent}), and
 * after who is registered, who came in on its passes ({@see EventAccessLog}); where that log is asked for
 * by its Show who came in and the server first asks the admin to confirm it is them, the page answers the
 * way to that dialog.
 *
 * Its summary opens with its picture (EVT-42), read from the admin's own address ({@see ShowEventPicture}),
 * with Remove the picture for a canceled event alone ({@see RemoveEventPicture}), and the page says, in a
 * notice that stays, where the event was just created and its picture refused ({@see CreateEvent}), and
 * another where a tax class of its lines was refused ({@see EventTaxClasses::notSaved()}).
 *
 * Under what it asks stands where it is posted (EVT-38), from the listings the read answers, with what to
 * post by hand and the way to mark it posted ({@see Listings\ShowMarkListing}).
 *
 * Publishing and canceling are each an "are you sure" box on this page; canceling asks its reason there.
 * Each carries an idempotency key, so a second press does it once.
 *
 * The event has one Edit, which holds every field of its own, its times, location and how it repeats, its
 * access, for a class how its instructors are paid, and its links ({@see ShowChangeEvent}); it is enabled
 * for a person who may call `changeEvent`, set a class's pay ({@see InstructorPayGroup}) or, as the event's
 * answer says, set its links, and its form draws disabled what the person may not change. An event with no meeting yet offers Give it a time, which opens the same Edit.
 * The forms beside it, and why each is a form of its own:
 * - The instructors' Add and Remove: rows, each saved at once, and an add gives a person the class's roster.
 * - Publish: an act, which puts the event on the calendar.
 * - Cancel: an act, which tells the people registered and refunds them.
 * - Duplicate: it makes another event.
 */
final readonly class ShowEvent
{
    /** The name of the publish box's form, as its refusal names it. */
    public const string PUBLISH_FORM = 'publish';

    /** The name of the cancel box's form, as its refusal names it. */
    public const string CANCEL_FORM = 'cancel';

    /**
     * The parts a change of the event itself redraws (public/assets/parts.js): its head, with its actions
     * and the boxes of Publish and Cancel, and everything under it. Publish, Cancel, and Edit and Give it a
     * time, which open the one Edit, name them.
     */
    public const string WHOLE = 'eventHead eventBody';

    /** The parts a registration's Cancel and Send a new pass, and a person registered from Add a person, redraw:who is registered, the summary with its seats, who is waiting, and the seats held. */
    public const string REGISTRATIONS = 'registrantsList eventSummaryCard eventWaitlist eventHolds';

    /** The parts Release of seats held redraws: the seats held, and the summary with its seats. */
    public const string HOLDS = 'eventHolds eventSummaryCard';

    /** The part that says what a registration lets its holder into. */
    public const string ACCESS = 'eventAccess';

    /** The part a listing's Mark as posted, Mark as changed and Mark as canceled redraw: where the event is posted. */
    public const string LISTINGS = 'eventListings';

    /**
     * The parts the instructors' Add and Remove redraw: who teaches it, and how they are paid, which shares
     * their pay among them, with every other part whose form carries the event's version tag, which the
     * change moves.
     */
    public const string INSTRUCTORS = 'eventInstructors instructorPay eventHead eventSummaryCard';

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
     * @param  EventAccessLog  $accessLog  Who came in on its passes.
     * @param  AdminFeedback  $feedback  The row a new pass was just sent for, and a picture or a tax class just refused.
     * @param  CheckInTabletsCard  $tablets  The card of the check-in tablets.
     * @param  InstructorPayGroup  $payGroup  Whether Edit holds a class's pay the person may set.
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
        private EventAccessLog $accessLog,
        private AdminFeedback $feedback,
        private CheckInTabletsCard $tablets,
        private InstructorPayGroup $payGroup,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's address in `from`.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): Response|RedirectResponse
    {
        $unopened = $this->answers->unlessRoleGives('readEventNeighbors', 'Event');
        if ($unopened !== null) {
            return $unopened;
        }
        $event = $this->api->readEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->answers->refusedPage($event, 'readEvent', 'Event');
        }

        $steps = $this->stepping->steps($request, EventList::ROUTE, $eventId, 'admin.events.show', 'eventId') ?? Steps::backAlone($this->urls->route(EventList::ROUTE), 'the list');
        $relationships = Relationships::toEvent($event, $this->person->id());
        $registrants = $this->registrants->of($eventId, FormInput::query($request, EventRegistrants::CURSOR), $relationships);
        $accessLog = $event->registration === EventRegistration::Here ? $this->accessLog->of($eventId, $request) : null;
        if ($accessLog instanceof RedirectResponse) {
            return $accessLog;
        }

        return new Response($this->views->make('admin.events.show', [
            'event' => $event,
            'steps' => $steps,
            'actions' => new EventActions($event),
            'relationships' => $relationships,
            'viewerId' => $this->person->id(),
            'editEnabled' => $this->person->mayCall('changeEvent') || InstructorPayGroup::mayChange($this->payGroup->ofEvent($event))
                || $event->yours?->maySetLinks === true,
            'publishKey' => $this->keys->forForm($request, self::PUBLISH_FORM),
            'cancelKey' => $this->keys->forForm($request, self::CANCEL_FORM),
            'registrants' => $registrants,
            'attendance' => $this->attendance->of($event),
            'registrantKeys' => $this->registrantKeys($request, $registrants['list'] === null ? [] : $registrants['list']->items),
            'passKeys' => $this->passKeys($request, $registrants['list'] === null ? [] : $registrants['list']->items),
            'passSent' => ReissueRegistrantPass::sentTo($this->feedback),
            'holds' => $this->holds->of($eventId),
            'instructors' => $this->instructors->of($event),
            'waitlist' => $this->waitlist->of($event),
            'pay' => $this->pay->ofEvent($event),
            'accessLog' => $accessLog,
            'pictureNotSaved' => EventPictureInput::notSaved($this->feedback),
            'taxClassesNotSaved' => EventTaxClasses::notSaved($this->feedback),
            'tablets' => $this->tablets->of($eventId, 'admin.events'),
        ])->render());
    }

    /**
     * The idempotency key of each row's Cancel, by the registration's id: each row its own, kept for that
     * row alone after an unsure refusal of it.
     *
     * @param  Request  $request  The page's request, which holds a refusal kept for one row.
     * @param  list<Registrant>  $registrations  The rows of the page.
     * @return array<string, string>
     */
    private function registrantKeys(Request $request, array $registrations): array
    {
        $keys = [];
        foreach ($registrations as $registration) {
            $keys[$registration->id] = $this->keys->forForm($request, CancelRegistrant::form($registration->id));
        }

        return $keys;
    }

    /**
     * The idempotency key of each row's Send a new pass, by the registration's id, for each row the server
     * says has a working class pass and is not canceled: each row its own, kept for that row alone after an
     * unsure refusal of it.
     *
     * @param  Request  $request  The page's request, which holds a refusal kept for one row.
     * @param  list<Registrant>  $registrations  The rows of the page.
     * @return array<string, string>
     */
    private function passKeys(Request $request, array $registrations): array
    {
        $keys = [];
        foreach ($registrations as $registration) {
            if ($registration->passIssuedAt !== null && $registration->state !== RegistrationState::Canceled) {
                $keys[$registration->id] = $this->keys->forForm($request, ReissueRegistrantPass::form($registration->id));
            }
        }

        return $keys;
    }
}
