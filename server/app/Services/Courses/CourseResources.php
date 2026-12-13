<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\Authorizer;
use App\Contracts\Events\CourseInstructorList;
use App\Contracts\Events\EventCategoryRepository;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Http\Resources\Calendar\CalendarNamed;
use App\Http\Resources\Courses\Course as CourseResource;
use App\Http\Resources\Courses\CoursePicture;
use App\Http\Resources\Courses\EditableField;
use App\Http\Resources\Courses\WhoCanCome;
use App\Http\Resources\Courses\WhoCanComeLine;
use App\Http\Resources\Events\PricingLevel;
use App\Http\Resources\Pricing\LineTypeTaxClass;
use App\Http\Resources\Reference;
use App\Models\Courses\Course;
use App\Models\Items\Item;
use App\Services\ClassDemand\ClassDemand;
use App\Services\ClassRequests\CourseAsks;
use App\Services\ClassRequests\LastClasses;
use App\Services\ClassRequests\NextClasses;
use App\Services\ClassReviews\ClassReviewResources;
use App\Services\Documents\AttachedDocumentResources;
use App\Services\Events\AgeLineCheck;
use App\Services\Events\EventAccessPlaces;
use App\Services\Events\PricingLevels;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\Items\ListedItems;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\Documents\MarkdownText;
use App\Support\Events\EventAccess;
use App\Support\Events\PricingLevelDetails;
use App\Support\Events\RosterTypes;
use App\Support\Files\PictureUrls;

/**
 * The answers of the courses operations: a course with its categories, and who can come with a line for
 * every age band as the bands are set now, a band with no line of its own reading alone, what its
 * classes' registrations open, and its certifications that the caller may see, the one its teachers hold
 * among them, its next class, and what it is to the caller's own person (EVT-17). A caller who holds
 * neither the permission to read nor to manage every course reads it as one who can come to it, and is
 * given what it grants and requires as a class of it names them to anyone (CERT-3, CERT-5). A page is read
 * together, one query for its lines, one for the fields each lets its instructors set, one for its categories, four for the places its classes open, two for
 * its certifications and two more for such a reader, two for its next classes, one for its last classes and a few for the caller's
 * requests, however many courses it holds. How many instructors each has is read only for a caller who
 * reads the instructors of every course: one statement for the holders of every course's certification
 * for its teachers, and whose mentions the caller is given, asked once for them all (CERT-11). The demand for each is worked out in one statement more, and
 * only for the courses the caller may be given it of: every one, to a caller who reads the demand for
 * every course, and those they teach to anyone else, which are read in one statement (EVT-20). How the
 * instructors of each are paid is read in one statement more (INS-3). Whether each needs more instructors
 * is worked out in one statement more, for every reader (EVT-41), and the courses on whose list of
 * instructors the caller's person is, with whether they are active for each, in two (CERT-11). Their open
 * instructor application for each, and whether they may apply, is read in two statements at most (EVT-41).
 * Their pictures are read in two statements more (EVT-38), and the documents each carries that the caller may
 * read in two more and one for each audience among them, every one to whoever manages courses (CNT-7, CNT-2).
 * Which of their lines are set apart in a tax class is read with their rows (PAY-67). To a caller nobody signed in, a
 * visitor, the fields that concern a course's instructors are left out, and a course of an audience they are
 * outside is answered short, as the calendar answers an event for members (POR-8, EVT-2).
 */
final readonly class CourseResources
{
    /**
     * @param  Courses  $courses  The lines set on each course.
     * @param  AgeLineCheck  $ageLines  A line for every band.
     * @param  EventCategoryRepository  $categories  The categories' names.
     * @param  EventAccessPlaces  $places  What each course's classes' registrations open, each place by its summary.
     * @param  CourseCertifications  $certifications  What each grants, refreshes and requires, and the certification it names for its teachers.
     * @param  NextClasses  $next  Each one's next class.
     * @param  LastClasses  $last  Each one's last class.
     * @param  CourseAsks  $asks  What each is to the caller's own person.
     * @param  Authorizer  $permissions  Whether the caller reads or manages every course, or reads the demand for every one.
     * @param  ClassDemand  $demand  The demand for each.
     * @param  CourseInstructorList  $instructors  The courses the caller teaches.
     * @param  PersonRepository  $people  The caller's person.
     * @param  PayArrangementReader  $pay  How the instructors of each are paid.
     * @param  InstructorNeeds  $needs  Whether each needs more instructors.
     * @param  CourseInstructorCheck  $listed  The courses on whose list of instructors the caller's person is, and whether they are active for each.
     * @param  RosterTypes  $rosterTypes  Whether each one's roster type is declared.
     * @param  CoursePictures  $pictures  Each one's picture.
     * @param  CourseEditableFields  $editable  The fields each lets its instructors set.
     * @param  AttachedDocumentResources  $documents  The documents each carries.
     * @param  CourseInstructors  $courseInstructors  How many instructors each has.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  PricingLevels  $levels  Each one's pricing levels.
     * @param  ListedItems  $items  The Store items each lists.
     * @param  PictureUrls  $addresses  The URL of each one's picture.
     * @param  ClassReviewResources  $reviews  The approved pictures of each one's classes' reviews.
     */
    public function __construct(
        private Courses $courses,
        private AgeLineCheck $ageLines,
        private EventCategoryRepository $categories,
        private EventAccessPlaces $places,
        private CourseCertifications $certifications,
        private NextClasses $next,
        private LastClasses $last,
        private CourseAsks $asks,
        private Authorizer $permissions,
        private ClassDemand $demand,
        private CourseInstructorList $instructors,
        private PersonRepository $people,
        private PayArrangementReader $pay,
        private InstructorNeeds $needs,
        private CourseInstructorCheck $listed,
        private RosterTypes $rosterTypes,
        private CoursePictures $pictures,
        private CourseEditableFields $editable,
        private AttachedDocumentResources $documents,
        private CourseInstructors $courseInstructors,
        private PersonMentions $mentions,
        private PricingLevels $levels,
        private ListedItems $items,
        private PictureUrls $addresses,
        private ClassReviewResources $reviews,
    ) {}

    /**
     * The answers for courses, in the order given.
     *
     * @param  list<Course>  $courses  The courses.
     * @param  Caller  $caller  Who is calling, who is given the certifications they may see and what each course is to their own person.
     * @param  list<EventAudience>  $shortFor  The audiences whose courses are answered short, to a caller nobody signed in who is outside them (EVT-2); none for any other caller.
     * @return list<CourseResource>
     */
    public function courses(array $courses, Caller $caller, array $shortFor = []): array
    {
        $certifications = $this->certifications->listsOf($courses, $caller);
        // A reader by the relationship is told what each grants and requires as a class of it names them to anyone.
        $keys = array_map(static fn (Course $course): int => $course->id, $courses);
        $everyCourse = $this->readsEveryCourse($caller);
        $visitor = $caller->signedInPersonId() === null && ! $everyCourse;
        $toAnyone = $everyCourse ? null : [$this->certifications->grantedOf($keys), $this->certifications->requiredOf($keys)];
        $lines = $this->courses->linesOf($courses);
        $editable = $this->editable->getListsByCourse($keys);
        $categoryKeys = $this->courses->categoryKeysOf($courses);
        $categories = $this->categories->getByKeys(array_values(array_unique(array_merge([], ...array_values($categoryKeys)))));
        $stored = $this->courses->accessOf($courses);
        $access = $this->places->getResources(array_map(static fn (Course $course): EventAccess => $stored[$course->id], $courses));
        $next = $this->next->of($courses);
        $last = $this->last->of($courses);
        // How many instructors each has counts only the people the caller may be shown by name, as the list of them does (CERT-11).
        $instructorsShown = $this->permissions->checkAllRecords($caller, Permission::EventsCourseInstructorView) === true;
        $instructorCounts = $instructorsShown ? $this->courseInstructors->countsOf($courses, fn (array $people): array => $this->mentions->givenAmong($people, $caller)) : [];
        $needsMore = $this->needs->of($courses);
        $yours = $this->asks->of($courses, $caller, $next, $this->instructing($courses, $caller));
        $taught = $this->demandShownFor($caller);
        $demand = $this->demand->of($taught === null ? $courses : array_values(array_filter($courses, static fn (Course $course): bool => in_array($course->id, $taught, true))));
        // What an instructor is paid is money's: a personal token its person narrowed shows it only where it was given money (API-18).
        $paysShown = TokenChoice::isGrantedInAreaOf($caller, Permission::MoneyPersonEarningView) && ($this->permissions->checkAllRecords($caller, Permission::MoneyPersonEarningView) === true
            || $this->permissions->checkAllRecords($caller, Permission::MoneyPayArrangementEdit) === true);
        $pay = $paysShown ? $this->pay->ofCourses($courses) : [];
        // Which lines are set apart is the tax table's, shown to a caller who reads or keeps it (PAY-67).
        $taxShown = $this->permissions->checkAllRecords($caller, Permission::MoneyTaxTableView) === true
            || $this->permissions->checkAllRecords($caller, Permission::MoneyTaxClassEdit) === true;
        $pictures = $this->pictures->of($keys);
        $reviewPictures = $this->reviews->ofCourses($courses);
        // A course's documents are those the caller may read; whoever manages courses sets the list, and is given it whole.
        $documents = $this->documents->ofCourses($keys, $caller, $this->permissions->checkAllRecords($caller, Permission::EventsCourseEdit) === true ? $keys : []);
        $levels = $this->levels->ofCourses($keys);
        $items = $this->items->ofCourses($keys);
        // A retired level is shown to whoever manages courses alone (EVT-43).
        $managed = $this->permissions->checkAllRecords($caller, Permission::EventsCourseEdit) === true;
        $resources = [];
        foreach ($courses as $index => $course) {
            $everyBand = [];
            foreach ($this->ageLines->forEveryBand($lines[$course->id]) as $bandLine) {
                $everyBand[] = WhoCanComeLine::of($bandLine['band'], $bandLine['line']);
            }
            $named = [];
            foreach ($categoryKeys[$course->id] ?? [] as $key) {
                if (isset($categories[$key])) {
                    $named[] = new CalendarNamed($categories[$key]->id, $categories[$key]->name);
                }
            }
            $picture = isset($pictures[$course->id]) ? CoursePicture::of($pictures[$course->id][0], $this->addresses->ofCoursePicture($course->publicId(), $pictures[$course->id][0]->publicId())) : null;
            if (in_array($course->audience, $shortFor, true)) {
                // To a caller nobody signed in, a course for members is its name, its categories, who can come and its picture (EVT-2).
                $resources[] = new CourseResource($course->publicId(), $course->name, false, $named, new WhoCanCome($course->audience, $everyBand), picture: $picture);

                continue;
            }
            // Its roster type, its roster scope and the fields its instructors set concern its instructors, and a visitor is given none of them.
            $signedIn = ! $visitor;
            // A course read while the migration that adds its roster type is pending is the standard roster's.
            $rosterType = $course->roster_type ?? RosterTypes::STANDARD;
            $resources[] = new CourseResource(
                $course->publicId(),
                $course->name,
                true,
                $named,
                new WhoCanCome($course->audience, $everyBand),
                description: $course->description,
                descriptionText: MarkdownText::plain($course->description),
                pricingLevels: array_map(static fn (PricingLevelDetails $level): PricingLevel => PricingLevel::of($level), array_values(array_filter($levels[$course->id], static fn (PricingLevelDetails $level): bool => $managed || ! $level->retired))),
                lengthSeconds: $course->length_seconds,
                seats: $course->seats,
                access: $access[$index],
                rosterType: $signedIn ? $rosterType : null,
                rosterTypeDeclared: $signedIn ? $this->rosterTypes->isDeclared($rosterType) : null,
                rosterScope: $signedIn ? $course->rosterScope() : null,
                instructorEditableFields: $signedIn ? array_map(EditableField::of(...), $editable[$course->id] ?? []) : null,
                grantedCertifications: array_map(Reference::of(...), $toAnyone === null ? $certifications[$course->id]['granted'] : $toAnyone[0][$course->id] ?? []),
                refreshedCertifications: array_map(Reference::of(...), $certifications[$course->id]['refreshed']),
                requiredCertifications: array_map(Reference::of(...), $toAnyone === null ? $certifications[$course->id]['required'] : $toAnyone[1][$course->id] ?? []),
                instructorCertification: $certifications[$course->id]['teachers'] === null ? null : Reference::of($certifications[$course->id]['teachers']),
                needsMoreInstructors: $needsMore[$course->id] ?? false,
                instructorCount: $instructorCounts[$course->id] ?? null,
                lastClass: $last[$course->id] ?? null,
                nextClass: $next[$course->id] ?? null,
                yours: $yours[$course->id] ?? null,
                demand: $demand[$course->id] ?? null,
                payArrangement: $pay[$course->id] ?? null,
                retiredAt: $course->retired_at,
                createdAt: $course->created_at,
                updatedAt: $course->updated_at,
                picture: $picture,
                documents: $documents[$course->id] ?? [],
                record: $everyCourse || $taught === null || $paysShown || $taxShown || $instructorsShown || in_array($course->id, $taught, true) ? $course : null,
                taxClasses: LineTypeTaxClass::setApart($levels[$course->id]),
                pricingLevelChangeHoursBefore: $course->pricing_level_change_hours_before,
                itemIds: array_map(static fn (Item $item): string => $item->public_id, $items[$course->id] ?? []),
                keepsMaterialsFee: $course->keeps_materials_fee,
                classReviewsAsked: $signedIn ? $course->class_reviews_asked : null,
                classReviewPictures: $reviewPictures[$course->id] ?? [],
                cancelHoursBefore: $course->cancel_hours_before,
                refundPercentAfter: $course->refund_percent_after,
                registrationClosesHoursBefore: $course->registration_closes_hours_before,
            );
        }

        return $resources;
    }

    /**
     * The answer for one course.
     *
     * @param  Course  $course  The course.
     * @param  Caller  $caller  Who is calling.
     */
    public function course(Course $course, Caller $caller): CourseResource
    {
        return $this->courses([$course], $caller)[0];
    }

    /**
     * Whether the caller reads every course as an admin does: holds the permission to read or to manage
     * every course, and not only the courses they can come to.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private function readsEveryCourse(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, Permission::EventsCourseView) === true
            || $this->permissions->checkAllRecords($caller, Permission::EventsCourseEdit) === true;
    }

    /**
     * The courses whose demand the caller may be given: null for every course, to a caller who reads the
     * demand for every one; otherwise the courses on whose list of instructors their person is, read in
     * one statement, so that the permission is asked of no other course.
     *
     * @param  Caller  $caller  Who is calling.
     * @return ?list<int> The courses' row keys.
     */
    private function demandShownFor(Caller $caller): ?array
    {
        if ($this->permissions->checkAllRecords($caller, Permission::EventsDemandView) === true) {
            return null;
        }
        $person = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        $taught = $person === null ? [] : $this->instructors->listSchedulableCourses($person->id);

        return $taught;
    }

    /**
     * The courses on whose list of instructors the caller's person is, retired ones included, each with
     * whether they are active for it, read in one statement after the person: none for a caller with no
     * person or no course.
     *
     * @param  list<Course>  $courses  The courses.
     * @param  Caller  $caller  Who is calling.
     * @return array<int, bool> By the courses' row keys.
     */
    private function instructing(array $courses, Caller $caller): array
    {
        $person = $caller->personId === null || $courses === [] ? null : $this->people->find($caller->personId->value);

        return $person === null ? [] : $this->listed->listedOnWithActive($person->id);
    }
}
