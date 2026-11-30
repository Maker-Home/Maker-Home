<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Access;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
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
use App\Support\Refusal;

/**
 * List the tool sessions (docs/design.md ACC-9, ACC-13, AUD-2): every session an allowed check opened at
 * a tool, open or ended, newest first by its start, each with the tool, the person, the hardware that
 * opened it, how it runs, its start and limit, and where it stands now. An admin reads it to see who used
 * a tool and for how long, and an area's steward to see their own area's tools: a caller whose holding is
 * limited to an area is given the sessions at the tools of that area and of every area inside it, and no
 * other, by the list's reach (`RowsReach`), cut in the query. It reads as the access record's own list does: a
 * filter by id only narrows the rows the caller reads, so a filter on nobody, on a tool that is not there or on a
 * tool the caller's holdings do not reach keeps none, the three alike. A filter on a tool shows which sessions
 * were at it, so it is taken only from a caller who may view tools somewhere: from anyone else it is refused,
 * whatever it names, naming `access.tool.view`, and counted as a security event. Each reading is recorded as a
 * sensitive read on each person it names, and on the person a filter looks up, but for the caller themselves.
 */
final readonly class ListToolSessions
{
    /**
     * @param  ToolSessions  $sessions  The sessions.
     * @param  ToolSessionAnswers  $answers  Their answers.
     * @param  AccessRecords  $records  What the caller's limits reach.
     * @param  PersonRecords  $people  A person a filter names.
     * @param  PermissionAnswer  $permissions  Whether the caller may view tools anywhere.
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
     * @return ToolSessionList|Refusal A refusal with code `permissionMissing` for a filter on a tool from a
     *                                 caller who may view no tool, naming `access.tool.view`, `secondFactorNeeded`
     *                                 where only their roles would let them and those powers are not
     *                                 live, or `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListToolSessionsRequest $request): ToolSessionList|Refusal
    {
        $caller = Caller::of($request);
        if ($request->toolId() !== null) {
            $somewhere = $this->permissions->forOperation($caller, Permission::AccessToolView);
            if ($somewhere !== true) {
                return $this->refused($caller, $somewhere);
            }
        }
        $person = $request->personId() === null ? null : $this->people->find($request->personId());
        $tool = $request->toolId() === null ? null : $this->tools->record($request->toolId());
        if (! $this->sessions->kept()
            || ($request->personId() !== null && $person === null)
            || ($request->toolId() !== null && ($tool === null || ! $this->records->reachesArea($caller, Permission::AccessToolView, $tool->area_id)))) {
            $none = Page::empty($request->page());

            return new ToolSessionList([], null, null, $none->totalSize, $none->totalSizeIsMore);
        }
        $page = $this->sessions->page($request->page(), new ToolSessionFilters(
            $this->records->rowAreas($caller, Permission::AccessToolSessionView),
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
     * The refusal of a filter on a tool from a caller who may view no tool: the permission function's own
     * answer, counted as a security event once the operation's transaction has ended.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Refusal  $refusal  The permission function's answer for `access.tool.view`.
     */
    private function refused(Caller $caller, Refusal $refusal): Refusal
    {
        $this->after->run(function () use ($caller): void {
            $this->refusals->refusedPermission($caller->logName());
        });

        return $refusal;
    }
}
