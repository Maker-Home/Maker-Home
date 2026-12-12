<?php

declare(strict_types=1);

namespace App\Services\Reports\Membership;

use App\Contracts\Reports\PeopleRows;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Tasks\Details\GuardianMissing;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The young members with no guardian on record, as things stand (docs/design.md AGE-9, AGE-8, QUE-3): a
 * row for each item of the guardian missing task list, read from the task list's own rule
 * ({@see GuardianMissing::list()}) and from nothing else, so the report and the task list never differ. It
 * gives the person's name, how their age is known, and the day since which the item stands, as the task list
 * gives it. Who is under 18 is decided by the one place that decides it, which the task list asks.
 *
 * It holds personal data. Its permission is the list of memberships'. A row tells that its person is under
 * 18, a fact of their age, so a row is given only to a caller who sees a date of birth on its person
 * (SEC-10). It reads the present and takes no day. A run reads the few statements the task list reads.
 */
final readonly class YoungMembersWithoutGuardianReport implements PeopleRows, ReportDefinition
{
    /** How an age is known, by the first of the three on record. */
    public const string BY_DATE_OF_BIRTH = 'Date of birth';

    /** An age saved on the person in place of a date of birth. */
    public const string BY_SAVED_AGE = 'Saved age';

    /** The age band a plan added them as. */
    public const string BY_PLAN_BAND = 'Plan\'s age band';

    /**
     * @param  GuardianMissing  $taskList  The task list's rule.
     * @param  MembershipDays  $days  The day each item stands since.
     */
    public function __construct(
        private GuardianMissing $taskList,
        private MembershipDays $days,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'youngMembersWithoutGuardian';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Young members with no guardian on record';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'The members under 18 with no guardian on record, as they stand when it is run: the people the Guardian missing list holds.';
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
            new ReportNumber('Person', 'Each task of the Guardian missing list when the report is run: a person a membership that has not ended covers, as holder or in a household, who is under 18 and has no guardian on record. A person with no age on record is not taken as under 18. A merged record is in no row.'),
            new ReportNumber('Age known by', 'What makes them under 18, the first of the three on record: their date of birth; else the age saved on them; else the age band a plan added them as, while their place on it is open.'),
            new ReportNumber('Since', 'The day the item stands since, as the list gives it: the latest of the day the person was recorded, the day they last lost a guardian, and the day the newest membership that covers them began to.'),
        ];
    }

    /**
     * It takes none.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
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
            new ReportColumn('displayName', 'Display name', ReportColumnType::Text),
            new ReportColumn('ageKnownBy', 'Age known by', ReportColumnType::Text, VisibilityClass::Private),
            new ReportColumn('since', 'Since', ReportColumnType::Date, VisibilityClass::Account),
        ];
    }

    /**
     * It reads the present.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Now;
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
     * The permission that lists the memberships.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersMembershipView];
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
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * A row tells that its person is under 18, which is of the class of a date of birth.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Private;
    }

    /**
     * It is never run for a day before today.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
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
     * A row for each item of the task list, in the task list's order.
     *
     * @param  ReportQuery  $query  The present.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $rows = [];
        foreach ($this->taskList->list() as $item) {
            $person = $item->person ?? throw new \LogicException('A task of the Guardian missing list is about a person.');
            $rows[] = new ReportRowValues($person->publicId(), [
                'displayName' => $person->display_name,
                'ageKnownBy' => self::knownBy($person),
                'since' => $this->days->dayOf($item->since),
            ]);
            if (count($rows) > $limit) {
                break;
            }
        }

        return $rows;
    }

    /**
     * How a young person's age is known: the first on record of the three the one place reads.
     *
     * @param  Person  $person  The person.
     */
    private static function knownBy(Person $person): string
    {
        return match (true) {
            $person->date_of_birth !== null => self::BY_DATE_OF_BIRTH,
            $person->statedAge() !== null => self::BY_SAVED_AGE,
            default => self::BY_PLAN_BAND,
        };
    }
}
