<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\Program;
use App\ApiClient\ProgramAudience;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SessionList;
use App\Enums\ButtonVariant;
use App\Enums\CalendarSeats;
use App\Http\Controllers\Admin\Programs\ProgramWords;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Calendar\CalendarFeed;
use App\Services\SignIn\SignedInSession;
use App\Support\Calendar\CalendarLines;
use App\Support\Portal\ProgramCard;
use App\Support\Portal\SessionRequestWords;
use App\Support\Portal\VersionBody;
use App\Support\Programs\ProgramGallery;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /programs/{programId}`: a program's page for a visitor (docs/design.md POR-8, EVT-17), from readProgram
 * and listSessions read in one round, with no token, drawn as a page of its own, which a card of the Classes
 * page leads to.
 *
 * Any program not retired draws whole, a program for members too, since nothing on it is secret. The head:
 * "All classes", the way back; the program's name; and as marks its first category, or "Class", and who can
 * come, "Members" first for a program for members, as its card marks it. The main column: its picture where
 * it has one, or the plain tile; the facts Length, Who can come, Price and Member price, a fact with nothing
 * to say not drawn, and no Price for a program for members, since no visitor pays it; and its description as
 * text. The side: "Coming classes", with the price a visitor pays large and the member's small under it,
 * or "From" the least where several levels are offered, or for a program for members the member's price
 * with "For members" under it; then each class of it still to come, the soonest first, its day and time,
 * with the seats as the calendar's line says them and Register, which opens the class's own page, or for a
 * program for members Sign in, which signs the visitor in and comes back to the class's page. The list is
 * kept to the program alone, with no filter by type, which would leave a class for members out (EVT-2). Under it "Request a date" with Sign in to ask, which signs the visitor in and comes
 * back to the member's page of the program, where they ask (EVT-17): secondary while a class is coming, and
 * primary where none is, since then it is the page's one act.
 *
 * A person signed in is sent on to the member's page of the program. A program the server does not have is
 * the not-found page; any other refusal is drawn in the server's words, with the sign-in that comes back to
 * the member's page of it.
 */
final readonly class ShowPublicProgram
{
    /** The title of the card that asks for a date. */
    public const string ASK = 'Request a date';

    /** The line under the title of the coming classes. */
    public const string PICK = 'Pick a day and register';

    /** What the ask's one button says. */
    public const string SIGN_IN = 'Sign in to ask';

    /** What a class of a program for members offers a visitor in place of Register. */
    public const string SIGN_IN_TO_REGISTER = 'Sign in';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private SignedInSession $session,
        private UrlGenerator $urls,
        private OrganizationTime $organization,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The page, or the member's page of the program for a person signed in.
     *
     * @param  string  $programId  The program's id, from the path.
     *
     * @throws NotFoundHttpException When the API answers that there is no such program.
     */
    public function __invoke(string $programId): Response|RedirectResponse
    {
        $members = $this->urls->route('portal.classes.program', ['programId' => $programId], false);
        if ($this->session->isSignedIn()) {
            return new RedirectResponse($members, 303);
        }
        $asked = $this->pool->readProgram($programId);
        $listed = $this->pool->listSessions(state: 'published', programId: $programId, coming: true, limit: CalendarFeed::PAGE);
        $this->pool->send();
        $program = $asked->answer();
        $page = ['organizationName' => $this->organization->name(), 'signInReturnTo' => $members, 'back' => $this->urls->route('public.classes')];
        if ($program instanceof Refusal) {
            $shown = $this->refusals->forPerson($program, 'readProgram');
            if ($shown->knownCode() === RefusalCode::NotFound) {
                throw new NotFoundHttpException;
            }

            return new Response($this->views->make('public.classes.refused', [...$page, 'refusal' => $shown])->render(), AdminResponses::statusOf($shown));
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
            'program' => $program,
            'mark' => $first ?? ProgramCard::CLASS_MARK,
            'who' => $who,
            'picture' => $program->picture,
            'text' => VersionBody::description($program->description),
            'facts' => self::getDetails($program),
            'price' => $prices['price'],
            'otherPrice' => $prices['otherPrice'],
            'classes' => $lines,
            'classesUnavailable' => ! $classes instanceof SessionList,
            'askVariant' => $lines === [] ? ButtonVariant::Primary : ButtonVariant::Secondary,
            'signIn' => $this->urls->route('signIn.start'),
            'gallery' => ProgramGallery::items($program, fn (string $pictureId): string => $this->urls->route('public.classes.picture', ['programId' => $program->id, 'sessionReviewPictureId' => $pictureId]), $this->organization->zone()),
        ])->render(), 200, ['Cache-Control' => 'max-age=60, private']);
    }

    /**
     * Each coming class as the calendar draws its line, the soonest first, as a row of the side.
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
            $line = CalendarLines::line($class, $this->urls->route('sessions.show', ['sessionId' => $class->id]), $zone);
            $lines[] = ['starts' => $line->starts, 'seatsWords' => $line->seatsWords, 'seats' => $line->seats, 'href' => $members ? $this->signInTo($class->id) : $line->href, 'signIn' => $members];
        }

        return $lines;
    }

    /**
     * Signing in, which comes back to a class's own page.
     *
     * @param  string  $sessionId  The class's id.
     */
    private function signInTo(string $sessionId): string
    {
        return $this->urls->route('signIn.start', ['returnTo' => $this->urls->route('sessions.show', ['sessionId' => $sessionId], false)]);
    }

    /**
     * The facts under the picture, each with something to say: Length, Who can come, Price and Member price;
     * no Price for a program for members, since no visitor pays it.
     *
     * @param  Program  $program  The program.
     * @return list<array{label: string, value: string|list<string>}>
     */
    private static function getDetails(Program $program): array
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
}
