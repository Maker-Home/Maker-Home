<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\Program;
use App\ApiClient\ProgramAudience;
use App\ApiClient\ProgramReviewPicture;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\Relationship;
use App\ApiClient\SessionList;
use App\ApiClient\SessionReviewSummary;
use App\Enums\ButtonVariant;
use App\Enums\CalendarSeats;
use App\Http\Controllers\Admin\Programs\ProgramWords;
use App\Http\Controllers\Portal\Classes\RequestSession;
use App\Http\Controllers\Portal\Classes\ShowClasses as ShowMembersClasses;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Calendar\CalendarFeed;
use App\Services\Portal\PortalResponses;
use App\Services\SignIn\SignedInSession;
use App\Support\Addresses\Addresses;
use App\Support\Addresses\Description;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Calendar\CalendarLines;
use App\Support\Portal\ProgramCard;
use App\Support\Portal\SessionRequestWords;
use App\Support\Portal\VersionBody;
use App\Support\Programs\ProgramGallery;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /programs/{programId}/{words?}`: a program's one page (docs/design.md POR-8, POR-24, EVT-17), from
 * readProgram, which a card of the Classes page, the member's Classes page and every other link to a program
 * lead to. A visitor sees it in the public layout, a person signed in in the member's, as a session's own
 * page is drawn for both. The words after the id are the program's name's ({@see Addresses}); an address
 * whose words differ, or that has none, is answered with a permanent redirect to the address with the right
 * words, the query kept.
 *
 * For a visitor, read with listSessions in one round, with no token, and drawn as a page of its own. Any
 * program not retired draws whole, a program for members too, since nothing on it is secret. The head:
 * "All classes", the way back; the program's name; and as marks its first category, or "Class", and who can
 * come, "Members" first for a program for members, as its card marks it. The main column: its picture where
 * it has one, or the plain tile; the facts Length, Who can come, Price and Member price, a fact with nothing
 * to say not drawn, and no Price for a program for members, since no visitor pays it; and its description as
 * text. The side: "Coming classes", with the price a visitor pays large and the member's small under it,
 * or "From" the least where several levels are offered, or for a program for members the member's price
 * with "For members" under it; then each class of it still to come, the soonest first, its day and time,
 * with the seats as the calendar's line says them and Register, which opens the class's own page, or for a
 * program for members Sign in, which signs the visitor in and comes back to the class's page. The list is
 * kept to the program alone, with no filter by type, which would leave a class for members out (EVT-2).
 * Under it "Request a date" with Sign in to ask, which signs the visitor in and comes back to this page,
 * where they ask (EVT-17): secondary while a class is coming, and primary where none is, since then it is
 * the page's one act. The head carries the page's canonical address, a sentence of its description and its
 * Open Graph tags (POR-24).
 *
 * For a person signed in, drawn as one <x-feature::sessions.session-panel> with one side, which the modal
 * shows over the member's Classes page and which stands as a page of its own when opened by its address,
 * with script off too. The top: the mark "Class", the name, the description as text, and the facts Length,
 * Member price, Price, Who can come and Next class, a link to that class's own page; a fact with nothing to
 * say is not drawn. The side, "I'm interested!", is one of four, by what the server's `yours` answers: the
 * person is interested, and it says "You're interested" with the days and times and Not interested
 * (WithdrawSessionRequest); a class is coming, and it names its day with Details, to the class's page; the
 * person may ask, and it is the form ({@see RequestSession}); or anything else that stops them, in the
 * server's words, and nothing to press. A person the server says is outside who the program is for
 * (`yours.missing` with the code `audienceExcludes`) sees the page whole, with "I'm interested!" drawn
 * disabled in the server's words (D312); on a program for members, with a class coming, its day and Register
 * drawn disabled so, in place of Details. What the last press did, or its refusal, is drawn at the top of the
 * side. In the modal the page draws the answers of its forms in itself; opened as a page of its own, each
 * press redraws the side in place ({@see self::SIDE}). Under the description, for a person the summary of
 * the program's reviews is given to, as an instructor of it or by a role that reads every program's
 * (readProgramReviewSummary, EVT-47), the card Reviews; a summary refused draws nothing.
 *
 * A program the server does not have is the not-found page; any other refusal is drawn in the server's
 * words, for a visitor with the sign-in that comes back here.
 */
final readonly class ShowProgram
{
    /** The title of the visitor's card that asks for a date. */
    public const string ASK_TITLE = 'Request a date';

    /** The line under the title of the coming classes. */
    public const string PICK = 'Pick a day and register';

    /** What the visitor's ask's one button says. */
    public const string SIGN_IN = 'Sign in to ask';

    /** What a class of a program for members offers a visitor in place of Register. */
    public const string SIGN_IN_TO_REGISTER = 'Sign in';

    /** The member's side that offers the form. */
    public const string ASK = 'ask';

    /** The side of a person who has asked. */
    public const string ASKED = 'asked';

    /** The side of a program with a class coming. */
    public const string SCHEDULED = 'scheduled';

    /** The side that says what stops the person, in the server's words. */
    public const string STOPPED = 'stopped';

    /** The part a press of the side redraws (public/assets/parts.js): the side, with what the press did or its refusal. */
    public const string SIDE = 'programAskSide';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $signedIn  Whether a person is signed in here.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     * @param  Addresses  $addresses  The program's and its classes' own addresses.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  CurrentPerson  $access  Who is calling, for a person signed in.
     * @param  PortalResponses  $responses  The member's page when the program cannot be read.
     * @param  IdempotencyKeys  $keys  The key the member's form carries, so a second press asks once.
     * @param  Session  $flashed  What the last press left.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private SignedInSession $signedIn,
        private UrlGenerator $urls,
        private Addresses $addresses,
        private OrganizationTime $organization,
        private RefusalsForPeople $refusals,
        private CurrentPerson $access,
        private PortalResponses $responses,
        private IdempotencyKeys $keys,
        private Session $flashed,
    ) {}

    /**
     * The page, or the redirect to its address with the right words.
     *
     * @param  Request  $request  The request.
     * @param  string  $programId  The program's id, from the path.
     *
     * @throws NotFoundHttpException When the API answers that there is no such program.
     */
    public function __invoke(Request $request, string $programId): Response|RedirectResponse
    {
        return $this->signedIn->isSignedIn() ? $this->forMember($request, $programId) : $this->forVisitor($request, $programId);
    }

    /**
     * The visitor's page.
     *
     * @param  Request  $request  The request.
     * @param  string  $programId  The program's id.
     *
     * @throws NotFoundHttpException When the API answers that there is no such program.
     */
    private function forVisitor(Request $request, string $programId): Response|RedirectResponse
    {
        $asked = $this->pool->readProgram($programId);
        $listed = $this->pool->listSessions(state: 'published', programId: $programId, coming: true, limit: CalendarFeed::PAGE);
        $this->pool->send();
        $program = $asked->answer();
        $page = ['organizationName' => $this->organization->name(), 'signInReturnTo' => $request->getPathInfo(), 'back' => $this->urls->route('public.classes')];
        if ($program instanceof Refusal) {
            $shown = $this->refusals->forPerson($program, 'readProgram');
            if ($shown->knownCode() === RefusalCode::NotFound) {
                throw new NotFoundHttpException;
            }

            return new Response($this->views->make('public.classes.refused', [...$page, 'refusal' => $shown])->render(), AdminResponses::statusOf($shown));
        }
        $canonical = $this->addresses->program($program);
        $redirect = $this->addresses->redirect($request, $canonical);
        if ($redirect !== null) {
            return $redirect;
        }
        $classes = $listed->answer();
        $first = $program->categories[0]->name ?? null;
        $members = $program->whoCanCome->audience === ProgramAudience::Members;
        $lines = $classes instanceof SessionList ? $this->lines($classes, $members) : [];
        $prices = $members ? PublicProgramCard::membersPrices($program->pricingLevels) : PublicProgramCard::prices($program->pricingLevels);
        $who = SessionRequestWords::whoCanCome($program->whoCanCome);
        if ($members) {
            $who = [PublicProgramCard::MEMBERS, ...array_values(array_filter($who, static fn (string $words): bool => $words !== SessionRequestWords::FOR_MEMBERS))];
        }

        return new Response($this->views->make('public.classes.program', [
            ...$page,
            'signInReturnTo' => $this->addresses->program($program, false),
            'canonical' => $canonical,
            'description' => Description::of($program->descriptionText, $program->name.'.'),
            'program' => $program,
            'mark' => $first ?? ProgramCard::CLASS_MARK,
            'who' => $who,
            'picture' => $program->picture,
            'text' => VersionBody::description($program->description),
            'facts' => self::visitorFacts($program),
            'price' => $prices['price'],
            'otherPrice' => $prices['otherPrice'],
            'classes' => $lines,
            'classesUnavailable' => ! $classes instanceof SessionList,
            'askVariant' => $lines === [] ? ButtonVariant::Primary : ButtonVariant::Secondary,
            'signIn' => $this->urls->route('signIn.start'),
            'gallery' => $this->gallery($program),
        ])->render(), 200, ['Cache-Control' => 'max-age=60, private']);
    }

    /**
     * The page of a person signed in.
     *
     * @param  Request  $request  The request.
     * @param  string  $programId  The program's id.
     *
     * @throws NotFoundHttpException When the API answers that there is no such program.
     */
    private function forMember(Request $request, string $programId): Response|RedirectResponse
    {
        $this->access->token();
        $program = $this->pool->readProgram($programId)->answer();
        if ($program instanceof Refusal) {
            if ($program->error->code === RefusalCode::NotFound->value) {
                throw new NotFoundHttpException;
            }

            return $this->responses->refusedPage($program, 'readProgram', ShowMembersClasses::TITLE);
        }
        $redirect = $this->addresses->redirect($request, $this->addresses->program($program));
        if ($redirect !== null) {
            return $redirect;
        }
        // The summary of its reviews is asked once the program says the person teaches it, or where their role reads every program's.
        $relationships = $program->yours?->instructor !== null ? [Relationship::ProgramInstructor] : [];
        $summary = $this->access->mayCallAs('readProgramReviewSummary', $relationships) ? $this->pool->readProgramReviewSummary($program->id)->answer() : null;
        $zone = $this->organization->zone();
        $next = $program->nextSession;
        $yours = $program->yours;
        // The server says a person outside who the program is for may not ask, in its own words; the page draws the controls disabled with them.
        $excluded = $yours?->missing?->code === RefusalCode::AudienceExcludes->value;

        return new Response($this->views->make('public.classes.programMember', [
            'program' => $program,
            'text' => VersionBody::description($program->description),
            'facts' => self::memberFacts($program),
            'reviews' => $summary instanceof SessionReviewSummary ? $summary : null,
            'gallery' => $this->gallery($program),
            'nextSession' => $next === null ? null : [
                'day' => $next->startsAt->setTimezone($zone)->format(ProgramCard::DAY),
                'href' => $this->addresses->sessionNamed($next->id, $program->name, $next->startsAt),
            ],
            'side' => match (true) {
                $yours?->sessionRequest !== null => self::ASKED,
                $next !== null => self::SCHEDULED,
                $yours !== null && $yours->mayRequest => self::ASK,
                default => self::STOPPED,
            },
            'asked' => $yours?->sessionRequest === null ? null : [
                'when' => SessionRequestWords::when($yours->sessionRequest->weekdays, $yours->sessionRequest->timesOfDay),
                'withdraw' => $this->urls->route('portal.classes.withdraw', ['sessionRequestId' => $yours->sessionRequest->id]),
                'etag' => $yours->sessionRequest->etag,
            ],
            'missing' => $yours?->missing?->words,
            'excluded' => $excluded,
            'cannotCome' => $excluded && $program->whoCanCome->audience === ProgramAudience::Members,
            'action' => $this->urls->route('portal.classes.request', ['programId' => $program->id]),
            'back' => $this->urls->route('portal.classes'),
            'faults' => FormFaults::fromSession($this->flashed),
            'key' => $this->keys->forForm($request, RequestSession::FORM),
        ])->render());
    }

    /**
     * The gallery Pictures from classes, each leading to its own page.
     *
     * @param  Program  $program  The program.
     * @return list<array{picture: ProgramReviewPicture, href: string, alt: string}>
     */
    private function gallery(Program $program): array
    {
        return ProgramGallery::items($program, fn (string $pictureId): string => $this->urls->route('public.classes.picture', ['programId' => $program->id, 'sessionReviewPictureId' => $pictureId]), $this->organization->zone());
    }

    /**
     * Each coming class as the calendar draws its line, the soonest first, as a row of the visitor's side.
     *
     * @param  SessionList  $classes  The classes, as listSessions answers them, the soonest first.
     * @param  bool  $members  Whether the program is for members, whose rows offer Sign in in place of Register.
     * @return list<array{starts: \DateTimeImmutable, seatsWords: ?string, seats: CalendarSeats, href: string, signIn: bool}>
     */
    private function lines(SessionList $classes, bool $members): array
    {
        $zone = $this->organization->zone();
        $lines = [];
        foreach ($classes->items as $class) {
            $line = CalendarLines::line($class, $this->addresses->session($class), $zone);
            $lines[] = ['starts' => $line->starts, 'seatsWords' => $line->seatsWords, 'seats' => $line->seats, 'href' => $members ? $this->urls->route('signIn.start', ['returnTo' => $this->addresses->session($class, false)]) : $line->href, 'signIn' => $members];
        }

        return $lines;
    }

    /**
     * The visitor's facts under the picture, each with something to say: Length, Who can come, Price and
     * Member price; no Price for a program for members, since no visitor pays it.
     *
     * @param  Program  $program  The program.
     * @return list<array{label: string, value: string|list<string>}>
     */
    private static function visitorFacts(Program $program): array
    {
        $levels = $program->pricingLevels;
        $who = SessionRequestWords::whoCanCome($program->whoCanCome);
        $members = $program->whoCanCome->audience === ProgramAudience::Members;

        return array_values(array_filter([
            $program->lengthSeconds === null ? null : ['label' => 'Length', 'value' => ProgramWords::length($program->lengthSeconds)],
            $who === [] ? null : ['label' => 'Who can come', 'value' => $who],
            $members || ($levels[0] ?? null)?->nonmemberPrice === null ? null : ['label' => 'Price', 'value' => ProgramWords::across($levels, 'nonmemberPrice')],
            ($levels[0] ?? null)?->memberPrice === null ? null : ['label' => 'Member price', 'value' => ProgramWords::across($levels, 'memberPrice')],
        ]));
    }

    /**
     * The member's facts across the top, each with something to say: Length, Member price, Price and Who
     * can come. Next class, which is a link, is drawn after them.
     *
     * @param  Program  $program  The program.
     * @return list<array{label: string, value: string|list<string>}>
     */
    private static function memberFacts(Program $program): array
    {
        $who = SessionRequestWords::whoCanCome($program->whoCanCome);

        return array_values(array_filter([
            $program->lengthSeconds === null ? null : ['label' => 'Length', 'value' => ProgramWords::length($program->lengthSeconds)],
            ($program->pricingLevels[0] ?? null)?->memberPrice === null ? null : ['label' => 'Member price', 'value' => ProgramWords::across($program->pricingLevels, 'memberPrice')],
            ($program->pricingLevels[0] ?? null)?->nonmemberPrice === null ? null : ['label' => 'Price', 'value' => ProgramWords::across($program->pricingLevels, 'nonmemberPrice')],
            $who === [] ? null : ['label' => 'Who can come', 'value' => $who],
        ]));
    }
}
