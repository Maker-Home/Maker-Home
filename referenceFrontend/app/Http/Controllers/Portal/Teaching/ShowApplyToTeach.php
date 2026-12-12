<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiPool;
use App\ApiClient\Course;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\TeachingOffer;
use App\ApiClient\TeachingOfferStatus;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalResponses;
use App\Services\Portal\TeachingClasses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\TeachingChoice;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/teaching/applications/new`: Interested in teaching a course, from the head of Classes
 * (docs/design.md EVT-18, EVT-41, POR-12), a page of its own that opens in the modal, where a person
 * applies to teach a course or offers to teach what needs a teacher. It reads the courses not retired
 * (`listCourses`, every page up to {@see self::MOST_PAGES}), the coming classes with no instructor, today
 * through {@see TeachingClasses::DAYS} days ahead (`listEvents` with `needsTeacher`), and, for a person on
 * any course's list of instructors, their open offers (`listPersonTeachingOffers`), sent together.
 *
 * Course, a dropdown in two groups ({@see TeachingChoice}); a `courseId` in the query chooses that course's
 * line at the start. Dates you can teach, for a course the person offers to teach, and What you know about
 * it, required, then Send ({@see ApplyToTeach}). A refused read is the page's refusal. A refusal of Send
 * comes back at the top and at its field, in the server's words, what was chosen and typed kept. The form
 * carries its key, so a second press sends once.
 */
final readonly class ShowApplyToTeach
{
    /** The page's title, the words of the button that opens it. */
    public const string TITLE = 'Interested in teaching a course';

    /** The most courses read in one page. */
    public const int PAGE = 100;

    /** The most pages of courses read. */
    public const int MOST_PAGES = 10;

    /** The most open offers read. */
    public const int MOST_OFFERS = 100;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when a read is refused.
     * @param  IdempotencyKeys  $keys  The key the form carries.
     * @param  UrlGenerator  $urls  Where the form goes, and the way back.
     * @param  Session  $session  What the last sending of the form left.
     * @param  Factory  $views  Blade.
     * @param  OrganizationTime  $organization  Today, and the time zone a class's day is named in.
     * @param  ClockInterface  $clock  Now.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
        private OrganizationTime $organization,
        private ClockInterface $clock,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the query and what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $token = $this->access->token();
        $zone = $this->organization->zone();
        $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($zone);
        $askedClasses = $this->pool->listEvents($today->format('Y-m-d'), $today->modify('+'.TeachingClasses::DAYS.' days')->format('Y-m-d'), needsTeacher: true, limit: TeachingClasses::MOST);
        $courses = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->pool->listCourses(cursor: $cursor, limit: self::PAGE)->answer();
            if ($page instanceof Refusal) {
                return $this->responses->refusedPage($page, 'listCourses', self::TITLE);
            }
            array_push($courses, ...$page->items);
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);
        $classes = $askedClasses->answer();
        if ($classes instanceof Refusal) {
            return $this->responses->refusedPage($classes, 'listEvents', self::TITLE);
        }
        $offers = [];
        if ($token instanceof CurrentToken && array_filter($courses, static fn (Course $course): bool => $course->yours?->instructor !== null) !== []) {
            $listed = $this->pool->listPersonTeachingOffers($token->person->id, status: TeachingOfferStatus::Open, limit: self::MOST_OFFERS)->answer();
            if ($listed instanceof Refusal) {
                return $this->responses->refusedPage($listed, 'listPersonTeachingOffers', self::TITLE);
            }
            $offers = array_values(array_filter($listed->items, static fn (TeachingOffer $offer): bool => $offer->status === TeachingOfferStatus::Open));
        }
        $choices = TeachingChoice::choices($courses, $classes->items, $offers, $zone);
        $asked = $request->query('courseId');
        $lines = is_string($asked) ? [TeachingChoice::APPLY.'-'.$asked, TeachingChoice::OFFER_COURSE.'-'.$asked] : [];
        $chosen = array_values(array_filter($choices, static fn (TeachingChoice $choice): bool => in_array($choice->value, $lines, true)))[0]->value ?? '';

        return new Response($this->views->make('portal.teaching.applyToTeach', [
            'title' => self::TITLE,
            'choices' => $choices,
            'chosen' => $chosen,
            'faults' => FormFaults::fromSession($this->session),
            'form' => ApplyToTeach::FORM,
            'action' => $this->urls->route('portal.teaching.applications.send'),
            'back' => $this->urls->route('portal.classes'),
            'idempotencyKey' => $this->keys->forForm($request, ApplyToTeach::FORM),
        ])->render());
    }
}
