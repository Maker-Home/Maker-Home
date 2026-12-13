<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\ApiPool;
use App\ApiClient\ClassReviewSummary;
use App\ApiClient\Course;
use App\ApiClient\EventAudience;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\Relationship;
use App\Http\Controllers\Admin\Courses\CourseWords;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Classes\CourseGallery;
use App\Support\Portal\ClassRequestWords;
use App\Support\Portal\CourseCard;
use App\Support\Portal\VersionBody;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /portal/classes/{courseId}`: one course's page (docs/design.md EVT-17, POR-8), from readCourse,
 * drawn as one <x-feature::events.event-panel> with one side, which the modal shows over the page of classes and which
 * stands as a page of its own when opened by its address, with script off too.
 *
 * The top: the mark "Class", the name, the description as text, and the facts Length, Member price,
 * Price, Who can come and Next class, a link to that class's own page; a fact with nothing to say is not
 * drawn. The side, "I'm interested!", is one of four, by what the server's `yours` answers: the person
 * is interested, and it says "You're interested" with the days and times and Not interested
 * ({@see WithdrawClassRequest}); a class is coming, and it names its day with Details, to the class's page; the person may ask, and it is the form
 * ({@see RequestCourseClass}); or anything else that stops them, in the server's words, and nothing to
 * press. A person the server says is outside who the course is for (`yours.missing` with the code
 * `audienceExcludes`, which it gives a nonmember on a course for members, and anyone not a member where
 * only members may ask) sees the page whole, with "I'm interested!" drawn disabled in the server's words
 * (D312); on a course for members, with a class coming, its day and Register drawn disabled so, in place
 * of Details. What the last press did, or its refusal, is drawn at the top of the side. In the modal the page
 * draws the answers of its forms in itself; opened as a page of its own, each press redraws the side in
 * place ({@see self::SIDE}).
 *
 * Under the description, for a person the summary of the course's reviews is given to, as an instructor of
 * it or by a role that reads every course's (readCourseClassReviewSummary, EVT-47), the card Reviews
 * (portal.classes.reviews); a summary refused draws nothing.
 *
 * A course the server does not have is the not-found page; any other refusal, one that the person may not
 * view the course among them, is drawn in the server's words.
 */
final readonly class ShowCourse
{
    /** The side that offers the form. */
    public const string ASK = 'ask';

    /** The side of a person who has asked. */
    public const string ASKED = 'asked';

    /** The side of a course with a class coming. */
    public const string SCHEDULED = 'scheduled';

    /** The side that says what stops the person, in the server's words. */
    public const string STOPPED = 'stopped';

    /** The part a press of the side redraws (public/assets/parts.js): the side, with what the press did or its refusal. */
    public const string SIDE = 'courseAskSide';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $organization  The time zone a day is shown in.
     * @param  PortalResponses  $responses  The page when the course cannot be read.
     * @param  IdempotencyKeys  $keys  The key the form carries, so a second press asks once.
     * @param  UrlGenerator  $urls  The forms, the class's page and the way back.
     * @param  Session  $session  What the last press left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private OrganizationTime $organization,
        private PortalResponses $responses,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request.
     * @param  string  $courseId  The course's id, from the path.
     *
     * @throws NotFoundHttpException When the API answers that there is no such course.
     */
    public function __invoke(Request $request, string $courseId): Response
    {
        $this->access->token();
        $course = $this->pool->readCourse($courseId)->answer();
        if ($course instanceof Refusal) {
            if ($course->error->code === RefusalCode::NotFound->value) {
                throw new NotFoundHttpException;
            }

            return $this->responses->refusedPage($course, 'readCourse', ShowClasses::TITLE);
        }
        // The summary of its reviews is asked once the course says the person teaches it, or where their role reads every course's.
        $relationships = $course->yours?->instructor !== null ? [Relationship::CourseInstructor] : [];
        $summary = $this->access->mayCallAs('readCourseClassReviewSummary', $relationships) ? $this->pool->readCourseClassReviewSummary($course->id)->answer() : null;
        $zone = $this->organization->zone();
        $next = $course->nextClass;
        $yours = $course->yours;
        // The server says a person outside who the course is for may not ask, in its own words; the page draws the controls disabled with them.
        $excluded = $yours?->missing?->code === RefusalCode::AudienceExcludes->value;

        return new Response($this->views->make('portal.classes.course', [
            'course' => $course,
            'text' => VersionBody::description($course->description),
            'facts' => self::getDetails($course),
            'reviews' => $summary instanceof ClassReviewSummary ? $summary : null,
            'gallery' => CourseGallery::items($course, fn (string $pictureId): string => $this->urls->route('portal.classes.picture', ['courseId' => $course->id, 'classReviewPictureId' => $pictureId]), $zone),
            'nextClass' => $next === null ? null : [
                'day' => $next->startsAt === null ? $next->title : $next->startsAt->setTimezone($zone)->format(CourseCard::DAY),
                'href' => $this->urls->route('events.event', ['eventId' => $next->id]),
            ],
            'side' => match (true) {
                $yours?->classRequest !== null => self::ASKED,
                $next !== null => self::SCHEDULED,
                $yours !== null && $yours->mayRequest => self::ASK,
                default => self::STOPPED,
            },
            'asked' => $yours?->classRequest === null ? null : [
                'when' => ClassRequestWords::when($yours->classRequest->weekdays, $yours->classRequest->timesOfDay),
                'withdraw' => $this->urls->route('portal.classes.withdraw', ['classRequestId' => $yours->classRequest->id]),
                'etag' => $yours->classRequest->etag,
            ],
            'missing' => $yours?->missing?->words,
            'excluded' => $excluded,
            'cannotCome' => $excluded && $course->whoCanCome->audience === EventAudience::Members,
            'action' => $this->urls->route('portal.classes.request', ['courseId' => $course->id]),
            'back' => $this->urls->route('portal.classes'),
            'faults' => FormFaults::fromSession($this->session),
            'key' => $this->keys->forForm($request, RequestCourseClass::FORM),
        ])->render());
    }

    /**
     * The facts across the top, each with something to say: Length, Member price, Price and Who can come.
     * Next class, which is a link, is drawn after them.
     *
     * @param  Course  $course  The course.
     * @return list<array{label: string, value: string|list<string>}>
     */
    private static function getDetails(Course $course): array
    {
        $who = ClassRequestWords::whoCanCome($course->whoCanCome);

        return array_values(array_filter([
            $course->lengthSeconds === null ? null : ['label' => 'Length', 'value' => CourseWords::length($course->lengthSeconds)],
            ($course->pricingLevels[0] ?? null)?->memberPrice === null ? null : ['label' => 'Member price', 'value' => CourseWords::across($course->pricingLevels, 'memberPrice')],
            ($course->pricingLevels[0] ?? null)?->nonmemberPrice === null ? null : ['label' => 'Price', 'value' => CourseWords::across($course->pricingLevels, 'nonmemberPrice')],
            $who === [] ? null : ['label' => 'Who can come', 'value' => $who],
        ]));
    }
}
