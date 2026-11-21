<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Reports\ListReport;
use App\Contracts\Reports\SortedReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\Standing;
use App\Enums\People\PersonSort;
use App\Enums\People\SavedMethodFilter;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Http\Requests\People\ListPeopleRequest;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\People\PersonCourseFilters;
use App\Services\People\PersonListing;
use App\Support\Memberships\Money;
use App\Support\People\PersonFilter;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\Reports\ReportSort;

/**
 * The list of people, declared as a report (docs/design.md REP-3, ADM-1), so it can be saved as a view,
 * exported and sent on a schedule: everyone on file on a day, with where each stood at that day's end.
 * It needs the permission that lists people, and holds personal data. Standings are derived a batch
 * of people at a time (MEM-6), so a run costs a few reads for each batch and not for each person.
 *
 * It takes every filter of the list of people and each of its orders, by the list's own names, and reads
 * its rows through the list's own query ({@see PersonListing::query()}), each value checked by the
 * list's own rules, so a view of the list keeps what the list was filtered by. The standing is where
 * each stood at the run's moment, and takes `none` for those with no membership; every other filter is
 * as the list reads it, now. A course keeps to its people as the list's caller who lists every person is
 * given them ({@see PersonCourseFilters::forCourse()}), each batch held to the course's rule; whether
 * they completed it is asked only with a course on record, and a run given it without one, or given a
 * course not on record, finds no rows. A report is kept, shared and sent, so each filter asks for
 * everyone what the list asks for each record: a course asks the permission that shows standing,
 * whatever its roster scope, whether they completed it the holdings of every certification, and a
 * coming registration every event's registrations. Words are found in both names and in the address
 * messages go to, as the list finds them for a caller who sees that address for everyone, and the search asks that of whoever runs
 * it, since a run is worked for no caller. Each filter and order says the class of the person's field it
 * reads, or the permission it asks, as the list does, and a run for a day before today tells the day each person came on file, which is of the class
 * `admin`, so each is refused to a caller who does not see it for everyone (SEC-10).
 */
final readonly class PeopleListReport implements ListReport, SortedReport
{
    /** What a person stands as who has no membership. */
    public const string NO_STANDING = 'none';

    /** How many people have their standing derived together. */
    private const int BATCH = 500;

    /**
     * @param  MembershipStandings  $standings  Where a person stood at a moment.
     * @param  MembershipDays  $days  The day a record was made.
     * @param  PersonListing  $listing  The list's own query.
     * @param  ListFilters  $filters  Checks the values by the list's rules.
     * @param  PersonCourseFilters  $courses  The course named, and the list's filter for its people.
     */
    public function __construct(
        private MembershipStandings $standings,
        private MembershipDays $days,
        private PersonListing $listing,
        private ListFilters $filters,
        private PersonCourseFilters $courses,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'peopleList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'People';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Everyone on file on a day, with where each stood at the end of it.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [
            new ReportNumber('On file', 'A person is on file from the day their record was created. A record merged into another is not on file; the person it was merged into is.'),
            new ReportNumber('Standing', 'Where the person stood at the end of the day, or now for today, from the memberships that covered them then and any suspension: the best of them, or none where nothing covered them.'),
        ];
    }

    /**
     * The filters of the list of people.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        $yesOrNo = ['true', 'false'];

        return [
            new ReportParameter('standing', 'Only the people who stood so, or none for those with no membership.', [...array_map(static fn (Standing $standing): string => $standing->value, Standing::cases()), self::NO_STANDING], filters: VisibilityClass::Account),
            new ReportParameter('planId', 'Only the people with a membership on this plan now, by its id.', filters: VisibilityClass::Account),
            new ReportParameter('suspended', 'Only the people who are suspended now, with true; only those who are not, with false.', $yesOrNo, filters: VisibilityClass::Account),
            new ReportParameter('hasSignIn', 'Only the people who have a sign-in, with true; only those who have none, with false.', $yesOrNo, filters: VisibilityClass::SignIn),
            new ReportParameter('hasChatAccount', 'Only the people who have an account tied at a chat transport, with true; only those who have none, with false.', $yesOrNo, filters: VisibilityClass::Profile),
            new ReportParameter('savedMethod', 'Only the people whose saved payment method is so now.', array_map(static fn (SavedMethodFilter $filter): string => $filter->value, SavedMethodFilter::cases()), asks: Permission::MoneyPaymentMethodView),
            new ReportParameter('holdsCertificationsToEnter', 'Only the people who hold every certification required to enter now, with true; only those who do not, with false.', $yesOrNo, asks: Permission::CertificationsHoldingView),
            new ReportParameter('course', 'Only the people of this course, by its id: everyone registered for a class of it and, where its roster scope is notCompleted, every member in good standing who has not completed it.', filters: VisibilityClass::Name, asks: Permission::MembersMembershipView),
            new ReportParameter('courseCompleted', 'Only the people of the course who have completed it now, with true; only those who have not, with false. It is given with course.', $yesOrNo, asks: Permission::CertificationsHoldingView),
            new ReportParameter('hasComingRegistration', 'Only the people who have a coming registration, with true; only those who have none, with false.', $yesOrNo, asks: Permission::EventsRegistrationViewAll),
            new ReportParameter('search', 'Words each found in the display name, the legal name or the email address, two characters or more.', filters: VisibilityClass::Name, asks: VisibilityClass::Profile->seenWith()),
        ];
    }

    /**
     * The orders of the list of people, each on the field the list sorts it by.
     *
     * @return list<ReportSort>
     */
    #[\Override]
    public function sorts(): array
    {
        return array_map(static fn (PersonSort $sort): ReportSort => new ReportSort($sort->value, $sort->visibility()), PersonSort::cases());
    }

    /**
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('displayName', 'Display name', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('legalName', 'Legal name', ReportColumnType::Text, VisibilityClass::Profile),
            new ReportColumn('dateOfBirth', 'Date of birth', ReportColumnType::Date, VisibilityClass::Age),
            new ReportColumn('standing', 'Standing', ReportColumnType::Text, VisibilityClass::Account),
            new ReportColumn('onFileSince', 'On file since', ReportColumnType::Date, VisibilityClass::Admin),
        ];
    }

    /**
     * It is run for a day.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Day;
    }

    /**
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that lists people.
     */
    #[\Override]
    public function permission(): Permission
    {
        return Permission::MembersPersonList;
    }

    /**
     * It holds personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * What its list's operation asks for everyone: the name of everyone.
     *
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function listClasses(): array
    {
        return [VisibilityClass::Name];
    }

    /**
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * A row tells a person's name.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
    }

    /**
     * A past day tells the day each person came on file, which the person's record keeps for admins.
     */
    #[\Override]
    public function pastDayClass(): VisibilityClass
    {
        return VisibilityClass::Admin;
    }

    /**
     * It has no money column.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * The people on file at the query's moment that the list's filters keep, in the list's order, their
     * standings derived a batch at a time. Values the list would refuse find no rows.
     *
     * @param  ReportQuery  $query  The day, the filters and the order.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $only = $query->parameter('standing');
        // The standing is where each stood at the run's moment, and takes none, so the list's rule is not its rule.
        $listed = array_diff_key($query->parameters, ['standing' => true]);
        if (! $this->filters->accepts(new ListPeopleRequest, $query->sort === null ? $listed : [...$listed, 'sort' => $query->sort])) {
            return [];
        }
        $filter = $this->filterOf($query);
        if ($filter === null) {
            return [];
        }
        $rows = [];
        $people = $this->listing->query($filter)->where('created_at', '<=', $query->atText());
        foreach ($people->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Person> $read */
            $read = array_values($chunk->all());
            // The people of a course are held to its rule a batch at a time, as the list holds a page.
            $batch = $filter->among === null ? $read : $filter->among->kept($read);
            $standings = $this->standings->peopleAt($batch, $query->at);
            foreach ($batch as $person) {
                $standing = ($standings[$person->id] ?? null)->value ?? self::NO_STANDING;
                if ($only !== null && $standing !== $only) {
                    continue;
                }
                $rows[] = new ReportRowValues($person->publicId(), [
                    'displayName' => $person->display_name,
                    'legalName' => $person->legal_name,
                    'dateOfBirth' => $person->date_of_birth,
                    'standing' => $standing,
                    'onFileSince' => $this->days->dayOf($person->created_at),
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * The list's filter for a query's values, already accepted, but for the standing, kept to the course
     * named; null where it keeps nobody: whether they completed a course asked without one, or a course
     * not on record.
     *
     * @param  ReportQuery  $query  The query.
     */
    private function filterOf(ReportQuery $query): ?PersonFilter
    {
        $search = $query->parameter('search');
        $planId = $query->parameter('planId');
        $savedMethod = $query->parameter('savedMethod');
        $sort = $query->sort;
        $yes = static fn (string $name): ?bool => $query->parameter($name) === null ? null : $query->parameter($name) === 'true';
        $words = $search === null ? [] : preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY);
        $courseId = $query->parameter('course');
        $completed = $yes('courseCompleted');
        $course = $this->courses->course($courseId);
        if (($courseId !== null && ! $course instanceof Course) || ($courseId === null && $completed !== null)) {
            return null;
        }

        return $this->courses->forCourse(new PersonFilter(
            words: $words === false ? [] : $words,
            searchesProfile: true,
            planId: $planId,
            suspended: $yes('suspended'),
            hasSignIn: $yes('hasSignIn'),
            hasChatAccount: $yes('hasChatAccount'),
            sort: $sort === null ? PersonSort::DisplayName : PersonSort::from($sort),
            savedMethod: $savedMethod === null ? null : SavedMethodFilter::from($savedMethod),
            holdsCertificationsToEnter: $yes('holdsCertificationsToEnter'),
            hasComingRegistration: $yes('hasComingRegistration'),
        ), $course instanceof Course ? $course : null, $completed);
    }
}
