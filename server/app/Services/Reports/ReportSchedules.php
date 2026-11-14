<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\PermissionAnswer;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Reports\ReportPeriodKind;
use App\Enums\Reports\ReportScheduleFrequency;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Reports\ReportSchedule;
use App\Models\Reports\SavedView;
use App\Services\Memberships\MembershipDays;
use App\Services\Permissions\RoleGrantService;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Notifications\SharedPlace;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * Reports sent on a schedule (docs/design.md REP-5, REP-7, SLK-10): made and removed by an admin who
 * manages schedules, each with a proof, and sent each day one is due by {@see send()}.
 *
 * A schedule to a role is an export path for a report that holds personal data, so its maker needs the
 * permission to export personal data as well as the report's own (REP-7). Its holders are worked out
 * when it is sent, not when it was made: each holder then is given a run of their own, read through the
 * permission function like any run, so each sees only what they may see, and is told it is ready; the
 * sending is recorded as one export, with how many holders it went to. A schedule to a shared place
 * makes one run, for its maker, and posts only the report's name, its day and how many rows it found,
 * since nothing personal goes to a shared place (SLK-9). A schedule sent twice on one day makes no
 * second run and tells nobody twice.
 */
final readonly class ReportSchedules
{
    /**
     * @param  CursorPager  $pager  Pages the schedules.
     * @param  ReportEngine  $engine  Runs the reports.
     * @param  ReportRuns  $runs  Keeps a schedule's runs.
     * @param  ReportExports  $exports  Records a sending to a role.
     * @param  ReportNotices  $notices  Tells the holders and posts to a place.
     * @param  ReportDefinitions  $definitions  The catalogue.
     * @param  PermissionAnswer  $permissions  Whether the maker reaches the view they name.
     * @param  RoleGrantService  $holdings  Who holds a role now.
     * @param  MembershipDays  $days  The organization's days.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private CursorPager $pager,
        private ReportEngine $engine,
        private ReportRuns $runs,
        private ReportExports $exports,
        private ReportNotices $notices,
        private ReportDefinitions $definitions,
        private PermissionAnswer $permissions,
        private RoleGrantService $holdings,
        private MembershipDays $days,
        private LoggerInterface $log,
    ) {}

    /**
     * Make a schedule.
     *
     * @param  Caller  $caller  Who makes it.
     * @param  Person  $maker  The person they are.
     * @param  ReportDefinition  $definition  The report.
     * @param  ?SavedView  $view  The view it sends; null for the report with no parameters.
     * @param  ReportScheduleFrequency  $frequency  How often.
     * @param  ?Role  $role  The role whose holders it goes to; null for a place.
     * @param  ?SharedPlace  $place  The shared place it is posted to; null for a role.
     * @return ReportSchedule|Refusal As {@see ReportEngine::mayRun()}; `exportPermissionNeeded` for a
     *                                report that holds personal data sent to a role by a maker without
     *                                the permission to export it; `unknownReference` for a view that is
     *                                not the maker's or not of the report.
     *
     * @throws \InvalidArgumentException When neither or both of a role and a place are given.
     */
    public function create(Caller $caller, Person $maker, ReportDefinition $definition, ?SavedView $view, ReportScheduleFrequency $frequency, ?Role $role, ?SharedPlace $place): ReportSchedule|Refusal
    {
        if (($role === null) === ($place === null)) {
            throw new \InvalidArgumentException('A schedule goes to one role or one place.');
        }
        $allowed = $this->engine->mayRun($caller, $definition);
        if ($allowed !== true) {
            return $allowed;
        }
        if ($role !== null && $definition->holdsPersonalData() && ! $this->exports->mayExportPersonalData($caller)) {
            return ReportEngine::exportPermissionNeeded();
        }
        if ($view !== null && ($view->report_key !== $definition->key() || $this->permissions->forRecord($caller, Permission::ReportsSavedViewOwn, $view) !== true)) {
            return new Refusal(RefusalCode::UnknownReference, 'That saved view is not one of yours for this report.', 'A schedule sends a saved view of its own report that its maker holds.', ['savedViewId' => 'Not found.']);
        }

        return ReportSchedule::query()->create([
            'report_key' => $definition->key(),
            'saved_view_id' => $view?->id,
            'made_by_person_id' => $maker->id,
            'frequency' => $frequency,
            'role_id' => $role?->id,
            'place_plugin' => $place?->pluginId->value,
            'place' => $place?->place,
        ]);
    }

    /**
     * Remove a schedule.
     *
     * @param  ReportSchedule  $schedule  The schedule.
     */
    public function remove(ReportSchedule $schedule): void
    {
        $schedule->delete();
    }

    /**
     * The schedule an id names; null for none.
     *
     * @param  string  $publicId  Its id.
     */
    public function find(string $publicId): ?ReportSchedule
    {
        return ReportSchedule::query()->where('public_id', $publicId)->first();
    }

    /**
     * One page of every schedule, the oldest first.
     *
     * @param  PageRequest  $page  The page.
     * @return Page<ReportSchedule>|Refusal `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = ReportSchedule::query()->orderBy('id');

        /** @var Page<ReportSchedule>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * What a schedule names, for its answer: its view's public id, its role's public id and its maker.
     *
     * @param  ReportSchedule  $schedule  The schedule.
     * @return array{view: ?SavedView, role: ?Role, maker: ?Person}
     */
    public function namesOf(ReportSchedule $schedule): array
    {
        return [
            'view' => $schedule->saved_view_id === null ? null : SavedView::query()->whereKey($schedule->saved_view_id)->first(),
            'role' => $schedule->role_id === null ? null : Role::query()->whereKey($schedule->role_id)->first(),
            'maker' => Person::query()->whereKey($schedule->made_by_person_id)->first(),
        ];
    }

    /**
     * Send every schedule due on a day, each for what its frequency covers up to the day before. One
     * that cannot be sent is logged and the others are sent.
     *
     * @param  string  $day  The day, `Y-m-d`, in the organization's time zone.
     * @return int How many schedules were sent.
     *
     * @throws \LogicException Inside a transaction, since the notices are sent as they go.
     */
    public function sendDue(string $day): int
    {
        $sent = 0;
        foreach (ReportSchedule::query()->orderBy('id')->get() as $schedule) {
            if (! $this->isDue($schedule, $day)) {
                continue;
            }
            try {
                $this->send($schedule, $day);
                $sent++;
            } catch (\Throwable $thrown) {
                $this->log->error('A report schedule could not be sent', ['scheduleId' => $schedule->public_id, 'day' => $day, 'exception' => $thrown]);
            }
        }

        return $sent;
    }

    /**
     * Whether a schedule is due on a day: every day; weekly on the weekday it was made; monthly on the
     * day of the month it was made, or the month's last day where the month has fewer.
     *
     * @param  ReportSchedule  $schedule  The schedule.
     * @param  string  $day  The day, `Y-m-d`.
     */
    public function isDue(ReportSchedule $schedule, string $day): bool
    {
        $made = CarbonImmutable::parse($this->days->dayOf($schedule->created_at));
        $on = CarbonImmutable::parse($day);
        if ($on->lessThanOrEqualTo($made)) {
            return false;
        }

        return match ($schedule->frequency) {
            ReportScheduleFrequency::Daily => true,
            ReportScheduleFrequency::Weekly => $on->dayOfWeek === $made->dayOfWeek,
            ReportScheduleFrequency::Monthly => $on->day === min($made->day, $on->daysInMonth),
        };
    }

    /**
     * Send one schedule on a day.
     *
     * @param  ReportSchedule  $schedule  The schedule.
     * @param  string  $day  The day it is sent, `Y-m-d`.
     * @return int How many runs it made: none where it was sent that day already.
     *
     * @throws \LogicException Inside a transaction.
     */
    public function send(ReportSchedule $schedule, string $day): int
    {
        $definition = $this->definitions->find($schedule->report_key);
        if ($definition === null) {
            $this->log->warning('A report schedule names a report the catalogue no longer holds', ['scheduleId' => $schedule->public_id]);

            return 0;
        }
        ['view' => $view, 'role' => $role, 'maker' => $maker] = $this->namesOf($schedule);
        $query = $this->queryOf($definition, $schedule->frequency, $day, $view->parameters ?? []);
        $recipients = $role !== null ? $this->holdersOf($role) : ($maker === null ? [] : [$maker]);
        $made = [];
        $result = null;
        foreach ($recipients as $person) {
            $run = $this->runs->begin($definition->key(), $person->id, null, $query, false, $view?->group_by, $schedule->public_id, $day);
            if ($run === null) {
                continue;
            }
            if ($result === null) {
                $done = $this->engine->work($definition, $run);
                $result = $done->result;
                $made[] = [$person, $done];

                continue;
            }
            $made[] = [$person, $this->runs->finish($run, $result)];
        }
        if ($made === [] || $result === null) {
            return 0;
        }
        $rowCount = count($result->rows);
        if ($role !== null) {
            $people = count(array_unique(array_filter(array_map(static fn (ReportRowValues $row): ?string => $row->personId?->value, $result->rows))));
            $this->exports->recordScheduled($definition, $made[0][1], $rowCount, $people, 'role '.$role->public_id.': '.count($made).' holders');
            foreach ($made as [$person, $run]) {
                $this->notices->runReady($person, $definition->name(), $run);
            }
        } elseif ($schedule->place !== null && $schedule->place_plugin !== null) {
            $pluginId = PublicId::fromText($schedule->place_plugin);
            if ($pluginId instanceof PublicId) {
                $this->notices->posted(new SharedPlace($pluginId, $schedule->place), $definition->name(), $made[0][1], $rowCount, $schedule->public_id.'.'.$day);
            }
        }

        return count($made);
    }

    /**
     * Move what names one person to another, for a merge (MEM-14): who made each schedule.
     *
     * @param  int  $fromPersonKey  The person merged away.
     * @param  int  $toPersonKey  The person kept.
     */
    public function movePerson(int $fromPersonKey, int $toPersonKey): void
    {
        foreach (ReportSchedule::query()->where('made_by_person_id', $fromPersonKey)->orderBy('id')->get() as $schedule) {
            $schedule->fill(['made_by_person_id' => $toPersonKey]);
            $schedule->save();
        }
    }

    /**
     * The query a schedule's report is run with on a day: the day before for a report of one day, and
     * for a report of a period the day, the seven days or the month ending the day before.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  ReportScheduleFrequency  $frequency  How often it is sent.
     * @param  string  $day  The day it is sent.
     * @param  array<string, string>  $parameters  The view's parameters.
     */
    private function queryOf(ReportDefinition $definition, ReportScheduleFrequency $frequency, string $day, array $parameters): ReportQuery
    {
        $to = CarbonImmutable::parse($day)->subDay();
        $from = $definition->period() === ReportPeriodKind::Day ? $to : match ($frequency) {
            ReportScheduleFrequency::Daily => $to,
            ReportScheduleFrequency::Weekly => $to->subDays(6),
            ReportScheduleFrequency::Monthly => $to->subMonthNoOverflow()->addDay(),
        };

        return new ReportQuery($from->format('Y-m-d'), $to->format('Y-m-d'), $this->days->momentOf($to->format('Y-m-d')), $parameters);
    }

    /**
     * The people who hold a role now.
     *
     * @param  Role  $role  The role.
     * @return list<Person>
     */
    private function holdersOf(Role $role): array
    {
        $holders = [];
        $cursor = null;
        do {
            $page = $this->holdings->page(new PageRequest($cursor, PageRequest::MAXIMUM_LIMIT), $role);
            if ($page instanceof Refusal) {
                throw new \LogicException('A page of a role\'s holders this part asked for was refused.');
            }
            foreach ($page->items as $holding) {
                $holders[$holding->person->id] = $holding->person;
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return array_values($holders);
    }
}
