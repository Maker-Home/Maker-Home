<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\AccessAreaList;
use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\ApiClient\SessionAccess;
use App\ApiClient\SessionAccessTool;
use App\ApiClient\Tool;
use App\ApiClient\ToolList;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\AreaTree;
use App\Support\Admin\PlaceShown;
use App\Support\Admin\Sessions\SessionAccessFields;
use App\Support\Api\ShownRefusal;

/**
 * The places the Access fields offer (docs/design.md EVT-34; resources/views/admin/shared/eventAccessFields.blade.php):
 * the areas from listAreas, drawn as their tree, and the tools from listTools, by name, each one page of
 * the largest the API gives, which gives none retired. Each is asked only of an admin who may make its call,
 * and the tools only of one who may also call listAreas, whose permission the server checks every place
 * named against today: the server reaches a tool through its area, so an admin without it would be
 * refused every tool ticked. A place already set
 * that the list does not offer, past the page or retired since, is drawn after the list by the name the
 * server answered, a retired one marked so by the retired ones' list, read only then, so the admin sees it ticked and may take it off. A list the
 * admin may not see is null, and the partial draws it disabled. Beside them, for a door kept unlocked by
 * itself (EVT-39), the limit readOrganization answers, and the time a door not set yet starts at
 * ({@see SessionAccessFields::startingUnlock()}).
 */
final readonly class SessionAccessChoices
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
     * @param  ?SessionAccess  $access  What is set now, as the server answered it; null for a new program.
     * @param  ?int  $lengthSeconds  The length of the session, or of the program's class; null where none is known.
     * @return array{areas: list<array{id: string, name: string, depth: int, retired: bool}>|ShownRefusal|null, tools: list<array{id: string, name: string, retired: bool}>|ShownRefusal|null, unlockLimit: ?int, unlockStart: int} The limit is null where readOrganization could not be read.
     */
    public function around(?SessionAccess $access, ?int $lengthSeconds): array
    {
        return $this->aroundAnswered(
            $access,
            $lengthSeconds,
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
     * @param  ?SessionAccess  $access  What is set now, as the server answered it; null for a new program.
     * @param  ?int  $lengthSeconds  The length of the session, or of the program's class; null where none is known.
     * @param  AccessAreaList|Refusal|null  $areas  listAreas's answer; null where it was not read.
     * @param  ToolList|Refusal|null  $tools  listTools's answer; null where it was not read.
     * @return array{areas: list<array{id: string, name: string, depth: int, retired: bool}>|ShownRefusal|null, tools: list<array{id: string, name: string, retired: bool}>|ShownRefusal|null, unlockLimit: ?int, unlockStart: int} The limit is null where readOrganization could not be read.
     */
    public function aroundAnswered(?SessionAccess $access, ?int $lengthSeconds, AccessAreaList|Refusal|null $areas, ToolList|Refusal|null $tools): array
    {
        $set = SessionAccessFields::ofAnswer($access);
        $limit = $this->organization->organization()?->doorUnlockMaxSeconds;

        return [
            'areas' => $areas === null ? null : $this->areas($access, $areas),
            'tools' => $tools === null ? null : $this->tools($access, $tools),
            'unlockLimit' => $limit,
            'unlockStart' => SessionAccessFields::startingUnlock($set['startsBeforeSeconds'], $set['endsAfterSeconds'], $lengthSeconds, $limit),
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
     * @param  ?SessionAccess  $access  What is set now.
     * @param  AccessAreaList|Refusal  $listed  listAreas's answer.
     * @return list<array{id: string, name: string, depth: int, retired: bool}>|ShownRefusal
     */
    private function areas(?SessionAccess $access, AccessAreaList|Refusal $listed): array|ShownRefusal
    {
        if ($listed instanceof Refusal) {
            return $this->refusals->forPerson($listed, 'listAreas');
        }
        $rows = [];
        foreach (AreaTree::of(array_map(PlaceShown::ofArea(...), $listed->items))->choicesFor(null)->rows as ['area' => $area, 'depth' => $depth]) {
            $rows[$area->id] = ['id' => $area->id, 'name' => $area->name, 'depth' => $depth, 'retired' => false];
        }
        $missing = array_values(array_filter($access === null ? [] : $access->areas, static fn (Reference $area): bool => ! isset($rows[$area->id])));
        $retired = $missing === [] ? [] : self::ids($this->pool->listAreas(retired: true, limit: self::MOST)->answer());
        foreach ($missing as $area) {
            $rows[$area->id] = ['id' => $area->id, 'name' => $area->name, 'depth' => 0, 'retired' => isset($retired[$area->id])];
        }

        return array_values($rows);
    }

    /**
     * The tools by name, and after them those set that the list does not offer.
     *
     * @param  ?SessionAccess  $access  What is set now.
     * @param  ToolList|Refusal  $listed  listTools's answer.
     * @return list<array{id: string, name: string, retired: bool}>|ShownRefusal
     */
    private function tools(?SessionAccess $access, ToolList|Refusal $listed): array|ShownRefusal
    {
        if ($listed instanceof Refusal) {
            return $this->refusals->forPerson($listed, 'listTools');
        }
        $tools = $listed->items;
        usort($tools, static fn (Tool $one, Tool $other): int => [mb_strtolower($one->name), $one->id] <=> [mb_strtolower($other->name), $other->id]);
        $rows = [];
        foreach ($tools as $tool) {
            $rows[$tool->id] = ['id' => $tool->id, 'name' => $tool->name, 'retired' => false];
        }
        $missing = array_values(array_filter($access === null ? [] : $access->tools, static fn (SessionAccessTool $line): bool => ! isset($rows[$line->tool->id])));
        $retired = $missing === [] ? [] : self::ids($this->pool->listTools(retired: true, limit: self::MOST)->answer());
        foreach ($missing as $line) {
            $rows[$line->tool->id] = ['id' => $line->tool->id, 'name' => $line->tool->name, 'retired' => isset($retired[$line->tool->id])];
        }

        return array_values($rows);
    }

    /**
     * The ids of a page of retired areas or tools, read only where a place set is not among those offered,
     * so that one retired since is marked so; none where the page was refused.
     *
     * @param  AccessAreaList|ToolList|Refusal  $retired  The retired ones' page.
     * @return array<string, true>
     */
    private static function ids(AccessAreaList|ToolList|Refusal $retired): array
    {
        if ($retired instanceof Refusal) {
            return [];
        }
        $ids = [];
        foreach ($retired->items as $place) {
            $ids[$place->id] = true;
        }

        return $ids;
    }
}
