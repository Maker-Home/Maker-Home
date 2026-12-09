<?php

declare(strict_types=1);

namespace App\Services\InstructorPay\Reports;

use App\Contracts\EventGround\ClassTimes;
use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\InstructorPay\CoursePayArrangement;
use App\Models\InstructorPay\EventPayArrangement;
use App\Models\InstructorPay\InstructorEarning;
use App\Models\InstructorPay\SubmittedPayArrangement;
use App\Models\Reimbursements\ReimbursementRequest;
use App\Services\InstructorPay\InstructorEarningReader;
use App\Services\InstructorPay\PayArrangementReader;
use App\Services\InstructorPay\PayTimedClasses;
use App\Services\Reimbursements\ReimbursementRequestReader;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the treasurer should look at, at the end of a day (docs/design.md INS-8, INS-2, INS-3, INS-5,
 * REP-2): each class with no pay arrangement set, submitted with none and still with none or published and
 * yet to be held; each meeting held of a class paid by the hours really taught at which an instructor's
 * start or stop was not recorded, as the class times answer it ({@see ClassTimes::notRecordedOf()}); and
 * each line that has waited for approval longer than a number of days, by the part's reader; and each
 * reimbursement request that has waited as long (PAY-79). Each row says which of the four it is. A row about a class names no one person, so the report is given only to
 * a caller who reads instructor pay for everyone ({@see WholeReport}); it names instructors, so it holds
 * personal data, and a row about one tells of their pay, of the class `money`.
 */
final readonly class InstructorPayToCheckReport implements WholeReport
{
    /** A class with no arrangement set. */
    public const string NO_ARRANGEMENT = 'noArrangement';

    /** A meeting at which an instructor's start or stop was not recorded. */
    public const string TIME_NOT_RECORDED = 'timeNotRecorded';

    /** A line waiting for approval longer than the days given. */
    public const string WAITING_LONG = 'waitingLong';

    /** A reimbursement request waiting longer than the days given. */
    public const string REQUEST_WAITING_LONG = 'requestWaitingLong';

    /** The days a line may wait where a run does not say: the usual review window. */
    private const string DEFAULT_WAITING_DAYS = '14';

    /** The days a run may give. */
    private const array WAITING_DAYS = ['7', '14', '30', '60', '90'];

    /** The order the four types are listed in. */
    private const array ORDER = [self::NO_ARRANGEMENT => 0, self::TIME_NOT_RECORDED => 1, self::WAITING_LONG => 2, self::REQUEST_WAITING_LONG => 3];

    /**
     * @param  InstructorPayReportClasses  $classes  The classes, their meetings and the people.
     * @param  PayArrangementReader  $arrangements  The terms in force, and who each class keeps.
     * @param  PayTimedClasses  $timed  Which classes are paid by the hours really taught.
     * @param  ClassTimes  $times  Whose times were not recorded.
     * @param  InstructorEarningReader  $earnings  The lines waiting at a moment.
     * @param  ReimbursementRequestReader  $requests  The reimbursement requests waiting at a moment.
     */
    public function __construct(
        private InstructorPayReportClasses $classes,
        private PayArrangementReader $arrangements,
        private PayTimedClasses $timed,
        private ClassTimes $times,
        private InstructorEarningReader $earnings,
        private ReimbursementRequestReader $requests,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'instructorPayToCheck';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Instructor pay to check';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Classes with no pay arrangement set, meetings of classes paid by the hours taught with a start or stop not recorded, and earnings and reimbursement requests waiting for approval too long.';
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
            new ReportNumber('noArrangement', 'A class whose attendance was submitted with no arrangement set and that has none set yet, since the day it was submitted; or a class published and not started by the end of the day with none set, its own or its course\'s, since the day it was published. An arrangement set is read as it stands now.'),
            new ReportNumber('timeNotRecorded', 'A meeting that ended by the end of the day, of a class paid by the hours really taught, at which an instructor of the class has no start or no stop recorded, since the day the meeting ended. The scheduled time stands for the time not recorded. Times are read as they stand now.'),
            new ReportNumber('waitingLong', 'A line on file and not approved at the end of the day, made more than the days given before it: 14 unless the run says otherwise. Since the day it was made.'),
            new ReportNumber('requestWaitingLong', 'A reimbursement request on file and neither approved, declined nor withdrawn at the end of the day, made more than the days given before it, as a line is. Since the day it was made.'),
        ];
    }

    /**
     * How many days a line may wait: one of its choices, so the engine refuses any other value.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [new ReportParameter('waitingDays', 'How many days a line or a reimbursement request may wait for approval before it is listed: 7, 14, 30, 60 or 90, and 14 unless given.', self::WAITING_DAYS)];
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
            new ReportColumn('type', 'Type', ReportColumnType::Text),
            new ReportColumn('class', 'Class', ReportColumnType::Text),
            new ReportColumn('meeting', 'Meeting', ReportColumnType::Date),
            new ReportColumn('instructor', 'Instructor', ReportColumnType::Text),
            new ReportColumn('since', 'Since', ReportColumnType::Date),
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
     * The permission that reads instructor pay, which it asks for everyone.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyInstructorEarningView];
    }

    /**
     * It names instructors.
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
     * A row about an instructor tells of their pay.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
    }

    /**
     * A past day tells nothing beyond its rows.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It has no money column.
     *
     * @param  ReportQuery  $query  The day.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * A row for each thing to look at: by type, then the oldest first.
     *
     * @param  ReportQuery  $query  The day, and the days a line may wait.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $found = [...$this->noArrangement($query), ...$this->timeNotRecorded($query), ...$this->waitingLong($query), ...$this->requestsWaitingLong($query)];
        usort($found, static fn (array $one, array $other): int => $one[0] <=> $other[0]);

        return array_map(static fn (array $one): ReportRowValues => $one[1], array_slice($found, 0, $limit + 1));
    }

    /**
     * The classes with no arrangement set: submitted with none and none set since, and published, not
     * started and with none in force.
     *
     * @param  ReportQuery  $query  The day.
     * @return list<array{0: array{int, string, int, int}, 1: ReportRowValues}>
     */
    private function noArrangement(ReportQuery $query): array
    {
        $at = $query->atText();
        $submitted = Event::query()->whereNotNull('course_id')->where('attendance_submitted_at', '<=', $at)
            ->whereIn('id', SubmittedPayArrangement::query()->whereNull('type')->select('event_id'))->orderBy('id')->get()->all();
        $upcoming = Event::query()->whereNotNull('course_id')->whereNull('attendance_submitted_at')->where('published_at', '<=', $at)
            ->where(static fn (Builder $open): Builder => $open->whereNull('canceled_at')->orWhere('canceled_at', '>', $at))
            ->whereIn('id', EventMeeting::query()->select('event_id'))
            ->whereNotIn('id', EventMeeting::query()->where('starts_at', '<=', $at)->select('event_id'))
            ->whereNotIn('id', EventPayArrangement::query()->select('event_id'))
            ->whereNotIn('course_id', CoursePayArrangement::query()->select('course_id'))->orderBy('id')->get()->all();
        $upcoming = array_values($upcoming);
        $submitted = array_values($submitted);
        $inForce = $this->arrangements->termsOfEvents($upcoming);
        $upcoming = array_values(array_filter($upcoming, static fn (Event $event): bool => $inForce[$event->id][0] === null));
        $names = $this->classes->names([...$submitted, ...$upcoming]);
        $rows = [];
        foreach ([[$submitted, 'attendance_submitted_at'], [$upcoming, 'published_at']] as [$events, $column]) {
            foreach ($events as $event) {
                $moment = $event->getAttribute($column);
                $since = $moment instanceof \DateTimeInterface ? $this->classes->dayOf($moment) : $query->to;
                $rows[] = [[self::ORDER[self::NO_ARRANGEMENT], $since, $event->id, 0], new ReportRowValues(null, [
                    'type' => self::NO_ARRANGEMENT,
                    'class' => $names[$event->id][0],
                    'meeting' => null,
                    'instructor' => null,
                    'since' => $since,
                ])];
            }
        }

        return $rows;
    }

    /**
     * The meetings that ended by the query's moment, of the classes paid by the hours really taught, at
     * which an instructor the class keeps has no start or no stop recorded: a row for each meeting and
     * instructor.
     *
     * @param  ReportQuery  $query  The day.
     * @return list<array{0: array{int, string, int, int}, 1: ReportRowValues}>
     */
    private function timeNotRecorded(ReportQuery $query): array
    {
        $at = $query->atText();
        $taughtHours = static fn (Builder $arrangement): Builder => $arrangement->where('type', PayArrangementType::Hourly->value)->where('hours', PaidHours::Taught->value);
        $candidates = Event::query()->whereNotNull('course_id')
            ->where(static fn (Builder $open): Builder => $open->whereNull('canceled_at')->orWhere('canceled_at', '>', $at))
            ->whereIn('id', EventMeeting::query()->where('ends_at', '<=', $at)->select('event_id'))
            ->where(static function (Builder $timed) use ($taughtHours): void {
                $timed->whereIn('id', $taughtHours(SubmittedPayArrangement::query())->select('event_id'))
                    ->orWhere(static function (Builder $live) use ($taughtHours): void {
                        $live->whereNotIn('id', SubmittedPayArrangement::query()->select('event_id'))->where(static function (Builder $either) use ($taughtHours): void {
                            $either->whereIn('id', $taughtHours(EventPayArrangement::query())->select('event_id'))
                                ->orWhere(static fn (Builder $ofCourse): Builder => $ofCourse->whereNotIn('id', EventPayArrangement::query()->select('event_id'))
                                    ->whereIn('course_id', $taughtHours(CoursePayArrangement::query())->select('course_id')));
                        });
                    });
            })->orderBy('id')->get()->all();
        $candidates = array_values($candidates);
        $timed = array_flip($this->timed->timedOf($candidates));
        $events = array_values(array_filter($candidates, static fn (Event $event): bool => isset($timed[$event->id])));
        if ($events === []) {
            return [];
        }
        $inForce = $this->arrangements->inForceOfEvents($events);
        $meetings = EventMeeting::query()->whereIn('event_id', array_keys($timed))->where('ends_at', '<=', $at)->orderBy('starts_at')->orderBy('id')->get()->all();
        $people = [];
        foreach ($meetings as $meeting) {
            $people[$meeting->id] = array_map(static fn (array $share): int => $share[0]->id, $inForce[$meeting->event_id][2] ?? []);
        }
        $missing = $this->times->notRecordedOf(array_filter($people, static fn (array $keys): bool => $keys !== []));
        $persons = $this->classes->people(array_merge([], ...array_values($missing)));
        $names = $this->classes->names($events);
        $rows = [];
        foreach ($meetings as $meeting) {
            foreach ($missing[$meeting->id] ?? [] as $personKey) {
                $person = $persons[$personKey] ?? null;
                if ($person === null) {
                    continue;
                }
                $since = $this->classes->dayOf($meeting->ends_at);
                $rows[] = [[self::ORDER[self::TIME_NOT_RECORDED], $since, $meeting->id, $person->id], new ReportRowValues($person->publicId(), [
                    'type' => self::TIME_NOT_RECORDED,
                    'class' => $names[$meeting->event_id][0] ?? '',
                    'meeting' => $this->classes->dayOf($meeting->starts_at),
                    'instructor' => $person->display_name,
                    'since' => $since,
                ])];
            }
        }

        return $rows;
    }

    /**
     * The lines on file and waiting for approval at the query's moment that were made more than the days
     * given before it.
     *
     * @param  ReportQuery  $query  The day, and the days a line may wait.
     * @return list<array{0: array{int, string, int, int}, 1: ReportRowValues}>
     */
    private function waitingLong(ReportQuery $query): array
    {
        $given = $query->parameter('waitingDays');
        $days = (int) (in_array($given, self::WAITING_DAYS, true) ? $given : self::DEFAULT_WAITING_DAYS);
        $before = $query->at->sub(new \DateInterval("P{$days}D"))->format('Y-m-d H:i:s.uP');
        $lines = $this->earnings->ofStatusAt(InstructorEarningStatus::Waiting, $query->at, $query->to)->where('created_at', '<', $before)->get()->all();
        $lines = array_values($lines);
        $people = $this->classes->people(array_map(static fn (InstructorEarning $line): int => $line->person_id, $lines));
        $events = $this->classes->classes(array_values(array_filter(array_map(static fn (InstructorEarning $line): ?int => $line->event_id, $lines), static fn (?int $key): bool => $key !== null)));
        $names = $this->classes->names(array_values($events));
        $rows = [];
        foreach ($lines as $line) {
            $person = $people[$line->person_id] ?? null;
            if ($person === null) {
                continue;
            }
            $since = $this->classes->dayOf($line->created_at);
            $rows[] = [[self::ORDER[self::WAITING_LONG], $since, $line->id, $person->id], new ReportRowValues($person->publicId(), [
                'type' => self::WAITING_LONG,
                'class' => $line->event_id === null ? '' : ($names[$line->event_id][0] ?? ''),
                'meeting' => null,
                'instructor' => $person->display_name,
                'since' => $since,
            ])];
        }

        return $rows;
    }

    /**
     * The reimbursement requests on file and waiting at the query's moment that were made more than the days
     * given before it (PAY-79).
     *
     * @param  ReportQuery  $query  The day, and the days a request may wait.
     * @return list<array{0: array{int, string, int, int}, 1: ReportRowValues}>
     */
    private function requestsWaitingLong(ReportQuery $query): array
    {
        $given = $query->parameter('waitingDays');
        $days = (int) (in_array($given, self::WAITING_DAYS, true) ? $given : self::DEFAULT_WAITING_DAYS);
        $before = $query->at->sub(new \DateInterval("P{$days}D"))->format('Y-m-d H:i:s.uP');
        $requests = array_values($this->requests->waitingAt($query->at)->where('created_at', '<', $before)->get()->all());
        $people = $this->classes->people(array_map(static fn (ReimbursementRequest $request): int => $request->person_id, $requests));
        $events = $this->classes->classes(array_values(array_filter(array_map(static fn (ReimbursementRequest $request): ?int => $request->event_id, $requests), static fn (?int $key): bool => $key !== null)));
        $names = $this->classes->names(array_values($events));
        $rows = [];
        foreach ($requests as $request) {
            $person = $people[$request->person_id] ?? null;
            if ($person === null) {
                continue;
            }
            $since = $this->classes->dayOf($request->created_at);
            $rows[] = [[self::ORDER[self::REQUEST_WAITING_LONG], $since, $request->id, $person->id], new ReportRowValues($person->publicId(), [
                'type' => self::REQUEST_WAITING_LONG,
                'class' => $request->event_id === null ? '' : ($names[$request->event_id][0] ?? ''),
                'meeting' => null,
                'instructor' => $person->display_name,
                'since' => $since,
            ])];
        }

        return $rows;
    }
}
