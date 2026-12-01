<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiPool;
use App\ApiClient\EventWalkInCode;
use App\ApiClient\EventWalkInCodeStatus;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Calendar\CalendarFeed;
use App\Services\Checkout\ChallengePages;
use App\Services\Portal\PortalPerson;
use App\Services\SignIn\SignedInSession;
use App\Support\Admin\FormFaults;
use App\Support\Api\ShownRefusal;
use App\Support\Calendar\CalendarShown;
use App\Support\Events\PricingLevelChoices;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /events/{eventId}`: one event's own page (docs/design.md EVT-2, EVT-12, EVT-28), from readEvent,
 * drawn as one <x-event-panel> that public/assets/modal.js shows over the calendar when a line of it is
 * pressed, and that stands as a page of its own when opened by its address, with script off too. A
 * visitor sees it in the public layout, a person signed in in the member's.
 *
 * Across the top: the first mark, the title, the description as plain text, the facts, what it asks in
 * the server's words, and a move or a canceling. Under it, for a visitor where people register here, the
 * two sides: the nonmember's, with its price, its short form and the steps after it, as the seats this
 * browser holds stand ({@see NonmemberSides}), and the member's price with the frontend's own sign-in
 * form, which comes back to this page (SEC-16, SEC-19); under both, the closing line. For a person signed in, one side with the price the server says
 * they pay, and what registering takes, or that they are registered with the way to cancel, as the server
 * answers it ({@see MemberSides}); the refusal of the last press, or what it did, is drawn on that side.
 *
 * Opened by its address, the page draws the calendar under the panel, the span and filters `/events`
 * would show for the same address, so a shared link opens the event over the calendar it belongs to
 * (App\Services\Calendar\CalendarFeed); fetched for the modal, over a calendar already drawn, it reads
 * no calendar.
 *
 * An id that names nothing is the not-found page. A draft or a private event, which the server refuses a
 * caller without the permission to view every event, is the refused page in the server's words: in the
 * public layout for a visitor, with its sign-in that comes back here, in the member's for a person
 * signed in. An event for
 * members, which the server answers a caller outside its audience in its short form, draws its title, when
 * it is and the server's one sentence that says who it is for, and nothing else of the event
 * ({@see EventPanel::forMembers()}); then, for a visitor, two sides (POR-18, D299): the organization's
 * reasons to join as readOrganization gives them, where it has written them, the plans joined online, as
 * listPlans gives them, with the way to the join page ({@see JoinSide}), and the member's
 * sign-in, which comes back to this page; for a person signed in, the plans alone. Any other refusal is
 * drawn in the server's words.
 *
 * Where this browser keeps an event walk-in code for the event ({@see WalkInCodes}), the code is read
 * again with its secret (docs/design.md EVT-40). Where the read gives the event, which it does while the
 * code is open, or paying or used by this person, the page is drawn from that read alone: the event whole,
 * an event for members among them, and the price of its seat as the read gives it, on both sides
 * ({@see EventPanel::forWalkIn()}); the member's side takes what the code is to them from the same read. A
 * visitor, whom the read never gives a code paying or used, keeps theirs while this browser holds the
 * purchase they made with it, and the page is drawn from readEvent as before. While the code is open or a
 * payment with it goes through, one line above the panel says until when the person may register and pay.
 * Once the person holds a registration of the event, the line says they are on the roster, and the code is
 * forgotten once that page is drawn. A code the server says is not there, or that is neither open nor
 * this person's, is forgotten and the page drawn as it is for anybody. Where the read fails for any other
 * reason the code stays kept, and the page says it could not be loaded.
 *
 * Where a refusal forgot the code and the event is drawn in its short form, the refusal's words are drawn
 * at the top of that page.
 *
 * Opened by its address, the page is the panel, and a press on it is a step of registering or paying
 * and loads it again, but for the presses of the waiting list, which act in place (public/assets/parts.js):
 * the member's Join and Leave redraw the member's side and the facts ({@see self::WAITLIST}), a visitor's
 * Join the nonmember's side ({@see self::NONMEMBER_WAITLIST}), and signing an agreement from the member's
 * side, in the modal over the page, redraws that side ({@see self::YOURS}). The calendar under the panel
 * names the panel's side and facts beside its own parts ({@see self::CALENDAR_YOURS},
 * {@see self::CALENDAR_NONMEMBER}), so closing a modal opened from it after a press redraws the panel
 * too; where the panel draws no such side, the close loads the page whole. Over the calendar the panel is
 * the modal's, which draws its own answers.
 */
final readonly class ShowEvent
{
    /** The line above the panel while an event walk-in code is open, before the time it runs out. */
    public const string WALK_IN_LINE = 'The instructor is letting you in. Register and pay by';

    /** The line above the panel once the person let in holds a registration of the event. */
    public const string ON_ROSTER = 'You are on the roster. Tell the instructor.';

    /** What the page says where the event walk-in code kept for the event could not be read. */
    public const string NOT_LOADED = 'This page could not be loaded. Try again.';

    /** The panel's facts, the line of how its waiting list gives a seat out among them: a part of the page (public/assets/parts.js). */
    public const string ABOUT = 'eventAbout';

    /**
     * What the member's presses on the waiting list redraw on the event's own page: the member's side,
     * which draws their place, and the facts, whose line of how a seat is given out is the place's.
     */
    public const string WAITLIST = 'eventYours '.self::ABOUT;

    /** What a visitor's press that joins the waiting list redraws on the event's own page: the nonmember's side. */
    public const string NONMEMBER_WAITLIST = NonmemberSide::PART;

    /** The panel's mark "You are registered", for a person signed in: a part, empty where they are not. */
    public const string MARK = 'eventPanelMark';

    /**
     * What a line of the calendar under the panel names on the event's own page for a person signed in:
     * the calendar's parts, and the panel's member's side, facts and mark "You are registered", which a press in the modal it opens
     * may change, since the modal may hold this same event.
     */
    public const string CALENDAR_YOURS = CalendarShown::PARTS.' '.self::WAITLIST.' '.self::MARK;

    /** The same for a visitor: the calendar's parts, and the panel's nonmember's side and facts. */
    public const string CALENDAR_NONMEMBER = CalendarShown::PARTS.' '.self::NONMEMBER_WAITLIST.' '.self::ABOUT;

    /** The member's side, which signing an agreement from it redraws on the event's own page. */
    public const string YOURS = 'eventYours';

    /** The panel's documents, whose marks say what is still the person's to sign: a part, always drawn, empty where there are none. */
    public const string DOCUMENTS = 'eventDocumentsPart';

    /** What signing an agreement from the panel redraws on the event's own page: the member's side and the documents. */
    public const string SIGNED = self::YOURS.' '.self::DOCUMENTS;

    /** How the time an event walk-in code runs out is written. */
    private const string WALK_IN_TIME = 'g:i A';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  PortalPerson  $person  The signed-in person's own record, for their name.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what a person sees.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     * @param  CalendarFeed  $calendar  The calendar drawn under the panel.
     * @param  MemberSides  $sides  The member's side, for a person signed in.
     * @param  NonmemberSides  $nonmembers  The nonmember's side, for a visitor.
     * @param  Session  $flashed  What the last press left.
     * @param  WalkInCodes  $walkIns  The event walk-in code this browser keeps for the event.
     * @param  HeldPurchases  $held  The seats this browser holds, a visitor's made with the code among them.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private SignedInSession $session,
        private OrganizationTime $organization,
        private PortalPerson $person,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private CalendarFeed $calendar,
        private MemberSides $sides,
        private NonmemberSides $nonmembers,
        private Session $flashed,
        private WalkInCodes $walkIns,
        private HeldPurchases $held,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request: its query asks the calendar under the panel for a view,
     *                            a month and a filter, and the modal's header says no calendar is drawn.
     * @param  string  $eventId  The event's id, from the path.
     *
     * @throws NotFoundHttpException When the API answers that there is no such event.
     */
    public function __invoke(Request $request, string $eventId): Response
    {
        $signedIn = $this->session->isSignedIn();
        $page = [
            'signedIn' => $signedIn,
            'organizationName' => $signedIn ? null : $this->organization->name(),
            'here' => $this->urls->route('events.event', ['eventId' => $eventId], false),
            'home' => $signedIn ? $this->urls->route('portal.home') : $this->urls->to('/').'/',
        ];
        $code = $this->walkInCode($request, $eventId, $signedIn);
        if ($code instanceof ShownRefusal) {
            return new Response($this->views->make('public.events.refused', [...$page, 'refusal' => new ShownRefusal($code->code, self::NOT_LOADED)])->render(), AdminAnswers::statusOf($code));
        }
        $answer = $code->event ?? $this->pool->readEvent($eventId)->answer();
        if ($answer instanceof Refusal) {
            $shown = $this->refusals->forPerson($answer, 'readEvent');

            return match ($shown->knownCode()) {
                RefusalCode::NotFound => throw new NotFoundHttpException,
                default => new Response($this->views->make('public.events.refused', [...$page, 'refusal' => $shown])->render(), AdminAnswers::statusOf($shown)),
            };
        }
        $faults = FormFaults::fromSession($this->flashed);
        if (! $answer->whole && $code === null) {
            if ($signedIn) {
                // Who is calling, which the members' page draws, before the plans it offers.
                $this->person->token();
            }

            return new Response($this->views->make('public.events.members', [
                ...$page,
                'event' => $answer,
                'panel' => EventPanel::forMembers($answer, $this->organization->zone()),
                'forWhom' => $answer->forWhom ?? EventPanel::MEMBERS_ONLY,
                'join' => JoinSide::of($this->pool->listPlans()->answer(), $signedIn ? null : $this->organization->organization()?->reasonsToJoin),
                'refusal' => $faults->refusal,
            ])->render());
        }
        $record = $signedIn ? $this->person->record() : null;
        $panel = EventPanel::of($answer, $this->organization->zone());
        $amount = $code === null ? null : WalkInCodes::amount($code);
        if ($code !== null) {
            $panel = $panel->forWalkIn($answer, $amount, $code->event !== null && $amount === null);
        }
        $side = $signedIn && $panel->sides ? $this->sides->of($request, $answer, $panel, $faults, $code) : null;
        $nonmember = ! $signedIn && $panel->sides ? $this->nonmembers->of($request, $answer, $faults, $code !== null, $amount) : null;
        $onRoster = $code !== null && ($side?->state === MemberSide::REGISTERED || $nonmember?->state === NonmemberSide::DONE);
        if (! $signedIn && ! $request->headers->has(AnswerModal::HEADER) && $request->attributes->get(ChallengePages::ATTRIBUTE) === null && ChallengePages::asked($this->organization->organization())) {
            // The calendar under the panel opens other events' panels in the dialog, whose check this page draws.
            ChallengePages::allowFor($request, $this->pool->readCheckoutState()->answer());
        }
        $drawn = new Response($this->views->make('public.events.show', [
            ...$page,
            'event' => $answer,
            'panel' => $panel,
            'personName' => $record instanceof Person ? $record->displayName : null,
            'side' => $side,
            'nonmember' => $nonmember,
            'walkIn' => $code !== null,
            'walkInLine' => match (true) {
                $onRoster => self::ON_ROSTER,
                $code !== null => self::WALK_IN_LINE.' '.$code->expiresAt->setTimezone($this->organization->zone())->format(self::WALK_IN_TIME).'.',
                default => null,
            },
            'faults' => $faults,
            'calendar' => $request->headers->has(AnswerModal::HEADER) ? null : $this->calendar->shown($request->query(), $page['home']),
        ])->render());
        if ($onRoster) {
            $this->walkIns->forget($eventId);
        }

        return $drawn;
    }

    /**
     * The event walk-in code kept for the event, read again with its secret, where it is this person's:
     * the read gives the event, or, for a visitor, the code is paying or used and this browser holds the
     * purchase they made. Null where none is kept, or it is not theirs; it is then forgotten where the
     * server says it is not there or it is neither open nor theirs. The words of a read that failed for any
     * other reason, with the code kept.
     *
     * Where the event offers several pricing levels, the code is read at the level the person's choice
     * starts on (the last press's, else the first not sold out), so its price is that level's
     * (docs/design.md EVT-43, `readEventWalkInCode`'s `pricingLevelId`).
     *
     * @param  Request  $request  The page's request, for the level the last press chose.
     * @param  string  $eventId  The event.
     * @param  bool  $signedIn  Whether a person is signed in here.
     */
    private function walkInCode(Request $request, string $eventId, bool $signedIn): EventWalkInCode|ShownRefusal|null
    {
        $kept = $this->walkIns->find($eventId);
        if ($kept === null) {
            return null;
        }
        $code = $this->pool->readEventWalkInCode($kept->id, $kept->secret)->answer();
        if ($code instanceof Refusal) {
            $shown = $this->refusals->forPerson($code, 'readEventWalkInCode');
            if ($shown->knownCode() !== RefusalCode::NotFound) {
                return $shown;
            }
            $this->walkIns->forget($eventId);

            return null;
        }
        $level = $code->event !== null ? (PricingLevelChoices::chosenFor($code->event, $request->old(PricingLevelChoices::OF_FIELD), [PricingLevelChoices::SELF])[0] ?? null) : null;
        if ($level !== null) {
            $atLevel = $this->pool->readEventWalkInCode($kept->id, $kept->secret, $level)->answer();
            $code = $atLevel instanceof Refusal ? $code : $atLevel;
        }
        $visitors = ! $signedIn && in_array($code->status, [EventWalkInCodeStatus::Paying, EventWalkInCodeStatus::Used], true) && $this->held->find($eventId) !== null;
        if ($code->eventId === $eventId && ($code->event !== null || $visitors)) {
            return $code;
        }
        if ($code->eventId !== $eventId || $code->status !== EventWalkInCodeStatus::Open) {
            $this->walkIns->forget($eventId);
        }

        return null;
    }
}
