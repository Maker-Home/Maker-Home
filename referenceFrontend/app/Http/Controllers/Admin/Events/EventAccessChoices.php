<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\AccessAreaList;
use App\ApiClient\ApiPool;
use App\ApiClient\EventAccess;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\Tool;
use App\ApiClient\ToolList;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\AreaTree;
use App\Support\Admin\Events\EventAccessFields;
use App\Support\Admin\PlaceShown;
use App\Support\Api\ShownRefusal;

/**
 * The places the Access fields offer (docs/design.md EVT-34; resources/views/admin/shared/eventAccessFields.blade.php):
 * the areas from listAreas, drawn as their tree, and the tools from listTools, by name, each one page of
 * the largest the API gives, without the retired ones. Each is asked only of an admin who may make its call,
 * and the tools only of one who may also call listAreas, whose permission the server checks every place
 * named against today: the server reaches a tool through its area, so an admin without it would be
 * refused every tool ticked. A place already set
 * that the list does not offer, past the page or retired since, is drawn after the list by the name the
 * server answered, a retired one marked so, so the admin sees it ticked and may take it off. A list the
 * admin may not see is null, and the partial draws it disabled. Beside them, for a door kept unlocked by
 * itself (EVT-39), the limit readOrganization answers, and the time a door not set yet starts at
 * ({@see EventAccessFields::startingUnlock()}).
 */
final readonly class EventAccessChoices
{
    /** The most of each offered: the largest page the API gives. */
    public const int MOST = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $person  What the admin may see.
     * @param  RefusalsForPeople  $refusals  A refused list as the form shows it.
     * @param  OrganizationTime  $organization  The organization's limit of a door kept unlocked.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private OrganizationTime $organization,
    ) {}

    /**
     * The choices, around what is set now.
     *
     * @param  ?EventAccess  $access  What is set now, as the server answered it; null for a new course.
     * @param  ?int  $meetingSeconds  The length of the event's first meeting, or of the course's meeting; null where none is known.
     * @return array{areas: list<array{id: string, name: string, depth: int, retired: bool}>|ShownRefusal|null, tools: list<array{id: string, name: string, retired: bool}>|ShownRefusal|null, unlockLimit: ?int, unlockStart: int} The limit is null where readOrganization could not be read.
     */
    public function around(?EventAccess $access, ?int $meetingSeconds): array
    {
        return $this->aroundAnswered(
            $access,
            $meetingSeconds,
            $this->mayListAreas() ? $this->pool->listAreas(limit: self::MOST)->answer() : null,
            $this->mayListTools() ? $this->pool->listTools(limit: self::MOST)->answer() : null,
        );
    }

    /**
     * Ask, in the request's pool, for the areas a registration may open, where the admin may see them. It
     * sends nothing.
     *
     * @param  ApiPool  $pool  The request's reads sent together.
     * @return ?PendingCall<AccessAreaList> Null where the admin may not see areas, and nothing was asked.
     */
    public function askAreas(ApiPool $pool): ?PendingCall
    {
        return $this->mayListAreas() ? $pool->listAreas(limit: self::MOST) : null;
    }

    /**
     * Ask, in the request's pool, for the tools a registration may let its holder use, where the admin may
     * name them. It sends nothing.
     *
     * @param  ApiPool  $pool  The request's reads sent together.
     * @return ?PendingCall<ToolList> Null where the admin may not name places, and nothing was asked.
     */
    public function askTools(ApiPool $pool): ?PendingCall
    {
        return $this->mayListTools() ? $pool->listTools(limit: self::MOST) : null;
    }

    /**
     * The choices, around what is set now, from the lists as they were answered ({@see around()}).
     *
     * @param  ?EventAccess  $access  What is set now, as the server answered it; null for a new course.
     * @param  ?int  $meetingSeconds  The length of the event's first meeting, or of the course's meeting; null where none is known.
     * @param  AccessAreaList|Refusal|null  $areas  listAreas's answer; null where it was not read.
     * @param  ToolList|Refusal|null  $tools  listTools's answer; null where it was not read.
     * @return array{areas: list<array{id: string, name: string, depth: int, retired: bool}>|ShownRefusal|null, tools: list<array{id: string, name: string, retired: bool}>|ShownRefusal|null, unlockLimit: ?int, unlockStart: int} The limit is null where readOrganization could not be read.
     */
    public function aroundAnswered(?EventAccess $access, ?int $meetingSeconds, AccessAreaList|Refusal|null $areas, ToolList|Refusal|null $tools): array
    {
        $set = EventAccessFields::ofAnswer($access);
        $limit = $this->organization->organization()?->doorUnlockMaxSeconds;

        return [
            'areas' => $areas === null ? null : $this->areas($access, $areas),
            'tools' => $tools === null ? null : $this->tools($access, $tools),
            'unlockLimit' => $limit,
            'unlockStart' => EventAccessFields::startingUnlock($set['startsBeforeSeconds'], $set['endsAfterSeconds'], $meetingSeconds, $limit),
        ];
    }

    /**
     * Whether the admin may see areas, and so is offered them.
     */
    private function mayListAreas(): bool
    {
        return $this->person->mayCall('listAreas');
    }

    /**
     * Whether the admin may name places, and so is offered tools.
     */
    private function mayListTools(): bool
    {
        return $this->person->mayCall('listTools') && $this->person->mayCall('listAreas');
    }

    /**
     * The areas as their tree, and after it those set that it does not offer.
     *
     * @param  ?EventAccess  $access  What is set now.
     * @param  AccessAreaList|Refusal  $listed  listAreas's answer.
     * @return list<array{id: string, name: string, depth: int, retired: bool}>|ShownRefusal
     */
    private function areas(?EventAccess $access, AccessAreaList|Refusal $listed): array|ShownRefusal
    {
        if ($listed instanceof Refusal) {
            return $this->refusals->forPerson($listed, 'listAreas');
        }
        $retired = [];
        foreach ($listed->items as $listedArea) {
            $retired[$listedArea->id] = $listedArea->retiredAt !== null;
        }
        $rows = [];
        foreach (AreaTree::of(array_map(PlaceShown::ofArea(...), $listed->items))->choicesFor(null)->rows as ['area' => $area, 'depth' => $depth]) {
            $rows[$area->id] = ['id' => $area->id, 'name' => $area->name, 'depth' => $depth, 'retired' => false];
        }
        foreach ($access === null ? [] : $access->areas as $area) {
            $rows[$area->id] ??= ['id' => $area->id, 'name' => $area->name, 'depth' => 0, 'retired' => $retired[$area->id] ?? false];
        }

        return array_values($rows);
    }

    /**
     * The tools by name, and after them those set that the list does not offer.
     *
     * @param  ?EventAccess  $access  What is set now.
     * @param  ToolList|Refusal  $listed  listTools's answer.
     * @return list<array{id: string, name: string, retired: bool}>|ShownRefusal
     */
    private function tools(?EventAccess $access, ToolList|Refusal $listed): array|ShownRefusal
    {
        if ($listed instanceof Refusal) {
            return $this->refusals->forPerson($listed, 'listTools');
        }
        $retired = [];
        foreach ($listed->items as $listedTool) {
            $retired[$listedTool->id] = $listedTool->retiredAt !== null;
        }
        $tools = array_values(array_filter($listed->items, static fn (Tool $tool): bool => $tool->retiredAt === null));
        usort($tools, static fn (Tool $one, Tool $other): int => [mb_strtolower($one->name), $one->id] <=> [mb_strtolower($other->name), $other->id]);
        $rows = [];
        foreach ($tools as $tool) {
            $rows[$tool->id] = ['id' => $tool->id, 'name' => $tool->name, 'retired' => false];
        }
        foreach ($access === null ? [] : $access->tools as $line) {
            $rows[$line->tool->id] ??= ['id' => $line->tool->id, 'name' => $line->tool->name, 'retired' => $retired[$line->tool->id] ?? false];
        }

        return array_values($rows);
    }
}
