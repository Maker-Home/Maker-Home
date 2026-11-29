<?php

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\Access\AccessRegistrations;
use App\Contracts\Access\AccessUnlocks;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\LimitedReach;
use App\Contracts\Permissions\VisibleClassesOfMany;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessReason;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Access\AccessRecord as AccessRecordAnswer;
use App\Http\Resources\Access\AccessRuleRefusal;
use App\Http\Resources\Access\HardwareSummary;
use App\Http\Resources\Areas\AreaSummary;
use App\Http\Resources\IntegrationKeys\IntegrationKeySummary;
use App\Http\Resources\Roles\PersonSummary;
use App\Http\Resources\Tools\ToolSummary;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Areas\Areas;
use App\Services\Audit\AuditPath;
use App\Support\Api\Caller;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The reading of the access record (docs/design.md ACC-13, SEC-8, AUD-2, PRM-5, R608): a page of its
 * entries, newest first, kept to what the caller's limits reach, and the answer for each, put together
 * in a fixed number of statements for the whole page. It reads and never writes an entry.
 *
 * An entry belongs to the area of where the hardware that asked was located at that check: the area
 * itself, or the area of the tool, as the tool stands now. A caller whose holding of the permission is
 * limited to areas is given the entries of those areas and of every area inside them alone; an entry
 * made at no tool and no area is under no limit, so only a caller who holds the permission for every
 * entry is given it.
 *
 * An entry of a class pass names the registration the pass is for, by its id, only to a caller who may
 * see that registration: one who is given the entry's person and either is that person or may see every
 * registration for events (`events.eventRegistration.view`), and is otherwise null (EVT-37, R129). Each other record an
 * entry names is given only to a caller who may be given that record, and is otherwise null, as for none: the person to a caller who may see their name, the tool, the area and the hardware
 * each to a caller who may see it, the event a door was kept unlocked for to a caller who may read
 * that event, as its read decides (EVT-39), and who unlocked it by hand, a person to a caller who may see
 * their name and a key to a caller who may see integration keys (HW-16). Looking up who came in is
 * recorded (AUD-2): one sensitive read on each person a page names, who unlocked a place among them, but
 * for the caller themselves, in the request's transaction.
 */
final readonly class AccessRecords
{
    /** How many people of a list are asked at once whether the caller may name them, before its page is cut. */
    private const int ASK_BATCH = 500;

    /**
     * @param  CursorPager  $pager  Pages the list.
     * @param  LimitedReach  $limits  Which areas a limited caller's holdings name.
     * @param  Areas  $areas  The areas inside those.
     * @param  VisibleClassesOfMany  $visible  Whose names the caller may see.
     * @param  AuditPath  $audit  Records the reading.
     * @param  AccessRegistrations  $registrations  The registration each class pass shown is for.
     * @param  PermissionAnswer  $permissions  Whether the caller may see every registration for events, and integration keys.
     * @param  AccessUnlocks  $unlocks  The event each unlock entry names, to a caller who may read it.
     */
    public function __construct(
        private CursorPager $pager,
        private LimitedReach $limits,
        private Areas $areas,
        private VisibleClassesOfMany $visible,
        private AuditPath $audit,
        private AccessRegistrations $registrations,
        private PermissionAnswer $permissions,
        private AccessUnlocks $unlocks,
    ) {}

    /**
     * The row keys of the areas a caller reaches with a permission that may be limited to areas.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @return ?list<int> Null where the caller holds it for every record; otherwise the areas their limits name and every area inside them.
     */
    public function reach(Caller $caller, Permission $permission): ?array
    {
        $within = $this->limits->limitedTo($caller, $permission, HoldingLimitType::Area);

        return $within === null ? null : $this->areas->keysWithin($within);
    }

    /**
     * Whether a caller reaches a record of an area with a permission that may be limited to areas: for
     * every record, or within an area their limits name.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission.
     * @param  ?int  $areaKey  The record's area, by row key; null for none, which only a reach of every record takes in.
     */
    public function reachesArea(Caller $caller, Permission $permission, ?int $areaKey): bool
    {
        return self::reaches($this->reach($caller, $permission), $areaKey);
    }

    /**
     * Keep a query of the entries to those that belong to some areas: the area each was made at, or its
     * tool's area now. An entry names a tool or an area and never both (`access_records_one_location`), so
     * the two halves are written apart, each on a column the indexes of the access record lead with.
     *
     * @param  Builder<AccessRecord>  $query  The query; changed in place.
     * @param  ?list<int>  $areaKeys  The areas, by row key; null keeps every entry, and none keeps none.
     */
    public static function keepToAreas(Builder $query, ?array $areaKeys): void
    {
        if ($areaKeys === null) {
            return;
        }
        if ($areaKeys === []) {
            $query->whereRaw('false');

            return;
        }
        $query->where(static fn (Builder $inAreas): Builder => $inAreas->whereIn('access_records.area_id', $areaKeys)
            ->orWhereIn('access_records.tool_id', static fn (QueryBuilder $tools): QueryBuilder => $tools->select('tools.id')->from('tools')->whereIn('tools.area_id', $areaKeys)));
    }

    /**
     * Keep a query of records of an area to those that belong to some areas, by the SQL that gives each
     * record's area: a tool's sessions by the tool's area now.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  The query; changed in place.
     * @param  ?list<int>  $areaKeys  The areas, by row key; null keeps every record, and none keeps none.
     * @param  literal-string  $areaSql  The area of a record of the query, as SQL, holding no value.
     */
    public static function keepToAreasBy(Builder $query, ?array $areaKeys, string $areaSql): void
    {
        if ($areaKeys === null) {
            return;
        }
        $areaKeys === [] ? $query->whereRaw('false') : $query->whereRaw($areaSql.' IN ('.implode(', ', array_fill(0, count($areaKeys), '?')).')', $areaKeys);
    }

    /**
     * One page of the entries, newest first: a page of {@see listQuery()}.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  AccessRecordFilters  $filters  Which entries are kept.
     * @return Page<AccessRecord>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(PageRequest $page, AccessRecordFilters $filters): Page|Refusal
    {
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $this->listQuery($filters);

        /** @var Page<AccessRecord>|Refusal */
        return $this->pager->page($ordered, $page);
    }

    /**
     * One page of the entries, newest first, with every entry that names a person the caller may not
     * name left out before the page is cut, and an unlock entry, which names no person, kept: the people
     * of the entries the filters keep are asked once, {@see ASK_BATCH} at a time, whose names the caller
     * may see, and those are a condition of the list's query, so every page but the last is full.
     *
     * @param  PageRequest  $page  The page asked for.
     * @param  AccessRecordFilters  $filters  Which entries are kept.
     * @param  Caller  $caller  Who is asking.
     * @return Page<AccessRecord>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function pageNamedTo(PageRequest $page, AccessRecordFilters $filters, Caller $caller): Page|Refusal
    {
        $query = $this->listQuery($filters);
        /** @var list<int> $personKeys */
        $personKeys = (clone $query)->reorder()->whereNotNull('person_id')->distinct()->pluck('person_id')->all();
        $named = [];
        foreach (array_chunk($personKeys, self::ASK_BATCH) as $batch) {
            $people = array_values(Person::query()->whereKey($batch)->get()->all());
            $classes = $this->visible->visibleClassesOfMany($caller, $people);
            foreach ($people as $person) {
                if (in_array(VisibilityClass::Name, $classes[$person->public_id] ?? [], true)) {
                    $named[] = $person->id;
                }
            }
        }
        $query->where(static fn (Builder $shown): Builder => $shown->where('action', AccessAction::Unlock->value)
            ->orWhereRaw('person_id = any(?::bigint[])', ['{'.implode(',', $named).'}']));
        /** @var Builder<Model> $ordered The pager takes any model's query. */
        $ordered = $query;

        /** @var Page<AccessRecord>|Refusal */
        return $this->pager->page($ordered, $page);
    }

    /**
     * The query of the list, unpaged: the entries the filters keep, newest first, the later made first
     * among those of one moment. The list pages it, and its report reads it whole (REP-3).
     *
     * @param  AccessRecordFilters  $filters  Which entries are kept.
     * @return Builder<AccessRecord>
     */
    public function listQuery(AccessRecordFilters $filters): Builder
    {
        $query = AccessRecord::query();
        foreach ([$filters->within, $filters->inAreas] as $keys) {
            self::keepToAreas($query, $keys);
        }
        if ($filters->unlocksOfEvent === null) {
            self::keepChecks($query, $filters);
        } else {
            $eventKey = $filters->unlocksOfEvent;
            $query->where(static function (Builder $kept) use ($filters, $eventKey): void {
                $kept->where(static function (Builder $checks) use ($filters): void {
                    self::keepChecks($checks, $filters);
                })->orWhere(static function (Builder $unlocks) use ($eventKey): void {
                    $unlocks->where('action', AccessAction::Unlock->value)->where('event_id', $eventKey);
                });
            });
        }
        if ($filters->person !== null) {
            $query->where('person_id', $filters->person->id);
        }
        if ($filters->tool !== null) {
            $query->where('tool_id', $filters->tool->id);
        }
        if ($filters->hardware !== null) {
            $hardwareId = $filters->hardware->id;
            $query->whereIn('integration_key_id', static fn (QueryBuilder $keys): QueryBuilder => $keys->select('id')->from('integration_keys')->where('hardware_id', $hardwareId));
        }
        if ($filters->allowed !== null) {
            $query->where('allowed', $filters->allowed);
        }
        if ($filters->reason instanceof AccessReason) {
            $query->where('reason', $filters->reason->value);
        }
        if ($filters->agreementsNotAsked !== null) {
            $query->where('agreements_not_asked', $filters->agreementsNotAsked);
        }
        if ($filters->checkedAtFrom !== null) {
            $query->where('checked_at', '>=', $filters->checkedAtFrom->format(IntegrationKey::MOMENT_FORMAT));
        }
        if ($filters->checkedAtBefore !== null) {
            $query->where('checked_at', '<', $filters->checkedAtBefore->format(IntegrationKey::MOMENT_FORMAT));
        }

        return $query->orderByDesc('checked_at')->orderByDesc('id');
    }

    /**
     * Keep a query of the entries to the class passes and the action the filters name.
     *
     * @param  Builder<AccessRecord>  $query  The query; changed in place.
     * @param  AccessRecordFilters  $filters  Which entries are kept.
     */
    private static function keepChecks(Builder $query, AccessRecordFilters $filters): void
    {
        if ($filters->classPasses !== null) {
            $filters->classPasses === [] ? $query->whereRaw('false') : $query->whereIn('class_pass_id', $filters->classPasses);
        }
        if ($filters->action !== null) {
            $query->where('action', $filters->action->value);
        }
    }

    /**
     * The answers for some entries, in their order, and one sensitive read recorded on each person they
     * name to the caller, and on the person a filter looked up whatever the page holds, but for the caller
     * themselves (AUD-2): the look-up is the act.
     *
     * @param  list<AccessRecord>  $records  The entries, saved.
     * @param  Caller  $caller  Who is asking.
     * @param  ?Person  $lookedUp  The person a filter named, whose name the caller may see; null where none was named.
     * @return list<AccessRecordAnswer>
     */
    public function answers(array $records, Caller $caller, ?Person $lookedUp = null): array
    {
        $people = self::byKey(Person::query(), [...array_map(static fn (AccessRecord $record): ?int => $record->person_id, $records), ...array_map(static fn (AccessRecord $record): ?int => $record->unlocked_by_person_id, $records)]);
        $named = $this->visible->visibleClassesOfMany($caller, array_values($people));
        $tools = self::byKey(Tool::query(), array_map(static fn (AccessRecord $record): ?int => $record->tool_id, $records));
        $areas = self::byKey(Area::query(), array_map(static fn (AccessRecord $record): ?int => $record->area_id, $records));
        $keys = self::byKey(IntegrationKey::query(), [...array_map(static fn (AccessRecord $record): ?int => $record->integration_key_id, $records), ...array_map(static fn (AccessRecord $record): ?int => $record->unlocked_by_integration_key_id, $records)]);
        $hardware = self::byKey(Hardware::query()->with('tool'), array_map(static fn (IntegrationKey $key): ?int => $key->hardware_id, array_values($keys)));
        $toolReach = $this->reach($caller, Permission::AccessToolView);
        $areaReach = $this->reach($caller, Permission::AccessAreaView);
        $hardwareReach = $this->reach($caller, Permission::AccessHardwareView);
        $seesRegistrations = $this->permissions->forOperation($caller, Permission::EventsEventRegistrationView) === true;
        $seesKeys = $this->permissions->holdsForEveryRecord($caller, Permission::SystemIntegrationKeyView) === true;
        $registrationIds = $this->registrations->registrationIdsOf(array_values(array_filter(array_map(static fn (AccessRecord $record): ?int => $record->class_pass_id, $records), static fn (?int $key): bool => $key !== null)));
        $events = $this->unlocks->summariesFor(array_values(array_filter(array_map(static fn (AccessRecord $record): ?int => $record->event_id, $records), static fn (?int $key): bool => $key !== null)), $caller);
        $shown = $lookedUp === null ? [] : [$lookedUp->id => $lookedUp];
        $answers = [];
        foreach ($records as $record) {
            $person = self::named($record->person_id, $people, $named);
            if ($person !== null) {
                $shown[$person->id] = $person;
            }
            $unlocker = self::named($record->unlocked_by_person_id, $people, $named);
            if ($unlocker !== null) {
                $shown[$unlocker->id] = $unlocker;
            }
            $unlockingKey = ! $seesKeys || $record->unlocked_by_integration_key_id === null ? null : $keys[$record->unlocked_by_integration_key_id] ?? null;
            $tool = $record->tool_id === null ? null : $tools[$record->tool_id] ?? null;
            $area = $record->area_id === null ? null : $areas[$record->area_id] ?? null;
            $key = $record->integration_key_id === null ? null : $keys[$record->integration_key_id] ?? null;
            $piece = $key?->hardware_id === null ? null : $hardware[$key->hardware_id] ?? null;
            $answers[] = new AccessRecordAnswer(
                $record->publicId(),
                $record->checked_at,
                $record->action,
                $record->allowed,
                $record->reason,
                $record->agreements_not_asked,
                $record->credential_type,
                $person === null ? null : PersonSummary::of($person),
                $tool !== null && self::reaches($toolReach, $tool->area_id) ? ToolSummary::of($tool) : null,
                $area !== null && self::reaches($areaReach, $area->id) ? AreaSummary::of($area) : null,
                $piece !== null && self::reaches($hardwareReach, $piece->tool_id !== null ? $piece->tool?->area_id : $piece->area_id) ? HardwareSummary::of($piece) : null,
                $record->class_pass_id === null || $person === null || ! ($seesRegistrations || $caller->personId?->value === $person->public_id) ? null : $registrationIds[$record->class_pass_id] ?? null,
                AccessRuleRefusal::of($record),
                $record->event_id === null ? null : $events[$record->event_id] ?? null,
                $record->unlocked_until,
                $unlocker === null ? null : PersonSummary::of($unlocker),
                $unlockingKey === null ? null : IntegrationKeySummary::of($unlockingKey),
            );
        }
        foreach ($shown as $person) {
            if ($caller->personId?->value !== $person->public_id) {
                $this->audit->recordSensitiveRead($person);
            }
        }

        return $answers;
    }

    /**
     * The person a column of an entry names, where the caller may see their name; null otherwise.
     *
     * @param  ?int  $personKey  The person, by row key; null for none.
     * @param  array<int, Person>  $people  The people the page names, by row key.
     * @param  array<string, list<VisibilityClass>>  $named  What of each person the caller may see, by the person's id.
     */
    private static function named(?int $personKey, array $people, array $named): ?Person
    {
        $person = $personKey === null ? null : $people[$personKey] ?? null;

        return $person !== null && in_array(VisibilityClass::Name, $named[$person->public_id] ?? [], true) ? $person : null;
    }

    /**
     * Whether a reach takes in a record of an area.
     *
     * @param  ?list<int>  $reach  The areas reached, by row key; null for every record.
     * @param  ?int  $areaId  The record's area; null for none, which only a reach of every record takes in.
     */
    public static function reaches(?array $reach, ?int $areaId): bool
    {
        return $reach === null || ($areaId !== null && in_array($areaId, $reach, true));
    }

    /**
     * Some records by their row keys, read in one statement; a key left null is skipped. The list's
     * report reads each batch's records through it too.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query  The query of the records.
     * @param  list<?int>  $keys  The row keys.
     * @return array<int, TModel>
     */
    public static function byKey(Builder $query, array $keys): array
    {
        $wanted = array_values(array_unique(array_filter($keys, static fn (?int $key): bool => $key !== null)));
        if ($wanted === []) {
            return [];
        }
        $found = [];
        foreach ($query->whereKey($wanted)->get() as $model) {
            $key = $model->getKey();
            $found[is_int($key) ? $key : (int) (is_numeric($key) ? $key : 0)] = $model;
        }

        return $found;
    }
}
