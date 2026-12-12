<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\EventInclude;
use App\ApiClient\EventRegistration;
use App\ApiClient\EventState;
use App\ApiClient\Refusal;
use App\ApiClient\Registrant;
use App\ApiClient\RegistrationState;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Http\Controllers\Admin\InstructorPay\InstructorPayCard;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Events\CheckInTabletsCard;
use App\Support\Admin\Events\EventActions;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Relationships;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/events/{eventId}`: one event's page, which is its form (docs/design.md W-39, W-54, EVT-8,
 * EVT-15, D317), for a class and a general event, a draft or a private one among them, under its head
 * (`<x-record-head>`): the way back and stepping through the list of events it was opened from
 * (readEventNeighbors, {@see Stepping}), or Back alone to the list; its status, "Private" where it is and
 * its type; Save, one for each choice of Which events on an event of a run, with Discard; and More, which
 * holds Publish, Duplicate and Cancel the event, each offered only for a state that takes it
 * ({@see EventActions}) and drawn disabled for a person who may not make its call.
 *
 * Its fields stand open in the sections Details, Date and place, Who can attend, Registration and prices,
 * Access, Instructor pay for a class and Links and posting, read in rounds by {@see EventFormReader} once
 * the event is given, and each group is open only as {@see EventFieldsOpen} says, which the Save asks too
 * ({@see ChangeEvent}). Its people follow the form: who teaches it ({@see EventInstructorCard}), who is
 * registered ({@see EventRegistrants}) with the way to take its attendance ({@see EventAttendance}), who
 * came in on its passes ({@see EventAccessLog}; where that log first asks the admin to confirm it is them,
 * the page answers the way to that dialog), who is waiting ({@see EventWaitlist}), the seats held
 * ({@see EventHolds}) and the check-in tablets ({@see CheckInTabletsCard}). Over the form stand the
 * notices of a canceling, a move, a request that waits and an event that is over, and where the event was
 * just created and its picture or a tax class refused ({@see EventPictureInput::notSaved()},
 * {@see EventTaxClasses::notSaved()}). A canceled event is the same page with every field closed, and its
 * picture, which can then only be removed ({@see RemoveEventPicture}), stands after the form.
 *
 * Drawn after a refusal of Save, the form holds what was typed and the tag it was sent with, the head marked
 * as holding changes; after a later call refused, what was saved ({@see SeveralCallSave}); after a new
 * event's repeat was refused ({@see CreateEvent}), the times as created and the rule as sent.
 */
final readonly class ShowEvent
{
    /** The name of the publish box's form, as its refusal names it. */
    public const string PUBLISH_FORM = 'publish';

    /** The name of the cancel box's form, as its refusal names it. */
    public const string CANCEL_FORM = 'cancel';

    /** The id of the page's form, which the head's Saves send. */
    public const string FORM_ID = 'eventForm';

    /** The part that holds the form. */
    public const string FORM_PART = 'eventDetails';

    /** The part over the form that holds its notices and no field. */
    public const string NOTICES = 'eventNotices';

    /** The part after the form that holds its people, and a canceled event's picture. */
    public const string PEOPLE = 'eventPeople';

    /** The cards of the page's At a glance column, each a part of it (admin.events.glance). */
    public const string GLANCE = 'eventGlance eventGlanceSummary eventGlanceAccess';

    /**
     * The parts Save, Book anyway, Discard and Cancel the event redraw (public/assets/parts.js): the head,
     * the notices, the form, everything after it and the At a glance column.
     */
    public const string SAVED = 'eventHead eventNotices eventDetails eventPeople '.self::GLANCE;

    /** The parts Publish redraws: the head, the notices, the form, whose fields a published event draws otherwise, and the At a glance column. */
    public const string PUBLISHED = 'eventHead eventNotices eventDetails '.self::GLANCE;

    /** The parts a registration's Cancel and Edit option, and a person registered from Add a person, redraw: who is registered, the seats, who is waiting, the seats held, and the At a glance column's Summary, which counts them. */
    public const string REGISTRATIONS = 'registrantsList eventSeats eventWaitlist eventHolds eventGlanceSummary';

    /** The parts Release of seats held redraws: the seats held, the seats, and the At a glance column's Summary, which counts the seats taken. */
    public const string HOLDS = 'eventHolds eventSeats eventGlanceSummary';

    /** The part that says where the event is posted. */
    public const string LISTINGS = 'eventListings';

    /** The parts a listing's Mark as posted, Mark as changed and Mark as canceled redraw: where it is posted, the head with the event's new tag, and the At a glance column's Summary, which counts where it is posted. */
    public const string LISTING_MARKS = 'eventListings eventHead eventGlanceSummary';

    /** The parts the instructors' Add and Remove redraw where the form draws no Instructor pay: who teaches it, the head with the event's new tag, and the At a glance column's Summary, which counts them. */
    public const string INSTRUCTORS = 'eventInstructors eventHead eventGlanceSummary';

    /**
     * The parts they redraw where the form draws Instructor pay, whose shares are fields the change adds or
     * removes: the form with them, so the page asks first where it holds a change.
     */
    public const string INSTRUCTORS_AND_PAY = 'eventInstructors eventHead eventDetails eventGlanceSummary';

    /** The parts Remove the picture of a canceled event redraws. */
    public const string PICTURE = 'eventHead eventPeople';

    /** What Save says where the event is canceled. */
    public const string CANCELED = "A canceled event can't be changed.";

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  EventFormReader  $reader  The reads of the event's fields.
     * @param  EventFieldsOpen  $open  Which groups of the form are open to the person.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  CurrentPerson  $person  Who the person is.
     * @param  IdempotencyKeys  $keys  The boxes' and the form's idempotency keys.
     * @param  Factory  $views  Blade.
     * @param  EventRegistrants  $registrants  Who is registered.
     * @param  EventHolds  $holds  The seats being held.
     * @param  EventInstructorCard  $instructors  Who teaches it.
     * @param  EventAttendance  $attendance  The way to take its attendance, and when it was submitted.
     * @param  EventWaitlist  $waitlist  Who is waiting.
     * @param  InstructorPayCard  $pay  How its instructors are paid, as words, where its group is not drawn.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list's address, for Back alone.
     * @param  EventAccessLog  $accessLog  Who came in on its passes.
     * @param  AdminFeedback  $feedback  The row a new pass was just sent for, a picture or a tax class just refused, and what a Save saved.
     * @param  CheckInTabletsCard  $tablets  The card of the check-in tablets.
     */
    public function __construct(
        private ApiPool $pool,
        private EventFormReader $reader,
        private EventFieldsOpen $open,
        private AdminResponses $responses,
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
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's address in `from` and what the last sending of the form left.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): Response|RedirectResponse
    {
        $unopened = $this->responses->unlessRoleGrants('readEventNeighbors', 'Event');
        if ($unopened !== null) {
            return $unopened;
        }
        $this->person->token();
        $event = $this->pool->readEvent($eventId, EventInclude::Registrations->value)->answer();
        if ($event instanceof Refusal) {
            return $this->responses->refusedPage($event, 'readEvent', 'Event');
        }

        // Once the event is given: the neighbors and every read of the fields that needs only the event, in one round; then what needs its course.
        $asked = $this->stepping->ask($request, EventList::ROUTE, EventList::OPERATION, $eventId, 'admin.events.show', 'eventId');
        $this->reader->open($request, $event);
        $this->reader->ask();
        // The cards' reads need only the event too, so they go in the same round.
        $relationships = Relationships::toEvent($event, $this->person->id());
        $askedRegistrants = $this->registrants->ask($eventId, FormInput::query($request, EventRegistrants::CURSOR), $relationships);
        $askedAccessLog = $event->registration === EventRegistration::Here ? $this->accessLog->ask($eventId, $request) : null;
        $askedHolds = $this->holds->ask($eventId);
        $askedTablets = $this->tablets->ask($eventId);
        $this->pool->send();
        $this->reader->askAfterCourse();
        $this->pool->send();
        $drawn = $this->reader->drawn();
        $open = $this->open->of($event, $drawn['pay']);

        $registrants = $this->registrants->of($event, FormInput::query($request, EventRegistrants::CURSOR), $relationships, $askedRegistrants);
        $accessLog = $event->registration === EventRegistration::Here ? $this->accessLog->of($eventId, $request, $askedAccessLog) : null;
        if ($accessLog instanceof RedirectResponse) {
            return $accessLog;
        }
        $actions = new EventActions($event);
        $timesSaved = $this->feedback->kept(ChangeEvent::TIMES_SAVED);
        $canceled = $event->state === EventState::Canceled;

        return new Response($this->views->make('admin.events.show', [
            ...$drawn,
            'event' => $event,
            'steps' => $this->stepping->drawn($asked) ?? Steps::backAlone($this->urls->route(EventList::ROUTE), 'the list'),
            'fromList' => ChangeCourse::listOf($request),
            'requestFrom' => self::asListAddress($this->urls->route('admin.events.show', ['eventId' => $eventId, ...ChangeCourse::listOf($request)], false)),
            'actions' => $actions,
            'relationships' => $relationships,
            'viewerId' => $this->person->id(),
            'open' => $open,
            'saveWhyOff' => match (true) {
                $canceled => self::CANCELED,
                in_array(true, $open, true) => null,
                default => NoPermission::WORDS,
            },
            'instructorsRedrawForm' => $drawn['pay'] !== null,
            'publishKey' => $this->keys->forForm($request, self::PUBLISH_FORM),
            'cancelKey' => $this->keys->forForm($request, self::CANCEL_FORM),
            'etag' => RecordTags::forForm($request, ChangeEvent::FORM, $event->etag),
            'idempotencyKey' => $this->keys->forForm($request, ChangeEvent::FORM),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'timesOpen' => $actions->meetings,
            'timesSaved' => $timesSaved !== null,
            'notices' => is_string($timesSaved['words'] ?? null) ? [$timesSaved['words']] : [],
            'links' => $event->links === null ? null : EventLinksInput::drawn($request, $event),
            'itemsListed' => ListedItemsChoice::listed($event->itemIds),
            'registrants' => $registrants,
            'attendance' => $this->attendance->of($event),
            'registrantKeys' => $this->registrantKeys($request, $registrants['list'] === null ? [] : $registrants['list']->items),
            'passKeys' => $this->passKeys($request, $registrants['list'] === null ? [] : $registrants['list']->items),
            'passSent' => ReissueRegistrantPass::sentTo($this->feedback),
            'holds' => $this->holds->of($eventId, $askedHolds),
            'instructors' => $this->instructors->of($event),
            'waitlist' => $this->waitlist->of($event),
            'payCard' => $drawn['pay'] === null ? $this->pay->ofEvent($event) : null,
            'accessLog' => $accessLog,
            'pictureNotSaved' => EventPictureInput::notSaved($this->feedback),
            'taxClassesNotSaved' => EventTaxClasses::notSaved($this->feedback),
            'tablets' => $this->tablets->of($eventId, 'admin.events', $askedTablets),
        ])->render());
    }

    /**
     * The page's own address as the list's address a link to one of its class's requests carries
     * ({@see EventChangeRequestList}), whole, its own stepping in it, so the request's page steps through the
     * class's requests and its Back leads to this page as it was; none where it is too long to carry.
     *
     * @param  string  $here  The page's own address, a path of this site with its query.
     * @return array<string, string>
     */
    private static function asListAddress(string $here): array
    {
        return strlen($here) <= ListAddress::LENGTH ? [ListAddress::FIELD => $here] : [];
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
