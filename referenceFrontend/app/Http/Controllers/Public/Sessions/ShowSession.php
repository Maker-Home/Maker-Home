<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\WalkInCode;
use App\ApiClient\WalkInCodeStatus;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\SignIn\SignedInSession;
use App\Support\Addresses\Addresses;
use App\Support\Addresses\Description;
use App\Support\Addresses\EventMarkup;
use App\Support\Admin\FormFaults;
use App\Support\Api\ShownRefusal;
use App\Support\Sessions\PricingLevelChoices;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /sessions/{sessionId}/{words?}`: one session's own page (docs/design.md EVT-2, EVT-12, EVT-28, POR-24), from readSession,
 * a page of its own, which a line of the calendar, on the home and on the member's home, and a coming
 * class of a program's page lead to. A visitor sees it in the public layout, a person signed in in the
 * member's.
 *
 * The head: the way back to the home, whose calendar it is, the title, and the marks. The main column:
 * the picture, the facts, the description as plain text, what it asks in the server's words, and a move
 * or a canceling. The side, for a visitor where people register here, the
 * two sides: the nonmember's, with its price, its short form and the steps after it, as the seats this
 * browser holds stand ({@see NonmemberSides}), and the member's price with the frontend's own sign-in
 * form, which comes back to this page (SEC-16, SEC-19); under both, the closing line. For a person signed in, one side with the price the server says
 * they pay, and what registering takes, or that they are registered with the way to cancel, as the server
 * answers it ({@see MemberSides}); the refusal of the last press, or what it did, is drawn on that side.
 *
 * The words after the id are its program's name and its day ({@see Addresses}); an address whose words
 * differ, or that has none, as the server's link in a message has none, is answered with a permanent
 * redirect to the address with the right words, the query kept. The head carries the page's canonical
 * address and a sentence of its description, its Open Graph tags and, for a session anyone may register
 * for, its Event markup ({@see EventMarkup}, POR-24).
 *
 * An id that names nothing is the not-found page. A draft or a private session, which the server refuses a
 * caller without the permission to view every session, is the refused page in the server's words: in the
 * public layout for a visitor, with its sign-in that comes back here, in the member's for a person
 * signed in. A session for
 * members, which the server answers a caller outside its audience in its short form, draws its title, when
 * it is and the server's one sentence that says who it is for, and nothing else of the session
 * ({@see SessionPanel::forMembers()}); then, for a visitor, two sides (POR-18, D299): the organization's
 * reasons to join as readOrganization gives them, where it has written them, the plans joined online, as
 * listPlans gives them, with the way to the join page ({@see JoinSide}), and the member's
 * sign-in, which comes back to this page; for a person signed in, the plans alone. Any other refusal is
 * drawn in the server's words.
 *
 * Where this browser keeps a session walk-in code for the session ({@see WalkInCodes}), the code is read
 * again with its secret (docs/design.md EVT-40). Where the read gives the session, which it does while the
 * code is open, or paying or used by this person, the page is drawn from that read alone: the session whole,
 * a session for members among them, and the price of its seat as the read gives it, on both sides
 * ({@see SessionPanel::forWalkIn()}); the member's side takes what the code is to them from the same read. A
 * visitor, whom the read never gives a code paying or used, keeps theirs while this browser holds the
 * purchase they made with it, and the page is drawn from readSession as before. While the code is open or a
 * payment with it goes through, one line above the page's head says until when the person may register and pay.
 * Once the person holds a registration of the session, the line says they are on the roster, and the code is
 * forgotten once that page is drawn. A code the server says is not there, or that is neither open nor
 * this person's, is forgotten and the page drawn as it is for anybody. Where the read fails for any other
 * reason the code stays kept, and the page says it could not be loaded.
 *
 * Where a refusal forgot the code and the session is drawn in its short form, the refusal's words are drawn
 * at the top of that page.
 *
 * A press on the page that is a step of registering or paying loads it again. The others act in place
 * (public/assets/parts.js): the member's Join and Leave of the waiting list redraw the member's side and
 * the facts ({@see self::WAITLIST}), a visitor's Join the nonmember's side ({@see self::NONMEMBER_WAITLIST}),
 * the discount code and the donation the side they stand on, and signing an agreement from the member's
 * side, in the modal over the page, redraws that side and the documents ({@see self::SIGNED}).
 */
final readonly class ShowSession
{
    /** The line above the page's head while a session walk-in code is open, before the time it runs out. */
    public const string WALK_IN_LINE = 'The instructor is letting you in. Register and pay by';

    /** The line above the page's head once the person let in holds a registration of the session. */
    public const string ON_ROSTER = 'You are on the roster. Tell the instructor.';

    /** What the page says where the session walk-in code kept for the session could not be read. */
    public const string NOT_LOADED = 'This page could not be loaded. Try again.';

    /** The page's facts, the line of how its waiting list gives a seat out among them: a part of the page (public/assets/parts.js). */
    public const string ABOUT = 'eventAbout';

    /**
     * What the member's presses on the waiting list redraw on the session's own page: the member's side,
     * which draws their place, and the facts, whose line of how a seat is given out is the place's.
     */
    public const string WAITLIST = 'eventYours '.self::ABOUT;

    /** What a visitor's press that joins the waiting list redraws on the session's own page: the nonmember's side. */
    public const string NONMEMBER_WAITLIST = NonmemberSide::PART;

    /** The member's side, which signing an agreement from it redraws on the session's own page. */
    public const string YOURS = 'eventYours';

    /** The page's documents, whose marks say what is still the person's to sign: a part, always drawn, empty where there are none. */
    public const string DOCUMENTS = 'eventDocumentsPart';

    /** What signing an agreement from the member's side or the documents redraws on the session's own page: the member's side and the documents. */
    public const string SIGNED = self::YOURS.' '.self::DOCUMENTS;

    /** How the time a session walk-in code runs out is written. */
    private const string WALK_IN_TIME = 'g:i A';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $sessionStore  Whether a person is signed in here.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  PortalPerson  $person  The signed-in person's own record, for their name.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what a person sees.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     * @param  MemberSides  $sides  The member's side, for a person signed in.
     * @param  NonmemberSides  $nonmembers  The nonmember's side, for a visitor.
     * @param  Session  $flashed  What the last press left.
     * @param  WalkInCodes  $walkIns  The session walk-in code this browser keeps for the session.
     * @param  HeldPurchases  $held  The seats this browser holds, a visitor's made with the code among them.
     * @param  Addresses  $addresses  The session's own address.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private SignedInSession $sessionStore,
        private OrganizationTime $organization,
        private PortalPerson $person,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private MemberSides $sides,
        private NonmemberSides $nonmembers,
        private Session $flashed,
        private WalkInCodes $walkIns,
        private HeldPurchases $held,
        private Addresses $addresses,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $sessionId  The session's id, from the path.
     *
     * @throws NotFoundHttpException When the API answers that there is no such session.
     */
    public function __invoke(Request $request, string $sessionId): Response|RedirectResponse
    {
        $signedIn = $this->sessionStore->isSignedIn();
        $page = [
            'signedIn' => $signedIn,
            'organizationName' => $signedIn ? null : $this->organization->name(),
            'here' => $request->getPathInfo(),
            'home' => $signedIn ? $this->urls->route('portal.home') : $this->urls->to('/').'/',
        ];
        $code = $this->walkInCode($request, $sessionId, $signedIn);
        if ($code instanceof ShownRefusal) {
            return new Response($this->views->make('public.sessions.refused', [...$page, 'refusal' => new ShownRefusal($code->code, self::NOT_LOADED)])->render(), AdminResponses::statusOf($code));
        }
        $result = $code->session ?? $this->pool->readSession($sessionId)->answer();
        if ($result instanceof Refusal) {
            $shown = $this->refusals->forPerson($result, 'readSession');

            return match ($shown->knownCode()) {
                RefusalCode::NotFound => throw new NotFoundHttpException,
                default => new Response($this->views->make('public.sessions.refused', [...$page, 'refusal' => $shown])->render(), AdminResponses::statusOf($shown)),
            };
        }
        $canonical = $this->addresses->session($result);
        $redirect = $this->addresses->redirect($request, $canonical);
        if ($redirect !== null) {
            return $redirect;
        }
        $page = [
            ...$page,
            'here' => $this->addresses->session($result, false),
            'canonical' => $canonical,
            'description' => Description::of($result->descriptionText, $result->title.'.'),
        ];
        $faults = FormFaults::fromSession($this->flashed);
        if (! $result->whole && $code === null) {
            if ($signedIn) {
                // Who is calling, which the members' page draws, before the plans it offers.
                $this->person->token();
            }

            return new Response($this->views->make('public.sessions.members', [
                ...$page,
                'session' => $result,
                'panel' => SessionPanel::forMembers($result, $this->organization->zone()),
                'forWhom' => $result->forWhom ?? SessionPanel::MEMBERS_ONLY,
                'join' => JoinSide::of($this->pool->listPlans()->answer(), $signedIn ? null : $this->organization->organization()?->reasonsToJoin),
                'refusal' => $faults->refusal,
            ])->render());
        }
        $record = $signedIn ? $this->person->record() : null;
        $panel = SessionPanel::of($result, $this->organization->zone());
        $amount = $code === null ? null : WalkInCodes::amount($code);
        if ($code !== null) {
            $panel = $panel->forWalkIn($result, $amount, $code->session !== null && $amount === null);
        }
        $side = $signedIn && $panel->sides ? $this->sides->of($request, $result, $panel, $faults, $code) : null;
        $nonmember = ! $signedIn && $panel->sides ? $this->nonmembers->of($request, $result, $faults, $code !== null, $amount) : null;
        $onRoster = $code !== null && ($side?->state === MemberSide::REGISTERED || $nonmember?->state === NonmemberSide::DONE);
        $drawn = new Response($this->views->make('public.sessions.show', [
            ...$page,
            'session' => $result,
            'panel' => $panel,
            'personName' => $record instanceof Person ? $record->displayName : null,
            'side' => $side,
            'nonmember' => $nonmember,
            'eventMarkup' => $signedIn || $code !== null ? null : EventMarkup::of($result, $this->organization->organization(), $canonical, $this->urls->to('/').'/'),
            'walkIn' => $code !== null,
            'walkInLine' => match (true) {
                $onRoster => self::ON_ROSTER,
                $code !== null => self::WALK_IN_LINE.' '.$code->expiresAt->setTimezone($this->organization->zone())->format(self::WALK_IN_TIME).'.',
                default => null,
            },
            'faults' => $faults,
        ])->render());
        if ($onRoster) {
            $this->walkIns->forget($sessionId);
        }

        return $drawn;
    }

    /**
     * The session walk-in code kept for the session, read again with its secret, where it is this person's:
     * the read gives the session, or, for a visitor, the code is paying or used and this browser holds the
     * purchase they made. Null where none is kept, or it is not theirs; it is then forgotten where the
     * server says it is not there or it is neither open nor theirs. The words of a read that failed for any
     * other reason, with the code kept.
     *
     * Where the session offers several pricing levels, the code is read at the level the person's choice
     * starts on (the last press's, else the first not sold out), so its price is that level's
     * (docs/design.md EVT-43, `readWalkInCode`'s `pricingLevelId`).
     *
     * @param  Request  $request  The page's request, for the level the last press chose.
     * @param  string  $sessionId  The session.
     * @param  bool  $signedIn  Whether a person is signed in here.
     */
    private function walkInCode(Request $request, string $sessionId, bool $signedIn): WalkInCode|ShownRefusal|null
    {
        $kept = $this->walkIns->find($sessionId);
        if ($kept === null) {
            return null;
        }
        $code = $this->pool->readWalkInCode($kept->id, $kept->secret)->answer();
        if ($code instanceof Refusal) {
            $shown = $this->refusals->forPerson($code, 'readWalkInCode');
            if ($shown->knownCode() !== RefusalCode::NotFound) {
                return $shown;
            }
            $this->walkIns->forget($sessionId);

            return null;
        }
        $level = $code->session !== null ? (PricingLevelChoices::chosenFor($code->session, $request->old(PricingLevelChoices::OF_FIELD), [PricingLevelChoices::SELF])[0] ?? null) : null;
        if ($level !== null) {
            $atLevel = $this->pool->readWalkInCode($kept->id, $kept->secret, $level)->answer();
            $code = $atLevel instanceof Refusal ? $code : $atLevel;
        }
        $visitors = ! $signedIn && in_array($code->status, [WalkInCodeStatus::Paying, WalkInCodeStatus::Used], true) && $this->held->find($sessionId) !== null;
        if ($code->sessionId === $sessionId && ($code->session !== null || $visitors)) {
            return $code;
        }
        if ($code->sessionId !== $sessionId || $code->status !== WalkInCodeStatus::Open) {
            $this->walkIns->forget($sessionId);
        }

        return null;
    }
}
