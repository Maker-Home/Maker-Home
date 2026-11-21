<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\ClassRequest;
use App\ApiClient\Course;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\ClassRequestWords;
use App\Support\Portal\CourseCard;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/classes`: the courses the person can come to, and their requests for classes
 * (docs/design.md EVT-17, POR-8), in two columns. The main one holds a card for each course the server
 * lists, those with a class scheduled first and the soonest first, then the rest by name, each one link
 * to the course's page in the modal ({@see CourseCard}); with none, "No classes to show". The side holds "You're interested in", each open request of the person by its
 * course's name or the name typed for a suggestion, with the days and times in one line and Not
 * interested behind the kit's "are you sure" ({@see WithdrawClassRequest}), or "Nothing yet"; and "Suggest a class", which opens its
 * form ({@see ShowSuggestClass}). Both lists are read whole ({@see ClassesReader}). A refusal of either is
 * drawn in its place, in the server's words.
 *
 * Every press acts in place (public/assets/parts.js): Not interested, the course's page and Suggest a
 * class, each opened in the modal, redraw the two lists ({@see self::LISTS}).
 */
final readonly class ShowClasses
{
    /** The page's title, which is its entry in the member's menu. */
    public const string TITLE = 'Classes';

    /** The parts a request made or withdrawn redraws: "You're interested in", with its refusal, and the courses, whose cards say whether the person is interested. */
    public const string LISTS = 'classRequests classCourses';

    /**
     * @param  ClassesReader  $reader  The courses and the requests.
     * @param  PortalPerson  $person  Who is signed in.
     * @param  OrganizationTime  $organization  The time zone a day is shown in.
     * @param  RefusalsForPeople  $refusals  A refusal as the page shows it.
     * @param  UrlGenerator  $urls  Each course's page, and the forms.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ClassesReader $reader,
        private PortalPerson $person,
        private OrganizationTime $organization,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $zone = $this->organization->zone();
        $courses = $this->reader->courses();
        $token = $this->person->token();
        $requests = $token instanceof CurrentToken ? $this->reader->openRequests($token->personId) : ($token ?? PortalRefusals::unreadable());

        return new Response($this->views->make('portal.classes.index', [
            'cards' => is_array($courses) ? array_map(fn (Course $course): CourseCard => CourseCard::of($course, $this->urls->route('portal.classes.course', ['courseId' => $course->id]), $zone), self::scheduledFirst($courses)) : [],
            'coursesRefused' => $courses instanceof Refusal ? $this->refusals->forPerson($courses, 'listCourses') : null,
            'requests' => is_array($requests) ? array_map(fn (ClassRequest $request): array => [
                'id' => $request->id,
                'name' => $request->course !== null ? $request->course->name : ($request->suggestion !== null ? $request->suggestion->name : ''),
                'when' => ClassRequestWords::when($request->weekdays, $request->timesOfDay),
                'withdraw' => $this->urls->route('portal.classes.withdraw', ['classRequestId' => $request->id]),
                'etag' => $request->etag,
            ], $requests) : [],
            'requestsRefused' => $requests instanceof Refusal ? $this->refusals->forPerson($requests, $token instanceof CurrentToken ? 'listPersonClassRequests' : 'readCurrentToken') : null,
            'suggest' => $this->urls->route('portal.classes.suggest'),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }

    /**
     * The courses in the order the page draws them: those with a class scheduled first, the soonest
     * first, so a person new to the organization sees what they can sign up for before anything else; then
     * the courses with nothing scheduled. Otherwise each stays in the order the server listed it, by name.
     *
     * @param  list<Course>  $courses  The courses, as listed.
     * @return list<Course>
     */
    private static function scheduledFirst(array $courses): array
    {
        $scheduled = array_values(array_filter($courses, static fn (Course $course): bool => $course->nextClass !== null));
        $rest = array_values(array_filter($courses, static fn (Course $course): bool => $course->nextClass === null));
        usort($scheduled, static fn (Course $one, Course $other): int => ($one->nextClass?->startsAt?->getTimestamp() ?? PHP_INT_MAX) <=> ($other->nextClass?->startsAt?->getTimestamp() ?? PHP_INT_MAX));

        return [...$scheduled, ...$rest];
    }
}
