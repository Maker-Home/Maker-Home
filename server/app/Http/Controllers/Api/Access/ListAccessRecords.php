<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Access;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\Access\ListAccessRecordsRequest;
use App\Http\Resources\Access\AccessRecordList;
use App\Models\People\Person;
use App\Services\Access\AccessRecordFilters;
use App\Services\Access\AccessRecords;
use App\Services\Areas\Areas;
use App\Services\Hardware\HardwareService;
use App\Services\Lists\DayRanges;
use App\Services\RateLimits\AfterTransactions;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * List the access record (docs/design.md ACC-13, SEC-8, AUD-2, R608): every access check made with start,
 * allowed or refused, newest first, each with the moment, the answer, the reason, whether it let in a member the
 * agreements were not asked of (MIG-24), the type of credential, and the person, tool, area and hardware it names. It never holds what was scanned. An admin reads it to
 * answer why someone was refused, and an area's steward to see what happened at their own area: a caller
 * whose holding is limited to an area is given the entries of that area, of every area inside it and of
 * the tools there, and no other. A filter that names a person whose name the caller may not see, or
 * nobody, keeps no entry. A filter on a tool, an area or a piece of hardware is taken only from a caller
 * who may see the record it names, as the list of people refuses a filter on a field the caller may not
 * see, since an entry gives that record only to such a caller: from anyone else, for a record that is
 * there or one that is not, it is refused, naming the permission that shows it, and counted as a
 * security event. Each reading is recorded as a sensitive read on each person it names, and on the person a filter
 * looks up, whatever the page holds, but for the caller themselves. An entry that a door was kept unlocked
 * by itself for an event (EVT-39) is listed among the checks, naming no person, with until when and the
 * event, given only to a caller who may read that event. The admin's access record
 * page reads it when it opens, and again with each filter.
 */
final readonly class ListAccessRecords
{
    /**
     * @param  AccessRecords  $records  The entries and their answers.
     * @param  PersonRecords  $people  A person a filter names.
     * @param  PermissionAnswer  $permissions  Whether the caller may see that person's name.
     * @param  Tools  $tools  A tool a filter names.
     * @param  Areas  $areas  An area a filter names.
     * @param  HardwareService  $hardware  A piece of hardware a filter names.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(
        private AccessRecords $records,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
        private Tools $tools,
        private Areas $areas,
        private HardwareService $hardware,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
        private DayRanges $ranges,
    ) {}

    /**
     * One page of the access record.
     *
     * @param  ListAccessRecordsRequest  $request  The filters and the page.
     * @return AccessRecordList|Refusal A refusal with code `permissionMissing` for a filter on a tool, an
     *                                  area or a piece of hardware the caller may not see, naming the
     *                                  permission that shows it, `secondFactorNeeded` where only their
     *                                  roles would let them and those powers are not live, or
     *                                  `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListAccessRecordsRequest $request): AccessRecordList|Refusal
    {
        $caller = Caller::of($request);
        $person = $request->personId() === null ? null : $this->people->find($request->personId());
        $tool = $request->toolId() === null ? null : $this->tools->record($request->toolId());
        $area = $request->areaId() === null ? null : $this->areas->record($request->areaId());
        $piece = $request->hardwareId() === null ? null : $this->hardware->find($request->hardwareId());
        $unseen = match (true) {
            $request->toolId() !== null && ! $this->records->reachesArea($caller, Permission::AccessToolView, $tool?->area_id) => Permission::AccessToolView,
            $request->areaId() !== null && ! $this->records->reachesArea($caller, Permission::AccessAreaView, $area?->id) => Permission::AccessAreaView,
            $request->hardwareId() !== null && ! $this->records->reachesArea($caller, Permission::AccessHardwareView, $piece?->tool_id !== null ? $piece->tool?->area_id : $piece?->area_id) => Permission::AccessHardwareView,
            default => null,
        };
        if ($unseen !== null) {
            return $this->refused($caller, $unseen);
        }
        if (($request->personId() !== null && ! $this->namesShown($person, $caller))
            || ($request->toolId() !== null && $tool === null)
            || ($request->areaId() !== null && $area === null)
            || ($request->hardwareId() !== null && $piece === null)) {
            $none = Page::empty($request->page());

            return new AccessRecordList([], null, null, $none->totalSize, $none->totalSizeIsMore);
        }
        $page = $this->records->page($request->page(), new AccessRecordFilters(
            $this->records->reach($caller, Permission::AccessAccessRecordView),
            $area === null ? null : $this->areas->keysWithin([$area->public_id]),
            $person,
            $tool,
            $piece,
            $request->allowed(),
            $request->reason(),
            $request->checkedAtFrom($this->ranges),
            $request->checkedAtBefore($this->ranges),
            action: $request->action(),
            agreementsNotAsked: $request->agreementsNotAsked(),
        ));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new AccessRecordList($this->records->answers($page->items, $caller, $person), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }

    /**
     * The refusal of a filter on a record the caller may not see: the permission function's answer for
     * the permission that shows it, asked for every record, counted as a security event once the
     * operation's transaction has ended.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  The permission that shows the record.
     */
    private function refused(Caller $caller, Permission $permission): Refusal
    {
        $this->after->run(function () use ($caller): void {
            $this->refusals->refusedPermission($caller->logName());
        });
        $everyone = $this->permissions->holdsForEveryRecord($caller, $permission);

        return $everyone instanceof Refusal ? $everyone : StandardRefusals::permissionMissing($permission);
    }

    /**
     * Whether a person a filter names stands and the caller may see their name: a filter on anyone else is
     * answered as on nobody.
     *
     * @param  ?Person  $person  The person found; null for none.
     * @param  Caller  $caller  Who is calling.
     */
    private function namesShown(?Person $person, Caller $caller): bool
    {
        return $person !== null && in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $person->publicId()), true);
    }
}
