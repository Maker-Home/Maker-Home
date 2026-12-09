<?php

declare(strict_types=1);

namespace App\Services\InstructorPay\Reports;

use App\Contracts\EventGround\ClassTimes;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Enums\InstructorPay\InstructorEarningType;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Events\Event;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\Registrations\Registration;
use App\Services\InstructorPay\EarningFigures;
use App\Services\InstructorPay\InstructorEarningReader;
use App\Services\InstructorPay\PayArrangementReader;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\Eloquent\Builder;

/**
 * What each instructor taught and earned over a period (docs/design.md INS-8, INS-2 to INS-6, REP-1,
 * REP-2): a row for each instructor and class whose attendance was submitted on the period's days, with the
 * arrangement the class kept, its meetings and hours, the people registered, who showed up and who
 * passed, the fees collected, what the instructor's lines of pay came to by their status at the period's
 * end, and what their `reimbursement` lines came to, apart, since a reimbursement is not earnings (PAY-79). The head count and the fees are read as the part works them out ({@see EarningFigures}), the hours
 * taught as the class times answer them ({@see ClassTimes}), and each line's status by the part's reader
 * ({@see InstructorEarningReader::statusesAt()}). A row for each class with its arrangement is how the
 * earnings by arrangement are given. It asks the permission that reads instructor pay and names each
 * instructor, so it holds personal data; a row tells what its instructor earned, of the class `money`.
 */
final readonly class InstructorActivityReport implements ReportDefinition
{
    /** The money columns, each totaled by currency. */
    private const array TOTALED = ['earned', 'approved', 'paid', 'owed', 'reimbursed'];

    /**
     * @param  InstructorPayReportClasses  $classes  The classes, their meetings and lines.
     * @param  PayArrangementReader  $arrangements  What each class kept, and who it kept.
     * @param  EarningFigures  $figures  The head count and the fees, as the part works them out.
     * @param  ClassTimes  $times  The hours each instructor taught.
     * @param  InstructorEarningReader  $earnings  Each line's status at a moment.
     */
    public function __construct(
        private InstructorPayReportClasses $classes,
        private PayArrangementReader $arrangements,
        private EarningFigures $figures,
        private ClassTimes $times,
        private InstructorEarningReader $earnings,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'instructorActivity';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Instructor activity';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each instructor and each class whose attendance was submitted in a period: the arrangement, the meetings and hours, the people registered, who showed up and who passed, the fees collected, what the instructor earned, had approved, was paid and is still owed, and what was reimbursed to them.';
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
            ...InstructorPayReportWords::numbers(),
            new ReportNumber('Arrangement', 'How the class pays its instructors, as it kept it when its attendance was submitted: none, flat, hourly, perAttendee or feePercent, or notSet where nothing was set. A class set once afterwards shows what was set.'),
            new ReportNumber('Meetings', 'How many meetings the class has.'),
            new ReportNumber('Hours scheduled', 'The meetings\' scheduled lengths added up, in hours.'),
            new ReportNumber('Hours taught', 'For a class paid by the hours really taught: the instructor\'s hours, from each start and stop recorded, or the scheduled time where one was not, as the times stand now. Empty for any other class.'),
            new ReportNumber('Registered', 'The people with a seat confirmed and not canceled by the end of the period, each once, with the guests their seat brings.'),
            new ReportNumber('Showed up', 'The people checked in at one meeting or more by the end of the period, each once, with the most guests who came with them at any one meeting.'),
            new ReportNumber('Passed', 'The people whose registration was marked completed by the end of the period, each once.'),
            new ReportNumber('Fees collected', 'What the class\'s seats were paid less what was given back by the end of the period, before tax, with the materials fees where the class is paid a share of the fees that counts them.'),
            new ReportNumber('Earned', 'Every line of pay of the instructor\'s for the class on file at the end of the period, corrections included; reimbursements are not counted.'),
            new ReportNumber('Approved', 'The lines of pay approved by the end of the period, paid or not.'),
            new ReportNumber('Paid', 'The lines of pay paid by the end of the period.'),
            new ReportNumber('Owed', 'The lines of pay approved and not paid at the end of the period.'),
            new ReportNumber('Reimbursed', 'Every reimbursement line of the instructor\'s for the class on file at the end of the period, a void netting its line: what was paid back, or is to be, for supplies against a receipt.'),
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
            new ReportColumn('instructor', 'Instructor', ReportColumnType::Text),
            new ReportColumn('class', 'Class', ReportColumnType::Text),
            new ReportColumn('arrangement', 'Arrangement', ReportColumnType::Text),
            new ReportColumn('meetings', 'Meetings', ReportColumnType::Integer),
            new ReportColumn('hoursScheduled', 'Hours scheduled', ReportColumnType::Text),
            new ReportColumn('hoursTaught', 'Hours taught', ReportColumnType::Text),
            new ReportColumn('registered', 'Registered', ReportColumnType::Integer),
            new ReportColumn('showedUp', 'Showed up', ReportColumnType::Integer),
            new ReportColumn('passed', 'Passed', ReportColumnType::Integer),
            new ReportColumn('feesCollected', 'Fees collected', ReportColumnType::Money),
            new ReportColumn('earned', 'Earned', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('approved', 'Approved', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('paid', 'Paid', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('owed', 'Owed', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('reimbursed', 'Reimbursed', ReportColumnType::Money, VisibilityClass::Money, true),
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
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that reads instructor pay.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyInstructorEarningView, Permission::MoneyInstructorEarningMineView];
    }

    /**
     * It names each instructor.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * It is light: it reads only the classes submitted in the period.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * A row tells what its instructor earned.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
    }

    /**
     * A past period tells nothing beyond its rows.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The totals of what was earned, approved, paid, owed and reimbursed over every row, each currency apart.
     *
     * @param  ReportQuery  $query  The period.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return InstructorPayReportWords::totals(array_map(static fn (ReportRowValues $row): array => $row->cells, $this->found($query)), self::TOTALED);
    }

    /**
     * A row for each instructor and class, by instructor and then by class.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        return array_slice($this->found($query), 0, $limit + 1);
    }

    /**
     * Every row, in order.
     *
     * @param  ReportQuery  $query  The period.
     * @return list<ReportRowValues>
     */
    private function found(ReportQuery $query): array
    {
        $events = $this->classes->submittedIn($query);
        if ($events === []) {
            return [];
        }
        $keys = array_map(static fn (Event $event): int => $event->id, $events);
        $inForce = $this->arrangements->inForceOfEvents($events);
        $lines = $this->classes->lines($keys, $query);
        $statuses = $this->earnings->statusesAt(array_map(static fn (InstructorEarning $line): int => $line->id, $lines), $query->at, $query->to);
        $teachers = [];
        foreach ($inForce as $eventKey => [, , $shares]) {
            foreach ($shares as [$person]) {
                $teachers[$eventKey][$person->id] = true;
            }
        }
        $sums = [];
        foreach ($lines as $line) {
            if ($line->event_id === null) {
                continue;
            }
            $teachers[$line->event_id][$line->person_id] = true;
            $sum = $sums[$line->event_id][$line->person_id][$line->currency] ?? ['earned' => 0, 'approved' => 0, 'paid' => 0, 'owed' => 0, 'reimbursed' => 0];
            if ($line->type === InstructorEarningType::Reimbursement) {
                $sum['reimbursed'] += $line->amount;
                $sums[$line->event_id][$line->person_id][$line->currency] = $sum;

                continue;
            }
            $sum['earned'] += $line->amount;
            $status = $statuses[$line->id];
            if ($status !== InstructorEarningStatus::Waiting) {
                $sum['approved'] += $line->amount;
            }
            if ($status === InstructorEarningStatus::Paid) {
                $sum['paid'] += $line->amount;
            }
            if ($status === InstructorEarningStatus::Approved) {
                $sum['owed'] += $line->amount;
            }
            $sums[$line->event_id][$line->person_id][$line->currency] = $sum;
        }
        $people = $this->classes->people(array_merge([], ...array_map(static fn (array $byPerson): array => array_keys($byPerson), array_values($teachers))));
        $names = $this->classes->names($events);
        $meetings = $this->classes->meetings($keys);
        $timed = [];
        foreach ($events as $event) {
            $terms = $inForce[$event->id][0];
            if ($terms?->type === PayArrangementType::Hourly && $terms->hours === PaidHours::Taught) {
                $timed[$event->id] = array_keys($teachers[$event->id] ?? []);
            }
        }
        $taught = $this->times->secondsTaughtOf($timed);
        $heads = $this->figures->headCounts($events, $query->at);
        [$withMaterials, $without] = [[], []];
        foreach ($events as $event) {
            $terms = $inForce[$event->id][0];
            if ($terms?->type === PayArrangementType::FeePercent && $terms->materialsFeeCounts === true) {
                $withMaterials[] = $event;
            } else {
                $without[] = $event;
            }
        }
        $fees = $this->figures->feesCollected($withMaterials, true, $query->at) + $this->figures->feesCollected($without, false, $query->at);
        $registered = $this->registered($keys, $query);
        $passed = $this->passed($keys, $query);
        $currency = $this->classes->currency();

        $found = [];
        foreach ($events as $event) {
            $terms = $inForce[$event->id][0];
            $scheduled = 0;
            foreach ($meetings[$event->id] ?? [] as $meeting) {
                $scheduled += max(0, $meeting->ends_at->getTimestamp() - $meeting->starts_at->getTimestamp());
            }
            foreach (array_keys($teachers[$event->id] ?? []) as $personKey) {
                $person = $people[$personKey] ?? null;
                if ($person === null) {
                    continue;
                }
                $byCurrency = $sums[$event->id][$personKey] ?? [$terms?->amount->currency ?? $currency => ['earned' => 0, 'approved' => 0, 'paid' => 0, 'owed' => 0, 'reimbursed' => 0]];
                foreach ($byCurrency as $lineCurrency => $sum) {
                    $cells = [
                        'instructor' => $person->display_name,
                        'class' => $names[$event->id][0],
                        'arrangement' => InstructorPayReportWords::arrangement($terms),
                        'meetings' => count($meetings[$event->id] ?? []),
                        'hoursScheduled' => InstructorPayReportWords::hours($scheduled),
                        'hoursTaught' => isset($taught[$event->id][$personKey]) ? InstructorPayReportWords::hours($taught[$event->id][$personKey]) : null,
                        'registered' => $registered[$event->id] ?? 0,
                        'showedUp' => $heads[$event->id] ?? 0,
                        'passed' => $passed[$event->id] ?? 0,
                        'feesCollected' => new Money($fees[$event->id] ?? 0, $currency),
                    ];
                    foreach (self::TOTALED as $column) {
                        $cells[$column] = new Money($sum[$column], (string) $lineCurrency);
                    }
                    $found[] = [[$person->display_name, $person->id, $names[$event->id][0], $event->id, (string) $lineCurrency], new ReportRowValues($person->publicId(), $cells)];
                }
            }
        }
        usort($found, static fn (array $one, array $other): int => $one[0] <=> $other[0]);

        return array_map(static fn (array $one): ReportRowValues => $one[1], $found);
    }

    /**
     * The people with a seat confirmed and not canceled at the query's moment of each of some classes,
     * each once, with the most guests their seats bring, in one statement.
     *
     * @param  list<int>  $eventKeys  The classes' row keys.
     * @param  ReportQuery  $query  The moment.
     * @return array<int, int> By the classes' row keys; a class with none is left out.
     */
    private function registered(array $eventKeys, ReportQuery $query): array
    {
        $at = $query->atText();
        $rows = Registration::query()->whereIn('event_id', $eventKeys)->where('confirmed_at', '<=', $at)
            ->where(static fn (Builder $open): Builder => $open->whereNull('canceled_at')->orWhere('canceled_at', '>', $at))
            ->groupBy('event_id', 'person_id')->selectRaw('event_id, person_id, max(guest_count) as guests')->toBase()->get()->all();
        $counts = [];
        foreach ($rows as $row) {
            /** @var object{event_id: int|string, person_id: int|string, guests: int|string|null} $row */
            $counts[(int) $row->event_id] = ($counts[(int) $row->event_id] ?? 0) + 1 + (int) $row->guests;
        }

        return $counts;
    }

    /**
     * The people whose registration was marked completed by the query's moment of each of some classes,
     * each once, in one statement.
     *
     * @param  list<int>  $eventKeys  The classes' row keys.
     * @param  ReportQuery  $query  The moment.
     * @return array<int, int> By the classes' row keys; a class with none is left out.
     */
    private function passed(array $eventKeys, ReportQuery $query): array
    {
        $rows = Registration::query()->whereIn('event_id', $eventKeys)->where('completed_at', '<=', $query->atText())
            ->groupBy('event_id')->selectRaw('event_id, count(distinct person_id) as people')->toBase()->get()->all();
        $counts = [];
        foreach ($rows as $row) {
            /** @var object{event_id: int|string, people: int|string} $row */
            $counts[(int) $row->event_id] = (int) $row->people;
        }

        return $counts;
    }
}
