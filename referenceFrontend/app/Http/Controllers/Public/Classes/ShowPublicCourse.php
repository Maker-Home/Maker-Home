<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEventList;
use App\ApiClient\Course;
use App\ApiClient\EventAudience;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Enums\ButtonVariant;
use App\Enums\CalendarSeats;
use App\Http\Controllers\Admin\Courses\CourseWords;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Calendar\CalendarFeed;
use App\Services\SignIn\SignedInSession;
use App\Support\Calendar\CalendarEvent;
use App\Support\Calendar\CalendarLines;
use App\Support\Calendar\CalendarQuery;
use App\Support\Calendar\CalendarSpan;
use App\Support\Classes\CourseGallery;
use App\Support\Portal\ClassRequestWords;
use App\Support\Portal\CourseCard;
use App\Support\Portal\VersionBody;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /courses/{courseId}`: a course's page for a visitor (docs/design.md POR-8, EVT-17), from readCourse
 * and listEvents read in one round, with no token, drawn as a page of its own, which a card of the Classes
 * page leads to.
 *
 * Any course not retired draws whole, a course for members too, since nothing on it is secret. The head:
 * "All classes", the way back; the course's name; and as marks its first category, or "Class", and who can
 * come, "Members" first for a course for members, as its card marks it. The main column: its picture where
 * it has one, or the plain tile; the facts Length, Who can come, Price and Member price, a fact with nothing
 * to say not drawn, and no Price for a course for members, since no visitor pays it; and its description as
 * text. The side: "Coming classes", with the price a visitor pays large and the member's small under it,
 * or "From" the least where several levels are offered, or for a course for members the member's price
 * with "For members" under it; then each class of it still to come, the soonest first, its day and time,
 * with the seats as the calendar's line says them and Register, which opens the class's own page, or for a
 * course for members Sign in, which signs the visitor in and comes back to the class's page. The list is
 * kept to the course alone, with no filter by type, which would leave a class for members out (EVT-2). Under it "Request a date" with Sign in to ask, which signs the visitor in and comes
 * back to the member's page of the course, where they ask (EVT-17): secondary while a class is coming, and
 * primary where none is, since then it is the page's one act.
 *
 * A person signed in is sent on to the member's page of the course. A course the server does not have is
 * the not-found page; any other refusal is drawn in the server's words, with the sign-in that comes back to
 * the member's page of it.
 */
final readonly class ShowPublicCourse
{
    /** The title of the card that asks for a date. */
    public const string ASK = 'Request a date';

    /** The line under the title of the coming classes. */
    public const string PICK = 'Pick a day and register';

    /** What the ask's one button says. */
    public const string SIGN_IN = 'Sign in to ask';

    /** What a class of a course for members offers a visitor in place of Register. */
    public const string SIGN_IN_TO_REGISTER = 'Sign in';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  UrlGenerator  $urls  The frontend's addresses.
     * @param  OrganizationTime  $organization  The organization's name and time zone.
     * @param  ClockInterface  $clock  Today.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     */
    public function __construct(
        private ApiPool $pool,
        private Factory $views,
        private SignedInSession $session,
        private UrlGenerator $urls,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The page, or the member's page of the course for a person signed in.
     *
     * @param  string  $courseId  The course's id, from the path.
     *
     * @throws NotFoundHttpException When the API answers that there is no such course.
     */
    public function __invoke(string $courseId): Response|RedirectResponse
    {
        $members = $this->urls->route('portal.classes.course', ['courseId' => $courseId], false);
        if ($this->session->isSignedIn()) {
            return new RedirectResponse($members, 303);
        }
        $asked = $this->pool->readCourse($courseId);
        $listed = $this->pool->listEvents(state: 'published', courseId: $courseId, coming: true, limit: CalendarFeed::PAGE);
        $this->pool->send();
        $course = $asked->answer();
        $page = ['organizationName' => $this->organization->name(), 'signInReturnTo' => $members, 'back' => $this->urls->route('public.classes')];
        if ($course instanceof Refusal) {
            $shown = $this->refusals->forPerson($course, 'readCourse');
            if ($shown->knownCode() === RefusalCode::NotFound) {
                throw new NotFoundHttpException;
            }

            return new Response($this->views->make('public.classes.refused', [...$page, 'refusal' => $shown])->render(), AdminResponses::statusOf($shown));
        }
        $classes = $listed->answer();
        $first = $course->categories[0]->name ?? null;
        $members = $course->whoCanCome->audience === EventAudience::Members;
        $lines = $classes instanceof CalendarEventList ? $this->lines($classes, $members) : [];
        $prices = $members ? PublicCourseCard::membersPrices($course->pricingLevels) : PublicCourseCard::prices($course->pricingLevels);
        $who = ClassRequestWords::whoCanCome($course->whoCanCome);
        if ($members) {
            $who = [PublicCourseCard::MEMBERS, ...array_values(array_filter($who, static fn (string $words): bool => $words !== ClassRequestWords::FOR_MEMBERS))];
        }

        return new Response($this->views->make('public.classes.course', [
            ...$page,
            'course' => $course,
            'mark' => $first ?? CourseCard::CLASS_MARK,
            'who' => $who,
            'picture' => $course->picture,
            'text' => VersionBody::description($course->description),
            'facts' => self::getDetails($course),
            'price' => $prices['price'],
            'otherPrice' => $prices['otherPrice'],
            'classes' => $lines,
            'classesUnavailable' => ! $classes instanceof CalendarEventList,
            'askVariant' => $lines === [] ? ButtonVariant::Primary : ButtonVariant::Secondary,
            'signIn' => $this->urls->route('signIn.start'),
            'gallery' => CourseGallery::items($course, fn (string $pictureId): string => $this->urls->route('public.classes.picture', ['courseId' => $course->id, 'classReviewPictureId' => $pictureId]), $this->organization->zone()),
        ])->render(), 200, ['Cache-Control' => 'max-age=60, private']);
    }

    /**
     * Each coming class as the calendar draws its line, the soonest first, as a row of the side.
     *
     * @param  CalendarEventList  $classes  The classes, as listEvents answers them, the soonest first.
     * @param  bool  $members  Whether the course is for members, whose rows offer Sign in in place of Register.
     * @return list<array{starts: \DateTimeImmutable, seatsWords: ?string, seats: CalendarSeats, href: string, signIn: bool}>
     */
    private function lines(CalendarEventList $classes, bool $members): array
    {
        $zone = $this->organization->zone();
        $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone);
        $span = CalendarSpan::of(CalendarQuery::fromQuery([]), $today);
        $lines = [];
        foreach ($classes->items as $class) {
            $line = CalendarLines::line($class, $this->urls->route('events.event', ['eventId' => $class->id]), $zone, $span);
            if ($line instanceof CalendarEvent) {
                $lines[] = ['starts' => $line->starts, 'seatsWords' => $line->seatsWords, 'seats' => $line->seats, 'href' => $members ? $this->signInTo($class->id) : $line->href, 'signIn' => $members];
            }
        }

        return $lines;
    }

    /**
     * Signing in, which comes back to a class's own page.
     *
     * @param  string  $eventId  The class's id.
     */
    private function signInTo(string $eventId): string
    {
        return $this->urls->route('signIn.start', ['returnTo' => $this->urls->route('events.event', ['eventId' => $eventId], false)]);
    }

    /**
     * The facts under the picture, each with something to say: Length, Who can come, Price and Member price;
     * no Price for a course for members, since no visitor pays it.
     *
     * @param  Course  $course  The course.
     * @return list<array{label: string, value: string|list<string>}>
     */
    private static function getDetails(Course $course): array
    {
        $levels = $course->pricingLevels;
        $who = ClassRequestWords::whoCanCome($course->whoCanCome);
        $members = $course->whoCanCome->audience === EventAudience::Members;

        return array_values(array_filter([
            $course->lengthSeconds === null ? null : ['label' => 'Length', 'value' => CourseWords::length($course->lengthSeconds)],
            $who === [] ? null : ['label' => 'Who can come', 'value' => $who],
            $members || ($levels[0] ?? null)?->nonmemberPrice === null ? null : ['label' => 'Price', 'value' => CourseWords::across($levels, 'nonmemberPrice')],
            ($levels[0] ?? null)?->memberPrice === null ? null : ['label' => 'Member price', 'value' => CourseWords::across($levels, 'memberPrice')],
        ]));
    }
}
