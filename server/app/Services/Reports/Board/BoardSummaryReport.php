<?php

declare(strict_types=1);

namespace App\Services\Reports\Board;

use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\Reports\RowPermissionReport;
use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Events\EventState;
use App\Enums\Memberships\Standing;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Courses\Course;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\ClassDemand\ClassDemand;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlans;
use App\Services\Recovery\Reports\RecoveryResultsReport;
use App\Services\Reports\Events\EventActivityReport;
use App\Services\Reports\Money\IncomeByTypeReport;
use App\Services\Reports\Money\MoneyReportWords;
use App\Services\Reports\ReportEngine;
use App\Support\Memberships\Money;
use App\Support\Memberships\PersonStanding;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;

/**
 * The board summary (docs/design.md REP-4, REP-1, REP-2, REP-9, REP-10): one page of lines for a span of
 * days, each given for the period and then for the period of the same length just before it
 * ({@see ReportEngine::previousOf()}), so each can be read beside the last. Its sections are the members,
 * by plan and standing at the period's end, with the joins, the departures and the net change; the income,
 * by account and currency; the failed payments and their recovery; and the classes, with each course not
 * meeting demand at the period's end.
 *
 * Each figure is the figure its own report gives for the same days and moment, asked of that report's
 * definition and never worked out a second way (REP-1): {@see IncomeByTypeReport},
 * {@see RecoveryResultsReport}, {@see EventActivityReport}, and the demand board's rule
 * ({@see ClassDemand::unmetAt()}). Standing is the one decider's ({@see MembershipStandings}), read a batch
 * of people at a time at the three moments the two periods need.
 *
 * A row names nobody, and yet tells of everyone's memberships, money and classes, so it is given only to a
 * caller who lists every membership ({@see WholeReport}); a figure of money or of classes is shown only to
 * a reader who holds that section's own permission for every record, and is empty otherwise, by the
 * engine's one mechanism ({@see ReportColumn::$shownWith}), and the figure of a course not meeting demand
 * only to a reader who sees every course's demand. A line that exists only because of such figures, one
 * for each account that took money and one for each course not meeting demand, is left out whole for a
 * reader without that permission ({@see ReportRowValues::$shownWith}), so it names nothing they may not
 * be told; the fixed lines stay, their figures empty. A line of the income that holds sales read in from a
 * register, and a currency's total over one, asks the permission that reads those sales, as income by
 * type's row of them does. It is heavy, since it runs five readers. It
 * stores nothing.
 */
final readonly class BoardSummaryReport implements RowPermissionReport, WholeReport
{
    /** How many people are read together. */
    private const int BATCH = 500;

    /** The most rows a report it reads is asked for: every row, since a figure is over all of them. */
    private const int EVERY_ROW = PHP_INT_MAX - 1;

    /** The section of the members. */
    public const string MEMBERS = 'Members';

    /** The section of the income. */
    public const string INCOME = 'Income';

    /** The section of the failed payments. */
    public const string FAILED_PAYMENTS = 'Failed payments';

    /** The section of the classes. */
    public const string CLASSES = 'Classes';

    /** The words of a line for the period. */
    public const string THIS_PERIOD = 'This period';

    /** The words of a line for the period before. */
    public const string PERIOD_BEFORE = 'Period before';

    /** The start of the words of a line of a course not meeting demand. */
    public const string NOT_MEETING_DEMAND = 'Not meeting demand: ';

    /** The standings a member is counted in, with the words of each on a line. */
    private const array MEMBER_STANDINGS = ['good' => 'good standing', 'grace' => 'grace'];

    /**
     * @param  MembershipStandings  $standings  Where each person stood at a moment.
     * @param  MembershipPlans  $plans  The plan each membership was on at a moment.
     * @param  ReportEngine  $engine  The period just before.
     * @param  IncomeByTypeReport  $income  The income by account.
     * @param  RecoveryResultsReport  $recovery  The failed payments and their recovery.
     * @param  EventActivityReport  $events  What each event did.
     * @param  ClassDemand  $demand  Whether each course was meeting demand at a moment.
     * @param  MembershipDays  $days  The moment a day starts at.
     */
    public function __construct(
        private MembershipStandings $standings,
        private MembershipPlans $plans,
        private ReportEngine $engine,
        private IncomeByTypeReport $income,
        private RecoveryResultsReport $recovery,
        private EventActivityReport $events,
        private ClassDemand $demand,
        private MembershipDays $days,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'boardSummary';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Board summary';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'One page for the board: members by plan and standing, joins and departures, income by type, failed payments and their recovery, and class activity, each beside the period before. Sales at a register are counted with the rest.';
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
            new ReportNumber('Period', 'This period is the days the report is run for. The period before is as many days, ending the day before it starts. Each line is given for both.'),
            new ReportNumber('Plan and standing', 'The people whose membership was in good standing, or in grace, at the end of the period, by the plan the membership their standing comes from was on then. A plan is named as it is now. A merged record counts for nobody.'),
            new ReportNumber('Joins', 'The people in neither good standing nor grace at the start of the period\'s first day who are in one of them at its end.'),
            new ReportNumber('Departures', 'The people in good standing or grace at the start of the period\'s first day who are in neither at its end. A person who joined and left inside the period is in neither count, so the members at the start, the joins and the departures add up to the members at the end.'),
            new ReportNumber('Net change', 'Joins less departures.'),
            new ReportNumber('Income', 'For each account and currency, the net of the days of the period, as the report of income by type gives it, its months added together. '.MoneyReportWords::ACCOUNT.' '.MoneyReportWords::NET.' The total is every account\'s net, for each currency apart.'),
            new ReportNumber('Failed payments', 'The cases of failed payments opened in the period, all causes together, as the report of recovery results gives them: the cases opened, recovered, ended unpaid and still open, and what failed, what was recovered, what is at risk and what was lost.'),
            new ReportNumber('Classes', 'The events whose first meeting started in the period, as the report of event activity gives them: those held, not canceled by the end of the period; those canceled; and their registrations, check-ins and no-shows.'),
            new ReportNumber('Not meeting demand', 'Each course not retired that was not meeting demand at the end of the period, by the demand board\'s rule: of its last classes that had started by then, as many as the setting says, as many as the other setting says began with people still on the waiting list. Its figure is how many of its last classes began so, at the end of each period.'),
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
     * Its columns: what a line is, then a figure column for each section's figures, filled only on its
     * section's lines. The figure of a course not meeting demand has a column of its own, shown only to a
     * reader who sees every course's demand, as a course's own answer shows it.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('section', 'Section', ReportColumnType::Text),
            new ReportColumn('line', 'Line', ReportColumnType::Text),
            new ReportColumn('period', 'Period', ReportColumnType::Text),
            new ReportColumn('members', 'Members', ReportColumnType::Integer),
            new ReportColumn('classes', 'Classes', ReportColumnType::Integer, shownWith: Permission::EventsEventViewAll),
            new ReportColumn('cases', 'Cases', ReportColumnType::Integer, shownWith: Permission::MoneyRecoveryList),
            new ReportColumn('amount', 'Amount', ReportColumnType::Money, shownWith: Permission::MoneyPaymentList),
            new ReportColumn('recoveryAmount', 'Recovery amount', ReportColumnType::Money, shownWith: Permission::MoneyRecoveryList),
            new ReportColumn('classesWaiting', 'Classes waiting', ReportColumnType::Integer, shownWith: Permission::EventsDemandView),
        ];
    }

    /**
     * It is run over a period.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Period;
    }

    /**
     * It compares no periods by the engine's totals: its own lines carry the period before.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that lists the memberships, held for every record.
     */
    #[\Override]
    public function permission(): Permission
    {
        return Permission::MembersMembershipList;
    }

    /**
     * The permissions its lines ask: the payments' for a line of income, that of the sales read in from a
     * register for a line of theirs, and the demand's for a course not meeting it.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function rowPermissions(): array
    {
        return [Permission::MoneyPaymentList, Permission::MoneyOutsideSaleView, Permission::EventsDemandView];
    }

    /**
     * It names nobody.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return false;
    }

    /**
     * It is heavy: it runs five readers.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return true;
    }

    /**
     * No row is about a person; the class is a name's, asked of none.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
    }

    /**
     * A past period tells nothing of a person.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It totals no column: its lines are not added up.
     *
     * @param  ReportQuery  $query  The period.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * Its lines, each for the period and then for the period before: the members, the income, the failed
     * payments and the classes.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $before = $this->engine->previousOf($query);
        $rows = [
            ...$this->members($query, $before),
            ...$this->incomeLines($query, $before),
            ...$this->failedPayments($query, $before),
            ...$this->classes($query, $before),
        ];

        return array_slice($rows, 0, $limit + 1);
    }

    /**
     * The members' lines: a line for each plan and standing, then the joins, the departures and the net
     * change.
     *
     * @param  ReportQuery  $query  The period.
     * @param  ReportQuery  $before  The period before.
     * @return list<ReportRowValues>
     */
    private function members(ReportQuery $query, ReportQuery $before): array
    {
        $moments = [$this->startOf($before), $before->at, $query->at];
        $byPlan = [[], []];
        $joins = [0, 0];
        $departures = [0, 0];
        $people = Person::query()->whereNull('merged_into_person_id')->orderBy('id');
        foreach ($people->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Person> $batch */
            $batch = array_values($chunk->all());
            $at = array_map(fn (\DateTimeImmutable $moment): array => $this->standings->peopleStandingsAt($batch, $moment), $moments);
            $atEnd = [[], []];
            foreach ($batch as $person) {
                $stood = array_map(static fn (array $standings): ?PersonStanding => $standings[$person->id] ?? null, $at);
                $member = array_map(self::isMember(...), $stood);
                foreach ([0, 1] as $period) {
                    [$start, $end] = [$member[$period], $member[$period + 1]];
                    $joins[$period] += ! $start && $end ? 1 : 0;
                    $departures[$period] += $start && ! $end ? 1 : 0;
                    $standing = $stood[$period + 1];
                    if ($end && $standing?->membership !== null && $standing->standing !== null) {
                        $atEnd[$period][] = ['membership' => $standing->membership, 'standing' => $standing->standing];
                    }
                }
            }
            foreach ([0, 1] as $period) {
                $planKeys = $this->plans->keysAt(array_map(static fn (array $one): Membership => $one['membership'], $atEnd[$period]), $moments[$period + 1]);
                foreach ($atEnd[$period] as $one) {
                    $planKey = $planKeys[$one['membership']->id] ?? null;
                    if ($planKey !== null) {
                        $byPlan[$period][$planKey][$one['standing']->value] = ($byPlan[$period][$planKey][$one['standing']->value] ?? 0) + 1;
                    }
                }
            }
        }
        $planKeys = array_values(array_unique([...array_keys($byPlan[0]), ...array_keys($byPlan[1])]));
        /** @var list<Plan> $plans */
        $plans = $planKeys === [] ? [] : array_values(Plan::query()->whereKey($planKeys)->orderBy('name')->orderBy('id')->get()->all());
        $rows = [];
        foreach ($plans as $plan) {
            foreach (self::MEMBER_STANDINGS as $standing => $words) {
                $counts = [$byPlan[1][$plan->id][$standing] ?? 0, $byPlan[0][$plan->id][$standing] ?? 0];
                if ($counts !== [0, 0]) {
                    array_push($rows, ...self::line(self::MEMBERS, $plan->name.', '.$words, 'members', $counts[0], $counts[1]));
                }
            }
        }
        array_push($rows, ...self::line(self::MEMBERS, 'Joins', 'members', $joins[1], $joins[0]));
        array_push($rows, ...self::line(self::MEMBERS, 'Departures', 'members', $departures[1], $departures[0]));
        array_push($rows, ...self::line(self::MEMBERS, 'Net change', 'members', $joins[1] - $departures[1], $joins[0] - $departures[0]));

        return $rows;
    }

    /**
     * Whether a standing is a member's: good standing or grace.
     *
     * @param  ?PersonStanding  $standing  The standing; null for none.
     */
    private static function isMember(?PersonStanding $standing): bool
    {
        return in_array($standing?->standing, [Standing::Good, Standing::Grace], true);
    }

    /**
     * The income's lines: for each currency, a line for each account, by the order it is first given in,
     * then the currency's total. The sales read in from a register count, under their accounts, as income
     * by type gives them: an account's line of them is its own line, beside the ledger's of the same
     * account, and asks what income by type's row of it asks, the permission that reads those sales; and
     * where a currency's lines hold any, its total asks it too, since the total would tell what they do not.
     *
     * @param  ReportQuery  $query  The period.
     * @param  ReportQuery  $before  The period before.
     * @return list<ReportRowValues>
     */
    private function incomeLines(ReportQuery $query, ReportQuery $before): array
    {
        $nets = [];
        foreach ([$query, $before] as $period => $days) {
            foreach ($this->income->rows($days, self::EVERY_ROW) as $row) {
                $net = $row->cells['net'] ?? null;
                $account = $row->cells['account'] ?? null;
                if (! $net instanceof Money || ! is_string($account)) {
                    continue;
                }
                $key = $account."\0".($row->shownWith->value ?? '');
                $nets[$net->currency][$key] ??= ['account' => $account, 'shownWith' => $row->shownWith, 'amounts' => [0, 0]];
                $nets[$net->currency][$key]['amounts'][$period] += $net->amount;
            }
        }
        ksort($nets, SORT_STRING);
        $rows = [];
        foreach ($nets as $currency => $accounts) {
            $total = [0, 0];
            $totalShownWith = null;
            foreach ($accounts as ['account' => $account, 'shownWith' => $shownWith, 'amounts' => $amounts]) {
                array_push($rows, ...self::line(self::INCOME, $account, 'amount', new Money($amounts[0], $currency), new Money($amounts[1], $currency), $shownWith ?? Permission::MoneyPaymentList));
                $total = [$total[0] + $amounts[0], $total[1] + $amounts[1]];
                $totalShownWith ??= $shownWith;
            }
            array_push($rows, ...self::line(self::INCOME, 'Total', 'amount', new Money($total[0], $currency), new Money($total[1], $currency), $totalShownWith));
        }

        return $rows;
    }

    /**
     * The failed payments' lines, of the row of all causes of the recovery results.
     *
     * @param  ReportQuery  $query  The period.
     * @param  ReportQuery  $before  The period before.
     * @return list<ReportRowValues>
     */
    private function failedPayments(ReportQuery $query, ReportQuery $before): array
    {
        $all = array_map(function (ReportQuery $days): array {
            $rows = $this->recovery->rows($days, self::EVERY_ROW);
            $last = end($rows);

            return $last === false ? [] : $last->cells;
        }, [$query, $before]);
        $rows = [];
        foreach (['opened' => 'Cases opened', 'recovered' => 'Recovered', 'endedUnpaid' => 'Ended unpaid', 'stillOpen' => 'Still open'] as $cell => $words) {
            array_push($rows, ...self::line(self::FAILED_PAYMENTS, $words, 'cases', self::count($all[0][$cell] ?? null), self::count($all[1][$cell] ?? null)));
        }
        foreach (['failedAmount' => 'Failed', 'recoveredAmount' => 'Recovered amount', 'atRisk' => 'At risk', 'lost' => 'Lost'] as $cell => $words) {
            $amounts = [$all[0][$cell] ?? null, $all[1][$cell] ?? null];
            array_push($rows, ...self::line(self::FAILED_PAYMENTS, $words, 'recoveryAmount', $amounts[0] instanceof Money ? $amounts[0] : null, $amounts[1] instanceof Money ? $amounts[1] : null));
        }

        return $rows;
    }

    /**
     * The classes' lines: what the events of each period did, then a line for each course not meeting
     * demand at either period's end.
     *
     * @param  ReportQuery  $query  The period.
     * @param  ReportQuery  $before  The period before.
     * @return list<ReportRowValues>
     */
    private function classes(ReportQuery $query, ReportQuery $before): array
    {
        $figures = array_map(function (ReportQuery $days): array {
            $figures = ['held' => 0, 'canceled' => 0, 'registrations' => 0, 'checkedIn' => 0, 'noShows' => 0];
            foreach ($this->events->rows($days, self::EVERY_ROW) as $row) {
                $figures[$row->cells['status'] === EventState::Canceled->value ? 'canceled' : 'held']++;
                foreach (['registrations', 'checkedIn', 'noShows'] as $cell) {
                    $figures[$cell] += self::count($row->cells[$cell] ?? null);
                }
            }

            return $figures;
        }, [$query, $before]);
        $rows = [];
        foreach (['held' => 'Events held', 'canceled' => 'Events canceled', 'registrations' => 'Registrations', 'checkedIn' => 'Checked in', 'noShows' => 'No-shows'] as $figure => $words) {
            array_push($rows, ...self::line(self::CLASSES, $words, 'classes', $figures[0][$figure], $figures[1][$figure]));
        }
        $unmet = [$this->demand->unmetAt($query->at), $this->demand->unmetAt($before->at)];
        $flagged = [];
        foreach ($unmet as $atEnd) {
            foreach ($atEnd as $courseKey => $course) {
                if ($course['notMeetingDemand']) {
                    $flagged[$courseKey] = $courseKey;
                }
            }
        }
        /** @var list<Course> $courses */
        $courses = $flagged === [] ? [] : array_values(Course::query()->whereKey(array_values($flagged))->orderBy('name')->orderBy('id')->get()->all());
        foreach ($courses as $course) {
            $retired = $course->retired_at?->toDateTimeImmutable();
            $shown = array_map(static fn (array $atEnd, ReportQuery $days): bool => ($atEnd[$course->id]['notMeetingDemand'] ?? false) && ($retired === null || $retired > $days->at), $unmet, [$query, $before]);
            if ($shown === [false, false]) {
                continue;
            }
            array_push($rows, ...self::line(self::CLASSES, self::NOT_MEETING_DEMAND.$course->name, 'classesWaiting', $unmet[0][$course->id]['classesWaiting'] ?? 0, $unmet[1][$course->id]['classesWaiting'] ?? 0, Permission::EventsDemandView));
        }

        return $rows;
    }

    /**
     * The moment a period starts: the end of the day before its first.
     *
     * @param  ReportQuery  $query  The period.
     */
    private function startOf(ReportQuery $query): \DateTimeImmutable
    {
        return $this->days->momentOf(CarbonImmutable::parse($query->from)->subDay()->format('Y-m-d'));
    }

    /**
     * A whole number a report gave; 0 for none.
     *
     * @param  string|int|bool|Money|null  $cell  The cell.
     */
    private static function count(string|int|bool|Money|null $cell): int
    {
        return is_int($cell) ? $cell : 0;
    }

    /**
     * A line, given twice: for the period, then for the period before, its figure in one column.
     *
     * @param  string  $section  Its section.
     * @param  string  $line  What it is.
     * @param  string  $column  The key of its figure's column.
     * @param  int|Money|null  $now  Its figure for the period.
     * @param  int|Money|null  $before  Its figure for the period before.
     * @param  ?Permission  $shownWith  The permission a reader holds for every record to be given the line
     *                                  at all, for a line that exists only because of its figures; null
     *                                  for a line every reader is given.
     * @return list<ReportRowValues>
     */
    private static function line(string $section, string $line, string $column, int|Money|null $now, int|Money|null $before, ?Permission $shownWith = null): array
    {
        $empty = ['members' => null, 'classes' => null, 'cases' => null, 'amount' => null, 'recoveryAmount' => null, 'classesWaiting' => null];

        return [
            new ReportRowValues(null, ['section' => $section, 'line' => $line, 'period' => self::THIS_PERIOD, ...$empty, $column => $now], shownWith: $shownWith),
            new ReportRowValues(null, ['section' => $section, 'line' => $line, 'period' => self::PERIOD_BEFORE, ...$empty, $column => $before], shownWith: $shownWith),
        ];
    }
}
