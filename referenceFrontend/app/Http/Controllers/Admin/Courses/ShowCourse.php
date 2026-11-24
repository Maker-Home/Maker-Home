<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\ClassDemand\ExpiringDemand;
use App\Http\Controllers\Admin\InstructorPay\InstructorPayCard;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Events\EditableFieldChoices;
use App\Services\Admin\Events\EventChoices;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Events\EventStates;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use App\Support\Events\RosterTypeWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/courses/{courseId}`: one course (docs/design.md EVT-1, EVT-5, AGE-4, R570, readCourse),
 * retired or not, leading with what can be done to it, drawn disabled for a person who may not manage
 * courses: Edit, in a modal, and Retire, behind a box that asks first. It shows what it is and its rules, its categories, who
 * can come, whether agreements are required and its roster type, and its prices, materials fee, duration and seats, which every class of it
 * follows, a price not set told apart from zero. Its roster type is said by the name listRosterTypes
 * gives, read only where the course's type is declared, and by its key, with the sentence that its classes
 * use the standard roster, where it is not ({@see RosterTypeWords}). Under them stand its coming classes, each a link to its
 * page (listEvents for the course, from today), for a person who may see every event, and, on a
 * course not retired, Schedule a class, which opens the event form with the course chosen, drawn disabled
 * for one who may not manage events. Under its
 * certifications stand its instructors ({@see CourseInstructorCard}), then the directory syncs of the people who
 * completed it ({@see CourseDirectorySyncCard}), and, for a person who may read the pay of instructors, how they
 * are paid ({@see InstructorPayCard}). Its picture, which every class of it shows as its own, stands at
 * the head of its description, with a notice that stays where the course was just created and its
 * picture refused ({@see CoursePictureInput::notSaved()}), and another where a tax class of its lines was
 * refused ({@see CourseTaxClasses::notSaved()}).
 * It opens only for a person whose role reads every course ({@see AdminAnswers::unlessRoleGives()}).
 *
 * Edit holds every field of the course, its documents (CNT-7) and how its instructors are paid (INS-3)
 * among them; it is enabled for a person who may manage courses or set the pay, and its form draws disabled
 * what the person may not change. The forms that stay apart, and why: each instructor is a row added and
 * removed one at a time, and an add grants a certification and asks a reauthentication; a directory sync and
 * a class it schedules are other records; Delete is an act.
 */
final readonly class ShowCourse
{
    /** The most coming classes the page lists. */
    public const int MOST_CLASSES = 20;

    /** The parts Edit's save and Delete redraw (public/assets/parts.js): the head, with its line and its actions, and everything under it. */
    public const string WHOLE = 'courseHead courseBody';

    /** The parts a row's Mark active, Mark not active and Remove redraw: the instructors, and the head, which says where the course needs more of them. */
    public const string INSTRUCTORS = 'instructorsList courseHead';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     * @param  OrganizationTime  $organization  Today, where the organization is.
     * @param  ClockInterface  $clock  Now.
     * @param  RefusalsForPeople  $refusals  The list's refusal, as the page shows it.
     * @param  CourseInstructorCard  $instructors  The Instructors card.
     * @param  CourseDirectorySyncCard  $channel  The Synced course directory card.
     * @param  InstructorPayCard  $pay  The Instructor pay card.
     * @param  ExpiringDemand  $expiring  Whether the Demand card draws the expiring holders.
     * @param  UrlGenerator  $urls  The tabs of Class demand the Demand card leads to.
     * @param  EventChoices  $choices  The roster types, for the name of the course's.
     * @param  AdminFeedback  $feedback  What the page says of a new course's picture or tax class refused.
     * @param  EditableFieldChoices  $editableFields  The names of the fields its instructors can edit.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private RefusalsForPeople $refusals,
        private CourseInstructorCard $instructors,
        private CourseDirectorySyncCard $channel,
        private InstructorPayCard $pay,
        private ExpiringDemand $expiring,
        private UrlGenerator $urls,
        private EventChoices $choices,
        private AdminFeedback $feedback,
        private EditableFieldChoices $editableFields,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the Instructors card's cursor in its query.
     * @param  string  $courseId  The course's id, from the path.
     */
    public function __invoke(Request $request, string $courseId): Response
    {
        $unopened = $this->pages->unlessRoleGives(PermissionKey::EventsCourseView, PermissionKey::EventsCourseMineView, 'Course');
        if ($unopened !== null) {
            return $unopened;
        }
        $course = $this->api->readCourse($courseId);
        if ($course instanceof Refusal) {
            return $this->pages->refusedPage($course, 'readCourse', 'Course');
        }

        $classes = null;
        if ($this->access->holds(PermissionKey::EventsEventViewAll)) {
            $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->organization->zone())->format('Y-m-d');
            $unlisted = $this->pages->unlessRoleRefusal(PermissionKey::EventsEventViewAll);
            $listed = $unlisted ?? $this->api->listEvents(from: $today, state: EventStates::every(), courseId: $courseId, limit: self::MOST_CLASSES);
            $classes = match (true) {
                $listed instanceof ShownRefusal => $listed,
                $listed instanceof Refusal => $this->refusals->forPerson($listed, 'listEvents'),
                default => $listed->items,
            };
        }

        return new Response($this->views->make('admin.courses.show', [
            'course' => $course,
            'mayManage' => $this->access->holds(PermissionKey::EventsCourseManage),
            'editEnabled' => $this->access->holds(PermissionKey::EventsCourseManage) || ($course->payArrangement !== null && $this->access->holds(PermissionKey::MoneyPayArrangementSet)),
            'pictureNotSaved' => CoursePictureInput::notSaved($this->feedback),
            'taxClassesNotSaved' => CourseTaxClasses::notSaved($this->feedback),
            'classes' => $classes,
            'instructors' => $this->instructors->of($courseId, FormInput::query($request, CourseInstructorCard::CURSOR)),
            'channel' => $this->channel->of($courseId),
            'pay' => $this->pay->ofCourse($course),
            'maySchedule' => $this->access->holds(PermissionKey::EventsEventManage),
            'requestsLink' => $this->access->holds(PermissionKey::EventsClassRequestView, PermissionKey::EventsClassRequestMineView) ? $this->urls->route('admin.classDemand.requests', ['courseId' => $course->id]) : null,
            'offersLink' => $this->access->holds(PermissionKey::EventsTeachingOfferView, PermissionKey::EventsTeachingOfferMineView) ? $this->urls->route('admin.classDemand.offers', ['courseId' => $course->id]) : null,
            'expiring' => $course->demand !== null && $this->expiring->shown([$course->demand]),
            'roster' => $course->rosterTypeDeclared
                ? RosterTypeWords::line(RosterTypeWords::name($course->rosterType, $this->choices->rosterTypes()) ?? $course->rosterType)
                : RosterTypeWords::notInstalled($course->rosterType),
            'editableFields' => $this->editableFields->listed($course->instructorEditableFields),
        ])->render());
    }
}
