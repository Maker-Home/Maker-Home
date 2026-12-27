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
use App\ApiClient\SessionReviewSummaryInclude;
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
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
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
 * `GET /programs/{programId}/{words?}`: a program's one page, for a visitor and a person signed in alike, from
 * readProgram and listSessions read in one round (POR-8, POR-24, EVT-17).
 *
 * It is drawn in the public layout for a visitor and in the member's for a person signed in, as a session's own
 * page is drawn for both, and it is never opened in the modal. The words after the id are the program's name's
 * ({@see Addresses}); an address whose words differ, or that has none, is answered with a permanent redirect to the
 * address with the right words, the query kept. Any program not retired draws whole, a program for members too,
 * since nothing on it is secret. The head carries the way back to the Classes page, the visitor's or the member's,
 * the program's name and its marks, then its picture or the plain tile, the facts Length, Who can come, Price and
 * Member price, a fact with nothing to say not drawn, and no Price for a visitor reading a program for members,
 * since no visitor pays it; for a person signed in, Next class, a link to that class's own page; and its
 * description as text. Under it the card "Coming classes", each class still to come with the seats as the
 * calendar's line says them and Register, which opens the class's own page: for a visitor the card carries the
 * prices as the program's card says them, and a class of a program for members offers Sign in, which comes back to
 * the class's page; for a person signed in the facts carry the prices, and a person the server says is outside who
 * the program is for (`yours.missing` with the code `audienceExcludes`) sees Register drawn disabled in the
 * server's words (`codingStandards.md`, Pages). The list is kept to the program alone, with no filter by type,
 * which would leave a class for members out (EVT-2). The second card, for a visitor, is "Request a date" with Sign
 * in to ask, which comes back to this page (EVT-17): secondary while a class is coming, and primary where none is,
 * since then it is the page's one act. For a person signed in it is "I'm interested!", one of four, by what the
 * server's `yours` answers: the person is interested, with the days and times and Not interested; a class is
 * coming, with its day and Details; the person may ask, and it is the form ({@see RequestSession}); or anything
 * else that stops them, in the server's words, and nothing to press. A person outside who the program is for sees
 * "I'm interested!" drawn disabled in the server's words, and on a program for members, with a class coming, its
 * day and Register drawn disabled so, in place of Details. What the last press did, or its refusal, is drawn at the
 * top of that card, and each press redraws it in place. For a person the summary of the program's reviews is given
 * to, as an instructor of it or by a role that reads every program's (readProgramReviewSummary, EVT-47), the card
 * Reviews follows, ten classes to a page with a pager whose cursor (`reviewsCursor`) its own list reads, the card
 * redrawn in place; a summary refused draws nothing, and a later page refused draws its refusal in the card. Last, for both, the gallery Pictures from classes. For a
 * visitor the head carries the page's canonical address, a sentence of its description and its Open Graph tags
 * (POR-24). A program the server does not have is the not-found page; any other refusal is drawn in the server's
 * words, for a visitor with the sign-in that comes back here, for a person signed in in the member's layout.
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

    /** The query field of the cursor of the card Reviews' classes. */
    public const string REVIEWS_CURSOR = 'reviewsCursor';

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
     * @param  string  $programId  The program's id, from the path.
     *
     * @throws NotFoundHttpException When the API answers that there is no such program.
     */
    public function __invoke(Request $request, string $programId): Response|RedirectResponse
    {
        $signedIn = $this->signedIn->isSignedIn();
        if ($signedIn) {
            $this->access->token();
        }
        $asked = $this->pool->readProgram($programId);
        $listed = $this->pool->listSessions(state: 'published', programId: $programId, coming: true, limit: CalendarFeed::PAGE);
        $this->pool->send();
        $program = $asked->answer();
        if ($program instanceof Refusal) {
            return $this->refused($request, $program, $signedIn);
        }
        $canonical = $this->addresses->program($program);
        $redirect = $this->addresses->redirect($request, $canonical);
        if ($redirect !== null) {
            return $redirect;
        }
        $classes = $listed->answer();
        $members = $program->whoCanCome->audience === ProgramAudience::Members;
        $who = SessionRequestWords::whoCanCome($program->whoCanCome);
        if ($members) {
            $who = [PublicProgramCard::MEMBERS, ...array_values(array_filter($who, static fn (string $words): bool => $words !== SessionRequestWords::FOR_MEMBERS))];
        }
        $page = [
            'signedIn' => $signedIn,
            'program' => $program,
            'mark' => ($program->categories[0]->name ?? null) ?? ProgramCard::CLASS_MARK,
            'who' => $who,
            'picture' => $program->picture,
            'text' => VersionBody::description($program->description),
            'facts' => self::facts($program, $signedIn),
            'classes' => $classes instanceof SessionList ? $this->lines($classes, $members && ! $signedIn) : [],
            'classesUnavailable' => ! $classes instanceof SessionList,
            'gallery' => $this->gallery($program),
        ];
        if ($signedIn) {
            return new Response($this->views->make('public.classes.program', [...$page, ...$this->memberParts($request, $program)])->render());
        }
        $prices = $members ? PublicProgramCard::membersPrices($program->pricingLevels) : PublicProgramCard::prices($program->pricingLevels);

        return new Response($this->views->make('public.classes.program', [
            ...$page,
            'organizationName' => $this->organization->name(),
            'signInReturnTo' => $this->addresses->program($program, false),
            'back' => $this->urls->route('public.classes'),
            'canonical' => $canonical,
            'description' => Description::of($program->descriptionText, $program->name.'.'),
            'price' => $prices['price'],
            'otherPrice' => $prices['otherPrice'],
            'askVariant' => $page['classes'] === [] ? ButtonVariant::Primary : ButtonVariant::Secondary,
            'signIn' => $this->urls->route('signIn.start'),
        ])->render(), 200, ['Cache-Control' => 'max-age=60, private']);
    }

    /**
     * A refusal of readProgram: the not-found page for a program the server does not have, else the
     * refusal in the server's words, in the layout of who is reading.
     *
     * @throws NotFoundHttpException When the API answers that there is no such program.
     */
    private function refused(Request $request, Refusal $refusal, bool $signedIn): Response
    {
        if ($signedIn) {
            if ($refusal->error->code === RefusalCode::NotFound->value) {
                throw new NotFoundHttpException;
            }

            return $this->responses->refusedPage($refusal, 'readProgram', ShowMembersClasses::TITLE);
        }
        $shown = $this->refusals->forPerson($refusal, 'readProgram');
        if ($shown->knownCode() === RefusalCode::NotFound) {
            throw new NotFoundHttpException;
        }

        return new Response($this->views->make('public.classes.refused', [
            'organizationName' => $this->organization->name(),
            'signInReturnTo' => $request->getPathInfo(),
            'back' => $this->urls->route('public.classes'),
            'refusal' => $shown,
        ])->render(), AdminResponses::statusOf($shown));
    }

    /**
     * What the page draws for a person signed in alone: Next class, the card "I'm interested!" in one of
     * its four states, and the card Reviews where the summary is given.
     *
     * @param  Program  $program  The program, as readProgram answers it to the person.
     * @return array<string, mixed>
     */
    private function memberParts(Request $request, Program $program): array
    {
        // The summary of its reviews is asked once the program says the person teaches it, or where their role reads every program's.
        $relationships = $program->yours?->instructor !== null ? [Relationship::ProgramInstructor] : [];
        $summary = $this->access->mayCallAs('readProgramReviewSummary', $relationships) ? $this->pool->readProgramReviewSummary($program->id, SessionReviewSummaryInclude::Sessions->value)->answer() : null;
        // The classes are the include's first page, or the later page the pager's cursor names, read from its own list.
        $classes = $summary instanceof SessionReviewSummary ? $summary->included?->sessions : null;
        $cursor = FormInput::query($request, self::REVIEWS_CURSOR);
        if ($classes !== null && $cursor !== null) {
            $page = $this->pool->listProgramReviewedSessions($program->id, $cursor, returnTotalSize: true)->answer();
            $classes = $page instanceof Refusal ? ShownRefusal::of($page) : $page;
        }
        $zone = $this->organization->zone();
        $next = $program->nextSession;
        $yours = $program->yours;
        // The server says a person outside who the program is for may not ask, in its own words; the page draws the controls disabled with them.
        $excluded = $yours?->missing?->code === RefusalCode::AudienceExcludes->value;

        return [
            'back' => $this->urls->route('portal.classes'),
            'price' => null,
            'otherPrice' => null,
            'reviews' => $summary instanceof SessionReviewSummary ? $summary : null,
            'reviewClasses' => $classes,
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
            'faults' => FormFaults::fromSession($this->flashed),
            'key' => $this->keys->forForm($request, RequestSession::FORM),
        ];
    }

    /**
     * The gallery Pictures from classes, each leading to its own page.
     *
     * @return list<array{picture: ProgramReviewPicture, href: string, alt: string}>
     */
    private function gallery(Program $program): array
    {
        return ProgramGallery::items($program, fn (string $pictureId): string => $this->urls->route('public.classes.picture', ['programId' => $program->id, 'sessionReviewPictureId' => $pictureId]), $this->organization->zone());
    }

    /**
     * Each coming class as the calendar draws its line, the soonest first, as a row of the card Coming classes.
     *
     * @param  SessionList  $classes  The classes, as listSessions answers them, the soonest first.
     * @param  bool  $members  Whether the rows offer Sign in in place of Register: a visitor's, of a program for members.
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
     * The facts under the picture, each with something to say: Length, Who can come, Price and Member price;
     * no Price for a visitor reading a program for members, since no visitor pays it. Next class, which is a
     * link, is drawn after them for a person signed in.
     *
     * @param  bool  $signedIn  Whether a person signed in reads it.
     * @return list<array{label: string, value: string|list<string>}>
     */
    private static function facts(Program $program, bool $signedIn): array
    {
        $levels = $program->pricingLevels;
        $who = SessionRequestWords::whoCanCome($program->whoCanCome);
        $visitorOfMembers = ! $signedIn && $program->whoCanCome->audience === ProgramAudience::Members;

        return array_values(array_filter([
            $program->lengthSeconds === null ? null : ['label' => 'Length', 'value' => ProgramWords::length($program->lengthSeconds)],
            $who === [] ? null : ['label' => 'Who can come', 'value' => $who],
            $visitorOfMembers || ($levels[0] ?? null)?->nonmemberPrice === null ? null : ['label' => 'Price', 'value' => ProgramWords::across($levels, 'nonmemberPrice')],
            ($levels[0] ?? null)?->memberPrice === null ? null : ['label' => 'Member price', 'value' => ProgramWords::across($levels, 'memberPrice')],
        ]));
    }
}
