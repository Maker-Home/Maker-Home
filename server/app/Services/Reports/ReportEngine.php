<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Contracts\Reports\ListReport;
use App\Contracts\Reports\PeopleRows;
use App\Contracts\Reports\ReportDefinition;
use App\Contracts\Reports\RowPermissionReport;
use App\Contracts\Reports\SortedReport;
use App\Contracts\Reports\WholeReport;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Enums\Reports\ReportRunState;
use App\Jobs\Reports\RunHeavyReport;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\Lists\DayRanges;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\PersonReads;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\Lists\DatePreset;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Reports\KeptReportResult;
use App\Support\Reports\KeptReportRun;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\Reports\ReportRunInput;
use App\Support\Reports\ReportSort;
use App\Support\Reports\ReportsSettings;
use App\Support\Reports\ReportView;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * The one engine that runs a report (docs/design.md REP-2, REP-6, REP-7, REP-8, REP-9, AUD-2), whatever
 * part defined it.
 *
 * Who may run one: a caller who holds the report's own permission, and, for a report that holds personal
 * data, a key only where it also holds the permission to export personal data, since a key can give no
 * reauthentication (PRM-12); anyone else is refused `exportPermissionNeeded`. A run that tells a field beside its
 * cells is refused to a caller who does not see that field's class for everyone, as a list refuses a
 * filter on such a field (SEC-10, API-5): a run given a parameter that filters on a person's field, or on
 * what a permission shows, a run of a list's report in an order on a person's field, and a run for a day
 * before today of a report whose past day tells a field ({@see mayAsk()}). All of it is
 * asked when the run begins and again each time it is read or exported ({@see mayRead()}), so a
 * permission taken away since is taken away from the kept result too.
 *
 * A run is checked against its definition, kept for the one caller it was run for, and worked: at once
 * for a light report, in the same call, and by the worker for a heavy one, which tells its person when it
 * is done (REP-8). What is kept is every row the definition gave, up to the setting's most; what a caller
 * reads is worked out each time it is read, through the permission function and the visibility classes
 * and never around them ({@see view()}): a person the caller may not be given, or on whom the caller
 * does not see the class a row tells by being there, is in no row, no count and no total. The engine
 * adds up only counts; a money column's totals are its definition's, from the ledger's reader.
 * Each answer of a result of a report that holds personal data is recorded once, with how many rows
 * and people it held: to a person as their run shown to them, to a key as an export
 * ({@see ReportExports}).
 */
final readonly class ReportEngine
{
    /**
     * @param  ReportRuns  $runs  The kept runs.
     * @param  PermissionAnswer  $permissions  The permission function.
     * @param  VisibleClassesOfMany  $classes  The classes of many people's fields a caller sees.
     * @param  MembershipDays  $days  Today, and the moment of a day.
     * @param  SettingsReader  $settings  The most rows a run keeps.
     * @param  Dispatcher  $jobs  Pushes the work of a heavy report.
     * @param  RefusedPermissions  $refusals  Counts a run refused for a class the caller does not see.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end before counting.
     * @param  DayRanges  $ranges  Turns a list's preset of days into the bounds a run covers.
     * @param  PersonReads  $reads  Whether the caller reaches a person a report whose rows are people gives.
     */
    public function __construct(
        private ReportRuns $runs,
        private PermissionAnswer $permissions,
        private VisibleClassesOfMany $classes,
        private MembershipDays $days,
        private SettingsReader $settings,
        private Dispatcher $jobs,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
        private DayRanges $ranges,
        private PersonReads $reads,
    ) {}

    /**
     * Whether a caller may run a report, and so read a run of it.
     *
     * A report whose rows about nobody tell of everyone ({@see WholeReport}) is run only by a caller who
     * holds its permission for every record, so the catalogue, the report's own read, a saved view and a
     * schedule treat a caller who holds it only through a relationship as one who does not hold it.
     *
     * @param  Caller  $caller  Who.
     * @param  ReportDefinition  $definition  The report.
     * @return true|Refusal `permissionMissing` naming the report's own permission, `secondFactorNeeded`
     *                      where only roles whose powers are not live would give it, or
     *                      `exportPermissionNeeded` for a key without the permission to export personal
     *                      data asking a report that holds it.
     */
    public function mayRun(Caller $caller, ReportDefinition $definition): true|Refusal
    {
        // A personal token its person narrowed runs only the reports of the areas it was given (API-18).
        $own = TokenChoice::areaRefusal($caller, $definition->permissions()[0])
            ?? (self::asksEveryRecord($definition) ? $this->permissions->holdsForEveryRecord($caller, $definition->permissions()[0]) : $this->permissions->forOperation($caller, ...$definition->permissions()));
        if ($own !== true) {
            return $own;
        }
        if ($definition->holdsPersonalData() && $caller->personId === null
            && $this->permissions->forOperation($caller, Permission::ReportsReportRunExportPersonalData) !== true) {
            return self::exportPermissionNeeded();
        }

        return true;
    }

    /**
     * Whether a caller may read a run they were given, or export it: as {@see mayRun()}, and as
     * {@see mayAsk()} for what the run was asked. The one check every path to a kept run asks.
     *
     * @param  Caller  $caller  Who reads.
     * @param  ReportDefinition  $definition  The run's report.
     * @param  KeptReportRun  $run  The run.
     * @return true|Refusal As {@see mayRun()} and {@see mayAsk()}.
     */
    public function mayRead(Caller $caller, ReportDefinition $definition, KeptReportRun $run): true|Refusal
    {
        $allowed = $this->mayRun($caller, $definition);

        return $allowed === true ? $this->mayAsk($caller, $definition, $run->parameters, $run->to, $run->sort) : $allowed;
    }

    /**
     * Whether a caller may be given a run asked for with some parameters and an order up to a last day:
     * each permission {@see permissionsAsked()} names is held by the caller for every record, as the
     * permission function says. A refusal is counted as a security event once the operation's
     * transaction has ended (SEC-28), as a list's is.
     *
     * @param  Caller  $caller  Who asks.
     * @param  ReportDefinition  $definition  The report.
     * @param  array<string, string>  $parameters  The report's own parameters, by name.
     * @param  string  $to  The run's last day, `Y-m-d`.
     * @param  ?string  $sort  The order of a list's report; null for the list's own.
     * @return true|Refusal `permissionMissing` naming the first permission the caller does not hold for
     *                      everyone, or `secondFactorNeeded` where only roles whose powers are not live
     *                      would give it.
     */
    public function mayAsk(Caller $caller, ReportDefinition $definition, array $parameters, string $to, ?string $sort = null): true|Refusal
    {
        foreach ($this->permissionsAsked($definition, $parameters, $to, $sort) as $permission) {
            $everyone = $this->everywhere($caller, $permission);
            if ($everyone !== true) {
                $this->after->run(function () use ($caller): void {
                    $this->refusals->refusedPermission($caller->logName());
                });

                return $everyone;
            }
        }

        return true;
    }

    /**
     * The permissions a run asked for with some parameters and an order up to a last day asks of whoever
     * is given it, each for every record, since the run tells what they show beside its cells: the one
     * that shows the class each given parameter filters on, or that the parameter asks itself; the one
     * that shows the class its order is on; the one that shows the class a day before today tells,
     * where the report declares one; and the report's own, for a report whose rows about nobody tell of
     * everyone ({@see WholeReport}). {@see mayAsk()} asks them of a caller, a schedule of its maker at
     * each send, where there is no caller.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  array<string, string>  $parameters  The report's own parameters, by name.
     * @param  string  $to  The run's last day, `Y-m-d`.
     * @param  ?string  $sort  The order of a list's report; null for the list's own.
     * @return list<Permission>
     */
    public function permissionsAsked(ReportDefinition $definition, array $parameters, string $to, ?string $sort = null): array
    {
        $needed = [];
        foreach ($definition->parameters() as $parameter) {
            if (isset($parameters[$parameter->name])) {
                $needed = [...$needed, ...$parameter->permissions()];
            }
        }
        $order = self::sortOf($definition, $sort);
        if ($order !== null) {
            $needed = [...$needed, ...$order->permissions()];
        }
        $pastDay = $definition->pastDayClass();
        if ($pastDay !== null && $to < $this->days->today()) {
            $needed[] = $pastDay->seenWith();
        }
        if (self::asksEveryRecord($definition)) {
            $needed[] = $definition->permissions()[0];
        }

        return self::distinct($needed);
    }

    /**
     * Whether a caller could open the list a report stands for, as its list's operation asks: as running
     * the report does ({@see mayRun()}), and, for a report of a list that asks more, holding each
     * permission {@see ListReport::listPermissions()} names for every record. The views others share of a
     * report are given only to such a caller.
     *
     * @param  Caller  $caller  Who.
     * @param  ReportDefinition  $definition  The report.
     */
    public function mayOpenList(Caller $caller, ReportDefinition $definition): bool
    {
        if ($this->mayRun($caller, $definition) !== true) {
            return false;
        }

        return $this->holdsListPermissions($caller, $definition);
    }

    /**
     * Whether a caller holds for every record each permission the list a report stands for asks beside
     * the report's own ({@see ListReport::listPermissions()}); true for a report of no such list.
     *
     * @param  Caller  $caller  Who.
     * @param  ReportDefinition  $definition  The report.
     */
    private function holdsListPermissions(Caller $caller, ReportDefinition $definition): bool
    {
        foreach ($definition instanceof ListReport ? $definition->listPermissions() : [] as $permission) {
            if ($this->permissions->holdsForEveryRecord($caller, $permission) !== true) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a report's own permission is asked for every record, not only for the records a relationship
     * reaches: a report whose rows about nobody tell of everyone ({@see WholeReport}). The one place that
     * says so, for a caller ({@see mayRun()}) and for a schedule's maker ({@see permissionsAsked()}).
     *
     * @param  ReportDefinition  $definition  The report.
     */
    private static function asksEveryRecord(ReportDefinition $definition): bool
    {
        return $definition instanceof WholeReport;
    }

    /**
     * Whether a caller holds a permission for every record, as a narrowed personal token and the
     * permission function say: the one judgement of what a run asks ({@see mayAsk()}) and of the cells
     * of a column that asks a permission ({@see withheldColumns()}).
     *
     * @param  Caller  $caller  Who.
     * @param  Permission  $permission  The permission.
     * @return true|Refusal As the permission function answers it.
     */
    private function everywhere(Caller $caller, Permission $permission): true|Refusal
    {
        return TokenChoice::areaRefusal($caller, $permission) ?? $this->permissions->holdsForEveryRecord($caller, $permission);
    }

    /**
     * The keys of a report's columns whose cells a reader is not given: each that asks a permission
     * ({@see ReportColumn::$shownWith}) the reader does not hold for every record. Asked once for each
     * such column, whatever the number of rows.
     *
     * @param  Caller  $caller  Who reads.
     * @param  ReportDefinition  $definition  The report.
     * @return array<string, true>
     */
    private function withheldColumns(Caller $caller, ReportDefinition $definition): array
    {
        $withheld = [];
        foreach ($definition->columns() as $column) {
            if ($column->shownWith !== null && $this->everywhere($caller, $column->shownWith) !== true) {
                $withheld[$column->key] = true;
            }
        }

        return $withheld;
    }

    /**
     * The permissions some rows ask ({@see ReportRowValues::$shownWith}) that a reader does not hold for
     * every record, by value, decided as a column's are ({@see withheldColumns()}). Asked once for each
     * permission, whatever the number of rows.
     *
     * @param  Caller  $caller  Who reads.
     * @param  list<ReportRowValues>  $rows  The rows kept.
     * @return array<string, true>
     */
    private function unheldRowPermissions(Caller $caller, array $rows): array
    {
        $asked = [];
        foreach ($rows as $row) {
            if ($row->shownWith !== null) {
                $asked[$row->shownWith->value] = $row->shownWith;
            }
        }
        $unheld = [];
        foreach ($asked as $value => $permission) {
            if ($this->everywhere($caller, $permission) !== true) {
                $unheld[$value] = true;
            }
        }

        return $unheld;
    }

    /**
     * Whether a reader does not hold for every record some permission a report's rows may ask
     * ({@see RowPermissionReport::rowPermissions()}), decided as a column's is ({@see withheldColumns()}).
     * Where a run was cut, a row past the cut may ask it, and the money totals, over the whole period,
     * would hold that row, so none of them is given. A report that declares none asks nothing.
     *
     * @param  Caller  $caller  Who reads.
     * @param  ReportDefinition  $definition  The report.
     */
    private function holdsNotEveryRowPermission(Caller $caller, ReportDefinition $definition): bool
    {
        foreach ($definition instanceof RowPermissionReport ? $definition->rowPermissions() : [] as $permission) {
            if ($this->everywhere($caller, $permission) !== true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Money totals with each left out that is over a row the reader is not given: a row whose permission
     * the reader does not hold for every record and whose cell of that column holds an amount, since the
     * total would tell what the row does not.
     *
     * @param  array<string, list<Money>>  $totals  The totals the reader would be given, by column.
     * @param  list<ReportRowValues>  $rows  The rows kept.
     * @param  array<string, true>  $unheld  The permissions rows ask that the reader does not hold.
     * @return array<string, list<Money>>
     */
    private static function overRowsGiven(array $totals, array $rows, array $unheld): array
    {
        if ($unheld === []) {
            return $totals;
        }
        foreach ($rows as $row) {
            if ($row->shownWith === null || ! isset($unheld[$row->shownWith->value])) {
                continue;
            }
            foreach (array_keys($totals) as $column) {
                if (($row->cells[$column] ?? null) !== null) {
                    unset($totals[$column]);
                }
            }
        }

        return $totals;
    }

    /**
     * Some permissions with none named twice, in the order first named.
     *
     * @param  list<Permission>  $permissions  The permissions.
     * @return list<Permission>
     */
    private static function distinct(array $permissions): array
    {
        $distinct = [];
        foreach ($permissions as $permission) {
            $distinct[$permission->value] = $permission;
        }

        return array_values($distinct);
    }

    /**
     * The order of a list's report a value names; null for none, or for a report that takes no order.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  ?string  $sort  The value.
     */
    public static function sortOf(ReportDefinition $definition, ?string $sort): ?ReportSort
    {
        if ($sort === null || ! $definition instanceof SortedReport) {
            return null;
        }
        foreach ($definition->sorts() as $order) {
            if ($order->value === $sort) {
                return $order;
            }
        }

        return null;
    }

    /**
     * What is wrong with an order asked of a report; null for nothing: an order is one of its list's.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  ?string  $sort  The order; null for the list's own.
     */
    public static function sortFault(ReportDefinition $definition, ?string $sort): ?string
    {
        if ($sort === null || self::sortOf($definition, $sort) !== null) {
            return null;
        }
        if (! $definition instanceof SortedReport) {
            return 'This report takes no order.';
        }

        return 'The order is one of: '.implode(', ', array_map(static fn (ReportSort $order): string => $order->value, $definition->sorts())).'.';
    }

    /**
     * Begin a run for a caller: worked at once for a light report, pushed to the worker for a heavy one.
     * It is called in the operation's transaction, so a heavy run's job is pushed with it.
     *
     * @param  Caller  $caller  Who runs it.
     * @param  ReportDefinition  $definition  The report.
     * @param  ReportRunInput  $input  What it is asked for.
     * @return KeptReportRun|Refusal As {@see mayRun()}, `malformed` naming each field at fault, or as
     *                               {@see mayAsk()}.
     */
    public function start(Caller $caller, ReportDefinition $definition, ReportRunInput $input): KeptReportRun|Refusal
    {
        $allowed = $this->mayRun($caller, $definition);
        if ($allowed !== true) {
            return $allowed;
        }
        $query = $this->plan($definition, $input);
        if ($query instanceof Refusal) {
            return $query;
        }
        $asked = $this->mayAsk($caller, $definition, $query->parameters, $query->to, $query->sort);
        if ($asked !== true) {
            return $asked;
        }
        [$personKey, $keyKey] = $this->keysOf($caller);
        $run = $this->runs->begin($definition->key(), $personKey, $keyKey, $query, $input->comparePrevious, $input->groupBy)
            ?? throw new \LogicException('A run asked for is always begun.');
        if ($definition->isHeavy()) {
            $this->jobs->dispatch(new RunHeavyReport($run->publicId->value, $this->settings->integer(RunHeavyReport::SECONDS_SETTING)));

            return $run;
        }

        return $this->work($definition, $run);
    }

    /**
     * Check what a run is asked for against its report, and give the query it is run with: the day of a
     * report of one day, today where none is given; both days of a report of a period; none for a report
     * of the state now, which is run for today as it stands; neither after today; a period before set beside only where the report compares periods; a group only by one of
     * its columns; only its own parameters, each with one of its choices where it lists them; and an order
     * only of a list's report, one of its list's. A preset of days given is turned into its range's bounds,
     * counted from the run's last day, so the query, and the run kept with it, holds the days it covers.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  ReportRunInput  $input  What it is asked for.
     * @return ReportQuery|Refusal `malformed` naming each field at fault.
     */
    public function plan(ReportDefinition $definition, ReportRunInput $input): ReportQuery|Refusal
    {
        $faults = [];
        $today = $this->days->today();
        if ($definition->period() === ReportPeriodType::Now) {
            if ($input->on !== null || $input->from !== null || $input->to !== null) {
                $faults['on'] = 'This report shows things as they stand when it is run, and takes no day.';
            }
            $from = $to = $today;
        } elseif ($definition->period() === ReportPeriodType::Day) {
            if ($input->from !== null || $input->to !== null) {
                $faults['from'] = 'This report is run for one day, given as on.';
            }
            $from = $to = $input->on ?? $today;
        } else {
            if ($input->on !== null) {
                $faults['on'] = 'This report is run over a period, given as from and to.';
            }
            $from = $input->from ?? '';
            $to = $input->to ?? '';
            if ($from === '' || $to === '') {
                $faults['from'] = 'This report needs the first and the last day of its period.';
            } elseif ($from > $to) {
                $faults['to'] = 'The last day is not before the first.';
            } elseif (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 366) {
                $faults['to'] = 'A period is a year and a day at most.';
            }
        }
        if ($to > $today) {
            $faults[$definition->period() === ReportPeriodType::Day ? 'on' : 'to'] = 'A report is run for today or a day before.';
        }
        if ($input->comparePrevious && ! $definition->comparesPeriods()) {
            $faults['comparePrevious'] = 'This report does not set the period before beside its own.';
        }
        $columns = [];
        foreach ($definition->columns() as $column) {
            $columns[$column->key] = $column;
        }
        if ($input->groupBy !== null && (! isset($columns[$input->groupBy]) || $columns[$input->groupBy]->totaled || $columns[$input->groupBy]->type === ReportColumnType::Money)) {
            $faults['groupBy'] = 'A run is grouped by one of the report\'s columns that is not added up and holds no money.';
        }
        $sortFault = self::sortFault($definition, $input->sort);
        if ($sortFault !== null) {
            $faults['sort'] = $sortFault;
        }
        $faults = [...$faults, ...self::parameterFaults($definition, $input->parameters)];
        if ($faults !== []) {
            return StandardRefusals::malformed($faults, 'A run of a report is checked against its definition; fields names what is at fault.');
        }

        return new ReportQuery($from, $to, $this->days->momentOf($to), $this->ranges->parameters($definition, $input->parameters, $to), $input->sort);
    }

    /**
     * What is wrong with a set of a report's own parameters, by field: one the report does not take, a
     * value that is not one of its choices, one it needs and was not given, or a preset of days that is no
     * preset or is given beside a bound of its range.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  array<string, string>  $parameters  The values, by name.
     * @return array<string, string>
     */
    public static function parameterFaults(ReportDefinition $definition, array $parameters): array
    {
        $faults = [];
        $declared = [];
        foreach ($definition->parameters() as $parameter) {
            $declared[$parameter->name] = $parameter;
            if ($parameter->required && ! isset($parameters[$parameter->name])) {
                $faults['parameters'] = "The parameter {$parameter->name} is needed.";
            }
        }
        foreach ($parameters as $name => $value) {
            $parameter = $declared[$name] ?? null;
            if ($parameter === null) {
                $faults['parameters'] = "The report takes no parameter {$name}.";
            } elseif ($parameter->choices !== [] && ! in_array($value, $parameter->choices, true)) {
                $faults['parameters'] = "The parameter {$name} is one of: ".implode(', ', $parameter->choices).'.';
            } elseif ($parameter->range !== null && DatePreset::tryParse($value) === null) {
                $faults['parameters'] = DayRanges::UNKNOWN;
            } elseif ($parameter->range !== null && (isset($parameters[$parameter->range->from]) || isset($parameters[$parameter->range->to]))) {
                $faults['parameters'] = DayRanges::BOTH;
            }
        }

        return $faults;
    }

    /**
     * Work a waiting run: ask its definition for its rows, and those of the period before where asked,
     * with the totals of its money columns for each, and keep them.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  KeptReportRun  $run  The run, waiting.
     *
     * @throws \LogicException Where a definition that says it holds no personal data gives a row that
     *                         names a person, or one gives more rows than it was told it may, so the run
     *                         fails and nothing of it is kept.
     */
    public function work(ReportDefinition $definition, KeptReportRun $run): KeptReportRun
    {
        $limit = $this->settings->integer(ReportsSettings::ROW_LIMIT);
        $query = $run->query();
        $totalsMoney = array_filter($definition->columns(), static fn (ReportColumn $column): bool => $column->totaled && $column->type === ReportColumnType::Money) !== [];
        $rows = self::checked($definition, $definition->rows($query, $limit), $limit);
        $truncated = count($rows) > $limit;
        $previous = null;
        $previousMoney = null;
        if ($run->comparePrevious) {
            $before = $this->previousOf($query);
            $previous = self::checked($definition, $definition->rows($before, $limit), $limit);
            $truncated = $truncated || count($previous) > $limit;
            $previous = array_slice($previous, 0, $limit);
            $previousMoney = $totalsMoney ? $definition->moneyTotals($before) : [];
        }

        return $this->runs->finish($run, new KeptReportResult(array_slice($rows, 0, $limit), $truncated, $previous, $totalsMoney ? $definition->moneyTotals($query) : [], $previousMoney));
    }

    /**
     * Whether a run is the caller's own: run for the person the caller is, or by the key that calls.
     *
     * @param  Caller  $caller  Who asks.
     * @param  KeptReportRun  $run  The run.
     */
    public function isFor(Caller $caller, KeptReportRun $run): bool
    {
        [$personKey, $keyKey] = $this->keysOf($caller);

        return $personKey !== null ? $run->personKey === $personKey : ($keyKey !== null && $run->integrationKeyKey === $keyKey);
    }

    /**
     * A done run's result as the caller may see it, through the permission function and the visibility
     * classes: a row about a person is kept only where the caller holds the report's permission for that
     * person and sees the private class the row tells by being there, where it tells one, and reaches the
     * person as the list of people does where the rows are people ({@see PeopleRows}); for a report of a list
     * with a mine twin whose permissions ({@see ListReport::listPermissions()}) the caller does not hold
     * for every record, only where that twin reaches the person, as the list gives its rows (a report with
     * no mine twin keeps its rows to the classes each row tells); a cell of a person's field
     * only where the caller sees its class on them, a cell of a column that asks a permission only
     * where the caller holds it for every record, on every row, and a row that asks a permission only
     * where the caller holds it for every record; then the counts are added up, the rows are grouped
     * where the run asked, each group with how many rows it holds. A money column's totals are the
     * definition's, kept with the run, and are given only where they are over nothing the caller is not
     * given ({@see moneyTotalsSeen()}, {@see overRowsGiven()}); of a run that was cut, none is given, of
     * either period, to a reader who lacks a permission the report's rows may ask
     * ({@see holdsNotEveryRowPermission()}), since a row past the cut may ask it.
     *
     * @param  Caller  $caller  Who reads.
     * @param  ReportDefinition  $definition  The report.
     * @param  KeptReportRun  $run  The run, done.
     *
     * @throws \LogicException For a run that is not done.
     */
    public function view(Caller $caller, ReportDefinition $definition, KeptReportRun $run): ReportView
    {
        $result = $run->state === ReportRunState::Done ? $run->result : null;
        if ($result === null) {
            throw new \LogicException('Only a done run has a result to read.');
        }
        $people = $this->peopleOf([...$result->rows, ...($result->previous ?? [])]);
        $everyRecord = $this->permissions->holdsForEveryRecord($caller, $definition->permissions()[0]) === true;
        $mine = array_slice($definition->permissions(), 1);
        $listsEveryone = $mine === [] || $this->holdsListPermissions($caller, $definition);
        $visible = $this->classes->visibleClassesOfMany($caller, array_values($people));
        $given = [];
        foreach ($people as $publicId => $person) {
            $classes = $visible[$publicId] ?? [];
            if (($definition->rowClass() === null || in_array($definition->rowClass(), $classes, true))
                && (! $definition instanceof PeopleRows || $this->reads->reaches($caller, $person))
                && ($listsEveryone ? ($everyRecord || $this->permissions->forRecord($caller, $definition->permissions(), $person) === true)
                    : $this->permissions->forRecord($caller, $mine, $person) === true)) {
                $given[$publicId] = $classes;
            }
        }
        $withheld = $this->withheldColumns($caller, $definition);
        $unheld = $this->unheldRowPermissions($caller, [...$result->rows, ...($result->previous ?? [])]);
        $cutPastUnheld = $result->truncated && $this->holdsNotEveryRowPermission($caller, $definition);
        $shown = [];
        $rows = $this->visibleRows($definition, $result->rows, $people, $given, $shown, $withheld, $unheld);
        $totals = self::totals($definition, $rows);
        $moneyTotals = $cutPastUnheld ? [] : array_diff_key(self::overRowsGiven($this->moneyTotalsSeen($caller, $definition, $result->moneyTotals, $result->rows, $result->truncated, $given, $everyRecord), $result->rows, $unheld), $withheld);
        $previousTotals = null;
        $previousMoneyTotals = null;
        if ($result->previous !== null) {
            $ignored = [];
            $previousTotals = self::totals($definition, $this->visibleRows($definition, $result->previous, $people, $given, $ignored, $withheld, $unheld));
            $previousMoneyTotals = $cutPastUnheld ? [] : array_diff_key(self::overRowsGiven($this->moneyTotalsSeen($caller, $definition, $result->previousMoneyTotals ?? [], $result->previous, $result->truncated, $given, $everyRecord), $result->previous, $unheld), $withheld);
        }
        if ($run->groupBy !== null) {
            $rows = self::grouped($definition, $run->groupBy, $rows);
        }

        return new ReportView($definition->columns(), $rows, $totals, $previousTotals, $result->truncated, $shown, $moneyTotals, $previousMoneyTotals);
    }

    /**
     * The query of the period of the same length just before a query's (REP-9).
     *
     * @param  ReportQuery  $query  The query.
     */
    public function previousOf(ReportQuery $query): ReportQuery
    {
        $from = CarbonImmutable::parse($query->from);
        $length = (int) $from->diffInDays(CarbonImmutable::parse($query->to)) + 1;
        $to = $from->subDay();

        return new ReportQuery($to->subDays($length - 1)->format('Y-m-d'), $to->format('Y-m-d'), $this->days->momentOf($to->format('Y-m-d')), $query->parameters, $query->sort);
    }

    /**
     * The row keys of the caller's person and key: the person for a token, the key for a key alone.
     *
     * @param  Caller  $caller  Who.
     * @return array{0: ?int, 1: ?int}
     */
    public function keysOf(Caller $caller): array
    {
        if ($caller->personId !== null) {
            $key = Person::query()->where('public_id', $caller->personId->value)->value('id');

            return [is_numeric($key) ? (int) $key : throw new \LogicException('A caller names a person not on file.'), null];
        }
        $key = $caller->integrationKeyId === null ? null : IntegrationKey::query()->where('public_id', $caller->integrationKeyId->value)->value('id');

        return [null, is_numeric($key) ? (int) $key : throw new \LogicException('A run is for a person or a key.')];
    }

    /**
     * The person a run was for, as they stand; null for a key's run, or a person merged away.
     *
     * @param  KeptReportRun  $run  The run.
     */
    public function personOf(KeptReportRun $run): ?Person
    {
        return $run->personKey === null ? null : Person::query()->whereKey($run->personKey)->whereNull('merged_into_person_id')->first();
    }

    /**
     * The refusal of a personal report to a caller without the permission to export personal data.
     */
    public static function exportPermissionNeeded(): Refusal
    {
        return new Refusal(
            RefusalCode::ExportPermissionNeeded,
            'This report holds personal data, so it needs the permission to export personal data.',
            'A report that holds personal data leaves the system only for a holder of reports.reportRun.exportPersonalData (REP-7, PRM-12).',
        );
    }

    /**
     * A definition's rows, held to what it says of itself: a report that says it holds no personal data
     * names nobody in its rows (REP-7), since its result leaves by the plain export, with no reauthentication and no
     * record of whom it held; and no definition gives more than one row past the limit it was told, so
     * no run costs more than the limit allows.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  list<ReportRowValues>  $rows  Its rows.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     *
     * @throws \LogicException For a row that names a person in a report that says it holds no personal
     *                         data, or for more rows than the limit allows.
     */
    private static function checked(ReportDefinition $definition, array $rows, int $limit): array
    {
        if (count($rows) > $limit + 1) {
            throw new \LogicException("The report {$definition->key()} gave more rows than the most a run keeps, and one more.");
        }
        if (! $definition->holdsPersonalData()) {
            foreach ($rows as $row) {
                if ($row->personId !== null) {
                    throw new \LogicException("The report {$definition->key()} says it holds no personal data and gives a row that names a person.");
                }
            }
        }

        return $rows;
    }

    /**
     * The money totals a caller is given of a result: each column's, where its total is over nothing the
     * caller is not given whole. That holds where the caller holds the report's permission for every
     * record and sees, for everyone, a name, the class a row tells and the column's class; or else where
     * the run was not cut and every row the run kept is given, with the column's cell shown. Otherwise
     * the column's total is left out, since a total over a row withheld would tell what the row does not.
     *
     * @param  Caller  $caller  Who reads.
     * @param  ReportDefinition  $definition  The report.
     * @param  array<string, list<Money>>  $totals  The definition's totals, by column.
     * @param  list<ReportRowValues>  $rows  The rows they are over, as kept.
     * @param  bool  $truncated  Whether the run was cut.
     * @param  array<string, list<VisibilityClass>>  $given  The people the caller is given, with the classes seen.
     * @param  bool  $everyRecord  Whether the caller holds the report's permission for every record.
     * @return array<string, list<Money>>
     */
    private function moneyTotalsSeen(Caller $caller, ReportDefinition $definition, array $totals, array $rows, bool $truncated, array $given, bool $everyRecord): array
    {
        $seen = [];
        foreach ($definition->columns() as $column) {
            if (! isset($totals[$column->key])) {
                continue;
            }
            $classes = array_filter([$definition->rowClass(), $column->visibility]);
            $forEveryone = $everyRecord;
            foreach ($classes as $class) {
                $forEveryone = $forEveryone && $this->permissions->holdsForEveryRecord($caller, $class->seenWith()) === true;
            }
            $whole = ! $truncated;
            foreach ($rows as $row) {
                $id = $row->personId?->value;
                if ($id !== null && (! isset($given[$id]) || ($column->visibility !== null && ! in_array($column->visibility, $given[$id], true)))) {
                    $whole = false;
                }
            }
            if ($forEveryone || $whole) {
                $seen[$column->key] = $totals[$column->key];
            }
        }

        return $seen;
    }

    /**
     * The people the rows name, by public id, as they stand; one merged away or gone is left out, and
     * so are their rows.
     *
     * @param  list<ReportRowValues>  $rows  The rows.
     * @return array<string, Person>
     */
    private function peopleOf(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if ($row->personId !== null) {
                $ids[$row->personId->value] = true;
            }
        }
        $people = [];
        foreach (array_chunk(array_keys($ids), 1000) as $chunk) {
            foreach (Person::query()->whereIn('public_id', $chunk)->whereNull('merged_into_person_id')->get() as $person) {
                $people[$person->public_id] = $person;
            }
        }

        return $people;
    }

    /**
     * The rows a caller is given, with each cell of a class the caller does not see on the row's person
     * emptied, and each cell of a column withheld from the caller emptied on every row, noting the
     * people shown and the classes shown of each.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  list<ReportRowValues>  $rows  The rows kept.
     * @param  array<string, Person>  $people  The people they name.
     * @param  array<string, list<VisibilityClass>>  $given  The people the caller is given, with the classes seen.
     * @param  array<string, array{person: Person, classes: list<VisibilityClass>}>  $shown  Filled with the people shown.
     * @param  array<string, true>  $withheld  The keys of the columns whose cells the caller is not given.
     * @param  array<string, true>  $unheld  The permissions, by value, that rows ask and the caller does
     *                                       not hold for every record: a row that asks one is left out.
     * @return list<ReportRowValues>
     */
    private function visibleRows(ReportDefinition $definition, array $rows, array $people, array $given, array &$shown, array $withheld, array $unheld): array
    {
        $visible = [];
        foreach ($rows as $row) {
            if ($row->shownWith !== null && isset($unheld[$row->shownWith->value])) {
                continue;
            }
            if ($row->personId === null) {
                $visible[] = $withheld === [] ? $row : new ReportRowValues(null, [...$row->cells, ...array_fill_keys(array_keys($withheld), null)], $row->groupCount);

                continue;
            }
            $id = $row->personId->value;
            if (! isset($given[$id])) {
                continue;
            }
            $cells = [];
            $classes = [];
            foreach ($definition->columns() as $column) {
                $value = isset($withheld[$column->key]) ? null : $row->cells[$column->key] ?? null;
                if ($column->visibility !== null) {
                    if (! in_array($column->visibility, $given[$id], true)) {
                        $value = null;
                    } elseif ($value !== null && ! in_array($column->visibility, $classes, true)) {
                        $classes[] = $column->visibility;
                    }
                }
                $cells[$column->key] = $value;
            }
            $shown[$id] = ['person' => $people[$id], 'classes' => $classes];
            $visible[] = new ReportRowValues($row->personId, $cells);
        }

        return $visible;
    }

    /**
     * Each totaled column of whole numbers summed over some rows, by key: the engine adds up counts and
     * nothing else. A column whose cells are all empty, as a column a kept run was made before, totals
     * empty too.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  list<ReportRowValues>  $rows  The rows.
     * @return array<string, ?int>
     */
    private static function totals(ReportDefinition $definition, array $rows): array
    {
        $totals = [];
        foreach ($definition->columns() as $column) {
            if (! $column->totaled || $column->type !== ReportColumnType::Integer) {
                continue;
            }
            $sum = 0;
            $empty = $rows !== [];
            foreach ($rows as $row) {
                $value = $row->cells[$column->key] ?? null;
                if (is_int($value)) {
                    $sum += $value;
                    $empty = false;
                }
            }
            $totals[$column->key] = $empty ? null : $sum;
        }

        return $totals;
    }

    /**
     * Rows grouped by one column's value, in the order each value first appears: one row about nobody
     * for each value, with that value, how many rows it holds, each totaled column of whole numbers
     * summed, and every other cell empty, a money column's among them.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  string  $groupBy  The column's key.
     * @param  list<ReportRowValues>  $rows  The rows the caller sees.
     * @return list<ReportRowValues>
     */
    private static function grouped(ReportDefinition $definition, string $groupBy, array $rows): array
    {
        $groups = [];
        $counts = [];
        foreach ($rows as $row) {
            $value = $row->cells[$groupBy] ?? null;
            $group = match (true) {
                is_bool($value) => $value ? 'yes' : 'no',
                $value instanceof Money => $value->currency.' '.$value->amount,
                default => (string) $value,
            };
            if (! isset($groups[$group])) {
                $cells = [];
                foreach ($definition->columns() as $column) {
                    $counted = $column->totaled && $column->type === ReportColumnType::Integer;
                    $cells[$column->key] = $column->key === $groupBy ? $value : ($counted ? 0 : null);
                }
                $groups[$group] = $cells;
                $counts[$group] = 0;
            }
            $counts[$group]++;
            foreach ($definition->columns() as $column) {
                $cell = $row->cells[$column->key] ?? null;
                if ($column->totaled && $column->type === ReportColumnType::Integer && is_int($cell)) {
                    $sum = $groups[$group][$column->key];
                    $groups[$group][$column->key] = (is_int($sum) ? $sum : 0) + $cell;
                }
            }
        }
        $grouped = [];
        foreach ($groups as $group => $cells) {
            $grouped[] = new ReportRowValues(null, $cells, $counts[$group]);
        }

        return $grouped;
    }
}
