<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\Events\CourseRepository;
use App\Contracts\Events\EventCategoryRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Courses\CourseSort;
use App\Enums\Courses\RosterScope;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Models\Courses\Course;
use App\Models\Courses\CourseAccessArea;
use App\Models\Courses\CourseAccessTool;
use App\Models\Courses\CourseAgeLine;
use App\Models\Courses\CourseCategoryLink;
use App\Models\Events\Event;
use App\Services\ClassDemand\ClassDemand;
use App\Services\ClassRequests\ClassRequestReader;
use App\Services\Events\AgeLineCheck;
use App\Services\Events\ClassRecords;
use App\Services\Events\PricingLevels;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\RequestMemo;
use App\Support\Courses\CourseChange;
use App\Support\Courses\NewCourse;
use App\Support\Events\AgeLines;
use App\Support\Events\CourseDetails;
use App\Support\Events\EventAccess;
use App\Support\Events\EventCategoryDetails;
use App\Support\Events\PricingLevelDetails;
use App\Support\Events\RosterTypes;
use App\Support\Events\StatedTerms;
use App\Support\Events\WhoCanCome;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * Courses (docs/design.md EVT-1, EVT-5, AGE-4, PRM-13, R570): the one place a course, its categories and its
 * lines for the age bands are made, changed, retired, found and listed. Who may do which is the permission
 * function's; each change, of a line or a category as of the course, is audited. A course's rules, who can
 * come and whether the agreements of its place are asked, and its name, text and categories are read by every class of it
 * from here, so a change holds for them all from that moment.
 *
 * A price of a pricing level, the materials fee, the length or the seats are null where the course gives
 * none, and zero is free: nothing here turns one into the other. Its pricing levels are given whole
 * ({@see PricingLevels}). Every price is in the organization's currency, or the call is refused. A line names its band by the age
 * the band starts at, as the bands are set at the moment it is given ({@see AgeLineCheck}); the lines sent
 * replace the course's whole, and a band left out has no row and reads alone, but for a new course, where
 * a band left out starts from its default line ({@see AgeLineCheck::startingFrom()}). A change takes the course's
 * row for update, so two changes of one course take turns. A course is retired, never deleted, and a
 * retired one is still answered by {@see find()} and {@see getByKeys()}, since a class made from it names it.
 * Nothing here writes an event but the record of a class that is over, before a change. A course's pricing levels, length and seats are every class's of it,
 * read from here at each moment (EVT-1, P6), so a change holds for every class of it at once; what a person
 * has paid, and a purchase already open, keep their own amounts (P7). A price a published class still to
 * come needs is never cleared from a level ({@see change()}). What a class's registrations open (EVT-34) is taken when
 * the class is made: a course made with none sent starts with {@see EventAccess::starting()}, one sent
 * replaces it whole, and a later change of it changes no class.
 * Its places come here found and reached by the caller; this decides nothing of who may enter.
 * Its roster type is a key some part declares ({@see RosterTypes}); a key that is not declared is refused,
 * and one kept that is no longer declared stays as it is until a change sends another. Its roster scope
 * says whom its instructors see ({@see RosterScope}); who may set which is {@see CourseCertifications}'s.
 */
final readonly class Courses implements CourseRepository
{
    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  CursorPager  $pager  Pages the list.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  AgeLineCheck  $ageLines  Checks each line against the bands as set now.
     * @param  ClockInterface  $clock  The moment a course is retired.
     * @param  EventCategoryRepository  $categories  The categories a course names.
     * @param  ClassRecords  $records  Records what each class of a course that is over ran at, before a change.
     * @param  ClassRequestReader  $classes  The coming classes, which a list is filtered by.
     * @param  ClassDemand  $demand  Whether a course needs a teacher or is meeting demand, which a list is filtered by.
     * @param  InstructorNeeds  $needs  Whether a course needs more instructors, which a list is filtered by.
     * @param  CourseInstructorCheck  $instructors  The courses a person is on the list of instructors of, which a list is filtered by.
     * @param  RosterTypes  $rosterTypes  The roster types declared, which a course's is one of.
     * @param  RosterTypeColumn  $rosterTypeColumn  Whether a course keeps its roster type yet.
     * @param  RosterScopeColumn  $rosterScopeColumn  Whether a course keeps its roster scope yet.
     * @param  CourseClassChanges  $classChanges  Announces a change of the name or description to the classes that show it.
     * @param  PricingLevels  $levels  The pricing levels of every class of a course.
     * @param  RequestMemo  $memo  Keeps each course read by its row key for a request that only reads, so a page's several readers read it once.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CursorPager $pager,
        private SettingsReader $settings,
        private AgeLineCheck $ageLines,
        private ClockInterface $clock,
        private EventCategoryRepository $categories,
        private ClassRecords $records,
        private ClassRequestReader $classes,
        private ClassDemand $demand,
        private InstructorNeeds $needs,
        private CourseInstructorCheck $instructors,
        private RosterTypes $rosterTypes,
        private RosterTypeColumn $rosterTypeColumn,
        private RosterScopeColumn $rosterScopeColumn,
        private CourseClassChanges $classChanges,
        private PricingLevels $levels,
        private RequestMemo $memo,
    ) {}

    /**
     * Make a course with its lines: a band given none starts from its default line (AGE-3). Its classes ask
     * their attendees for a review from the start, until its change turns that off (EVT-47).
     *
     * @param  NewCourse  $course  Its facts.
     * @param  ?EventAccess  $access  What a class's registrations open, its places found; null for what a new arrangement starts with.
     * @return Course|Refusal A refusal: `currencyRefused` naming the price of a level that is in another
     *                        currency than the organization's; `invalidArgument` naming a level's name missing
     *                        where it has several, or given twice; `ageBandUnknown` for a line of an age that starts no band;
     *                        `invalidArgument` naming `seats` where the course and a level both have a number;
     *                        `unknownReference` naming `categoryIds` for a category not on record or retired,
     *                        or `rosterType` for a roster type that is not declared.
     */
    public function create(NewCourse $course, ?EventAccess $access = null): Course|Refusal
    {
        $undeclared = $this->rosterTypeRefusal($course->rosterType);
        if ($undeclared !== null) {
            return $undeclared;
        }
        $categoryKeys = $this->categoryKeys($course->categoryIds, []);
        if ($categoryKeys instanceof Refusal) {
            return $categoryKeys;
        }
        $refusal = PricingLevels::refusal($course->pricingLevels, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY)) ?? $this->levels->unknownRefusal(null, null, $course->pricingLevels)
            ?? PricingLevels::bothLimitsRefusal($course->seats, $course->pricingLevels);
        if ($refusal !== null) {
            return $refusal;
        }
        $lines = $this->ageLines->check($course->ageLines);
        if ($lines instanceof Refusal) {
            return $lines;
        }
        $lines = $this->ageLines->startingFrom($lines);

        $access ??= EventAccess::starting();

        return $this->connections->connection()->transaction(function () use ($course, $lines, $categoryKeys, $access): Course {
            $record = new Course([
                'name' => $course->name,
                'description' => $course->description,
                'length_seconds' => $course->lengthSeconds,
                'seats' => $course->seats,
                'pricing_level_change_hours_before' => $course->pricingLevelChangeAllowed ? $course->pricingLevelChangeHoursBefore : null,
                'pricing_level_change_allowed' => $course->pricingLevelChangeAllowed,
                'keeps_materials_fee' => $course->keepsMaterialsFee,
                'class_reviews_asked' => $course->classReviewsAsked,
                'cancel_hours_before' => $course->terms->cancelHoursBefore,
                'cancellation_fee_percent' => $course->terms->cancellationFeePercent,
                'registration_closes_hours_before' => $course->terms->registrationClosesHoursBefore,
                'audience' => $course->audience,
                ...self::accessColumns($access),
                ...($this->rosterTypeColumn->isThere() ? ['roster_type' => $course->rosterType] : []),
                ...($this->rosterScopeColumn->isThere() ? ['roster_scope' => $course->rosterScope] : []),
            ]);
            $record->save();
            $this->levels->write($record->id, null, $course->pricingLevels);
            $this->setLines($record, $lines);
            $this->setCategories($record, $categoryKeys);
            $this->setAccessPlaces($record, $access);

            return $record;
        });
    }

    /**
     * Change a course: each fact sent, and nothing else. A change that changes nothing writes nothing. Each
     * class of it that is over or canceled first records what it ran at, so that no change reaches it. A
     * change of its name or description, which every class of it shows, announces `event.changed` naming
     * `title` or `description` for each class of it still shown ({@see CourseClassChanges}), inside the
     * change.
     *
     * @param  Course  $course  The course, retired or not; it is given the stored values after the change.
     * @param  CourseChange  $change  What changes.
     * @param  ?EventAccess  $access  What a class's registrations open from now, whole, its places found; null where it was not sent.
     * @return Course|Refusal A refusal: `currencyRefused` naming the price of a level that is in another
     *                        currency than the organization's; `invalidArgument` naming a level's name missing
     *                        where it has several, or given twice; `unknownReference` naming a level's id
     *                        that is not one of the course's; `ageBandUnknown` for a line of an age that starts no band;
     *                        `unknownReference` naming `categoryIds` for a category not on record, or
     *                        retired and not the course's already; `eventIncomplete` naming
     *                        a level's `memberPrice`, or `nonmemberPrice` on a course for everyone, missing while a
     *                        published class of it that is not over takes registrations here;
     *                        `unknownReference` naming `rosterType` for a roster type that is not declared.
     */
    public function change(Course $course, CourseChange $change, ?EventAccess $access = null): Course|Refusal
    {
        $undeclared = $change->rosterType === null ? null : $this->rosterTypeRefusal($change->rosterType);
        if ($undeclared !== null) {
            return $undeclared;
        }
        $categoryKeys = $change->categoryIds === null ? null : $this->categoryKeys($change->categoryIds, $this->categoryKeysOf([$course])[$course->id]);
        if ($categoryKeys instanceof Refusal) {
            return $categoryKeys;
        }
        $refusal = $change->pricingLevels === null ? null : PricingLevels::refusal($change->pricingLevels, $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY));
        if ($refusal !== null) {
            return $refusal;
        }
        $lines = $change->ageLines === null ? null : $this->ageLines->check($change->ageLines);
        if ($lines instanceof Refusal) {
            return $lines;
        }

        return $this->connections->connection()->transaction(function () use ($course, $change, $lines, $categoryKeys, $access): Course|Refusal {
            $stored = Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $this->records->recordOverOf($this->getDetails([$stored])[$stored->id]);
            $needed = $this->neededPriceCleared($stored, $change)
                ?? PricingLevels::bothLimitsRefusal($change->seatsSent ? $change->seats : $stored->seats, $change->pricingLevels ?? array_values(array_filter($this->levels->ofCourses([$stored->id])[$stored->id], static fn (PricingLevelDetails $level): bool => ! $level->retired)));
            if ($needed !== null) {
                return $needed;
            }
            $columns = array_filter(['name' => $change->name, 'description' => $change->description], static fn (?string $value): bool => $value !== null);
            if ($change->pricingLevels !== null) {
                $unknown = $this->levels->unknownRefusal($stored->id, null, $change->pricingLevels);
                if ($unknown !== null) {
                    return $unknown;
                }
                $this->levels->write($stored->id, null, $change->pricingLevels);
            }
            if ($change->lengthSecondsSent) {
                $columns['length_seconds'] = $change->lengthSeconds;
            }
            if ($change->seatsSent) {
                $columns['seats'] = $change->seats;
            }
            // Hours sent allow a change; a change not allowed states no hours (EVT-44).
            if ($change->pricingLevelChangeHoursBeforeSent) {
                $columns['pricing_level_change_hours_before'] = $change->pricingLevelChangeHoursBefore;
                if ($change->pricingLevelChangeHoursBefore !== null) {
                    $columns['pricing_level_change_allowed'] = true;
                }
            }
            if ($change->pricingLevelChangeAllowed !== null) {
                $columns['pricing_level_change_allowed'] = $change->pricingLevelChangeAllowed;
                if (! $change->pricingLevelChangeAllowed) {
                    $columns['pricing_level_change_hours_before'] = null;
                }
            }
            if ($change->keepsMaterialsFeeSent) {
                $columns['keeps_materials_fee'] = $change->keepsMaterialsFee;
            }
            // The terms its classes start with: a class made from now copies them, and each class already
            // made keeps its own (EVT-1, EVT-7).
            $terms = $change->terms;
            foreach ([
                'cancel_hours_before' => [StatedTerms::CANCEL_HOURS, $terms->cancelHoursBefore],
                'cancellation_fee_percent' => [StatedTerms::CANCELLATION_FEE, $terms->cancellationFeePercent],
                'registration_closes_hours_before' => [StatedTerms::CLOSES_HOURS, $terms->registrationClosesHoursBefore],
            ] as $column => [$field, $value]) {
                if ($terms->has($field)) {
                    $columns[$column] = $value;
                }
            }
            if ($change->audience !== null) {
                $columns['audience'] = $change->audience;
            }
            if ($change->classReviewsAsked !== null) {
                $columns['class_reviews_asked'] = $change->classReviewsAsked;
            }
            if ($change->rosterType !== null && $this->rosterTypeColumn->isThere()) {
                $columns['roster_type'] = $change->rosterType;
            }
            if ($change->rosterScope !== null && $this->rosterScopeColumn->isThere()) {
                $columns['roster_scope'] = $change->rosterScope;
            }
            if ($access !== null) {
                $columns = [...$columns, ...self::accessColumns($access)];
            }
            $stored->fill($columns);
            $shown = array_keys(array_filter([CourseClassChanges::TITLE => $stored->isDirty('name'), CourseClassChanges::DESCRIPTION => $stored->isDirty('description')]));
            if ($stored->isDirty()) {
                $stored->save();
            }
            $this->classChanges->announce($stored, $shown);
            if ($lines !== null) {
                $this->setLines($stored, $lines);
            }
            if ($categoryKeys !== null) {
                $this->setCategories($stored, $categoryKeys);
            }
            if ($access !== null) {
                $this->setAccessPlaces($stored, $access);
            }
            $course->setRawAttributes($stored->getAttributes(), true);

            return $course;
        });
    }

    /**
     * Why a course may not take a roster type: no part declares it.
     *
     * @param  string  $key  The key sent.
     * @return ?Refusal A refusal with code `unknownReference` naming `rosterType`; null where the key is declared.
     */
    private function rosterTypeRefusal(string $key): ?Refusal
    {
        return $this->rosterTypes->isDeclared($key) ? null : new Refusal(RefusalCode::UnknownReference, 'That is not a roster type of this system.', 'rosterType names no roster type that is declared: read listRosterTypes.', ['rosterType' => 'It is not a roster type of this system.']);
    }

    /**
     * Why a change may not clear a price: a published class of the course that is not over takes
     * registrations here, so each level it offers needs a member's price and, on a course for everyone, a
     * nonmember's.
     *
     * @param  Course  $stored  The course, locked.
     * @param  CourseChange  $change  What changes.
     * @return ?Refusal A refusal with code `eventIncomplete` naming each price of a level; null where none is cleared that a class needs.
     */
    private function neededPriceCleared(Course $stored, CourseChange $change): ?Refusal
    {
        $cleared = [];
        $everyone = ($change->audience ?? $stored->audience) === EventAudience::Everyone;
        foreach ($change->pricingLevels ?? [] as $place => $level) {
            if ($level->memberPrice === null) {
                $cleared[] = PricingLevels::FIELD.".{$place}.memberPrice";
            }
            if ($everyone && $level->nonmemberPrice === null) {
                $cleared[] = PricingLevels::FIELD.".{$place}.nonmemberPrice";
            }
        }
        if ($cleared === []) {
            return null;
        }
        $now = CarbonImmutable::instance($this->clock->now())->format('Y-m-d H:i:s.uP');
        $taking = Event::query()->where('course_id', $stored->id)->whereNotNull('published_at')->whereNull('canceled_at')
            ->where('registration', EventRegistration::Here->value)
            ->whereExists(static fn (QueryBuilder $meetings): QueryBuilder => $meetings->from('event_meetings')->whereColumn('event_meetings.event_id', 'events.id')->where('event_meetings.ends_at', '>', $now))
            ->exists();
        if (! $taking) {
            return null;
        }
        $words = 'A published class of this course takes registrations. Give zero where it is free.';

        return new Refusal(RefusalCode::EventIncomplete, 'A published class of this course takes registrations, so it keeps its prices.', 'A price was cleared that a published class of the course, not over, needs: '.implode(', ', $cleared).'.', array_fill_keys($cleared, $words));
    }

    /**
     * Retire a course: it is offered to no new event and listed no more, and is kept for the events that
     * name it. A course retired already is left as it is.
     *
     * @param  Course  $course  The course; it is given the stored values after.
     */
    public function retire(Course $course): Course
    {
        return $this->connections->connection()->transaction(function () use ($course): Course {
            $stored = Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            if ($stored->retired_at === null) {
                $stored->retired_at = CarbonImmutable::instance($this->clock->now());
                $stored->save();
            }
            $course->setRawAttributes($stored->getAttributes(), true);

            return $course;
        });
    }

    /**
     * A course's record by its public id, retired or not, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function record(string $publicId): ?Course
    {
        return Course::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of the courses not retired, or of the retired ones alone, in the order asked, filtered in the query, so a page is whole
     * whatever it leaves out (EVT-17, API-5, ADM-1).
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  ?list<EventAudience>  $audiences  Only the courses for these audiences; null for every one.
     * @param  ?bool  $scheduled  Only the courses with a class coming, or only those with none; null for both.
     * @param  ?bool  $needsTeacher  Only the courses that need a teacher, or only those that do not; null for both (EVT-18).
     * @param  ?bool  $notMeetingDemand  Only the courses not meeting demand, or only those that are; null for both (REP-10).
     * @param  ?bool  $needsMoreInstructors  Only the courses that need more instructors, or only those that do not; null for both (EVT-41).
     * @param  ?int  $instructorKey  Only the courses on whose list of instructors the person of this row key is; null for any (CERT-11).
     * @param  list<string>  $words  Words each found in the name, case ignored; none for any name (ADM-1).
     * @param  CourseSort  $sort  The order (ADM-1).
     * @param  bool  $retired  Only the courses retired, which only a caller who reads every course is given; false for those not retired.
     * @param  ?int  $categoryKey  Only the courses that name the category of this row key; null for any (EVT-29).
     * @return Page<Course>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give,
     *                              one of another order's among them.
     */
    public function page(PageRequest $page, ?array $audiences = null, ?bool $scheduled = null, ?bool $needsTeacher = null, ?bool $notMeetingDemand = null, ?bool $needsMoreInstructors = null, ?int $instructorKey = null, array $words = [], CourseSort $sort = CourseSort::Name, bool $retired = false, ?int $categoryKey = null): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($audiences, $scheduled, $needsTeacher, $notMeetingDemand, $needsMoreInstructors, $instructorKey, $words, $sort, $retired, $categoryKey);

        /** @var Page<Course>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * The query of every course that the list's filters keep, those not retired or the retired ones alone, in the order asked and then by
     * row key, so the order is total. The list pages it, and the courses' report reads its rows through it
     * (docs/design.md REP-3), and a course's place in it is read through it, so a view of the list and
     * stepping through it keep to what the list does. Its order is {@see ordered()}'s.
     *
     * @param  ?list<EventAudience>  $audiences  Only the courses for these audiences; null for every one.
     * @param  ?bool  $scheduled  Only the courses with a class coming, or only those with none; null for both.
     * @param  ?bool  $needsTeacher  Only the courses that need a teacher, or only those that do not; null for both (EVT-18).
     * @param  ?bool  $notMeetingDemand  Only the courses not meeting demand, or only those that are; null for both (REP-10).
     * @param  ?bool  $needsMoreInstructors  Only the courses that need more instructors, or only those that do not; null for both (EVT-41).
     * @param  ?int  $instructorKey  Only the courses on whose list of instructors the person of this row key is; null for any (CERT-11).
     * @param  list<string>  $words  Words each found in the name, case ignored; none for any name (ADM-1).
     * @param  CourseSort  $sort  The order (ADM-1).
     * @param  bool  $retired  Only the courses retired; false for those not retired. A retired course is given only to
     *                         a caller who reads every course, so for one kept to audiences it keeps none.
     * @param  ?int  $categoryKey  Only the courses that name the category of this row key; null for any (EVT-29).
     * @return Builder<Course>
     */
    public function listQuery(?array $audiences = null, ?bool $scheduled = null, ?bool $needsTeacher = null, ?bool $notMeetingDemand = null, ?bool $needsMoreInstructors = null, ?int $instructorKey = null, array $words = [], CourseSort $sort = CourseSort::Name, bool $retired = false, ?int $categoryKey = null): Builder
    {
        $query = $retired ? Course::query()->whereNotNull('courses.retired_at') : Course::query()->whereNull('courses.retired_at');
        if ($retired && $audiences !== null) {
            $query->whereRaw('false');
        }
        foreach ($words as $word) {
            $query->where('courses.name', 'ilike', '%'.addcslashes($word, '\\%_').'%');
        }
        if ($audiences !== null) {
            $query->whereIn('audience', array_map(static fn (EventAudience $audience): string => $audience->value, $audiences));
        }
        if ($scheduled !== null) {
            $coming = $this->classes->comingClasses()->whereColumn('events.course_id', 'courses.id');
            $scheduled ? $query->whereExists($coming->toBase()) : $query->whereNotExists($coming->toBase());
        }
        $this->demand->narrow($query, $needsTeacher, $notMeetingDemand);
        $this->needs->narrow($query, $needsMoreInstructors);
        if ($instructorKey !== null) {
            $this->instructors->narrowToListedOn($query, $instructorKey);
        }
        if ($categoryKey !== null) {
            $query->whereExists(CourseCategoryLink::query()->whereColumn('course_category_links.course_id', 'courses.id')->where('course_category_links.event_category_id', $categoryKey)->toBase());
        }

        return $this->ordered($query, $sort);
    }

    /**
     * Where a course stands in the list of courses (docs/design.md ADM-1, R526): the courses before and
     * after it under the list's own filters and order, its place and the total, as {@see listQuery()} lists
     * them, so nothing is filtered after the rows are read. A course the list no longer keeps, a retired one
     * among them, keeps its place by its own values of the order.
     *
     * @param  Course  $course  The course.
     * @param  ?list<EventAudience>  $audiences  Only the courses for these audiences; null for every one.
     * @param  ?bool  $scheduled  Only the courses with a class coming, or only those with none; null for both.
     * @param  ?bool  $needsTeacher  Only the courses that need a teacher, or only those that do not; null for both (EVT-18).
     * @param  ?bool  $notMeetingDemand  Only the courses not meeting demand, or only those that are; null for both (REP-10).
     * @param  ?bool  $needsMoreInstructors  Only the courses that need more instructors, or only those that do not; null for both (EVT-41).
     * @param  ?int  $instructorKey  Only the courses on whose list of instructors the person of this row key is; null for any (CERT-11).
     * @param  list<string>  $words  Words each found in the name, case ignored; none for any name.
     * @param  CourseSort  $sort  The order.
     * @param  bool  $retired  Only the courses retired; false for those not retired.
     * @param  ?int  $categoryKey  Only the courses that name the category of this row key; null for any.
     * @return Neighbors<Course>
     */
    public function neighbors(Course $course, ?array $audiences = null, ?bool $scheduled = null, ?bool $needsTeacher = null, ?bool $notMeetingDemand = null, ?bool $needsMoreInstructors = null, ?int $instructorKey = null, array $words = [], CourseSort $sort = CourseSort::Name, bool $retired = false, ?int $categoryKey = null): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($audiences, $scheduled, $needsTeacher, $notMeetingDemand, $needsMoreInstructors, $instructorKey, $words, $sort, $retired, $categoryKey);
        $row = $this->ordered(Course::query()->where('courses.id', $course->id), $sort)->firstOrFail();

        /** @var Neighbors<Course> */
        return $this->pager->neighbors($query, $row);
    }

    /**
     * A query of courses in the order asked and then by row key, so the order is total.
     *
     * An order by the last class (ADM-1) joins one derived table: the start of each course's last class
     * that has started, as {@see ClassRequestReader::startedClasses()} reads them, a course with none
     * standing at the earliest moment there is. It reads every class on record once, so its cost grows with
     * the classes ever held and not with the page; an order by name adds nothing.
     *
     * @param  Builder<Course>  $query  The courses, filtered.
     * @param  CourseSort  $sort  The order.
     * @return Builder<Course>
     */
    private function ordered(Builder $query, CourseSort $sort): Builder
    {
        if ($sort->byLastClass()) {
            $lastStarts = $this->classes->startedClasses()->toBase()->select('events.course_id')
                ->selectRaw('max(first_meetings.first_start) AS last_start')->groupBy('events.course_id');
            $query->select('courses.*')->leftJoinSub($lastStarts, 'last_classes', 'last_classes.course_id', '=', 'courses.id')
                ->selectRaw("COALESCE(last_classes.last_start, '-infinity'::timestamptz) AS last_class_order");
            $query = Course::query()->fromSub($query, 'courses');
        }
        $direction = $sort->isDescending() ? 'desc' : 'asc';
        [$column, $row] = $sort->columns();

        return $query->orderBy($column, $direction)->orderBy($row, $direction);
    }

    /**
     * The lines set on each course.
     *
     * @param  list<Course>  $courses  The courses.
     * @return array<int, AgeLines> By the courses' row keys; a course with no line has an empty set.
     */
    public function linesOf(array $courses): array
    {
        $lines = [];
        foreach ($courses as $course) {
            $lines[$course->id] = [];
        }
        if ($lines === []) {
            return [];
        }
        foreach (CourseAgeLine::query()->whereIn('course_id', array_keys($lines))->orderBy('from_age')->get()->all() as $row) {
            $lines[$row->course_id][$row->from_age] = $row->line;
        }

        return array_map(static fn (array $set): AgeLines => new AgeLines($set), $lines);
    }

    /**
     * What each course's classes' registrations open, as a usual arrangement: its places read in two
     * statements for all the courses.
     *
     * @param  list<Course>  $courses  The courses.
     * @return array<int, EventAccess> By the courses' row keys.
     */
    public function accessOf(array $courses): array
    {
        $areas = [];
        $tools = [];
        foreach ($courses as $course) {
            $areas[$course->id] = [];
            $tools[$course->id] = [];
        }
        if ($areas === []) {
            return [];
        }
        $unlocks = [];
        foreach (CourseAccessArea::query()->whereIn('course_id', array_keys($areas))->orderBy('id')->get()->all() as $row) {
            $areas[$row->course_id][] = $row->area_id;
            if ($row->unlock_seconds !== null) {
                $unlocks[$row->course_id][$row->area_id] = $row->unlock_seconds;
            }
        }
        $toolUnlocks = [];
        foreach (CourseAccessTool::query()->whereIn('course_id', array_keys($tools))->orderBy('id')->get()->all() as $row) {
            $tools[$row->course_id][$row->tool_id] = $row->instructor_first;
            if ($row->unlock_seconds !== null) {
                $toolUnlocks[$row->course_id][$row->tool_id] = $row->unlock_seconds;
            }
        }
        $access = [];
        foreach ($courses as $course) {
            $access[$course->id] = new EventAccess($areas[$course->id], $tools[$course->id], $course->access_starts_before_seconds, $course->access_ends_after_seconds, $course->instructor_first_at_outside_doors, $unlocks[$course->id] ?? [], $toolUnlocks[$course->id] ?? []);
        }

        return $access;
    }

    /**
     * The row keys of the categories each course names, in the order they were named.
     *
     * @param  list<Course>  $courses  The courses.
     * @return array<int, list<int>> By the courses' row keys; a course with none has an empty list.
     */
    public function categoryKeysOf(array $courses): array
    {
        $keys = [];
        foreach ($courses as $course) {
            $keys[$course->id] = [];
        }
        if ($keys === []) {
            return [];
        }
        foreach (CourseCategoryLink::query()->whereIn('course_id', array_keys($keys))->orderBy('id')->get()->all() as $link) {
            $keys[$link->course_id][] = $link->event_category_id;
        }

        return $keys;
    }

    /**
     * The public ids of the categories a course names, in the order they were named.
     *
     * @param  Course  $course  The course.
     * @return list<string>
     */
    public function categoryIdsOf(Course $course): array
    {
        $categories = $this->categories->getByKeys($this->categoryKeysOf([$course])[$course->id]);

        return array_values(array_map(static fn (EventCategoryDetails $category): string => $category->id, $categories));
    }

    /**
     * The course an id names, retired or not; null only for an id that names no course.
     *
     * @param  string  $courseId  The public id.
     */
    #[\Override]
    public function find(string $courseId): ?CourseDetails
    {
        $course = $this->record($courseId);

        return $course === null ? null : $this->getDetails([$course])[$course->id];
    }

    /**
     * The courses of the row keys given, retired ones included, by key.
     *
     * @param  list<int>  $keys  The row keys.
     * @return array<int, CourseDetails>
     */
    #[\Override]
    public function getByKeys(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $keys = array_values(array_unique($keys));
        sort($keys);

        return $this->memo->many(self::class.'::byKeys', $keys, fn (array $missing): array => $this->getDetails(array_values(Course::query()->whereKey($missing)->orderBy('id')->get()->all())));
    }

    /**
     * The name of every course in use, not retired, by its public id, found in one statement.
     *
     * @return array<string, string>
     */
    #[\Override]
    public function listNamesInUse(): array
    {
        $names = [];
        foreach (Course::query()->whereNull('retired_at')->orderBy('id')->get(['public_id', 'name']) as $course) {
            $names[$course->public_id] = $course->name;
        }

        return $names;
    }

    /**
     * The terms a course's classes start with, as it states them.
     *
     * @param  Course  $course  The course.
     */
    public static function termsOf(Course $course): StatedTerms
    {
        return new StatedTerms($course->cancel_hours_before, $course->cancellation_fee_percent, $course->registration_closes_hours_before);
    }

    /**
     * What each course holds, as another part reads it.
     *
     * @param  list<Course>  $courses  The courses.
     * @return array<int, CourseDetails> By row key.
     */
    private function getDetails(array $courses): array
    {
        $lines = $this->linesOf($courses);
        $categoryKeys = $this->categoryKeysOf($courses);
        $access = $this->accessOf($courses);
        $levels = $this->levels->ofCourses(array_map(static fn (Course $course): int => $course->id, $courses));
        $details = [];
        foreach ($courses as $course) {
            $details[$course->id] = new CourseDetails(
                $course->id,
                $course->public_id,
                $course->name,
                $course->description,
                $levels[$course->id],
                $course->length_seconds,
                $course->seats,
                new WhoCanCome($course->audience, $lines[$course->id]),
                $categoryKeys[$course->id],
                $course->retired_at !== null,
                $access[$course->id],
                $course->roster_type,
                $course->pricing_level_change_hours_before,
                $course->keeps_materials_fee,
                self::termsOf($course),
                $course->pricing_level_change_allowed,
            );
        }

        return $details;
    }

    /**
     * Set a course's lines whole: each band given its line, and each other band's row removed, so that it
     * reads alone. A line that does not change is not written.
     *
     * @param  Course  $course  The course, saved.
     * @param  AgeLines  $lines  The lines it has from now.
     */
    private function setLines(Course $course, AgeLines $lines): void
    {
        $given = $lines->all();
        foreach (CourseAgeLine::query()->where('course_id', $course->id)->lockForUpdate()->get()->all() as $row) {
            $line = $given[$row->from_age] ?? null;
            unset($given[$row->from_age]);
            if ($line === null) {
                $row->delete();

                continue;
            }
            $row->line = $line;
            if ($row->isDirty()) {
                $row->save();
            }
        }
        foreach ($given as $fromAge => $line) {
            (new CourseAgeLine(['course_id' => $course->id, 'from_age' => $fromAge, 'line' => $line]))->save();
        }
    }

    /**
     * Set a course's categories whole: each named given a row, and each other's row removed.
     *
     * @param  Course  $course  The course, saved.
     * @param  list<int>  $keys  The row keys of the categories it names from now.
     */
    private function setCategories(Course $course, array $keys): void
    {
        $had = [];
        foreach (CourseCategoryLink::query()->where('course_id', $course->id)->lockForUpdate()->get()->all() as $link) {
            if (! in_array($link->event_category_id, $keys, true)) {
                $link->delete();

                continue;
            }
            $had[] = $link->event_category_id;
        }
        foreach ($keys as $key) {
            if (! in_array($key, $had, true)) {
                (new CourseCategoryLink(['course_id' => $course->id, 'event_category_id' => $key]))->save();
            }
        }
    }

    /**
     * Set the places a course's classes' registrations open whole: each named given a row, an area's row
     * given how long its door is kept unlocked, a tool's row given whether it waits, and each other's row
     * removed. A row that does not change is not written.
     *
     * @param  Course  $course  The course, saved.
     * @param  EventAccess  $access  What they open from now.
     */
    private function setAccessPlaces(Course $course, EventAccess $access): void
    {
        $hadAreas = [];
        foreach (CourseAccessArea::query()->where('course_id', $course->id)->lockForUpdate()->get()->all() as $row) {
            if (! in_array($row->area_id, $access->areaKeys, true)) {
                $row->delete();

                continue;
            }
            $hadAreas[] = $row->area_id;
            $row->unlock_seconds = $access->unlockSeconds[$row->area_id] ?? null;
            if ($row->isDirty()) {
                $row->save();
            }
        }
        foreach ($access->areaKeys as $key) {
            if (! in_array($key, $hadAreas, true)) {
                (new CourseAccessArea(['course_id' => $course->id, 'area_id' => $key, 'unlock_seconds' => $access->unlockSeconds[$key] ?? null]))->save();
            }
        }
        $tools = $access->tools;
        foreach (CourseAccessTool::query()->where('course_id', $course->id)->lockForUpdate()->get()->all() as $row) {
            if (! array_key_exists($row->tool_id, $tools)) {
                $row->delete();

                continue;
            }
            $row->instructor_first = $tools[$row->tool_id];
            $row->unlock_seconds = $access->toolUnlockSeconds[$row->tool_id] ?? null;
            if ($row->isDirty()) {
                $row->save();
            }
            unset($tools[$row->tool_id]);
        }
        foreach ($tools as $key => $instructorFirst) {
            (new CourseAccessTool(['course_id' => $course->id, 'tool_id' => $key, 'instructor_first' => $instructorFirst, 'unlock_seconds' => $access->toolUnlockSeconds[$key] ?? null]))->save();
        }
    }

    /**
     * The three columns of what a course's classes' registrations open.
     *
     * @param  EventAccess  $access  The arrangement.
     * @return array<string, int|bool>
     */
    private static function accessColumns(EventAccess $access): array
    {
        return [
            'access_starts_before_seconds' => $access->startsBeforeSeconds,
            'access_ends_after_seconds' => $access->endsAfterSeconds,
            'instructor_first_at_outside_doors' => $access->instructorFirstAtOutsideDoors,
        ];
    }

    /**
     * The row keys of the categories named, each once, in the order named.
     *
     * @param  list<string>  $ids  The categories' public ids.
     * @param  list<int>  $current  The course's categories as they stand, which may be retired since.
     * @return list<int>|Refusal A refusal with code `unknownReference` naming `categoryIds` for a category
     *                           not on record, or retired and not among the course's.
     */
    private function categoryKeys(array $ids, array $current): array|Refusal
    {
        $keys = [];
        foreach ($ids as $id) {
            $category = $this->categories->find($id);
            if ($category === null || ($category->retired && ! in_array($category->key, $current, true))) {
                return new Refusal(RefusalCode::UnknownReference, 'That names nothing on record that is in use.', 'categoryIds names nothing on record that is in use.', ['categoryIds' => 'No category in use has the id '.$id.'.']);
            }
            $keys[] = $category->key;
        }

        return array_values(array_unique($keys));
    }
}
