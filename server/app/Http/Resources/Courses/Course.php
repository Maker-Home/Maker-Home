<?php

declare(strict_types=1);

namespace App\Http\Resources\Courses;

use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Catalogue\Permission;
use App\Enums\Courses\CourseInclude;
use App\Enums\Courses\RosterScope;
use App\Http\Resources\Calendar\CalendarNamed;
use App\Http\Resources\ClassRequests\ClassSummary;
use App\Http\Resources\ClassReviews\CourseClassReviewPicture;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\Events\EventAccess;
use App\Http\Resources\Events\PricingLevel;
use App\Http\Resources\InstructorPay\PayArrangement;
use App\Http\Resources\Pricing\LineTypeTaxClass;
use App\Http\Resources\Reference;
use App\Models\Courses\Course as CourseRecord;
use App\Support\Contract\Derived;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\Includes\Included;
use App\Support\PublicId;

/**
 * A course, as the API gives it (docs/design.md EVT-1, EVT-5, AGE-4, R570): what is taught. Its name, its
 * description and its categories, who can come, whether the agreements of its place are asked, its pricing
 * levels, the length of a meeting and its seats hold for every class of it, read from here, so a change holds for
 * those on the calendar at once. A price of a level is null where the course gives none, and zero where it is
 * free; the length and the seats are left out where it gives none. What a class's registrations open is taken
 * when the class is made. Its certifications are three lists, each not deleted, by name: what completing a class of
 * it grants, what it refreshes, and what a person must hold before registering for a class of it (CERT-1,
 * CERT-5). An admin who reads or manages every course is given those of each list they may see; a person
 * who reads it as one who can come to it is given every one it grants and requires, as a class of it
 * names them to anyone, and those it refreshes that they may see. Its instructors are the people who hold the certification
 * it names for its teachers (CERT-11), and it needs more of them while few are active (EVT-41), which
 * every reader of the whole answer is given. How many instructors it has is given to a caller who reads the instructors of
 * every course, counting those on its list whom that caller may be shown by name, so it tells of nobody
 * hidden. A course is read by the admins who hold the permission for every
 * course, and by the people who can come to it (EVT-17), who are given its last class, its next class and what it is to
 * them, and not what a class's registrations open or the certification its instructors hold, which an
 * admin who manages every course is given too. Its demand, in numbers, is given to an admin who reads
 * the demand for every course and to a person who teaches it (EVT-20, REP-10). How the instructors of its
 * classes are paid is given to a caller who sees money (INS-3). Its roster type, the page its classes'
 * instructors use for each class's people, is given to every reader signed in, with whether any part still declares
 * it: a key that is not declared is kept as stored, and its classes use the standard roster. Its roster
 * scope, whom those instructors see, and the fields its instructors set are given to every reader signed in too. The permission of a field
 * shown with one is asked of the course itself, which the answers name only to a caller who reads every
 * course, the demand for every course, the instructors of every course or the pay of instructors, or who is on its list of instructors,
 * so for anyone else such a field is left out without asking. Its picture, which every class of it shows
 * as its own, is given to every reader as the URL of its read, and is left out where it has none. The documents it carries, such as a
 * handout of its classes, are given in its order, those the caller may read, and every one to whoever manages
 * courses (CNT-7, CNT-2). Which of its lines every class of it sets apart in a tax class of their own is given
 * to a caller who reads the tax table (PAY-67).
 *
 * A caller nobody signed in, a visitor, reads the courses for everyone as anyone signed in does, but for
 * what concerns its instructors alone: its roster type, its roster scope and the fields its instructors set
 * are left out (POR-8, EVT-17). To such a caller a course for members is answered short, as the calendar
 * answers an event for members (EVT-2): its id, its name, its categories, who can come and its picture, with
 * `whole` false; every other field is left out, so nothing of its price, its dates or its text is given.
 */
final readonly class Course implements ShownForRecord
{
    /**
     * @param  PublicId  $id  The course's id.
     * @param  string  $name  What it is called.
     * @param  bool  $whole  Whether the whole course is answered; false for a course for members answered to a caller nobody signed in, which carries no field but its id, name, categories, who can come and picture.
     * @param  list<CalendarNamed>  $categories  The categories every class of it is listed under, in the order they were named.
     * @param  WhoCanCome  $whoCanCome  Who can come to every class of it.
     * @param  ?string  $description  Its description: plain text, every line ended by a line feed, shown as
     *                                text and never as markup. Left out of the short answer.
     * @param  ?list<PricingLevel>  $pricingLevels  The pricing levels of every class of it, in order, each with its prices before tax and any discount (EVT-43). A retired level is answered only to a caller who holds the permission to manage every course. Left out of the short answer.
     * @param  ?int  $lengthSeconds  The length of a meeting, in seconds, which a meeting of a class sent
     *                               with no end takes; left out for not set, and of the short answer.
     * @param  ?int  $seats  The seats of every class of it, counting the people who attend and never an
     *                       instructor; left out for no limit, and of the short answer.
     * @param  ?EventAccess  $access  What a class's registrations open: a usual arrangement, which a class takes when it is made; given only to a caller who holds the permission to read or to manage every course.
     * @param  ?bool  $agreementsAsked  Whether every class of it asks the agreements the place it is held in requires: its area's and each area's above it; held elsewhere or with no place, what the areas at the top list; online, none. The course's own documents are asked either way, and a door asks what its area requires either way. Left out of the short answer.
     * @param  ?string  $rosterType  The key of the roster type its classes' instructors use, as stored, one of those listRosterTypes gives where it is declared. Given to a caller signed in, and to one who reads every course.
     * @param  ?bool  $rosterTypeDeclared  Whether that roster type is declared now; where it is not, its classes use the standard roster. Given with rosterType.
     * @param  ?RosterScope  $rosterScope  Whom its classes' instructors see: `registered`, the people registered for the classes they teach; `notCompleted`, with them every member in good standing who has not completed it, for an instructor on its list of instructors. As stored: where the course grants no certification, its instructors see as for `registered`. Given with rosterType.
     * @param  ?list<EditableField>  $instructorEditableFields  The fields of a person its classes' instructors may set for their students, in the order they are shown; none where it lists none, as a course starts. Given with rosterType.
     * @param  ?list<Reference>  $grantedCertifications  The certifications completing a class of it grants, by name. Left out of the short answer.
     * @param  ?list<Reference>  $refreshedCertifications  The certifications it refreshes, by name; set on each certification. Left out of the short answer.
     * @param  ?list<Reference>  $requiredCertifications  The certifications a person must hold, current or due for renewal, before registering for a class of it, by name. Left out of the short answer.
     * @param  ?Reference  $instructorCertification  The certification its instructors hold, made with its first instructor; null until then (CERT-11); given only to a caller who holds the permission to read or to manage every course.
     * @param  ?bool  $needsMoreInstructors  Whether it needs more instructors: it is not retired, and the people active for it number the setting `needsMoreInstructorsThreshold` or fewer (EVT-41). Left out of the short answer.
     * @param  ?int  $instructorCount  How many people are on its list of instructors whom the caller may be shown by name, as listCourseInstructors gives them, active or not; given only to a caller who holds the permission to read the instructors of every course (CERT-11).
     * @param  ?ClassSummary  $lastClass  Its last class: a published class of it, not canceled and not private, whose first meeting has started, the one that started last; left out where none has, and of the short answer.
     * @param  ?ClassSummary  $nextClass  Its next class: a published class of it, not canceled and not private, whose first meeting has not started, the one that starts first; left out where none is, and of the short answer.
     * @param  ?CourseYours  $yours  What it is to the caller's own person; left out for a caller with no person.
     * @param  ?CourseDemand  $demand  The demand for it, in numbers; given only to a caller who holds the permission to read the demand for every course, or who teaches it.
     * @param  ?PayArrangement  $payArrangement  How the instructors of every class of it that states none of its own are paid; given only to a caller who holds the permission to read the pay of instructors or to set it.
     * @param  ?\DateTimeInterface  $retiredAt  When it was retired, and so offered to no new class; left
     *                                          out while it is offered.
     * @param  ?\DateTimeInterface  $createdAt  When it was made; left out of the short answer.
     * @param  ?\DateTimeInterface  $updatedAt  When it last changed; left out of the short answer.
     * @param  ?CoursePicture  $picture  Its picture, which every class of it shows as its own: the URL of its read, with its id, width and height; left out where it has none.
     * @param  ?list<DocumentSummary>  $documents  The documents it carries that the caller may read, in the order they are shown; every one to whoever manages courses, since they set the list (CNT-7, CNT-2). None where it carries none, as a course starts. Left out of the short answer.
     * @param  ?CourseRecord  $record  The course the permission of a field shown with one is asked of; null where the caller is to be given none of them.
     * @param  list<LineTypeTaxClass>  $taxClasses  The lines of every class of it set apart in a tax class of their own (PAY-67), level by level, each naming its level, the seat (`classSeat`) before the materials fee (`materialsFee`); empty where none is. Given only to a caller who holds the permission to read the tax table or to manage it.
     * @param  ?int  $pricingLevelChangeHoursBefore  Until how many hours before a class's first meeting a person changes the pricing level of their own registration, their child's, or one they registered and paid for; left out where a person may not (EVT-44), and of the short answer.
     * @param  ?list<string>  $itemIds  The ids of the Store items every class of it lists, in the order they are shown, those the Store does not show among them; none where it lists none, as a course starts (EVT-45). listItems kept to it answers them. Left out of the short answer.
     * @param  ?bool  $keepsMaterialsFee  Whether a person's cancel after the time for changing the pricing level gives back nothing of the materials fee; set only where that time is (EVT-7). Left out of the short answer.
     * @param  ?bool  $classReviewsAsked  Whether its classes ask the people checked in for a review once attendance is handed in (EVT-47). Given to a caller signed in, and to no visitor.
     * @param  ?list<CourseClassReviewPicture>  $classReviewPictures  The approved pictures of its classes' reviews, the newest first, at most 24, each at the URL of `readCourseClassReviewPicture` with the class it was taken at (EVT-47, POR-8); empty where it has none. Left out of the short answer.
     * @param  ?int  $cancelHoursBefore  The hours before its first meeting until which a cancel gives back everything, which a new class of it starts with as its own (EVT-1, EVT-7); left out where it states none, so a new class takes the setting eventCancelHoursBefore, and of the short answer.
     * @param  ?int  $refundPercentAfter  The share given back after that, in whole percent, which a new class of it starts with; left out where it states none, for the setting eventRefundAfterDeadline, and of the short answer.
     * @param  ?int  $registrationClosesHoursBefore  How many hours before its first meeting registration closes, which a new class of it starts with; left out where it states none, for the setting eventRegistrationClosesHoursBefore, and of the short answer.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (R577). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<CourseInclude>  $includable  Every include this caller may be given for this course, asked for or not, one that waits among them (R579). Given only by a read that sent `include`.
     * @param  ?list<CourseInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them: by the second factor while their roles' powers are not live, or by a reauthentication (R579). Given only by a read that sent `include`.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public bool $whole,
        public array $categories,
        public WhoCanCome $whoCanCome,
        #[MayBeLeftOut] public ?string $description = null,
        #[MayBeLeftOut] public ?array $pricingLevels = null,
        #[MayBeLeftOut] public ?int $lengthSeconds = null,
        #[MayBeLeftOut] public ?int $seats = null,
        #[ShownWith(Permission::EventsCourseView, Permission::EventsCourseEdit)] public ?EventAccess $access = null,
        #[MayBeLeftOut] public ?bool $agreementsAsked = null,
        #[MayBeLeftOut] public ?string $rosterType = null,
        #[MayBeLeftOut] public ?bool $rosterTypeDeclared = null,
        #[MayBeLeftOut] public ?RosterScope $rosterScope = null,
        #[MayBeLeftOut] public ?array $instructorEditableFields = null,
        #[MayBeLeftOut] #[References('certification')] public ?array $grantedCertifications = null,
        #[MayBeLeftOut] #[References('certification')] public ?array $refreshedCertifications = null,
        #[MayBeLeftOut] #[References('certification')] public ?array $requiredCertifications = null,
        #[ShownWith(Permission::EventsCourseView, Permission::EventsCourseEdit)] #[References('certification')] public ?Reference $instructorCertification = null,
        #[MayBeLeftOut] #[Derived] public ?bool $needsMoreInstructors = null,
        #[ShownWith(Permission::EventsCourseInstructorView)] #[Derived] public ?int $instructorCount = null,
        #[MayBeLeftOut] #[Derived] public ?ClassSummary $lastClass = null,
        #[MayBeLeftOut] #[Derived] public ?ClassSummary $nextClass = null,
        #[MayBeLeftOut] #[Derived] public ?CourseYours $yours = null,
        #[ShownWith(Permission::EventsDemandView, Permission::EventsDemandMineView)] #[Derived] public ?CourseDemand $demand = null,
        #[ShownWith(Permission::MoneyInstructorEarningView, Permission::MoneyPayArrangementEdit)] public ?PayArrangement $payArrangement = null,
        #[MayBeLeftOut] public ?\DateTimeInterface $retiredAt = null,
        #[MayBeLeftOut] public ?\DateTimeInterface $createdAt = null,
        #[MayBeLeftOut] public ?\DateTimeInterface $updatedAt = null,
        #[MayBeLeftOut] public ?CoursePicture $picture = null,
        #[MayBeLeftOut] public ?array $documents = null,
        private ?CourseRecord $record = null,
        #[ShownWith(Permission::MoneyTaxTableView, Permission::MoneyTaxClassEdit)] public array $taxClasses = [],
        #[MayBeLeftOut] public ?int $pricingLevelChangeHoursBefore = null,
        #[MayBeLeftOut] public ?array $itemIds = null,
        #[MayBeLeftOut] public ?bool $keepsMaterialsFee = null,
        #[MayBeLeftOut] public ?bool $classReviewsAsked = null,
        #[MayBeLeftOut] public ?array $classReviewPictures = null,
        #[MayBeLeftOut] public ?int $cancelHoursBefore = null,
        #[MayBeLeftOut] public ?int $refundPercentAfter = null,
        #[MayBeLeftOut] public ?int $registrationClosesHoursBefore = null,
        /** @var array<string, object> */
        #[IncludeDependent(CourseInclude::class)] public ?array $included = null,
        /** @var list<CourseInclude> */
        #[IncludeDependent(CourseInclude::class)] public ?array $includable = null,
        /** @var list<CourseInclude> */
        #[IncludeDependent(CourseInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The course with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::recordIncludes($included->includable),
            'includeWaiting' => self::recordIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of a course among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<CourseInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof CourseInclude));
    }

    /**
     * The course, which the permission of the fields shown with one is asked of.
     */
    #[\Override]
    public function shownFor(): ?CourseRecord
    {
        return $this->record;
    }
}
