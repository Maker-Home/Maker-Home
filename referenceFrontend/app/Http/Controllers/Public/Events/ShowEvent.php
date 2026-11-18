<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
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
use App\Services\Portal\PortalPerson;
use App\Services\SignIn\SignedInSession;
use App\Support\Admin\FormFaults;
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
 * A draft, a private event and an id that names nothing are the not-found page, alike. An event for
 * members, which the server answers a caller outside its audience in its short form, draws its title, when
 * it is and the server's one sentence that says who it is for, and nothing else of the event
 * ({@see EventPanel::forMembers()}); then, for a visitor, two sides (POR-18, D299): the plans joined
 * online, as listPlans gives them, with the way to the join page ({@see JoinSide}), and the member's
 * sign-in, which comes back to this page; for a person signed in, the plans alone. Any other refusal is
 * drawn in the server's words.
 *
 * Where this browser keeps an event walk-in code for the event ({@see WalkInCodes}), the code is read
 * again with its secret (docs/design.md EVT-40). While it is open, or a payment with it is going through,
 * one line above the panel says until when the person may register and pay, and the panel draws both of
 * its sides whatever the event says of itself, an event for members answered in its short form among them
 * ({@see EventPanel::forWalkIn()}); the member's side takes what the code is to them from the code's read.
 * Once the person holds a registration of the event, the panel's own line stands with one more, that they
 * are on the roster, and the code is forgotten. A code that is no longer open or paying is forgotten, and
 * the page drawn as it is for anybody.
 */
final readonly class ShowEvent
{
    /** The line above the panel while an event walk-in code is open, before the time it runs out. */
    public const string WALK_IN_LINE = 'The instructor is letting you in. Register and pay by';

    /** The line above the panel once the person let in holds a registration of the event. */
    public const string ON_ROSTER = 'You are on the roster. Tell the instructor.';

    /** How the time an event walk-in code runs out is written. */
    private const string WALK_IN_TIME = 'g:i A';

    /**
     * @param  ApiClient  $api  The API.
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
     */
    public function __construct(
        private ApiClient $api,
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
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request: its query asks the calendar under the panel for a view,
     *                            a month and a filter, and the modal's header says no calendar is drawn.
     * @param  string  $eventId  The event's id, from the path.
     *
     * @throws NotFoundHttpException When the API answers that there is no such event to give this caller.
     */
    public function __invoke(Request $request, string $eventId): Response
    {
        $kept = $this->walkIns->find($eventId) !== null;
        $code = $kept ? $this->walkInCode($eventId) : null;
        $answer = $this->api->readEvent($eventId);
        $signedIn = $this->session->isSignedIn();
        $page = [
            'signedIn' => $signedIn,
            'organizationName' => $signedIn ? null : $this->organization->name(),
            'here' => $this->urls->route('events.event', ['eventId' => $eventId], false),
            'home' => $signedIn ? $this->urls->route('portal.home') : $this->urls->to('/').'/',
        ];
        if ($answer instanceof Refusal) {
            $shown = $this->refusals->forPerson($answer, 'readEvent');

            return match ($shown->knownCode()) {
                RefusalCode::NotFound => throw new NotFoundHttpException,
                default => new Response($this->views->make('public.events.refused', [...$page, 'refusal' => $shown])->render(), AdminAnswers::statusOf($shown)),
            };
        }
        if (! $answer->whole && $code === null) {
            return new Response($this->views->make('public.events.members', [
                ...$page,
                'event' => $answer,
                'panel' => EventPanel::forMembers($answer, $this->organization->zone()),
                'forWhom' => $answer->forWhom ?? EventPanel::MEMBERS_ONLY,
                'join' => JoinSide::of($this->api->listPlans()),
            ])->render());
        }
        $record = $signedIn ? $this->person->record() : null;
        $panel = EventPanel::of($answer, $this->organization->zone());
        if ($code !== null) {
            $panel = $panel->forWalkIn($answer);
        }
        $faults = FormFaults::fromSession($this->flashed);
        $side = $signedIn && $panel->sides ? $this->sides->of($request, $answer, $panel, $faults, $code?->yours) : null;
        $nonmember = ! $signedIn && $panel->sides ? $this->nonmembers->of($request, $answer, $faults, $code !== null) : null;
        $onRoster = $kept && ($side?->state === MemberSide::REGISTERED || $nonmember?->state === NonmemberSide::DONE);
        if ($onRoster) {
            $this->walkIns->forget($eventId);
        }

        return new Response($this->views->make('public.events.show', [
            ...$page,
            'event' => $answer,
            'panel' => $panel,
            'personName' => $record instanceof Person ? $record->name : null,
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
    }

    /**
     * The event walk-in code kept for the event, read again with its secret, where it is open or a payment
     * with it is going through; otherwise it is forgotten, and null.
     *
     * @param  string  $eventId  The event.
     */
    private function walkInCode(string $eventId): ?EventWalkInCode
    {
        $kept = $this->walkIns->find($eventId);
        if ($kept === null) {
            return null;
        }
        $code = $this->api->readEventWalkInCode($kept->id, $kept->secret);
        if ($code instanceof Refusal || $code->eventId !== $eventId || ! in_array($code->status, [EventWalkInCodeStatus::Open, EventWalkInCodeStatus::Paying], true)) {
            $this->walkIns->forget($eventId);

            return null;
        }

        return $code;
    }
}
