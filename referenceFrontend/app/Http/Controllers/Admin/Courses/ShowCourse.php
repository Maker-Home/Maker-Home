<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Courses;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\ClassDemand\ClassDemandTabs;
use App\Http\Controllers\Admin\ClassDemand\ExpiringDemand;
use App\Http\Controllers\Admin\Documents\CarriedDocuments;
use App\Http\Controllers\Admin\Events\EventAccessChoices;
use App\Http\Controllers\Admin\InstructorPay\InstructorPayGroup;
use App\Http\Controllers\Admin\Store\ListedItemsChoice;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Events\EditableFieldChoices;
use App\Services\Admin\Events\EventChoices;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Events\EventStates;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin/courses/{courseId}`: one course (docs/design.md EVT-1, EVT-5, AGE-4, R570, readCourse),
 * retired or not, drawn as its form: the page is the course's one Edit, every field of it filled in as
 * the course has it now, and its save (`PATCH`, {@see ChangeCourse}) sends only what was typed otherwise
 * ({@see CourseInput::toChange()}). Its head stays in view as the page scrolls (<x-record-head>): the way
 * back to the list and stepping through it ({@see Stepping}), the course's name, Delete
 * (`retireCourse`, behind a box that asks first, not drawn for a retired course), Save, and the links to
 * its six sections. The fields are those the Edit form held: its name, description, categories and
 * picture ({@see CoursePictureInput}); who can come, what a person must hold to register and whether
 * agreements are required; its pricing levels, the time for changing one, the materials fee kept, the
 * tax classes of its lines ({@see CourseTaxClasses}), its duration and seats; what it grants and the
 * doors and tools a class's registrations open ({@see EventAccessChoices}); its roster type, scope and
 * the fields its instructors can edit; the documents it carries ({@see CarriedDocuments}, CNT-7) and the
 * Store items it lists ({@see ListedItemsChoice}, EVT-45); and how its instructors are paid
 * ({@see InstructorPayGroup}, INS-3) where readCourse gives the arrangement. Its prices are typed in the
 * organization's currency, and the form carries the course's version tag as this view read it
 * ({@see RecordTags}), which the save sends back. Its own fields, documents and picture are drawn disabled
 * with the kit's sentence for a person who may not manage courses, and the pay for one who may not set it;
 * for a person who may do neither the page draws no Save and says why ({@see NoPermission}). After a later
 * call of the save was refused, the page says that the other changes were saved ({@see SeveralCallSave}).
 *
 * Under the form stand the cards that are records of their own, which act in place apart from Save:
 * its coming classes, each a link to its page (listEvents for the course, from today), for a person who
 * holds what readEventNeighbors asks, which listEvents asks to answer every state, and, on a course not
 * retired, Schedule a class, drawn disabled for one who may not call `createEvent`; its demand, where the
 * API gives it; its instructors ({@see CourseInstructorCard}), each added and removed one at a time, an add
 * granting a certification and asking a reauthentication; and the directory syncs of the people who
 * completed it ({@see CourseDirectorySyncCard}). A notice stays where the course was just created and its
 * picture refused ({@see CoursePictureInput::notSaved()}), and another where a tax class of its lines was
 * refused ({@see CourseTaxClasses::notSaved()}).
 * It opens only for a person whose role reads every course ({@see AdminAnswers::unlessRoleGives()}).
 */
final readonly class ShowCourse
{
    /** The most coming classes the page lists. */
    public const int MOST_CLASSES = 20;

    /** The parts the save and Delete redraw (public/assets/parts.js): the head, and everything under it, the form among it. */
    public const string WHOLE = 'courseHead courseBody';

    /** The parts a row's Mark active, Mark not active and Remove redraw: the instructors, and the head, which says where the course needs more of them. */
    public const string INSTRUCTORS = 'instructorsList courseHead';

    /** The id of the course's form, which Save in the head sends. */
    public const string FORM_ID = 'courseForm';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     * @param  OrganizationTime  $organization  Today, where the organization is, and its currency.
     * @param  ClockInterface  $clock  Now.
     * @param  RefusalsForPeople  $refusals  The list's refusal, as the page shows it.
     * @param  CourseInstructorCard  $instructors  The Instructors card.
     * @param  CourseDirectorySyncCard  $channel  The Synced course directory card.
     * @param  ExpiringDemand  $expiring  Whether the Demand card draws the expiring holders.
     * @param  UrlGenerator  $urls  The tabs of Class demand the Demand card leads to, and the list.
     * @param  EventChoices  $choices  The categories and the certifications to tick, and the roster types to choose among.
     * @param  AdminFeedback  $feedback  What the page says of a new course's picture or tax class refused, and whether the other changes were saved before a later call was refused.
     * @param  EditableFieldChoices  $editableFields  The fields its instructors can be let edit.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  EventAccessChoices  $accessChoices  The areas and tools a class's registrations may open.
     * @param  CourseTaxClasses  $taxClasses  The tax classes the lines of every class of it are offered.
     * @param  CarriedDocuments  $documents  The documents it may carry.
     * @param  InstructorPayGroup  $pay  Its group Instructor pay.
     * @param  ListedItemsChoice  $items  The Store items it may list.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private RefusalsForPeople $refusals,
        private CourseInstructorCard $instructors,
        private CourseDirectorySyncCard $channel,
        private ExpiringDemand $expiring,
        private UrlGenerator $urls,
        private EventChoices $choices,
        private AdminFeedback $feedback,
        private EditableFieldChoices $editableFields,
        private Stepping $stepping,
        private EventAccessChoices $accessChoices,
        private CourseTaxClasses $taxClasses,
        private CarriedDocuments $documents,
        private InstructorPayGroup $pay,
        private ListedItemsChoice $items,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the Instructors card's cursor and the list's address in its query, and what the last sending of the form left.
     * @param  string  $courseId  The course's id, from the path.
     */
    public function __invoke(Request $request, string $courseId): Response
    {
        $unopened = $this->pages->unlessRoleGives('readCourse', 'Course');
        if ($unopened !== null) {
            return $unopened;
        }
        $this->access->token();
        $course = $this->pool->readCourse($courseId)->answer();
        if ($course instanceof Refusal) {
            return $this->pages->refusedPage($course, 'readCourse', 'Course');
        }

        // Once the course is given, its cards and everything its form offers, together.
        $instructorsCursor = FormInput::query($request, CourseInstructorCard::CURSOR);
        $askedInstructors = $this->instructors->ask($courseId, $instructorsCursor);
        $askedChannel = $this->channel->ask($courseId);
        $askedCategories = $this->pool->listEventCategories(limit: EventChoices::MOST);
        $askedCertifications = $this->access->mayCall('listCertifications') ? $this->pool->listCertifications(limit: EventChoices::MOST) : null;
        $askedRosterTypes = $this->pool->listRosterTypes();
        $askedFields = $this->editableFields->ask();
        $askedAreas = $this->accessChoices->askAreas($this->pool);
        $askedTools = $this->accessChoices->askTools($this->pool);
        $askedTaxTable = $this->access->mayCall('readTaxTable') ? $this->pool->readTaxTable() : null;
        $askedDocuments = $this->documents->askFirstPage();
        $askedItems = $this->items->askFirstPage($this->pool);
        $classes = null;
        if ($this->access->mayCall('readEventNeighbors')) {
            $today = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->organization->zone())->format('Y-m-d');
            $unlisted = $this->pages->unlessRoleRefusal('readEventNeighbors');
            $listed = $unlisted ?? $this->pool->listEvents(from: $today, state: EventStates::every(), courseId: $courseId, limit: self::MOST_CLASSES)->answer();
            $classes = match (true) {
                $listed instanceof ShownRefusal => $listed,
                $listed instanceof Refusal => $this->refusals->forPerson($listed, 'listEvents'),
                default => $listed->items,
            };
        }
        $pay = $this->pay->ofCourse($course);

        return new Response($this->views->make('admin.courses.show', [
            'course' => $course,
            'steps' => $this->stepping->steps($request, CourseList::ROUTE, CourseList::OPERATION, $courseId, 'admin.courses.show', 'courseId') ?? Steps::backAlone($this->urls->route(CourseList::ROUTE), 'the list'),
            'saveWhyOff' => $this->access->mayCall('changeCourse') || ($pay !== null && $pay['whyOff'] === null) ? null : NoPermission::WORDS,
            'pictureNotSaved' => CoursePictureInput::notSaved($this->feedback),
            'taxClassesNotSaved' => CourseTaxClasses::notSaved($this->feedback),
            'classes' => $classes,
            'instructors' => $this->instructors->of($courseId, $instructorsCursor, $askedInstructors),
            'viewerId' => $this->access->id(),
            'channel' => $this->channel->of($courseId, $askedChannel),
            'requestsLink' => $this->access->mayCall('listClassRequests') ? $this->urls->route('admin.classDemand.requests', ['courseId' => $course->id, ...ClassDemandTabs::openQuery()]) : null,
            'offersLink' => $this->access->mayCall('listTeachingOffers') ? $this->urls->route('admin.classDemand.offers', ['courseId' => $course->id, ...ClassDemandTabs::openQuery()]) : null,
            'expiring' => $course->demand !== null && $this->expiring->shown([$course->demand]),
            'currency' => $this->organization->organization()->currency ?? '',
            'categories' => $this->choices->categoriesOf($askedCategories->answer()),
            'certifications' => $askedCertifications === null ? null : $this->choices->certifications($askedCertifications),
            'mayGrant' => $this->access->mayCall('changeCertification'),
            'rosterTypes' => $this->choices->rosterTypes($askedRosterTypes),
            'mayManage' => $this->access->mayCall('changeCourse'),
            'editableFields' => $this->editableFields->offered($askedFields),
            'accessChoices' => $this->accessChoices->aroundAnswered($course->access, $course->lengthSeconds, $askedAreas?->answer(), $askedTools?->answer()),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'taxChoices' => $this->taxClasses->choicesAnswered($askedTaxTable?->answer()),
            'documentRows' => $this->documents->rows($course->documents, $request, $askedDocuments),
            'documentsCarried' => CarriedDocuments::carried($course->documents),
            'itemRows' => $this->items->rowsAnswered($course->itemIds, $request, $askedItems?->answer()),
            'itemsListed' => ListedItemsChoice::listed($course->itemIds),
            'itemsWhyOff' => $this->items->mayChoose() ? null : NoPermission::WORDS,
            'pay' => $pay,
            'etag' => RecordTags::forForm($request, CreateCourse::FORM, $course->etag),
        ])->render());
    }
}
