<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\Registrant;
use App\ApiClient\RegistrationState;
use App\ApiClient\SessionInclude;
use App\ApiClient\SessionRegistration;
use App\ApiClient\SessionState;
use App\Http\Controllers\Admin\InstructorPay\InstructorPayCard;
use App\Http\Controllers\Admin\Programs\ChangeProgram;
use App\Http\Controllers\Admin\Programs\ProgramPictureInput;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Sessions\CheckInTabletsCard;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Relationships;
use App\Support\Admin\Sessions\SessionActions;
use App\Support\Admin\SeveralCallSave;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/sessions/{sessionId}`: one session's page, which is its form (docs/design.md W-39, W-54, EVT-1,
 * EVT-8, EVT-15, D317), for a session of a class or of a session, a draft or a private one among them, under
 * its head (`<x-record-head>`): the way back and stepping through the list of sessions it was opened from
 * (readSessionNeighbors, {@see Stepping}), or Back alone to the list; its title, its program's name with its
 * day beside it; its status, "Private" where it is and its type; Save, one for each choice of Which sessions
 * on a session of a run, with Discard; and More, which holds Publish, Duplicate and Cancel the session, each
 * offered only for a state that takes it ({@see SessionActions}) and drawn disabled for a person who may not
 * make its call.
 *
 * Its fields stand open in the sections Details, Date and place, Registration and cancellation, Access,
 * Instructor pay for a session of a class and Links and posting, read in one round by
 * {@see SessionFormReader} once the session is given, and each group is open only as
 * {@see SessionFieldsOpen} says, which the Save asks too ({@see ChangeSession}). Details names its program
 * as words with Edit the program, whether it is private and its note; beside them the program's facts read
 * only, with the line that they are set on the program. Its people follow the form: who teaches it
 * ({@see SessionInstructorCard}), who is registered ({@see SessionRegistrants}) with the way to take its
 * attendance ({@see SessionAttendance}), who came in on its passes ({@see SessionAccessLog}; where that log
 * first asks the admin to confirm it is them, the page answers the way to that dialog), who is waiting
 * ({@see SessionWaitlist}), the seats held ({@see SessionHolds}) and the check-in tablets
 * ({@see CheckInTabletsCard}). Over the form stand the notices of a canceling, a move, a request that waits
 * and a session that is over, and where the session was just made with a new program whose picture was
 * refused ({@see ProgramPictureInput::notSaved()}). A canceled session is the same page with every field
 * closed.
 *
 * Drawn after a refusal of Save, the form holds what was typed and the tag it was sent with, the head marked
 * as holding changes; after a later call refused, what was saved ({@see SeveralCallSave}); after a new
 * session's repeat was refused ({@see CreateSession}), the times as created and the rule as sent.
 */
final readonly class ShowSession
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

    /** The part after the form that holds its people, and a canceled session's picture. */
    public const string PEOPLE = 'eventPeople';

    /** The part of New session that holds the program's facts, drawn again in place for the program picked. */
    public const string PROGRAM_FACTS = 'eventProgramFacts';

    /** The part of New session that holds its Instructors, drawn again in place for the program picked. */
    public const string INSTRUCTOR_PICKS = 'eventInstructorsPart';

    /** The cards of the page's At a glance column, each a part of it (admin.events.glance). */
    public const string GLANCE = 'eventGlance eventGlanceSummary eventGlanceAccess';

    /**
     * The parts Save, Book anyway, Discard and Cancel the session redraw (public/assets/parts.js): the head,
     * the notices, the form, everything after it and the At a glance column.
     */
    public const string SAVED = 'eventHead eventNotices eventDetails eventPeople '.self::GLANCE;

    /** The parts Publish redraws: the head, the notices, the form, whose fields a published session draws otherwise, and the At a glance column. */
    public const string PUBLISHED = 'eventHead eventNotices eventDetails '.self::GLANCE;

    /** The parts a registration's Cancel and Edit option, and a person registered from Add a person, redraw: who is registered, the seats, who is waiting, the seats held, and the At a glance column's Summary, which counts them. */
    public const string REGISTRATIONS = 'registrantsList eventSeats eventWaitlist eventHolds eventGlanceSummary';

    /** The parts Release of seats held redraws: the seats held, the seats, and the At a glance column's Summary, which counts the seats taken. */
    public const string HOLDS = 'eventHolds eventSeats eventGlanceSummary';

    /** The part that says where the session is posted. */
    public const string LISTINGS = 'eventListings';

    /** The parts a listing's Mark as posted, Mark as changed and Mark as canceled redraw: where it is posted, the head with the session's new tag, and the At a glance column's Summary, which counts where it is posted. */
    public const string LISTING_MARKS = 'eventListings eventHead eventGlanceSummary';

    /** The parts the instructors' Add and Remove redraw where the form draws no Instructor pay: who teaches it, the head with the session's new tag, and the At a glance column's Summary, which counts them. */
    public const string INSTRUCTORS = 'eventInstructors eventHead eventGlanceSummary';

    /**
     * The parts they redraw where the form draws Instructor pay, whose shares are fields the change adds or
     * removes: the form with them, so the page asks first where it holds a change.
     */
    public const string INSTRUCTORS_AND_PAY = 'eventInstructors eventHead eventDetails eventGlanceSummary';

    /** The parts Remove the picture of a canceled session redraws. */
    public const string PICTURE = 'eventHead eventPeople';

    /** What Save says where the session is canceled. */
    public const string CANCELED = "A canceled session can't be changed.";

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  SessionFormReader  $reader  The reads of the session's fields.
     * @param  SessionFieldsOpen  $open  Which groups of the form are open to the person.
     * @param  AdminResponses  $responses  The page when the API refuses.
     * @param  CurrentPerson  $person  Who the person is.
     * @param  IdempotencyKeys  $keys  The boxes' and the form's idempotency keys.
     * @param  Factory  $views  Blade.
     * @param  SessionRegistrants  $registrants  Who is registered.
     * @param  SessionHolds  $holds  The seats being held.
     * @param  SessionInstructorCard  $instructors  Who teaches it.
     * @param  SessionAttendance  $attendance  The way to take its attendance, and when it was submitted.
     * @param  SessionWaitlist  $waitlist  Who is waiting.
     * @param  InstructorPayCard  $pay  How its instructors are paid, as words, where its group is not drawn.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list's address, for Back alone.
     * @param  SessionAccessLog  $accessLog  Who came in on its passes.
     * @param  AdminFeedback  $feedback  The row a new pass was just sent for, a picture or a tax class just refused, and what a Save saved.
     * @param  CheckInTabletsCard  $tablets  The card of the check-in tablets.
     */
    public function __construct(
        private ApiPool $pool,
        private SessionFormReader $reader,
        private SessionFieldsOpen $open,
        private AdminResponses $responses,
        private CurrentPerson $person,
        private IdempotencyKeys $keys,
        private Factory $views,
        private SessionRegistrants $registrants,
        private SessionHolds $holds,
        private SessionInstructorCard $instructors,
        private SessionAttendance $attendance,
        private SessionWaitlist $waitlist,
        private InstructorPayCard $pay,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private SessionAccessLog $accessLog,
        private AdminFeedback $feedback,
        private CheckInTabletsCard $tablets,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's address in `from` and what the last sending of the form left.
     * @param  string  $sessionId  The session's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId): Response|RedirectResponse
    {
        $unopened = $this->responses->unlessRoleGrants('readSessionNeighbors', 'Session');
        if ($unopened !== null) {
            return $unopened;
        }
        $this->person->token();
        $session = $this->pool->readSession($sessionId, SessionInclude::Registrations->value)->answer();
        if ($session instanceof Refusal) {
            return $this->responses->refusedPage($session, 'readSession', 'Session');
        }

        // Once the session is given: the neighbors and every read of the fields that needs only the session, in one round; then what needs its program.
        $asked = $this->stepping->ask($request, ManagedSessionList::ROUTE, ManagedSessionList::OPERATION, $sessionId, 'admin.sessions.show', 'sessionId');
        $this->reader->open($request, $session);
        $this->reader->ask();
        // The cards' reads need only the session too, so they go in the same round.
        $relationships = Relationships::toSession($session, $this->person->id());
        $askedRegistrants = $this->registrants->ask($sessionId, FormInput::query($request, SessionRegistrants::CURSOR), $relationships);
        $askedAccessLog = $session->registration === SessionRegistration::Here ? $this->accessLog->ask($sessionId, $request) : null;
        $askedHolds = $this->holds->ask($sessionId);
        $askedTablets = $this->tablets->ask($sessionId);
        $this->pool->send();
        $this->reader->askAfterProgram();
        $this->pool->send();
        $drawn = $this->reader->drawn();
        $open = $this->open->of($session, $drawn['pay']);

        $registrants = $this->registrants->of($session, FormInput::query($request, SessionRegistrants::CURSOR), $relationships, $askedRegistrants);
        $accessLog = $session->registration === SessionRegistration::Here ? $this->accessLog->of($sessionId, $request, $askedAccessLog) : null;
        if ($accessLog instanceof RedirectResponse) {
            return $accessLog;
        }
        $actions = new SessionActions($session);
        $timesSaved = $this->feedback->kept(ChangeSession::TIMES_SAVED);
        $canceled = $session->state === SessionState::Canceled;

        return new Response($this->views->make('admin.sessions.show', [
            ...$drawn,
            'session' => $session,
            'steps' => $this->stepping->drawn($asked) ?? Steps::backAlone($this->urls->route(ManagedSessionList::ROUTE), 'the list'),
            'fromList' => ChangeProgram::listOf($request),
            'requestFrom' => self::asListAddress($this->urls->route('admin.sessions.show', ['sessionId' => $sessionId, ...ChangeProgram::listOf($request)], false)),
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
            'etag' => RecordTags::forForm($request, ChangeSession::FORM, $session->etag),
            'idempotencyKey' => $this->keys->forForm($request, ChangeSession::FORM),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'timesOpen' => $actions->times,
            'timesSaved' => $timesSaved !== null,
            'notices' => is_string($timesSaved['words'] ?? null) ? [$timesSaved['words']] : [],
            'links' => $session->links === null ? null : SessionLinksInput::drawn($request, $session),
            'registrants' => $registrants,
            'attendance' => $this->attendance->of($session),
            'registrantKeys' => $this->registrantKeys($request, $registrants['list'] === null ? [] : $registrants['list']->items),
            'passKeys' => $this->passKeys($request, $registrants['list'] === null ? [] : $registrants['list']->items),
            'passSent' => ReissueRegistrantPass::sentTo($this->feedback),
            'holds' => $this->holds->of($sessionId, $askedHolds),
            'instructors' => $this->instructors->of($session),
            'waitlist' => $this->waitlist->of($session),
            'payCard' => $drawn['pay'] === null ? $this->pay->ofEvent($session) : null,
            'accessLog' => $accessLog,
            'pictureNotSaved' => ProgramPictureInput::notSaved($this->feedback),
            'tablets' => $this->tablets->of($sessionId, 'admin.sessions', $askedTablets),
        ])->render());
    }

    /**
     * The page's own address as the list's address a link to one of its class's requests carries
     * ({@see SessionChangeRequestList}), whole, its own stepping in it, so the request's page steps through the
     * class's requests and its Back leads to this page as it was; none where it is too long to carry.
     *
     * @param  string  $here  The page's own address, a path of this site with its query.
     * @return array<string, string>
     */
    private static function asListAddress(string $here): array
    {
        return strlen($here) <= ListUrl::LENGTH ? [ListUrl::FIELD => $here] : [];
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
     * says has a working session pass and is not canceled: each row its own, kept for that row alone after an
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
