<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Access;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\Access\ListToolSessionsRequest;
use App\Http\Resources\Access\ToolSessionList;
use App\Models\People\Person;
use App\Services\Access\AccessRecords;
use App\Services\Access\ToolSessionFilters;
use App\Services\Access\ToolSessionResources;
use App\Services\Access\ToolSessions;
use App\Services\Lists\DayRanges;
use App\Services\RateLimits\AfterTransactions;
use App\Services\Tools\Tools;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the tool sessions (ACC-9, ACC-13): every tool session an allowed check opened at a tool, open or
 * ended, newest first by its start, each with the tool, the person, the hardware that opened it, how it
 * runs, its start and limit, and where it stands now. A caller whose holding is limited to an area is given
 * the tool sessions at the tools of that area and of every area inside it, and no other. A filter by id only
 * narrows the rows the caller reads, so a filter on nobody, on a tool that is not there or on a tool the
 * caller's holdings do not reach keeps none, the three alike. A filter on a tool is taken only from a caller
 * who may view tools somewhere; from anyone else it is refused, whatever it names, naming `access.tool.view`,
 * and counted as a security event.
 */
final readonly class ListToolSessions
{
    /**
     * @param  ToolSessions  $sessions  The sessions.
     * @param  ToolSessionResources  $resources  Their answers.
     * @param  AccessRecords  $records  What the caller's limits reach.
     * @param  PersonRepository  $people  A person a filter names.
     * @param  Authorizer  $permissions  Whether the caller may view tools anywhere.
     * @param  Tools  $tools  A tool a filter names.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(
        private ToolSessions $sessions,
        private ToolSessionResources $resources,
        private AccessRecords $records,
        private PersonRepository $people,
        private Authorizer $permissions,
        private Tools $tools,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
        private DayRanges $ranges,
    ) {}

    /**
     * @return ToolSessionList|Refusal A refusal with code `permissionMissing` for a filter on a tool from a
     *                                 caller who may view no tool, naming `access.tool.view`, `secondFactorNeeded`
     *                                 where only their roles would let them and those powers are not
     *                                 live, or `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListToolSessionsRequest $request): ToolSessionList|Refusal
    {
        $caller = Caller::of($request);
        if ($request->toolId() !== null) {
            $somewhere = $this->permissions->checkOperation($caller, Permission::AccessToolView);
            if ($somewhere !== true) {
                return $this->refused($caller, $somewhere);
            }
        }
        $person = $request->personId() === null ? null : $this->people->find($request->personId());
        $tool = $request->toolId() === null ? null : $this->tools->record($request->toolId());
        if (! $this->sessions->kept()
            || ($request->personId() !== null && $person === null)
            || ($request->toolId() !== null && ($tool === null || ! $this->records->isAuthorizedForArea($caller, Permission::AccessToolView, $tool->area_id)))) {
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

        return new ToolSessionList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }

    /**
     * The refusal of a filter on a tool from a caller who may view no tool, counted as a security event once
     * the operation's transaction has ended.
     */
    private function refused(Caller $caller, Refusal $refusal): Refusal
    {
        $this->after->run(function () use ($caller): void {
            $this->refusals->countPermissionRefusal($caller->logName());
        });

        return $refusal;
    }
}
