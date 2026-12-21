<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\People\PersonRepository;
use App\Contracts\Reports\ListReport;
use App\Contracts\Reports\SortedReport;
use App\Contracts\Reports\WholeReport;
use App\Contracts\Sessions\CategoryRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Programs\ProgramSort;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Enums\Sessions\ProgramType;
use App\Http\Requests\Programs\ListProgramsRequest;
use App\Http\Requests\RetiredFilter;
use App\Models\Programs\Program;
use App\Services\Demand\Demand;
use App\Services\Programs\ProgramResources;
use App\Services\Programs\Programs;
use App\Services\SessionRequests\LastSessions;
use App\Services\SessionRequests\NextSessions;
use App\Services\Sessions\PricingLevels;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\Reports\ReportSort;
use App\Support\Sessions\PricingLevelDetails;

/**
 * The list of programs, declared as a report (docs/design.md REP-3, ADM-1, EVT-17), so it can be saved as
 * a view, exported and sent on a schedule: every program that is on file by the end of a day, those not retired or the retired ones alone,
 * by name, or in another of the list's orders, under the filters of the list `listPrograms` by the same names. It reads its rows through the
 * list's own query ({@see Programs::listQuery()}), each value checked by the list's own rules, and each
 * value from what the list's answer reads it from ({@see ProgramResources::programs()}): the prices, the
 * length and the seats from the program, its last session and its next session as the list works them out, and its demand by the
 * same rule the list's filters keep to, so whether it needs a teacher is as the list says now. It needs
 * the permission that views programs, and holds no personal data: a row is about a program and names nobody.
 *
 * The filters on demand are taken only from a reader of every program's demand, as the list takes them,
 * and the demand's two columns are given only to such a reader. The filter on a person's list of programs
 * they teach asks the permission that shows every program's instructors: a report is kept, shared and sent,
 * so it is never given the list's exception for the caller's own person. A member reaches the programs of
 * their own audience alone, and the list gives them those alone; the report is run only by a caller who
 * holds the permission for every program ({@see WholeReport}).
 */
final readonly class ProgramListReport implements ListReport, SortedReport, WholeReport
{
    /** How many programs are read at once. */
    private const int BATCH = 500;

    /**
     * @param  Programs  $programs  The list's own query.
     * @param  NextSessions  $next  Each program's next session, as the list gives it.
     * @param  LastSessions  $last  Each program's last session, as the list gives it.
     * @param  Demand  $demand  Each program's demand, as the list gives it.
     * @param  PersonRepository  $people  The person a filter names.
     * @param  ListFilters  $filters  Checks the filters by the list's own rules.
     * @param  PricingLevels  $levels  Each program's pricing levels.
     * @param  CategoryRepository  $categories  The category a filter names.
     */
    public function __construct(
        private Programs $programs,
        private NextSessions $next,
        private LastSessions $last,
        private Demand $demand,
        private PersonRepository $people,
        private ListFilters $filters,
        private PricingLevels $levels,
        private CategoryRepository $categories,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'programList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Programs';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every program not retired on file by the end of a day, with its prices, its length, its seats, when it was last offered and its next session. Each program\'s last and next session and its demand are shown as they are now, even for a past day.';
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
            new ReportNumber('Duration', 'How long a class of it runs, in minutes, a part of a minute counted as a whole one; empty where it is not set.'),
            new ReportNumber('Last offered', 'When its last session that has started began, a class\'s or an event\'s; empty for a program never offered.'),
            new ReportNumber('Next session', 'When its next session coming starts, a class\'s or an event\'s; empty for a program with none.'),
            new ReportNumber('Needs a teacher', 'Its demand has reached the number the setting says, and no class of it is coming.'),
            new ReportNumber('Unmet demand', 'Of its last classes, as many as the setting says began with a place still waiting.'),
        ];
    }

    /**
     * The filters of the list of programs, by their names there.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('search', 'Only the programs whose name holds every word, case ignored.'),
            new ReportParameter('scheduled', 'Only the programs with a class coming, with true; only those with none, with false.', ['true', 'false']),
            new ReportParameter('needsTeacher', 'Only the programs that need a teacher, with true; only those that do not, with false.', ['true', 'false'], asks: Permission::EventsDemandView),
            new ReportParameter('unmetDemand', 'Only the programs with unmet demand, with true; only those without, with false.', ['true', 'false'], asks: Permission::EventsDemandView),
            new ReportParameter('needsMoreInstructors', 'Only the programs that need more instructors, with true; only those that do not, with false.', ['true', 'false']),
            new ReportParameter(RetiredFilter::FIELD, 'Only the programs retired, with true; only those not retired, with false or left out.', ['true', 'false']),
            new ReportParameter('instructorId', 'Only the programs this person is on the list of instructors of, by their id.', asks: Permission::EventsProgramInstructorView),
            new ReportParameter('categoryId', 'Only the programs that name this category, by its id.'),
            new ReportParameter('type', 'Only the programs of this type: class or event.', array_map(static fn (ProgramType $type): string => $type->value, ProgramType::cases())),
        ];
    }

    /**
     * The orders of the list of programs, none of them on anything of a person.
     *
     * @return list<ReportSort>
     */
    #[\Override]
    public function sorts(): array
    {
        return array_map(static fn (ProgramSort $sort): ReportSort => new ReportSort($sort->value), ProgramSort::cases());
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
            new ReportColumn('name', 'Name', ReportColumnType::Text),
            new ReportColumn('pricingLevels', 'Pricing levels', ReportColumnType::Integer),
            new ReportColumn('memberPrice', 'A member\'s price', ReportColumnType::Money),
            new ReportColumn('nonmemberPrice', 'A nonmember\'s price', ReportColumnType::Money),
            new ReportColumn('materialsFee', 'Materials fee', ReportColumnType::Money),
            new ReportColumn('durationMinutes', 'Duration', ReportColumnType::Integer),
            new ReportColumn('seats', 'Seats', ReportColumnType::Integer),
            new ReportColumn('lastSessionAt', 'Last offered', ReportColumnType::Text),
            new ReportColumn('nextSessionAt', 'Next session', ReportColumnType::Text),
            new ReportColumn('needsTeacher', 'Needs a teacher', ReportColumnType::Boolean, shownWith: Permission::EventsDemandView),
            new ReportColumn('unmetDemand', 'Unmet demand', ReportColumnType::Boolean, shownWith: Permission::EventsDemandView),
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
     * The permission that views programs.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsProgramView];
    }

    /**
     * It holds no personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return false;
    }

    /**
     * Its list's operation asks nothing for everyone beside the report's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function listPermissions(): array
    {
        return [];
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
     * No row is about a person; the class is a name's, asked of none.
     */
    #[\Override]
    public function rowClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * A past day tells when each program was made, which the list shows already.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * Its money is not totaled: a price is not a sum.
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
     * The programs not retired on file at the query's moment that the list's filters keep, in the list's
     * order asked, by name where none is, read a batch at a time, each batch's last and next classes and
     * demand read together. A filter the list
     * would refuse finds none, and a person or a category not on file finds none, as the list does.
     *
     * @param  ReportQuery  $query  The day, and the list's filters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        if (! $this->filters->accepts(new ListProgramsRequest, $query->sort === null ? $query->parameters : [...$query->parameters, 'sort' => $query->sort])) {
            return [];
        }
        $instructorId = $query->parameter('instructorId');
        $instructor = $instructorId === null ? null : $this->people->find($instructorId);
        if ($instructorId !== null && $instructor === null) {
            return [];
        }
        $categoryId = $query->parameter('categoryId');
        $category = $categoryId === null ? null : $this->categories->find($categoryId);
        if ($categoryId !== null && $category === null) {
            return [];
        }
        $search = $query->parameter('search');
        $words = $search === null ? [] : preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY);
        $programs = $this->programs->listQuery(
            null,
            self::flag($query->parameter('scheduled')),
            self::flag($query->parameter('needsTeacher')),
            self::flag($query->parameter('unmetDemand')),
            self::flag($query->parameter('needsMoreInstructors')),
            $instructor?->id,
            $words === false ? [] : $words,
            $query->sort === null ? ProgramSort::Name : ProgramSort::from($query->sort),
            $query->parameter(RetiredFilter::FIELD) === 'true',
            $category?->key,
            ProgramType::tryFrom($query->parameter('type') ?? ''),
        )->where('programs.created_at', '<=', $query->atText());
        $rows = [];
        foreach ($programs->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Program> $batch */
            $batch = array_values($chunk->all());
            $next = $this->next->of($batch);
            $last = $this->last->of($batch);
            $demand = $this->demand->of($batch);
            $levels = $this->levels->ofPrograms(array_map(static fn (Program $program): int => $program->id, $batch));
            foreach ($batch as $program) {
                // The prices are its first level's, which is its only one where it offers one (EVT-43).
                $offered = array_values(array_filter($levels[$program->id], static fn (PricingLevelDetails $level): bool => ! $level->retired));
                $rows[] = new ReportRowValues(null, [
                    'name' => $program->name,
                    'pricingLevels' => count($offered),
                    'memberPrice' => ($offered[0] ?? null)?->memberPrice,
                    'nonmemberPrice' => ($offered[0] ?? null)?->nonmemberPrice,
                    'materialsFee' => ($offered[0] ?? null)?->materialsFee,
                    'durationMinutes' => self::minutes($program->lengthSeconds()),
                    'seats' => $program->seats,
                    'lastSessionAt' => self::moment($last[$program->id]->startsAt ?? null),
                    'nextSessionAt' => self::moment($next[$program->id]->startsAt ?? null),
                    'needsTeacher' => $demand[$program->id]->needsTeacher ?? null,
                    'unmetDemand' => $demand[$program->id]->unmetDemand ?? null,
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * A length in whole minutes, a part of a minute counted as one; null for none.
     *
     * @param  ?int  $seconds  The length, in seconds.
     */
    private static function minutes(?int $seconds): ?int
    {
        return $seconds === null ? null : intdiv($seconds + 59, 60);
    }

    /**
     * A filter of true or false, already accepted; null where it was left out.
     *
     * @param  ?string  $value  The value.
     */
    private static function flag(?string $value): ?bool
    {
        return $value === null ? null : $value === 'true';
    }

    /**
     * A moment as a cell writes it, in UTC; null for none.
     *
     * @param  ?\DateTimeInterface  $moment  The moment.
     */
    private static function moment(?\DateTimeInterface $moment): ?string
    {
        return $moment === null ? null : \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
