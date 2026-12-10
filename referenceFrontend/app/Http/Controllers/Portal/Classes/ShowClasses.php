<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\ClassRequest;
use App\ApiClient\Course;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Teaching\ChangeActive;
use App\Http\Controllers\Portal\Teaching\Pay\ShowPay;
use App\Http\Controllers\Portal\Teaching\ShowApplyToTeach;
use App\Http\Controllers\Portal\Teaching\ShowScheduleClass;
use App\Http\Controllers\Portal\Teaching\WithdrawInstructorApplication;
use App\Http\Controllers\Portal\Teaching\WithdrawTeachingOffer;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\TeachingBoard;
use App\Services\Portal\TeachingClasses;
use App\Services\Portal\TeachingWalkIns;
use App\Services\Tours\ToursTaken;
use App\Support\Admin\FormFaults;
use App\Support\Portal\ClassRequestWords;
use App\Support\Portal\CourseCard;
use App\Support\Portal\MessageThread;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\TaughtClass;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /portal/classes`: the courses the person can come to, their requests for classes, and what they
 * teach (docs/design.md EVT-17, POR-8, POR-12), for every person signed in.
 *
 * The courses and the side. The main column holds a card for each course the server lists, those with a
 * class scheduled first and the soonest first, then the rest by name, each one link to the course's page
 * in the modal ({@see CourseCard}); with none, "No classes to show". The side holds "You're interested
 * in", each open request of the person by its course's name or the name typed for a suggestion, with the
 * days and times in one line, Message the steward on a suggestion that names an area, with the number of
 * messages where there are some, which opens the thread in the modal ({@see ShowSuggestionMessages}), or is
 * drawn disabled with "This area has no steward yet." where the server says the person may not write, and Not
 * interested behind the kit's "are you sure" ({@see WithdrawClassRequest}), or "Nothing yet"; "Suggest a
 * class", which opens its form ({@see ShowSuggestClass}); and, where the person has an open application to
 * teach, "Your applications", each with Withdraw ({@see WithdrawInstructorApplication}). Both lists of
 * classes are read whole ({@see ClassesReader}). A refusal of a list is drawn in its place, in the server's
 * words.
 *
 * Teaching. An instructor is a person to whom the read of who is calling offers teaching
 * ({@see TeachingClasses::offered()}), or one whose list of courses holds any. For an instructor the
 * teaching stands first, under the heading Teaching: "Classes you teach", the classes they teach, today's
 * first, then by the next meeting ({@see TeachingClasses::classes()}), each one link to its roster, the
 * practice class (EVT-48, POR-21), which the server lists to a person to whom teaching is offered, drawn first,
 * or last and dimmed once the person did it; then the card
 * of {@see TeachingBoard} (CERT-11), "Courses you teach", each with Pause my teaching or Resume my teaching
 * ({@see ChangeActive}) and Edit the course, and under it each open offer of the person's to teach it with
 * Withdraw ({@see WithdrawTeachingOffer}, EVT-18). The courses and the side follow under the heading Courses, then "Courses that need teachers"
 * (EVT-41). A person who is not an instructor reads the courses and the side first, then, under the
 * heading Teaching, the organization's words about teaching where it wrote them and "Courses that need
 * teachers". The head offers every person Interested in teaching a course ({@see ShowApplyToTeach}),
 * where they apply to teach a course or offer to teach what needs a teacher (EVT-18, EVT-41); to
 * an instructor it offers Your pay first ({@see ShowPay}, INS-7), and to a person who may schedule a
 * class of a course they teach, Schedule a class ({@see ShowScheduleClass}, EVT-11).
 *
 * Whether the person did the practice class is what their app data holds ({@see ToursTaken::practiceDone()}),
 * and public/assets/portal/practice.js goes by the browser's own note beside it. Reading the page drops
 * the secret of an event walk-in code kept past the moment it runs out ({@see TeachingWalkIns::dropRunOut()}).
 *
 * Every press acts in place (public/assets/parts.js): Not interested, the course's page and Suggest a
 * class, each opened in the modal, redraw the two lists ({@see self::LISTS}); each press and form of
 * teaching redraws the parts of teaching ({@see self::BOARD}), with its refusal drawn in them.
 */
final readonly class ShowClasses
{
    /** The page's title, which is its entry in the member's menu. */
    public const string TITLE = 'Classes';

    /** The parts a request made or withdrawn redraws: "You're interested in", with its refusal, and the courses, whose cards say whether the person is interested. */
    public const string LISTS = 'classRequests classCourses';

    /** The parts each press and form of teaching redraws: the instructor's card, "Courses that need teachers", and "Your applications", each with its refusal. */
    public const string BOARD = 'teachingBoard teachingNeeded teachingApplications';

    /**
     * @param  ClassesReader  $reader  The courses and the requests.
     * @param  PortalPerson  $person  Who is signed in, and whether they teach or may schedule a class.
     * @param  OrganizationTime  $organization  The time zone a day is shown in.
     * @param  RefusalsForPeople  $refusals  A refusal as the page shows it.
     * @param  UrlGenerator  $urls  Each course's page, and the forms.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  TeachingClasses  $classes  The classes the person teaches.
     * @param  TeachingWalkIns  $walkIns  The event walk-in codes this person keeps.
     * @param  TeachingBoard  $board  The courses they teach with their open offers, the courses that need teachers, and their applications.
     */
    public function __construct(
        private ClassesReader $reader,
        private PortalPerson $person,
        private OrganizationTime $organization,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Session $session,
        private Factory $views,
        private TeachingClasses $classes,
        private TeachingWalkIns $walkIns,
        private TeachingBoard $board,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $this->walkIns->dropRunOut();
        // Who is calling, alone; then the board, the courses and the person's requests with the classes they teach, together.
        $token = $this->person->token();
        $this->board->ask();
        $askedCourses = $this->reader->askCourses();
        $askedRequests = $token instanceof CurrentToken ? $this->reader->askOpenRequests($token->person->id) : null;
        $taught = $this->classes->classes();
        $cards = $this->board->cards();
        $teacher = TeachingClasses::offered($this->person) || is_array($cards['courses']);
        $needed = $this->board->coursesNeedingTeachers();
        $applications = $this->board->applications();
        $faults = FormFaults::fromSession($this->session);

        $zone = $this->organization->zone();
        $courses = $this->reader->courses($askedCourses);
        $requests = $token instanceof CurrentToken ? $this->reader->openRequests($token->person->id, $askedRequests) : ($token ?? PortalRefusals::unreadable());

        return new Response($this->views->make('portal.classes.index', [
            'cards' => is_array($courses) ? array_map(fn (Course $course): CourseCard => CourseCard::of($course, $this->urls->route('portal.classes.course', ['courseId' => $course->id]), $zone), self::scheduledFirst($courses)) : [],
            'coursesRefused' => $courses instanceof Refusal ? $this->refusals->forPerson($courses, 'listCourses') : null,
            'requests' => is_array($requests) ? array_map(fn (ClassRequest $request): array => [
                'id' => $request->id,
                'name' => $request->course !== null ? $request->course->name : ($request->suggestion !== null ? $request->suggestion->name : ''),
                'when' => ClassRequestWords::when($request->weekdays, $request->timesOfDay),
                'withdraw' => $this->urls->route('portal.classes.withdraw', ['classRequestId' => $request->id]),
                'etag' => $request->etag,
                'message' => $request->suggestion?->area !== null ? [
                    'href' => $this->urls->route('portal.classes.suggestions.messages', ['classRequestId' => $request->id]),
                    'words' => MessageThread::stewardButton($request->messageCount),
                    'disabled' => $request->mayMessage ? null : MessageThread::NO_STEWARD,
                ] : null,
            ], $requests) : [],
            'requestsRefused' => $requests instanceof Refusal ? $this->refusals->forPerson($requests, $token instanceof CurrentToken ? 'listPersonClassRequests' : 'readCurrentToken') : null,
            'suggest' => $this->urls->route('portal.classes.suggest'),
            'faults' => $faults,
            'teacher' => $teacher,
            'classes' => is_array($taught) ? array_values(array_filter($taught, static fn (TaughtClass $class): bool => ! $class->practice)) : [],
            'classesRefused' => is_array($taught) ? null : $taught,
            'schedule' => TeachingClasses::schedules($this->person) ? $this->urls->route('portal.teaching.schedule') : null,
            'pay' => $teacher ? $this->urls->route('portal.teaching.pay') : null,
            'pressRefused' => $faults->refusalFor(WithdrawTeachingOffer::FORM) ?? $faults->refusalFor(ChangeActive::FORM),
            'applicationRefused' => $faults->refusalFor(WithdrawInstructorApplication::FORM),
            'about' => $teacher ? [] : $this->board->aboutTeaching(),
            'offersRefused' => $teacher ? $cards['offersRefused'] : null,
            'taught' => $teacher ? $cards['courses'] : null,
            'needed' => $needed,
            'applications' => $applications === [] ? null : $applications,
            'practice' => is_array($taught) ? array_values(array_filter($taught, static fn (TaughtClass $class): bool => $class->practice))[0] ?? null : null,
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
