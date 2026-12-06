<?php

declare(strict_types=1);

namespace App\Services\Portal;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\Course;
use App\ApiClient\CourseList;
use App\ApiClient\CurrentToken;
use App\ApiClient\InstructorApplication;
use App\ApiClient\InstructorApplicationList;
use App\ApiClient\InstructorApplicationStatus;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\TeachingOffer;
use App\ApiClient\TeachingOfferStatus;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Events\MeetingChoice;
use App\Support\Portal\CourseCard;
use App\Support\Portal\CourseNeedingTeachers;
use App\Support\Portal\OpenInstructorApplication;
use App\Support\Portal\TaughtClass;
use App\Support\Portal\TaughtCourse;
use App\Support\Portal\TeachingNeed;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Routing\UrlGenerator;
use Psr\Clock\ClockInterface;

/**
 * What the instructor's two cards on the page of classes read (docs/design.md POR-12, EVT-18, CERT-11):
 * the courses whose list of instructors the person is on (`listCourses` with their own id as
 * `instructorId`), and, where there is any, their open offers to teach (`listPersonTeachingOffers`) and
 * the coming classes with no instructor (`listEvents` with `needsTeacher`), today through
 * {@see TeachingClasses::DAYS} days ahead.
 *
 * - **Classes that need a teacher:** first each of those courses whose demand says it needs a teacher
 *   (the demand is given only while the person's second factor is live, and a course without it has no
 *   row), in the order the server lists them; then each coming class of one of those courses, by its
 *   first meeting. A row whose open offer the person made, matched by course for an offer with no class
 *   and by class for one with, offers Withdraw; any other offers Offer to teach.
 * - **Courses you teach:** each course, active or not.
 *
 * Neither card is drawn where the person is on no course's list, or who is calling cannot be read. A read
 * refused is the refusal of the card it feeds: that of the courses, of both.
 *
 * What every person reads there (EVT-41): the organization's own words about teaching (readOrganization's
 * `aboutTeaching`, read as every page reads the organization), the courses that need more instructors
 * (`listCourses` with `needsMoreInstructors`), each as {@see CourseNeedingTeachers} draws it,
 * and the person's open applications to teach (`listPersonInstructorApplications`). A refused read of
 * the courses or of the applications is the refusal of its card.
 */
#[Scoped]
final class TeachingBoard
{
    /** The most courses, and the most open offers, read. */
    public const int MOST = 100;

    /** @var ?PendingCall<CourseList> The courses the person teaches, asked; null until they are. */
    private ?PendingCall $askedCourses = null;

    /** @var ?PendingCall<CourseList> The courses needing more instructors, asked; null until they are. */
    private ?PendingCall $askedNeeding = null;

    /** @var ?PendingCall<InstructorApplicationList> The person's open applications, asked; null until they are. */
    private ?PendingCall $askedApplications = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  OrganizationTime  $organization  The time zone every time is shown in.
     * @param  ClockInterface  $clock  Today.
     * @param  RefusalsForPeople  $refusals  A refusal as a page shows it.
     * @param  UrlGenerator  $urls  The rows' forms and presses.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly PortalPerson $person,
        private readonly OrganizationTime $organization,
        private readonly ClockInterface $clock,
        private readonly RefusalsForPeople $refusals,
        private readonly UrlGenerator $urls,
    ) {}

    /**
     * Ask, in the request's pool and once, for what the board draws: the person's own courses, the courses
     * needing more instructors and the person's open applications, so a page sends them with its other reads.
     */
    public function ask(): void
    {
        $token = $this->person->token();
        if ($this->askedCourses !== null || ! $token instanceof CurrentToken) {
            return;
        }
        $this->askedCourses = $this->pool->listCourses(instructorId: $token->person->id, limit: self::MOST);
        $this->askedNeeding = $this->pool->listCourses(needsMoreInstructors: true, limit: self::MOST);
        $this->askedApplications = $this->pool->listPersonInstructorApplications($token->person->id, status: InstructorApplicationStatus::Open, limit: self::MOST);
    }

    /**
     * The two cards: each a list of rows, the refusal of its read, or null where it is not drawn.
     *
     * @return array{needs: list<TeachingNeed>|ShownRefusal|null, courses: list<TaughtCourse>|ShownRefusal|null}
     */
    public function cards(): array
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return ['needs' => null, 'courses' => null];
        }
        $courses = ($this->askedCourses ?? $this->pool->listCourses(instructorId: $token->person->id, limit: self::MOST))->answer();
        if ($courses instanceof Refusal) {
            $refused = $this->refusals->forPerson($courses, 'listCourses');

            return ['needs' => $refused, 'courses' => $refused];
        }
        if ($courses->items === []) {
            return ['needs' => null, 'courses' => null];
        }

        return ['needs' => $this->needs($token, $courses->items), 'courses' => $this->taught($courses->items)];
    }

    /**
     * The lines of the organization's words about teaching, as it wrote them; empty while none are
     * written or the organization cannot be read.
     *
     * @return list<string>
     */
    public function aboutTeaching(): array
    {
        $about = $this->organization->organization()?->aboutTeaching;

        return $about === null || trim($about) === '' ? [] : explode("\n", str_replace(["\r\n", "\r"], "\n", rtrim($about, "\r\n")));
    }

    /**
     * The cards of "Courses that need teachers", in the order listed, a course the person teaches
     * actively left out; the refusal of its read; or null where who is calling cannot be read.
     *
     * @return list<CourseNeedingTeachers>|ShownRefusal|null
     */
    public function coursesNeedingTeachers(): array|ShownRefusal|null
    {
        if (! $this->person->token() instanceof CurrentToken) {
            return null;
        }
        $courses = ($this->askedNeeding ?? $this->pool->listCourses(needsMoreInstructors: true, limit: self::MOST))->answer();
        if ($courses instanceof Refusal) {
            return $this->refusals->forPerson($courses, 'listCourses');
        }
        $cards = [];
        foreach ($courses->items as $course) {
            $card = CourseNeedingTeachers::of(
                $course,
                $this->urls->route('portal.teaching.courses.instructor', ['courseId' => $course->id]),
            );
            if ($card !== null) {
                $cards[] = $card;
            }
        }

        return $cards;
    }

    /**
     * The rows of "Your applications": the person's open applications to teach; the refusal of its read;
     * or null where who is calling cannot be read.
     *
     * @return list<OpenInstructorApplication>|ShownRefusal|null
     */
    public function applications(): array|ShownRefusal|null
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return null;
        }
        $applications = ($this->askedApplications ?? $this->pool->listPersonInstructorApplications($token->person->id, status: InstructorApplicationStatus::Open, limit: self::MOST))->answer();
        if ($applications instanceof Refusal) {
            return $this->refusals->forPerson($applications, 'listPersonInstructorApplications');
        }
        $zone = $this->organization->zone();

        return array_values(array_map(fn (InstructorApplication $application): OpenInstructorApplication => new OpenInstructorApplication(
            $application->course->name,
            $application->note,
            $application->createdAt->setTimezone($zone)->format(CourseCard::DAY),
            $this->urls->route('portal.teaching.applications.withdraw', ['instructorApplicationId' => $application->id]),
            $application->id,
            $application->etag,
        ), array_filter($applications->items, static fn (InstructorApplication $application): bool => $application->status === InstructorApplicationStatus::Open)));
    }

    /**
     * The rows of Classes that need a teacher.
     *
     * @param  CurrentToken  $token  Who is calling.
     * @param  list<Course>  $courses  The courses the person is an instructor of.
     * @return list<TeachingNeed>|ShownRefusal
     */
    private function needs(CurrentToken $token, array $courses): array|ShownRefusal
    {
        $offers = $this->pool->listPersonTeachingOffers($token->person->id, status: TeachingOfferStatus::Open, limit: self::MOST)->answer();
        if ($offers instanceof Refusal) {
            return $this->refusals->forPerson($offers, 'listPersonTeachingOffers');
        }
        $zone = $this->organization->zone();
        $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone);
        $classes = $this->pool->listEvents($today->format('Y-m-d'), $today->modify('+'.TeachingClasses::DAYS.' days')->format('Y-m-d'), needsTeacher: true, limit: TeachingClasses::MOST)->answer();
        if ($classes instanceof Refusal) {
            return $this->refusals->forPerson($classes, 'listEvents');
        }
        $rows = [];
        foreach ($courses as $course) {
            if ($course->demand?->needsTeacher === true) {
                $total = $course->demand->total;
                $offer = self::openOffer($offers->items, static fn (TeachingOffer $one): bool => $one->event === null && $one->course->id === $course->id);
                $rows[] = $this->row($course->name, true, $total.($total === 1 ? ' person wants it' : ' people want it'), $offer, ['courseId' => $course->id]);
            }
        }
        $courseIds = array_map(static fn (Course $course): string => $course->id, $courses);
        $coming = [];
        foreach ($classes->items as $event) {
            $first = MeetingChoice::ordered($event->meetings)[0] ?? null;
            if ($first === null || $event->course === null || ! in_array($event->course->id, $courseIds, true)) {
                continue;
            }
            $coming[] = [$first->startsAt->getTimestamp(), $event, $first->startsAt->setTimezone($zone)->format('D j F, g:i a')];
        }
        usort($coming, static fn (array $one, array $other): int => $one[0] <=> $other[0]);
        foreach ($coming as [, $event, $when]) {
            $offer = self::openOffer($offers->items, static fn (TeachingOffer $one): bool => $one->event?->id === $event->id);
            $rows[] = $this->row($event->title, false, self::whenAndWhere($event, $when), $offer, ['eventId' => $event->id]);
        }

        return $rows;
    }

    /**
     * One row, offering Withdraw where the person's offer is open and Offer to teach where none is.
     *
     * @param  string  $title  The course's name or the class's title.
     * @param  bool  $requested  Whether it is a course.
     * @param  string  $line  What the row says under the title.
     * @param  ?TeachingOffer  $offer  The person's open offer for it; null for none.
     * @param  array{courseId: string}|array{eventId: string}  $for  What the form Offer to teach is for.
     */
    private function row(string $title, bool $requested, string $line, ?TeachingOffer $offer, array $for): TeachingNeed
    {
        return new TeachingNeed(
            $title,
            $requested,
            $line,
            $offer === null ? $this->urls->route('portal.teaching.offers.new', $for) : null,
            $offer === null ? null : $this->urls->route('portal.teaching.offers.withdraw', ['teachingOfferId' => $offer->id]),
            $offer->id ?? '',
            $offer->etag ?? '',
        );
    }

    /**
     * When and where a class is, as the Classes card writes them.
     *
     * @param  CalendarEvent  $event  The class.
     * @param  string  $when  When its first meeting starts, in words.
     */
    private static function whenAndWhere(CalendarEvent $event, string $when): string
    {
        return (new TaughtClass($event->id, $event->title, '', $when, TeachingClasses::where($event), null, false))->whenAndWhere();
    }

    /**
     * The first open offer that is for this row.
     *
     * @param  list<TeachingOffer>  $offers  The person's open offers.
     * @param  \Closure(TeachingOffer): bool  $isFor  Whether an offer is for the row.
     */
    private static function openOffer(array $offers, \Closure $isFor): ?TeachingOffer
    {
        foreach ($offers as $offer) {
            if ($offer->status === TeachingOfferStatus::Open && $isFor($offer)) {
                return $offer;
            }
        }

        return null;
    }

    /**
     * The rows of Courses you teach.
     *
     * @param  list<Course>  $courses  The courses the person is an instructor of.
     * @return list<TaughtCourse>
     */
    private function taught(array $courses): array
    {
        return array_map(fn (Course $course): TaughtCourse => new TaughtCourse(
            $course->name,
            $course->yours?->instructor?->active === true,
            $this->urls->route('portal.teaching.courses.instructor', ['courseId' => $course->id]),
            $this->urls->route('portal.teaching.courses.text', ['courseId' => $course->id]),
            $course->yours?->instructor !== null,
            $this->urls->route('portal.classes.course', ['courseId' => $course->id]),
        ), $courses);
    }
}
