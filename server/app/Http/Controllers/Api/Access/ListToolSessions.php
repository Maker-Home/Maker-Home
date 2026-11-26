<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Access;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\Access\ListToolSessionsRequest;
use App\Http\Resources\Access\ToolSessionList;
use App\Models\People\Person;
use App\Services\Access\AccessRecords;
use App\Services\Access\ToolSessionAnswers;
use App\Services\Access\ToolSessionFilters;
use App\Services\Access\ToolSessions;
use App\Services\Lists\DayRanges;
use App\Services\RateLimits\AfterTransactions;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * List the tool sessions (docs/design.md ACC-9, ACC-13, AUD-2): every session an allowed check opened at
 * a tool, open or ended, newest first by its start, each with the tool, the person, the hardware that
 * opened it, how it runs, its start and limit, and where it stands now. An admin reads it to see who used
 * a tool and for how long, and an area's steward to see their own area's tools: a caller whose holding is
 * limited to an area is given the sessions at the tools of that area and of every area inside it, and no
 * other. It reads as the access record's own list does: a filter on a person whose name the caller may
 * not see, or nobody, or on a tool that is not there keeps no session, and a filter on a tool is taken
 * only from a caller who may see that tool: from anyone else it is refused, naming the permission that
 * shows it, and counted as a security event. Each reading is recorded as a sensitive read on each person
 * it names, and on the person a filter looks up, but for the caller themselves.
 */
final readonly class ListToolSessions
{
    /**
     * @param  ToolSessions  $sessions  The sessions.
     * @param  ToolSessionAnswers  $answers  Their answers.
     * @param  AccessRecords  $records  What the caller's limits reach.
     * @param  PersonRecords  $people  A person a filter names.
     * @param  PermissionAnswer  $permissions  Whether the caller may see that person's name.
     * @param  Tools  $tools  A tool a filter names.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(
        private ToolSessions $sessions,
        private ToolSessionAnswers $answers,
        private AccessRecords $records,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
        private Tools $tools,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
        private DayRanges $ranges,
    ) {}

    /**
     * One page of the sessions.
     *
     * @param  ListToolSessionsRequest  $request  The filters and the page.
     * @return ToolSessionList|Refusal A refusal with code `permissionMissing` for a filter on a tool the
     *                                 caller may not see, naming `access.tool.view`, `secondFactorNeeded`
     *                                 where only their roles would let them and those powers are not
     *                                 live, or `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListToolSessionsRequest $request): ToolSessionList|Refusal
    {
        $caller = Caller::of($request);
        $person = $request->personId() === null ? null : $this->people->find($request->personId());
        $tool = $request->toolId() === null ? null : $this->tools->record($request->toolId());
        if ($request->toolId() !== null && ! $this->records->reachesArea($caller, Permission::AccessToolView, $tool?->area_id)) {
            return $this->refused($caller);
        }
        if (! $this->sessions->kept()
            || ($request->personId() !== null && ! $this->namesShown($person, $caller))
            || ($request->toolId() !== null && $tool === null)) {
            $none = Page::empty($request->page());

            return new ToolSessionList([], null, null, $none->totalSize, $none->totalSizeIsMore);
        }
        $page = $this->sessions->page($request->page(), new ToolSessionFilters(
            $this->records->reach($caller, Permission::AccessToolSessionView),
            $person,
            $tool,
            $request->open(),
            $request->startedAtFrom($this->ranges),
            $request->startedAtBefore($this->ranges),
        ));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ToolSessionList($this->answers->of($page->items, $caller, $person), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }

    /**
     * The refusal of a filter on a tool the caller may not see: the permission function's answer for
     * `access.tool.view`, asked for every record, counted as a security event once the operation's
     * transaction has ended.
     *
     * @param  Caller  $caller  Who is calling.
     */
    private function refused(Caller $caller): Refusal
    {
        $this->after->run(function () use ($caller): void {
            $this->refusals->refusedPermission($caller->logName());
        });
        $everyone = $this->permissions->holdsForEveryRecord($caller, Permission::AccessToolView);

        return $everyone instanceof Refusal ? $everyone : StandardRefusals::permissionMissing(Permission::AccessToolView);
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
