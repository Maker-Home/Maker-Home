<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEventList;
use App\ApiClient\Course;
use App\ApiClient\EventAudience;
use App\ApiClient\EventType;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Http\Controllers\Admin\Courses\CourseWords;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Calendar\CalendarFeed;
use App\Services\SignIn\SignedInSession;
use App\Support\Calendar\CalendarEvent;
use App\Support\Calendar\CalendarLines;
use App\Support\Calendar\CalendarQuery;
use App\Support\Calendar\CalendarSpan;
use App\Support\Portal\ClassRequestWords;
use App\Support\Portal\CourseCard;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /courses/{courseId}`: a course's page for a visitor (docs/design.md POR-8, EVT-17), from readCourse
 * and listEvents read in one round, with no token, drawn as one <x-event-panel> that public/assets/modal.js
 * shows over the Classes page when a card is pressed, and that stands as a page of its own when opened by
 * its address, with script off too.
 *
 * The top: its first category as the mark, or "Class"; its name; its picture where it has one; its
 * description as text; and the facts Length, Price, Member price and Who can come, a fact with nothing to
 * say not drawn. Then its coming classes for everyone, the soonest first, each its day and time, with the
 * seats as the calendar's line says them and Register, which opens the class's own page. Then the ask for a
 * date, "Ask for a date" with Sign in to ask, which signs the visitor in and comes back to the member's page
 * of the course, where they ask (EVT-17).
 *
 * A person signed in is sent on to the member's page of the course. A course the server does not have is
 * the not-found page; any other refusal, a course for members among them, is drawn in the server's words,
 * with the sign-in that comes back to the member's page of it.
 */
final readonly class ShowPublicCourse
{
    /** The title of the ask for a date. */
    public const string ASK = 'Ask for a date';

    /** What the ask's one button says. */
    public const string SIGN_IN = 'Sign in to ask';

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
        $listed = $this->pool->listEvents(state: 'published', audience: EventAudience::Everyone, type: EventType::ClassValue, courseId: $courseId, coming: true, limit: CalendarFeed::PAGE);
        $this->pool->send();
        $course = $asked->answer();
        $page = ['organizationName' => $this->organization->name(), 'signInReturnTo' => $members, 'back' => $this->urls->route('public.classes')];
        if ($course instanceof Refusal) {
            $shown = $this->refusals->forPerson($course, 'readCourse');
            if ($shown->knownCode() === RefusalCode::NotFound) {
                throw new NotFoundHttpException;
            }

            return new Response($this->views->make('public.classes.refused', [...$page, 'refusal' => $shown])->render(), AdminAnswers::statusOf($shown));
        }
        $classes = $listed->answer();
        $first = $course->categories[0]->name ?? null;

        return new Response($this->views->make('public.classes.course', [
            ...$page,
            'course' => $course,
            'mark' => $first ?? CourseCard::CLASS_MARK,
            'picture' => $course->picture === null ? null : ['path' => ShowCoursePicture::path($course->id, $course->picture->id), 'width' => $course->picture->width, 'height' => $course->picture->height],
            'text' => array_values(array_filter(array_map(trim(...), preg_split('/\R/', $course->description ?? '') ?: []), static fn (string $line): bool => $line !== '')),
            'facts' => self::facts($course),
            'classes' => $classes instanceof CalendarEventList ? $this->lines($classes) : [],
            'classesUnavailable' => ! $classes instanceof CalendarEventList,
            'signIn' => $this->urls->route('signIn.start'),
        ])->render(), 200, ['Cache-Control' => 'max-age=60, private']);
    }

    /**
     * Each coming class as the calendar draws its line, the soonest first.
     *
     * @param  CalendarEventList  $classes  The classes, as listEvents answers them, the soonest first.
     * @return list<CalendarEvent>
     */
    private function lines(CalendarEventList $classes): array
    {
        $zone = $this->organization->zone();
        $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone);
        $span = CalendarSpan::of(CalendarQuery::fromQuery([]), $today);
        $lines = [];
        foreach ($classes->items as $class) {
            $line = CalendarLines::line($class, $this->urls->route('events.event', ['eventId' => $class->id]), $zone, $span);
            if ($line instanceof CalendarEvent) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * The facts across the top, each with something to say: Length, Price, Member price and Who can come.
     *
     * @param  Course  $course  The course, answered whole.
     * @return list<array{label: string, value: string|list<string>}>
     */
    private static function facts(Course $course): array
    {
        $levels = $course->pricingLevels ?? [];
        $who = ClassRequestWords::whoCanCome($course->whoCanCome);

        return array_values(array_filter([
            $course->lengthSeconds === null ? null : ['label' => 'Length', 'value' => CourseWords::length($course->lengthSeconds)],
            ($levels[0] ?? null)?->nonmemberPrice === null ? null : ['label' => 'Price', 'value' => CourseWords::across($levels, 'nonmemberPrice')],
            ($levels[0] ?? null)?->memberPrice === null ? null : ['label' => 'Member price', 'value' => CourseWords::across($levels, 'memberPrice')],
            $who === [] ? null : ['label' => 'Who can come', 'value' => $who],
        ]));
    }
}
