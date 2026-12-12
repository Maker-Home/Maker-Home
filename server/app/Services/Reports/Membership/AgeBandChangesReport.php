<?php

declare(strict_types=1);

namespace App\Services\Reports\Membership;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\People\PersonAges;
use App\Contracts\Reports\PeopleRows;
use App\Contracts\Reports\ReportDefinition;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\People\Person;
use App\Services\People\AgeBandNotices;
use App\Support\Memberships\Money;
use App\Support\People\AgeBand;
use App\Support\People\PeopleSettings;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The members about to change age band, on a day (docs/design.md AGE-9, AGE-7, AGE-2): a row for each
 * member on the day whose birthday that starts another band falls after it and within the days asked,
 * with the day, the age they turn and the band it starts. The birthday is the one the notice ahead of it
 * reads ({@see AgeBandNotices::birthday()}), a birthday on 29 February coming on 1 March in a year
 * without one, and the bands are those set when it is run ({@see PersonAges::listBands()}); neither is worked
 * out a second way. A member is who the one place the reports count members says
 * ({@see MemberCounts::isMember()}), in good standing or in grace at the end of the day.
 *
 * It holds personal data. Its permission is the list of memberships'. A row tells a person's birthday, of
 * the class of a date of birth, so a row is given only to a caller who sees a date of birth on its person
 * (SEC-10). Only the people with a date of birth that could give such a birthday are read, a batch at a
 * time, with each batch's standings, so its statements grow with the batches and never with each person: it
 * is heavy, and runs in the background.
 */
final readonly class AgeBandChangesReport implements PeopleRows, ReportDefinition
{
    /** The most days that may be asked. */
    public const int MOST_DAYS = 365;

    /** How many people are read together. */
    private const int BATCH = 500;

    /**
     * @param  PersonAges  $ages  The bands.
     * @param  AgeBandNotices  $notices  The day a person turns an age.
     * @param  MembershipStatuses  $standings  Where each person stood at the end of the day.
     * @param  SettingsReader  $settings  The days the notice is sent ahead.
     */
    public function __construct(
        private PersonAges $ages,
        private AgeBandNotices $notices,
        private MembershipStatuses $standings,
        private SettingsReader $settings,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'ageBandChanges';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Members about to change age band';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'The members on a day whose birthday within some days after it starts another age band, with the day, the age they turn and the band.';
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
            new ReportNumber('Person', 'Each person in good standing or in grace at the end of the day, as every report counts members, with a date of birth on record and a birthday after the day and within the days asked on which they turn the first age of an age band. A merged record is in no row.'),
            new ReportNumber('Birthday', 'The day they turn that age, in the organization\'s days. A birthday on 29 February comes on 1 March in a year without one, as their age is counted.'),
            new ReportNumber('Turns', 'The age they turn on it.'),
            new ReportNumber('Band', 'The age band that starts on it, named by the ages it holds, as the bands are set when the report is run. Its rules apply from that day.'),
        ];
    }

    /**
     * The days ahead.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('days', 'How many days after the day to look, a whole number from 1 to '.self::MOST_DAYS.'; the days the notice of a new band is sent ahead where none is given.'),
        ];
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
            new ReportColumn('birthday', 'Birthday', ReportColumnType::Date, VisibilityClass::Private),
            new ReportColumn('turns', 'Turns', ReportColumnType::Integer, VisibilityClass::Private),
            new ReportColumn('band', 'Band', ReportColumnType::Text, VisibilityClass::Private),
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
     * It is heavy: it reads the people born in each band's window a batch at a time.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return true;
    }

    /**
     * A row tells a person's birthday, which is of the class of a date of birth.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Private;
    }

    /**
     * A past day tells where each person stood then, which is of the class its rows already ask.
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
     * A row for each birthday that starts a band within the days, by the day, then the name. A number of
     * days that is not a whole number from 1 to the most finds none.
     *
     * @param  ReportQuery  $query  The day, the moment and the days.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $asked = $query->parameter('days') ?? (string) $this->settings->integer(PeopleSettings::AGE_BAND_NOTICE_DAYS);
        if (preg_match('/^[0-9]{1,3}$/', $asked) !== 1 || (int) $asked < 1 || (int) $asked > self::MOST_DAYS) {
            return [];
        }
        $after = $query->to;
        $through = CarbonImmutable::parse($after)->addDays((int) $asked)->format('Y-m-d');
        $starting = array_values(array_filter($this->ages->listBands(), static fn (AgeBand $band): bool => $band->from > 0));
        if ($starting === []) {
            return [];
        }
        $people = Person::query()->whereNull('merged_into_person_id')->where(static function (Builder $born) use ($starting, $after, $through): void {
            foreach ($starting as $band) {
                // A day wider on the far side; each birthday is then counted as the age is.
                $born->orWhereBetween('date_of_birth', [
                    CarbonImmutable::parse($after)->subYearsNoOverflow($band->from)->format('Y-m-d'),
                    CarbonImmutable::parse($through)->subYearsNoOverflow($band->from)->addDay()->format('Y-m-d'),
                ]);
            }
        })->orderBy('id');
        $found = [];
        foreach ($people->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Person> $batch */
            $batch = array_values($chunk->all());
            $standings = $this->standings->getPersonStatusesAt($batch, $query->at);
            foreach ($batch as $person) {
                if (! MemberCounts::isMember($standings[$person->id] ?? null)) {
                    continue;
                }
                foreach ($starting as $band) {
                    $day = $this->notices->birthday($person, $band->from)?->format('Y-m-d');
                    if ($day !== null && $day > $after && $day <= $through) {
                        $found[] = ['person' => $person, 'day' => $day, 'band' => $band];
                    }
                }
            }
        }
        usort($found, static fn (array $one, array $other): int => [$one['day'], $one['person']->display_name, $one['person']->id] <=> [$other['day'], $other['person']->display_name, $other['person']->id]);
        $rows = [];
        foreach ($found as $birthday) {
            $rows[] = new ReportRowValues($birthday['person']->publicId(), [
                'displayName' => $birthday['person']->display_name,
                'birthday' => $birthday['day'],
                'turns' => $birthday['band']->from,
                'band' => AgeBandWords::of($birthday['band']),
            ]);
            if (count($rows) > $limit) {
                break;
            }
        }

        return $rows;
    }
}
