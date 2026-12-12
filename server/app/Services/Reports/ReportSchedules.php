<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Contracts\ActorContext;
use App\Contracts\Authorizer;
use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\People\SuspensionRepository;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialType;
use App\Enums\IntegrationKeys\IntegrationKeyState;
use App\Enums\Notifications\Channel;
use App\Enums\Reports\ReportPeriodType;
use App\Enums\Reports\ReportRunState;
use App\Enums\Reports\ReportScheduleFrequency;
use App\Http\Middleware\ResolveInputIds;
use App\Http\Resources\Reference;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Models\Reports\ReportSchedule;
use App\Models\Reports\SavedView;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Lists\DayRanges;
use App\Services\Memberships\MembershipDays;
use App\Services\Notifications\MessageTransports;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleGrantService;
use App\Support\ActedBy;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Audit\Actor;
use App\Support\IntegrationKeys\KeyStatus;
use App\Support\Notifications\TransportDestination;
use App\Support\Permissions\PersonGrants;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\Reports\KeptReportResult;
use App\Support\Reports\KeptReportRun;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * Reports sent on a schedule (docs/design.md REP-5, REP-7, SLK-10): made and removed by an admin who
 * manages schedules, each with a reauthentication, and sent for each day one is due by {@see sendDue()}.
 *
 * A schedule is made with the parameters, the group and the order of the saved view it names, copied
 * then, so it sends what was confirmed with a reauthentication whatever is done to the view later. Only
 * its maker's own view is named so: a view another person shares is answered as one that is not there,
 * and its reader saves a copy of their own. Until the migration that adds a schedule's order has run
 * ({@see ReportOrderColumns}), a schedule keeps none and sends its list's own order. A schedule to a role is an
 * export path for a report that holds personal data, so its maker needs the permission to export
 * personal data as well as the report's own (REP-7). A destination it posts to is at an installed
 * message transport that carries chat to a destination.
 *
 * What is due is worked out from the last day claimed (the working table `report_schedule_sends`), so a
 * day the scheduler missed is sent by its next run, the oldest first, once each, each day for the period
 * from the day it was due before to the day before ({@see ScheduleDays}). One run at a time: a run that
 * finds another at work ends at once. A day is claimed before it is sent and finished once every holder
 * was told, so a send that failed part way is finished by a later run, which works the runs still
 * waiting, records the export once and tells each holder, the notifier sending nothing twice.
 *
 * Its maker is a person, or an integration key given the permission to manage schedules (API-22), kept in
 * a pair of columns of which one is set. A schedule checks its maker again at every send: a person's sends
 * only while they are on file, are not suspended, and their roles still give the permission to manage schedules, the report's own, the
 * permissions its run asks for everyone by its parameters, its order and its day (as
 * {@see ReportEngine::mayAsk()} asks of a caller) and, for a report that holds personal data sent to a
 * role, the permission to export it; a key's sends only while the key stands (not revoked, not past its
 * end) and holds each of those permissions now, as {@see IntegrationKeyService::getStatus()} says. Where
 * one is gone it has outlived its maker, which is derived and not stored: nothing is sent, each day that
 * was due logs an error, which reaches the system faults list, and the list shows it. Each send is the
 * system's doing at its maker's request, so what it writes names the maker (AUD-4); a key's is the
 * system's for nobody, and its run for a destination and its export name the key.
 *
 * Holders are worked out when it is sent, not when it was made: each holder then is given a run of
 * their own, read through the permission function like any run, so each sees only what they may see,
 * and is told it is ready; the sending is recorded as one export, which names the schedule, its day and
 * its maker. A schedule to a destination makes one run, for its maker, and posts only the report's name
 * and its day, with how many rows it found only for a report that holds no personal data (SLK-9).
 */
final readonly class ReportSchedules
{
    /** The name of the lock a run of the sending holds. */
    public const string LOCK = 'reports.scheduleSends';

    /** What a send is recorded as caused by, on the trail of what it writes (AUD-4). */
    public const string CAUSE = 'reports.sendReportSchedules';

    /**
     * @param  CursorPager  $pager  Pages the schedules.
     * @param  ReportEngine  $engine  Runs the reports.
     * @param  ReportRuns  $runs  Keeps a schedule's runs.
     * @param  ReportExports  $exports  Records a sending to a role.
     * @param  ReportNotices  $notices  Tells the holders and posts to a destination.
     * @param  ReportDefinitions  $definitions  The catalogue.
     * @param  Authorizer  $permissions  Whether the maker reaches the view they name.
     * @param  RoleGrantService  $grants  Who holds a role now.
     * @param  RoleGrantReader  $roleGrants  What the maker's roles give now.
     * @param  SuspensionRepository  $suspensions  Whether the maker is suspended.
     * @param  MessageTransports  $transports  Whether a destination is at a transport that posts to it.
     * @param  ReportScheduleSends  $sends  The claims of the days sent.
     * @param  NamedLock  $locks  The lock a run holds.
     * @param  ActorContext  $actors  Each send acts as the system for the maker.
     * @param  HookAnnouncer  $hooks  Announces a schedule made.
     * @param  MembershipDays  $days  The organization's days.
     * @param  LoggerInterface  $log  The log.
     * @param  ReportOrderColumns  $orderColumns  Whether a schedule keeps its order yet.
     * @param  DayRanges  $ranges  Turns a view's preset of days into the bounds a send covers.
     * @param  IntegrationKeyService  $keys  Where a key that made a schedule stands now.
     * @param  KeyColumns  $keyColumns  Writes who made a schedule.
     */
    public function __construct(
        private CursorPager $pager,
        private ReportEngine $engine,
        private ReportRuns $runs,
        private ReportExports $exports,
        private ReportNotices $notices,
        private ReportDefinitions $definitions,
        private Authorizer $permissions,
        private RoleGrantService $grants,
        private RoleGrantReader $roleGrants,
        private SuspensionRepository $suspensions,
        private MessageTransports $transports,
        private ReportScheduleSends $sends,
        private NamedLock $locks,
        private ActorContext $actors,
        private HookAnnouncer $hooks,
        private MembershipDays $days,
        private LoggerInterface $log,
        private ReportOrderColumns $orderColumns,
        private DayRanges $ranges,
        private IntegrationKeyService $keys,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Make a schedule, in the caller's transaction, and announce it.
     *
     * @param  Caller  $caller  Who makes it.
     * @param  ActedBy  $maker  The person they are, or the integration key that calls alone.
     * @param  ReportDefinition  $definition  The report.
     * @param  ?SavedView  $view  The view whose parameters and group it sends; null for the report with
     *                            no parameters.
     * @param  ReportScheduleFrequency  $frequency  How often.
     * @param  ?Role  $role  The role whose holders it goes to; null for a destination.
     * @param  ?TransportDestination  $destination  The destination it is posted to; null for a role.
     * @return ReportSchedule|Refusal As {@see ReportEngine::mayRun()}, and as {@see ReportEngine::mayAsk()}
     *                                for the view's parameters and a day gone by; `exportPermissionNeeded` for a
     *                                report that holds personal data sent to a role by a maker without
     *                                the permission to export it; `unknownReference` for a view that is
     *                                not the maker's or not of the report, answered as one that is not
     *                                there, or for a destination at no transport that posts to a destination.
     *
     * @throws \InvalidArgumentException When neither or both of a role and a destination are given.
     */
    public function create(Caller $caller, ActedBy $maker, ReportDefinition $definition, ?SavedView $view, ReportScheduleFrequency $frequency, ?Role $role, ?TransportDestination $destination): ReportSchedule|Refusal
    {
        if (($role === null) === ($destination === null)) {
            throw new \InvalidArgumentException('A schedule goes to one role or one destination.');
        }
        $allowed = $this->engine->mayRun($caller, $definition);
        if ($allowed !== true) {
            return $allowed;
        }
        if ($role !== null && $definition->holdsPersonalData() && ! $this->exports->mayExportPersonalData($caller)) {
            return ReportEngine::exportPermissionNeeded();
        }
        if ($view !== null && ($view->report_key !== $definition->key() || $this->permissions->checkRecord($caller, Permission::ReportsSavedViewMineView, $view) !== true)) {
            return self::unknownReference('savedViewId');
        }
        $asked = $this->engine->mayAsk($caller, $definition, $view->parameters ?? [], $this->lastDaySent(), $view?->sort);
        if ($asked !== true) {
            return $asked;
        }
        if ($destination !== null) {
            $plugin = $this->transports->installed($destination->pluginId);
            if ($plugin?->recordId === null || ! MessageTransports::carries($plugin, Channel::ChatChannel)) {
                return new Refusal(RefusalCode::UnknownReference, 'The destination is at no message plugin that can post to it.', 'A schedule\'s destination names an installed message transport that declares it carries chat to a destination.', ['destination.pluginId' => 'No such transport posts to a destination.']);
            }
        }

        $schedule = ReportSchedule::query()->create([
            'report_key' => $definition->key(),
            'saved_view' => $view?->public_id,
            'parameters' => (object) ($view->parameters ?? []),
            'group_by' => $view?->group_by,
            ...($this->orderColumns->areThere() ? ['sort' => $view?->sort] : []),
            ...$this->keyColumns->columns($maker, 'report_schedules', 'made'),
            'frequency' => $frequency,
            'role_id' => $role?->id,
            'destination_plugin' => $destination?->pluginId->value,
            'destination' => $destination?->destination,
        ]);
        $this->hooks->announce(HookName::ReportScheduleCreated, [
            'reportScheduleId' => $schedule->public_id,
            'madeByPersonId' => $maker->person?->public_id,
            'madeByIntegrationKeyId' => $maker->key?->public_id,
            'roleId' => $role?->public_id,
            'reportKey' => $definition->key(),
            'frequency' => $frequency->value,
            'sendsPersonalData' => $role !== null && $definition->holdsPersonalData(),
        ]);

        return $schedule;
    }

    /**
     * The refusal of a reference to something that is not there, or is not the caller's, which is
     * answered the same, so an id tells nothing of whose it is (SEC-10).
     *
     * @param  string  $field  The field that names it.
     */
    public static function unknownReference(string $field): Refusal
    {
        return ResolveInputIds::unknown($field);
    }

    /**
     * Remove a schedule: it sends nothing more, and its runs no longer stand.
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
     * The name of the report a schedule sends, for a notice that names it; null for a schedule not
     * found or a report the catalogue no longer holds.
     *
     * @param  string  $publicId  The schedule's id.
     */
    public function reportNameOf(string $publicId): ?string
    {
        $schedule = $this->find($publicId);

        return $schedule === null ? null : $this->definitions->find($schedule->report_key)?->name();
    }

    /**
     * One page of every schedule, the oldest first.
     *
     * @param  PageRequest  $page  The page.
     * @return Page<ReportSchedule>|Refusal `invalidArgument` for a cursor this list did not give.
     */
    public function page(PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = ReportSchedule::query()->orderBy('id');

        /** @var Page<ReportSchedule>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * What a schedule names, for its answer: its role and its maker, a person or an integration key, and
     * whether it has outlived its maker.
     *
     * @param  ReportSchedule  $schedule  The schedule.
     * @return array{role: ?Role, maker: ?Person, makerKey: ?Reference, outlivedMaker: bool}
     */
    public function namesOf(ReportSchedule $schedule): array
    {
        return $this->namesOfEach([$schedule])[$schedule->id];
    }

    /**
     * What each of some schedules names, as {@see namesOf()} answers one: the roles, the makers and the
     * keys read once for them all, and whether each maker may still send it asked of each distinct maker
     * once ({@see makersStand()}).
     *
     * @param  list<ReportSchedule>  $schedules  The schedules.
     * @return array<int, array{role: ?Role, maker: ?Person, makerKey: ?Reference, outlivedMaker: bool}> By the schedule's row key.
     */
    public function namesOfEach(array $schedules): array
    {
        if ($schedules === []) {
            return [];
        }
        $roles = Role::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (ReportSchedule $schedule): ?int => $schedule->role_id, $schedules)))))->get()->keyBy('id');
        $people = Person::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (ReportSchedule $schedule): ?int => $schedule->made_by_person_id, $schedules)))))->get()->keyBy('id');
        $keys = IntegrationKey::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (ReportSchedule $schedule): ?int => $schedule->made_by_integration_key_id, $schedules)))))->get()->keyBy('id');
        $asked = [];
        foreach ($schedules as $schedule) {
            $asked[] = [$schedule, $this->makerAmong($schedule, $people->all(), $keys->all()), null];
        }
        $stand = $this->makersStand($asked);
        $names = [];
        foreach ($schedules as $schedule) {
            $names[$schedule->id] = [
                'role' => $schedule->role_id === null ? null : $roles->get($schedule->role_id),
                'maker' => $schedule->made_by_person_id === null ? null : $people->get($schedule->made_by_person_id),
                'makerKey' => $schedule->made_by_integration_key_id === null ? null : Reference::ofAny($keys->get($schedule->made_by_integration_key_id)),
                'outlivedMaker' => ! $stand[$schedule->id],
            ];
        }

        return $names;
    }

    /**
     * Send every schedule for each day it is due up to a day and has not been sent for, the oldest first,
     * and finish each day a run before left part way. One that cannot be sent is logged, left to the next
     * run, and the others are sent. A run that finds another at work sends nothing.
     *
     * @param  string  $today  The day, `Y-m-d`, in the organization's time zone.
     * @return ?int How many days of schedules were sent; null when another run was at work.
     *
     * @throws \LogicException Inside a transaction, since the notices are sent as they go.
     */
    public function sendDue(string $today): ?int
    {
        if (! $this->locks->acquireForSession(self::LOCK, 0)) {
            return null;
        }
        try {
            $sent = 0;
            foreach (ReportSchedule::query()->orderBy('id')->get() as $schedule) {
                $sent += $this->sendSchedule($schedule, $today);
            }
            $this->sends->purge(array_values(array_map(strval(...), ReportSchedule::query()->pluck('public_id')->all())));

            return $sent;
        } finally {
            $this->locks->releaseForSession(self::LOCK);
        }
    }

    /**
     * Move what names one person to another, for a merge (MEM-14): who made each schedule. A schedule an
     * integration key made names no person, and is left as it is.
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
     * Send one schedule for each day it is due and has not been sent for.
     *
     * @param  ReportSchedule  $schedule  The schedule.
     * @param  string  $today  The day.
     * @return int How many days were sent.
     */
    private function sendSchedule(ReportSchedule $schedule, string $today): int
    {
        $made = $this->days->dayOf($schedule->created_at);
        $last = $this->sends->lastDay($schedule->public_id) ?? $made;
        $days = array_values(array_unique([...$this->sends->unfinished($schedule->public_id), ...ScheduleDays::dueBetween($schedule->frequency, $made, $last, $today)]));
        $maker = $this->makerOf($schedule);
        $sent = 0;
        foreach ($days as $day) {
            $this->sends->claim($schedule->public_id, $day);
            try {
                $done = $this->actors->actingAs(self::actorFor($maker), fn (): bool => $this->sendDay($schedule, $maker, $day));
                $this->sends->finish($schedule->public_id, $day);
                if ($done) {
                    $sent++;
                }
            } catch (\Throwable $thrown) {
                $this->log->error('A report schedule could not be sent; the next run tries again', ['scheduleId' => $schedule->public_id, 'day' => $day, 'exception' => $thrown]);
            }
        }

        return $sent;
    }

    /**
     * Send one schedule for one day it was due, finishing what a run before began.
     *
     * @param  ReportSchedule  $schedule  The schedule.
     * @param  ?ActedBy  $maker  Its maker, a person or a key, as they stand.
     * @param  string  $day  The day it was due, `Y-m-d`.
     * @return bool Whether it sent; false where it sends nothing for the day.
     *
     * @throws \RuntimeException When a holder could not be told, after every other was.
     */
    private function sendDay(ReportSchedule $schedule, ?ActedBy $maker, string $day): bool
    {
        $definition = $this->definitions->find($schedule->report_key);
        if ($definition === null) {
            $this->log->warning('A report schedule names a report the catalogue no longer holds', ['scheduleId' => $schedule->public_id, 'day' => $day]);

            return false;
        }
        if ($maker === null || ! $this->makerStands($schedule, $maker, $definition)) {
            $this->log->error('A report schedule has outlived its maker and sends nothing', ['scheduleId' => $schedule->public_id, 'day' => $day]);

            return false;
        }
        $role = $schedule->role_id === null ? null : Role::query()->whereKey($schedule->role_id)->first();
        $query = $this->queryOf($definition, $schedule, $day);
        if ($role !== null) {
            foreach ($this->holdersOf($role) as $person) {
                $this->runs->begin($definition->key(), $person->id, null, $query, false, $schedule->group_by, $schedule->public_id, $day);
            }
        } else {
            $this->runs->begin($definition->key(), $maker->person?->id, $maker->key?->id, $query, false, $schedule->group_by, $schedule->public_id, $day);
        }
        [$done, $result] = $this->worked($definition, $this->runs->ofScheduleDay($schedule->public_id, $day));
        if ($done === [] || $result === null) {
            return false;
        }
        if ($role !== null) {
            $people = count(array_unique(array_filter(array_map(static fn (ReportRowValues $row): ?string => $row->personId?->value, $result->rows))));
            $this->exports->recordScheduled($definition, $schedule, $day, $maker, $done[0], count($result->rows), $people, 'role '.$role->public_id.': '.count($done).' holders');
            $this->tell($schedule, $definition, $done, $day);
        } elseif ($schedule->destination !== null && $schedule->destination_plugin !== null) {
            $pluginId = PublicId::fromText($schedule->destination_plugin);
            if ($pluginId instanceof PublicId) {
                $this->notices->posted(new TransportDestination($pluginId, $schedule->destination), $definition->name(), $done[0], $definition->holdsPersonalData() ? null : count(array_filter($result->rows, static fn (ReportRowValues $row): bool => $row->shownWith === null)), $schedule->public_id.'.'.$day);
            }
        }

        return true;
    }

    /**
     * The runs of a schedule's day, each done: the report is worked once, for the first run still
     * waiting where none is done yet, and every other waiting run is given that result.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  list<KeptReportRun>  $runs  The day's runs.
     * @return array{0: list<KeptReportRun>, 1: ?KeptReportResult} The runs done, and what they found.
     */
    private function worked(ReportDefinition $definition, array $runs): array
    {
        $result = null;
        foreach ($runs as $run) {
            if ($run->state === ReportRunState::Done) {
                $result ??= $run->result;
            }
        }
        $done = [];
        foreach ($runs as $run) {
            if ($run->state === ReportRunState::Waiting) {
                $run = $result === null ? $this->engine->work($definition, $run) : $this->runs->finish($run, $result);
                $result ??= $run->result;
            }
            if ($run->state === ReportRunState::Done) {
                $done[] = $run;
            }
        }

        return [$done, $result];
    }

    /**
     * Tell each holder their run is ready, each in a try of its own.
     *
     * @param  ReportSchedule  $schedule  The schedule.
     * @param  ReportDefinition  $definition  The report.
     * @param  list<KeptReportRun>  $runs  The runs, done.
     * @param  string  $day  The day.
     *
     * @throws \RuntimeException When a holder could not be told, after every other was.
     */
    private function tell(ReportSchedule $schedule, ReportDefinition $definition, array $runs, string $day): void
    {
        $failed = 0;
        foreach ($runs as $run) {
            $person = $this->engine->personOf($run);
            if ($person === null) {
                continue;
            }
            try {
                $this->notices->runReady($person, $definition->name(), $run);
            } catch (\Throwable $thrown) {
                $failed++;
                $this->log->warning('A holder of a report schedule\'s role could not be told now', ['scheduleId' => $schedule->public_id, 'day' => $day, 'runId' => $run->publicId->value, 'exception' => $thrown]);
            }
        }
        if ($failed > 0) {
            throw new \RuntimeException("{$failed} holders of the schedule's role could not be told now.");
        }
    }

    /**
     * Whether a schedule's maker may still send it, as they stand: a person on file, not suspended, and
     * their roles giving the permission to manage schedules, the report's own, the one that shows each
     * class its run tells beside its cells ({@see ReportEngine::classesAsked()}) and, for a report that
     * holds personal data sent to a role, the permission to export it; a key not revoked, not past its
     * end, and holding each of those now, as the permission function reads a key, where the global admin
     * permission holds every one.
     *
     * @param  ReportSchedule  $schedule  The schedule.
     * @param  ?ActedBy  $maker  Its maker, as they stand; null for none.
     * @param  ?ReportDefinition  $definition  Its report; looked up when null.
     */
    private function makerStands(ReportSchedule $schedule, ?ActedBy $maker, ?ReportDefinition $definition = null): bool
    {
        return $this->makersStand([[$schedule, $maker, $definition]])[$schedule->id];
    }

    /**
     * Whether each of some schedules' makers may still send it, as {@see makerStands()} says of one: the
     * suspensions read once for every maker who is a person, and what each distinct maker's roles or key
     * give read once for that maker.
     *
     * @param  list<array{ReportSchedule, ?ActedBy, ?ReportDefinition}>  $asked  Each schedule, its maker as
     *                                                                           they stand (null for none), and
     *                                                                           its report (looked up when null).
     * @return array<int, bool> By the schedule's row key.
     */
    private function makersStand(array $asked): array
    {
        $people = [];
        foreach ($asked as [, $maker]) {
            if ($maker?->person !== null) {
                $people[$maker->person->id] = $maker->person;
            }
        }
        $suspended = $people === [] ? [] : $this->suspensions->getCurrentByPerson(array_values($people));
        /** @var array<int, KeyStatus> $keyStatuses By the key's row key, each read once. */
        $keyStatuses = [];
        /** @var array<int, PersonGrants> $roleGrants By the person's row key, each read once. */
        $roleGrants = [];
        $stands = [];
        foreach ($asked as [$schedule, $maker, $definition]) {
            if ($maker === null || ($maker->person !== null && isset($suspended[$maker->person->id]))) {
                $stands[$schedule->id] = false;

                continue;
            }
            $definition ??= $this->definitions->find($schedule->report_key);
            $needed = [Permission::ReportsReportScheduleCreate];
            if ($definition !== null) {
                $needed[] = $definition->permissions()[0];
                if ($schedule->role_id !== null && $definition->holdsPersonalData()) {
                    $needed[] = Permission::ReportsReportRunExportPersonalData;
                }
                foreach ($this->engine->permissionsAsked($definition, $schedule->parameters, $this->lastDaySent(), $schedule->sort) as $permission) {
                    $needed[] = $permission;
                }
            }
            if ($maker->key !== null) {
                $status = $keyStatuses[$maker->key->id] ??= $this->keys->getStatus($maker->key);
                if ($status->state !== IntegrationKeyState::Working) {
                    $stands[$schedule->id] = false;
                } elseif (in_array(Permission::SystemGlobalAdmin, $status->granted, true)) {
                    $stands[$schedule->id] = true;
                } else {
                    $stands[$schedule->id] = array_diff(array_map(static fn (Permission $permission): string => $permission->value, $needed), array_map(static fn (Permission $permission): string => $permission->value, $status->granted)) === [];
                }

                continue;
            }
            if ($maker->person === null) {
                $stands[$schedule->id] = false;

                continue;
            }
            $held = $roleGrants[$maker->person->id] ??= $this->roleGrants->of($maker->person->id);
            $stands[$schedule->id] = array_filter($needed, static fn (Permission $permission): bool => ! $held->isGranted($permission)) === [];
        }

        return $stands;
    }

    /**
     * The last day a run sent today is for: the day before, since a schedule sends only days gone by
     * ({@see queryOf()}). What a run tells for a day before today is asked of the maker by it.
     */
    private function lastDaySent(): string
    {
        return CarbonImmutable::parse($this->days->today())->subDay()->format('Y-m-d');
    }

    /**
     * A schedule's maker as they stand: the person, or the integration key; null for a person merged away
     * or no longer on file, or a key no longer on file.
     *
     * @param  ReportSchedule  $schedule  The schedule.
     */
    private function makerOf(ReportSchedule $schedule): ?ActedBy
    {
        $person = $schedule->made_by_person_id === null ? null : Person::query()->whereKey($schedule->made_by_person_id)->first();
        $key = $schedule->made_by_person_id !== null || $schedule->made_by_integration_key_id === null ? null : IntegrationKey::query()->whereKey($schedule->made_by_integration_key_id)->first();

        return $this->makerAmong($schedule, $person === null ? [] : [$person->id => $person], $key === null ? [] : [$key->id => $key]);
    }

    /**
     * A schedule's maker as they stand, as {@see makerOf()} says it, among people and keys read already:
     * the person, unless merged away or not among them; else the key, unless not among them.
     *
     * @param  ReportSchedule  $schedule  The schedule.
     * @param  array<int, Person>  $people  People read, by row key, merged or not.
     * @param  array<int, IntegrationKey>  $keys  Keys read, by row key.
     */
    private function makerAmong(ReportSchedule $schedule, array $people, array $keys): ?ActedBy
    {
        if ($schedule->made_by_person_id !== null) {
            $person = $people[$schedule->made_by_person_id] ?? null;

            return $person === null || $person->merged_into_person_id !== null ? null : ActedBy::person($person);
        }
        $key = $schedule->made_by_integration_key_id === null ? null : ($keys[$schedule->made_by_integration_key_id] ?? null);

        return $key === null ? null : ActedBy::key($key);
    }

    /**
     * The system acting at a maker's request, with the sending as its cause (AUD-4): for a person, at
     * their request; for an integration key, for nobody.
     *
     * @param  ?ActedBy  $maker  The maker; null for one no longer on file.
     */
    private static function actorFor(?ActedBy $maker): Actor
    {
        return new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, forPersonId: $maker?->person?->public_id, cause: self::CAUSE);
    }

    /**
     * The query a schedule's report is run with for a day it was due: the day before for a report of
     * one day, today as it stands at the send for a report of the state now, and for a report of a period
     * the period from the day it was due before to the day before.
     * A preset of days the schedule keeps is counted from that day before, so a monthly "this month" sent
     * on the first covers the month just ended.
     *
     * @param  ReportDefinition  $definition  The report.
     * @param  ReportSchedule  $schedule  The schedule.
     * @param  string  $day  The day it was due.
     */
    private function queryOf(ReportDefinition $definition, ReportSchedule $schedule, string $day): ReportQuery
    {
        [$from, $to] = ScheduleDays::periodOf($schedule->frequency, $this->days->dayOf($schedule->created_at), $day);
        if ($definition->period() === ReportPeriodType::Day) {
            $from = $to;
        }
        if ($definition->period() === ReportPeriodType::Now) {
            $from = $to = $this->days->today();
        }

        return new ReportQuery($from, $to, $this->days->momentOf($to), $this->ranges->parameters($definition, $schedule->parameters, $to), $schedule->sort);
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
            $page = $this->grants->page(new PageRequest($cursor, PageRequest::MAXIMUM_LIMIT), $role);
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
